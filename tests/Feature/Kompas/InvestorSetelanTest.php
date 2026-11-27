<?php

use Illuminate\Support\Facades\Storage;

/* Investor Compass settings + management fee. u-dwipa holds investor (not admin); u-wandi is superadmin. */

beforeEach(fn () => Storage::fake('local'));

it('lets only the investor admin save the settings, with the version', function () {
    $admin = loginAs(officeUser('u-wandi'));
    $v = test()->withToken($admin)->getJson('/api/v1/kompas/investor/settings')->assertOk()->json('meta.version');
    test()->withToken($admin)->putJson('/api/v1/kompas/investor/settings', ['fee' => ['penerima' => [['akunId' => 'u-dwipa', 'persen' => 50]]]], ['If-Match' => $v])
        ->assertStatus(422);
    test()->withToken($admin)->putJson('/api/v1/kompas/investor/settings', ['fee' => ['penerima' => [['akunId' => 'u-dwipa', 'nama' => 'Dwipa', 'persen' => 100]]]], ['If-Match' => 'x'])
        ->assertStatus(409);
    test()->withToken($admin)->putJson('/api/v1/kompas/investor/settings', ['fee' => ['penerima' => [['akunId' => 'u-dwipa', 'nama' => 'Dwipa', 'persen' => 100]]], 'roles' => ['u-dwipa' => 'management']], ['If-Match' => $v])
        ->assertOk();
});

it('shows a plain investor only their own levels and keeps the fee list from them', function () {
    Storage::disk('local')->put('investor/setelan.json', json_encode(['roles' => ['u-dwipa' => 'investor'], 'fee' => ['penerima' => [['akunId' => 'u-dwipa', 'nama' => 'Dwipa', 'persen' => 100]]]]));
    $res = test()->withToken(loginAs(officeUser('u-dwipa')))->getJson('/api/v1/kompas/investor/settings')->assertOk();
    expect($res->json('data.saya.tingkat.fee'))->toBe(1) // a recipient opens the fee page even as investor
        ->and($res->json('data.saya.tingkat.akses'))->toBe(0)
        ->and($res->json('data.saya.penerimaFee'))->toBeTrue()
        ->and($res->json('data.fee'))->toBeNull()
        ->and($res->json('data.matrix'))->toBeNull();
});

it('refuses the management fee to an investor outside the composition', function () {
    test()->withToken(loginAs(officeUser('u-dwipa')))->getJson('/api/v1/kompas/investor/management-fee')->assertStatus(403);
});
