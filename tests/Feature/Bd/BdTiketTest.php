<?php

use App\Auth\AccountRepository;

/*
 * Tiket Sistem: a reporter only ever sees their own tickets (rows and
 * attachments); a Task Management admin sees all and moves the status.
 */

// Tickets live on core only; identity on core too, so no legacy dump is needed.
beforeEach(fn () => config(['laksamana.modules.account.connection' => 'core']));

function tkToken(string $id): string
{
    // Login itself resolves the guard with the previous token: drop both.
    test()->flushHeaders();
    $token = loginAs(officeUser($id));
    app('auth')->forgetGuards();

    return $token;
}

/** One bd admin and two bd crew, made here so the test does not depend on who is in the dump. */
function tkPihak(): array
{
    $repo = app(AccountRepository::class);
    $repo->upsertImportModule('bd', 'Task Management', true);
    $ids = [];
    foreach (['admin', 'kru', 'lain'] as $i => $peran) {
        $id = 'tk-'.$peran.'-'.bin2hex(random_bytes(3));
        $repo->insertUser(['id' => $id, 'name' => "Tiket $id", 'pin' => '73'.random_int(1000, 9999), 'active' => 1, 'keterangan' => '']);
        $repo->upsertGrant($id, 'bd', true, 'tes');
        if ($i === 0) {
            $repo->grantAdmin($id, 'bd');
        }
        $ids[] = $id;
    }

    return $ids;
}

it('keeps a ticket and its attachment to the reporter and the admins', function () {
    config(['laksamana.modules.bd.data_dir' => sys_get_temp_dir().'/bd-tiket-'.bin2hex(random_bytes(4))]);
    [$admin, $kru, $lain] = tkPihak();

    $a = tkToken($kru);
    $file = $this->withToken($a)->postJson('/api/v1/bd/files', ['dataBase64' => base64_encode('x'), 'fileName' => 'layar.txt', 'mimeType' => 'text/plain', 'tiket' => true])
        ->assertCreated()->json('data');
    expect($file['key'])->toStartWith('bdt_');
    $t = $this->withToken($a)->postJson('/api/v1/bd/tiket', ['judul' => 'Tombol simpan mati', 'deskripsi' => 'Di halaman VIP', 'files' => [$file]])
        ->assertCreated()->assertJsonPath('data.status', 'Baru')->assertJsonPath('data.pelaporId', $kru)->json('data');
    expect(collect($this->withToken($a)->getJson('/api/v1/bd/tiket')->assertOk()->json('data'))->pluck('id'))->toContain($t['id']);
    $this->withToken($a)->patchJson("/api/v1/bd/tiket/{$t['id']}", ['status' => 'Selesai'], ['If-Match' => '1'])->assertStatus(403);
    $this->withToken($a)->get('/api/v1/bd/files/'.$file['key'])->assertOk();

    $b = tkToken($lain);
    $this->withToken($b)->getJson('/api/v1/bd/tiket')->assertOk()->assertJsonPath('meta.admin', false)->assertJsonMissing(['id' => $t['id']]);
    $this->withToken($b)->patchJson("/api/v1/bd/tiket/{$t['id']}", ['judul' => 'x'], ['If-Match' => '1'])->assertNotFound();
    $this->withToken($b)->deleteJson("/api/v1/bd/tiket/{$t['id']}", [], ['If-Match' => '1'])->assertNotFound();
    $this->withToken($b)->get('/api/v1/bd/files/'.$file['key'])->assertNotFound();

    $c = tkToken($admin);
    $this->withToken($c)->getJson('/api/v1/bd/tiket')->assertOk()->assertJsonPath('meta.admin', true)->assertJsonFragment(['id' => $t['id']]);
    $this->withToken($c)->patchJson("/api/v1/bd/tiket/{$t['id']}", ['status' => 'Diproses'])->assertStatus(428);
    $this->withToken($c)->patchJson("/api/v1/bd/tiket/{$t['id']}", ['status' => 'Diproses'], ['If-Match' => '1'])->assertOk()->assertJsonPath('data.version', 2);
    $this->withToken($c)->patchJson("/api/v1/bd/tiket/{$t['id']}", ['status' => 'Selesai'], ['If-Match' => '1'])->assertStatus(409);
    $this->withToken($c)->get('/api/v1/bd/files/'.$file['key'])->assertOk();

    // Picked up: the reporter can no longer change or withdraw it.
    $a = tkToken($kru);
    $this->withToken($a)->deleteJson("/api/v1/bd/tiket/{$t['id']}", [], ['If-Match' => '2'])->assertStatus(403);
});

it('requires a title', function () {
    [, $kru] = tkPihak();
    $this->withToken(tkToken($kru))->postJson('/api/v1/bd/tiket', ['judul' => ''])->assertStatus(422);
});
