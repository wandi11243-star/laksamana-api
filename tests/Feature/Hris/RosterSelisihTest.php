<?php

use App\Modules\Jadwal\Services\JadwalService;
use Illuminate\Support\Facades\Http;

require_once __DIR__.'/helpers.php';
require_once __DIR__.'/RosterCutiGuardTest.php';

/*
 * Read-only cleanup report: leave cells with no approved request behind
 * them. Overlap is inclusive on both ends.
 */

it('detects leave cells without an approved request', function () {
    Http::fake();
    $uid = cutiCrew();
    cutiSetujui($uid, 'CUTI', '2026-11-01', '2026-11-03');
    // Legacy CUTI with nothing behind it.
    app(JadwalService::class)->saveCells(
        [['u' => $uid, 'd' => '2026-11-04', 't' => 'CUTI', 'm' => '', 's' => '', 'n' => 'lama']],
        [], 'test', ['id' => 'u-admin', 'name' => 'Admin', 'adminModules' => ['*']]);

    $data = test()->getJson('/api/v1/hris/roster/selisih-cuti?bulan=2026-11&divisi=bar', cutiHr())
        ->assertOk()->json('data');

    expect($data)->toHaveCount(1)
        ->and($data[0])->toMatchArray(['user_id' => $uid, 'tanggal' => '2026-11-04', 'kode_roster' => 'CUTI']);
});

it('keeps crew out of the leave-diff report', function () {
    $uid = cutiCrew();
    $h = ['Authorization' => 'Bearer '.hrisToken($uid)];

    test()->getJson('/api/v1/hris/roster/selisih-cuti?bulan=2026-11&divisi=bar', $h)
        ->assertStatus(403);
});
