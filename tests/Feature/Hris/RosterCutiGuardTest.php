<?php

use App\Modules\Hris\Models\HrisPengajuan;
use App\Modules\Hris\Services\HrisBalanceService;
use App\Modules\Hris\Services\HrisRequestService;
use App\Modules\Jadwal\Services\JadwalService;
use Illuminate\Support\Facades\Http;

require_once __DIR__.'/helpers.php';

/*
 * Leave cells (CUTI/IZIN/LAIN) are born from approved requests only: the
 * roster save refuses manual stamps and refuses overwriting cells that an
 * approved request backs. Idempotent rewrites and cleaning unapproved
 * legacy cells stay allowed.
 */

function cutiCrew(): string
{
    return 'u-yuzaalfarel';
}

function cutiSel(string $uid, string $tgl): ?array
{
    foreach (app(JadwalService::class)->shiftRange($uid, $tgl, $tgl)['rows'] as $r) {
        return $r;
    }

    return null;
}

function cutiSetujui(string $uid, string $jenis, string $dari, string $sampai): HrisPengajuan
{
    hrisSettings();
    hrisMakeHr('u-admin');
    app(HrisBalanceService::class)->adjust('test', $uid, $jenis, 12, 'Saldo awal uji');
    $req = app(HrisRequestService::class)->create(hrisMe($uid),
        ['jenis' => $jenis, 'dari' => $dari, 'sampai' => $sampai, 'alasan' => 'Uji kunci cuti']);
    app(HrisRequestService::class)->decide(hrisMe('u-arif'), $req, 'DISETUJUI', 'ok');

    return app(HrisRequestService::class)->decide(hrisMe('u-admin'), $req->fresh(), 'DISETUJUI', 'acc');
}

function cutiHr(): array
{
    return ['Authorization' => 'Bearer '.hrisToken('u-admin')];
}

it('rejects a manual CUTI stamp', function () {
    Http::fake();
    $uid = cutiCrew();
    hrisMakeHr('u-admin');

    test()->putJson('/api/v1/hris/roster',
        ['isi' => [['u' => $uid, 'd' => '2026-11-04', 't' => 'CUTI']], 'hapus' => []], cutiHr())
        ->assertStatus(422)->assertJsonPath('error.code', 'cuti_tak_bisa_manual');
});

it('rejects overwriting an approval-backed CUTI cell', function () {
    Http::fake();
    $uid = cutiCrew();
    cutiSetujui($uid, 'CUTI', '2026-11-01', '2026-11-03');
    expect(cutiSel($uid, '2026-11-02')['t'] ?? null)->toBe('CUTI');

    test()->putJson('/api/v1/hris/roster',
        ['isi' => [['u' => $uid, 'd' => '2026-11-02', 't' => 'PAGI']], 'hapus' => []], cutiHr())
        ->assertStatus(422)->assertJsonPath('error.code', 'cuti_terkunci');

    expect(cutiSel($uid, '2026-11-02')['t'] ?? null)->toBe('CUTI');
});

it('rejects overwriting an approval-backed PH cell', function () {
    Http::fake();
    $uid = cutiCrew();
    cutiSetujui($uid, 'PH', '2026-12-28', '2026-12-28');
    $sel = cutiSel($uid, '2026-12-28');
    expect($sel['t'] ?? null)->toBe('OFF');

    test()->putJson('/api/v1/hris/roster',
        ['isi' => [['u' => $uid, 'd' => '2026-12-28', 't' => 'PAGI']], 'hapus' => []], cutiHr())
        ->assertStatus(422)->assertJsonPath('error.code', 'cuti_terkunci');

    expect(cutiSel($uid, '2026-12-28')['t'] ?? null)->toBe('OFF');
});

it('still rejects HR admin stamps but allows rewriting the same code', function () {
    Http::fake();
    $uid = cutiCrew();
    hrisMakeHr('u-admin');

    test()->putJson('/api/v1/hris/roster',
        ['isi' => [['u' => $uid, 'd' => '2026-11-05', 't' => 'IZIN']], 'hapus' => []], cutiHr())
        ->assertStatus(422)->assertJsonPath('error.code', 'cuti_tak_bisa_manual');

    hrisPlantShift($uid, '2026-11-05', 'OFF', '', '');
    test()->putJson('/api/v1/hris/roster',
        ['isi' => [['u' => $uid, 'd' => '2026-11-05', 't' => 'OFF']], 'hapus' => []], cutiHr())
        ->assertOk();
});

it('lets legacy LAIN cells without approval be cleaned', function () {
    Http::fake();
    $uid = cutiCrew();
    hrisMakeHr('u-admin');
    app(JadwalService::class)->saveCells(
        [['u' => $uid, 'd' => '2026-11-06', 't' => 'LAIN', 'm' => '', 's' => '', 'n' => 'lama']],
        [], 'test', ['id' => 'u-admin', 'name' => 'Admin', 'adminModules' => ['*']]);

    test()->putJson('/api/v1/hris/roster',
        ['isi' => [['u' => $uid, 'd' => '2026-11-07', 't' => 'LAIN']], 'hapus' => []], cutiHr())
        ->assertStatus(422)->assertJsonPath('error.code', 'cuti_tak_bisa_manual');

    test()->putJson('/api/v1/hris/roster',
        ['isi' => [['u' => $uid, 'd' => '2026-11-06', 't' => 'PAGI']], 'hapus' => []], cutiHr())
        ->assertOk();
    expect(cutiSel($uid, '2026-11-06')['t'] ?? null)->toBe('PAGI');
});

it('rejects the whole batch when one cell is a manual leave stamp', function () {
    Http::fake();
    $uid = cutiCrew();
    hrisMakeHr('u-admin');

    test()->putJson('/api/v1/hris/roster',
        ['isi' => [
            ['u' => $uid, 'd' => '2026-11-10', 't' => 'PAGI'],
            ['u' => $uid, 'd' => '2026-11-11', 't' => 'CUTI'],
        ], 'hapus' => []], cutiHr())
        ->assertStatus(422)->assertJsonPath('error.code', 'cuti_tak_bisa_manual');

    expect(cutiSel($uid, '2026-11-10'))->toBeNull();
});
