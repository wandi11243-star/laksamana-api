<?php

declare(strict_types=1);

use App\Modules\Account\Services\AccountService;
use App\Modules\Hris\Models\HrisDivisi;
use App\Modules\Hris\Models\HrisGajiPerubahan;
use App\Modules\Hris\Models\HrisKaryawan;
use App\Modules\Hris\Models\HrisPayrollRun;
use App\Modules\Hris\Services\HrisMealService;
use App\Modules\Hris\Services\HrisPayrollHitung;
use App\Modules\Hris\Services\HrisPayrollRunService;
use App\Modules\Hris\Services\HrisPayrollStrukturService;
use App\Modules\Hris\Services\HrisRekapAbsensiService;
use App\Modules\Hris\Services\HrisSettingsService;
use App\Modules\Hris\Services\HrisSlipService;
use Illuminate\Support\Carbon;
use Tests\Support\SkenarioSiklusGaji as Skenario;

require_once __DIR__.'/helpers.php';

/*
 * Tahap 4: a package that changes in the middle of a month.
 *
 * October 2026 has 31 days; the roster is Monday to Saturday, so a person who
 * works every scheduled day has hari_kerja = 27 (Sundays 4, 11, 18, 25 are off).
 * Change on the 22nd: the old package covers Oct 1-21 = 18 scheduled days, the
 * new one Oct 22-31 = 9 days (the 25th is a Sunday). Uang makan is Rp25.000 a day
 * from the global tariff unless a scenario sets a tarif_harian.
 *
 * A component is paid  nominal_segmen x hari_komponen_segmen / hari_kerja,
 * the two segments added BEFORE rounding, over the month's own hari_kerja.
 */

function pgSiapkan(): array
{
    Carbon::setTestNow(Skenario::SEKARANG);
    ['hr' => $hr, 'finance' => $finance, 'orang' => $orang] = Skenario::pasang();

    return [
        'hr' => $hr, 'finance' => $finance, 'orang' => $orang,
        'h' => ['Authorization' => 'Bearer '.loginAs(officeUser($hr))],
    ];
}

/** One more fake person with a salary structure; `$karyawan = false` leaves them without an employment record. */
function pgOrang(string $nama, int $pokok, array $tunjangan = [], string $status = 'TETAP', ?string $gabung = '2025-01-01', bool $karyawan = true, ?string $keluar = null): string
{
    $uid = (string) app(AccountService::class)->saveUserCore(['name' => $nama, 'pin' => Skenario::PIN])['id'];
    if ($karyawan) {
        $divisi = HrisDivisi::query()->where('kode', 'uji-bar')->firstOrFail();
        HrisKaryawan::query()->create(['user_id' => $uid, 'divisi_id' => $divisi->id, 'status_kerja' => $status,
            'tanggal_gabung' => $gabung, 'tanggal_keluar' => $keluar, 'alasan_keluar' => $keluar === null ? null : 'RESIGN']);
    }
    app(HrisPayrollStrukturService::class)->simpanStruktur($uid, ['pokok' => $pokok, 'tunjangan' => $tunjangan,
        'bank_nama' => 'BCA', 'bank_no' => '200'.random_int(100, 999)], 'test');

    return $uid;
}

function pgTj(string $kode, string $nama, int $nominal, bool $pajak = true, bool $bpjs = true, array $lain = []): array
{
    return ['kode' => $kode, 'nama' => $nama, 'nominal' => $nominal, 'kena_pajak' => $pajak, 'kena_bpjs' => $bpjs] + $lain;
}

function pgGanti(string $uid, ?string $tanggal, int $pokok, ?array $tunjangan, string $bulan = '2026-10'): array
{
    return app(HrisPayrollStrukturService::class)->jadwalkanPerubahan($uid, array_filter([
        'berlaku_bulan' => $bulan, 'berlaku_tanggal' => $tanggal, 'pokok' => $pokok, 'tunjangan' => $tunjangan,
        'alasan' => 'Training selesai'], fn ($v) => $v !== null), 'test');
}

/** Full month, every scheduled day punched, except the listed dates. */
function pgHadir(string $uid, array $kecuali = []): void
{
    Skenario::bulanPenuh($uid, Skenario::hariKerjaBulan(), kecuali: $kecuali);
}

function pgSusun(array $h, array $baris = [], string $bulan = '2026-10'): array
{
    return test()->postJson("/api/v1/hris/payroll/run/{$bulan}/susun", ['baris' => $baris], $h)->assertOk()->json('data');
}

function pgBaris(array $draf, string $uid): array
{
    return collect($draf['baris'])->firstWhere('user_id', $uid) ?? test()->fail("Baris {$uid} tidak ada di draf.");
}

function pgKomponen(array $baris, string $kode): int
{
    $cocok = array_values(array_filter($baris['komponen'], fn ($k) => $k['kode'] === $kode));
    expect($cocok)->toHaveCount(1);

    return $cocok[0]['nilai'];
}

// ------------------------------------------------------------------ mesin lama

it('kasus emas: mesin tanpa pergantian memberi hasil yang sama dengan mesin di origin/main', function () {
    $emas = json_decode((string) file_get_contents(__DIR__.'/../../Fixtures/hris/mesin-gaji-emas.json'), true, flags: JSON_THROW_ON_ERROR);
    expect($emas)->toHaveCount(5);
    foreach ($emas as $kasus) {
        expect(HrisPayrollHitung::hitung($kasus['struktur'], $kasus['hadir'], $kasus['pengaturan']))
            ->toBe($kasus['hasil'], $kasus['nama']);
    }
});

