<?php

use App\Auth\AccountRepository;
use App\Auth\OfficeAccess;
use App\Modules\Reservasi\Services\ReservasiRecords;

require_once __DIR__.'/helpers.php';

beforeEach(function () {
    config(['laksamana.modules.reservasi.data_dir' => storage_path('framework/testing/reservasi-db')]);
});

function msUser(string $id, array $modules): string
{
    $repo = app(AccountRepository::class);
    $repo->insertUser(['id' => $id, 'name' => 'Uji '.$id, 'pin' => '4817', 'active' => 1, 'keterangan' => '']);
    foreach ($modules as $module) {
        $repo->upsertGrant($id, $module, true, 'test');
    }
    app(OfficeAccess::class)->forgetUser($id);
    $token = loginAs(officeUser($id));
    app('auth')->forgetGuards();

    return $token;
}

it('returns several sections and their individual section versions in one request', function () {
    $token = loginAs(officeUser('u-andry'));
    $names = ['tables', 'dpMethods', 'missingSection'];
    $response = $this->withToken($token)->getJson('/api/v1/reservasi/master-sections?names='.implode(',', $names))->assertOk();
    expect($response->json('meta.ver'))->toBeInt();
    foreach ($names as $name) {
        $single = $this->withToken($token)->getJson('/api/v1/reservasi/master/'.$name)->assertOk();
        expect($response->json("data.$name.value"))->toBe($single->json('data'))
            ->and($response->json("data.$name.version"))->toBe($single->json('meta.version'));
    }
    expect($response->json('data.missingSection.value'))->toBeNull()
        ->and($response->json('data.missingSection.version'))->toBe(ReservasiRecords::version(null));
});

it('validates names and limits the number of sections', function () {
    $token = loginAs(officeUser('u-andry'));
    $this->withToken($token)->getJson('/api/v1/reservasi/master-sections')->assertStatus(422)->assertJsonPath('error.code', 'validation_failed');
    $this->withToken($token)->getJson('/api/v1/reservasi/master-sections?names=bad-name')->assertStatus(422)->assertJsonPath('error.code', 'validation_failed');
    $many = implode(',', array_map(fn ($i) => 's'.$i, range(1, 31)));
    $this->withToken($token)->getJson('/api/v1/reservasi/master-sections?names='.$many)->assertStatus(422)->assertJsonPath('error.code', 'validation_failed');
});

it('keeps the Dana Masuk door limited to dpMethods for batched reads', function () {
    $token = msUser('u-ms-cashier', ['cashier']);
    $this->withToken($token)->getJson('/api/v1/reservasi/master-sections?names=dpMethods')->assertOk();
    $this->withToken($token)->getJson('/api/v1/reservasi/master-sections?names=dpMethods,users')
        ->assertStatus(403)->assertJsonPath('error.code', 'module_not_granted')
        ->assertJsonPath('error.message', 'Your account has no access to module [reservasi|service_excellent].');
});

it('requires authentication', function () {
    $this->getJson('/api/v1/reservasi/master-sections?names=tables')->assertUnauthorized();
});

it('sets a cache lifetime on CORS preflight responses', function () {
    config(['cors.allowed_origins' => ['https://office.example']]);
    $this->call('OPTIONS', '/api/v1/reservasi/master-sections', [], [], [], [
        'HTTP_ORIGIN' => 'https://office.example',
        'HTTP_ACCESS_CONTROL_REQUEST_METHOD' => 'GET',
    ])->assertNoContent()->assertHeader('Access-Control-Max-Age', '7200');
});
