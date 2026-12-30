<?php

use App\Auth\AccountRepository;
use App\Modules\Hris\Models\HrisAudit;
use App\Modules\Hris\Models\HrisKaryawan;
use App\Modules\Hris\Models\HrisLembur;
use App\Modules\Hris\Models\HrisPayrollRun;
use App\Modules\Hris\Models\HrisPayrollSlip;
use App\Modules\Hris\Services\HrisBalanceService;
use App\Modules\Hris\Services\HrisError;
use App\Modules\Hris\Services\HrisImporKaryawanService;
use App\Modules\Hris\Services\HrisKlaimService;
use App\Modules\Hris\Services\HrisLemburService;
use App\Modules\Hris\Services\HrisPayrollRunService;
use App\Modules\Hris\Services\HrisPayrollStrukturService;
use App\Modules\Hris\Services\HrisPerhatianService;
use App\Modules\Hris\Services\HrisSettingsService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;

require_once __DIR__.'/helpers.php';

beforeEach(fn () => Storage::fake('local'));

/*
 * Payroll runs (Task 5): HR drafts a run from structures + approved
 * overtime/claims + per-line attendance + rapel + THR window, finance
 * (HR role) approves bound to sidik_draf, the owner locks with an
 * immutable per-(run,user) snapshot, rapel pays out next month, and the
 * bank file + xlsx export read the snapshot — never a live preview.
 * Dummy salary Rp 3jt throughout. One Sanctum identity per test (the
 * guard caches its user), so cross-identity steps go through services.
 */

function runTerUji(): array
{
    return [[
        'tahun' => 2026,
        'baris' => [
            ['kategori' => 'A', 'penghasilanSampai' => 5400000, 'tarifPersen' => 0],
        ],
    ]];
}

function runBpjsUji(): array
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

function runSiap(string $login = 'u-admin'): array
{
    // Locks need a finished month and nobody else employed without a structure.
    Carbon::setTestNow('2027-06-01 10:00:00');
    app(HrisImporKaryawanService::class)->impor('test');
    $crew = hrisBarCrew();
    if ($crew === null) {
        test()->markTestSkipped('no bar crew in the restored roster');
    }
    if ($login === 'crew') {
        $login = $crew;
    }
    HrisKaryawan::query()->where('user_id', '!=', $crew)->update(['tanggal_keluar' => '2020-01-01', 'alasan_keluar' => 'RESIGN', 'tanggal_gabung' => null]);
    hrisMakeHr('u-admin');
    app(AccountRepository::class)->grantAdmin('u-admin', '*');
    app(HrisPayrollStrukturService::class)->simpanPengaturan([
        'tarifLemburJam' => 10000, 'plafonKlaim' => 3000000,
        'thrHMinus' => 7, 'pembulatan' => 'ratusan',
        'pajakAktif' => true, 'bpjsAktif' => true,
        'terPerTahun' => runTerUji(), 'bpjsPerTahun' => runBpjsUji(),
    ], 'test');
    app(HrisPayrollStrukturService::class)->simpanStruktur($crew, [
        'pokok' => 3000000, 'bank_nama' => 'BCA', 'bank_no' => '1234567890',
    ], 'test');

    return ['crew' => $crew, 'h' => ['Authorization' => 'Bearer '.hrisToken($login)]];
}

function runSetujuiLemburKlaim(string $crew): void
{
    hrisMakeHr('u-admin');
    $lembur = app(HrisLemburService::class)->create(hrisMe($crew), [
        'tanggal' => '2026-11-05', 'mulai' => '18:00', 'selesai' => '20:00',
        'alasan' => 'tutup kasir', 'pra_setuju' => true,
    ]);
    app(HrisLemburService::class)->putuskanKepala(hrisMe('u-arif'), $lembur, 'DISETUJUI', 'ok');
    app(HrisLemburService::class)->putuskanHr(hrisMe('u-admin'), $lembur, 'DISETUJUI', 'acc');

    $klaim = app(HrisKlaimService::class)->create(hrisMe($crew), [
        'tanggal' => '2026-11-05', 'kategori' => 'BBM', 'nominal' => 250000,
        'struk' => hrisFoto(), 'struk_nama' => 'struk-bbm.png',
    ]);
    app(HrisKlaimService::class)->putuskanKepala(hrisMe('u-arif'), $klaim, 'DISETUJUI', 'ok');
    app(HrisKlaimService::class)->putuskanHr(hrisMe('u-admin'), $klaim, 'DISETUJUI', 'acc');
}

function runBaris(array $draf, string $uid): array
{
    foreach ($draf['baris'] as $b) {
        if ($b['user_id'] === $uid) {
            return $b;
        }
    }
    test()->fail("baris {$uid} tidak ada di draf");

    return [];
}

it('susun menghitung draf dari struktur + lembur/klaim approved + rapel + THR jendela', function () {
    ['crew' => $crew, 'h' => $h] = runSiap();
    runSetujuiLemburKlaim($crew);
    test()->postJson('/api/v1/hris/payroll/run/2026-10/rapel',
        ['user_id' => $crew, 'selisih' => 200000, 'alasan' => 'kurang hitung'], $h)->assertOk();

    $draf = test()->postJson('/api/v1/hris/payroll/run/2026-11/susun', [
        'hari_raya' => '2026-12-05',
        'baris' => [['user_id' => $crew, 'masa_kerja_bulan' => 12]],
    ], $h)->assertOk()->json('data');

    expect($draf)->toMatchArray(['bulan' => '2026-11', 'status' => 'DRAF']);
    expect($draf['sidik_draf'])->toBeString()->not->toBe('');
    $b = runBaris($draf, $crew);
    // pokok 3jt + lembur 2x10rb + klaim 250rb + THR penuh (masa 12, raya H-5)
    // + rapel 200rb, TER 0%, BPJS karyawan 120rb.
    expect($b)->toMatchArray([
        'pokok' => 3000000, 'lembur' => 20000, 'klaim' => 250000,
        'thr' => 3000000, 'rapel' => 200000, 'tunjangan_pajak' => 0, 'thp' => 6350000,
    ]);
});

it('THR nol di luar jendela; override manual menang', function () {
    ['crew' => $crew, 'h' => $h] = runSiap();

    $tanpa = test()->postJson('/api/v1/hris/payroll/run/2026-11/susun', [
        'baris' => [['user_id' => $crew, 'masa_kerja_bulan' => 12]],
    ], $h)->assertOk()->json('data');
    expect(runBaris($tanpa, $crew)['thr'])->toBe(0);

    $manual = test()->postJson('/api/v1/hris/payroll/run/2026-11/susun', [
        'baris' => [['user_id' => $crew, 'masa_kerja_bulan' => 12, 'thr_manual' => 1000000]],
    ], $h)->assertOk()->json('data');
    $b = runBaris($manual, $crew);
    expect($b['thr'])->toBe(1000000)->and($b['thp'])->toBe(3880000);
});

