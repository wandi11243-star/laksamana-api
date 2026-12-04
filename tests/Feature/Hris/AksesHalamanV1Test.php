<?php

use Illuminate\Support\Facades\Storage;

// Kelola Akses per page: only a superadmin writes, and the closed pages reach
// the person through me/today.

beforeEach(fn () => Storage::fake('local'));

it('lets a superadmin close a page that the person then sees in me/today', function () {
    $admin = anyActiveUser(superadmin: true);
    $token = loginAs($admin);

    $this->withToken($token)->putJson('/api/v1/hris/akses-halaman', ['userId' => $admin['id'], 'halaman' => '/riwayat', 'boleh' => false])
        ->assertOk()->assertJsonPath('data.halamanDitutup', ['/riwayat']);

    $this->withToken($token)->getJson('/api/v1/hris/akses-halaman')
        ->assertOk()->assertJsonPath('data.'.$admin['id'], ['/riwayat']);
    $this->withToken($token)->getJson('/api/v1/hris/me/today')
        ->assertOk()->assertJsonPath('data.halamanDitutup', ['/riwayat']);
});

it('refuses anyone who is not a superadmin', function () {
    $kru = anyActiveUser();
    $this->withToken(loginAs($kru))
        ->putJson('/api/v1/hris/akses-halaman', ['userId' => $kru['id'], 'halaman' => '/absen', 'boleh' => false])
        ->assertForbidden();
});
