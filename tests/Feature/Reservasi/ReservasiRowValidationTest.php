<?php

use App\Support\Modules;

require_once __DIR__.'/helpers.php';

/*
 * V1 reservation writes validate the row at the boundary (store + PUT/PATCH):
 * unknown top-level keys are stripped so row-echoing writers keep working,
 * while wrong scalar types and oversized inline photos are 422 and PUT keeps
 * full-replace semantics within the allowlist.
 */

beforeEach(function () {
    config(['laksamana.modules.reservasi.data_dir' => storage_path('framework/testing/reservasi-db')]);
});

/** A fresh reservation made by a reservasi holder; returns [id, version]. */
function rvReservation(array $body = []): array
{
    $created = test()->withToken(loginAs(officeUser('u-andry')))->postJson('/api/v1/reservasi/reservations', [
        'name' => 'Tamu Validasi', 'date' => '2026-11-05', 'pax' => 2, ...$body,
    ])->assertCreated();

    return [$created->json('data.id'), $created->json('meta.version')];
}

function rvVer(): int
{
    return (int) Modules::db('reservasi')->selectOne(rsSql("SELECT v FROM settings WHERE k='_ver'"))->v;
}

it('v1: strips unknown top-level keys on store and patch instead of persisting them', function () {
    $token = loginAs(officeUser('u-andry'));
    $created = $this->withToken($token)->postJson('/api/v1/reservasi/reservations', [
        'name' => 'Tamu Asing', 'date' => '2026-11-05', 'smuggled' => 'x',
        'user' => 'spoofed', 'role' => 'admin',
    ])->assertCreated();
    $id = $created->json('data.id');

    expect($created->json('data'))->not->toHaveKeys(['smuggled', 'user', 'role']);
    expect($this->withToken($token)->getJson("/api/v1/reservasi/reservations/$id")->json('data'))
        ->not->toHaveKeys(['smuggled', 'user', 'role']);

    $v = $created->json('meta.version');
    $patched = $this->withToken($token)->patchJson("/api/v1/reservasi/reservations/$id?version=$v", [
        'pax' => 3, 'nick' => 'y',
    ])->assertOk()->assertJsonPath('data.pax', 3);
    expect($patched->json('data'))->not->toHaveKey('nick');
});

it('v1: rejects wrong scalar types with 422 without bumping _ver', function () {
    $token = loginAs(officeUser('u-andry'));
    $ver = rvVer();

    $this->withToken($token)->postJson('/api/v1/reservasi/reservations', [
        'name' => 'Tamu Rusak', 'pax' => 'banyak',
    ])->assertStatus(422)->assertJsonPath('error.code', 'validation_failed');
    expect(rvVer())->toBe($ver);

    [$id, $v] = rvReservation();
    expect(rvVer())->toBe($ver + 1);
    $this->withToken($token)->patchJson("/api/v1/reservasi/reservations/$id?version=$v", [
        'pax' => 'banyak',
    ])->assertStatus(422)->assertJsonPath('error.code', 'validation_failed');
    expect(rvVer())->toBe($ver + 1);
});

it('v1: PUT keeps full-replace semantics within the allowlist', function () {
    $token = loginAs(officeUser('u-andry'));
    [$id, $v] = rvReservation(['notes' => 'catatan', 'phone' => '0811-0000']);

    $replaced = $this->withToken($token)->putJson("/api/v1/reservasi/reservations/$id?version=$v", [
        'name' => 'Tamu Validasi', 'date' => '2026-11-05', 'phone' => '0811-0000',
    ])->assertOk();
    expect($replaced->json('data'))->not->toHaveKey('notes')
        ->and($replaced->json('data.phone'))->toBe('0811-0000');
});

it('v1: rejects an oversized dps proof photo with 422 without bumping _ver', function () {
    $token = loginAs(officeUser('u-andry'));
    $ver = rvVer();

    $big = 'data:image/jpeg;base64,'.str_repeat('A', 16 * 1024 * 1024);
    $this->withToken($token)->postJson('/api/v1/reservasi/reservations', [
        'name' => 'Tamu Foto', 'date' => '2026-11-05',
        'dps' => [['id' => 'dp-besar', 'amount' => 50000, 'proofData' => $big]],
    ])->assertStatus(422)->assertJsonPath('error.code', 'validation_failed');
    unset($big);
    expect(rvVer())->toBe($ver);
});

it('v1: rejects an oversized top-level proof photo but accepts a small one', function () {
    $token = loginAs(officeUser('u-andry'));
    $ver = rvVer();

    $big = 'data:image/jpeg;base64,'.str_repeat('A', 16 * 1024 * 1024);
    $this->withToken($token)->postJson('/api/v1/reservasi/reservations', [
        'name' => 'Tamu Foto', 'date' => '2026-11-05', 'dpProofData' => $big,
    ])->assertStatus(422)->assertJsonPath('error.code', 'validation_failed');
    unset($big);
    expect(rvVer())->toBe($ver);

    $created = $this->withToken($token)->postJson('/api/v1/reservasi/reservations', [
        'name' => 'Tamu Foto', 'date' => '2026-11-05',
        'dps' => [['id' => 'dp-kecil', 'amount' => 50000, 'proofData' => 'data:image/png;base64,QUJD']],
    ])->assertCreated();
    expect($created->json('data.dps.0.proofData'))->toStartWith('@f:');
    expect(rvVer())->toBe($ver + 1);
});

it('v1: keeps the seat-until time (timeEnd) and rejects a malformed one', function () {
    $token = loginAs(officeUser('u-andry'));
    [$id, $v] = rvReservation(['time' => '19:00', 'timeEnd' => '21:30']);
    expect($this->withToken($token)->getJson("/api/v1/reservasi/reservations/$id")->json('data.timeEnd'))->toBe('21:30');

    $this->withToken($token)->patchJson("/api/v1/reservasi/reservations/$id?version=$v", [
        'timeEnd' => '25:00',
    ])->assertStatus(422)->assertJsonPath('error.code', 'validation_failed');

    $this->withToken($token)->patchJson("/api/v1/reservasi/reservations/$id?version=$v", [
        'timeEnd' => '',
    ])->assertOk()->assertJsonPath('data.timeEnd', '');
});