it('THR prorata untuk karyawan yang sudah keluar (#420)', function () {
    ['crew' => $crew, 'h' => $h] = runSiap();

    // Active employee: joined 2023, still employed (tanggal_keluar null).
    HrisKaryawan::query()->where('user_id', $crew)->update([
        'tanggal_gabung' => '2023-01-01',
        'tanggal_keluar' => null,
    ]);

    // Leaver with 3 years tenure who left 4 months before hari raya (2026-03):
    // joined 2023-01, left 2025-11.
    $leaver = 'u-leaver-420';
    HrisKaryawan::query()->updateOrCreate(
        ['user_id' => $leaver],
        [
            'status_kerja' => 'TETAP',
            'tanggal_gabung' => '2023-01-01',
            'tanggal_keluar' => '2025-11-20',
            'alasan_keluar' => 'RESIGN',
        ]
    );
    app(HrisPayrollStrukturService::class)->simpanStruktur($leaver, [
        'pokok' => 3000000, 'bank_nama' => 'BCA', 'bank_no' => '1234567891',
    ], 'test');

    // Leaver who left > 12 months before hari raya:
    // joined 2020-01, left 2025-02 (13 months before 2026-03).
    $leaverLama = 'u-leaver-lama';
    HrisKaryawan::query()->updateOrCreate(
        ['user_id' => $leaverLama],
        [
            'status_kerja' => 'TETAP',
            'tanggal_gabung' => '2020-01-01',
            'tanggal_keluar' => '2025-02-15',
            'alasan_keluar' => 'RESIGN',
        ]
    );
    app(HrisPayrollStrukturService::class)->simpanStruktur($leaverLama, [
        'pokok' => 3000000, 'bank_nama' => 'BCA', 'bank_no' => '1234567892',
    ], 'test');

    // 1. Draft with hari_raya = 2026-03-31
    $draf = test()->postJson('/api/v1/hris/payroll/run/2026-03/susun', [
        'hari_raya' => '2026-03-31',
        'baris' => [
            ['user_id' => $crew],
            ['user_id' => $leaver, 'tambahan' => [['nama' => 'Bonus', 'nominal' => 10000]]],
            ['user_id' => $leaverLama, 'tambahan' => [['nama' => 'Bonus', 'nominal' => 10000]]],
        ],
    ], $h)->assertOk()->json('data');

    // Leaver with 3 years tenure who left 4 months before hari raya gets 8/12:
    $bLeaver = runBaris($draf, $leaver);
    expect($bLeaver['masa_kerja_bulan'])->toBe(8)
        ->and($bLeaver['thr'])->toBe(2000000); // 8/12 * 3.000.000

    // Leaver who left > 12 months before hari raya gets 0:
    $bLeaverLama = runBaris($draf, $leaverLama);
    expect($bLeaverLama['masa_kerja_bulan'])->toBe(0)
        ->and($bLeaverLama['thr'])->toBe(0);

    // Active employee unchanged: full 12 months -> full THR (12/12):
    $bCrew = runBaris($draf, $crew);
    expect($bCrew['masa_kerja_bulan'])->toBe(12)
        ->and($bCrew['thr'])->toBe(3000000);

    // 2. masa_kerja_bulan override wins:
    $drafOverride = test()->postJson('/api/v1/hris/payroll/run/2026-03/susun', [
        'hari_raya' => '2026-03-31',
        'baris' => [
            ['user_id' => $crew],
            ['user_id' => $leaver, 'masa_kerja_bulan' => 6, 'tambahan' => [['nama' => 'Bonus', 'nominal' => 10000]]],
            ['user_id' => $leaverLama, 'tambahan' => [['nama' => 'Bonus', 'nominal' => 10000]]],
        ],
    ], $h)->assertOk()->json('data');

    $bLeaverOverride = runBaris($drafOverride, $leaver);
    expect($bLeaverOverride['masa_kerja_bulan'])->toBe(6)
        ->and($bLeaverOverride['thr'])->toBe(1500000); // 6/12 * 3.000.000

    // Draft fingerprint (sidik_draf) changes when THR / masa changes:
    expect($drafOverride['sidik_draf'])->not->toBe($draf['sidik_draf']);
});

it('kunci tolak antrean non-kosong 422; bank dari snapshot', function () {
    ['crew' => $crew, 'h' => $h] = runSiap();
    // Waiting head decision: the queue for 2026-11 is non-empty.
    app(HrisLemburService::class)->create(hrisMe($crew), [
        'tanggal' => '2026-11-05', 'mulai' => '18:00', 'selesai' => '19:00',
        'alasan' => 'tutup kasir', 'pra_setuju' => true,
    ]);

    test()->postJson('/api/v1/hris/payroll/run/2026-11/susun', [], $h)->assertOk();
    hrisSetujuFinance('2026-11');
    hrisKunciHttp('2026-11', $h)
        ->assertStatus(422)->assertJsonPath('error.code', 'antrean_belum_kosong');

    // Settle the queue, then re-draft + re-approve: the settled overtime
    // changed the numbers, so the old approval is stale by design.
    hrisMakeHr('u-admin');
    foreach (HrisLembur::query()
        ->where('user_id', $crew)->where('status', 'MENUNGGU_KEPALA')->get() as $w) {
        $w = app(HrisLemburService::class)->putuskanKepala(hrisMe('u-arif'), $w, 'DISETUJUI', 'ok');
        app(HrisLemburService::class)->putuskanHr(hrisMe('u-admin'), $w, 'DISETUJUI', 'acc');
    }
    $susunUlang = test()->postJson('/api/v1/hris/payroll/run/2026-11/susun', [], $h)
        ->assertOk()->json('data');
    expect($susunUlang['disetujui_finance'])->toBeFalse();
    hrisSetujuFinance('2026-11');
    $kunci = hrisKunciHttp('2026-11', $h)
        ->assertOk()->json('data');
    expect($kunci)->toMatchArray(['bulan' => '2026-11', 'status' => 'TERKUNCI']);

    // 1 settled overtime hour: 3jt + 10rb − 120rb BPJS.
    $bank = test()->get('/api/v1/hris/payroll/run/2026-11/bank', $h)->assertOk()->getContent();
    expect($bank)->toContain('BCA')->and($bank)->toContain('2890000');

    // The structure changes after the lock, but the bank file stays frozen.
    app(HrisPayrollStrukturService::class)->simpanStruktur($crew, ['pokok' => 5000000], 'test');
    $beku = test()->get('/api/v1/hris/payroll/run/2026-11/bank', $h)->assertOk()->getContent();
    expect($beku)->toBe($bank)->and($beku)->not->toContain('4810000');

    // Locked months refuse another draft.
    test()->postJson('/api/v1/hris/payroll/run/2026-11/susun', [], $h)
        ->assertStatus(409)->assertJsonPath('error.code', 'run_terkunci');
});

it('kru ditolak menyentuh run 403', function () {
    ['crew' => $crew] = runSiap();
    // First HTTP identity in this test is the crew member (the guard caches
    // its user per test, so cross-identity checks live in their own tests).
    $kru = ['Authorization' => 'Bearer '.hrisToken($crew)];
    hrisMakeFinance('u-arif');

    test()->postJson('/api/v1/hris/payroll/run/2026-09/susun', [], $kru)->assertStatus(403);
    test()->postJson('/api/v1/hris/payroll/run/2026-09/setuju', ['peran' => 'hr', 'sidik' => 'x'], $kru)->assertStatus(403);
});

it('HR tanpa kunci pemilik ditolak menyetujui sebagai owner 403', function () {
    runSiap();
    // Draft run service-level as plain HR; the single HTTP identity of this
    // test is the non-owner HR.
    hrisMakeHr('u-admin');
    app(HrisPayrollRunService::class)
        ->susun(hrisMe('u-admin'), '2026-09', []);

    $hrBiasa = 'u-arif';
    hrisMakeHr($hrBiasa);
    test()->postJson('/api/v1/hris/payroll/run/2026-09/setuju',
        ['peran' => 'owner', 'sidik' => hrisSidikRun('2026-09')],
        ['Authorization' => 'Bearer '.hrisToken($hrBiasa)])->assertStatus(403);
});

it('perubahan input gugurkan setuju + audit', function () {
    ['crew' => $crew, 'h' => $h] = runSiap();
    test()->postJson('/api/v1/hris/payroll/run/2026-11/susun', [
        'baris' => [['user_id' => $crew, 'masa_kerja_bulan' => 12]],
    ], $h)->assertOk();
    $sidik = HrisPayrollRun::query()->where('bulan', '2026-11')->firstOrFail()->sidik_draf;

    $setuju = hrisSetujuFinance('2026-11');
    expect($setuju)->toMatchArray(['disetujui_finance' => true, 'sidik_draf' => $sidik]);

    $ubah = test()->postJson('/api/v1/hris/payroll/run/2026-11/susun', [
        'baris' => [['user_id' => $crew, 'hadir' => 20, 'masa_kerja_bulan' => 12]],
    ], $h)->assertOk()->json('data');
    expect($ubah['sidik_draf'])->not->toBe($sidik)
        ->and($ubah['disetujui_finance'])->toBeFalse();

    expect(HrisAudit::query()->where('aksi', 'persetujuan_gugur')
        ->where('ref_id', '2026-11')->exists())->toBeTrue();

    // The re-draft voided every approval.
    $baru = test()->getJson('/api/v1/hris/payroll/run/2026-11', $h)->assertOk()->json('data');
    expect($baru['status'])->toBe('DRAF')
        ->and($baru['persetujuan'])->toBe(['hr' => null, 'finance' => null, 'owner' => null]);
});

