<?php

require_once __DIR__.'/helpers.php';

/*
 * GET /reservasi/ver: the dashboard map tab polls this cheap global `_ver`
 * counter every tick and skips its window pull while `ver` is unchanged; any
 * failure falls back to the full pull (client-side, dashboard.vue).
 */

beforeEach(function () {
    config(['laksamana.modules.reservasi.data_dir' => storage_path('framework/testing/reservasi-db')]);
});

it('v1: ver is stable across reads and bumps once per write', function () {
    $token = loginAs(officeUser('u-andry'));
    $v1 = $this->withToken($token)->getJson('/api/v1/reservasi/ver')->assertOk()->json('data.ver');
    $this->withToken($token)->getJson('/api/v1/reservasi/ver')->assertOk()->assertJsonPath('data.ver', $v1);

    $this->withToken($token)->postJson('/api/v1/reservasi/reservations', [
        'name' => 'Tamu Ver', 'date' => '2026-11-05', 'pax' => 2,
    ])->assertCreated();
    $this->withToken($token)->getJson('/api/v1/reservasi/ver')->assertOk()->assertJsonPath('data.ver', $v1 + 1);
});

it('v1: ver validates the window like the list', function () {
    $token = loginAs(officeUser('u-andry'));
    $this->withToken($token)->getJson('/api/v1/reservasi/ver?from=2026-11-01&to=2026-11-30&q=tamu')
        ->assertOk()->assertJsonStructure(['data' => ['ver']]);
    $this->withToken($token)->getJson('/api/v1/reservasi/ver?from=bukan-tanggal')->assertStatus(422);
});
