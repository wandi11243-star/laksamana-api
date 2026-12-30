<?php

use App\Auth\AccountRepository;
use App\Modules\Account\Services\AccountService;
use App\Modules\Hris\Models\HrisDokumen;
use App\Modules\Hris\Models\HrisGajiPerubahan;
use App\Modules\Hris\Models\HrisGajiStruktur;
use App\Modules\Hris\Models\HrisKaryawan;
use App\Modules\Hris\Models\HrisKaryawanArsip;
use App\Modules\Hris\Models\HrisKlaim;
use App\Modules\Hris\Models\HrisPayrollRapel;
use App\Modules\Hris\Models\HrisPayrollRun;
use App\Modules\Hris\Models\HrisWajah;
use App\Modules\Hris\Services\HrisKaryawanService;
use Illuminate\Support\Facades\Storage;

require_once __DIR__.'/helpers.php';

/*
 * DELETE /hris/kelola/karyawan/{userId}: what must hold before and after a
 * former employee is removed. Every test makes its own employee, so nothing
 * here depends on who is in the restored account database.
 */

const HAPUS_NAMA = 'Uji Hapus Permanen';
const HAPUS_UID = 'u-ujihapuspermanen';

/** An employee who left on 2027-10-15, with a salary structure and an enrolled face. */
function mantanKaryawan(?string $lockBulan = '2027-10'): void
{
    Storage::fake('local');
    $svc = app(HrisKaryawanService::class);
    expect($svc->create(['nama' => HAPUS_NAMA, 'pin' => '739154'], 'test')['user_id'])->toBe(HAPUS_UID);
    $svc->keluar(HAPUS_UID, ['tanggal' => '2026-10-15', 'alasan' => 'RESIGN'], 'test');
    // Only a date that has come closes the account; then move it into the HRIS payroll era.
    HrisKaryawan::query()->where('user_id', HAPUS_UID)->update(['tanggal_keluar' => '2027-10-15']);
    HrisGajiStruktur::query()->create(['user_id' => HAPUS_UID, 'pokok' => 3000000]);
    HrisWajah::query()->create(['user_id' => HAPUS_UID, 'foto_path' => 'uji/hapus.jpg', 'status' => 'AKTIF']);
    Storage::disk('local')->put('hris-faces/uji/hapus.jpg', 'x');
    if ($lockBulan !== null) {
        hapusRun($lockBulan, 'TERKUNCI');
    }
}

function hapusRun(string $bulan, string $status, array $masukan = []): void
{
    HrisPayrollRun::query()->updateOrCreate(['bulan' => $bulan], ['status' => $status, 'masukan' => $masukan]);
}

function hapusMantan(): array
{
    return app(HrisKaryawanService::class)->hapus(HAPUS_UID, 'u-pemanggil', 'HR Uji');
}

/** Nothing of the employee may be gone after a refusal. */
function mantanMasihUtuh(): void
{
    expect(app(AccountRepository::class)->userById(HAPUS_UID))->not->toBeNull()
        ->and(HrisKaryawan::query()->where('user_id', HAPUS_UID)->exists())->toBeTrue()
        ->and(HrisGajiStruktur::query()->where('user_id', HAPUS_UID)->exists())->toBeTrue()
        ->and(HrisWajah::query()->where('user_id', HAPUS_UID)->exists())->toBeTrue()
        ->and(HrisKaryawanArsip::query()->where('user_id', HAPUS_UID)->exists())->toBeFalse();
    Storage::disk('local')->assertExists('hris-faces/uji/hapus.jpg');
}

it('keeps the pay history and removes the document files', function () {
    mantanKaryawan();
    HrisGajiPerubahan::query()->create(['user_id' => HAPUS_UID, 'berlaku_bulan' => '2027-09', 'pokok' => 3000000]);
    foreach ([null, now()] as $i => $dihapus) {
        Storage::disk('local')->put("hris-dokumen/uji{$i}.pdf", 'x');
        HrisDokumen::query()->create(['user_id' => HAPUS_UID, 'kategori' => 'KTP', 'judul' => 'KTP',
            'berkas_path' => "uji{$i}.pdf", 'berkas_nama' => 'ktp.pdf', 'berkas_mime' => 'application/pdf',
            'berkas_sha256' => str_repeat('a', 64), 'berkas_ukuran' => 1, 'diunggah_oleh' => 'HR Uji', 'dihapus_at' => $dihapus]);
    }

    hapusMantan();

    expect(HrisGajiPerubahan::query()->where('user_id', HAPUS_UID)->count())->toBe(1)
        ->and(HrisDokumen::query()->where('user_id', HAPUS_UID)->exists())->toBeFalse();
    Storage::disk('local')->assertMissing('hris-dokumen/uji0.pdf');
    Storage::disk('local')->assertMissing('hris-dokumen/uji1.pdf');
});

it('asks for no locked run when they left before HRIS ran payroll', function () {
    mantanKaryawan(null);
    HrisKaryawan::query()->where('user_id', HAPUS_UID)->update(['tanggal_keluar' => '2026-10-15']);

    expect(hapusMantan()['dihapus'])->toBeTrue();
});

