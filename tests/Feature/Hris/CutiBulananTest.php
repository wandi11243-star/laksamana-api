<?php

use App\Modules\Account\Services\AccountService;
use App\Modules\Hris\Models\HrisKaryawan;
use App\Modules\Hris\Models\HrisPayrollRun;
use App\Modules\Hris\Models\HrisSaldoMutasi;
use App\Modules\Hris\Services\HrisBalanceService;
use App\Modules\Hris\Services\HrisHarianService;
use App\Modules\Hris\Services\HrisPayrollRunService;
use App\Modules\Hris\Services\HrisPerhatianService;
use App\Modules\Hris\Services\HrisSettingsService;
use Illuminate\Support\Carbon;
use Tests\Support\SkenarioSiklusGaji as Skenario;

require_once __DIR__.'/helpers.php';

/*
 * Monthly leave allotment and the January cash-out proposal
 * (docs/superpowers/plans/2026-11-07-cuti-bulanan.md in laksamana-hris).
 */

function cutiKaryawan(string $uid, string $status, ?string $gabung, ?string $akhirPercobaan = null, ?string $keluar = null): void
{
    HrisKaryawan::query()->updateOrCreate(['user_id' => $uid], [
        'status_kerja' => $status, 'tanggal_gabung' => $gabung,
        'akhir_percobaan' => $akhirPercobaan, 'tanggal_keluar' => $keluar, 'alasan_keluar' => $keluar ? 'RESIGN' : null,
    ]);
}

function cutiNyala(string $mulai, int $hari = 1): void
{
    app(HrisSettingsService::class)->save(['cutiBulananAktif' => true, 'cutiBulananMulai' => $mulai, 'cutiHariPerBulan' => $hari]);
}

function cutiSaldo(string $uid): int
{
    return app(HrisBalanceService::class)->saldo($uid, 'CUTI');
}

function cutiBeri(string $hariIni): int
{
    return app(HrisHarianService::class)->beriCutiBulanan($hariIni)['diberi'];
}

beforeEach(function () {
    HrisKaryawan::query()->delete();
    HrisSaldoMutasi::query()->delete();
});

it('adds nothing while the setting is off', function () {
    cutiKaryawan('u-dwipa', 'TETAP', '2025-01-01');

    expect(cutiBeri('2026-11-07'))->toBe(0)->and(cutiSaldo('u-dwipa'))->toBe(0);
});

it('gives Kontrak and Tetap their days, never Probation, Magang or someone gone', function () {
    cutiKaryawan('u-dwipa', 'TETAP', '2025-01-01');
    cutiKaryawan('u-arif', 'KONTRAK', '2025-01-01');
    cutiKaryawan('u-adit', 'PROBATION', '2025-01-01', '2025-04-01');
    cutiKaryawan('u-andry', 'MAGANG', '2025-01-01');
    cutiKaryawan('u-admin', 'TETAP', '2025-01-01', null, '2026-10-31');
    cutiNyala('2026-11');

    expect(cutiBeri('2026-11-07'))->toBe(2)
        ->and(cutiSaldo('u-dwipa'))->toBe(1)->and(cutiSaldo('u-arif'))->toBe(1)
        ->and(cutiSaldo('u-adit'))->toBe(0)->and(cutiSaldo('u-andry'))->toBe(0)->and(cutiSaldo('u-admin'))->toBe(0);
});

it('still pays the month someone leaves in, when they were employed on the 1st', function () {
    cutiKaryawan('u-dwipa', 'TETAP', '2025-01-01', null, '2026-11-20');
    cutiNyala('2026-11');

    expect(cutiBeri('2026-11-07'))->toBe(1);
});

it('starts the month after probation ends, the same month only when it ended the day before', function () {
    cutiKaryawan('u-dwipa', 'KONTRAK', '2026-01-01', '2026-03-31');
    cutiKaryawan('u-arif', 'KONTRAK', '2026-01-01', '2026-04-15');
    cutiNyala('2026-01');

    cutiBeri('2026-04-20');
    expect(cutiSaldo('u-dwipa'))->toBe(1)->and(cutiSaldo('u-arif'))->toBe(0);

    cutiBeri('2026-05-01');
    expect(cutiSaldo('u-dwipa'))->toBe(2)->and(cutiSaldo('u-arif'))->toBe(1);
});

