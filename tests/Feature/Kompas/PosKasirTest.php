<?php

use App\Auth\AccountRepository;
use App\Modules\Account\Services\AccountService;
use Illuminate\Testing\TestResponse;

/* u-wandi is superadmin; u-novi holds finance (granted pos, not its admin);
   u-adit holds neither.
   Two test-isolation rules apply to every test below:
   - ONE legacy session user per test: Sesi is request-scoped and the first
     resolution sticks for the rest of the test.
   - UNIQUE order ids per run: pos_pastikan()'s CREATE TABLE commits the
     per-test transaction (MySQL DDL), so rows leak across tests and runs. */

function posAllow(string $uid, bool $admin = false): void
{
    $account = app(AccountService::class);
    $account->syncModulesCore([['key' => 'pos', 'label' => 'POS']]);
    $account->setModuleAccessCore('test', $uid, 'pos', true);
    if ($admin) {
        app(AccountRepository::class)->grantAdmin($uid, 'pos');
    }
}

function posPost(array $body): TestResponse
{
    return test()->call('POST', '/kompas-api-mysql/api.php', [], [], [], ['CONTENT_TYPE' => 'text/plain'], json_encode($body));
}

function posUid(): string
{
    return 'T-'.substr(str_replace('.', '', (string) microtime(true)), -8).'-'.mt_rand(100, 999);
}

function posOrder(string $id): array
{
    return ['id' => $id, 'tgl' => '2026-10-27', 'status' => 'open',
        'items' => [['menu' => 'Kopi Susu', 'qty' => 2, 'harga' => 18000]], 'meja' => 'A1'];
}

function posSetting(): array
{
    return ['users' => [['nama' => 'Admin', 'pin' => '1234', 'role' => 'admin', 'aktif' => true],
        ['nama' => 'Kasir', 'pin' => '0000', 'role' => 'kasir', 'aktif' => true]],
        'menu' => new stdClass, 'menuBaru' => [], 'sc' => 5, 'pb1' => 10];
}

it('legacy: posList without a session is rejected', function () {
    posPost(['action' => 'posList'])->assertJsonPath('ok', false)
        ->assertJsonPath('error', fn ($e) => str_starts_with($e, 'sesi_tidak_sah:'));
});

it('legacy: posList without the pos module is rejected', function () {
    posAllow('u-wandi');
    posPost(['action' => 'posList', 'sesi' => legacySesi(officeUser('u-adit'))])->assertJsonPath('ok', false)
        ->assertJsonPath('error', fn ($e) => str_starts_with($e, 'tanpa_modul:'));
});

it('legacy: posList returns orders, setting and ver', function () {
    posAllow('u-wandi');
    $sesi = legacySesi(officeUser('u-wandi'));
    $id = posUid();
    posPost(['action' => 'posSimpan', 'sesi' => $sesi, 'base' => 0, 'order' => posOrder($id)])->assertJsonPath('ok', true);
    $listed = posPost(['action' => 'posList', 'sesi' => $sesi, 'dari' => '2026-01-01'])->assertOk()
        ->assertJsonPath('ok', true)->assertJsonStructure(['data' => ['orders', 'setting', 'ver']])->json('data');
    $row = collect($listed['orders'])->firstWhere('id', $id);
    expect($row['meja'])->toBe('A1')->and($row['updatedAt'])->toBeGreaterThan(0)
        ->and($listed['ver'])->toBeGreaterThanOrEqual($row['updatedAt']);
});

it('legacy: posSimpan validates, saves one row, and refuses a stale base with the server row', function () {
    posAllow('u-wandi');
    $sesi = legacySesi(officeUser('u-wandi'));
    posPost(['action' => 'posSimpan', 'sesi' => $sesi, 'order' => ['id' => 'bad id!', 'status' => 'open', 'items' => []]])
        ->assertJsonPath('ok', false)->assertJsonPath('error', 'Id order tidak sah.');
    $id = posUid();
    posPost(['action' => 'posSimpan', 'sesi' => $sesi, 'order' => ['id' => $id, 'status' => 'lunas', 'items' => []]])
        ->assertJsonPath('error', 'Status order tidak sah: lunas');

    $saved = posPost(['action' => 'posSimpan', 'sesi' => $sesi, 'base' => 0, 'order' => posOrder($id)])
        ->assertOk()->assertJsonPath('ok', true)->json('data');
    expect($saved['id'])->toBe($id)->and($saved['updatedAt'])->toBeGreaterThan(0);

    // a device that loaded the row at version 0 saves AFTER it was stored: refused, server row returned
    posPost(['action' => 'posSimpan', 'sesi' => $sesi, 'base' => 0, 'order' => posOrder($id) + ['updatedAt' => $saved['updatedAt'] + 5]])
        ->assertJsonPath('ok', false)->assertJsonPath('konflik', true)
        ->assertJsonPath('server.updatedAt', $saved['updatedAt']);
    // same-base retry (e.g. after offline) is accepted and stays findable
    posPost(['action' => 'posSimpan', 'sesi' => $sesi, 'base' => $saved['updatedAt'], 'order' => array_merge(posOrder($id), ['status' => 'paid'])])
        ->assertJsonPath('ok', true);
    expect(collect(posPost(['action' => 'posList', 'sesi' => $sesi, 'dari' => '2026-01-01'])->json('data.orders'))->firstWhere('id', $id)['status'])->toBe('paid');
});

