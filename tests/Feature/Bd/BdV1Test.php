<?php

require_once __DIR__.'/helpers.php';

use App\Modules\Bd\Services\BdRecords;
use App\Support\Modules;

/* u-novi holds module `bd`; u-adit does not. */

it('requires login and the bd module', function () {
    $this->getJson('/api/v1/bd/tasks')->assertStatus(401);
    $this->withToken(loginAs(officeUser('u-adit')))->getJson('/api/v1/bd/tasks')
        ->assertStatus(403)->assertJsonPath('error.code', 'module_not_granted');
});

it('lists records and the full state', function () {
    $token = loginAs(officeUser('u-novi'));
    $n = (int) Modules::db('bd')->selectOne(bdSql('SELECT COUNT(*) c FROM purchase_orders'))->c;
    $this->withToken($token)->getJson('/api/v1/bd/purchase-orders')->assertOk()->assertJsonPath('meta.total', $n);
    $this->withToken($token)->getJson('/api/v1/bd/state')->assertOk()->assertJsonStructure(['data' => ['tasks', 'po', 'promos', '_serverTs']]);
});

it('creates, patches and deletes a task with version checks', function () {
    $token = loginAs(officeUser('u-novi'));
    $res = $this->withToken($token)->postJson('/api/v1/bd/tasks', ['name' => 'API task', 'pics' => ['p9'], 'deadline' => '2026-12-01'])->assertCreated();
    $id = $res->json('data.id');
    $v1 = $res->json('meta.version');
    expect($id)->toMatch('/^t[0-9a-z]{7}$/')->and($res->json('data.updatedAt'))->toBe($v1);
    expect(Modules::db('bd')->selectOne(bdSql('SELECT pic, deadline, updated_at FROM tasks WHERE id = ?'), [$id]))
        ->pic->toBe('p9')->deadline->toBe('2026-12-01')->updated_at->toBe($v1);

    $this->withToken($token)->patchJson("/api/v1/bd/tasks/$id", ['status' => 'Done'])->assertStatus(428);
    $this->withToken($token)->patchJson("/api/v1/bd/tasks/$id?version=1", ['status' => 'Done'])
        ->assertStatus(409)->assertJsonPath('error.details.current.id', $id);
    $v2 = $this->withToken($token)->patchJson("/api/v1/bd/tasks/$id?version=$v1", ['status' => 'Done'])
        ->assertOk()->assertJsonPath('data.name', 'API task')->assertJsonPath('data.status', 'Done')->json('meta.version');
    expect($v2)->toBeGreaterThan($v1);

    $this->withToken($token)->deleteJson("/api/v1/bd/tasks/$id?version=$v1")->assertStatus(409);
    $this->withToken($token)->deleteJson("/api/v1/bd/tasks/$id?version=$v2")->assertOk();
    expect(Modules::db('bd')->selectOne(bdSql('SELECT id FROM tasks WHERE id = ?'), [$id]))->toBeNull();
});

it('keeps a server-owned log of who created and edited a task', function () {
    $token = loginAs(officeUser('u-novi'));
    $res = $this->withToken($token)->postJson('/api/v1/bd/tasks', ['name' => 'Log task', 'log' => [['by' => 'palsu']]])->assertCreated();
    $id = $res->json('data.id');
    expect($res->json('data.log'))->toHaveCount(1)
        ->and($res->json('data.log.0.aksi'))->toBe('buat')
        ->and($res->json('data.log.0.by'))->not->toBe('palsu');

    $v = $res->json('meta.version');
    $r2 = $this->withToken($token)->patchJson("/api/v1/bd/tasks/$id?version=$v", ['status' => 'Doing', 'log' => []])->assertOk();
    expect($r2->json('data.log'))->toHaveCount(2)
        ->and($r2->json('data.log.1.aksi'))->toBe('ubah')
        ->and($r2->json('data.log.1.f'))->toBe(['status']);

    // the same person again right away merges into that entry
    $v = $r2->json('meta.version');
    $r3 = $this->withToken($token)->patchJson("/api/v1/bd/tasks/$id?version=$v", ['deadline' => '2026-12-30'])->assertOk();
    expect($r3->json('data.log'))->toHaveCount(2)->and($r3->json('data.log.1.f'))->toBe(['status', 'deadline']);
});

