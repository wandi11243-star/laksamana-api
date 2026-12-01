<?php

/*
| The legacy roster actions and `sessionRefresh` need an Office session
| (`sesi`). The old backend answered them to anyone, which exposed phone
| numbers and HR columns, and any user's access profile.
*/

use App\Auth\AccountRepository;

function rosterUser(string $id, string $name, string $pin = '2468'): array
{
    app(AccountRepository::class)->insertUser(
        ['id' => $id, 'name' => $name, 'pin' => $pin, 'active' => 1, 'keterangan' => '']);

    return officeUser($id);
}

function accountCall(array $body)
{
    return test()->legacyPost('/account-api-mysql/api.php', $body);
}

$rosterActions = [
    'listDivisiRoster' => [['action' => 'listDivisiRoster']],
    'listModuleRoster' => [['action' => 'listModuleRoster', 'module' => 'jadwal']],
    'listModuleRoster without a module' => [['action' => 'listModuleRoster']],
    'sessionRefresh' => [['action' => 'sessionRefresh', 'userId' => 'u-roster-me']],
];

it('refuses without a session', function (array $body) {
    rosterUser('u-roster-me', 'Roster Me');

    accountCall($body)->assertExactJson(['ok' => false, 'error' => 'invalid_token']);
})->with($rosterActions);

it('refuses an unknown session token', function (array $body) {
    rosterUser('u-roster-me', 'Roster Me');

    accountCall($body + ['sesi' => str_repeat('a', 64)])->assertExactJson(['ok' => false, 'error' => 'invalid_token']);
})->with($rosterActions);

it('refuses the session of a deactivated account', function () {
    $me = rosterUser('u-roster-me', 'Roster Me');
    $sesi = legacySesi($me);
    setUserActive($me['id'], false);

    accountCall(['action' => 'listDivisiRoster', 'sesi' => $sesi])->assertExactJson(['ok' => false, 'error' => 'invalid_token']);
});

it('gives the roster to a signed-in user', function () {
    $me = rosterUser('u-roster-me', 'Roster Me');
    $sesi = legacySesi($me);

    $res = accountCall(['action' => 'listDivisiRoster', 'sesi' => $sesi])->assertJson(['ok' => true]);

    expect(collect($res->json('members'))->pluck('id'))->toContain('u-roster-me')
        ->and($res->json('members.0'))->not->toHaveKey('pin');
});

it('gives a module roster to a signed-in user and still asks for the module', function () {
    $sesi = legacySesi(rosterUser('u-roster-me', 'Roster Me'));

    accountCall(['action' => 'listModuleRoster', 'sesi' => $sesi])->assertJson(['ok' => false, 'error' => 'missing_module']);
    accountCall(['action' => 'listModuleRoster', 'module' => 'jadwal', 'sesi' => $sesi])->assertJson(['ok' => true]);
});

it('refreshes only the session owner', function () {
    $me = rosterUser('u-roster-me', 'Roster Me');
    rosterUser('u-roster-other', 'Roster Other', '1357');
    $sesi = legacySesi($me);

    accountCall(['action' => 'sessionRefresh', 'userId' => 'u-roster-other', 'sesi' => $sesi])
        ->assertExactJson(['ok' => false, 'error' => 'forbidden']);
    accountCall(['action' => 'sessionRefresh', 'userId' => 'u-roster-me', 'sesi' => $sesi])
        ->assertJson(['ok' => true, 'user' => ['id' => 'u-roster-me']]);
    accountCall(['action' => 'sessionRefresh', 'sesi' => $sesi])
        ->assertJson(['ok' => true, 'user' => ['id' => 'u-roster-me']]);
});
