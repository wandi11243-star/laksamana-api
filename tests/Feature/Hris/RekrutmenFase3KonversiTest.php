<?php

use App\Auth\AccountRepository;
use App\Modules\Account\Services\AccountService;
use App\Modules\Dw\Services\DwService;
use App\Modules\Hris\Models\HrisDivisi;
use App\Modules\Hris\Models\HrisGajiStruktur;
use App\Modules\Hris\Models\HrisJabatan;
use App\Modules\Hris\Models\HrisJabatanLevel;
use App\Modules\Hris\Models\HrisKaryawan;
use App\Modules\Hris\Models\HrisLamaran;
use App\Modules\Hris\Models\HrisLowongan;
use App\Modules\Hris\Models\HrisOnboarding;
use App\Modules\Hris\Models\HrisPenawaran;
use App\Modules\Hris\Models\HrisPermintaanTenaga;
use App\Modules\Hris\Services\HrisKaryawanService;
use App\Modules\Hris\Services\HrisKonversiService;
use App\Modules\Hris\Services\HrisLamaranService;
use App\Modules\Hris\Services\HrisOnboardingService;
use App\Modules\Hris\Services\HrisPenawaranService;
use App\Support\Modules;

require_once __DIR__.'/helpers.php';
function konversiLamaranF3(): HrisLamaran
{
    $divisi = HrisDivisi::query()->where('kode', 'bar')->first();
    if (! $divisi) {
        $divisi = HrisDivisi::query()->create(['kode' => 'bar', 'nama' => 'Bar', 'jenis' => 'shift', 'aktif' => true]);
    }
    $level = HrisJabatanLevel::query()->firstOrCreate(['nama' => 'Uji'], ['urutan' => 1]);
    $jabatan = HrisJabatan::query()->firstOrCreate(['nama' => 'Barista Uji'], ['level_id' => $level->id, 'aktif' => true]);
    $request = HrisPermintaanTenaga::query()->create(['divisi' => 'bar', 'posisi' => 'Barista', 'jumlah' => 2,
        'status' => 'DISETUJUI', 'pemohon_id' => 'u-arif']);
    $low = HrisLowongan::query()->create(['permintaan_id' => $request->id, 'divisi' => 'bar', 'posisi' => 'Barista',
        'jenis_kerja' => 'KARYAWAN', 'jumlah' => 2, 'status' => 'BUKA']);
    $l = app(HrisLamaranService::class)->buatLamaran(hrisMe('u-dwipa'), $low, ['nama' => 'Rina Pratiwi',
        'hp' => '081277881234', 'sumber' => 'WA']);
    $offer = app(HrisPenawaranService::class)->buat(hrisMe('u-dwipa'), $l,
        ['nominal' => 3500000, 'satuan' => 'BULAN', 'tanggal_mulai' => '2026-11-17', 'berubah' => (int) $l->version]);
    app(HrisPenawaranService::class)->jawab(hrisMe('u-dwipa'), HrisPenawaran::query()->findOrFail($offer['penawaran']['id']),
        ['jawaban' => 'TERIMA', 'berubah' => $offer['penawaran']['berubah']]);

    return HrisLamaran::query()->findOrFail($l->id);
}

beforeEach(function () {
    hrisMakeHr('u-dwipa');
});

it('previews accepted offer fields and converts to user employee payroll and onboarding idempotently', function () {
    $l = konversiLamaranF3();
    $service = app(HrisKonversiService::class);
    $preview = $service->pratinjau($l);
    expect($preview['tanggal_mulai'])->toBe('2026-11-17')->and($preview['divisi'])->toBe('bar')->and($preview['berubah'])->toBe((int) $l->version);
    $result = $service->jalankanKaryawan(hrisMe('u-dwipa'), $l, ['jabatan_id' => HrisJabatan::query()->where('nama', 'Barista Uji')->value('id'),
        'status_kerja' => 'KONTRAK', 'tanggal_mulai' => '2026-11-17', 'pin' => '1234', 'berubah' => $preview['berubah']]);
    expect($result['konversi'])->toBe('SELESAI')->and($result['user_id'])->not->toBeEmpty()
        ->and(HrisKaryawan::query()->where('user_id', $result['user_id'])->exists())->toBeTrue()
        ->and(HrisGajiStruktur::query()->where('user_id', $result['user_id'])->value('pokok'))->toBe(3500000);
    $service->jalankanKaryawan(hrisMe('u-dwipa'), $l, ['jabatan_id' => HrisJabatan::query()->where('nama', 'Barista Uji')->value('id'),
        'status_kerja' => 'KONTRAK', 'tanggal_mulai' => '2026-11-17', 'berubah' => (int) $l->version]);
    expect(HrisLamaran::query()->where('id', $l->id)->value('user_id'))->toBe($result['user_id']);
});

