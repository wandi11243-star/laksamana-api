<?php

use App\Modules\Hris\Models\HrisPengajuan;
use App\Modules\Hris\Services\HrisBalanceService;
use App\Modules\Hris\Services\HrisError;
use App\Modules\Hris\Services\HrisRequestService;
use Illuminate\Support\Facades\Http;

require_once __DIR__.'/helpers.php';
require_once __DIR__.'/IzinPolicyModelTest.php';

/*
 * Policy execution (B ramping): the winning chain freezes on the request,
 * decisions walk it step by step, and the legacy 2-step still serves rows
 * filed before any policy existed.
 */

function hrisBuatPengajuan(string $jenis, string $dari, string $sampai, string $uid = 'u-dwipa'): HrisPengajuan
{
    return app(HrisRequestService::class)->create(hrisMe($uid),
        ['jenis' => $jenis, 'dari' => $dari, 'sampai' => $sampai, 'alasan' => 'Keluarga']);
}

function hrisPolicyGlobalCuti(): void
{
    hrisPolicy(['jenis' => 'CUTI', 'nama' => 'Default cuti'],
        [['HR'], ['FINANCE', 'SATU_CUKUP', 4]]);
}

it('snapshots HR then Finance for a 4-day CUTI', function () {
    Http::fake();
    hrisSettings();
    app(HrisBalanceService::class)->adjust('test', 'u-dwipa', 'CUTI', 12, 'Saldo awal Talenta');
    hrisPolicyGlobalCuti();

    $req = hrisBuatPengajuan('CUTI', '2026-11-01', '2026-11-04');

    expect($req->fresh()->tahapan()->orderBy('urutan')->pluck('peran')->all())
        ->toBe(['HR', 'FINANCE']);
});

it('applies min_hari inclusively at the boundary', function () {
    Http::fake();
    hrisSettings();
    app(HrisBalanceService::class)->adjust('test', 'u-dwipa', 'CUTI', 12, 'Saldo awal Talenta');
    hrisPolicyGlobalCuti();

    $pendek = hrisBuatPengajuan('CUTI', '2026-11-01', '2026-11-03');
    $pas = hrisBuatPengajuan('CUTI', '2026-12-01', '2026-12-04');

    expect($pendek->fresh()->tahapan()->pluck('peran')->all())->toBe(['HR']);
    expect($pas->fresh()->tahapan()->pluck('peran')->all())->toBe(['HR', 'FINANCE']);
});

it('walks each step and deducts only on the last approval', function () {
    Http::fake();
    $crew = hrisBarCrew();
    if ($crew === null) {
        $this->markTestSkipped('no bar crew in the restored roster');
    }
    hrisSettings();
    hrisMakeHr('u-admin');
    app(HrisBalanceService::class)->adjust('test', $crew, 'CUTI', 12, 'Saldo awal Talenta');
    // Head writes the roster trail, HR and Finance follow; Finance only
    // joins when the request covers 4+ days.
    hrisPolicy(['jenis' => 'CUTI', 'nama' => 'Default cuti'],
        [['KEPALA_DIVISI'], ['HR'], ['FINANCE', 'SATU_CUKUP', 4]]);
    $req = hrisBuatPengajuan('CUTI', '2026-11-01', '2026-11-04', $crew);

    $svc = app(HrisRequestService::class);
    $req = $svc->decide(hrisMe('u-arif'), $req->fresh(), 'DISETUJUI', 'ok head');

    expect($req->status)->toBe('MENUNGGU');
    expect($req->head_oleh_id)->toBe('u-arif');
    expect($svc->tahapBerikutnya($req)?->peran)->toBe('HR');

    $req = $svc->decide(hrisMe('u-admin'), $req->fresh(), 'DISETUJUI', 'ok HR');

    expect($req->status)->toBe('MENUNGGU');
    expect($svc->tahapBerikutnya($req)?->peran)->toBe('FINANCE');
    expect(app(HrisBalanceService::class)->saldo($crew, 'CUTI'))->toBe(12);

    $req = $svc->decide(hrisMe('u-admin'), $req->fresh(), 'DISETUJUI', 'ok Finance');

    expect($req->status)->toBe('DISETUJUI');
    expect(app(HrisBalanceService::class)->saldo($crew, 'CUTI'))->toBe(8);
});

