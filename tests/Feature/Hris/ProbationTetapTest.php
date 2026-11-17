<?php

declare(strict_types=1);

use App\Modules\Account\Services\AccountService;
use App\Modules\Hris\Models\HrisAudit;
use App\Modules\Hris\Models\HrisDivisi;
use App\Modules\Hris\Models\HrisGajiPerubahan;
use App\Modules\Hris\Models\HrisKaryawan;
use App\Modules\Hris\Models\HrisKontrak;
use App\Modules\Hris\Models\HrisPayrollRun;
use App\Modules\Hris\Services\HrisPayrollStrukturService;
use Illuminate\Support\Carbon;
use Tests\Support\SkenarioSiklusGaji as Skenario;

require_once __DIR__.'/helpers.php';

/*
 * #416: leaving probation through a contract. A PKWT/PKWTT contract can carry
 * the new base pay (a scheduled change from the contract's start date), and in
 * the month of graduation only lateness and absence before that date are fined.
 *
 * October 2026 (Monday-Saturday roster, Sundays off). The 11th is a Sunday.
 */

function ptSiapkan(): array
{
    Carbon::setTestNow(Skenario::SEKARANG);
    ['hr' => $hr] = Skenario::pasang();

    return ['h' => ['Authorization' => 'Bearer '.loginAs(officeUser($hr))]];
}

/** A Karyawan in the test Divisi with a salary structure. */
function ptOrang(string $nama, int $pokok, array $tunjangan = [], string $status = 'TETAP'): string
{
    $uid = (string) app(AccountService::class)->saveUserCore(['name' => $nama, 'pin' => Skenario::PIN])['id'];
    $divisi = HrisDivisi::query()->where('kode', 'uji-bar')->firstOrFail();
    HrisKaryawan::query()->create(['user_id' => $uid, 'divisi_id' => $divisi->id, 'status_kerja' => $status, 'tanggal_gabung' => '2025-01-01']);
    app(HrisPayrollStrukturService::class)->simpanStruktur($uid, ['pokok' => $pokok, 'tunjangan' => $tunjangan,
        'bank_nama' => 'BCA', 'bank_no' => '200'.random_int(100, 999)], 'test');

    return $uid;
}

function ptTj(string $kode, string $nama, int $nominal): array
{
    return ['kode' => $kode, 'nama' => $nama, 'nominal' => $nominal, 'kena_pajak' => true, 'kena_bpjs' => true];
}

function ptGanti(string $uid, string $tanggal, int $pokok): array
{
    return app(HrisPayrollStrukturService::class)->jadwalkanPerubahan($uid, [
        'berlaku_bulan' => '2026-10', 'berlaku_tanggal' => $tanggal, 'pokok' => $pokok, 'alasan' => 'Lulus probation'], 'test');
}

/** Full month, every scheduled day punched, except the listed dates. */
function ptHadir(string $uid, array $kecuali = []): void
{
    Skenario::bulanPenuh($uid, Skenario::hariKerjaBulan(), kecuali: $kecuali);
}

function ptSusun(array $h): array
{
    return test()->postJson('/api/v1/hris/payroll/run/2026-10/susun', ['baris' => []], $h)->assertOk()->json('data');
}

function ptBaris(array $draf, string $uid): array
{
    return collect($draf['baris'])->firstWhere('user_id', $uid) ?? test()->fail("Baris {$uid} tidak ada di draf.");
}

function ptKontrakUrl(string $uid): string
{
    return "/api/v1/hris/kelola/karyawan/{$uid}/kontrak";
}

/** Employees on probation, with a base pay of Rp3.000.000. */
function ptProbation(string $nama, ?string $akhirPercobaan = null): string
{
    $uid = ptOrang($nama, 3000000, [], 'PROBATION');
    if ($akhirPercobaan !== null) {
        HrisKaryawan::query()->where('user_id', $uid)->update(['akhir_percobaan' => $akhirPercobaan]);
    }

    return $uid;
}