it('rejects conversion cancellation after completion', function () {
    $l = konversiLamaranF3();
    $service = app(HrisKonversiService::class);
    $service->jalankanKaryawan(hrisMe('u-dwipa'), $l, ['jabatan_id' => HrisJabatan::query()->where('nama', 'Barista Uji')->value('id'),
        'status_kerja' => 'KONTRAK', 'tanggal_mulai' => '2026-11-17', 'pin' => '4321', 'berubah' => (int) $l->version]);
    $l->refresh();
    expect(hrisError(fn () => app(HrisLamaranService::class)->batalkan(hrisMe('u-dwipa'), $l,
        ['alasan' => 'Koreksi', 'berubah' => (int) $l->version]))->status)->toBe(409);
});

it('gates conversion preview from division heads before looking up the application', function () {
    test()->get('/api/v1/hris/lamaran/not-a-real-id/konversi', ['Authorization' => 'Bearer '.hrisToken('u-arif')])->assertForbidden();
});

it('reports the actual name_taken account conflict and lets HR reuse that user', function () {
    $l = konversiLamaranF3();
    $uid = app(AccountService::class)->saveUserCore(['name' => 'Rina Pratiwi', 'pin' => '1234'])['id'];
    $before = count(app(AccountRepository::class)->allUsers());
    $headers = ['Authorization' => 'Bearer '.hrisToken('u-dwipa')];
    $body = ['jabatan_id' => HrisJabatan::query()->where('nama', 'Barista Uji')->value('id'), 'status_kerja' => 'KONTRAK',
        'tanggal_mulai' => '2026-11-17', 'pin' => '1234', 'berubah' => (int) $l->version];
    test()->postJson("/api/v1/hris/lamaran/{$l->id}/konversi", $body, $headers)->assertStatus(409)
        ->assertJsonPath('error.code', 'nama_dipakai')->assertJsonPath('error.details.akun_mirip.0.id', $uid);
    $body['pakai_user_id'] = $uid;
    test()->postJson("/api/v1/hris/lamaran/{$l->id}/konversi", $body, $headers)->assertOk()->assertJsonPath('data.konversi', 'SELESAI')
        ->assertJsonPath('data.user_id', $uid);
    expect(count(app(AccountRepository::class)->allUsers()))->toBe($before)
        ->and(HrisLamaran::query()->findOrFail($l->id)->user_id)->toBe($uid);
});

it('returns already-employed conflict when the selected user already has a Karyawan record', function () {
    $l = konversiLamaranF3();
    $uid = app(AccountService::class)->saveUserCore(['name' => 'Karyawan Lama Uji', 'pin' => '1234'])['id'];
    app(HrisKaryawanService::class)->jadikan($uid, [
        'divisi_id' => HrisDivisi::query()->where('kode', 'bar')->value('id'), 'status_kerja' => 'KONTRAK', 'tanggal_gabung' => '2026-11-17',
    ], 'HR Uji');
    test()->postJson("/api/v1/hris/lamaran/{$l->id}/konversi", ['jabatan_id' => HrisJabatan::query()->where('nama', 'Barista Uji')->value('id'),
        'status_kerja' => 'KONTRAK', 'tanggal_mulai' => '2026-11-17', 'pakai_user_id' => $uid, 'berubah' => (int) $l->version],
        ['Authorization' => 'Bearer '.hrisToken('u-dwipa')])->assertStatus(409)->assertJsonPath('error.code', 'sudah_karyawan');
});

