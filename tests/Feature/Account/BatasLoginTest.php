<?php

/*
| Login hardening (Des 2026): five wrong PINs lock the account from every IP,
| and HR / Finance / owner tokens last 12 hours instead of 30 days.
*/

use App\Auth\AccountRepository;
use App\Auth\OfficeAccess;
use App\Modules\Account\Services\BatasLogin;
use Illuminate\Support\Carbon;

function blUser(string $id, string $pin): array
{
    app(AccountRepository::class)->insertUser(['id' => $id, 'name' => "Bl {$id}", 'pin' => $pin, 'active' => 1, 'keterangan' => 'Bar']);
    app(OfficeAccess::class)->forgetUser($id);
    BatasLogin::berhasil("Bl {$id}");

    return ['id' => $id, 'name' => "Bl {$id}", 'pin' => $pin];
}

it('locks the account after five wrong PINs, even from another IP', function () {
    $u = blUser('u-bl-1', '5791');
    for ($i = 0; $i < BatasLogin::MAKS_GAGAL; $i++) {
        test()->withServerVariables(['REMOTE_ADDR' => "10.0.0.{$i}"])
            ->postJson('/api/v1/auth/login', ['login' => $u['name'], 'pin' => '0000'])->assertStatus(401);
    }

    test()->withServerVariables(['REMOTE_ADDR' => '10.0.9.9'])
        ->postJson('/api/v1/auth/login', ['login' => $u['name'], 'pin' => '5791'])
        ->assertStatus(429)
        ->assertJsonPath('error.code', 'too_many_attempts');
});

it('forgets earlier mistakes after a correct PIN', function () {
    $u = blUser('u-bl-2', '5791');
    for ($i = 0; $i < BatasLogin::MAKS_GAGAL - 1; $i++) {
        test()->postJson('/api/v1/auth/login', ['login' => $u['name'], 'pin' => '0000'])->assertStatus(401);
    }
    test()->postJson('/api/v1/auth/login', ['login' => $u['name'], 'pin' => '5791'])->assertOk();
    test()->postJson('/api/v1/auth/login', ['login' => $u['name'], 'pin' => '0000'])->assertStatus(401);
});

it('gives HR a 12-hour token and crew a 30-day token', function () {
    Carbon::setTestNow('2026-12-20 08:00:00');
    $hr = blUser('u-bl-hr', '5791');
    app(AccountRepository::class)->grantAdmin('u-bl-hr', 'hris');
    app(OfficeAccess::class)->forgetUser('u-bl-hr');
    $kru = blUser('u-bl-kru', '8264');

    $jamHr = Carbon::parse(test()->postJson('/api/v1/auth/login', ['login' => $hr['name'], 'pin' => '5791'])
        ->assertOk()->json('data.expiresAt'));
    $jamKru = Carbon::parse(test()->postJson('/api/v1/auth/login', ['login' => $kru['name'], 'pin' => '8264'])
        ->assertOk()->json('data.expiresAt'));

    expect($jamHr->equalTo(now()->addHours(12)))->toBeTrue()
        ->and($jamKru->equalTo(now()->addDays(30)))->toBeTrue();
    Carbon::setTestNow();
});