it('legacy: posSetting keeps one active admin and known keys only', function () {
    posAllow('u-wandi');
    $sesi = legacySesi(officeUser('u-wandi'));
    posPost(['action' => 'posSetting', 'sesi' => $sesi, 'data' => ['users' => [], 'sc' => 5, 'pb1' => 10]])
        ->assertJsonPath('ok', false)->assertJsonPath('error', 'Harus tetap ada minimal satu Admin aktif.');
    posPost(['action' => 'posSetting', 'sesi' => $sesi, 'data' => ['users' => [['nama' => 'A', 'role' => 'admin']], 'sc' => 99, 'pb1' => 10]])
        ->assertJsonPath('error', 'Persen SC/PB1 harus 0–50.');
    posPost(['action' => 'posSetting', 'sesi' => $sesi, 'data' => posSetting() + ['printer' => ['lebar' => 80]]])
        ->assertJsonPath('ok', true);
    $set = posPost(['action' => 'posList', 'sesi' => $sesi])->json('data.setting');
    expect($set['sc'])->toBe(5)->and($set['users'][1]['nama'])->toBe('Kasir')->and(isset($set['printer']))->toBeFalse();
});

it('legacy: posEkspor/posImpor round-trip; the import only adds', function () {
    posAllow('u-wandi');
    $sesi = legacySesi(officeUser('u-wandi'));
    $id = posUid();
    posPost(['action' => 'posSimpan', 'sesi' => $sesi, 'base' => 0, 'order' => posOrder($id)])->assertJsonPath('ok', true);
    posPost(['action' => 'posSetting', 'sesi' => $sesi, 'data' => posSetting()])->assertJsonPath('ok', true);
    $file = posPost(['action' => 'posEkspor', 'sesi' => $sesi])->assertOk()->assertJsonPath('ok', true)->json('data');
    expect($file['format'])->toBe('lm-pos-cadangan')->and($file['orders'])->not->toBeEmpty();

    // the row just saved is inside the file exactly once
    expect(collect($file['orders'])->where('id', $id))->toHaveCount(1);

    // same file uploaded again: every order skipped, nothing overwritten, setting not reinstalled
    $again = posPost(['action' => 'posImpor', 'sesi' => $sesi, 'orders' => [['id' => $id, 'tgl' => '2026-10-27', 'status' => 'open', 'items' => []]],
        'setting' => $file['setting']])->assertJsonPath('ok', true)->json('data');
    expect($again['ada'])->toBe(1)->and($again['baru'])->toBe(0)->and($again['setting'])->toBeFalse();

    // one good row is added, one bad row counted, missing orders = empty import
    $id2 = posUid();
    $mixed = posPost(['action' => 'posImpor', 'sesi' => $sesi,
        'orders' => [['id' => $id2, 'tgl' => '2026-10-27', 'status' => 'open', 'items' => []], ['id' => 'rusak']],
        'setting' => posSetting()])->json('data');
    expect($mixed['baru'])->toBe(1)->and($mixed['tolak'])->toBe(1);
    posPost(['action' => 'posImpor', 'sesi' => $sesi, 'orders' => 'bukan-array'])->assertJsonPath('ok', true);
});

it('v1: pos orders without the pos module are refused', function () {
    posAllow('u-wandi', true);
    $h = fn (string $t) => ['Authorization' => 'Bearer '.$t];
    $this->getJson('/api/v1/kompas/pos/orders', $h(loginAs(officeUser('u-adit'))))->assertStatus(403);
    $this->postJson('/api/v1/kompas/pos/orders', ['order' => posOrder(posUid())], $h(loginAs(officeUser('u-adit'))))->assertStatus(403);
});

