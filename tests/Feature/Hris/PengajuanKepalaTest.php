<?php

use App\Modules\Hris\Models\HrisKlaim;
use App\Modules\Hris\Models\HrisPengajuan;
use App\Modules\Hris\Services\HrisBalanceService;
use App\Modules\Hris\Services\HrisDelegasiService;
use App\Modules\Hris\Services\HrisImporKaryawanService;
use App\Modules\Hris\Services\HrisKlaimService;
use App\Modules\Hris\Services\HrisLemburService;
use App\Modules\Hris\Services\HrisMasterBawaan;
use App\Modules\Hris\Services\HrisPayrollStrukturService;
use App\Modules\Hris\Services\HrisRequestService;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Http;

require_once __DIR__.'/helpers.php';
require_once __DIR__.'/IzinPolicyModelTest.php';

/*
 * #420 items 2 and 5: a Kepala Divisi's own request is decided by HR (never
 * by themself, never by the wakil who represents them), and a request that
 * is already DITOLAK/DIBATALKAN cannot be approved through a leftover step.
 * u-arif heads bar, u-yuzaalfarel is bar crew, u-ayunita is the wakil.
 */

const PK_KEPALA = 'u-arif';
const PK_WAKIL = 'u-ayunita';
const PK_CREW = 'u-yuzaalfarel';

function pkSiap(): void
{
    Http::fake();
    hrisSettings();
    app(HrisImporKaryawanService::class)->impor('test');
    app(HrisMasterBawaan::class)->pastikan();
    hrisMakeHr('u-admin');
}

function pkCuti(string $uid): HrisPengajuan
{
    app(HrisBalanceService::class)->adjust('test', $uid, 'CUTI', 12, 'Saldo awal Talenta');

    return app(HrisRequestService::class)->create(hrisMe($uid),
        ['jenis' => 'CUTI', 'dari' => '2026-11-02', 'sampai' => '2026-11-02', 'alasan' => 'Urusan']);
}

function pkPutus(string $oleh, HrisPengajuan $row, string $status = 'DISETUJUI'): HrisPengajuan
{
    return app(HrisRequestService::class)->decide(hrisMe($oleh), $row, $status, $status === 'DITOLAK' ? 'tidak' : 'ok');
}

function pkWakil(): void
{
    $hari = CarbonImmutable::parse(hrisToday());
    app(HrisDelegasiService::class)->buat([
        'divisi' => 'bar', 'kepala_user_id' => PK_KEPALA, 'wakil_user_id' => PK_WAKIL,
        'mulai' => $hari->format('Y-m-d'), 'sampai' => $hari->addDays(5)->format('Y-m-d'), 'alasan' => 'Cuti',
    ], 'HR Uji');
}

it('lets HR decide the Kepala step of a sole head on the legacy 2-step', function () {
    pkSiap();
    $req = pkCuti(PK_KEPALA);

    expect(hrisError(fn () => pkPutus(PK_KEPALA, $req))->status)->toBe(403);
    $r = pkPutus('u-admin', $req);
    expect($r->status)->toBe(HrisPengajuan::MENUNGGU_HRD)->and($r->head_oleh_id)->toBe('u-admin');
});

it('lets HR decide the Kepala step of a sole head on a policy chain', function () {
    pkSiap();
    hrisPolicy(['jenis' => 'CUTI', 'nama' => 'Default cuti'], [['KEPALA_DIVISI'], ['HR']]);
    $req = pkCuti(PK_KEPALA);

    expect(hrisError(fn () => pkPutus(PK_KEPALA, $req))->status)->toBe(403);
    $r = pkPutus('u-admin', $req);
    expect($r->status)->toBe(HrisPengajuan::MENUNGGU);
    expect(app(HrisRequestService::class)->tahapBerikutnya($r)->peran)->toBe('HR');
});

it('keeps the wakil out of the represented head request', function () {
    pkSiap();
    pkWakil();
    $req = pkCuti(PK_KEPALA);
    expect(hrisError(fn () => pkPutus(PK_WAKIL, $req))->status)->toBe(403);

    hrisPolicy(['jenis' => 'CUTI', 'nama' => 'Default cuti'], [['KEPALA_DIVISI'], ['HR']]);
    $rantai = pkCuti(PK_KEPALA);
    expect(hrisError(fn () => pkPutus(PK_WAKIL, $rantai))->status)->toBe(403);
});