it('archives the name of an account deleted from the Office panel', function () {
    $svc = app(HrisKaryawanService::class);
    $uid = $svc->create(['nama' => HAPUS_NAMA, 'pin' => '739154'], 'test')['user_id'];
    $svc->keluar($uid, ['tanggal' => '2026-10-15', 'alasan' => 'RESIGN'], 'test');

    expect(app(AccountService::class)->deleteUserCore($uid, 'u-pemanggil', false)['ok'])->toBeTrue()
        ->and(app(AccountRepository::class)->namesByIds([$uid]))->toBe([$uid => HAPUS_NAMA]);
});

it('deletes the login, salary structure and face once the last month is locked', function () {
    mantanKaryawan();

    expect(hapusMantan())->toMatchArray(['dihapus' => true, 'nama' => HAPUS_NAMA, 'akun_dihapus' => true])
        ->and(app(AccountRepository::class)->userById(HAPUS_UID))->toBeNull()
        ->and(HrisKaryawan::query()->where('user_id', HAPUS_UID)->exists())->toBeFalse()
        ->and(HrisGajiStruktur::query()->where('user_id', HAPUS_UID)->exists())->toBeFalse()
        ->and(HrisWajah::query()->where('user_id', HAPUS_UID)->exists())->toBeFalse()
        ->and(app(AccountRepository::class)->namesByIds([HAPUS_UID]))->toBe([HAPUS_UID => HAPUS_NAMA]);
    Storage::disk('local')->assertMissing('hris-faces/uji/hapus.jpg');
});

it('never gives the id of a deleted employee to a new person of the same name', function () {
    mantanKaryawan();
    hapusMantan();

    $baru = app(HrisKaryawanService::class)->create(['nama' => HAPUS_NAMA, 'pin' => '739154'], 'test');
    expect($baru['user_id'])->toBe(HAPUS_UID.'2');

    // An import that names the old id explicitly must not revive it either.
    app(AccountService::class)->importCore(['users' => [['id' => HAPUS_UID, 'name' => 'Orang Lain', 'pin' => '739155']]]);
    expect(app(AccountRepository::class)->userById(HAPUS_UID))->toBeNull();
});

it('refuses while the last month is not locked', function (?string $status) {
    mantanKaryawan(null);
    if ($status !== null) {
        hapusRun('2027-10', $status);
    }

    $e = hrisError(fn () => hapusMantan());
    expect($e->errorCode)->toBe('gaji_belum_terkunci')->and($e->getMessage())->toContain('Oktober 2027');
    mantanMasihUtuh();
})->with(['no run yet' => [null], 'draft' => ['DRAF'], 'in review' => ['REVIEW']]);

it('refuses while a later open month still owes them pay', function (string $sisa) {
    mantanKaryawan();
    match ($sisa) {
        'rapel' => HrisPayrollRapel::query()->create(['bulan' => '2027-11', 'user_id' => HAPUS_UID, 'selisih' => 50000]),
        'klaim' => HrisKlaim::query()->create(['user_id' => HAPUS_UID, 'tanggal' => '2027-11-03',
            'nominal' => 40000, 'status' => 'DISETUJUI']),
        'masukan' => hapusRun('2027-11', 'DRAF', ['baris' => [HAPUS_UID => ['user_id' => HAPUS_UID]]]),
    };

    $e = hrisError(fn () => hapusMantan());
    expect($e->errorCode)->toBe('gaji_belum_terkunci')->and($e->getMessage())->toContain('November 2027');
    mantanMasihUtuh();

    hapusRun('2027-11', 'TERKUNCI');
    expect(hapusMantan()['dihapus'])->toBeTrue();
})->with(['rapel', 'klaim', 'masukan']);

it('refuses a deactivated employee without an exit date', function () {
    mantanKaryawan();
    HrisKaryawan::query()->where('user_id', HAPUS_UID)->update(['tanggal_keluar' => null, 'alasan_keluar' => null]);

    expect(hrisError(fn () => hapusMantan())->errorCode)->toBe('belum_catat_keluar');
    mantanMasihUtuh();
});

it('keeps the face photo when the account cannot be deleted', function () {
    mantanKaryawan();
    // Refused by AccountService as the very last step, after the HRIS rows went.
    app(AccountRepository::class)->grantAdmin(HAPUS_UID, '*');

    expect(hrisError(fn () => hapusMantan())->errorCode)->toBe('akun_gagal_dihapus');
    mantanMasihUtuh();
});

it('deletes an employee whose id is longer than 31 characters', function () {
    $svc = app(HrisKaryawanService::class);
    $uid = $svc->create(['nama' => 'Muhammad Abdurrahman Kusumawardhana Putra', 'pin' => '739154'], 'test')['user_id'];
    expect(strlen($uid))->toBeGreaterThan(31);
    $svc->keluar($uid, ['tanggal' => '2026-10-15', 'alasan' => 'RESIGN'], 'test');

    expect($svc->hapus($uid, 'u-pemanggil', 'HR Uji')['dihapus'])->toBeTrue();
});
