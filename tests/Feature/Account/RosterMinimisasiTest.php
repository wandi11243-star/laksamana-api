<?php

/*
| LM-SEC-005 stage 2 (owner decision 2026-12-02): the rosters answer a signed-in
| user, but phone, e-mail, Talenta Employee ID and the six HR columns are only
| for the people who manage the crew (admin of jadwal / hr, member of hr). Members
| of marketing or bd also see the phone (their PIC dropdown). Everyone sees their OWN
| row complete. Name, division, active and the module list are not restricted.
*/

use App\Auth\AccountRepository;
use App\Modules\Account\Services\AccountService;

const MIN_HR_KEYS = ['branch', 'organization', 'jobPosition', 'jobLevel', 'employmentStatus', 'joinDate'];

function minCall(array $body)
{
    return test()->legacyPost('/account-api-mysql/api.php', $body);
}

/** A signed-in user, optionally holding modules / admin rights. Returns [user, legacy token]. */
function minUser(string $id, string $name, array $modules = [], array $admin = []): array
{
    $repo = app(AccountRepository::class);
    $repo->insertUser([
        'id' => $id, 'name' => $name, 'pin' => '2468', 'active' => 1, 'keterangan' => 'Bar',
        'no_hp' => '0811-'.$id, 'talenta_id' => 'T-'.$id,
        'branch' => 'Cabang '.$id, 'job_position' => 'Posisi '.$id, 'join_date' => '2024-01-02',
    ]);
    foreach ($modules as $m) {
        $repo->upsertGrant($id, $m, true, 'test');
    }
    foreach ($admin as $m) {
        $repo->grantAdmin($id, $m);
    }
    $u = officeUser($id);

    return [$u, legacySesi($u)];
}

/** The target crew member every viewer looks at; also a member of the `jadwal` module. */
function minTarget(): void
{
    minUser('u-min-target', 'Min Target', ['jadwal']);
}

function minRow(array $members, string $id): array
{
    return collect($members)->firstWhere('id', $id) ?? [];
}

function expectHidden(array $row): void
{
    expect($row['noHp'])->toBe('')
        ->and($row['talentaId'])->toBe('');
    foreach (MIN_HR_KEYS as $k) {
        expect($row[$k])->toBe('');
    }
}

function expectFull(array $row): void
{
    expect($row['noHp'])->toBe('0811-u-min-target')
        ->and($row['talentaId'])->toBe('T-u-min-target')
        ->and($row['branch'])->toBe('Cabang u-min-target')
        ->and($row['jobPosition'])->toBe('Posisi u-min-target')
        ->and($row['joinDate'])->toBe('2024-01-02');
}

/** viewer label => [modules, admin of, sees hr, sees phone] */
$viewers = [
    'plain user' => [[], [], false, false],
    'member of another module' => [['event'], [], false, false],
    'admin of another module' => [[], ['event'], false, false],
    'member of marketing' => [['marketing'], [], false, true],
    'member of bd' => [['bd'], [], false, true],
    'member of hr' => [['hr'], [], true, true],
    'admin of hr' => [[], ['hr'], true, true],
    'admin of jadwal (HRD)' => [[], ['jadwal'], true, true],
    'superadmin' => [[], ['*'], true, true],
];

it('listDivisiRoster blanks personal data by viewer role', function (array $modules, array $admin, bool $seesHr, bool $seesHp) {
    minTarget();
    [, $sesi] = minUser('u-min-viewer', 'Min Viewer', $modules, $admin);

    $res = minCall(['action' => 'listDivisiRoster', 'sesi' => $sesi])
        ->assertJson(['ok' => true, 'hrTerlihat' => $seesHr, 'hpTerlihat' => $seesHp]);
    $row = minRow($res->json('members'), 'u-min-target');

    expect($row['name'])->toBe('Min Target')
        ->and($row['keterangan'])->toBe('Bar')
        ->and($row['active'])->toBeTrue()
        ->and($row)->not->toHaveKey('pin');
    if ($seesHr) {
        expectFull($row);
    } else {
        expect($row['noHp'])->toBe($seesHp ? '0811-u-min-target' : '')
            ->and($row['talentaId'])->toBe('');
        foreach (MIN_HR_KEYS as $k) {
            expect($row[$k])->toBe('');
        }
    }
})->with($viewers);

