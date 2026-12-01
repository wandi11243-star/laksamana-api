<?php

/*
| Legacy `changePin` must prove who is calling. The old backend took only
| {name, newPin}, so anyone who knew a name could set that account's PIN.
*/

use App\Auth\AccountRepository;
use App\Support\Modules;

/** A fresh Office user, so these tests never depend on who is in the restored data. */
function pinUser(string $id, string $name, string $pin = '2468'): array
{
    app(AccountRepository::class)->insertUser(
        ['id' => $id, 'name' => $name, 'pin' => $pin, 'active' => 1, 'keterangan' => '']);

    return officeUser($id);
}

function changePinCall(array $body)
{
    return test()->legacyPost('/account-api-mysql/api.php', ['action' => 'changePin'] + $body);
}

function storedPin(string $id): string
{
    $table = AccountRepository::onCore() ? 'SELECT pin FROM `user` WHERE legacy_id = ?' : 'SELECT pin FROM `users` WHERE id = ?';

    return (string) Modules::db('account')->selectOne($table, [$id])->pin;
}

it('refuses to change a PIN when only the name is sent', function () {
    $victim = pinUser('u-pin-victim', 'Pin Victim');

    changePinCall(['name' => $victim['name'], 'newPin' => '9999'])
        ->assertJson(['ok' => false, 'error' => 'invalid_token']);

    expect(storedPin($victim['id']))->toBe('2468');
});

it('refuses an unknown session token', function () {
    $victim = pinUser('u-pin-victim', 'Pin Victim');

    changePinCall(['sesi' => str_repeat('a', 64), 'name' => $victim['name'], 'newPin' => '9999'])
        ->assertJson(['ok' => false, 'error' => 'invalid_token']);

    expect(storedPin($victim['id']))->toBe('2468');
});

it('does not reveal whether the new PIN is well formed before the caller is known', function () {
    changePinCall(['name' => 'Anybody', 'newPin' => 'abc'])
        ->assertJson(['ok' => false, 'error' => 'invalid_token']);
});

it("refuses to change another user's PIN with a valid session", function () {
    $attacker = pinUser('u-pin-attacker', 'Pin Attacker', '1357');
    $victim = pinUser('u-pin-victim', 'Pin Victim');
    $sesi = legacySesi($attacker);

    changePinCall(['sesi' => $sesi, 'name' => $victim['name'], 'newPin' => '9999'])
        ->assertJson(['ok' => false, 'error' => 'forbidden']);

    expect(storedPin($victim['id']))->toBe('2468')
        ->and(storedPin($attacker['id']))->toBe('1357');
});

it('changes the PIN of the session owner', function () {
    $me = pinUser('u-pin-me', 'Pin Owner');
    $sesi = legacySesi($me);

    // The old Office sends the display name with its own casing and spacing.
    changePinCall(['sesi' => $sesi, 'name' => '  PIN OWNER ', 'newPin' => '8642'])
        ->assertExactJson(['ok' => true]);

    expect(storedPin($me['id']))->toBe('8642');
});

it('changes only the session owner when two accounts share a name', function () {
    $me = pinUser('u-pin-twin-a', 'Pin Twin', '1357');
    $other = pinUser('u-pin-twin-b', 'Pin Twin', '2468');
    $sesi = legacySesi($me);

    changePinCall(['sesi' => $sesi, 'newPin' => '8642'])->assertExactJson(['ok' => true]);

    expect(storedPin($me['id']))->toBe('8642')
        ->and(storedPin($other['id']))->toBe('2468');
});

it('still validates the new PIN for a signed-in user', function () {
    $me = pinUser('u-pin-me', 'Pin Owner');
    $sesi = legacySesi($me);

    changePinCall(['sesi' => $sesi, 'newPin' => '12'])->assertJson(['ok' => false, 'error' => 'bad_pin']);

    expect(storedPin($me['id']))->toBe('2468');
});

it('refuses the session of a deactivated account', function () {
    $me = pinUser('u-pin-me', 'Pin Owner');
    $sesi = legacySesi($me);
    setUserActive($me['id'], false);

    changePinCall(['sesi' => $sesi, 'newPin' => '8642'])->assertJson(['ok' => false, 'error' => 'invalid_token']);

    expect(storedPin($me['id']))->toBe('2468');
});
