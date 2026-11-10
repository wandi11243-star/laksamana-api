<?php

use App\Modules\Hris\Models\HrisKetukan;
use App\Modules\Hris\Services\HrisBalanceService;
use App\Modules\Hris\Services\HrisHarianService;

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