it('rapel ke bulan berikut; target terkunci ditolak', function () {
    ['crew' => $crew, 'h' => $h] = runSiap();
    HrisPayrollRun::query()->create(['bulan' => '2026-10', 'status' => 'TERKUNCI']);

    test()->postJson('/api/v1/hris/payroll/run/2026-10/rapel',
        ['user_id' => $crew, 'selisih' => 150000, 'alasan' => 'selisih lembur'], $h)
        ->assertOk()->assertJsonPath('data.bulan_target', '2026-11');

    $draf = test()->postJson('/api/v1/hris/payroll/run/2026-11/susun', [], $h)
        ->assertOk()->json('data');
    expect(runBaris($draf, $crew)['rapel'])->toBe(150000);

    // The target month is already locked: the correction cannot land.
    HrisPayrollRun::query()->create(['bulan' => '2026-12', 'status' => 'TERKUNCI']);
    test()->postJson('/api/v1/hris/payroll/run/2026-11/rapel',
        ['user_id' => $crew, 'selisih' => 50000], $h)
        ->assertStatus(409)->assertJsonPath('error.code', 'run_terkunci');
});

it('bank dan export dari snapshot; sebelum kunci ditolak', function () {
    ['crew' => $crew, 'h' => $h] = runSiap();
    test()->postJson('/api/v1/hris/payroll/run/2026-11/susun', [], $h)->assertOk();

    test()->get('/api/v1/hris/payroll/run/2026-11/bank', $h)
        ->assertStatus(409)->assertJsonPath('error.code', 'run_belum_terkunci');
    test()->get('/api/v1/hris/payroll/run/2026-11/export', $h)
        ->assertStatus(409)->assertJsonPath('error.code', 'run_belum_terkunci');

    hrisSetujuFinance('2026-11');
    hrisKunciHttp('2026-11', $h)->assertOk();

    $bank = test()->get('/api/v1/hris/payroll/run/2026-11/bank', $h)->assertOk();
    expect($bank->headers->get('Content-Type'))->toContain('text/csv');
    expect($bank->getContent())->toContain('bank_nama');

    $x = test()->get('/api/v1/hris/payroll/run/2026-11/export', $h)->assertOk();
    expect($x->headers->get('Content-Type'))->toContain('spreadsheetml.sheet');
    expect(substr($x->getContent(), 0, 2))->toBe('PK');
});

it('export xlsx unzips to header + one row per frozen slip (no LibreOffice)', function () {
    ['h' => $h] = runSiap();
    test()->postJson('/api/v1/hris/payroll/run/2026-11/susun', [], $h)->assertOk();
    hrisSetujuFinance('2026-11');
    hrisKunciHttp('2026-11', $h)->assertOk();

    $bytes = test()->get('/api/v1/hris/payroll/run/2026-11/export', $h)->assertOk()->getContent();
    $xml = xlsxLembar($bytes, 'xl/worksheets/sheet1.xml');

    expect(substr_count($xml, '<row '))->toBe(HrisPayrollSlip::query()->count() + 1)
        ->and($xml)->toContain('thp');
});

it('kolom bank bisa dijumlahkan menjadi THP sebelum pembulatan', function () {
    ['h' => $h] = runSiap();
    test()->postJson('/api/v1/hris/payroll/run/2026-11/susun', [], $h)->assertOk();
    hrisSetujuFinance('2026-11');
    hrisKunciHttp('2026-11', $h)->assertOk();

    $baris = array_values(array_filter(explode("\n", test()->get('/api/v1/hris/payroll/run/2026-11/bank', $h)->assertOk()->getContent())));
    $kepala = str_getcsv($baris[0]);
    expect($kepala)->toContain('denda')->toContain('bpjs_karyawan');

    foreach (array_slice($baris, 1) as $teks) {
        $k = array_combine($kepala, str_getcsv($teks));
        $masuk = (int) $k['pokok'] + (int) $k['tunjangan_jabatan'] + (int) $k['transport_makan']
            + (int) $k['tunjangan_kehadiran'] + (int) $k['lembur'] + (int) $k['thr']
            + (int) $k['rapel'] + (int) $k['tunjangan_pajak'] + (int) $k['klaim'] + (int) $k['tambahan'];
        $potong = (int) $k['potongan_lain'] + (int) $k['denda'] + (int) $k['bpjs_karyawan'];
        expect(abs(($masuk - $potong) - (int) $k['thp']))->toBeLessThan(100);
    }
});

/**
 * Stored-only ZIP reader: xlsxMinimal writes method-0 (uncompressed)
 * entries, so sheet1.xml is reachable with string ops alone — no
 * zip extension, no LibreOffice.
 */
function xlsxLembar(string $bytes, string $nama): string
{
    $pos = 0;
    $len = strlen($bytes);
    while ($pos + 30 <= $len) {
        if (substr($bytes, $pos, 4) !== "PK\x03\x04") {
            break;
        }
        $metode = unpack('v', $bytes, $pos + 8)[1];
        $ukuran = unpack('V', $bytes, $pos + 18)[1];
        $namaLen = unpack('v', $bytes, $pos + 26)[1];
        $ekstraLen = unpack('v', $bytes, $pos + 28)[1];
        $namaBerkas = substr($bytes, $pos + 30, $namaLen);
        $awal = $pos + 30 + $namaLen + $ekstraLen;
        if ($metode === 0 && $namaBerkas === $nama) {
            return substr($bytes, $awal, $ukuran);
        }
        $pos = $awal + $ukuran;
    }
    test()->fail("{$nama} tidak ada di xlsx");

    return '';
}

it('setuju tanpa draf 404', function () {
    runSiap();
    hrisMakeFinance('u-arif');

    try {
        app(HrisPayrollRunService::class)->setuju(hrisMe('u-arif'), '2026-11', ['peran' => 'finance', 'sidik' => 'x']);
        test()->fail('setuju tanpa draf seharusnya gagal');
    } catch (HrisError $e) {
        expect($e->errorCode)->toBe('not_found')->and($e->status)->toBe(404);
    }
});

// ---------------------------------------------------------------- baca

it('reads a month with no run as BELUM and writes nothing', function () {
    ['crew' => $crew, 'h' => $h] = runSiap();

    $d = $this->getJson('/api/v1/hris/payroll/run/2026-11', $h)->assertOk()->json('data');

    expect($d['status'])->toBe('BELUM');
    expect(array_column($d['baris'], 'user_id'))->toContain($crew);
    expect(HrisPayrollRun::query()->where('bulan', '2026-11')->exists())->toBeFalse();
});

it('keeps stored attendance when reading and when a later susun omits baris', function () {
    ['crew' => $crew, 'h' => $h] = runSiap();
    $this->postJson('/api/v1/hris/payroll/run/2026-11/susun', [
        'baris' => [['user_id' => $crew, 'hadir' => 20, 'hari_kerja' => 26, 'alpa_hari' => 2]],
    ], $h)->assertOk();
    hrisSetujuFinance('2026-11');

    $d = $this->getJson('/api/v1/hris/payroll/run/2026-11', $h)->assertOk()->json('data');
    $baris = collect($d['baris'])->firstWhere('user_id', $crew);
    expect((float) $baris['hadir'])->toBe(20.0);
    expect($d['disetujui_finance'])->toBeTrue();
    expect($d['draf_berubah'])->toBeFalse();
    expect((float) $d['masukan']['baris'][0]['hadir'])->toBe(20.0);

    // Only the feast date is sent: the stored attendance must stay.
    $d2 = $this->postJson('/api/v1/hris/payroll/run/2026-11/susun', ['hari_raya' => '2027-03-20'], $h)
        ->assertOk()->json('data');
    expect((float) collect($d2['baris'])->firstWhere('user_id', $crew)['hadir'])->toBe(20.0);
});