it('orang tanpa perubahan tengah bulan: total oktober, tanpa penanda, sidik tanpa elemen pergantian', function () {
    ['orang' => $orang, 'h' => $h] = pgSiapkan();
    $draf = pgSusun($h, [...Skenario::barisHr($orang), [
        'user_id' => $orang['Eka Uji'],
        'tambahan' => [['nama' => 'Kompensasi sisa cuti (3 hari)', 'nominal' => 300000, 'kompensasi_cuti_hari' => 3]],
    ]]);

    expect($draf['total_thp'])->toBe(21795000)
        ->and($draf['peringatan']['pergantian_gaji'])->toBe([]);
    foreach ($draf['baris'] as $b) {
        expect($b)->not->toHaveKey('pergantian_gaji')->not->toHaveKey('pergantian_gaji_tertahan');
    }

    // One fixed list per line; since #420 it ends with bank account, PTKP and allowance flags.
    // Amounts are unchanged, only the hash value differs from before.
    $strukturSvc = app(HrisPayrollStrukturService::class);
    $kanonik = ['bulan' => '2026-10', 'versi_pengaturan' => app(HrisPayrollStrukturService::class)->pengaturan()['versi'],
        'hari_raya' => '', 'pajak_aktif' => false, 'bpjs_aktif' => false,
        'baris' => array_map(fn ($b) => [
            $b['user_id'], $b['hadir'], $b['hari_kerja'], $b['masa_kerja_bulan'], null, null,
            $b['lembur_jam'], $b['klaim'], $b['rapel'], $b['pokok'],
            $b['tunjangan_jabatan'] + $b['transport_makan'] + $b['tunjangan_kehadiran'],
            $b['denda_telat'], $b['denda_alpa'], $b['hari_dibayar'], $b['tambahan'], $b['potongan_lain'],
            (function () use ($strukturSvc, $b) {
                $st = $strukturSvc->strukturUntukBulan($b['user_id'], '2026-10');

                return [(string) ($st['bank_nama'] ?? ''), (string) ($st['bank_no'] ?? ''), (string) ($st['ptkp'] ?? 'TK/0'),
                    array_map(fn ($t) => [(bool) ($t['kena_pajak'] ?? true), (bool) ($t['kena_bpjs'] ?? true)],
                        array_values($st['tunjangan'] ?? []))];
            })(),
        ], $draf['baris'])];
    expect($draf['sidik_draf'])->toBe(hash('sha256', json_encode($kanonik)));
});

it('rekap per tanggal: dua rentang menjumlah ke bulan penuh dan ringkasan lama tidak berubah', function () {
    ['orang' => $orang] = pgSiapkan();
    $rekap = app(HrisRekapAbsensiService::class);
    [$ringkas, $harian] = $rekap->ringkasanGajiLengkap('2026-10');
    expect($rekap->ringkasanGaji('2026-10'))->toBe($ringkas);

    // Cici: leave, paid izin and unpaid izin all fall before the 22nd.
    $cici = $orang['Cici Uji'];
    $penuh = HrisRekapAbsensiService::totalRentang($harian[$cici]['hari'], $harian[$cici]['izin_dibayar']);
    $lama = HrisRekapAbsensiService::totalRentang($harian[$cici]['hari'], $harian[$cici]['izin_dibayar'], null, '2026-10-21');
    $baru = HrisRekapAbsensiService::totalRentang($harian[$cici]['hari'], $harian[$cici]['izin_dibayar'], '2026-10-22', null);
    foreach (['hadir', 'cuti', 'izin_dibayar', 'izin_tak_dibayar', 'alfa', 'ph', 'akan_datang'] as $k) {
        expect($lama[$k] + $baru[$k])->toBe($penuh[$k], $k);
    }
    expect($penuh['cuti'])->toBe(2)->and($penuh['izin_dibayar'])->toBe(1)->and($penuh['izin_tak_dibayar'])->toBe(1)
        ->and($baru['cuti'] + $baru['izin_dibayar'] + $baru['izin_tak_dibayar'])->toBe(0);
    // The whole-month recap read the old way gives the same payroll figures.
    $dariTotal = HrisRekapAbsensiService::ringkasTotal($penuh);
    foreach (['hadir', 'hari_kerja', 'hari_dibayar', 'cuti', 'izin_dibayar', 'izin_tak_dibayar', 'alpa_hari'] as $k) {
        expect($dariTotal[$k])->toBe($ringkas[$cici][$k], $k);
    }
});

// ------------------------------------------------------------- pergantian dibagi

it('pergantian tanggal 22: pokok dan tunjangan berbeda dibayar per segmen, dijumlah sebelum pembulatan', function () {
    ['h' => $h] = pgSiapkan();
    $pia = pgOrang('Pia Uji', 2700000, [pgTj('kesehatan', 'TJ Kesehatan', 270000)]);
    pgHadir($pia);
    pgGanti($pia, '2026-10-22', 3240000, [pgTj('kesehatan', 'TJ Kesehatan', 540000)]);

    $b = pgBaris(pgSusun($h), $pia);

    // Pokok:      (2.700.000 x 18 + 3.240.000 x 9) / 27 = 77.760.000 / 27 = 2.880.000
    // Kesehatan:  (  270.000 x 18 +   540.000 x 9) / 27 =  9.720.000 / 27 =   360.000
    // Uang makan: 27 hari x 25.000 = 675.000        THP = 2.880.000 + 360.000 + 675.000
    expect($b['hari_kerja'])->toBe(27)->and($b['hari_dibayar'])->toBe(27)
        ->and($b['pokok'])->toBe(2880000)
        ->and(pgKomponen($b, 'kesehatan'))->toBe(360000)
        ->and($b['tunjangan_jabatan'])->toBe(360000)
        ->and($b['uang_makan'])->toBe(675000)
        ->and($b['transport_makan'])->toBe(675000)
        ->and($b['thp'])->toBe(3915000)
        ->and($b['pergantian_gaji'])->toBe(['tanggal' => '2026-10-22'])
        ->and($b)->not->toHaveKey('pergantian_gaji_tertahan');
});

