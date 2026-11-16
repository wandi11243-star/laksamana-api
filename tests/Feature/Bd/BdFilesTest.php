<?php

/*
 * Sub-task attachments: upload, read back, refuse a disallowed type.
 * u-novi holds the bd module.
 */

it('stores an attachment and serves it back, refusing other file types', function () {
    $token = loginAs(officeUser('u-novi'));
    $png = base64_encode((string) base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg=='));

    $r = $this->withToken($token)->postJson('/api/v1/bd/files', ['dataBase64' => 'data:image/png;base64,'.$png, 'fileName' => 'bukti.png', 'mimeType' => 'image/png'])
        ->assertCreated();
    $key = $r->json('data.key');
    expect($key)->toMatch('/^bdf_[a-f0-9]{16}\.png$/')
        ->and($r->json('data.name'))->toBe('bukti.png')
        ->and($r->json('data.mime'))->toBe('image/png');

    $this->withToken($token)->get("/api/v1/bd/files/$key")->assertOk()->assertHeader('Content-Type', 'image/png');
    $this->withToken($token)->get('/api/v1/bd/files/bdf_0000000000000000.png')->assertNotFound();

    $this->withToken($token)->postJson('/api/v1/bd/files', ['dataBase64' => base64_encode('MZ'), 'fileName' => 'a.exe', 'mimeType' => 'application/x-msdownload'])
        ->assertStatus(422);
});
