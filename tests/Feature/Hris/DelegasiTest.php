<?php

use App\Auth\AccountRepository;
use App\Modules\Hris\Models\HrisAudit;
use App\Modules\Hris\Models\HrisDelegasi;
use App\Modules\Hris\Models\HrisIzinPolicy;
use App\Modules\Hris\Models\HrisLembur;
use App\Modules\Hris\Models\HrisPengajuan;
use App\Modules\Hris\Services\HrisBalanceService;
use App\Modules\Hris\Services\HrisDelegasiService;
use App\Modules\Hris\Services\HrisImporKaryawanService;
use App\Modules\Hris\Services\HrisKoreksiAbsenService;
use App\Modules\Hris\Services\HrisLemburService;
use App\Modules\Hris\Services\HrisMasterBawaan;
use App\Modules\Hris\Services\HrisPayrollStrukturService;
use App\Modules\Hris\Services\HrisPerhatianService;
use App\Modules\Hris\Services\HrisRequestService;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Http;

require_once __DIR__.'/helpers.php';

/*
 * F12: approval delegation while a Kepala Divisi is away. u-arif heads bar,
 * u-yuzaalfarel is bar crew, u-ayunita is the wakil (floor crew). One
 * HTTP identity per test; other actors go through the services.
 */

const DLG_KEPALA = 'u-arif';
const DLG_WAKIL = 'u-ayunita';
const DLG_CREW = 'u-yuzaalfarel';

function dlgSiap(): void
{
    Http::fake();
    hrisSettings();
    app(HrisImporKaryawanService::class)->impor('test');
    app(HrisMasterBawaan::class)->pastikan();
}

function dlgTgl(int $hari = 0): string
{
    return CarbonImmutable::parse(hrisToday())->addDays($hari)->format('Y-m-d');
}

/** @param array<string,mixed> $over */
function dlgBuat(array $over = []): array
{
    return app(HrisDelegasiService::class)->buat($over + [
        'divisi' => 'bar', 'kepala_user_id' => DLG_KEPALA, 'wakil_user_id' => DLG_WAKIL,
        'mulai' => dlgTgl(0), 'sampai' => dlgTgl(5), 'alasan' => 'Cuti tahunan',
    ], 'HR Uji');
}

function dlgHr(): array
{
    hrisMakeHr('u-admin');

    return ['Authorization' => 'Bearer '.hrisToken('u-admin')];
}

function dlgWakil(): array
{
    return ['Authorization' => 'Bearer '.hrisToken(DLG_WAKIL)];
}

/** An approved leave of the head that covers today (the safety-net trigger). */
function dlgKepalaCuti(int $dari = -1, int $sampai = 2, string $uid = DLG_KEPALA, string $jenis = 'CUTI'): HrisPengajuan
{
    return HrisPengajuan::query()->create([
        'user_id' => $uid, 'jenis' => $jenis, 'tgl_mulai' => dlgTgl($dari), 'tgl_selesai' => dlgTgl($sampai),
        'hari' => $sampai - $dari + 1, 'alasan' => 'Cuti uji', 'status' => HrisPengajuan::DISETUJUI,
    ]);
}

function dlgCuti(string $uid = DLG_CREW): HrisPengajuan
{
    app(HrisBalanceService::class)->adjust('test', $uid, 'CUTI', 12, 'Saldo awal Talenta');

    return app(HrisRequestService::class)->create(hrisMe($uid),
        ['jenis' => 'CUTI', 'dari' => '2026-11-02', 'sampai' => '2026-11-02', 'alasan' => 'Keluarga']);
}

// ------------------------------------------------------------ HR-only CRUD