it('komponen yang hanya ada di satu paket dibayar untuk hari paket itu saja', function () {
    ['h' => $h] = pgSiapkan();
    // Only the new package has TJ Project; only the old one has TJ Kesehatan.
    $qin = pgOrang('Qin Uji', 2700000, [pgTj('kesehatan', 'TJ Kesehatan', 270000)]);
    pgHadir($qin);
    pgGanti($qin, '2026-10-22', 2700000, [pgTj('project', 'TJ Project', 270000)]);

    $b = pgBaris(pgSusun($h), $qin);

    // Kesehatan (lama saja): 270.000 x 18 / 27 = 180.000. Project (baru saja): 270.000 x 9 / 27 = 90.000.
    expect($b['pokok'])->toBe(2700000)
        ->and(pgKomponen($b, 'kesehatan'))->toBe(180000)
        ->and(pgKomponen($b, 'project'))->toBe(90000)
        ->and($b['tunjangan_jabatan'])->toBe(270000)
        ->and($b['thp'])->toBe(2700000 + 270000 + 675000);
});

it('cuti di segmen lama dan baru dengan kerajinan yang tidak dibayar saat cuti', function () {
    ['h' => $h] = pgSiapkan();
    $cut = pgOrang('Cut Uji', 2700000, [pgTj('kerajinan', 'TJ Kerajinan', 270000)]);
    pgHadir($cut, kecuali: ['2026-10-08', '2026-10-28']);
    Skenario::pengajuan($cut, 'CUTI', '2026-10-08', '2026-10-08');
    Skenario::pengajuan($cut, 'CUTI', '2026-10-28', '2026-10-28');
    pgGanti($cut, '2026-10-22', 3240000, [pgTj('kerajinan', 'TJ Kerajinan', 540000)]);

    $b = pgBaris(pgSusun($h), $cut);

    // Leave is paid time, so pokok pays all 27 days: (2.700.000 x 18 + 3.240.000 x 9) / 27 = 2.880.000.
    // Kerajinan has dibayar_saat [], so each segment loses its leave day:
    //   lama 18 - 1 = 17 days, baru 9 - 1 = 8 days: (270.000 x 17 + 540.000 x 8) / 27 = 8.910.000 / 27 = 330.000.
    // Uang makan: 25 days present x 25.000 = 625.000.
    expect($b['hari_kerja'])->toBe(27)->and($b['hari_dibayar'])->toBe(27)
        ->and($b['pokok'])->toBe(2880000)
        ->and(pgKomponen($b, 'kerajinan'))->toBe(330000)
        ->and($b['uang_makan'])->toBe(625000)
        ->and($b['thp'])->toBe(2880000 + 330000 + 625000)
        ->and($b['pergantian_gaji']['tanggal'])->toBe('2026-10-22');
});

it('tarif uang makan per orang mengikuti paket yang berlaku pada tanggal hadir', function () {
    ['h' => $h] = pgSiapkan();
    $mak = pgOrang('Mak Uji', 2700000, [pgTj('makan', 'Uang makan', 0, false, false, ['tarif_harian' => 20000])]);
    pgHadir($mak);
    pgGanti($mak, '2026-10-22', 2700000, [pgTj('makan', 'Uang makan', 0, false, false, ['tarif_harian' => 30000])]);

    $b = pgBaris(pgSusun($h), $mak);

    // 18 days x 20.000 + 9 days x 30.000 = 360.000 + 270.000 = 630.000
    expect($b['hari_makan'])->toBe(27)->and($b['uang_makan'])->toBe(630000)
        ->and($b['transport_makan'])->toBe(630000)
        ->and($b['pokok'])->toBe(2700000)->and($b['thp'])->toBe(3330000);

    $rekapMakan = collect(app(HrisMealService::class)->pratinjau('2026-10')['baris'])->firstWhere('user_id', $mak);
    expect($rekapMakan['total'])->toBe(630000)
        ->and($rekapMakan['segmen']['lama'])->toBe(['hari' => 18, 'nominal' => 20000, 'total' => 360000])
        ->and($rekapMakan['segmen']['baru'])->toBe(['hari' => 9, 'nominal' => 30000, 'total' => 270000]);
});

it('alpa di segmen baru mengurangi hanya hari paket baru, denda training tetap per kejadian', function () {
    ['h' => $h] = pgSiapkan();
    $alp = pgOrang('Alp Uji', 2700000, [], 'PROBATION');
    pgHadir($alp, kecuali: ['2026-10-29']);
    pgGanti($alp, '2026-10-22', 3240000, null);

    $b = pgBaris(pgSusun($h), $alp);

    // 29 Oct is a scheduled day without a punch: ALFA, in the new segment. Days paid 18 + 8 = 26 of 27.
    // Pokok: (2.700.000 x 18 + 3.240.000 x 8) / 27 = 74.520.000 / 27 = 2.760.000.
    // Uang makan 26 x 25.000 = 650.000. Denda alpa 1 x 50.000 (pengaturan Skenario).
    expect($b['alpa_hari'])->toBe(1)->and($b['hari_dibayar'])->toBe(26)
        ->and($b['pokok'])->toBe(2760000)
        ->and($b['denda_alpa'])->toBe(50000)
        ->and($b['thp'])->toBe(2760000 + 650000 - 50000);
});

