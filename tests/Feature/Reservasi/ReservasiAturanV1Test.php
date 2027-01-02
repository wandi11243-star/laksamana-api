<?php

use App\Modules\Reservasi\Services\ReservasiRecords;
use App\Support\Modules;

/* Booking rules per day through the API (owner, Dec 2026). 2031-07-12 is a Saturday. */

beforeEach(function () {
    config(['laksamana.modules.reservasi.data_dir' => storage_path('framework/testing/reservasi-db')]);
});

function raKunci(): array
{
    return ['If-Match' => ReservasiRecords::version(app(ReservasiRecords::class)->section('aturanReservasi'))];
}
function raAturan(array $ubah = []): array
{
    return array_replace_recursive([
        'batasJam' => ['aktif' => true, 'hari' => [6], 'tanggal' => [], 'jam' => '22:00'],
        'wajibDp' => ['aktif' => true, 'hari' => [6], 'tanggal' => []],
    ], $ubah);
}
function raTamu(array $isi = []): array
{
    return $isi + ['name' => 'Tamu Aturan', 'date' => '2031-07-12', 'time' => '19:00', 'pax' => 2, 'status' => 'Pending', 'dpStatus' => 'Belum'];
}
/** Take the module-admin right away inside the test's transaction: only `reservasi` is left. */
function raJadiKru(string $id): void
{
    $db = Modules::db('account');
    $db->table('admins')->where('user_id', $id)->delete();
    $db->table('grants')->where('user_id', $id)->delete();
    $db->table('grants')->insert(['user_id' => $id, 'module' => 'reservasi', 'access' => 1]);
}

it('saves the rules, enforces them, and records who passed without DP', function () {
    $api = $this->withToken(loginAs(officeUser('u-wandi')));
    $api->putJson('/api/v1/reservasi/master/aturanReservasi', ['value' => raAturan()], raKunci())->assertOk();
    $url = '/api/v1/reservasi/reservations';

    expect($api->postJson($url, raTamu(['time' => '22:30']))->assertStatus(422)->json('error.message'))->toContain('sebelum 22.00');
    expect($api->postJson($url, raTamu())->assertStatus(422)->json('error.message'))->toContain('wajib DP');
    $ada = $api->postJson($url, raTamu(['tanpaDpAlasan' => 'Tamu owner']))->assertCreated()->assertJsonPath('data.tanpaDpAlasan', 'Tamu owner');
    $log = $api->getJson('/api/v1/reservasi/audit')->json('data');
    expect(array_column($log, 'action'))->toContain('Reservasi Tanpa DP', 'Ubah Aturan Reservasi');

    // staying put is never judged; another day is free; moving in is judged
    $id = $ada->json('data.id');
    $api->patchJson("$url/$id", ['pax' => 5], ['If-Match' => $ada->json('meta.version')])->assertOk();
    $lain = $api->postJson($url, raTamu(['date' => '2031-07-14', 'time' => '23:00']))->assertCreated();
    $api->patchJson($url.'/'.$lain->json('data.id'), ['date' => '2031-07-12'], ['If-Match' => $lain->json('meta.version')])->assertStatus(422);
});

it('refuses malformed rules', function (array $ubah) {
    $this->withToken(loginAs(officeUser('u-wandi')))
        ->putJson('/api/v1/reservasi/master/aturanReservasi', ['value' => raAturan($ubah)], raKunci())->assertStatus(422);
})->with([[['batasJam' => ['jam' => '25:00']]], [['wajibDp' => ['hari' => [7]]]], [['wajibDp' => ['tanggal' => ['besok']]]], [['lain' => 1]]]);

it('keeps the rules out of the crew\'s hands, whole-master writes included', function () {
    $user = officeUser('u-wandi');
    app(ReservasiRecords::class)->putSection('aturanReservasi', raAturan(), raKunci()['If-Match']);
    raJadiKru('u-wandi');
    $rec = app(ReservasiRecords::class);
    $rec->putSection('users', [['id' => 'u-wandi', 'name' => $user['name'], 'role' => 'host']], ReservasiRecords::version($rec->section('users')));

    $api = $this->withToken(loginAs($user));
    $api->putJson('/api/v1/reservasi/master/aturanReservasi', ['value' => raAturan(['wajibDp' => ['aktif' => false]])], raKunci())->assertForbidden();
    expect($api->postJson('/api/v1/reservasi/reservations', raTamu(['tanpaDpAlasan' => 'coba']))->assertStatus(422)->json('error.message'))->toContain('wajib DP');

    $m = $rec->master();
    $rec->putMaster(array_diff_key($m['value'], ['aturanReservasi' => 1]), $m['version']);
    expect($rec->section('aturanReservasi'))->toBe(raAturan());
});

it('allows admin VIP bookings and rechecks Saturday when VIP is removed', function () {
    $api = $this->withToken(loginAs(officeUser('u-wandi')));
    $api->putJson('/api/v1/reservasi/master/aturanReservasi', ['value' => raAturan()], raKunci())->assertOk();
    $url = '/api/v1/reservasi/reservations';
    foreach (['21:59' => 'wajib DP', '22:00' => 'sebelum 22.00'] as $time => $message) {
        $res = $api->postJson($url, raTamu(['vip' => true, 'time' => $time]))->assertCreated()->assertJsonPath('data.vip', true);
        $patch = $api->patchJson($url.'/'.$res->json('data.id'), ['vip' => false], ['If-Match' => $res->json('meta.version')]);
        expect($patch->assertStatus(422)->json('error.message'))->toContain($message);
    }
});

it('prevents hosts from marking a new or existing reservation VIP', function () {
    $user = officeUser('u-wandi');
    raJadiKru('u-wandi');
    $rec = app(ReservasiRecords::class);
    $rec->putSection('users', [['id' => 'u-wandi', 'name' => $user['name'], 'role' => 'host']], ReservasiRecords::version($rec->section('users')));
    $api = $this->withToken(loginAs($user));
    $url = '/api/v1/reservasi/reservations';
    $api->postJson($url, raTamu(['vip' => true]))->assertForbidden();
    $res = $api->postJson($url, raTamu(['date' => '2031-07-14']))->assertCreated();
    $api->patchJson($url.'/'.$res->json('data.id'), ['vip' => true], ['If-Match' => $res->json('meta.version')])->assertForbidden();
});

it('lets a reservation manager mark an existing booking VIP', function () {
    $user = officeUser('u-wandi');
    raJadiKru('u-wandi');
    $rec = app(ReservasiRecords::class);
    $rec->putSection('users', [['id' => 'u-wandi', 'name' => $user['name'], 'role' => 'manager']], ReservasiRecords::version($rec->section('users')));
    $rec->putSection('aturanReservasi', raAturan(), raKunci()['If-Match']);
    $api = $this->withToken(loginAs($user));
    $url = '/api/v1/reservasi/reservations';
    $res = $api->postJson($url, raTamu(['date' => '2031-07-14']))->assertCreated();
    $api->patchJson($url.'/'.$res->json('data.id'), ['vip' => true, 'date' => '2031-07-12', 'time' => '22:00'], ['If-Match' => $res->json('meta.version')])
        ->assertOk()->assertJsonPath('data.vip', true);
});