it('lets HR create, list, filter and cancel a delegation', function () {
    dlgSiap();
    $h = dlgHr();

    $d = test()->postJson('/api/v1/hris/kelola/delegasi', [
        'divisi' => 'bar', 'kepala_user_id' => DLG_KEPALA, 'wakil_user_id' => DLG_WAKIL,
        'mulai' => dlgTgl(0), 'sampai' => dlgTgl(3), 'alasan' => 'Cuti'], $h)->assertCreated()->json('data');
    expect($d)->toMatchArray(['divisi' => 'bar', 'kepala_user_id' => DLG_KEPALA, 'wakil_user_id' => DLG_WAKIL,
        'status' => 'AKTIF', 'dibuat_oleh' => 'Admin'])
        ->and($d['divisi_nama'])->not->toBe('')->and($d['kepala_nama'])->not->toBe('');

    expect(test()->getJson('/api/v1/hris/kelola/delegasi?status=aktif', $h)->assertOk()->json('data.0.id'))->toBe($d['id']);
    expect(test()->getJson('/api/v1/hris/kelola/delegasi?status=mendatang', $h)->assertOk()->json('data'))->toBe([]);
    expect(test()->getJson('/api/v1/hris/kelola/delegasi?divisi=kitchen', $h)->assertOk()->json('data'))->toBe([]);
    test()->getJson('/api/v1/hris/kelola/delegasi?status=ngawur', $h)->assertStatus(422);

    $kepala = test()->getJson('/api/v1/hris/kelola/delegasi/kepala', $h)->assertOk()->json('data');
    $bar = collect($kepala)->firstWhere('divisi', 'bar');
    expect(collect($bar['kepala'])->pluck('user_id')->all())->toContain(DLG_KEPALA)
        ->and($bar['kepala'][0])->toHaveKeys(['cuti_hari_ini', 'cuti_mendatang'])
        ->and(collect($bar['delegasi_aktif'])->pluck('id')->all())->toContain($d['id']);

    $b = test()->postJson("/api/v1/hris/kelola/delegasi/{$d['id']}/batal", ['alasan' => 'Batal cuti'], $h)
        ->assertOk()->json('data');
    expect($b['status'])->toBe('DIBATALKAN')->and($b['alasan_batal'])->toBe('Batal cuti');
    test()->postJson("/api/v1/hris/kelola/delegasi/{$d['id']}/batal", [], $h)
        ->assertStatus(409)->assertJsonPath('error.code', 'delegasi_dibatalkan');
    expect(HrisAudit::query()->whereIn('aksi', ['delegasi_dibuat', 'delegasi_dibatalkan'])->count())->toBe(2);
});

it('refuses every delegation endpoint to non-HR', function (string $uid) {
    dlgSiap();
    if ($uid === 'u-pengelola') {
        $uid = DLG_WAKIL;
        app(AccountRepository::class)->grantAdmin($uid, 'jadwal');
    }
    $h = ['Authorization' => 'Bearer '.hrisToken($uid)];
    $d = dlgBuat();

    test()->getJson('/api/v1/hris/kelola/delegasi', $h)->assertStatus(403);
    test()->getJson('/api/v1/hris/kelola/delegasi/kepala', $h)->assertStatus(403);
    test()->postJson('/api/v1/hris/kelola/delegasi', ['divisi' => 'bar'], $h)->assertStatus(403);
    test()->postJson("/api/v1/hris/kelola/delegasi/{$d['id']}/batal", [], $h)->assertStatus(403);
})->with([DLG_KEPALA, DLG_CREW, 'u-pengelola']);

// -------------------------------------------------------------- validation

it('validates a delegation', function () {
    dlgSiap();

    dlgBuat();
    expect(hrisError(fn () => dlgBuat(['mulai' => dlgTgl(3), 'sampai' => dlgTgl(8)]))->errorCode)->toBe('delegasi_tumpang_tindih');
    // Another window right after is fine; so is an adjacent day-before? (no overlap).
    expect(dlgBuat(['mulai' => dlgTgl(6), 'sampai' => dlgTgl(8)])['status'])->toBe('AKAN_DATANG');

    expect(hrisError(fn () => dlgBuat(['kepala_user_id' => DLG_WAKIL, 'wakil_user_id' => DLG_CREW]))->errorCode)
        ->toBe('bukan_kepala_divisi');
    expect(hrisError(fn () => dlgBuat(['divisi' => 'tidak-ada']))->errorCode)->toBe('validation_failed');
    expect(hrisError(fn () => dlgBuat(['wakil_user_id' => DLG_KEPALA, 'mulai' => dlgTgl(20), 'sampai' => dlgTgl(21)]))->getMessage())
        ->toContain('tidak boleh sama');
    expect(hrisError(fn () => dlgBuat(['wakil_user_id' => 'u-tidak-ada', 'mulai' => dlgTgl(20), 'sampai' => dlgTgl(21)]))->errorCode)
        ->toBe('karyawan_nonaktif');
    expect(hrisError(fn () => dlgBuat(['mulai' => dlgTgl(20), 'sampai' => dlgTgl(80)]))->getMessage())->toContain('60 hari');
    expect(hrisError(fn () => dlgBuat(['mulai' => dlgTgl(30), 'sampai' => dlgTgl(29)]))->getMessage())->toContain('sebelum');
    expect(hrisError(fn () => dlgBuat(['mulai' => dlgTgl(-9), 'sampai' => dlgTgl(-5)]))->errorCode)->toBe('validation_failed');
    expect(hrisError(fn () => dlgBuat(['mulai' => dlgTgl(20), 'sampai' => dlgTgl(21), 'alasan' => '']))->getMessage())->toContain('Alasan');
    expect(hrisError(fn () => dlgBuat(['mulai' => dlgTgl(20), 'sampai' => dlgTgl(21), 'alasan' => str_repeat('a', 201)]))->getMessage())->toContain('200');
    // Exactly 60 days (inclusive) is allowed.
    expect(dlgBuat(['mulai' => dlgTgl(40), 'sampai' => dlgTgl(99)])['status'])->toBe('AKAN_DATANG');
});