it('paket baru yang sama dengan paket lama memberi angka yang sama dengan tanpa pergantian', function () {
    ['h' => $h] = pgSiapkan();
    $sama = pgOrang('Sam Uji', 2700000, [pgTj('kesehatan', 'TJ Kesehatan', 270000), pgTj('kerajinan', 'TJ Kerajinan', 135000)]);
    $tetap = pgOrang('Tet Uji', 2700000, [pgTj('kesehatan', 'TJ Kesehatan', 270000), pgTj('kerajinan', 'TJ Kerajinan', 135000)]);
    foreach ([$sama, $tetap] as $uid) {
        pgHadir($uid, kecuali: ['2026-10-09', '2026-10-27']);
        Skenario::pengajuan($uid, 'CUTI', '2026-10-09', '2026-10-09');
        Skenario::pengajuan($uid, 'CUTI', '2026-10-27', '2026-10-27');
    }
    pgGanti($sama, '2026-10-22', 2700000, [pgTj('kesehatan', 'TJ Kesehatan', 270000), pgTj('kerajinan', 'TJ Kerajinan', 135000)]);

    $draf = pgSusun($h);
    $a = pgBaris($draf, $sama);
    $b = pgBaris($draf, $tetap);
    expect($a['pergantian_gaji'])->toBe(['tanggal' => '2026-10-22']);
    foreach (['pokok', 'tunjangan_jabatan', 'transport_makan', 'tunjangan_kehadiran', 'uang_makan', 'thp', 'upah_bpjs', 'bruto_pajak'] as $k) {
        expect($a[$k])->toBe($b[$k], $k);
    }
    expect($a['komponen'])->toBe($b['komponen']);
});

it('karyawan masuk di bulan pergantian dibayar per hari kerjanya, yang keluar sebelum tanggal memakai paket lama', function () {
    ['h' => $h] = pgSiapkan();
    // Tia joins on the 16th: 5 scheduled days before the 22nd (16, 17, 19, 20, 21), 9 after. hari_kerja stretches
    // to 14 / (16 / 31) = 27,125 days, as for Dedi in the October scenario.
    $tia = pgOrang('Tia Uji', 2600000, [], 'KONTRAK', '2026-10-16');
    Skenario::bulanPenuh($tia, array_values(array_filter(Skenario::hariKerjaBulan(), fn ($d) => $d >= '2026-10-16')));
    pgGanti($tia, '2026-10-22', 3120000, null);
    // Uma: the same join date, same package both sides: must equal Dedi's Rp1.341.935.
    $uma = pgOrang('Uma Uji', 2600000, [], 'KONTRAK', '2026-10-16');
    Skenario::bulanPenuh($uma, array_values(array_filter(Skenario::hariKerjaBulan(), fn ($d) => $d >= '2026-10-16')));
    pgGanti($uma, '2026-10-22', 2600000, null);
    // Vera leaves on the 15th, before the change: the old package is her whole month, no marker.
    $vera = pgOrang('Vera Uji', 2600000, [], 'TETAP', '2025-01-01', true, '2026-10-15');
    Skenario::bulanPenuh($vera, array_values(array_filter(Skenario::hariKerjaBulan(), fn ($d) => $d <= '2026-10-15')));
    pgGanti($vera, '2026-10-22', 3120000, null);

    $draf = pgSusun($h);
    $t = pgBaris($draf, $tia);
    // (2.600.000 x 5 + 3.120.000 x 9) / 27,125 = 41.080.000 / 27,125 = 1.514.470,05
    expect($t['hari_dibayar'])->toBe(14)->and($t['pokok'])->toBe(1514470)
        ->and($t['pergantian_gaji'])->toBe(['tanggal' => '2026-10-22']);
    expect(pgBaris($draf, $uma)['pokok'])->toBe(1341935);
    $v = pgBaris($draf, $vera);
    expect($v['pokok'])->toBe(1258065)->and($v)->not->toHaveKey('pergantian_gaji')->not->toHaveKey('pergantian_gaji_tertahan');
    expect($draf['peringatan']['pergantian_gaji'])->toBe([]);
});

// ----------------------------------------------------- tanggal 1, mode, validasi

it('pergantian tanggal 1 berlaku penuh sebulan seperti perubahan tanpa tanggal', function () {
    ['h' => $h] = pgSiapkan();
    $a = pgOrang('Ana Uji', 2700000);
    $b = pgOrang('Bimo Uji', 2700000);
    pgHadir($a);
    pgHadir($b);
    pgGanti($a, '2026-10-01', 3240000, null);
    pgGanti($b, null, 3240000, null);

    $draf = pgSusun($h);
    expect(pgBaris($draf, $a)['pokok'])->toBe(3240000)
        ->and(pgBaris($draf, $a))->not->toHaveKey('pergantian_gaji')
        ->and(pgBaris($draf, $a)['thp'])->toBe(pgBaris($draf, $b)['thp']);
});

it('mode bulan_berikutnya: paket baru mulai tanggal 1 bulan berikutnya, oktober tetap paket lama', function () {
    ['h' => $h] = pgSiapkan();
    app(HrisPayrollStrukturService::class)->simpanPengaturan(['pergantianGaji' => 'bulan_berikutnya'], 'test');
    $ben = pgOrang('Ben Uji', 2700000);
    $cak = pgOrang('Cak Uji', 2700000);
    pgHadir($ben);
    pgHadir($cak);
    pgGanti($ben, '2026-10-22', 3240000, null);
    pgGanti($cak, '2026-10-01', 3240000, null);

    $svc = app(HrisPayrollStrukturService::class);
    expect($svc->strukturUntukBulan($ben, '2026-10')['pokok'])->toBe(2700000)
        ->and($svc->strukturUntukBulan($ben, '2026-11')['pokok'])->toBe(3240000)
        ->and($svc->strukturUntukBulan($cak, '2026-10')['pokok'])->toBe(3240000);

    $draf = pgSusun($h);
    expect(pgBaris($draf, $ben)['pokok'])->toBe(2700000)
        ->and(pgBaris($draf, $ben))->not->toHaveKey('pergantian_gaji')
        ->and(pgBaris($draf, $cak)['pokok'])->toBe(3240000);
    // On 10 October the 22nd is still waiting for November: the form that edits the pay in force edits
    // the base row and leaves the waiting change alone.
    Carbon::setTestNow('2026-10-10 10:00:00');
    $svc->simpanStruktur($ben, ['pokok' => 2800000, 'tunjangan' => []], 'test');
    expect(HrisGajiPerubahan::query()->where('user_id', $ben)->first()->pokok)->toBe(3240000)
        ->and($svc->strukturUntukBulan($ben, '2026-10')['pokok'])->toBe(2800000)
        ->and($svc->strukturUntukBulan($ben, '2026-11')['pokok'])->toBe(3240000);
});

