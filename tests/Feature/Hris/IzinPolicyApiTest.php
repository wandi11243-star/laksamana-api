<?php

use App\Modules\Hris\Models\HrisIzinPolicy;

require_once __DIR__.'/helpers.php';
require_once __DIR__.'/IzinPolicyModelTest.php';

/*
 * Leave policy management (B ramping): crew reads + previews, only an
 * HRIS module admin replaces the policy.
 */

it('previews the snapshot chain without filing', function () {
    hrisSettings();
    hrisPolicy(['divisi_id' => 'div-A', 'jenis' => 'CUTI'], [['HR'], ['FINANCE', 'SATU_CUKUP', 4]]);
    $t = hrisToken('u-dwipa');

    $res = test()->getJson(
        '/api/v1/hris/izin-policy/preview?divisi_id=div-A&jenis=CUTI&dari=2026-11-01&sampai=2026-11-04',
        ['Authorization' => 'Bearer '.$t]);

    $res->assertOk()->assertJsonPath('data.tahapan.0.peran', 'HR')
        ->assertJsonPath('data.tahapan.1.peran', 'FINANCE')
        ->assertJsonPath('data.hari', 4);
});

it('returns an empty chain when no policy covers the request', function () {
    hrisSettings();
    $t = hrisToken('u-dwipa');

    test()->getJson(
        '/api/v1/hris/izin-policy/preview?jenis=CUTI&dari=2026-11-01&sampai=2026-11-02',
        ['Authorization' => 'Bearer '.$t])
        ->assertOk()->assertJsonPath('data.tahapan', []);
});

it('refuses crew writes to the policy', function () {
    hrisSettings();
    $crew = hrisToken('u-dwipa');

    test()->putJson('/api/v1/hris/izin-policy', ['policies' => [[
        'divisi_id' => 'div-A', 'jenis' => 'CUTI', 'nama' => 'Div A',
        'tahapan' => [['peran' => 'HR']],
    ]]], ['Authorization' => 'Bearer '.$crew])
        ->assertForbidden();
});

it('lets HR replace the policy', function () {
    hrisSettings();
    hrisMakeHr('u-admin');
    $hr = hrisToken('u-admin');
    $body = ['policies' => [[
        'divisi_id' => 'div-A', 'jenis' => 'CUTI', 'nama' => 'Div A',
        'tahapan' => [['peran' => 'HR'], ['peran' => 'FINANCE', 'min_hari' => 4]],
    ]]];

    test()->putJson('/api/v1/hris/izin-policy', $body, ['Authorization' => 'Bearer '.$hr])
        ->assertCreated()->assertJsonPath('data.0.divisi_id', 'div-A');

    $index = test()->getJson('/api/v1/hris/izin-policy', ['Authorization' => 'Bearer '.$hr])
        ->assertOk()->json('data');
    expect($index)->toHaveCount(1);
    expect($index[0]['tahapan'])->toHaveCount(2);
    expect(HrisIzinPolicy::aktifUntuk('div-A', 'CUTI')?->nama)->toBe('Div A');
});

it('rejects an unknown step role', function () {
    hrisSettings();
    hrisMakeHr('u-admin');
    $hr = hrisToken('u-admin');

    test()->putJson('/api/v1/hris/izin-policy',
        ['policies' => [
            ['jenis' => 'CUTI', 'tahapan' => [['peran' => 'DIREKTUR']]],
        ]],
        ['Authorization' => 'Bearer '.$hr])
        ->assertStatus(422)->assertJsonPath('error.code', 'validation_failed');
});