// ----------------------------------------------------------- cuti decision

it('lets the wakil decide the Kepala step only inside the window and records mewakili', function () {
    dlgSiap();
    $req = dlgCuti();
    $svc = app(HrisRequestService::class);

    // Before any delegation the wakil is just crew.
    expect(hrisError(fn () => $svc->decide(hrisMe(DLG_WAKIL), $req->fresh(), 'DISETUJUI', 'ok'))->status)->toBe(403);
    // A delegation that starts tomorrow does not help today.
    $depan = dlgBuat(['mulai' => dlgTgl(1), 'sampai' => dlgTgl(3)]);
    expect(hrisError(fn () => $svc->decide(hrisMe(DLG_WAKIL), $req->fresh(), 'DISETUJUI', 'ok'))->status)->toBe(403);
    HrisDelegasi::query()->findOrFail($depan['id'])->update(['dibatalkan_at' => now()]);

    $d = dlgBuat();
    $h = dlgWakil();
    $r = test()->postJson("/api/v1/hris/requests/{$req->id}/decision", ['status' => 'DISETUJUI', 'nota' => 'ok'], $h)
        ->assertOk()->json('data');
    expect($r['status'])->toBe('MENUNGGU_HRD')->and($r['head_oleh'])->not->toBe('');
    expect(HrisPengajuan::query()->find($req->id)->head_oleh_id)->toBe(DLG_WAKIL);
    $audit = HrisAudit::query()->where('aksi', 'pengajuan_diputus_kepala')->where('ref_id', $req->id)->first();
    expect($audit->data['mewakili_id'])->toBe(DLG_KEPALA)->and($audit->data['mewakili'])->not->toBe('');
    expect($d['id'])->not->toBe('');
});

it('exposes mewakili on the tahapan of a policy request and honours cancel and expiry', function () {
    dlgSiap();
    $p = HrisIzinPolicy::query()->create(['divisi_id' => null, 'jenis' => 'CUTI', 'nama' => 'Default cuti', 'aktif' => true, 'prioritas' => 0]);
    foreach ([['KEPALA_DIVISI'], ['HR']] as $no => $t) {
        $p->tahapan()->create(['urutan' => $no + 1, 'peran' => $t[0], 'aturan' => 'SATU_CUKUP', 'min_hari' => null]);
    }
    $req = dlgCuti();
    $svc = app(HrisRequestService::class);
    $d = dlgBuat();

    $dibatal = HrisDelegasi::query()->findOrFail($d['id']);
    app(HrisDelegasiService::class)->batal($d['id'], 'x', 'HR Uji');
    expect(hrisError(fn () => $svc->decide(hrisMe(DLG_WAKIL), $req->fresh(), 'DISETUJUI', 'ok'))->status)->toBe(403);
    expect($dibatal->fresh()->dibatalkan_at)->not->toBeNull();

    $baru = dlgBuat();
    HrisDelegasi::query()->findOrFail($baru['id'])->update(['sampai' => dlgTgl(-1), 'mulai' => dlgTgl(-3)]);
    expect(hrisError(fn () => $svc->decide(hrisMe(DLG_WAKIL), $req->fresh(), 'DISETUJUI', 'ok'))->status)->toBe(403);

    dlgBuat(['mulai' => dlgTgl(0), 'sampai' => dlgTgl(2)]);
    $row = $svc->decide(hrisMe(DLG_WAKIL), $req->fresh(), 'DISETUJUI', 'ok');
    $tahap = $svc->shape($row->loadMissing('tahapan'))['tahapan'][0];
    expect($tahap['peran'])->toBe('KEPALA_DIVISI')->and($tahap['oleh_id'])->toBe(DLG_WAKIL)
        ->and($tahap['mewakili_id'])->toBe(DLG_KEPALA)->and($tahap['mewakili'])->not->toBe('');
    // The HR step carries no mewakili.
    expect($svc->shape($row->fresh()->loadMissing('tahapan'))['tahapan'][1]['mewakili'])->toBeNull();
});

