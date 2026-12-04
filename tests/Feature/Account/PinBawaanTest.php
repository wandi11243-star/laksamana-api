<?php

/*
| Accounts still on the default PIN 1111 must choose their own PIN at login
| (owner, Des 2026), and 1111 is never accepted as a new PIN.
*/

use App\Auth\AccountRepository;
use App\Auth\OfficeAccess;

function pbUser(string $id, string $pin): array
{
    app(AccountRepository::class)->insertUser(['id' => $id, 'name' => "Pb {$id}", 'pin' => $pin, 'active' => 1, 'keterangan' => 'Bar']);
    app(OfficeAccess::class)->forgetUser($id);

    return officeUser($id);
}

it('asks an account on PIN 1111 to change it, at login and on /me', function () {
    pbUser('u-pb-1', '1111');

    $login = test()->postJson('/api/v1/auth/login', ['login' => 'Pb u-pb-1', 'pin' => '1111'])->assertOk();
    expect($login->json('data.user.harusGantiPin'))->toBeTrue();

    app('auth')->forgetGuards();
    test()->withToken($login->json('data.token'))->getJson('/api/v1/me')
        ->assertOk()->assertJsonPath('data.harusGantiPin', true);
});

it('does not ask an account with its own PIN', function () {
    pbUser('u-pb-2', '2468');

    test()->postJson('/api/v1/auth/login', ['login' => 'Pb u-pb-2', 'pin' => '2468'])
        ->assertOk()->assertJsonPath('data.user.harusGantiPin', false);
});

it('refuses 1111 as the new PIN and clears the request after a real change', function () {
    pbUser('u-pb-3', '1111');
    $token = test()->postJson('/api/v1/auth/login', ['login' => 'Pb u-pb-3', 'pin' => '1111'])->json('data.token');

    app('auth')->forgetGuards();
    test()->withToken($token)->putJson('/api/v1/me/pin', ['currentPin' => '1111', 'newPin' => '1111'])
        ->assertStatus(422);

    pbUser('u-pb-4', '2468');
    $t4 = test()->postJson('/api/v1/auth/login', ['login' => 'Pb u-pb-4', 'pin' => '2468'])->json('data.token');
    app('auth')->forgetGuards();
    test()->withToken($t4)->putJson('/api/v1/me/pin', ['currentPin' => '2468', 'newPin' => '1111'])
        ->assertStatus(422)->assertJsonPath('error.code', 'default_pin');

    app('auth')->forgetGuards();
    test()->withToken($token)->putJson('/api/v1/me/pin', ['currentPin' => '1111', 'newPin' => '5791'])->assertOk();
    app('auth')->forgetGuards();
    test()->withToken($token)->getJson('/api/v1/me')->assertJsonPath('data.harusGantiPin', false);
});
