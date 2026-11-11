<?php

require_once __DIR__.'/helpers.php';

/* u-wandi is superadmin. */

it('blanks the ttd/cap images with ?ringan=1 and keeps the full-row version', function () {
    $token = loginAs(officeUser('u-wandi'));
    $img = 'data:image/png;base64,'.str_repeat('A', 400);

    $v0 = $this->withToken($token)->getJson('/api/v1/finance/invoices/settings')->assertOk()->json('meta.version');
    $this->withToken($token)->putJson("/api/v1/finance/invoices/settings?version=$v0", ['cap' => $img, 'prefix' => 'INV'])->assertOk();

    $full = $this->withToken($token)->getJson('/api/v1/finance/invoices/settings')->assertOk();
    expect($full->json('data.cap'))->toBe($img);
    $ringan = $this->withToken($token)->getJson('/api/v1/finance/invoices/settings?ringan=1')->assertOk()
        ->assertJsonPath('data.cap', '')->assertJsonPath('data.capAda', true)
        ->assertJsonPath('data.ttdAda', false)->assertJsonPath('data.prefix', 'INV');
    expect($ringan->json('meta.version'))->toBe($full->json('meta.version'));

    // The trimmed version still saves, and the stored cap stays intact.
    $this->withToken($token)->putJson('/api/v1/finance/invoices/settings?version='.$ringan->json('meta.version'), ['prefix' => 'INX'])->assertOk();
    expect($this->withToken($token)->getJson('/api/v1/finance/invoices/settings')->json('data.cap'))->toBe($img);

    $id = $this->withToken($token)->postJson('/api/v1/finance/invoices/signatories', ['nama' => 'Uji Ringan', 'ttd' => $img])
        ->assertSuccessful()->json('data.id');
    $fullRows = $this->withToken($token)->getJson('/api/v1/finance/invoices/signatories')->assertOk();
    $rows = $this->withToken($token)->getJson('/api/v1/finance/invoices/signatories?ringan=1')->assertOk();
    $row = collect($rows->json('data'))->firstWhere('nama', 'Uji Ringan');
    expect($row['ttd'])->toBe('')->and($row['ttdAda'])->toBeTrue();
    expect($rows->json('meta.versions'))->toBe($fullRows->json('meta.versions'));
    $rid = $row['id'] ?? $id;

    $this->withToken($token)->patchJson("/api/v1/finance/invoices/signatories/$rid?version=".$rows->json("meta.versions.$rid"), ['aktif' => false])->assertOk();
    $after = collect($this->withToken($token)->getJson('/api/v1/finance/invoices/signatories')->json('data'))->firstWhere('id', $rid);
    expect($after['ttd'])->toBe($img);
});
