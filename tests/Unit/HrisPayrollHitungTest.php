<?php

use App\Modules\Hris\Services\HrisPayrollHitung as H;
use App\Modules\Hris\Services\HrisPayrollTabel as T;

/*
 * Pure payroll engine (port of hitung.ts): flat overtime, proportional THR,
 * nearest-hundred rounding, fixed-point TER gross-up, BPJS wage base, single
 * workday proration, probation fines, calendar-month period, versioned tables.
 * No DB, no clock — runs in CI. Dummy salary Rp 3jt throughout.
 */

function komponen(int $nilai, bool $pajak = true, bool $bpjs = true): array
{
    return ['nilai' => $nilai, 'kenaPajak' => $pajak, 'kenaBpjs' => $bpjs];
}

function strukturPokok3jt(array $ubah = []): array
{
    return array_merge([
        'pokok' => 3000000,
        'tunjanganJabatan' => komponen(0),
        'tunjanganTransport' => komponen(0),
        'tunjanganMakan' => komponen(0),
        'tunjanganKehadiran' => komponen(0),
        'kategoriTer' => 'A',
        'bulan' => '2026-10',
        'tahun' => 2026,
    ], $ubah);
}

function hadirPenuh(array $ubah = []): array
{
    return array_merge([
        'hadir' => 26, 'hariKerja' => 26, 'lemburJam' => 0, 'klaimDisetujui' => 0,
        'alpaHari' => 0, 'sakitHari' => 0, 'telatKali' => 0,
        'statusKaryawan' => 'tetap', 'rapel' => 0,
    ], $ubah);
}

function pengaturanUji(array $ubah = []): array
{
    return array_merge([
        'tarifLemburJam' => 10000,
        'pembulatan' => 'ratusan',
        'pajakAktif' => true,
        'bpjsAktif' => true,
        'dendaProbation' => ['aktif' => true, 'telatPerKejadian' => 5000, 'alpaPerHari' => 10000],
        'terPerTahun' => [[
            'tahun' => 2026,
            'baris' => [
                ['kategori' => 'A', 'penghasilanSampai' => 5400000, 'tarifPersen' => 0],
            ],
        ]],
        'bpjsPerTahun' => [[
            'tahun' => 2026,
            'kesehatanPersenKaryawan' => 1, 'kesehatanPersenPerusahaan' => 4,
            'batasUpahKesehatan' => 12000000,
            'jhtPersenKaryawan' => 2, 'jhtPersenPerusahaan' => 3.7,
            'jpPersenKaryawan' => 1, 'jpPersenPerusahaan' => 2,
            'batasUpahJp' => 10500000,
            'jkkPersenPerusahaan' => 0.24, 'jkmPersenPerusahaan' => 0.3,
        ]],
    ], $ubah);
}

it('flat 2 jam = 20000, THR 6 bulan = setengah gaji', function () {
    expect(H::tarifLemburFlat(2, 10000))->toBe(20000);
    expect(H::hitungTHR(3000000, 6))->toBe(1500000);
});

it('pays full pokok with zero TER and deducts BPJS on the BPJS wage', function () {
    $slip = H::hitung(strukturPokok3jt(), hadirPenuh(), pengaturanUji());

    expect($slip['pokok'])->toBe(3000000)
        ->and($slip['tunjanganPajak'])->toBe(0)
        ->and($slip['upahBpjs'])->toBe(3000000)
        ->and($slip['bpjsKaryawan'])->toBe(['kesehatan' => 30000, 'jht' => 60000, 'jp' => 30000, 'total' => 120000])
        ->and($slip['thp'])->toBe(2880000)
        ->and($slip['adalahDesember'])->toBeFalse()
        ->and($slip['faktorProrata'])->toBe(1.0);
});

it('rounds to the nearest hundred: 3299850 becomes 3299900', function () {
    expect(H::bulatkanRatusan(3299850))->toBe(3299900)
        ->and(H::bulatkan(3299850, 'ratusan'))->toBe(3299900)
        ->and(H::bulatkan(3299850, 'ribu'))->toBe(3300000)
        ->and(H::bulatkan(3299850, 'tanpa'))->toBe(3299850);
});