// ------------------------------------------------------------ kontrak + gaji_baru

it('kontrak PKWTT dengan gaji_baru menjadwalkan perubahan gaji dari tanggal mulai, atomik dengan kontrak', function () {
    ['h' => $h] = ptSiapkan();
    $uid = ptOrang('Pro Uji', 3000000, [ptTj('kesehatan', 'TJ Kesehatan', 270000)], 'PROBATION');

    $this->postJson(ptKontrakUrl($uid), ['jenis' => 'PKWTT', 'mulai' => '2026-10-11', 'gaji_baru' => 3500000], $h)
        ->assertCreated()
        ->assertJsonPath('data.jenis', 'PKWTT')
        ->assertJsonPath('data.gaji_baru', ['pokok' => 3500000, 'berlaku_tanggal' => '2026-10-11']);

    $p = HrisGajiPerubahan::query()->where('user_id', $uid)->sole();
    expect((string) $p->berlaku_bulan)->toBe('2026-10')
        ->and($p->berlaku_tanggal->format('Y-m-d'))->toBe('2026-10-11')
        ->and((int) $p->pokok)->toBe(3500000)
        ->and($p->tunjangan[0]['nominal'])->toBe(270000)
        ->and(HrisKontrak::query()->where('user_id', $uid)->count())->toBe(1)
        ->and(HrisAudit::query()->where('aksi', 'perubahan_gaji_dijadwalkan')->where('ref_id', $uid)->count())->toBe(1);
});

it('kontrak PKWT yang mulai tanggal 1 menyimpan berlaku_tanggal kosong, seperti perubahan biasa', function () {
    ['h' => $h] = ptSiapkan();
    $uid = ptOrang('Satu Uji', 3000000, [], 'PROBATION');

    $this->postJson(ptKontrakUrl($uid), ['jenis' => 'PKWT', 'mulai' => '2026-10-01', 'akhir' => '2027-09-30', 'gaji_baru' => '3500000'], $h)
        ->assertCreated()->assertJsonPath('data.gaji_baru.pokok', 3500000);

    expect(HrisGajiPerubahan::query()->where('user_id', $uid)->sole()->berlaku_tanggal)->toBeNull();
});

it('tanpa gaji_baru kontrak berjalan seperti biasa dan tanpa kunci gaji_baru', function () {
    ['h' => $h] = ptSiapkan();
    $uid = ptOrang('Biasa Uji', 3000000, [], 'PROBATION');

    $r = $this->postJson(ptKontrakUrl($uid), ['jenis' => 'PKWTT', 'mulai' => '2026-10-11'], $h)->assertCreated();
    expect($r->json('data'))->not->toHaveKey('gaji_baru')
        ->and(HrisGajiPerubahan::query()->where('user_id', $uid)->count())->toBe(0);
});

it('gaji_baru ditolak bila karyawan bukan sedang probation', function () {
    ['h' => $h] = ptSiapkan();
    $tetap = ptOrang('Tetap Uji', 3000000, [], 'TETAP');

    $this->postJson(ptKontrakUrl($tetap), ['jenis' => 'PKWTT', 'mulai' => '2026-10-11', 'gaji_baru' => 3500000], $h)
        ->assertStatus(422)->assertJsonPath('error.code', 'validation_failed')
        ->assertJsonPath('error.message', 'Gaji baru hanya untuk karyawan yang lulus probation.');

    // The contract before it is PKWT, not PROBATION.
    $kontrak = ptOrang('Kontrak Uji', 3000000, [], 'KONTRAK');
    HrisKontrak::query()->create(['user_id' => $kontrak, 'jenis' => 'PKWT', 'mulai' => '2026-01-01', 'akhir' => '2026-09-30']);
    $this->postJson(ptKontrakUrl($kontrak), ['jenis' => 'PKWTT', 'mulai' => '2026-10-11', 'gaji_baru' => 3500000], $h)
        ->assertStatus(422)->assertJsonPath('error.code', 'validation_failed');

    expect(HrisGajiPerubahan::query()->whereIn('user_id', [$tetap, $kontrak])->count())->toBe(0)
        ->and(HrisKontrak::query()->where('user_id', $tetap)->count())->toBe(0);
});

