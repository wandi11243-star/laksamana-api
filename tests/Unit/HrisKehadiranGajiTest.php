<?php

use App\Modules\Hris\Services\HrisPayrollHitung as H;
use App\Modules\Hris\Services\HrisPayrollRunService as R;
use App\Modules\Hris\Services\HrisRekapAbsensiService as Rekap;

/*
 * Attendance to pay (P5): which recap days are scheduled and paid, how HR
 * overrides layer on top, and the meal allowance that is never prorated.
 */

function totalRekap(array $over = []): array
{
    return $over + ['hadir' => 0, 'telat' => 0, 'tidak_lengkap' => 0, 'alfa' => 0, 'cuti' => 0, 'ph' => 0,
        'izin' => 0, 'izin_dibayar' => 0, 'izin_tak_dibayar' => 0, 'luar_masa' => 0, 'libur' => 0, 'belum_dijadwalkan' => 0,
        'akan_datang' => 0, 'telat_menit' => 0];
}

it('pays leave and paid izin but not alfa or unpaid izin', function () {
    $r = Rekap::ringkasTotal(totalRekap(['hadir' => 18, 'telat' => 2, 'alfa' => 1, 'cuti' => 2, 'ph' => 1,
        'izin_dibayar' => 1, 'izin_tak_dibayar' => 1, 'libur' => 4]));

    expect($r['hari_kerja'])->toBe(24)
        ->and($r['hari_dibayar'])->toBe(22)
        ->and($r['telat_kali'])->toBe(2)
        ->and($r['alpa_hari'])->toBe(1);
});

it('leaves unrostered days out of the scheduled days and counts days ahead as paid', function () {
    $r = Rekap::ringkasTotal(totalRekap(['hadir' => 5, 'belum_dijadwalkan' => 10, 'akan_datang' => 15]));

    expect($r['hari_kerja'])->toBe(20)->and($r['hari_dibayar'])->toBe(20)->and($r['belum_dijadwalkan'])->toBe(10);
});

it('uses the recap when HR typed nothing', function () {
    $auto = Rekap::ringkasTotal(totalRekap(['hadir' => 20, 'cuti' => 2, 'alfa' => 2]));

    expect(R::kehadiranEfektif([], $auto))->toMatchArray(['hadir' => 20.0, 'hari_kerja' => 24.0,
        'hari_dibayar' => 22.0, 'alpa_hari' => 2, 'sumber' => 'absensi']);
});

it('falls back to a full default month without a scheduled day', function () {
    $auto = Rekap::ringkasTotal(totalRekap(['belum_dijadwalkan' => 30]));

    foreach ([$auto, null] as $a) {
        expect(R::kehadiranEfektif([], $a))->toMatchArray(['hadir' => 26.0, 'hari_kerja' => 26.0,
            'hari_dibayar' => 26.0, 'sumber' => 'bawaan']);
    }
});

it('moves paid days with an edited hadir so paid leave survives', function () {
    $auto = Rekap::ringkasTotal(totalRekap(['hadir' => 20, 'cuti' => 2, 'alfa' => 2]));

    expect(R::kehadiranEfektif(['hadir' => 21], $auto))->toMatchArray(['hadir' => 21.0, 'hari_dibayar' => 23.0, 'sumber' => 'manual']);
});

it('lets typed paid days and scheduled days win', function () {
    $auto = Rekap::ringkasTotal(totalRekap(['hadir' => 20, 'cuti' => 2, 'alfa' => 2]));

    expect(R::kehadiranEfektif(['prorata_hari' => 24], $auto)['hari_dibayar'])->toBe(24.0)
        ->and(R::kehadiranEfektif(['prorata_hari' => 30], $auto)['hari_dibayar'])->toBe(24.0)
        ->and(R::kehadiranEfektif(['hadir' => 15, 'hari_kerja' => 20], $auto)['hari_dibayar'])->toBe(15.0);
});

it('pays a joiner or leaver against their own pattern', function () {
    $auto = Rekap::ringkasTotal(totalRekap(['hadir' => 13, 'luar_masa' => 15, 'libur' => 2]))
        + ['hari_aktif' => 15, 'hari_bulan' => 30];

    expect(R::kehadiranEfektif([], $auto))->toMatchArray(['hadir' => 13.0, 'hari_kerja' => 26.0, 'hari_dibayar' => 13.0]);
    // The office standard does not apply once the person has a roster.
    expect(R::kehadiranEfektif([], $auto, 22))->toMatchArray(['hari_kerja' => 26.0, 'hari_dibayar' => 13.0]);
});

it('stretches a partial roster to the whole month', function () {
    $auto = Rekap::ringkasTotal(totalRekap(['hadir' => 25, 'luar_masa' => 2])) + ['hari_aktif' => 28, 'hari_bulan' => 30];

    expect(R::kehadiranEfektif([], $auto, 22))->toMatchArray(['hari_kerja' => 25 / (28 / 30), 'hari_dibayar' => 25.0]);
});

it('keeps a full-month person on their own scheduled days', function () {
    $auto = Rekap::ringkasTotal(totalRekap(['hadir' => 20, 'alfa' => 2])) + ['hari_aktif' => 30, 'hari_bulan' => 30];

    expect(R::kehadiranEfektif([], $auto, 26))->toMatchArray(['hari_kerja' => 22.0, 'hari_dibayar' => 20.0]);
});

it('scales the standard month when a joiner has no roster yet', function () {
    $auto = Rekap::ringkasTotal(totalRekap(['belum_dijadwalkan' => 15, 'luar_masa' => 15]))
        + ['hari_aktif' => 15, 'hari_bulan' => 30];

    expect(R::kehadiranEfektif([], $auto))->toMatchArray(['hari_kerja' => 26.0, 'hari_dibayar' => 13.0, 'sumber' => 'bawaan']);
});

it('adds the meal allowance without prorating it and taxes it by the Makan flags', function () {
    $tabel = ['pembulatan' => 'satuan', 'terPerTahun' => [['tahun' => 2026, 'baris' => [['kategori' => 'A', 'penghasilanSampai' => 99000000, 'tarifPersen' => 0]]]],
        'bpjsPerTahun' => [['tahun' => 2026]]];
    $struktur = ['pokok' => 2000000, 'bulan' => '2026-11', 'tahun' => 2026,
        'tunjanganMakan' => ['nilai' => 0, 'kenaPajak' => true, 'kenaBpjs' => false]];
    $s = H::hitung($struktur, ['hadir' => 13, 'hariKerja' => 26, 'prorataHari' => 13, 'uangMakan' => 260000], $tabel);

    expect($s['pokok'])->toBe(1000000)
        ->and($s['transportMakan'])->toBe(260000)
        ->and($s['brutoPajak'])->toBe(1260000)
        ->and($s['upahBpjs'])->toBe(1000000);
});