it('flags a stored draft that drifted from its inputs', function () {
    ['crew' => $crew, 'h' => $h] = runSiap();
    $this->postJson('/api/v1/hris/payroll/run/2026-11/susun', [], $h)->assertOk();
    app(HrisPayrollStrukturService::class)->simpanStruktur($crew, ['pokok' => 3500000], 'test');

    expect($this->getJson('/api/v1/hris/payroll/run/2026-11', $h)->assertOk()->json('data.draf_berubah'))->toBeTrue();
});

it('serves the frozen snapshot for a locked month', function () {
    ['crew' => $crew, 'h' => $h] = runSiap();
    $this->postJson('/api/v1/hris/payroll/run/2026-11/susun', [], $h)->assertOk();
    hrisSetujuFinance('2026-11');
    $thp = (int) collect(hrisKunciHttp('2026-11', $h)->assertOk()->json('data'))['total_thp'];
    app(HrisPayrollStrukturService::class)->simpanStruktur($crew, ['pokok' => 3500000], 'test');

    $d = $this->getJson('/api/v1/hris/payroll/run/2026-11', $h)->assertOk()->json('data');
    expect($d['status'])->toBe('TERKUNCI');
    expect((int) $d['total_thp'])->toBe($thp);
    expect($d['draf_berubah'])->toBeFalse();
});

it('refuses plain crew reading a run', function () {
    ['crew' => $crew] = runSiap();

    $this->getJson('/api/v1/hris/payroll/run/2026-11', ['Authorization' => 'Bearer '.hrisToken($crew)])->assertStatus(403);
});

it('voids the approval when only a probation fine changes', function () {
    ['crew' => $crew, 'h' => $h] = runSiap();
    app(HrisPayrollStrukturService::class)->simpanPengaturan(
        ['dendaProbation' => ['aktif' => true, 'telatPerKejadian' => 10000, 'alpaPerHari' => 50000]], 'test');
    HrisKaryawan::query()->where('user_id', $crew)->update(['status_kerja' => 'PROBATION']);
    $this->postJson('/api/v1/hris/payroll/run/2026-11/susun', [
        'baris' => [['user_id' => $crew, 'hadir' => 26, 'hari_kerja' => 26]],
    ], $h)->assertOk();
    hrisSetujuFinance('2026-11');

    $d = $this->postJson('/api/v1/hris/payroll/run/2026-11/susun', [
        'baris' => [['user_id' => $crew, 'hadir' => 26, 'hari_kerja' => 26, 'alpa_hari' => 1]],
    ], $h)->assertOk()->json('data');

    expect($d['disetujui_finance'])->toBeFalse();
});

it('mematikan pajak dan BPJS mengubah sidik draf dan menghapus potongan', function () {
    ['crew' => $crew, 'h' => $h] = runSiap();
    $susun = fn () => test()->postJson('/api/v1/hris/payroll/run/2026-11/susun', [], $h)->assertOk()->json('data');

    $aktif = $susun();
    app(HrisPayrollStrukturService::class)->simpanPengaturan(['pajakAktif' => false, 'bpjsAktif' => false], 'test');
    $mati = $susun();

    expect($mati['sidik_draf'])->not->toBe($aktif['sidik_draf']);
    expect(runBaris($aktif, $crew)['bpjs_karyawan']['total'])->toBeGreaterThan(0);
    $b = runBaris($mati, $crew);
    expect($b['pph_ter'])->toBe(0)
        ->and($b['tunjangan_pajak'])->toBe(0)
        ->and($b['bpjs_karyawan']['total'])->toBe(0)
        ->and($b['bpjs_perusahaan']['total'])->toBe(0);
});

it('bonus dan potongan masuk draf dan bertahan saat menyusun ulang', function () {
    ['crew' => $crew, 'h' => $h] = runSiap();
    $body = ['baris' => [['user_id' => $crew, 'tambahan' => [['nama' => 'Bonus event', 'nominal' => 500000]],
        'potongan_lain' => [['nama' => 'Ganti seragam', 'nominal' => 100000]]]]];

    $d = test()->postJson('/api/v1/hris/payroll/run/2026-09/susun', $body, $h)->assertOk()->json('data');
    $b = runBaris($d, $crew);
    expect($b['total_tambahan'])->toBe(500000)->and($b['total_potongan_lain'])->toBe(100000)
        ->and($b['tambahan'][0]['nama'])->toBe('Bonus event');

    // Setting only the feast date keeps the lines.
    $lagi = test()->postJson('/api/v1/hris/payroll/run/2026-09/susun', ['hari_raya' => null], $h)->assertOk()->json('data');
    expect(runBaris($lagi, $crew)['total_tambahan'])->toBe(500000);
});

it('menolak bonus tanpa nama atau nominal nol', function () {
    ['crew' => $crew, 'h' => $h] = runSiap();

    test()->postJson('/api/v1/hris/payroll/run/2026-09/susun', ['baris' => [['user_id' => $crew,
        'tambahan' => [['nama' => 'Bonus', 'nominal' => 0]]]]], $h)->assertStatus(422);
});

it('potongan melebihi gaji menahan kunci', function () {
    ['crew' => $crew, 'h' => $h] = runSiap();
    test()->postJson('/api/v1/hris/payroll/run/2026-09/susun', ['baris' => [['user_id' => $crew,
        'potongan_lain' => [['nama' => 'Ganti rugi', 'nominal' => 99000000]]]]], $h)->assertOk();

    $baca = test()->getJson('/api/v1/hris/payroll/run/2026-09', $h)->assertOk()->json('data');
    expect(array_column($baca['prasyarat'], 'kode'))->toContain('thp_minus');
});

it('perubahan gaji berlaku mulai bulannya, bulan sebelumnya tetap', function () {
    ['crew' => $crew, 'h' => $h] = runSiap();
    test()->postJson("/api/v1/hris/payroll/struktur/{$crew}/perubahan",
        ['berlaku_bulan' => '2026-10', 'pokok' => 4000000, 'alasan' => 'Kenaikan'], $h)->assertOk();

    $susun = fn (string $b) => test()->postJson("/api/v1/hris/payroll/run/{$b}/susun", [], $h)->assertOk()->json('data');
    expect(runBaris($susun('2026-09'), $crew)['pokok'])->toBeLessThanOrEqual(3000000)
        ->and(runBaris($susun('2026-10'), $crew)['pokok'])->toBeGreaterThan(3000000);
    expect(app(HrisPayrollStrukturService::class)->strukturUntukBulan($crew, '2026-09')['pokok'])->toBe(3000000)
        ->and(app(HrisPayrollStrukturService::class)->strukturUntukBulan($crew, '2027-03')['pokok'])->toBe(4000000);
});

it('perubahan gaji ditolak bila bulan itu atau sesudahnya sudah terkunci', function () {
    ['crew' => $crew, 'h' => $h] = runSiap();
    HrisPayrollRun::query()->create(['bulan' => '2026-11', 'status' => 'TERKUNCI']);

    test()->postJson("/api/v1/hris/payroll/struktur/{$crew}/perubahan",
        ['berlaku_bulan' => '2026-10', 'pokok' => 4000000], $h)->assertStatus(409);
    test()->postJson("/api/v1/hris/payroll/struktur/{$crew}/perubahan",
        ['berlaku_bulan' => '2026-12', 'pokok' => 4000000], $h)->assertOk();
});

