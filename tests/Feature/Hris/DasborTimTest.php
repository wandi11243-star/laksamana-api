<?php

use App\Auth\AccountRepository;
use App\Auth\OfficeAccess;
use App\Modules\Hris\Models\HrisDivisi;
use App\Modules\Hris\Models\HrisKaryawan;
use App\Modules\Hris\Services\HrisDasborTimService;
use Illuminate\Support\Str;

require_once __DIR__.'/helpers.php';

it('maps the restored DW gender values without exposing person data', function () {
    expect(HrisDasborTimService::genderPekerjaHarian('Pria'))->toBe('L')
        ->and(HrisDasborTimService::genderPekerjaHarian('Wanita'))->toBe('P')
        ->and(HrisDasborTimService::genderPekerjaHarian(''))->toBe('KOSONG');
});

function dasborKaryawan(array $attrs = []): HrisKaryawan
{
    return HrisKaryawan::query()->create($attrs + [
        'id' => (string) Str::ulid(), 'user_id' => 'uji-'.Str::lower(Str::random(12)),
        'status_kerja' => 'KONTRAK', 'jenis_kelamin' => 'L',
        'tanggal_gabung' => '2025-01-01',
    ]);
}

it('shows the anonymous team summary with every fixed bucket in order', function () {
    hrisMakeHr('u-admin');
    $data = test()->getJson('/api/v1/hris/kelola/dasbor/tim', ['Authorization' => 'Bearer '.hrisToken('u-admin')])
        ->assertOk()->json('data');

    expect($data['jenis'])->toBe('SEMUA')
        ->and(array_column($data['gender'], 'kunci'))->toBe(['L', 'P', 'KOSONG'])
        ->and(array_column($data['lama_kerja']['kelompok'], 'kunci'))->toBe(['LT1', '1_3', '3_5', 'GT5', 'BELUM_KERJA', 'KOSONG'])
        ->and(array_column($data['status_kerja'], 'kunci'))->toBe(['TETAP', 'KONTRAK', 'PROBATION', 'MAGANG', 'PEKERJA_HARIAN', 'KOSONG'])
        ->and($data['peringatan'])->toBe([])
        ->and($data)->not->toHaveKey('nama');
});

it('rejects crew', function () {
    $h = ['Authorization' => 'Bearer '.hrisToken('u-dwipa')];
    test()->getJson('/api/v1/hris/kelola/dasbor/tim', $h)->assertStatus(403)->assertJsonPath('error.code', 'forbidden');
});

it('rejects a Kepala Divisi', function () {
    test()->getJson('/api/v1/hris/kelola/dasbor/tim', ['Authorization' => 'Bearer '.hrisToken('u-arif')])
        ->assertStatus(403)->assertJsonPath('error.code', 'forbidden');
});

it('rejects Finance', function () {
    hrisMakeFinance('u-mella');
    test()->getJson('/api/v1/hris/kelola/dasbor/tim', ['Authorization' => 'Bearer '.hrisToken('u-mella')])
        ->assertStatus(403)->assertJsonPath('error.code', 'forbidden');
});

it('allows the superadmin', function () {
    app(AccountRepository::class)->grantAdmin('u-admin', '*');
    app(OfficeAccess::class)->forgetUser('u-admin');
    expect(app(OfficeAccess::class)->isSuperadmin('u-admin'))->toBeTrue();
    test()->getJson('/api/v1/hris/kelola/dasbor/tim', ['Authorization' => 'Bearer '.hrisToken('u-admin')])->assertOk();
});

it('filters divisions, excludes past leavers, and zeroes daily workers in employee mode', function () {
    $division = HrisDivisi::query()->create(['id' => (string) Str::ulid(), 'kode' => 'uji-bar', 'nama' => 'Bar Uji', 'jenis' => 'shift', 'aktif' => true]);
    dasborKaryawan(['divisi_id' => $division->id]);
    dasborKaryawan(['divisi_id' => $division->id, 'tanggal_keluar' => '2020-01-01', 'alasan_keluar' => 'RESIGN']);
    hrisMakeHr('u-admin');
    $header = ['Authorization' => 'Bearer '.hrisToken('u-admin')];
    $data = test()->getJson('/api/v1/hris/kelola/dasbor/tim?divisi='.$division->kode.'&jenis=KARYAWAN', $header)->assertOk()->json('data');
    expect($data['aktif']['karyawan'])->toBe(1)
        ->and($data['aktif']['pekerja_harian'])->toBe(0)
        ->and($data['aktif']['total'])->toBe(1)
        ->and($data['status_kerja'][4]['jumlah'])->toBe(0);
});

it('rejects unknown divisions and kinds', function () {
    hrisMakeHr('u-admin');
    $header = ['Authorization' => 'Bearer '.hrisToken('u-admin')];
    test()->getJson('/api/v1/hris/kelola/dasbor/tim?divisi=tidak-ada', $header)->assertStatus(422)->assertJsonPath('error.code', 'validation_failed');
    test()->getJson('/api/v1/hris/kelola/dasbor/tim?jenis=SALAH', $header)->assertStatus(422);
});