it('jadwalkan perubahan: tanggal harus di dalam bulan, format YYYY-MM-DD, dan dikembalikan apa adanya', function () {
    ['h' => $h] = pgSiapkan();
    $uid = pgOrang('Dan Uji', 2700000);
    $url = "/api/v1/hris/payroll/struktur/{$uid}/perubahan";

    $this->postJson($url, ['berlaku_bulan' => '2026-10', 'berlaku_tanggal' => '2026-11-01', 'pokok' => 3000000], $h)
        ->assertStatus(422)->assertJsonPath('error.code', 'validation_failed');
    $this->postJson($url, ['berlaku_bulan' => '2026-10', 'berlaku_tanggal' => '2026-09-30', 'pokok' => 3000000], $h)->assertStatus(422);
    $this->postJson($url, ['berlaku_bulan' => '2026-10', 'berlaku_tanggal' => '22/10/2026', 'pokok' => 3000000], $h)->assertStatus(422);
    $this->postJson($url, ['berlaku_bulan' => '2026-10', 'berlaku_tanggal' => '2026-10-32', 'pokok' => 3000000], $h)->assertStatus(422);
    expect(HrisGajiPerubahan::query()->where('user_id', $uid)->count())->toBe(0);

    $this->postJson($url, ['berlaku_bulan' => '2026-10', 'berlaku_tanggal' => '2026-10-22', 'pokok' => 3000000], $h)
        ->assertOk()->assertJsonPath('data.berlaku_tanggal', '2026-10-22');
    $this->getJson($url, $h)->assertOk()->assertJsonPath('data.0.berlaku_tanggal', '2026-10-22');
    // Same month again replaces the entry, date included: left out means from the 1st.
    $this->postJson($url, ['berlaku_bulan' => '2026-10', 'pokok' => 3100000], $h)
        ->assertOk()->assertJsonPath('data.berlaku_tanggal', null);
    expect(HrisGajiPerubahan::query()->where('user_id', $uid)->count())->toBe(1);
});

it('bulan yang sudah terkunci menolak perubahan bertanggal', function () {
    ['h' => $h] = pgSiapkan();
    $uid = pgOrang('Eko Uji', 2700000);
    HrisPayrollRun::query()->create(['bulan' => '2026-10', 'status' => 'TERKUNCI']);

    $this->postJson("/api/v1/hris/payroll/struktur/{$uid}/perubahan",
        ['berlaku_bulan' => '2026-10', 'berlaku_tanggal' => '2026-10-22', 'pokok' => 3000000], $h)
        ->assertStatus(409)->assertJsonPath('error.code', 'run_terkunci');
    expect(HrisGajiPerubahan::query()->where('user_id', $uid)->count())->toBe(0);
});

// --------------------------------------------------------- koreksi dan peringatan

it('koreksi manual di bulan pergantian: peringatan, penanda di baris, dan sebulan penuh memakai paket lama', function () {
    ['h' => $h] = pgSiapkan();
    $orang = [];
    foreach (['Fil' => 'prorata_hari', 'Gus' => 'hari_kerja', 'Hen' => 'hadir'] as $nama => $kolom) {
        $uid = pgOrang("{$nama} Uji", 2700000);
        pgHadir($uid);
        pgGanti($uid, '2026-10-22', 3240000, null);
        $orang[$kolom] = $uid;
    }

    $draf = pgSusun($h, [
        ['user_id' => $orang['prorata_hari'], 'prorata_hari' => 20],
        ['user_id' => $orang['hari_kerja'], 'hari_kerja' => 26],
        ['user_id' => $orang['hadir'], 'hadir' => 25],
    ]);

    // Old package for the whole month, nothing guessed:
    //   prorata_hari 20 of 27: 2.700.000 x 20 / 27 = 2.000.000
    //   hari_kerja 26 (27 present, capped at 26): 2.700.000 x 26 / 26 = 2.700.000
    //   hadir 25 moves the paid days to 25 of 27: 2.700.000 x 25 / 27 = 2.500.000
    expect(pgBaris($draf, $orang['prorata_hari'])['pokok'])->toBe(2000000)
        ->and(pgBaris($draf, $orang['hari_kerja'])['pokok'])->toBe(2700000)
        ->and(pgBaris($draf, $orang['hadir'])['pokok'])->toBe(2500000);
    foreach ($orang as $alasan => $uid) {
        $b = pgBaris($draf, $uid);
        expect($b)->not->toHaveKey('pergantian_gaji')
            ->and($b['pergantian_gaji_tertahan']['tanggal'])->toBe('2026-10-22')
            ->and($b['pergantian_gaji_tertahan']['alasan'])->toBe($alasan)
            ->and($b['pergantian_gaji_tertahan']['pesan'])->toContain('Gaji berubah mulai 22 Oktober 2026');
    }
    expect(collect($draf['peringatan']['pergantian_gaji'])->pluck('alasan')->sort()->values()->all())
        ->toBe(['hadir', 'hari_kerja', 'prorata_hari'])
        ->and(collect($draf['peringatan']['pergantian_gaji'])->pluck('user_id')->sort()->values()->all())
        ->toBe(collect($orang)->values()->sort()->values()->all());
});

