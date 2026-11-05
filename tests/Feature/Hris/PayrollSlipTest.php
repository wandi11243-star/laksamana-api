<?php

use App\Auth\AccountRepository;
use App\Modules\Hris\Models\HrisAudit;
use App\Modules\Hris\Models\HrisKaryawan;
use App\Modules\Hris\Models\HrisPayrollRun;
use App\Modules\Hris\Models\HrisPayrollSlip;
use App\Modules\Hris\Services\HrisImporKaryawanService;
use App\Modules\Hris\Services\HrisPayrollRunService;
use App\Modules\Hris\Services\HrisPayrollStrukturService;
use App\Modules\Hris\Services\HrisSettingsService;
use Illuminate\Support\Carbon;

require_once __DIR__.'/helpers.php';

/*
 * Payslip ESS + payroll report (Task 6): the crew opens only their own
 * frozen slip (another user_id → 403, a missing month → null, never a
 * name guess), HR reads the month report with division exact-match
 * filtering (unmapped users land on "—") whose totals carry signed rapel
 * and a slip bonus when present. Opening either is audited with ids only —
 * never rupiah nominals. Dummy salary Rp 3jt throughout. One Sanctum
 * identity per test (the guard caches its user), so HR setup in
 * crew-identity tests goes through the services directly.
 */

function slipTerUji(): array
{
    return [[
        'tahun' => 2026,
        'baris' => [
            ['kategori' => 'A', 'penghasilanSampai' => 5400000, 'tarifPersen' => 0],
        ],
    ]];
}

function slipBpjsUji(): array
{
    return [[
        'tahun' => 2026,
        'kesehatanPersenKaryawan' => 1, 'kesehatanPersenPerusahaan' => 4,
        'batasUpahKesehatan' => 12000000,
        'jhtPersenKaryawan' => 2, 'jhtPersenPerusahaan' => 3.7,
        'jpPersenKaryawan' => 1, 'jpPersenPerusahaan' => 2,
        'batasUpahJp' => 10500000,
        'jkkPersenPerusahaan' => 0.24, 'jkmPersenPerusahaan' => 0.3,
    ]];
}

function slipSiap(): array
{
    // Locks need a finished month and nobody else employed without a structure.
    Carbon::setTestNow('2027-06-01 10:00:00');
    app(HrisImporKaryawanService::class)->impor('test');
    $crew = hrisBarCrew();
    if ($crew === null) {
        test()->markTestSkipped('no bar crew in the restored roster');
    }
    HrisKaryawan::query()->where('user_id', '!=', $crew)->update(['tanggal_keluar' => '2020-01-01', 'alasan_keluar' => 'RESIGN', 'tanggal_gabung' => null]);
    hrisMakeHr('u-admin');
    app(AccountRepository::class)->grantAdmin('u-admin', '*');
    app(HrisPayrollStrukturService::class)->simpanPengaturan([
        'tarifLemburJam' => 10000, 'plafonKlaim' => 3000000,
        'thrHMinus' => 7, 'pembulatan' => 'ratusan',
        'pajakAktif' => true, 'bpjsAktif' => true,
        'terPerTahun' => slipTerUji(), 'bpjsPerTahun' => slipBpjsUji(),
    ], 'test');
    app(HrisPayrollStrukturService::class)->simpanStruktur($crew, [
        'pokok' => 3000000, 'bank_nama' => 'BCA', 'bank_no' => '1234567890',
    ], 'test');

    return ['crew' => $crew, 'h' => ['Authorization' => 'Bearer '.hrisToken('u-admin')]];
}

/** Draft + approve + lock a month service-level (u-admin is superadmin). */
function slipKunci(string $bulan): void
{
    hrisMakeHr('u-admin');
    $svc = app(HrisPayrollRunService::class);
    $svc->susun(hrisMe('u-admin'), $bulan, []);
    $svc->setuju(hrisMe('u-admin'), $bulan);
    $svc->kunci(hrisMe('u-admin'), $bulan);
}

it('kru membuka slip sendiri; slip orang lain 403; audit tanpa nominal', function () {
    ['crew' => $crew] = slipSiap();
    slipKunci('2026-11');
    $kru = ['Authorization' => 'Bearer '.hrisToken($crew)];

    $slip = test()->getJson('/api/v1/hris/slip?bulan=2026-11', $kru)->assertOk()->json('data');
    // Pokok 3jt, TER 0%, BPJS karyawan 120rb → THP 2880000.
    expect($slip)->toMatchArray(['user_id' => $crew, 'pokok' => 3000000, 'thp' => 2880000]);

    test()->getJson('/api/v1/hris/slip?bulan=2026-11&user_id=u-admin', $kru)
        ->assertStatus(403)->assertJsonPath('error.code', 'forbidden');

    $audit = HrisAudit::query()->where('aksi', 'slip_dibuka')->where('ref_id', '2026-11')->firstOrFail();
    expect($audit->data)->toBe(['bulan' => '2026-11', 'user_id' => $crew]);
    expect(json_encode($audit->data))->not->toMatch('/3000000|2880000/');
});

it('slip bulan tanpa snapshot null', function () {
    ['crew' => $crew] = slipSiap();
    slipKunci('2026-11');
    $kru = ['Authorization' => 'Bearer '.hrisToken($crew)];

    test()->getJson('/api/v1/hris/slip?bulan=2026-10', $kru)->assertOk()->assertJsonPath('data', null);
});