it('never pays twice, even off and on again, and records each month once', function () {
    cutiKaryawan('u-dwipa', 'TETAP', '2025-01-01');
    cutiNyala('2026-11');

    expect(cutiBeri('2026-11-07'))->toBe(1)->and(cutiBeri('2026-11-08'))->toBe(0);
    app(HrisSettingsService::class)->save(['cutiBulananAktif' => false]);
    cutiNyala('2026-11');
    expect(cutiBeri('2026-11-09'))->toBe(0)->and(cutiSaldo('u-dwipa'))->toBe(1);

    $baris = HrisSaldoMutasi::query()->where('user_id', 'u-dwipa')->first();
    expect($baris->sumber_tipe)->toBe('CUTI_BULANAN')->and($baris->sumber_id)->toBe('u-dwipa:2026-11')
        ->and($baris->tanggal->format('Y-m-d'))->toBe('2026-11-01')->and($baris->kedaluwarsa)->toBeNull();
});

it('fills the months missed when HR changes the status late, not before the start month', function () {
    cutiKaryawan('u-dwipa', 'PROBATION', '2026-01-01', '2026-03-31');
    cutiNyala('2026-04');
    cutiBeri('2026-06-10');
    expect(cutiSaldo('u-dwipa'))->toBe(0);

    HrisKaryawan::query()->where('user_id', 'u-dwipa')->update(['status_kerja' => 'KONTRAK']);
    expect(cutiBeri('2026-06-11'))->toBe(3)->and(cutiSaldo('u-dwipa'))->toBe(3);

    cutiKaryawan('u-arif', 'TETAP', '2020-01-01');
    cutiBeri('2026-06-12');
    expect(cutiSaldo('u-arif'))->toBe(3);
});

it('follows the days per month, and shows the matching yearly quota', function () {
    cutiKaryawan('u-dwipa', 'TETAP', '2025-01-01');
    cutiNyala('2026-11', 2);
    cutiBeri('2026-11-07');
    expect(cutiSaldo('u-dwipa'))->toBe(2);

    $r = test()->getJson('/api/v1/hris/balances/me', ['Authorization' => 'Bearer '.hrisToken('u-dwipa')])->assertOk()->json('data');
    expect($r['CUTI']['jatah_tahunan'])->toBe(24);
});

it('warns HR about employees it cannot judge, only while the setting is on', function () {
    hrisMakeHr('u-arif');
    cutiKaryawan('u-dwipa', 'PROBATION', '2025-01-01', '2025-04-01');
    cutiKaryawan('u-adit', 'TETAP', null);
    cutiKaryawan('u-andry', 'KONTRAK', '2025-01-01');
    $kode = fn () => collect(app(HrisPerhatianService::class)->untuk(hrisMe('u-arif')))->firstWhere('kode', 'cuti_data_kurang');

    expect($kode())->toBeNull();
    cutiNyala('2026-11');
    expect($kode()['pesan'])->toContain('2 karyawan')->and($kode()['layar'])->toBe('/kelola/karyawan');
    expect(collect(app(HrisPerhatianService::class)->untuk(hrisMe('u-dwipa')))->firstWhere('kode', 'cuti_data_kurang'))->toBeNull();
});

it('needs a start month to switch on, and a limit to switch the cash-out on', function () {
    hrisMakeHr('u-arif');
    $h = ['Authorization' => 'Bearer '.hrisToken('u-arif')];

    test()->putJson('/api/v1/hris/settings', ['data' => ['cutiBulananAktif' => true]], $h)->assertStatus(422);
    test()->putJson('/api/v1/hris/settings', ['data' => ['cutiBulananAktif' => true, 'cutiBulananMulai' => '2026-13']], $h)->assertStatus(422);
    test()->putJson('/api/v1/hris/settings', ['data' => ['cutiHariPerBulan' => 4]], $h)->assertStatus(422);
    test()->putJson('/api/v1/hris/settings', ['data' => ['cutiBulananAktif' => true, 'cutiBulananMulai' => '2026-11', 'cutiHariPerBulan' => 3]], $h)->assertOk();

    expect(fn () => app(HrisSettingsService::class)->save(['cutiPencairanAktif' => true]))->toThrow(RuntimeException::class);
    app(HrisSettingsService::class)->save(['cutiPencairanAktif' => true, 'cutiBatasTerbawa' => 0]);
    expect(app(HrisSettingsService::class)->get('cutiBatasTerbawa'))->toBe(0);
});

it('keeps the cash-out settings to HRIS module admins', function () {
    app(AccountService::class)->setModuleAccessCore('test', 'u-andry', 'hris', true);
    app(HrisSettingsService::class)->save(['hr' => ['u-andry']]);
    $h = ['Authorization' => 'Bearer '.loginAs(officeUser('u-andry'))];

    test()->putJson('/api/v1/hris/settings', ['data' => ['cutiPencairanAktif' => true, 'cutiBatasTerbawa' => 5]], $h)
        ->assertStatus(403)->assertJsonPath('error.code', 'forbidden');
    test()->putJson('/api/v1/hris/settings', ['data' => ['cutiBatasTerbawa' => 5]], $h)->assertStatus(403);
    test()->putJson('/api/v1/hris/settings', ['data' => ['cutiBulananMulai' => '2026-11']], $h)->assertOk();
});

