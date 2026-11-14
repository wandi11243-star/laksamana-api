<?php

use App\Modules\Hris\Models\HrisKetukan;
use App\Modules\Hris\Models\HrisSaldoMutasi;
use App\Modules\Hris\Services\HrisBalanceService;
use Illuminate\Support\Facades\Artisan;

require_once __DIR__.'/helpers.php';

/*
 * hris:audit-ph is read-only: it lists PH earned under the old rule (holiday
 * MASUK without a VALID PULANG) and PH earn rows without an expiry.
 */

function auditPunch(string $uid, string $date, string $arah, string $status = 'VALID'): void
{
    HrisKetukan::query()->create(['user_id' => $uid, 'tanggal_kerja' => $date, 'arah' => $arah, 'blok' => 1,
        'status' => $status, 'waktu' => hrisMs(2026, 10, 20, $arah === 'MASUK' ? 8 : 17, 0), 'shift_mulai' => '08:00']);
}

it('lists old-rule PH earns and PH without expiry, and writes nothing', function () {
    hrisSettings();
    $svc = app(HrisBalanceService::class);
    // Good: MASUK + PULANG both VALID.
    auditPunch('u-dwipa', '2026-10-20', 'MASUK');
    auditPunch('u-dwipa', '2026-10-20', 'PULANG');
    $svc->earn('u-dwipa', 'PH', 1, 'KETUKAN_LIBUR', 'u-dwipa|2026-10-20', '2026-10-20', '2027-01-20');
    // Bad: MASUK only (old rule).
    auditPunch('u-arif', '2026-10-21', 'MASUK');
    $svc->earn('u-arif', 'PH', 1, 'KETUKAN_LIBUR', 'u-arif|2026-10-21', '2026-10-21', '2027-01-21');
    // Bad: a PULANG that is not VALID does not count.
    auditPunch('u-yuzaalfarel', '2026-10-22', 'MASUK');
    auditPunch('u-yuzaalfarel', '2026-10-22', 'PULANG', 'DITOLAK');
    $svc->earn('u-yuzaalfarel', 'PH', 1, 'KETUKAN_LIBUR', 'u-yuzaalfarel|2026-10-22', '2026-10-22', '2027-01-22');
    // Import with NULL expiry; CUTI without expiry is normal and not reported.
    $svc->earn('u-admin', 'PH', 2, 'IMPOR', 'uji-null', '2026-10-01', null);
    $svc->earn('u-admin', 'CUTI', 2, 'IMPOR', 'uji-cuti', '2026-10-01', null);
    // Outside the default window (after 2026-11-09).
    $svc->earn('u-dwipa', 'PH', 1, 'IMPOR', 'uji-baru', '2026-11-12', null);
    $sebelum = HrisSaldoMutasi::query()->count();
    $baris = HrisSaldoMutasi::query()->orderBy('id')->get()->map->getAttributes()->all();

    expect(Artisan::call('hris:audit-ph'))->toBe(0);
    $out = Artisan::output();

    expect($out)->toContain('u-arif|2026-10-21')
        ->toContain('u-yuzaalfarel|2026-10-22')
        ->toContain('IMPOR:uji-null')
        ->toContain('TANPA_PULANG')->toContain('TANPA_KEDALUWARSA')
        ->not->toContain('u-dwipa|2026-10-20')
        ->not->toContain('IMPOR:uji-cuti')
        ->not->toContain('IMPOR:uji-baru');
    expect(HrisSaldoMutasi::query()->count())->toBe($sebelum)
        ->and(HrisSaldoMutasi::query()->orderBy('id')->get()->map->getAttributes()->all())->toBe($baris);

    Artisan::call('hris:audit-ph', ['--sampai' => '2026-12-31', '--dari' => '2026-11-01']);
    expect(Artisan::output())->toContain('IMPOR:uji-baru')->not->toContain('u-arif|2026-10-21');
});

it('reports no findings on a clean ledger', function () {
    hrisSettings();
    auditPunch('u-dwipa', '2026-10-20', 'MASUK');
    auditPunch('u-dwipa', '2026-10-20', 'PULANG');
    app(HrisBalanceService::class)->earn('u-dwipa', 'PH', 1, 'KETUKAN_LIBUR', 'u-dwipa|2026-10-20', '2026-10-20', '2027-01-20');

    Artisan::call('hris:audit-ph');

    expect(Artisan::output())->toContain('Tidak ada temuan');
});