it('rincian per tanggal tidak tersedia: peringatan dan paket lama untuk sebulan', function () {
    ['h' => $h] = pgSiapkan();
    // No employment record and no roster: the recap has nothing for this person.
    $uid = pgOrang('Ika Uji', 2700000, [], 'TETAP', null, false);
    pgGanti($uid, '2026-10-22', 3240000, null);

    $b = pgBaris(pgSusun($h), $uid);
    expect($b['pokok'])->toBe(2700000)
        ->and($b['pergantian_gaji_tertahan']['alasan'])->toBe('tanpa_rincian')
        ->and($b)->not->toHaveKey('pergantian_gaji');
});

it('sidik_draf berubah bila tanggal atau paket pergantian berubah, dan menggugurkan persetujuan', function () {
    ['h' => $h, 'finance' => $finance] = pgSiapkan();
    $uid = pgOrang('Jon Uji', 2700000);
    pgHadir($uid);
    pgGanti($uid, '2026-10-22', 3240000, null);

    $url = '/api/v1/hris/payroll/run/2026-10';
    $sidik1 = pgSusun($h)['sidik_draf'];
    expect(pgSusun($h)['sidik_draf'])->toBe($sidik1);
    hrisSetujuFinance('2026-10', $finance);

    pgGanti($uid, '2026-10-23', 3240000, null);
    expect($this->getJson($url, $h)->json('data.draf_berubah'))->toBeTrue();
    $sidik2 = pgSusun($h)['sidik_draf'];
    expect($sidik2)->not->toBe($sidik1);
    expect($this->getJson($url, $h)->json('data.disetujui_finance'))->toBeFalse();

    pgGanti($uid, '2026-10-23', 3300000, null);
    expect(pgSusun($h)['sidik_draf'])->not->toBe($sidik2);
});

// -------------------------------------------------------------- slip dan pajak

it('slip terkunci membeku: satu baris per komponen, penanda tanggal, kotor dikurangi potongan sama dengan THP', function () {
    ['h' => $h, 'finance' => $finance] = pgSiapkan();
    $pia = pgOrang('Pia Uji', 2700000, [pgTj('kesehatan', 'TJ Kesehatan', 270000)]);
    pgHadir($pia);
    pgGanti($pia, '2026-10-22', 3240000, [pgTj('kesehatan', 'TJ Kesehatan', 540000)]);

    $url = '/api/v1/hris/payroll/run/2026-10';
    pgSusun($h);
    hrisSetujuFinance('2026-10', $finance);
    hrisKunciHttp('2026-10', $h)->assertOk()->assertJsonPath('data.status', 'TERKUNCI');

    $slip = app(HrisPayrollRunService::class)->slipBeku('2026-10', $pia);
    expect($slip['pergantian_gaji'])->toBe(['tanggal' => '2026-10-22'])
        ->and($slip['pokok'])->toBe(2880000)
        ->and(array_values(array_filter($slip['komponen'], fn ($k) => $k['kode'] === 'kesehatan')))
        ->toBe([['kode' => 'kesehatan', 'nama' => 'TJ Kesehatan', 'nilai' => 360000]]);
    $kotor = $slip['pokok'] + array_sum(array_column($slip['komponen'], 'nilai')) + $slip['uang_makan'];
    expect($kotor)->toBe(3915000)->and($kotor - $slip['bpjs_karyawan']['total'] - $slip['denda_telat'] - $slip['denda_alpa'])->toBe($slip['thp']);

    $html = app(HrisSlipService::class)->htmlSlip($slip, '2026-10');
    expect($html)->toContain('Gaji berubah mulai 22 Oktober 2026');
    expect(app(HrisSlipService::class)->buatPdfSlip($slip, '2026-10'))->toStartWith('%PDF');
    // A slip without the marker prints no such line.
    $tanpa = $slip;
    unset($tanpa['pergantian_gaji']);
    expect(app(HrisSlipService::class)->htmlSlip($tanpa, '2026-10'))->not->toContain('Gaji berubah mulai');

    // Frozen: neither a later change nor the setting touches the slip, and the locked month refuses new changes.
    app(HrisPayrollStrukturService::class)->simpanPengaturan(['pergantianGaji' => 'bulan_berikutnya'], 'test');
    $this->postJson("/api/v1/hris/payroll/struktur/{$pia}/perubahan",
        ['berlaku_bulan' => '2026-10', 'berlaku_tanggal' => '2026-10-25', 'pokok' => 1], $h)->assertStatus(409);
    expect(app(HrisPayrollRunService::class)->slipBeku('2026-10', $pia))->toBe($slip);
    $beku = $this->getJson($url, $h)->assertOk()->json('data');
    expect(pgBaris($beku, $pia)['pergantian_gaji'])->toBe(['tanggal' => '2026-10-22']);
});

