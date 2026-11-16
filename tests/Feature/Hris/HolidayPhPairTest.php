<?php

use App\Modules\Hris\Models\HrisKetukan;
use App\Modules\Hris\Services\HrisBalanceService;
use App\Modules\Hris\Services\HrisCalendar;
use App\Modules\Hris\Services\HrisHarianService;
use App\Modules\Hris\Services\PunchRules;
use Illuminate\Support\Facades\Log;

require_once __DIR__.'/helpers.php';

function holidayPunch(string $uid, string $date, string $direction, string $status = 'VALID'): HrisKetukan
{
    return HrisKetukan::query()->create([
        'user_id' => $uid,
        'tanggal_kerja' => $date,
        'arah' => $direction,
        'blok' => 1,
        'status' => $status,
        'waktu' => hrisMs(2026, 10, 20, $direction === 'MASUK' ? 8 : 17, 0),
        'shift_mulai' => '08:00',
    ]);
}

beforeEach(function () {
    hrisSettings();
});

it('does not grant PH for only a valid holiday MASUK', function () {
    $date = hrisDate(2026, 10, 20);
    hrisHoliday($date);
    holidayPunch('u-dwipa', $date, 'MASUK');

    expect(app(HrisHarianService::class)->beriPhHarian($date)['diberi'])->toBe(0)
        ->and(app(HrisBalanceService::class)->saldo('u-dwipa', 'PH'))->toBe(0);
});

it('grants one PH for a valid holiday MASUK and PULANG pair idempotently', function () {
    $date = hrisDate(2026, 10, 20);
    hrisHoliday($date);
    holidayPunch('u-dwipa', $date, 'MASUK');
    holidayPunch('u-dwipa', $date, 'PULANG');
    $job = app(HrisHarianService::class);

    expect($job->beriPhHarian($date)['diberi'])->toBe(1)
        ->and($job->beriPhHarian($date)['diberi'])->toBe(0)
        ->and(app(HrisBalanceService::class)->saldo('u-dwipa', 'PH'))->toBe(1);
});

it('grants PH when a pending PULANG is decided valid after its MASUK', function () {
    $date = hrisDate(2026, 10, 20);
    hrisHoliday($date);
    holidayPunch('u-dwipa', $date, 'MASUK');
    $pulang = holidayPunch('u-dwipa', $date, 'PULANG', 'MENUNGGU');
    $pulang->status = 'VALID';
    $pulang->save();

    app(HrisHarianService::class)->syncPhForKetukan((string) $pulang->id);

    expect(app(HrisBalanceService::class)->saldo('u-dwipa', 'PH'))->toBe(1);
});

it('does not grant PH for a valid punch pair on a non-holiday', function () {
    $date = hrisDate(2026, 10, 20);
    holidayPunch('u-dwipa', $date, 'MASUK');
    holidayPunch('u-dwipa', $date, 'PULANG');

    expect(app(HrisHarianService::class)->beriPhHarian($date)['diberi'])->toBe(0)
        ->and(app(HrisBalanceService::class)->saldo('u-dwipa', 'PH'))->toBe(0);
});

it('grants PH in the daily job for an old holiday whose PULANG was decided recently', function () {
    $today = hrisToday();
    $date = date('Y-m-d', strtotime($today.' -20 days'));
    hrisHoliday($date);
    holidayPunch('u-dwipa', $date, 'MASUK');
    $pulang = holidayPunch('u-dwipa', $date, 'PULANG', 'MENUNGGU');
    $pulang->fill(['status' => 'VALID', 'diputus_oleh' => 'HR', 'diputus_at' => PunchRules::ms()])->save();
    $job = app(HrisHarianService::class);

    expect($job->beriPhHarian($today)['diberi'])->toBe(1)
        ->and($job->beriPhHarian($today)['diberi'])->toBe(0)
        ->and(app(HrisBalanceService::class)->saldo('u-dwipa', 'PH'))->toBe(1);
});

it('does not rescan a long-decided old holiday pair in the daily job', function () {
    $today = hrisToday();
    $date = date('Y-m-d', strtotime($today.' -20 days'));
    hrisHoliday($date);
    holidayPunch('u-dwipa', $date, 'MASUK');
    $pulang = holidayPunch('u-dwipa', $date, 'PULANG');
    $pulang->fill(['diputus_at' => PunchRules::ms() - 30 * 86400000])->save();

    expect(app(HrisHarianService::class)->beriPhHarian($today)['diberi'])->toBe(0);
});

it('keeps a VALID decision standing and logs when the PH sync fails', function () {
    $date = hrisDate(2026, 10, 20);
    hrisHoliday($date);
    hrisMakeHr('u-admin');
    holidayPunch('u-dwipa', $date, 'MASUK');
    $pulang = holidayPunch('u-dwipa', $date, 'PULANG', 'MENUNGGU');
    $this->app->bind(HrisCalendar::class, fn () => new class implements HrisCalendar
    {
        public function isHoliday(string $ymd): bool
        {
            throw new RuntimeException('boom');
        }
    });
    Log::spy();

    $this->postJson('/api/v1/hris/punches/'.$pulang->id.'/decision',
        ['status' => 'VALID', 'berubah' => (int) $pulang->version],
        ['Authorization' => 'Bearer '.hrisToken('u-admin')])->assertOk();

    expect($pulang->fresh()->status)->toBe('VALID');
    Log::shouldHaveReceived('warning')->once();
});

it('grants no PH for a CUTI_BERSAMA day while a NASIONAL day still does', function () {
    $cuti = hrisDate(2026, 10, 20);
    $nasional = hrisDate(2026, 10, 21);
    hrisHoliday($cuti, 'Cuti bersama uji', 'CUTI_BERSAMA');
    hrisHoliday($nasional, 'Libur uji');
    foreach ([$cuti, $nasional] as $d) {
        holidayPunch('u-dwipa', $d, 'MASUK');
        holidayPunch('u-dwipa', $d, 'PULANG');
    }
    $job = app(HrisHarianService::class);

    expect(app(HrisCalendar::class)->isHoliday($cuti))->toBeFalse()
        ->and(app(HrisCalendar::class)->isHoliday($nasional))->toBeTrue()
        ->and($job->beriPhHarian($cuti)['diberi'])->toBe(0)
        ->and(app(HrisBalanceService::class)->saldo('u-dwipa', 'PH'))->toBe(0)
        ->and($job->beriPhHarian($nasional)['diberi'])->toBe(1)
        ->and(app(HrisBalanceService::class)->saldo('u-dwipa', 'PH'))->toBe(1);
});