it('gaji_baru ditolak untuk jenis PROBATION dan MAGANG, dan untuk nilai yang bukan rupiah bulat', function () {
    ['h' => $h] = ptSiapkan();
    $uid = ptOrang('Jenis Uji', 3000000, [], 'PROBATION');

    foreach (['PROBATION', 'MAGANG'] as $jenis) {
        $this->postJson(ptKontrakUrl($uid), ['jenis' => $jenis, 'mulai' => '2026-10-11', 'akhir' => '2026-12-31', 'gaji_baru' => 3500000], $h)
            ->assertStatus(422)->assertJsonPath('error.code', 'validation_failed');
    }
    foreach ([0, -5, 'abc', 3500000.5] as $nilai) {
        $this->postJson(ptKontrakUrl($uid), ['jenis' => 'PKWTT', 'mulai' => '2026-10-11', 'gaji_baru' => $nilai], $h)
            ->assertStatus(422)->assertJsonPath('error.code', 'validation_failed');
    }
    expect(HrisKontrak::query()->where('user_id', $uid)->count())->toBe(0)
        ->and(HrisGajiPerubahan::query()->where('user_id', $uid)->count())->toBe(0);
});

it('run yang sudah terkunci menolak gaji_baru dan kontrak ikut batal', function () {
    ['h' => $h] = ptSiapkan();
    $uid = ptOrang('Kunci Uji', 3000000, [], 'PROBATION');
    HrisPayrollRun::query()->create(['bulan' => '2026-10', 'status' => 'TERKUNCI']);

    $this->postJson(ptKontrakUrl($uid), ['jenis' => 'PKWTT', 'mulai' => '2026-10-11', 'gaji_baru' => 3500000], $h)
        ->assertStatus(409)->assertJsonPath('error.code', 'run_terkunci');

    expect(HrisKontrak::query()->where('user_id', $uid)->count())->toBe(0)
        ->and(HrisGajiPerubahan::query()->where('user_id', $uid)->count())->toBe(0);
});

// ------------------------------------------------------------ gaji bulan peralihan

it('contoh issue: 3,0 jt jadi 3,5 jt, lulus tgl 11, 22 hari kerja (7 + 15) memberi pokok sekitar 3,34 jt', function () {
    ['h' => $h] = ptSiapkan();
    $uid = ptProbation('Contoh Uji');
    $sebelum = ['2026-10-01', '2026-10-02', '2026-10-03', '2026-10-05', '2026-10-06', '2026-10-07', '2026-10-08'];
    $sesudah = ['2026-10-12', '2026-10-13', '2026-10-14', '2026-10-15', '2026-10-16', '2026-10-17', '2026-10-19', '2026-10-20',
        '2026-10-21', '2026-10-22', '2026-10-23', '2026-10-24', '2026-10-26', '2026-10-27', '2026-10-28'];
    Skenario::bulanPenuh($uid, [...$sebelum, ...$sesudah]);

    $this->postJson(ptKontrakUrl($uid), ['jenis' => 'PKWTT', 'mulai' => '2026-10-11', 'gaji_baru' => 3500000], $h)->assertCreated();
    $b = ptBaris(ptSusun($h), $uid);

    // (7 x 3.000.000 + 15 x 3.500.000) / 22 = 73.500.000 / 22 = 3.340.909
    expect($b['hari_kerja'])->toBe(22)->and($b['hari_dibayar'])->toBe(22)
        ->and($b['pokok'])->toBe(3340909)
        // The 11th is a Sunday (OFF): the new pay still starts on that date.
        ->and($b['pergantian_gaji'])->toBe(['tanggal' => '2026-10-11']);
});