it('HR membuka slip siapa pun', function () {
    ['crew' => $crew, 'h' => $h] = slipSiap();
    slipKunci('2026-11');

    test()->getJson('/api/v1/hris/slip?bulan=2026-11&user_id='.$crew, $h)
        ->assertOk()->assertJsonPath('data.user_id', $crew);
    // HR without a slip row reads null for their own id.
    test()->getJson('/api/v1/hris/slip?bulan=2026-11', $h)->assertOk()->assertJsonPath('data', null);
});

it('Finance membuka slip siapa pun', function () {
    ['crew' => $crew] = slipSiap();
    slipKunci('2026-11');
    app(HrisSettingsService::class)->save(['finance' => ['u-arif']]);
    // One Sanctum identity per test: build the Finance token after setup.
    $finance = ['Authorization' => 'Bearer '.hrisToken('u-arif')];

    test()->getJson('/api/v1/hris/slip?bulan=2026-11&user_id='.$crew, $finance)
        ->assertOk()->assertJsonPath('data.user_id', $crew);
});

it('laporan HR total mencakup rapel ± dan bonus; filter divisi exact', function () {
    ['crew' => $crew, 'h' => $h] = slipSiap();
    // Rapel +200rb recorded against 2026-10 pays out in 2026-11.
    test()->postJson('/api/v1/hris/payroll/run/2026-10/rapel',
        ['user_id' => $crew, 'selisih' => 200000, 'alasan' => 'kurang hitung'], $h)->assertOk();
    slipKunci('2026-10');
    slipKunci('2026-11');

    $baris = function (array $lap, string $uid): array {
        foreach ($lap['baris'] as $b) {
            if ($b['user_id'] === $uid) {
                return $b;
            }
        }
        test()->fail("baris {$uid} tidak ada di laporan");
    };

    $lap10 = test()->getJson('/api/v1/hris/payroll/laporan?bulan=2026-10', $h)->assertOk()->json('data');
    $lap11 = test()->getJson('/api/v1/hris/payroll/laporan?bulan=2026-11', $h)->assertOk()->json('data');
    $okt = $baris($lap10, $crew);
    $nov = $baris($lap11, $crew);
    expect($nov['divisi'])->toBe('bar');
    // The only difference between the months is the signed rapel.
    expect($nov['total'] - $okt['total'])->toBe(200000);
    expect($lap11)->toMatchArray(['bulan' => '2026-11', 'jumlah_orang' => 1]);

    // Exact division match: bar hits, another division misses.
    $saring = test()->getJson('/api/v1/hris/payroll/laporan?bulan=2026-11&divisi=bar', $h)
        ->assertOk()->json('data');
    expect($saring['jumlah_orang'])->toBe(1)->and($saring['baris'][0]['user_id'])->toBe($crew);
    $kosong = test()->getJson('/api/v1/hris/payroll/laporan?bulan=2026-11&divisi=dapur', $h)
        ->assertOk()->json('data');
    expect($kosong)->toMatchArray(['jumlah_orang' => 0, 'total' => 0, 'baris' => []]);

    // A hand-planted snapshot carrying a bonus: the report total picks the
    // bonus up on top of take-home + company BPJS; a roster stranger maps
    // to "—" instead of a guessed name.
    $run = HrisPayrollRun::query()->create(['bulan' => '2026-12', 'status' => 'TERKUNCI']);
    HrisPayrollSlip::query()->create(['run_id' => $run->id, 'user_id' => $crew,
        'isi' => ['user_id' => $crew, 'nama' => $crew, 'thp' => 2880000,
            'bpjs_perusahaan' => ['total' => 307200], 'bonus' => 500000]]);
    HrisPayrollSlip::query()->create(['run_id' => $run->id, 'user_id' => 'u-tanpa-divisi',
        'isi' => ['user_id' => 'u-tanpa-divisi', 'nama' => 'u-tanpa-divisi',
            'thp' => 1000000, 'bpjs_perusahaan' => ['total' => 0]]]);
    $lap = test()->getJson('/api/v1/hris/payroll/laporan?bulan=2026-12', $h)->assertOk()->json('data');
    expect($baris($lap, $crew)['total'])->toBe(2880000 + 307200 + 500000);
    expect($baris($lap, 'u-tanpa-divisi')['divisi'])->toBe('—');
    expect($lap['total'])->toBe(2880000 + 307200 + 500000 + 1000000);

    $audit = HrisAudit::query()->where('aksi', 'laporan_dibuka')->where('ref_id', '2026-12')->firstOrFail();
    expect($audit->data)->toBe(['bulan' => '2026-12', 'divisi' => '']);
    expect(json_encode($audit->data))->not->toMatch('/3687200|2880000/');
});

it('kru ditolak membuka laporan 403', function () {
    ['crew' => $crew] = slipSiap();
    slipKunci('2026-11');
    $kru = ['Authorization' => 'Bearer '.hrisToken($crew)];

    test()->getJson('/api/v1/hris/payroll/laporan?bulan=2026-11', $kru)
        ->assertStatus(403)->assertJsonPath('error.code', 'forbidden');
});