it('grosses up TER to a fixed point within 3 passes', function () {
    $pengaturan = pengaturanUji(['terPerTahun' => [[
        'tahun' => 2026,
        'baris' => [['kategori' => 'A', 'penghasilanSampai' => 100000000, 'tarifPersen' => 5]],
    ]]]);

    $slip = H::hitung(strukturPokok3jt(), hadirPenuh(), $pengaturan);

    // pass1: 5% of 3000000 = 150000; pass2: 5% of 3150000 = 157500;
    // pass3: 5% of 3157500 = 157875 (converged).
    expect($slip['tunjanganPajak'])->toBe(157875)
        ->and($slip['pphTer'])->toBe(157875)
        ->and($slip['brutoPajak'])->toBe(3000000)
        ->and($slip['thp'])->toBe(3037900);
});

it('excludes non-BPJS allowances, overtime and THR from the BPJS wage', function () {
    $struktur = strukturPokok3jt(['tunjanganJabatan' => komponen(1000000, true, false)]);
    $hadir = hadirPenuh(['lemburJam' => 2]);

    $slip = H::hitung($struktur, $hadir, pengaturanUji());

    // Taxable but not BPJS-liable: in the tax gross, out of the BPJS wage.
    expect($slip['lembur'])->toBe(20000)
        ->and($slip['brutoPajak'])->toBe(4020000)
        ->and($slip['upahBpjs'])->toBe(3000000);
});

it('prorates once on paid days; alpa and sakit never deduct twice', function () {
    $hadir = hadirPenuh(['hadir' => 13, 'alpaHari' => 5, 'sakitHari' => 3]);

    $slip = H::hitung(strukturPokok3jt(), $hadir, pengaturanUji());

    expect($slip['faktorProrata'])->toBe(0.5)
        ->and($slip['pokok'])->toBe(1500000)
        ->and($slip['dendaTelat'])->toBe(0)
        ->and($slip['dendaAlpa'])->toBe(0);
});

it('fines probation crew per telat event and per alpa day, never tetap crew', function () {
    $probation = H::hitung(
        strukturPokok3jt(),
        hadirPenuh(['statusKaryawan' => 'probation', 'telatKali' => 2, 'alpaHari' => 1]),
        pengaturanUji()
    );
    $tetap = H::hitung(
        strukturPokok3jt(),
        hadirPenuh(['telatKali' => 2, 'alpaHari' => 1]),
        pengaturanUji()
    );

    expect($probation['dendaTelat'])->toBe(10000)
        ->and($probation['dendaAlpa'])->toBe(10000)
        ->and($tetap['dendaTelat'])->toBe(0)
        ->and($tetap['dendaAlpa'])->toBe(0);
});

it('pays THR in-run, caps it at one salary, and flags December', function () {
    expect(H::hitungTHR(3000000, 18))->toBe(3000000)
        ->and(H::hitungTHR(3000000, 0))->toBe(0);

    $slip = H::hitung(
        strukturPokok3jt(['thrBulanKerja' => 6]),
        hadirPenuh(),
        pengaturanUji()
    );
    expect($slip['thr'])->toBe(1500000);

    $desember = H::hitung(
        strukturPokok3jt(['bulan' => '2026-12']),
        hadirPenuh(),
        pengaturanUji()
    );
    expect($desember['adalahDesember'])->toBeTrue();
});

it('maps dates to their calendar month and converts overtime to leave days', function () {
    expect(H::bulanRun('2026-10-31'))->toBe('2026-10')
        ->and(H::rentangBulan('2026-11'))->toBe(['2026-11-01', '2026-11-30'])
        ->and(H::rentangBulan('2028-02'))->toBe(['2028-02-01', '2028-02-29'])
        ->and(H::rentangBulan('2026-12'))->toBe(['2026-12-01', '2026-12-31'])
        ->and(H::overtimeLeave(25))->toBe(2)
        ->and(H::dasarPerJam(173000))->toBe(1000.0);
});

it('picks the newest table at or before the year, else the earliest', function () {
    $semua = [
        ['tahun' => 2024, 'nilai' => 'lama'],
        ['tahun' => 2026, 'nilai' => 'baru'],
    ];

    expect(T::pilihTahun($semua, 2026))->toMatchArray(['tahun' => 2026])
        ->and(T::pilihTahun($semua, 2025))->toMatchArray(['tahun' => 2024])
        ->and(T::pilihTahun($semua, 2020))->toMatchArray(['tahun' => 2024])
        ->and(T::tabelTer(pengaturanUji(), 2030)['tahun'])->toBe(2026);
});