// ------------------------------------------------------------ denda sebelum lulus

it('telat dan alpa sesudah tanggal lulus tidak didenda, sebelumnya didenda', function () {
    ['h' => $h] = ptSiapkan();
    $uid = ptProbation('Denda Uji');
    // Late on the 5th and 14th, absent on the 8th and 20th; graduation on the 11th.
    Skenario::bulanPenuh($uid, Skenario::hariKerjaBulan(), kecuali: ['2026-10-08', '2026-10-20'], telat: ['2026-10-05', '2026-10-14']);
    $this->postJson(ptKontrakUrl($uid), ['jenis' => 'PKWTT', 'mulai' => '2026-10-11', 'gaji_baru' => 3500000], $h)->assertCreated();

    $b = ptBaris(ptSusun($h), $uid);

    // One late (the 5th) x 10.000 and one absence (the 8th) x 50.000; the 14th and 20th are free.
    expect($b['denda_telat'])->toBe(10000)->and($b['denda_alpa'])->toBe(50000)
        // The row itself still reports the whole month's counts.
        ->and($b['telat_kali'])->toBe(2)->and($b['alpa_hari'])->toBe(2);
});

it('tanpa tanggal lulus di bulan itu probation tetap didenda sebulan penuh', function () {
    ['h' => $h] = ptSiapkan();
    $uid = ptProbation('Penuh Uji');
    Skenario::bulanPenuh($uid, Skenario::hariKerjaBulan(), kecuali: ['2026-10-20'], telat: ['2026-10-14']);

    $b = ptBaris(ptSusun($h), $uid);

    expect($b['denda_telat'])->toBe(10000)->and($b['denda_alpa'])->toBe(50000);
});

it('draf yang disusun sebelum dan sesudah kontrak dicatat memberi hasil dan sidik yang sama', function () {
    ['h' => $h] = ptSiapkan();
    $uid = ptProbation('Sama Uji', '2026-10-10');
    Skenario::bulanPenuh($uid, Skenario::hariKerjaBulan(), kecuali: ['2026-10-08', '2026-10-20'], telat: ['2026-10-05', '2026-10-14']);
    ptGanti($uid, '2026-10-11', 3500000);

    $sebelum = ptSusun($h);
    $this->postJson(ptKontrakUrl($uid), ['jenis' => 'PKWTT', 'mulai' => '2026-10-11'], $h)->assertCreated();
    expect(HrisKaryawan::query()->where('user_id', $uid)->value('status_kerja'))->toBe('TETAP');
    $sesudah = ptSusun($h);

    $a = ptBaris($sebelum, $uid);
    $z = ptBaris($sesudah, $uid);
    expect($a['denda_telat'])->toBe(10000)->and($a['denda_alpa'])->toBe(50000)
        ->and($z['denda_telat'])->toBe($a['denda_telat'])->and($z['denda_alpa'])->toBe($a['denda_alpa'])
        ->and($z['thp'])->toBe($a['thp'])
        ->and($sesudah['sidik_draf'])->toBe($sebelum['sidik_draf']);
});

it('tanggal lulus jatuh di hari OFF tetap dipakai apa adanya, tidak digeser ke hari kerja berikutnya', function () {
    ['h' => $h] = ptSiapkan();
    $uid = ptProbation('Off Uji');
    ptHadir($uid, kecuali: ['2026-10-10', '2026-10-12']);
    // The 11th is a Sunday: late on Saturday the 10th is before it, Monday the 12th is after it.
    $this->postJson(ptKontrakUrl($uid), ['jenis' => 'PKWTT', 'mulai' => '2026-10-11', 'gaji_baru' => 3500000], $h)->assertCreated();

    $b = ptBaris(ptSusun($h), $uid);

    expect($b['pergantian_gaji'])->toBe(['tanggal' => '2026-10-11'])
        ->and($b['alpa_hari'])->toBe(2)
        ->and($b['denda_alpa'])->toBe(50000);
});