it('form struktur mengoreksi perubahan yang sedang berlaku, bukan gaji dasar', function () {
    ['crew' => $crew] = runSiap();
    $svc = app(HrisPayrollStrukturService::class);
    $svc->jadwalkanPerubahan($crew, ['berlaku_bulan' => '2020-01', 'pokok' => 4000000], 'test');

    $svc->simpanStruktur($crew, ['pokok' => 4100000, 'bank_nama' => 'BRI'], 'test');

    expect($svc->struktur($crew))->toMatchArray(['pokok' => 4100000, 'bank_nama' => 'BRI'])
        ->and($svc->strukturUntukBulan($crew, '2019-12')['pokok'])->toBe(3000000);
});

it('membatalkan perubahan mengembalikan gaji sebelumnya', function () {
    ['crew' => $crew, 'h' => $h] = runSiap();
    $id = test()->postJson("/api/v1/hris/payroll/struktur/{$crew}/perubahan",
        ['berlaku_bulan' => '2030-01', 'pokok' => 4000000], $h)->assertOk()->json('data.id');

    test()->deleteJson("/api/v1/hris/payroll/struktur/{$crew}/perubahan/{$id}", [], $h)->assertOk();

    expect(app(HrisPayrollStrukturService::class)->daftarPerubahan($crew))->toBe([]);
});

it('isi struktur massal semua atau tidak sama sekali', function () {
    ['crew' => $crew, 'h' => $h] = runSiap();

    test()->postJson('/api/v1/hris/payroll/struktur/massal', ['baris' => [
        ['user_id' => $crew, 'pokok' => 3500000], ['user_id' => 'u-massal', 'pokok' => 2000000, 'bank_nama' => 'BNI'],
    ]], $h)->assertOk()->assertJsonPath('data.tersimpan', 2);
    $svc = app(HrisPayrollStrukturService::class);
    expect($svc->struktur($crew))->toMatchArray(['pokok' => 3500000, 'bank_nama' => 'BCA'])
        ->and($svc->struktur('u-massal')['bank_nama'])->toBe('BNI');
    $semua = test()->getJson('/api/v1/hris/payroll/struktur/semua', $h)->assertOk()->json('data');
    expect(array_column($semua, 'user_id'))->toContain($crew, 'u-massal');

    test()->postJson('/api/v1/hris/payroll/struktur/massal', ['baris' => [
        ['user_id' => $crew, 'pokok' => 9000000], ['user_id' => 'id tidak valid!', 'pokok' => 1],
    ]], $h)->assertStatus(422);
    expect($svc->struktur($crew)['pokok'])->toBe(3500000);
});

it('karyawan keluar: usulan kompensasi cuti, dan kunci memotong saldo', function () {
    ['crew' => $crew, 'h' => $h] = runSiap();
    HrisKaryawan::query()->where('user_id', $crew)->update(['tanggal_keluar' => '2026-09-15', 'alasan_keluar' => 'RESIGN']);
    $saldo = app(HrisBalanceService::class);
    $saldo->adjust('test', $crew, 'CUTI', 5 - $saldo->saldo($crew, 'CUTI') ?: 5, 'Saldo uji');
    $sisa = $saldo->saldo($crew, 'CUTI');

    $baca = test()->getJson('/api/v1/hris/payroll/run/2026-09', $h)->assertOk()->json('data');
    $orang = collect($baca['keluar_bulan_ini'])->firstWhere('user_id', $crew);
    expect($orang)->toMatchArray(['tanggal_keluar' => '2026-09-15', 'sisa_cuti' => $sisa, 'kompensasi_ditambahkan' => false]);
    expect($orang['usulan_kompensasi'])->toBe((int) round($sisa * 3000000 / 26));

    test()->postJson('/api/v1/hris/payroll/run/2026-09/susun', ['baris' => [['user_id' => $crew, 'tambahan' => [
        ['nama' => 'Kompensasi sisa cuti', 'nominal' => $orang['usulan_kompensasi'], 'kompensasi_cuti_hari' => $sisa],
    ]]]], $h)->assertOk();
    $lagi = test()->getJson('/api/v1/hris/payroll/run/2026-09', $h)->assertOk()->json('data');
    expect(collect($lagi['keluar_bulan_ini'])->firstWhere('user_id', $crew)['kompensasi_ditambahkan'])->toBeTrue();
    expect(array_column($lagi['prasyarat'], 'kode'))->toBe([]);

    hrisSetujuFinance('2026-09');
    hrisKunciHttp('2026-09', $h)->assertOk();
    expect($saldo->saldo($crew, 'CUTI'))->toBe(0);
    $slip = HrisPayrollSlip::query()->where('user_id', $crew)->firstOrFail()->isi;
    expect($slip['total_tambahan'])->toBe($orang['usulan_kompensasi'])
        ->and($slip['tambahan'][0]['kompensasi_cuti_hari'])->toBe($sisa);
    $bank = test()->get('/api/v1/hris/payroll/run/2026-09/bank', $h)->assertOk()->getContent();
    expect($bank)->toContain('klaim,tambahan,potongan_lain,denda,bpjs_karyawan,thp');
});

// ------------------------------------------------------- Finance memeriksa (K4)

it('HR ditolak menyetujui draf 403', function () {
    ['h' => $h] = runSiap();
    app(HrisPayrollRunService::class)->susun(hrisMe('u-admin'), '2026-11', []);
    hrisMakeFinance('u-arif');

    test()->postJson('/api/v1/hris/payroll/run/2026-11/setuju',
        ['peran' => 'finance', 'sidik' => hrisSidikRun('2026-11')], $h)
        ->assertStatus(403)->assertJsonPath('error.code', 'forbidden');
});

it('daftar Finance kosong menolak setuju 422 finance_belum_ditunjuk', function () {
    ['h' => $h] = runSiap();
    app(HrisPayrollRunService::class)->susun(hrisMe('u-admin'), '2026-11', []);
    app(HrisSettingsService::class)->save(['finance' => []]);

    test()->postJson('/api/v1/hris/payroll/run/2026-11/setuju',
        ['peran' => 'finance', 'sidik' => hrisSidikRun('2026-11')], $h)
        ->assertStatus(422)->assertJsonPath('error.code', 'finance_belum_ditunjuk')
        ->assertJsonPath('error.message', 'Tunjuk Finance dulu di Pengaturan payroll.');
});

it('penyusun draf yang juga Finance ditolak menyetujui 403', function () {
    runSiap();
    hrisMakeFinance('u-admin');
    app(HrisPayrollRunService::class)->susun(hrisMe('u-admin'), '2026-11', []);

    $e = hrisError(fn () => app(HrisPayrollRunService::class)->setuju(hrisMe('u-admin'), '2026-11', ['peran' => 'finance', 'sidik' => hrisSidikRun('2026-11')]));
    expect($e->errorCode)->toBe('penyusun_tidak_boleh_setuju')->and($e->status)->toBe(403);
});

it('kembalikan menggugurkan persetujuan dan menyimpan catatan', function () {
    runSiap();
    app(HrisPayrollRunService::class)->susun(hrisMe('u-admin'), '2026-11', []);
    hrisSetujuFinance('2026-11');

    $run = app(HrisPayrollRunService::class)->kembalikan(hrisMe('u-arif'), '2026-11',
        ['catatan' => 'Angka bonus Fani belum lengkap']);
    expect($run)->toMatchArray(['status' => 'DRAF', 'disetujui_finance' => false,
        'catatan_finance' => 'Angka bonus Fani belum lengkap']);
    expect(HrisAudit::query()->where('aksi', 'draf_dikembalikan')->where('ref_id', '2026-11')->exists())->toBeTrue();

    // HR re-drafts: the note is consumed, Finance may approve again.
    $lagi = app(HrisPayrollRunService::class)->susun(hrisMe('u-admin'), '2026-11', []);
    expect($lagi['catatan_finance'])->toBe('');
    expect(hrisSetujuPeran('2026-11', 'finance', 'u-arif')['disetujui_finance'])->toBeTrue();
});