it('pajak dan BPJS menyala: bendera tiap paket berlaku pada bagian harinya sendiri', function () {
    ['h' => $h] = pgSiapkan();
    $ter = [['tahun' => 2026, 'baris' => [
        ['kategori' => 'A', 'penghasilanSampai' => 3000000, 'tarifPersen' => 0],
        ['kategori' => 'A', 'penghasilanSampai' => 10000000, 'tarifPersen' => 5],
    ]]];
    $bpjs = [['tahun' => 2026, 'kesehatanPersenKaryawan' => 1, 'kesehatanPersenPerusahaan' => 4, 'batasUpahKesehatan' => 12000000,
        'jhtPersenKaryawan' => 2, 'jhtPersenPerusahaan' => 3.7, 'jpPersenKaryawan' => 1, 'jpPersenPerusahaan' => 2,
        'batasUpahJp' => 10500000, 'jkkPersenPerusahaan' => 0.24, 'jkmPersenPerusahaan' => 0.3]];
    app(HrisPayrollStrukturService::class)->simpanPengaturan(
        ['pajakAktif' => true, 'bpjsAktif' => true, 'terPerTahun' => $ter, 'bpjsPerTahun' => $bpjs], 'test');
    // Kena pajak both sides; kena BPJS only in the new package.
    $pia = pgOrang('Pia Uji', 2700000, [pgTj('kesehatan', 'TJ Kesehatan', 270000, true, false)]);
    pgHadir($pia);
    pgGanti($pia, '2026-10-22', 3240000, [pgTj('kesehatan', 'TJ Kesehatan', 540000, true, true)]);

    $b = pgBaris(pgSusun($h), $pia);

    // Pokok 2.880.000 and kesehatan 360.000 (270.000 x 18 + 540.000 x 9, over 27), both taxable: bruto 3.240.000.
    // BPJS wage: pokok + the new-package share only, 540.000 x 9 / 27 = 180.000: 3.060.000.
    // PPh TER A (5% above Rp3.000.000), three gross-up passes: 162.000, 170.100, 170.505.
    // BPJS karyawan: 1% + 2% + 1% of 3.060.000 = 30.600 + 61.200 + 30.600 = 122.400.
    // THP: 2.880.000 + 360.000 + 675.000 + 170.505 - 122.400 = 3.963.105, rounded to hundreds.
    expect($b['bruto_pajak'])->toBe(3240000)
        ->and($b['upah_bpjs'])->toBe(3060000)
        ->and($b['pph_ter'])->toBe(170505)->and($b['tunjangan_pajak'])->toBe(170505)
        ->and($b['bpjs_karyawan'])->toBe(['kesehatan' => 30600, 'jht' => 61200, 'jp' => 30600, 'total' => 122400])
        ->and($b['thp'])->toBe(3963100);
});

it('THR di bulan pergantian memakai paket di akhir bulan', function () {
    ['h' => $h] = pgSiapkan();
    $pia = pgOrang('Pia Uji', 2700000);
    pgHadir($pia);
    pgGanti($pia, '2026-10-22', 3240000, null);

    $draf = test()->postJson('/api/v1/hris/payroll/run/2026-10/susun', ['baris' => [], 'hari_raya' => '2026-10-28'], $h)->assertOk()->json('data');
    $b = pgBaris($draf, $pia);

    // Joined in 2025: 12 months, so THR is one full month of the package the month ends on, not a blend.
    expect($b['masa_kerja_bulan'])->toBe(12)->and($b['thr'])->toBe(3240000)->and($b['pokok'])->toBe(2880000);
});

// -------------------------------------------------------------- mesin: penjaga

it('mesin: paket identik dua segmen sama dengan satu paket pada banyak kasus acak', function () {
    mt_srand(41106);
    $katalog = [['kode' => 'kesehatan', 'dibayar_saat' => ['cuti', 'ph', 'izin_dibayar']], ['kode' => 'kerajinan', 'dibayar_saat' => []],
        ['kode' => 'project', 'dibayar_saat' => ['cuti']]];
    $pengaturan = ['komponenGaji' => $katalog, 'pembulatan' => 'satuan', 'tarifLemburJam' => 10000,
        'dendaProbation' => ['aktif' => true, 'telatPerKejadian' => 10000, 'alpaPerHari' => 50000]];
    $kodeAda = ['kesehatan', 'kerajinan', 'project'];
    for ($i = 0; $i < 400; $i++) {
        $baris = [];
        foreach (array_slice($kodeAda, 0, mt_rand(0, 3)) as $kode) {
            $baris[] = pgTj($kode, strtoupper($kode), mt_rand(1, 40) * 10000, (bool) mt_rand(0, 1), (bool) mt_rand(0, 1));
        }
        $baris[] = pgTj('makan', 'Uang makan', 0, (bool) mt_rand(0, 1), (bool) mt_rand(0, 1));
        $paket = ['pokok' => mt_rand(10, 60) * 100000, 'tunjangan' => $baris, 'kategoriTer' => 'A', 'bulan' => '2026-10', 'tahun' => 2026, 'thrBulanKerja' => null];
        $hk = mt_rand(20, 31);
        $lama = ['hariDibayar' => mt_rand(0, 12), 'cuti' => 0, 'ph' => 0, 'izinDibayar' => 0];
        $baru = ['hariDibayar' => mt_rand(0, 12), 'cuti' => 0, 'ph' => 0, 'izinDibayar' => 0];
        foreach ([&$lama, &$baru] as &$s) {
            $s['cuti'] = mt_rand(0, min(2, $s['hariDibayar']));
            $s['ph'] = mt_rand(0, min(1, $s['hariDibayar'] - $s['cuti']));
            $s['izinDibayar'] = mt_rand(0, min(1, $s['hariDibayar'] - $s['cuti'] - $s['ph']));
        }
        unset($s);
        $dibayar = $lama['hariDibayar'] + $baru['hariDibayar'];
        $makanLama = $lama['hariDibayar'] * 20000;
        $makanBaru = $baru['hariDibayar'] * 20000;
        $hadir = ['hadir' => (float) $dibayar, 'hariKerja' => (float) max($hk, $dibayar), 'prorataHari' => (float) $dibayar,
            'uangMakan' => $makanLama + $makanBaru, 'statusKaryawan' => 'tetap', 'sumber' => 'absensi',
            'rincian' => ['cuti' => $lama['cuti'] + $baru['cuti'], 'ph' => $lama['ph'] + $baru['ph'],
                'izin_dibayar' => $lama['izinDibayar'] + $baru['izinDibayar'], 'hadir' => $dibayar]];
        foreach ([true, false] as $nyala) {
            $a = $pengaturan + ['pajakAktif' => $nyala, 'bpjsAktif' => $nyala, 'terPerTahun' => [['tahun' => 2026, 'baris' => [
                ['kategori' => 'A', 'penghasilanSampai' => 4000000, 'tarifPersen' => 0], ['kategori' => 'A', 'penghasilanSampai' => 99000000, 'tarifPersen' => 5]]]],
                'bpjsPerTahun' => [['tahun' => 2026, 'kesehatanPersenKaryawan' => 1, 'kesehatanPersenPerusahaan' => 4, 'batasUpahKesehatan' => 12000000,
                    'jhtPersenKaryawan' => 2, 'jhtPersenPerusahaan' => 3.7, 'jpPersenKaryawan' => 1, 'jpPersenPerusahaan' => 2,
                    'batasUpahJp' => 10500000, 'jkkPersenPerusahaan' => 0.24, 'jkmPersenPerusahaan' => 0.3]]];
            $satu = HrisPayrollHitung::hitung($paket, $hadir, $a);
            $dua = HrisPayrollHitung::hitung($paket + ['pergantian' => ['tanggal' => '2026-10-22', 'lama' => $paket]],
                $hadir + ['segmen' => ['lama' => $lama + ['uangMakan' => $makanLama], 'baru' => $baru + ['uangMakan' => $makanBaru]]], $a);
            $pg = $dua['pergantian'];
            unset($dua['pergantian']);
            expect($pg)->toBe(['tanggal' => '2026-10-22']);
            foreach (['pokok', 'tunjanganJabatan', 'transportMakan', 'tunjanganKehadiran', 'brutoPajak', 'upahBpjs', 'tunjanganPajak', 'thp'] as $k) {
                expect($dua[$k])->toBe($satu[$k], "kasus {$i} {$k}");
            }
        }
    }
});