it('starts a recurring task on schedule and creates a single successor after late completion', function () {
    $this->freezeTime();
    $today = now('Asia/Jakarta')->toDateString();
    $token = loginAs(officeUser('u-novi'));
    $task = $this->withToken($token)->postJson('/api/v1/bd/tasks', [
        'name' => 'Daily recurring task',
        'status' => 'To Do',
        'ulang' => 'harian',
    ])->assertCreated()->assertJsonPath('data.deadline', $today)->assertJsonPath('data.status', 'Doing');
    $id = $task->json('data.id');

    $this->travel(1)->days();
    $this->artisan('bd:mulai-task-berulang')->assertSuccessful();
    $this->getJson("/api/v1/bd/tasks/$id")->assertOk()
        ->assertJsonPath('data.status', 'Doing')->assertJsonPath('data.deadline', $today);
    $this->patchJson("/api/v1/bd/tasks/$id?version=".$task->json('meta.version'), ['status' => 'Done'])
        ->assertOk()->assertJsonPath('data.status', 'Done');

    $successors = fn () => array_values(array_filter(app(BdRecords::class)->list('tasks'), fn ($row) => ($row['ulangDari'] ?? null) === $id));
    $next = now('Asia/Jakarta')->addDay()->toDateString();
    expect($successors())->toHaveCount(1)
        ->and($successors()[0])->toMatchArray(['status' => 'To Do', 'deadline' => $next, 'progress' => 0]);
    $this->postJson('/api/v1/bd/tasks', ['name' => 'Old client successor', 'ulangDari' => $id])
        ->assertCreated()->assertJsonPath('data.id', $successors()[0]['id']);
    expect($successors())->toHaveCount(1);

    $this->travel(1)->days();
    $this->artisan('bd:mulai-task-berulang')->assertSuccessful();
    expect($successors()[0])->toMatchArray(['status' => 'Doing', 'deadline' => $next]);
});

it('adds purchase orders in batch and records a realisation as the session user', function () {
    $token = loginAs(officeUser('u-novi'));
    $ids = $this->withToken($token)->postJson('/api/v1/bd/purchase-orders/batch', ['items' => [['item' => 'Tinta', 'amount' => 5000]]])
        ->assertCreated()->assertJsonPath('data.added', 1)->json('data.ids');

    $res = $this->withToken($token)->putJson("/api/v1/bd/purchase-orders/{$ids[0]}/realisasi", ['realisasi' => 4800, 'oleh' => 'spoofed'])
        ->assertOk()->assertJsonPath('data.result.realisasi', 4800)->assertJsonPath('data.record.status', 'Diterima');
    expect($res->json('data.record.prosesBy'))->toBe(officeUser('u-novi')['name']);

    $this->withToken($token)->postJson('/api/v1/bd/purchase-orders/batch', ['items' => []])->assertStatus(422);
    $this->withToken($token)->putJson('/api/v1/bd/purchase-orders/nope/realisasi', ['realisasi' => 1])->assertStatus(404);
});

it('edits the promos document with its version', function () {
    $token = loginAs(officeUser('u-novi'));
    $v = $this->withToken($token)->getJson('/api/v1/bd/settings')->assertOk()->json('meta.versions.promos');
    $this->withToken($token)->withHeader('If-Match', 'stale')->putJson('/api/v1/bd/settings/promos', ['value' => []])->assertStatus(409);
    $this->flushHeaders();
    $this->withToken($token)->withHeader('If-Match', $v)->putJson('/api/v1/bd/settings/promos', ['value' => [['id' => 'pm1', 'nama' => 'Promo']]])
        ->assertOk()->assertJsonPath('data.0.nama', 'Promo');
    expect(Modules::db('bd')->selectOne(bdSql("SELECT v FROM settings WHERE k='promos'"))->v)->toBe('[{"id":"pm1","nama":"Promo"}]');
});