it('listModuleRoster applies the same rules and keeps the admin flag', function (array $modules, array $admin, bool $seesHr, bool $seesHp) {
    minTarget();
    [, $sesi] = minUser('u-min-viewer', 'Min Viewer', $modules, $admin);

    $res = minCall(['action' => 'listModuleRoster', 'module' => 'jadwal', 'sesi' => $sesi])
        ->assertJson(['ok' => true, 'hrTerlihat' => $seesHr, 'hpTerlihat' => $seesHp]);
    $row = minRow($res->json('members'), 'u-min-target');

    expect($row)->toHaveKey('isModuleAdmin')
        ->and($row['name'])->toBe('Min Target');
    if ($seesHr) {
        expectFull($row);
    } else {
        expect($row['noHp'])->toBe($seesHp ? '0811-u-min-target' : '')
            ->and($row['talentaId'])->toBe('');
    }
})->with($viewers);

it('always shows a viewer their own row complete', function () {
    [, $sesi] = minUser('u-min-target', 'Min Target');

    $res = minCall(['action' => 'listDivisiRoster', 'sesi' => $sesi])->assertJson(['ok' => true, 'hrTerlihat' => false]);

    expectFull(minRow($res->json('members'), 'u-min-target'));
});

it('keeps blanked keys in the row so pages reading u.noHp keep their shape', function () {
    minTarget();
    [, $sesi] = minUser('u-min-viewer', 'Min Viewer');

    $row = minRow(minCall(['action' => 'listDivisiRoster', 'sesi' => $sesi])->json('members'), 'u-min-target');

    expect(array_keys($row))->toContain('noHp', 'talentaId', ...MIN_HR_KEYS);
    expectHidden($row);
});

it('a plain user cannot read personal data from the new roster v1 route', function () {
    minTarget();
    [$viewer] = minUser('u-min-viewer', 'Min Viewer');

    $res = $this->withToken(loginAs($viewer))->getJson('/api/v1/account/roster')->assertOk();

    expectHidden(minRow($res->json('data'), 'u-min-target'));
});

it('an admin of jadwal sees everything on the v1 roster', function () {
    minTarget();
    [$viewer] = minUser('u-min-viewer', 'Min Viewer', [], ['jadwal']);

    $res = $this->withToken(loginAs($viewer))->getJson('/api/v1/account/roster')->assertOk();

    expectFull(minRow($res->json('data'), 'u-min-target'));
});

it('the v1 module members route is restricted the same way', function () {
    minTarget();
    [$viewer] = minUser('u-min-viewer', 'Min Viewer');

    $res = $this->withToken(loginAs($viewer))->getJson('/api/v1/account/modules/jadwal/members')->assertOk();

    expectHidden(minRow($res->json('data'), 'u-min-target'));
});

it('GET /jadwal/roster, open to every holder of jadwal, is restricted too and keeps the divisi', function () {
    minTarget();
    [$viewer] = minUser('u-min-viewer', 'Min Viewer', ['jadwal']);

    $res = $this->withToken(loginAs($viewer))->getJson('/api/v1/jadwal/roster')->assertOk();
    $row = minRow($res->json('data'), 'u-min-target');

    expectHidden($row);
    expect($row['email'] ?? '')->toBe('')
        ->and($row)->toHaveKey('divisi')
        ->and($row['name'])->toBe('Min Target');
});

it('GET /jadwal/roster gives an admin of jadwal (HRD) the full rows', function () {
    minTarget();
    [$viewer] = minUser('u-min-viewer', 'Min Viewer', [], ['jadwal']);

    $res = $this->withToken(loginAs($viewer))->getJson('/api/v1/jadwal/roster')->assertOk();

    expectFull(minRow($res->json('data'), 'u-min-target'));
});

it('internal callers keep the unrestricted roster', function () {
    minTarget();

    $row = minRow(app(AccountService::class)->divisiRoster(), 'u-min-target');

    expectFull($row);
});
