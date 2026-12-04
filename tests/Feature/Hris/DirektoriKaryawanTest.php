<?php

use App\Auth\OfficeAccess;
use App\Modules\Account\Services\AccountService;
use App\Modules\Hris\Models\HrisDivisi;
use App\Modules\Hris\Models\HrisJabatanLevel;
use App\Modules\Hris\Services\HrisImporKaryawanService;
use App\Modules\Hris\Services\HrisJabatanService;
use App\Modules\Hris\Services\HrisKaryawanService;

require_once __DIR__.'/helpers.php';

/*
 * F17: Crew employee directory (`/api/v1/hris/direktori`).
 * All holders of the `hris` module may read active employees with an
 * explicit five-key allowlist `{id, nama, jabatan, divisi, noHp}`. Exited
 * employees and all other PII/contact fields (email, address, NIK,
 * emergency contact) are excluded.
 */

it('returns 401 when unauthenticated', function () {
    test()->getJson('/api/v1/hris/direktori')->assertUnauthorized();
});

it('rejects a user without hris module access with 403', function () {
    app(AccountService::class)->setModuleAccessCore('test', 'u-yuzaalfarel', 'hris', false);
    app(OfficeAccess::class)->forgetUser('u-yuzaalfarel');
    $token = loginAs(officeUser('u-yuzaalfarel'));

    test()->getJson('/api/v1/hris/direktori', ['Authorization' => 'Bearer '.$token])
        ->assertForbidden();
});

it('lets regular crew read active employees with exact five-key allowlist and hides exited employees and PII', function () {
    app(HrisImporKaryawanService::class)->impor('test');
    $svc = app(HrisKaryawanService::class);
    $divBar = HrisDivisi::query()->where('kode', 'bar')->firstOrFail();
    $jabatan = app(HrisJabatanService::class)->create([
        'nama' => 'Barista Senior Uji',
        'level_id' => HrisJabatanLevel::query()->where('urutan', 2)->value('id'),
    ], 'test');

    $aktif = $svc->create([
        'nama' => 'Aulia Direktori Aktif',
        'pin' => '4321',
        'tim' => 'Bar',
        'no_hp' => '081299998888',
        'email' => 'aulia.rahasia@laksamana.test',
        'alamat' => 'Jl. Rahasia No. 99 Bandung',
        'nik' => '3201234567890001',
        'kontak_darurat_nama' => 'Budi Darurat',
        'kontak_darurat_hp' => '081377776666',
        'divisi_id' => (string) $divBar->id,
        'jabatan_id' => (string) $jabatan->id,
        'status_kerja' => 'PROBATION',
        'tanggal_gabung' => '2026-10-01',
    ], 'test');

    $tanpaJabatan = $svc->create([
        'nama' => 'Bima Tanpa Jabatan',
        'pin' => '4322',
        'tim' => 'Bar',
        'no_hp' => '081299997777',
        'email' => 'bima.rahasia@laksamana.test',
        'alamat' => 'Jl. Tersembunyi No. 12',
        'divisi_id' => (string) $divBar->id,
    ], 'test');

    $keluar = $svc->create([
        'nama' => 'Citra Sudah Keluar',
        'pin' => '4323',
        'tim' => 'Bar',
        'no_hp' => '081299996666',
        'email' => 'citra.keluar@laksamana.test',
        'alamat' => 'Jl. Mantan No. 45',
        'divisi_id' => (string) $divBar->id,
        'jabatan_id' => (string) $jabatan->id,
    ], 'test');
    $svc->keluar($keluar['user_id'], ['tanggal' => '2026-10-01', 'alasan' => 'RESIGN'], 'test');

    $token = hrisToken('u-yuzaalfarel');
    $res = test()->getJson('/api/v1/hris/direktori', ['Authorization' => 'Bearer '.$token])
        ->assertOk();

    $raw = (string) $res->getContent();
    expect($raw)->not->toContain(
        'aulia.rahasia@laksamana.test',
        'Jl. Rahasia No. 99 Bandung',
        '3201234567890001',
        'Budi Darurat',
        '081377776666',
        'bima.rahasia@laksamana.test',
        'Jl. Tersembunyi No. 12',
        'Citra Sudah Keluar',
        'citra.keluar@laksamana.test',
        '081299996666',
    );

    $data = $res->json('data');
    expect($data)->toBeArray()->not->toBeEmpty();

    foreach ($data as $baris) {
        expect(array_keys($baris))->toBe(['id', 'nama', 'jabatan', 'divisi', 'noHp']);
    }

    $namaList = array_column($data, 'nama');
    $urut = $namaList;
    usort($urut, fn (string $a, string $b) => strcmp(mb_strtolower($a), mb_strtolower($b)));
    expect($namaList)->toBe($urut)
        ->and($namaList)->toContain('Aulia Direktori Aktif', 'Bima Tanpa Jabatan')
        ->and($namaList)->not->toContain('Citra Sudah Keluar');

    $barisAulia = collect($data)->firstWhere('nama', 'Aulia Direktori Aktif');
    expect($barisAulia)->toMatchArray([
        'nama' => 'Aulia Direktori Aktif',
        'jabatan' => 'Barista Senior Uji',
        'divisi' => $divBar->nama,
        'noHp' => '081299998888',
    ]);

    $barisBima = collect($data)->firstWhere('nama', 'Bima Tanpa Jabatan');
    expect($barisBima)->toMatchArray([
        'nama' => 'Bima Tanpa Jabatan',
        'jabatan' => null,
        'divisi' => $divBar->nama,
        'noHp' => '081299997777',
    ]);
});