it('kembalikan menolak bulan terkunci 409 dan catatan kosong 422', function () {
    runSiap();
    hrisMakeFinance('u-arif');
    HrisPayrollRun::query()->create(['bulan' => '2026-10', 'status' => 'TERKUNCI']);

    $terkunci = hrisError(fn () => app(HrisPayrollRunService::class)->kembalikan(hrisMe('u-arif'), '2026-10', ['catatan' => 'x']));
    expect($terkunci->errorCode)->toBe('run_terkunci')->and($terkunci->status)->toBe(409);

    HrisPayrollRun::query()->create(['bulan' => '2026-11', 'status' => 'DRAF']);
    $kosong = hrisError(fn () => app(HrisPayrollRunService::class)->kembalikan(hrisMe('u-arif'), '2026-11', ['catatan' => '  ']));
    expect($kosong->errorCode)->toBe('validation_failed')->and($kosong->status)->toBe(422);
});

it('Finance membaca run, laporan, bank dan export tetapi tidak menulis payroll', function () {
    ['crew' => $crew, 'h' => $hf] = runSiap('u-arif');
    hrisMakeFinance('u-arif');
    $svc = app(HrisPayrollRunService::class);
    $svc->susun(hrisMe('u-admin'), '2026-11', []);
    hrisKunciRun('2026-11');

    test()->getJson('/api/v1/hris/payroll/run/2026-11', $hf)->assertOk()->assertJsonPath('data.status', 'TERKUNCI');
    test()->getJson('/api/v1/hris/payroll/laporan?bulan=2026-11', $hf)->assertOk();
    test()->get('/api/v1/hris/payroll/run/2026-11/bank', $hf)->assertOk();
    test()->get('/api/v1/hris/payroll/run/2026-11/export', $hf)->assertOk();

    test()->postJson('/api/v1/hris/payroll/run/2026-11/susun', [], $hf)->assertStatus(403);
    test()->postJson('/api/v1/hris/payroll/run/2026-11/rapel',
        ['user_id' => $crew, 'selisih' => 10000], $hf)->assertStatus(403);
    test()->putJson("/api/v1/hris/payroll/struktur/{$crew}", ['pokok' => 1], $hf)->assertStatus(403);
});

it('kru biasa ditolak di semua endpoint payroll 403', function () {
    ['crew' => $crew, 'h' => $hk] = runSiap('crew');
    hrisMakeFinance('u-arif');

    test()->getJson('/api/v1/hris/payroll/run/2026-11', $hk)->assertStatus(403);
    test()->postJson('/api/v1/hris/payroll/run/2026-11/susun', [], $hk)->assertStatus(403);
    test()->postJson('/api/v1/hris/payroll/run/2026-11/setuju',
        ['peran' => 'hr', 'sidik' => 'x'], $hk)->assertStatus(403);
    test()->postJson('/api/v1/hris/payroll/run/2026-11/kembalikan',
        ['catatan' => 'x'], $hk)->assertStatus(403);
    test()->postJson('/api/v1/hris/payroll/run/2026-11/rapel',
        ['user_id' => $crew, 'selisih' => 10000], $hk)->assertStatus(403);
    test()->getJson('/api/v1/hris/payroll/laporan?bulan=2026-11', $hk)->assertStatus(403);
    test()->get('/api/v1/hris/payroll/run/2026-11/bank', $hk)->assertStatus(403);
    test()->get('/api/v1/hris/payroll/run/2026-11/export', $hk)->assertStatus(403);
    test()->putJson("/api/v1/hris/payroll/struktur/{$crew}", ['pokok' => 1], $hk)->assertStatus(403);
});

it('bolehFinance muncul di today untuk Finance, bukan untuk HR', function () {
    ['h' => $hf] = runSiap('u-arif');
    hrisMakeFinance('u-arif');

    $fin = test()->getJson('/api/v1/hris/me/today', $hf)->assertOk()->json('data');
    expect($fin['bolehFinance'])->toBeTrue()->and($fin['bolehKelola'])->toBeFalse();
});

// ------------------------------------------------- persetujuan paralel (HR + Finance + pemilik)

function paralelSiap(): array
{
    $siap = runSiap();
    app(HrisPayrollRunService::class)->susun(hrisMe('u-admin'), '2026-11', []);
    hrisMakeFinance('u-arif');
    hrisMakeOwner('u-novi');
    hrisMakeHr('u-cindy');

    return $siap;
}

function paralelStatus(string $bulan = '2026-11'): string
{
    return strtoupper((string) HrisPayrollRun::query()->where('bulan', $bulan)->value('status'));
}

it('tiga persetujuan dalam urutan apa pun mengunci pada yang ketiga', function (array $urutan) {
    paralelSiap();
    $pelaku = ['hr' => 'u-cindy', 'finance' => 'u-arif', 'owner' => 'u-novi'];

    $hasil = [];
    foreach ($urutan as $peran) {
        $hasil[] = hrisSetujuPeran('2026-11', $peran, $pelaku[$peran]);
    }

    expect($hasil[0]['status'])->toBe('REVIEW')->and($hasil[1]['status'])->toBe('REVIEW')
        ->and($hasil[2]['status'])->toBe('TERKUNCI')
        ->and(paralelStatus())->toBe('TERKUNCI')
        ->and($hasil[2]['kunci_oleh'])->toBe(hrisMe($pelaku[$urutan[2]])['name'])
        ->and($hasil[2]['persetujuan']['hr']['oleh'])->toBe(hrisMe('u-cindy')['name'])
        ->and($hasil[2]['persetujuan']['finance']['oleh'])->toBe(hrisMe('u-arif')['name'])
        ->and($hasil[2]['persetujuan']['owner']['oleh'])->toBe(hrisMe('u-novi')['name'])
        ->and($hasil[2]['peran_saya'])->toBe([]);
    expect(HrisPayrollSlip::query()->count())->toBeGreaterThan(0);
    expect(HrisAudit::query()->where('aksi', 'draf_disetujui')->where('ref_id', '2026-11')->count())->toBe(3)
        ->and(HrisAudit::query()->where('aksi', 'run_dikunci')->where('ref_id', '2026-11')->count())->toBe(1);
})->with([
    'hr finance owner' => [['hr', 'finance', 'owner']],
    'owner hr finance' => [['owner', 'hr', 'finance']],
    'finance owner hr' => [['finance', 'owner', 'hr']],
]);

it('dua persetujuan tetap REVIEW dan tidak mengunci', function () {
    paralelSiap();
    hrisSetujuPeran('2026-11', 'hr', 'u-cindy');
    $r = hrisSetujuPeran('2026-11', 'owner', 'u-novi');

    expect($r['status'])->toBe('REVIEW')->and($r['kunci_oleh'])->toBe('')
        ->and($r['persetujuan']['finance'])->toBeNull()
        ->and(HrisPayrollSlip::query()->count())->toBe(0);
});

it('penyusun boleh menyetujui sebagai hr tetapi tidak sebagai finance atau owner', function () {
    paralelSiap();
    hrisMakeFinance('u-admin');
    $sidik = hrisSidikRun('2026-11');

    expect(hrisSetujuPeran('2026-11', 'hr', 'u-admin')['persetujuan']['hr']['oleh'])->toBe(hrisMe('u-admin')['name']);
    foreach (['finance', 'owner'] as $peran) {
        $e = hrisError(fn () => hrisSetujuPeran('2026-11', $peran, 'u-admin', $sidik));
        expect($e->errorCode)->toBe('penyusun_tidak_boleh_setuju')->and($e->status)->toBe(403);
    }
});

it('satu orang dua peran lewat dua panggilan; satu panggilan hanya satu peran', function () {
    paralelSiap();
    hrisMakeHr('u-novi');

    $satu = hrisSetujuPeran('2026-11', 'owner', 'u-novi');
    expect($satu['persetujuan']['owner'])->not->toBeNull()->and($satu['persetujuan']['hr'])->toBeNull()
        ->and($satu['status'])->toBe('REVIEW');

    $dua = hrisSetujuPeran('2026-11', 'hr', 'u-novi');
    expect($dua['persetujuan']['hr']['oleh'])->toBe($dua['persetujuan']['owner']['oleh'])
        ->and($dua['persetujuan']['finance'])->toBeNull()->and($dua['status'])->toBe('REVIEW');

    $tiga = hrisSetujuPeran('2026-11', 'finance', 'u-arif');
    expect($tiga['status'])->toBe('TERKUNCI');
});

