<?php

use App\Auth\AccountUser;
use App\Auth\OfficeAccess;
use Illuminate\Foundation\Testing\TestCase;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;

// The two Kelola Akses routes over HTTP with access rules mocked: no database,
// so CI runs it. The same flow against real accounts lives in
// tests/Feature/Hris/AksesHalamanV1Test.php.
uses(TestCase::class);

beforeEach(function () {
    Storage::fake('local');
    $user = new AccountUser;
    $user->setRawAttributes(['id' => 'u-admin', 'name' => 'Admin']);
    Sanctum::actingAs($user);
});

function aksesDengan(bool $superadmin): void
{
    test()->mock(OfficeAccess::class, function ($m) use ($superadmin) {
        $m->shouldReceive('hasModule')->andReturn(true);
        $m->shouldReceive('isModuleAdmin')->andReturn($superadmin);
        $m->shouldReceive('isSuperadmin')->andReturn($superadmin);
        $m->shouldReceive('userById')->andReturnUsing(fn (string $id) => $id === 'u-budi' ? ['id' => $id] : null);
    });
}

it('saves a closed page and lists it', function () {
    aksesDengan(true);
    $this->putJson('/api/v1/hris/akses-halaman', ['userId' => 'u-budi', 'halaman' => '/riwayat', 'boleh' => false])
        ->assertOk()->assertJsonPath('data.halamanDitutup', ['/riwayat']);
    $this->getJson('/api/v1/hris/akses-halaman')->assertOk()->assertJsonPath('data.u-budi', ['/riwayat']);
});

it('refuses an unknown account and a value that is not a path', function () {
    aksesDengan(true);
    $this->putJson('/api/v1/hris/akses-halaman', ['userId' => 'u-hantu', 'halaman' => '/riwayat', 'boleh' => false])->assertNotFound();
    $this->putJson('/api/v1/hris/akses-halaman', ['userId' => 'u-budi', 'halaman' => 'https://contoh.test', 'boleh' => false])->assertUnprocessable();
});

it('is closed to anyone who is not a superadmin', function () {
    aksesDengan(false);
    $this->getJson('/api/v1/hris/akses-halaman')->assertForbidden();
    $this->putJson('/api/v1/hris/akses-halaman', ['userId' => 'u-budi', 'halaman' => '/riwayat', 'boleh' => false])->assertForbidden();
});