it('refuses self-approval, needs a note to reject, and ends after deciding', function () {
    hrisSettings();
    hrisMakeHr('u-admin');
    app(HrisBalanceService::class)->adjust('test', 'u-admin', 'CUTI', 12, 'Saldo awal Talenta');
    hrisPolicyGlobalCuti();
    $req = hrisBuatPengajuan('CUTI', '2026-11-01', '2026-11-02', 'u-admin');

    $svc = app(HrisRequestService::class);
    try {
        $svc->decide(hrisMe('u-admin'), $req->fresh(), 'DISETUJUI', 'ok');
        expect(false)->toBeTrue('self-approval must fail');
    } catch (HrisError $e) {
        expect($e->errorCode)->toBe('forbidden');
    }

    app(HrisBalanceService::class)->adjust('test', 'u-dwipa', 'CUTI', 12, 'Saldo awal Talenta');
    $req = hrisBuatPengajuan('CUTI', '2026-11-01', '2026-11-02');
    $t = hrisToken('u-admin');
    test()->postJson("/api/v1/hris/requests/{$req->id}/decision",
        ['status' => 'DITOLAK'], ['Authorization' => 'Bearer '.$t])
        ->assertStatus(422)->assertJsonPath('error.code', 'validation_failed');
    test()->postJson("/api/v1/hris/requests/{$req->id}/decision",
        ['status' => 'DITOLAK', 'nota' => 'Rame'], ['Authorization' => 'Bearer '.$t])
        ->assertOk()->assertJsonPath('data.status', 'DITOLAK');
    test()->postJson("/api/v1/hris/requests/{$req->id}/decision",
        ['status' => 'DISETUJUI', 'nota' => 'x'], ['Authorization' => 'Bearer '.$t])
        ->assertStatus(409)->assertJsonPath('error.code', 'already_decided');
});

it('keeps the frozen chain after the policy changes', function () {
    Http::fake();
    $crew = hrisBarCrew();
    if ($crew === null) {
        $this->markTestSkipped('no bar crew in the restored roster');
    }
    hrisSettings();
    hrisMakeHr('u-admin');
    app(HrisBalanceService::class)->adjust('test', $crew, 'CUTI', 12, 'Saldo awal Talenta');
    hrisPolicy(['jenis' => 'CUTI', 'nama' => 'Default cuti'],
        [['KEPALA_DIVISI'], ['HR'], ['FINANCE', 'SATU_CUKUP', 4]]);
    $req = hrisBuatPengajuan('CUTI', '2026-11-01', '2026-11-04', $crew);

    // The owner replaces the policy while this request waits: the running
    // request still walks its frozen head-HR-Finance chain.
    hrisPolicy(['jenis' => 'CUTI', 'nama' => 'Baru', 'prioritas' => 99], [['HR']]);

    $svc = app(HrisRequestService::class);
    $req = $svc->decide(hrisMe('u-arif'), $req->fresh(), 'DISETUJUI', 'ok head');
    $req = $svc->decide(hrisMe('u-admin'), $req->fresh(), 'DISETUJUI', 'ok HR');
    expect($req->fresh()->tahapan()->orderBy('urutan')->pluck('status')->all())
        ->toBe(['DISETUJUI', 'DISETUJUI', 'MENUNGGU']);
    $req = $svc->decide(hrisMe('u-admin'), $req->fresh(), 'DISETUJUI', 'ok Finance');
    expect($req->status)->toBe('DISETUJUI');

    // Requests filed now walk the new single-step chain.
    $baru = hrisBuatPengajuan('CUTI', '2026-12-01', '2026-12-02', $crew);
    expect($baru->fresh()->tahapan()->pluck('peran')->all())->toBe(['HR']);
});

it('leaves legacy rows without a snapshot on the old 2-step', function () {
    Http::fake();
    hrisSettings();
    hrisMakeHr('u-admin');
    app(HrisBalanceService::class)->adjust('test', 'u-andry', 'CUTI', 12, 'Saldo awal Talenta');
    // No policy at all: u-andry has no head, so HR takes the head step too.
    $req = hrisBuatPengajuan('CUTI', '2026-11-02', '2026-11-02', 'u-andry');

    expect($req->fresh()->tahapan)->toHaveCount(0);

    $t = hrisToken('u-admin');
    test()->postJson("/api/v1/hris/requests/{$req->id}/decision",
        ['status' => 'DISETUJUI'], ['Authorization' => 'Bearer '.$t])
        ->assertOk()->assertJsonPath('data.status', 'MENUNGGU_HRD');
});