it('sidik usang ditolak 409 sidik_berubah dan tidak menyimpan apa pun', function () {
    ['h' => $h] = paralelSiap();
    $sidik = hrisSidikRun('2026-11');

    test()->postJson('/api/v1/hris/payroll/run/2026-11/setuju', ['peran' => 'hr', 'sidik' => 'usang'], $h)
        ->assertStatus(409)->assertJsonPath('error.code', 'sidik_berubah')
        ->assertJsonPath('error.message', 'Draf sudah berubah. Muat ulang lalu tinjau lagi.');
    test()->postJson('/api/v1/hris/payroll/run/2026-11/setuju', ['peran' => 'hr'], $h)->assertStatus(422);
    expect(paralelStatus())->toBe('DRAF');

    test()->postJson('/api/v1/hris/payroll/run/2026-11/setuju', ['peran' => 'hr', 'sidik' => $sidik], $h)
        ->assertOk()->assertJsonPath('data.persetujuan.hr.oleh', hrisMe('u-admin')['name'])
        ->assertJsonPath('data.status', 'REVIEW');
});

it('susun ulang dengan input berubah menggugurkan ketiga persetujuan', function () {
    ['crew' => $crew] = paralelSiap();
    hrisSetujuPeran('2026-11', 'hr', 'u-cindy');
    hrisSetujuPeran('2026-11', 'finance', 'u-arif');
    $sidik = hrisSidikRun('2026-11');

    $r = app(HrisPayrollRunService::class)->susun(hrisMe('u-admin'), '2026-11',
        ['baris' => [['user_id' => $crew, 'hadir' => 20]]]);

    expect($r['sidik_draf'])->not->toBe($sidik)->and($r['status'])->toBe('DRAF')
        ->and($r['persetujuan'])->toBe(['hr' => null, 'finance' => null, 'owner' => null])
        ->and($r['disetujui_finance'])->toBeFalse();
    expect(HrisAudit::query()->where('aksi', 'persetujuan_gugur')->where('ref_id', '2026-11')->count())->toBe(1);

    // The same inputs keep the approvals (sidik unchanged).
    hrisSetujuPeran('2026-11', 'owner', 'u-novi');
    $sama = app(HrisPayrollRunService::class)->susun(hrisMe('u-admin'), '2026-11',
        ['baris' => [['user_id' => $crew, 'hadir' => 20]]]);
    expect($sama['persetujuan']['owner'])->not->toBeNull()->and($sama['status'])->toBe('REVIEW');
});

it('kembalikan oleh finance atau pemilik menggugurkan semua persetujuan', function () {
    paralelSiap();
    hrisSetujuPeran('2026-11', 'hr', 'u-cindy');
    hrisSetujuPeran('2026-11', 'owner', 'u-novi');

    $r = app(HrisPayrollRunService::class)->kembalikan(hrisMe('u-novi'), '2026-11',
        ['catatan' => 'Cek lagi', 'peran' => 'owner']);
    expect($r['status'])->toBe('DRAF')->and($r['catatan_finance'])->toBe('Cek lagi')
        ->and($r['persetujuan'])->toBe(['hr' => null, 'finance' => null, 'owner' => null]);
    expect(HrisAudit::query()->where('aksi', 'draf_dikembalikan')->where('ref_id', '2026-11')->exists())->toBeTrue();

    hrisSetujuPeran('2026-11', 'finance', 'u-arif');
    $f = app(HrisPayrollRunService::class)->kembalikan(hrisMe('u-arif'), '2026-11', ['catatan' => 'Salah']);
    expect($f['status'])->toBe('DRAF')->and($f['persetujuan']['finance'])->toBeNull();

    // HR that is neither finance nor owner may not return it.
    $e = hrisError(fn () => app(HrisPayrollRunService::class)->kembalikan(hrisMe('u-cindy'), '2026-11', ['catatan' => 'x']));
    expect($e->errorCode)->toBe('forbidden')->and($e->status)->toBe(403);
});

it('persetujuan ketiga dengan antrean lembur tidak kosong ditolak dan tidak tersimpan', function () {
    ['crew' => $crew] = runSiap();
    hrisMakeFinance('u-arif');
    hrisMakeOwner('u-novi');
    app(HrisPayrollRunService::class)->susun(hrisMe('u-admin'), '2026-11', []);
    app(HrisLemburService::class)->create(hrisMe($crew), [
        'tanggal' => '2026-11-05', 'mulai' => '18:00', 'selesai' => '19:00',
        'alasan' => 'tutup kasir', 'pra_setuju' => true,
    ]);
    hrisSetujuPeran('2026-11', 'finance', 'u-arif');
    hrisSetujuPeran('2026-11', 'owner', 'u-novi');

    $e = hrisError(fn () => hrisSetujuPeran('2026-11', 'hr', 'u-admin'));
    expect($e->errorCode)->toBe('antrean_belum_kosong')->and($e->status)->toBe(422);

    $run = HrisPayrollRun::query()->where('bulan', '2026-11')->firstOrFail();
    expect(strtoupper((string) $run->status))->toBe('REVIEW')
        ->and($run->setuju_hr_at)->toBeNull()->and($run->setuju_hr_oleh)->toBeNull()
        ->and(HrisPayrollSlip::query()->count())->toBe(0)
        ->and(HrisAudit::query()->where('aksi', 'run_dikunci')->exists())->toBeFalse()
        ->and(HrisAudit::query()->where('aksi', 'draf_disetujui')->where('ref_id', '2026-11')->count())->toBe(2);
});

it('persetujuan ganda untuk peran yang sama idempoten', function () {
    ['h' => $h] = paralelSiap();
    $a = hrisSetujuPeran('2026-11', 'finance', 'u-arif');
    $b = hrisSetujuPeran('2026-11', 'finance', 'u-arif');
    expect($b['persetujuan']['finance'])->toBe($a['persetujuan']['finance']);
    expect(HrisAudit::query()->where('aksi', 'draf_disetujui')->where('ref_id', '2026-11')->count())->toBe(1);

    // Another finance person re-approving does not overwrite the first.
    hrisMakeFinance('u-cindy');
    $c = hrisSetujuPeran('2026-11', 'finance', 'u-cindy');
    expect($c['persetujuan']['finance']['oleh'])->toBe(hrisMe('u-arif')['name']);

    test()->postJson('/api/v1/hris/payroll/run/2026-11/setuju',
        ['peran' => 'hr', 'sidik' => hrisSidikRun('2026-11')], $h)->assertOk();
    test()->postJson('/api/v1/hris/payroll/run/2026-11/setuju',
        ['peran' => 'hr', 'sidik' => hrisSidikRun('2026-11')], $h)->assertOk()->assertJsonPath('data.status', 'REVIEW');
});

it('route kunci lama sudah hilang', function () {
    ['h' => $h] = paralelSiap();
    $r = test()->postJson('/api/v1/hris/payroll/run/2026-11/kunci', [], $h);
    expect($r->status())->toBeIn([404, 405]);
});

it('GET run memuat persetujuan dan peran_saya tanpa peran penyusun yang terlarang', function () {
    ['h' => $h] = paralelSiap();
    $d = test()->getJson('/api/v1/hris/payroll/run/2026-11', $h)->assertOk()->json('data');

    // u-admin drafted: HR yes, owner (superadmin) and finance are barred for the drafter.
    expect($d['peran_saya'])->toBe(['hr'])
        ->and($d['persetujuan'])->toBe(['hr' => null, 'finance' => null, 'owner' => null]);

    hrisSetujuPeran('2026-11', 'hr', 'u-cindy');
    $d = test()->getJson('/api/v1/hris/payroll/run/2026-11', $h)->assertOk()->json('data');
    expect($d['peran_saya'])->toBe([])->and($d['persetujuan']['hr']['oleh'])->toBe(hrisMe('u-cindy')['name'])
        ->and($d['persetujuan']['hr']['at'])->toBeString();
});