it('never lets a wakil decide their own request or the represented Kepala request', function () {
    dlgSiap();
    dlgBuat();
    app(HrisBalanceService::class)->adjust('test', DLG_KEPALA, 'CUTI', 12, 'Saldo awal Talenta');
    app(HrisBalanceService::class)->adjust('test', DLG_WAKIL, 'CUTI', 12, 'Saldo awal Talenta');
    $kepala = app(HrisRequestService::class)->create(hrisMe(DLG_KEPALA),
        ['jenis' => 'CUTI', 'dari' => '2026-11-02', 'sampai' => '2026-11-02', 'alasan' => 'Cuti kepala']);
    $sendiri = app(HrisRequestService::class)->create(hrisMe(DLG_WAKIL),
        ['jenis' => 'CUTI', 'dari' => '2026-11-03', 'sampai' => '2026-11-03', 'alasan' => 'Cuti wakil']);
    $h = dlgWakil();

    test()->postJson("/api/v1/hris/requests/{$sendiri->id}/decision", ['status' => 'DISETUJUI'], $h)->assertStatus(403);
    test()->postJson("/api/v1/hris/requests/{$kepala->id}/decision", ['status' => 'DISETUJUI'], $h)->assertStatus(403);
    $antre = test()->getJson('/api/v1/hris/tim/persetujuan', $h)->assertOk()->json('data.pengajuan');
    expect(array_column($antre, 'id'))->not->toContain($kepala->id)->not->toContain($sendiri->id);
});

it('shows the wakil the queue of the delegated Divisi and nothing more', function () {
    dlgSiap();
    $req = dlgCuti();
    $koreksi = app(HrisKoreksiAbsenService::class)->ajukan(hrisMe(DLG_CREW),
        ['tanggal_kerja' => date('Y-m-d', strtotime(hrisToday().' -1 day')), 'arah' => 'PULANG', 'jam' => '18:05',
            'alasan' => 'Lupa clock-out uji', 'idempotency_key' => 'dlg-k1']);
    $h = dlgWakil();

    $kosong = test()->getJson('/api/v1/hris/tim/persetujuan', $h)->assertOk()->json('data');
    expect($kosong['pengajuan'])->toBe([])->and($kosong['koreksi'])->toBe([]);

    dlgBuat();
    $antre = test()->getJson('/api/v1/hris/tim/persetujuan', $h)->assertOk()->json('data');
    expect(array_column($antre['pengajuan'], 'id'))->toBe([$req->id])
        ->and(array_column($antre['koreksi'], 'id'))->toBe([$koreksi['id']]);

    $putus = test()->postJson("/api/v1/hris/tim/koreksi-absen/{$koreksi['id']}/putuskan",
        ['status' => 'DISETUJUI', 'catatan' => 'Sesuai', 'berubah' => $koreksi['berubah']], $h)->assertOk()->json('data');
    expect($putus['status'])->toBe('DISETUJUI');
    $audit = HrisAudit::query()->where('aksi', 'koreksi_absen_disetujui')->where('ref_id', $koreksi['id'])->first();
    expect($audit->data['mewakili_id'])->toBe(DLG_KEPALA);

    // The represented Kepala's own correction stays with HR.
    $lain = app(HrisKoreksiAbsenService::class)->ajukan(hrisMe(DLG_KEPALA),
        ['tanggal_kerja' => date('Y-m-d', strtotime(hrisToday().' -2 day')), 'arah' => 'PULANG', 'jam' => '18:05',
            'alasan' => 'Lupa clock-out kepala', 'idempotency_key' => 'dlg-k2']);
    test()->postJson("/api/v1/hris/tim/koreksi-absen/{$lain['id']}/putuskan",
        ['status' => 'DISETUJUI', 'berubah' => $lain['berubah']], $h)->assertStatus(403);
});

