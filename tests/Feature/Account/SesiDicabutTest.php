<?php

/*
| LM-SEC-012: a login issued earlier must not survive deactivation, reactivation,
| a PIN change or reset, or a deleted account whose id is used again.
| Self-contained users; one identity per request (forgetGuards between them).
*/

use App\Auth\AccountRepository;
use App\Auth\OfficeAccess;
use App\Modules\Account\Services\AccountService;
use App\Modules\Automation\Http\Middleware\RequireAutomationToken;

function sdUser(string $id, string $name, bool $superadmin = false): array
{
    $repo = app(AccountRepository::class);
    $repo->insertUser(['id' => $id, 'name' => $name, 'pin' => '2468', 'active' => 1, 'keterangan' => 'Bar']);
    if ($superadmin) {
        $repo->grantAdmin($id, '*');
    }
    app(OfficeAccess::class)->forgetUser($id);

    return officeUser($id);
}

/** A signed-in device: [v1 token, old session token]. */
function sdLogin(array $u): array
{
    app('auth')->forgetGuards();
    $device = [loginAs($u), legacySesi($u)];
    app('auth')->forgetGuards();

    return $device;
}

/** Which of the two logins of a device still work: [v1, old session]. */
function sdAlive(array $device): array
{
    app('auth')->forgetGuards();
    $v1 = test()->withToken($device[0])->getJson('/api/v1/me')->status() === 200;
    app('auth')->forgetGuards();
    $sesi = (bool) test()->legacyPost('/account-api-mysql/api.php', ['action' => 'whoami', 'token' => $device[1]])->json('ok');

    return [$v1, $sesi];
}

function sdAs(string $token, string $method, string $uri, array $body = [])
{
    app('auth')->forgetGuards();

    return test()->withToken($token)->json($method, $uri, $body);
}

function sdSetup(): array
{
    [$admin] = sdLogin(sdUser('u-sd-admin', 'Sd Admin', true));
    $user = sdUser('u-sd-kru', 'Sd Kru');

    return [$admin, $user, sdLogin($user)];
}

it('keeps old logins dead after the account is reactivated', function () {
    [$admin, , $device] = sdSetup();
    expect(sdAlive($device))->toBe([true, true]);

    sdAs($admin, 'PUT', '/api/v1/account/users/u-sd-kru/active', ['active' => false])->assertOk();
    expect(sdAlive($device))->toBe([false, false]);

    sdAs($admin, 'PUT', '/api/v1/account/users/u-sd-kru/active', ['active' => true])->assertOk();
    expect(sdAlive($device))->toBe([false, false])
        ->and(sdAlive(sdLogin(officeUser('u-sd-kru'))))->toBe([true, true]);
});

it('revokes on reactivation when the account was switched off by a writer that does not revoke', function () {
    [$admin, , $device] = sdSetup();
    setUserActive('u-sd-kru', false); // like the old Office PHP: only the flag

    sdAs($admin, 'PUT', '/api/v1/account/users/u-sd-kru/active', ['active' => true])->assertOk();
    expect(sdAlive($device))->toBe([false, false]);
});

it('does not sign anyone out when an active account is "activated" or edited without a new PIN', function () {
    [$admin, , $device] = sdSetup();

    sdAs($admin, 'PUT', '/api/v1/account/users/u-sd-kru/active', ['active' => true])->assertOk();
    sdAs($admin, 'PATCH', '/api/v1/account/users/u-sd-kru', ['name' => 'Sd Kru', 'keterangan' => 'Kitchen'])->assertOk();

    expect(sdAlive($device))->toBe([true, true]);
});

it('ends every login when a superadmin resets the PIN', function () {
    [$admin, , $device] = sdSetup();

    sdAs($admin, 'PATCH', '/api/v1/account/users/u-sd-kru', ['name' => 'Sd Kru', 'keterangan' => 'Bar', 'pin' => '9753'])->assertOk();

    expect(sdAlive($device))->toBe([false, false]);
});

it('keeps this device and ends the others when the owner changes the PIN (v1)', function () {
    $u = sdUser('u-sd-kru', 'Sd Kru');
    $other = sdLogin($u);
    $mine = sdLogin($u);

    sdAs($mine[0], 'PUT', '/api/v1/me/pin', ['currentPin' => '2468', 'newPin' => '8642'])->assertOk();

    expect(sdAlive($other))->toBe([false, false])
        ->and(sdAlive($mine)[0])->toBeTrue();
});

it('keeps the asking session and ends the others on the legacy changePin', function () {
    $u = sdUser('u-sd-kru', 'Sd Kru');
    $other = sdLogin($u);
    $mine = sdLogin($u);

    test()->legacyPost('/account-api-mysql/api.php', ['action' => 'changePin', 'sesi' => $mine[1], 'newPin' => '8642'])
        ->assertJson(['ok' => true]);

    expect(sdAlive($other))->toBe([false, false])
        ->and(sdAlive($mine)[1])->toBeTrue();
});

it('keeps a machine token over a PIN reset and drops it when the account is switched off', function () {
    [$admin] = sdSetup();
    $machine = app(AccountRepository::class)->tokenOwner('u-sd-kru');
    $machine->createToken('n8n', [RequireAutomationToken::ABILITY], null);

    sdAs($admin, 'PATCH', '/api/v1/account/users/u-sd-kru', ['name' => 'Sd Kru', 'keterangan' => 'Bar', 'pin' => '9753'])->assertOk();
    expect($machine->tokens()->pluck('name')->all())->toBe(['n8n']);

    sdAs($admin, 'PUT', '/api/v1/account/users/u-sd-kru/active', ['active' => false])->assertOk();
    expect($machine->tokens()->count())->toBe(0);
});

it('does not hand an old login to a new account that reuses the id of a deleted one', function () {
    [$admin] = sdLogin(sdUser('u-sd-admin', 'Sd Admin', true));
    app('auth')->forgetGuards();
    $first = sdAs($admin, 'POST', '/api/v1/account/users', ['name' => 'Sd Ganti', 'pin' => '2468'])->assertCreated()->json('data.id');
    $device = sdLogin(officeUser($first));
    setUserActive($first, false); // switched off without revoking, then deleted
    app(OfficeAccess::class)->forgetUser($first); // the test shares one process
    sdAs($admin, 'DELETE', '/api/v1/account/users/'.$first)->assertOk();

    app(OfficeAccess::class)->forgetUser($first);
    $second = sdAs($admin, 'POST', '/api/v1/account/users', ['name' => 'Sd Ganti', 'pin' => '1357'])->assertCreated()->json('data.id');

    expect($second)->toBe($first)
        ->and(sdAlive($device))->toBe([false, false]);
});

it('ends every login when the legacy import changes a PIN', function () {
    [, , $device] = sdSetup();

    app(AccountService::class)->importCore(['users' => [['id' => 'u-sd-kru', 'name' => 'Sd Kru', 'pin' => '9753', 'active' => true]]]);

    expect(sdAlive($device))->toBe([false, false]);
});