it('resumes onboarding failure without creating another account or employee', function () {
    $l = konversiLamaranF3();
    $fake = new class extends HrisOnboardingService
    {
        public function __construct() {}

        public function mulai(array $me, string $userId, string $mulai, string $divisi): HrisOnboarding
        {
            throw new RuntimeException('onboarding gagal uji');
        }
    };
    app()->instance(HrisOnboardingService::class, $fake);
    $service = app(HrisKonversiService::class);
    $usersBefore = count(app(AccountRepository::class)->allUsers());
    $input = ['jabatan_id' => HrisJabatan::query()->where('nama', 'Barista Uji')->value('id'), 'status_kerja' => 'KONTRAK',
        'tanggal_mulai' => '2026-11-17', 'pin' => '1234', 'berubah' => (int) $l->version];
    $partial = $service->jalankanKaryawan(hrisMe('u-dwipa'), $l, $input);
    expect($partial['konversi'])->toBe('PERLU_DILANJUTKAN')->and($partial['langkah']['onboarding']['status'])->toBe('gagal')
        ->and(HrisKaryawan::query()->where('user_id', $partial['user_id'])->exists())->toBeTrue()
        ->and(count(app(AccountRepository::class)->allUsers()))->toBe($usersBefore + 1);
    $list = test()->getJson('/api/v1/hris/lamaran?lowongan='.$l->lowongan_id, ['Authorization' => 'Bearer '.hrisToken('u-dwipa')])->assertOk()->json('data');
    expect(collect($list)->firstWhere('id', $l->id)['aksi'])->toBe('LANJUTKAN_KONVERSI');
    app()->forgetInstance(HrisOnboardingService::class);
    $service = app(HrisKonversiService::class);
    $again = $service->jalankanKaryawan(hrisMe('u-dwipa'), $l, $input);
    expect($again['konversi'])->toBe('SELESAI')->and($again['user_id'])->toBe($partial['user_id'])
        ->and(count(app(AccountRepository::class)->allUsers()))->toBe($usersBefore + 1);
});

it('converts daily workers through DW and reuses a matching phone without updating it', function () {
    $l = konversiLamaranF3();
    HrisLowongan::query()->whereKey($l->lowongan_id)->update(['jenis_kerja' => 'PEKERJA_HARIAN']);
    $l->refresh();
    $headers = ['Authorization' => 'Bearer '.hrisToken('u-dwipa')];
    $preview = app(HrisKonversiService::class)->pratinjau($l);
    expect($preview['dw_mirip'])->toBeNull();
    $countBefore = Modules::db('dw')->table('dw_pekerja')->count();
    $result = test()->postJson("/api/v1/hris/lamaran/{$l->id}/konversi", ['berubah' => (int) $l->version], $headers)
        ->assertOk()->assertJsonPath('data.konversi', 'SELESAI')->json('data');
    $worker = Modules::db('dw')->table('dw_pekerja')->where('id', $result['dw_pekerja_id'])->first();
    expect($worker->no_hp)->toBe(DwService::hpNormal('081277881234'))
        ->and(HrisLamaran::query()->findOrFail($l->id)->dw_pekerja_id)->toBe($result['dw_pekerja_id']);
    test()->postJson("/api/v1/hris/lamaran/{$l->id}/konversi", ['berubah' => (int) $l->version], $headers)
        ->assertOk()->assertJsonPath('data.konversi', 'SELESAI');
    expect(Modules::db('dw')->table('dw_pekerja')->count())->toBe($countBefore + 1);
});

it('conflicts on an existing daily worker phone then links the selected row unchanged', function () {
    $l = konversiLamaranF3();
    HrisLowongan::query()->whereKey($l->lowongan_id)->update(['jenis_kerja' => 'PEKERJA_HARIAN']);
    $existing = app(DwService::class)->savePekerja(['nama' => 'DW Kandidat Sama', 'hp' => '081277881234'], 'HR Uji')['id'];
    $before = Modules::db('dw')->table('dw_pekerja')->where('id', $existing)->first();
    $headers = ['Authorization' => 'Bearer '.hrisToken('u-dwipa')];
    app(HrisKonversiService::class)->pratinjau($l);
    test()->postJson("/api/v1/hris/lamaran/{$l->id}/konversi", ['berubah' => (int) $l->version], $headers)
        ->assertStatus(409)->assertJsonPath('error.code', 'hp_dw_dipakai')->assertJsonPath('error.details.dw_mirip.id', $existing);
    $linked = test()->postJson("/api/v1/hris/lamaran/{$l->id}/konversi", ['pakai_dw_id' => $existing, 'berubah' => (int) $l->version], $headers)
        ->assertOk()->assertJsonPath('data.konversi', 'SELESAI')->json('data');
    $after = Modules::db('dw')->table('dw_pekerja')->where('id', $existing)->first();
    expect($linked['dw_pekerja_id'])->toBe($existing)->and($after->nama)->toBe($before->nama)->and($after->updated_at)->toBe($before->updated_at);
});