it('still needs the head for a normal crew request while a head is available', function () {
    pkSiap();
    $req = pkCuti(PK_CREW);
    expect(hrisError(fn () => pkPutus('u-admin', $req))->status)->toBe(403);
    expect(pkPutus(PK_KEPALA, $req)->status)->toBe(HrisPengajuan::MENUNGGU_HRD);

    hrisPolicy(['jenis' => 'CUTI', 'nama' => 'Default cuti'], [['KEPALA_DIVISI'], ['HR']]);
    $rantai = pkCuti(PK_CREW);
    expect(hrisError(fn () => pkPutus('u-admin', $rantai))->status)->toBe(403);
    expect(pkPutus(PK_KEPALA, $rantai)->status)->toBe(HrisPengajuan::MENUNGGU);
});

it('lets HR decide the Kepala step of a head lembur and klaim, not the head or wakil', function () {
    pkSiap();
    pkWakil();
    app(HrisPayrollStrukturService::class)->simpanPengaturan(
        ['tarifLemburJam' => 15000, 'maksLemburJamHari' => 4, 'jabatanEligible' => []], 'test');
    $lembur = app(HrisLemburService::class)->create(hrisMe(PK_KEPALA), [
        'tanggal' => '2026-11-05', 'mulai' => '18:00', 'selesai' => '20:00',
        'alasan' => 'Kebut event malam', 'pra_setuju' => true]);
    $svc = app(HrisLemburService::class);
    expect(hrisError(fn () => $svc->putuskanKepala(hrisMe(PK_KEPALA), $lembur, 'DISETUJUI', ''))->status)->toBe(403);
    expect(hrisError(fn () => $svc->putuskanKepala(hrisMe(PK_WAKIL), $lembur, 'DISETUJUI', ''))->status)->toBe(403);
    expect($svc->putuskanKepala(hrisMe('u-admin'), $lembur, 'DISETUJUI', '')->status)
        ->toBe(HrisLemburService::MENUNGGU_HR);

    $klaim = HrisKlaim::query()->create(['user_id' => PK_KEPALA, 'kategori' => 'BBM', 'nominal' => 1000,
        'struk_nama' => 's.jpg', 'struk_path' => 'x.jpg', 'tanggal' => '2026-11-05',
        'status' => HrisKlaimService::MENUNGGU_KEPALA]);
    $ks = app(HrisKlaimService::class);
    expect(hrisError(fn () => $ks->putuskanKepala(hrisMe(PK_KEPALA), $klaim, 'DISETUJUI', ''))->status)->toBe(403);
    expect(hrisError(fn () => $ks->putuskanKepala(hrisMe(PK_WAKIL), $klaim, 'DISETUJUI', ''))->status)->toBe(403);
    expect($ks->putuskanKepala(hrisMe('u-admin'), $klaim, 'DISETUJUI', '')->status)
        ->toBe(HrisKlaimService::MENUNGGU_HR);
});

it('keeps lembur of normal crew with the head', function () {
    pkSiap();
    app(HrisPayrollStrukturService::class)->simpanPengaturan(
        ['tarifLemburJam' => 15000, 'maksLemburJamHari' => 4, 'jabatanEligible' => []], 'test');
    $lembur = app(HrisLemburService::class)->create(hrisMe(PK_CREW), [
        'tanggal' => '2026-11-05', 'mulai' => '18:00', 'selesai' => '20:00',
        'alasan' => 'Kebut event malam', 'pra_setuju' => true]);
    expect(hrisError(fn () => app(HrisLemburService::class)->putuskanKepala(hrisMe('u-admin'), $lembur, 'DISETUJUI', ''))->status)
        ->toBe(403);
});

it('refuses to approve a rejected or cancelled request through a leftover step', function () {
    pkSiap();
    hrisPolicy(['jenis' => 'CUTI', 'nama' => 'Default cuti'], [['KEPALA_DIVISI'], ['HR']]);
    $svc = app(HrisRequestService::class);

    $ditolak = pkCuti(PK_CREW);
    expect(pkPutus(PK_KEPALA, $ditolak, 'DITOLAK')->status)->toBe(HrisPengajuan::DITOLAK);
    // The HR step is still MENUNGGU in the snapshot.
    expect($svc->tahapBerikutnya($ditolak))->not->toBeNull();
    $e = hrisError(fn () => pkPutus('u-admin', $ditolak->fresh()));
    expect($e->errorCode)->toBe('already_decided')->and($e->status)->toBe(409);
    expect($ditolak->fresh()->status)->toBe(HrisPengajuan::DITOLAK);

    $batal = pkCuti(PK_CREW);
    $svc->cancel(hrisMe(PK_CREW), $batal);
    expect($batal->fresh()->status)->toBe(HrisPengajuan::DIBATALKAN);
    $e = hrisError(fn () => pkPutus(PK_KEPALA, $batal->fresh()));
    expect($e->errorCode)->toBe('already_decided')->and($e->status)->toBe(409);
    expect($batal->fresh()->status)->toBe(HrisPengajuan::DIBATALKAN);
});