it('rejects an empty table set instead of guessing rates', function () {
    expect(fn () => T::pilihTahun([], 2026))->toThrow(InvalidArgumentException::class, 'Tabel payroll belum diatur.');
});

it('maps PTKP to DJP TER buckets; dummy Rp 3jt PPh differs A vs B vs C', function () {
    expect(H::kategoriTerDariPtkp('TK/0'))->toBe('A')
        ->and(H::kategoriTerDariPtkp('TK/1'))->toBe('A')
        ->and(H::kategoriTerDariPtkp('K/0'))->toBe('A')
        ->and(H::kategoriTerDariPtkp('TK/2'))->toBe('B')
        ->and(H::kategoriTerDariPtkp('TK/3'))->toBe('B')
        ->and(H::kategoriTerDariPtkp('K/1'))->toBe('B')
        ->and(H::kategoriTerDariPtkp('K/2'))->toBe('B')
        ->and(H::kategoriTerDariPtkp('K/3'))->toBe('C')
        ->and(H::kategoriTerDariPtkp('tak-dikenal'))->toBe('A');

    $pengaturan = pengaturanUji(['terPerTahun' => [[
        'tahun' => 2026,
        'baris' => [
            ['kategori' => 'A', 'penghasilanSampai' => 100000000, 'tarifPersen' => 1],
            ['kategori' => 'B', 'penghasilanSampai' => 100000000, 'tarifPersen' => 2],
            ['kategori' => 'C', 'penghasilanSampai' => 100000000, 'tarifPersen' => 3],
        ],
    ]]]);
    $pph = fn (string $kat): int => H::hitung(
        strukturPokok3jt(['kategoriTer' => $kat]), hadirPenuh(), $pengaturan)['pphTer'];

    expect($pph('A'))->toBeGreaterThan(0)
        ->and($pph('B'))->toBeGreaterThan($pph('A'))
        ->and($pph('C'))->toBeGreaterThan($pph('B'));
});

it('menolak hitung tanpa tahun: tidak menebak tahun berjalan', function () {
    expect(fn () => H::hitung(
        strukturPokok3jt(['bulan' => '', 'tahun' => null]),
        hadirPenuh(), pengaturanUji()
    ))->toThrow(InvalidArgumentException::class, 'Tahun payroll wajib diisi');

    // Bulan valid masih menurunkan tahun seperti dulu.
    $slip = H::hitung(strukturPokok3jt(['tahun' => null]), hadirPenuh(), pengaturanUji());
    expect($slip['pokok'])->toBe(3000000);
});

it('pajak dan BPJS mati bawaan: THP tanpa tunjangan pajak dan tanpa potongan', function () {
    $pengaturan = pengaturanUji(['terPerTahun' => [[
        'tahun' => 2026,
        'baris' => [['kategori' => 'A', 'penghasilanSampai' => 99000000, 'tarifPersen' => 5]],
    ]]]);
    unset($pengaturan['pajakAktif'], $pengaturan['bpjsAktif']);

    $slip = H::hitung(strukturPokok3jt(), hadirPenuh(), $pengaturan);

    expect($slip['tunjanganPajak'])->toBe(0)
        ->and($slip['pphTer'])->toBe(0)
        ->and($slip['bpjsKaryawan']['total'])->toBe(0)
        ->and($slip['bpjsPerusahaan']['total'])->toBe(0)
        ->and($slip['thp'])->toBe(3000000);
});

it('pajak dan BPJS mati: tabel kosong tidak menggagalkan hitungan', function () {
    $pengaturan = pengaturanUji(['pajakAktif' => false, 'bpjsAktif' => false, 'terPerTahun' => [], 'bpjsPerTahun' => []]);

    expect(H::hitung(strukturPokok3jt(), hadirPenuh(), $pengaturan)['thp'])->toBe(3000000);
});

it('bonus menambah THP dan bruto pajak; potongan lain hanya mengurangi THP', function () {
    $slip = H::hitung(strukturPokok3jt(), hadirPenuh(['tambahan' => 500000, 'potonganLain' => 200000]), pengaturanUji(['bpjsAktif' => false]));

    expect($slip['tambahan'])->toBe(500000)
        ->and($slip['potonganLain'])->toBe(200000)
        ->and($slip['brutoPajak'])->toBe(3500000)
        ->and($slip['thp'])->toBe(3300000);
});