it('mesin: pergantian tanpa rincian segmen yang cocok ditolak, bukan dihitung diam-diam', function () {
    $paket = ['pokok' => 2700000, 'tunjangan' => [], 'bulan' => '2026-10', 'tahun' => 2026];
    $hadir = ['hadir' => 27.0, 'hariKerja' => 27.0, 'prorataHari' => 27.0, 'uangMakan' => 0, 'sumber' => 'absensi', 'rincian' => ['cuti' => 0]];
    $segmen = ['lama' => ['hariDibayar' => 18, 'cuti' => 0, 'ph' => 0, 'izinDibayar' => 0, 'uangMakan' => 0],
        'baru' => ['hariDibayar' => 9, 'cuti' => 0, 'ph' => 0, 'izinDibayar' => 0, 'uangMakan' => 0]];
    $pergantian = ['tanggal' => '2026-10-22', 'lama' => $paket];

    expect(fn () => HrisPayrollHitung::hitung($paket + ['pergantian' => $pergantian], $hadir, []))->toThrow(InvalidArgumentException::class);
    $salah = $segmen;
    $salah['baru']['hariDibayar'] = 8;
    expect(fn () => HrisPayrollHitung::hitung($paket + ['pergantian' => $pergantian], $hadir + ['segmen' => $salah], []))->toThrow(InvalidArgumentException::class);
    expect(fn () => HrisPayrollHitung::hitung($paket + ['pergantian' => $pergantian], ['hari_manual' => true] + $hadir + ['segmen' => $segmen], []))
        ->toThrow(InvalidArgumentException::class);
    expect(HrisPayrollHitung::hitung($paket + ['pergantian' => $pergantian], $hadir + ['segmen' => $segmen], [])['pokok'])->toBe(2700000);
});

it('pengaturan pergantianGaji: bawaan prorata, hanya dua nilai, menaikkan versi', function () {
    ['h' => $h] = pgSiapkan();
    $svc = app(HrisPayrollStrukturService::class);
    expect($svc->pengaturan()['pergantianGaji'])->toBe('prorata');

    $versi = $svc->pengaturan()['versi'];
    $this->putJson('/api/v1/hris/payroll/pengaturan', ['pergantianGaji' => 'bulan_berikutnya'], $h)
        ->assertOk()->assertJsonPath('data.pergantianGaji', 'bulan_berikutnya')->assertJsonPath('data.versi', $versi + 1);
    $this->putJson('/api/v1/hris/payroll/pengaturan', ['pergantianGaji' => 'kapan_saja'], $h)
        ->assertStatus(422)->assertJsonPath('error.code', 'validation_failed');
    expect($svc->pengaturan()['pergantianGaji'])->toBe('bulan_berikutnya');
});

it('pengaturan pergantianGaji ditolak untuk HR yang bukan Admin Modul HRIS', function () {
    pgSiapkan();
    $hrBiasa = (string) app(AccountService::class)->saveUserCore(['name' => 'Lia Uji', 'pin' => Skenario::PIN])['id'];
    app(AccountService::class)->setModuleAccessCore('test', $hrBiasa, 'hris', true);
    $hr = app(HrisSettingsService::class);
    $hr->save(['hr' => [...($hr->get('hr', []) ?: []), $hrBiasa]]);
    $h = ['Authorization' => 'Bearer '.loginAs(officeUser($hrBiasa))];

    $this->putJson('/api/v1/hris/payroll/pengaturan', ['pergantianGaji' => 'bulan_berikutnya'], $h)
        ->assertStatus(403)->assertJsonPath('error.code', 'forbidden');
    expect(app(HrisPayrollStrukturService::class)->pengaturan()['pergantianGaji'])->toBe('prorata');
});