it('v1: pos save/conflict/backup/restore flow', function () {
    posAllow('u-wandi', true);
    // NOTE: one Sanctum user per test — the guard caches the first user for
    // the rest of the test.
    $h = fn (string $t) => ['Authorization' => 'Bearer '.$t];
    $token = loginAs(officeUser('u-wandi'));
    $id = posUid();
    $this->getJson('/api/v1/kompas/pos/orders?dari=2026-01-01', $h($token))->assertOk()->assertJsonStructure(['data' => ['orders', 'ver']]);

    $saved = $this->postJson('/api/v1/kompas/pos/orders', ['order' => posOrder($id)], $h($token))
        ->assertCreated()->json('data');
    $this->postJson('/api/v1/kompas/pos/orders', ['order' => posOrder($id), 'base' => 0], $h($token))
        ->assertStatus(409)->assertJsonPath('error.code', 'version_conflict');
    $this->postJson('/api/v1/kompas/pos/orders', ['order' => array_merge(posOrder($id), ['status' => 'batal']), 'base' => $saved['updatedAt']], $h($token))
        ->assertCreated();

    $this->getJson('/api/v1/kompas/pos/backup', $h($token))->assertOk()->assertJsonPath('data.format', 'lm-pos-cadangan');
    $id2 = posUid();
    $this->postJson('/api/v1/kompas/pos/restore', ['orders' => [posOrder($id2)], 'setting' => posSetting()], $h($token))
        ->assertCreated()->assertJsonPath('data.baru', 1);
    expect($this->putJson('/api/v1/kompas/pos/setting', posSetting() + ['printer' => ['x' => 1]], $h($token))
        ->assertOk()->json('data'))->toHaveKey('ts');
});

it('v1: a non-admin pos holder reads and saves orders but cannot touch the setting', function () {
    posAllow('u-novi');
    $h = fn (string $t) => ['Authorization' => 'Bearer '.$t];
    // granted the module but not its admin: reads and order writes pass, setting writes do not
    $kasir = loginAs(officeUser('u-novi'));
    $this->getJson('/api/v1/kompas/pos/orders', $h($kasir))->assertOk();
    $this->postJson('/api/v1/kompas/pos/orders', ['order' => posOrder(posUid())], $h($kasir))->assertCreated();
    $this->putJson('/api/v1/kompas/pos/setting', posSetting(), $h($kasir))->assertStatus(403);
    $this->postJson('/api/v1/kompas/pos/restore', ['orders' => []], $h($kasir))->assertStatus(403);
    $this->postJson('/api/v1/kompas/pos/orders/example/void', ['base' => 1, 'alasan' => 'Salah'], $h($kasir))->assertStatus(403);
});

it('v1: only a versioned paid order can be voided and its history is immutable', function () {
    posAllow('u-wandi', true);
    $headers = ['Authorization' => 'Bearer '.loginAs(officeUser('u-wandi'))];
    $id = posUid();
    $paid = array_merge(posOrder($id), ['status' => 'paid', 'payments' => [['method' => 'CASH', 'amount' => 36000]]]);
    $version = $this->postJson('/api/v1/kompas/pos/orders', ['order' => $paid], $headers)->assertCreated()->json('data.updatedAt');
    $url = "/api/v1/kompas/pos/orders/$id/void";
    $this->postJson($url, ['alasan' => 'Salah input'], $headers)->assertStatus(428);
    $this->postJson($url, ['base' => $version, 'alasan' => ' '], $headers)->assertStatus(422);
    $this->postJson($url, ['base' => $version + 1, 'alasan' => 'Salah input'], $headers)->assertStatus(409);
    // A refusal carries the stored row, so a client can drop it from its queue.
    $this->postJson('/api/v1/kompas/pos/orders', ['order' => array_merge($paid, ['status' => 'batal']), 'base' => $version], $headers)
        ->assertStatus(409)->assertJsonPath('error.details.server.status', 'paid');
    $void = $this->postJson($url, ['base' => $version, 'alasan' => 'Salah input'], $headers)
        ->assertOk()->assertJsonPath('data.order.status', 'void')->assertJsonPath('data.order.voidOlehId', 'u-wandi')
        ->assertJsonPath('data.order.voidAlasan', 'Salah input')->json('data.order');
    expect($void['payments'])->toBe($paid['payments'])->and($void['updatedAt'])->toBeGreaterThan($version);
    $this->postJson('/api/v1/kompas/pos/orders', ['order' => $paid, 'base' => $void['updatedAt']], $headers)
        ->assertStatus(409)->assertJsonPath('error.details.server.status', 'void');
    // A backup that holds a void restores it: the trail must survive.
    $lain = posUid();
    $this->postJson('/api/v1/kompas/pos/restore', ['orders' => [array_merge($void, ['id' => $lain])]], $headers)
        ->assertCreated()->assertJsonPath('data.baru', 1)->assertJsonPath('data.tolak', 0);
    $this->postJson($url, ['base' => $void['updatedAt'], 'alasan' => 'Salah input'], $headers)->assertStatus(422);
});