/* G-25 (#364): tagWarna task-tag colors round-trip through the settings document. */
it('edits the tagWarna document with its version', function () {
    $token = loginAs(officeUser('u-novi'));
    $res = $this->withToken($token)->getJson('/api/v1/bd/settings')->assertOk();
    expect($res->json('data'))->toHaveKey('tagWarna');
    $v = $res->json('meta.versions.tagWarna');
    $this->withToken($token)->withHeader('If-Match', 'stale')->putJson('/api/v1/bd/settings/tagWarna', ['value' => []])->assertStatus(409);
    $this->flushHeaders();
    $this->withToken($token)->withHeader('If-Match', $v)->putJson('/api/v1/bd/settings/tagWarna', ['value' => ['penting' => '#ff0000', 'santai' => '#00ff00']])
        ->assertOk()->assertJsonPath('data.penting', '#ff0000')->assertJsonPath('data.santai', '#00ff00');
    expect(Modules::db('bd')->selectOne(bdSql("SELECT v FROM settings WHERE k='tagWarna'"))->v)->toBe('{"penting":"#ff0000","santai":"#00ff00"}');
    $this->withToken($token)->getJson('/api/v1/bd/settings/tagWarna')->assertOk()->assertJsonPath('data.penting', '#ff0000');
    $this->withToken($token)->getJson('/api/v1/bd/state')->assertOk()->assertJsonPath('data.tagWarna.penting', '#ff0000');
});

/* G-24 (#279): marketing reads its POs and files its own batch; realisasi stays bd-only. */
it('opens purchase-orders reads and batch to marketing, realisasi stays bd', function () {
    $mkt = loginAs(officeUser('u-aurel'));
    $this->withToken($mkt)->getJson('/api/v1/bd/purchase-orders')->assertOk()->assertJsonPath('error', null);
    $ids = $this->withToken($mkt)->postJson('/api/v1/bd/purchase-orders/batch', ['items' => [['item' => 'Kertas MKT', 'amount' => 1000]]])
        ->assertCreated()->json('data.ids');
    expect($ids)->toHaveCount(1);
    $this->withToken($mkt)->getJson('/api/v1/bd/purchase-orders/'.$ids[0])->assertOk();
    $this->withToken($mkt)->putJson("/api/v1/bd/purchase-orders/{$ids[0]}/realisasi", ['realisasi' => 900])
        ->assertStatus(403)->assertJsonPath('error.code', 'module_not_granted');
    $this->withToken($mkt)->getJson('/api/v1/bd/tasks')->assertStatus(403);
});

/* Kelola Akses: aksesHalaman (screens hidden per crew member) — any bd holder reads, only bd admins write. */
it('keeps the aksesHalaman document to bd admins', function () {
    $crew = loginAs(officeUser('u-novi'));
    $v = $this->withToken($crew)->getJson('/api/v1/bd/settings')->assertOk()->json('meta.versions.aksesHalaman');
    $this->withToken($crew)->withHeader('If-Match', $v)->putJson('/api/v1/bd/settings/aksesHalaman', ['value' => ['u-novi' => []]])
        ->assertStatus(403);
    $this->flushHeaders();
    app('auth')->forgetGuards();
    $admin = loginAs(officeUser('u-wandi'));
    $this->withToken($admin)->withHeader('If-Match', $v)->putJson('/api/v1/bd/settings/aksesHalaman', ['value' => ['u-novi' => ['purchasing']]])
        ->assertOk()->assertJsonPath('data.u-novi.0', 'purchasing');
    $this->flushHeaders();
    app('auth')->forgetGuards();
    $this->withToken($crew)->getJson('/api/v1/bd/settings')->assertOk()->assertJsonPath('data.aksesHalaman.u-novi.0', 'purchasing');
});