it('lets the wakil decide a lembur Kepala step and lists it', function () {
    dlgSiap();
    app(HrisPayrollStrukturService::class)->simpanPengaturan(
        ['tarifLemburJam' => 15000, 'maksLemburJamHari' => 4, 'jabatanEligible' => []], 'test');
    $row = app(HrisLemburService::class)->create(hrisMe(DLG_CREW), [
        'tanggal' => '2026-11-05', 'mulai' => '18:00', 'selesai' => '20:00',
        'alasan' => 'Kebut event malam', 'pra_setuju' => true]);
    $h = dlgWakil();

    test()->postJson("/api/v1/hris/lembur/{$row->id}/kepala", ['status' => 'DISETUJUI'], $h)->assertStatus(403);
    dlgBuat();
    $daftar = test()->getJson('/api/v1/hris/lembur?bulan=2026-11', $h)->assertOk()->json('data');
    expect(array_column($daftar, 'id'))->toContain($row->id);
    test()->postJson("/api/v1/hris/lembur/{$row->id}/kepala", ['status' => 'DISETUJUI'], $h)
        ->assertOk()->assertJsonPath('data.status', HrisLemburService::MENUNGGU_HR);
    $audit = HrisAudit::query()->where('aksi', 'lembur_diputus_kepala')->where('ref_id', $row->id)->first();
    expect($audit->data['mewakili_id'])->toBe(DLG_KEPALA);
    expect(HrisLembur::query()->find($row->id)->status)->toBe(HrisLemburService::MENUNGGU_HR);
});

// ------------------------------------------------------------- read scope

it('gives the wakil no read scope and exposes mewakili on me/today', function () {
    dlgSiap();
    $h = dlgWakil();
    expect(test()->getJson('/api/v1/hris/me/today', $h)->assertOk()->json('data.mewakili'))->toBe([]);
    test()->getJson('/api/v1/hris/queue', $h)->assertStatus(403);
    dlgBuat(['sampai' => dlgTgl(4)]);

    $today = test()->getJson('/api/v1/hris/me/today', $h)->assertOk()->json('data');
    expect($today['lingkup'])->toBe('sendiri')
        ->and($today['mewakili'])->toHaveCount(1)
        ->and($today['mewakili'][0])->toMatchArray(['divisi' => 'bar', 'sampai' => dlgTgl(4)])
        ->and($today['mewakili'][0]['kepala_nama'])->not->toBe('')->and($today['mewakili'][0]['divisi_nama'])->not->toBe('');

    // The punch queue opens for the delegated Divisi only.
    test()->getJson('/api/v1/hris/queue', $h)->assertOk();
    $tgl = hrisToday();
    // A foreign user's rows are never opened: riwayat 403s.
    test()->getJson('/api/v1/hris/riwayat?bulan='.substr($tgl, 0, 7).'&user='.DLG_CREW, $h)->assertStatus(403);
    test()->getJson('/api/v1/hris/kelola/karyawan', $h)->assertStatus(403);
    test()->getJson('/api/v1/hris/kelola/rekap?bulan='.substr($tgl, 0, 7), $h)->assertStatus(403);
});

// ------------------------------------------------------------- safety net

it('lets HR take the Kepala step when every head is on approved leave and nobody covers', function () {
    dlgSiap();
    dlgKepalaCuti();
    $req = dlgCuti();
    $svc = app(HrisRequestService::class);
    expect($svc->antreanKepala(hrisMe(DLG_KEPALA)))->not->toBeEmpty();

    $h = dlgHr();
    $r = test()->postJson("/api/v1/hris/requests/{$req->id}/decision", ['status' => 'DISETUJUI', 'nota' => 'HR ganti'], $h)
        ->assertOk()->json('data');
    expect($r['status'])->toBe('MENUNGGU_HRD');
});