// ---------------------------------------------------------------- pencairan

function pencairanSiap(int $batas = 2): array
{
    Carbon::setTestNow('2027-02-05 10:00:00');
    ['hr' => $hr, 'finance' => $finance, 'orang' => $orang] = Skenario::pasang();
    $uid = $orang['Andi Uji'];
    // 8 days left at the end of the year, 1 of them already spent in January.
    HrisSaldoMutasi::query()->where('user_id', $uid)->delete();
    app(HrisBalanceService::class)->earn($uid, 'CUTI', 8, 'SALDO_AWAL', 'uji:'.$uid, '2026-12-01', null);
    app(HrisBalanceService::class)->gunakan($uid, 'CUTI', 1, 'UJI', 'jan:'.$uid, 'Cuti Januari');
    HrisSaldoMutasi::query()->where('sumber_tipe', 'UJI')->update(['tanggal' => '2027-01-05']);
    app(HrisSettingsService::class)->save(['cutiPencairanAktif' => true, 'cutiBatasTerbawa' => $batas]);

    return ['uid' => $uid, 'orang' => $orang, 'finance' => $finance, 'hr' => $hr,
        'h' => ['Authorization' => 'Bearer '.loginAs(officeUser($hr))]];
}

function pencairanUntuk(string $uid, string $bulan = '2027-01'): ?array
{
    return collect(app(HrisPayrollRunService::class)->pencairanCuti($bulan, ['baris' => []]))->firstWhere('user_id', $uid);
}

it('proposes the days above the limit in January, capped by what is left now', function () {
    ['uid' => $uid] = pencairanSiap(batas: 2);

    // Andi: pokok 2.700.000 + 570.000 allowances, over 26 days.
    expect(pencairanUntuk($uid))->toMatchArray(['sisa_akhir_tahun' => 8, 'batas' => 2, 'hari_usulan' => 6,
        'upah_harian' => 125769, 'usulan' => 754614, 'ditambahkan' => false]);

    // Limit 0: all of last year's 8 would go, but only 7 are left today.
    app(HrisSettingsService::class)->save(['cutiBatasTerbawa' => 0]);
    expect(pencairanUntuk($uid)['hari_usulan'])->toBe(7);
});

it('reaches the screen through the run response', function () {
    ['uid' => $uid, 'h' => $h] = pencairanSiap();

    $baris = collect(test()->getJson('/api/v1/hris/payroll/run/2027-01', $h)->assertOk()->json('data.pencairan_cuti'))->firstWhere('user_id', $uid);
    expect($baris['hari_usulan'])->toBe(6);
});

it('proposes nothing outside January or while the setting is off', function () {
    ['uid' => $uid] = pencairanSiap();

    expect(pencairanUntuk($uid, '2026-12'))->toBeNull();
    app(HrisSettingsService::class)->save(['cutiPencairanAktif' => false]);
    expect(pencairanUntuk($uid))->toBeNull();
});

it('leaves out someone already paid out as a leaver that month', function () {
    ['uid' => $uid] = pencairanSiap();
    HrisKaryawan::query()->where('user_id', $uid)->update(['tanggal_keluar' => '2027-01-20', 'alasan_keluar' => 'RESIGN']);

    expect(pencairanUntuk($uid))->toBeNull();
});

it('deducts the balance once at lock, after HR adds the proposal to the draft', function () {
    ['uid' => $uid, 'hr' => $hr, 'finance' => $finance] = pencairanSiap();
    $run = app(HrisPayrollRunService::class);
    $usulan = pencairanUntuk($uid);

    $run->susun(hrisMe($hr), '2027-01', ['baris' => [['user_id' => $uid,
        'tambahan' => [['nama' => 'Pencairan sisa cuti', 'nominal' => $usulan['usulan'], 'kompensasi_cuti_hari' => $usulan['hari_usulan']]]]]]);
    $masukan = HrisPayrollRun::query()->where('bulan', '2027-01')->first()->masukan;
    expect(collect($run->pencairanCuti('2027-01', $masukan))->firstWhere('user_id', $uid)['ditambahkan'])->toBeTrue()
        ->and(cutiSaldo($uid))->toBe(7);

    $run->setuju(hrisMe($finance), '2027-01');
    $run->kunci(hrisMe($hr), '2027-01');

    expect(cutiSaldo($uid))->toBe(1)
        ->and(HrisPayrollRun::query()->where('bulan', '2027-01')->value('status'))->toBe('TERKUNCI');
});