// ------------------------------------------------- perhatian payroll (paralel)

function perhatianPayroll(string $uid): ?array
{
    $semua = app(HrisPerhatianService::class)->untuk(hrisMe($uid));

    return collect($semua)->first(fn ($i) => in_array($i['kode'], ['draf_gaji_menunggu', 'draf_gaji_dikembalikan'], true));
}

it('perhatian payroll: Finance dan Owner diingatkan, hitungan persetujuan ikut naik', function () {
    paralelSiap();

    $fin = perhatianPayroll('u-arif');
    expect($fin['kode'])->toBe('draf_gaji_menunggu')
        ->and($fin['judul'])->toBe('Draf gaji November menunggu persetujuan Anda')
        ->and($fin['pesan'])->toBe('Setujui sebagai Finance, atau kembalikan ke HR. Sudah 0 dari 3 persetujuan.')
        ->and($fin['layar'])->toBe('/kelola/payroll/run?bulan=2026-11')
        ->and($fin['tingkat'])->toBe('penting');

    hrisSetujuPeran('2026-11', 'finance', 'u-arif');

    expect(perhatianPayroll('u-arif'))->toBeNull();
    $owner = perhatianPayroll('u-novi');
    expect($owner['kode'])->toBe('draf_gaji_menunggu')
        ->and($owner['pesan'])->toBe('Setujui sebagai HR dan Owner, atau kembalikan ke HR. Sudah 1 dari 3 persetujuan.');
    // The owner is a superadmin, so also counts as HR (same rule as peran_saya).
});

it('perhatian payroll: HR bukan penyusun hanya ditawari peran HR tanpa kembalikan', function () {
    paralelSiap();

    expect(perhatianPayroll('u-cindy')['pesan'])->toBe('Setujui sebagai HR. Sudah 0 dari 3 persetujuan.');
});

it('perhatian payroll: penyusun hanya pernah ditawari HR', function () {
    paralelSiap();

    $adm = perhatianPayroll('u-admin');
    expect($adm['pesan'])->toStartWith('Setujui sebagai HR.')->not->toContain('Finance')->not->toContain('Owner')
        ->not->toContain('kembalikan');

    hrisSetujuPeran('2026-11', 'hr', 'u-admin');
    expect(perhatianPayroll('u-admin'))->toBeNull();
});

it('perhatian payroll: draf dikembalikan Owner hanya sampai ke HR', function () {
    paralelSiap();
    app(HrisPayrollRunService::class)->kembalikan(hrisMe('u-novi'), '2026-11', ['catatan' => 'Cek bonus Fani']);

    foreach (['u-admin', 'u-cindy', 'u-novi'] as $uid) {
        $hr = perhatianPayroll($uid);
        expect($hr['kode'])->toBe('draf_gaji_dikembalikan')
            ->and($hr['judul'])->toBe('Draf gaji November dikembalikan')
            ->and($hr['pesan'])->toBe('Catatan: Cek bonus Fani')
            ->and($hr['tingkat'])->toBe('penting');
    }
    // Finance is not HR, so it gets nothing; the owner (a superadmin) counts as HR and is covered above.
    expect(perhatianPayroll('u-arif'))->toBeNull();
});

it('perhatian payroll: run terkunci tidak memunculkan apa pun', function () {
    paralelSiap();
    hrisKunciRun('2026-11');

    foreach (['u-admin', 'u-cindy', 'u-arif', 'u-novi'] as $uid) {
        expect(perhatianPayroll($uid))->toBeNull();
    }
});

it('rekening, PTKP, dan flag pajak tunjangan masuk sidik: berubah setelah persetujuan menolak kunci', function (array $ubah) {
    ['crew' => $crew] = paralelSiap();
    hrisSetujuPeran('2026-11', 'hr', 'u-cindy');
    hrisSetujuPeran('2026-11', 'finance', 'u-arif');
    $sidik = hrisSidikRun('2026-11');
    $struktur = app(HrisPayrollStrukturService::class);
    $struktur->simpanStruktur($crew, $ubah + ['pokok' => 3000000, 'bank_nama' => 'BCA', 'bank_no' => '1234567890'], 'test');

    $e = hrisError(fn () => hrisSetujuPeran('2026-11', 'owner', 'u-novi', $sidik));

    expect($e->errorCode)->toBe('sidik_berubah')
        ->and(paralelStatus())->toBe('REVIEW');
})->with([
    'bank_no' => [['bank_no' => '9999999999']],
    'bank_nama' => [['bank_nama' => 'BNI']],
    'ptkp' => [['ptkp' => 'K/1']],
]);

it('flag kena_pajak tunjangan masuk sidik tanpa mengubah nominal', function () {
    ['crew' => $crew] = paralelSiap();
    $struktur = app(HrisPayrollStrukturService::class);
    $tanggal = fn (bool $kena) => $struktur->simpanStruktur($crew, ['pokok' => 3000000, 'bank_nama' => 'BCA',
        'bank_no' => '1234567890', 'tunjangan' => [['nama' => 'Jabatan', 'nominal' => 100000, 'kena_pajak' => $kena, 'kena_bpjs' => true]]], 'test');
    $tanggal(true);
    $a = app(HrisPayrollRunService::class)->susun(hrisMe('u-admin'), '2026-11', [])['sidik_draf'];
    $tanggal(false);
    $b = app(HrisPayrollRunService::class)->susun(hrisMe('u-admin'), '2026-11', [])['sidik_draf'];

    expect($b)->not->toBe($a);
});

it('dua item kompensasi cuti satu orang memotong saldo sekali per item (3 + 3 = 6)', function () {
    ['crew' => $crew, 'h' => $h] = runSiap();
    $saldo = app(HrisBalanceService::class);
    $saldo->adjust('test', $crew, 'CUTI', 10 - $saldo->saldo($crew, 'CUTI'), 'Saldo uji');

    test()->postJson('/api/v1/hris/payroll/run/2026-09/susun', ['baris' => [['user_id' => $crew, 'tambahan' => [
        ['nama' => 'Kompensasi A', 'nominal' => 100000, 'kompensasi_cuti_hari' => 3],
        ['nama' => 'Kompensasi B', 'nominal' => 100000, 'kompensasi_cuti_hari' => 3],
    ]]]], $h)->assertOk();
    hrisSetujuFinance('2026-09');
    hrisKunciHttp('2026-09', $h)->assertOk();

    expect($saldo->saldo($crew, 'CUTI'))->toBe(4);
});

it('serves the run one page at a time with names and columns for every row', function () {
    ['crew' => $crew, 'h' => $h] = runSiap();
    $penuh = test()->getJson('/api/v1/hris/payroll/run/2026-11', $h)->assertOk()->json('data');

    $hal = test()->getJson('/api/v1/hris/payroll/run/2026-11?page=1&per_page=1', $h)->assertOk()->json();
    expect($hal['data']['baris'])->toHaveCount(1)
        ->and($hal['data']['total_thp'])->toBe($penuh['total_thp'])
        ->and($hal['meta']['total'])->toBe(count($penuh['baris']))
        ->and(array_column($hal['meta']['kru'], 'user_id'))->toContain($crew)
        ->and($hal['meta']['kolom'])->toHaveKeys(['komponen', 'lembur', 'bpjs', 'tanpa_jadwal']);

    test()->getJson('/api/v1/hris/payroll/run/2026-11?page=2&per_page=100', $h)->assertOk()->assertJsonCount(0, 'data.baris');
    test()->getJson('/api/v1/hris/payroll/run/2026-11?per_page=101', $h)->assertStatus(422);
});