it('keeps HR out of the Kepala step when a wakil covers the head on leave', function () {
    dlgSiap();
    dlgKepalaCuti();
    dlgBuat();
    $req = dlgCuti();

    test()->postJson("/api/v1/hris/requests/{$req->id}/decision", ['status' => 'DISETUJUI'], dlgHr())->assertStatus(403);
    expect(app(HrisRequestService::class)->decide(hrisMe(DLG_WAKIL), $req->fresh(), 'DISETUJUI', 'ok')->status)
        ->toBe('MENUNGGU_HRD');
});

it('keeps HR out of the Kepala step while the head is available', function () {
    dlgSiap();
    $req = dlgCuti();
    test()->postJson("/api/v1/hris/requests/{$req->id}/decision", ['status' => 'DISETUJUI'], dlgHr())->assertStatus(403);
    // Leave that is over, still pending or not CUTI/PH/IZIN-approved does not count.
    dlgKepalaCuti(-5, -2);
    expect(app(HrisRequestService::class)->antreanKepala(hrisMe(DLG_KEPALA)))->toHaveCount(1);
});

it('lets HR take a koreksi absen of a head-less-by-leave Divisi', function () {
    dlgSiap();
    dlgKepalaCuti(-1, 1, DLG_KEPALA, 'PH');
    $koreksi = app(HrisKoreksiAbsenService::class)->ajukan(hrisMe(DLG_CREW),
        ['tanggal_kerja' => date('Y-m-d', strtotime(hrisToday().' -1 day')), 'arah' => 'PULANG', 'jam' => '18:05',
            'alasan' => 'Lupa clock-out uji', 'idempotency_key' => 'dlg-k3']);

    test()->postJson("/api/v1/hris/kelola/koreksi-absen/{$koreksi['id']}/putuskan",
        ['status' => 'DISETUJUI', 'berubah' => $koreksi['berubah']], dlgHr())->assertOk();
});

// --------------------------------------------------------------- perhatian

it('tells the wakil, and only the wakil, about the delegation', function () {
    dlgSiap();
    dlgBuat(['sampai' => dlgTgl(4)]);
    $kode = fn (string $uid) => array_column(app(HrisPerhatianService::class)->untuk(hrisMe($uid)), 'kode');

    expect($kode(DLG_WAKIL))->toContain('mewakili_kepala');
    expect($kode(DLG_CREW))->not->toContain('mewakili_kepala');
    $item = collect(app(HrisPerhatianService::class)->untuk(hrisMe(DLG_WAKIL)))->firstWhere('kode', 'mewakili_kepala');
    expect($item['layar'])->toBe('/persetujuan')->and($item['tingkat'])->toBe('info')
        ->and($item['pesan'])->toStartWith('Kamu mewakili ')->toContain('Persetujuan divisi ini masuk ke antreanmu.');
});

it('warns HR, and only HR, about a head on leave without a wakil within 3 days', function () {
    dlgSiap();
    hrisMakeHr('u-admin');
    $kode = fn (string $uid) => array_column(app(HrisPerhatianService::class)->untuk(hrisMe($uid)), 'kode');

    dlgKepalaCuti(3, 5);
    expect($kode('u-admin'))->toContain('kepala_cuti_tanpa_wakil');
    expect($kode(DLG_KEPALA))->not->toContain('kepala_cuti_tanpa_wakil')->and($kode(DLG_CREW))->not->toContain('kepala_cuti_tanpa_wakil');
    $item = collect(app(HrisPerhatianService::class)->untuk(hrisMe('u-admin')))->firstWhere('kode', 'kepala_cuti_tanpa_wakil');
    expect($item['layar'])->toBe('/kelola/delegasi')->and($item['pesan'])->toContain('tanpa wakil')->toContain('akan masuk ke HR');

    // A delegation covering the days that matter silences it.
    dlgBuat(['mulai' => dlgTgl(0), 'sampai' => dlgTgl(6)]);
    expect($kode('u-admin'))->not->toContain('kepala_cuti_tanpa_wakil');
});

it('does not warn about leave more than 3 days away', function () {
    dlgSiap();
    hrisMakeHr('u-admin');
    dlgKepalaCuti(4, 6);
    expect(array_column(app(HrisPerhatianService::class)->untuk(hrisMe('u-admin')), 'kode'))
        ->not->toContain('kepala_cuti_tanpa_wakil');
});
