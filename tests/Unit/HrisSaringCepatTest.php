<?php

declare(strict_types=1);

use App\Modules\Hris\Models\HrisLowongan;
use App\Modules\Hris\Services\HrisCvAnalisa;
use App\Modules\Hris\Services\HrisCvPemindai;
use App\Modules\Hris\Services\HrisError;
use App\Modules\Hris\Services\HrisKriteriaTerlarang;
use App\Modules\Hris\Services\HrisSaringCepat as S;
use App\Modules\Hris\Services\HrisWilayah as W;

// Every person and CV here is made up.

const SARING_KINI = 1_798_700_000_000; // 31 Dec 2026

function hariLalu(int $n): int
{
    return SARING_KINI - $n * 86_400_000;
}

/** @param array<string,mixed> $form @param array<string,mixed> $saring */
function saringUji(array $form = [], ?string $cv = null, array $saring = [], int $hari = 5, string $sumber = 'WEBSITE', ?string $domisili = null): array
{
    $low = new HrisLowongan(['posisi' => 'Waiters', 'saring' => $saring === [] ? null : $saring]);

    return S::nilai(S::data($form === [] ? null : $form, $cv, $domisili, $sumber, hariLalu($hari)), S::atur($low), SARING_KINI);
}

/** @return array<string,int> */
function nilaiPer(array $hasil): array
{
    return array_column($hasil['rincian'], 'nilai', 'bagian');
}

it('gives the full score from the form alone, with a reason for each part', function () {
    $h = saringUji(['pengalaman_lama' => 'LEBIH_3', 'pengalaman' => 'Empat tahun jadi waiter di resto.', 'domisili' => 'Pekanbaru']);

    expect($h['skor'])->toBe(23)->and($h['maks'])->toBe(23)->and($h['cukup'])->toBeTrue()
        ->and(array_column($h['rincian'], 'alasan'))->toBe(['"waiters" ada di jawaban formulir.', 'Jawaban formulir: lebih dari 3 tahun.',
            'Melamar 5 hari lalu.', '"resto" ada di jawaban formulir.', 'Domisili: Pekanbaru.']);
});

it('scores length and freshness in steps', function () {
    $lama = fn (string $v) => nilaiPer(saringUji(['pengalaman_lama' => $v, 'pengalaman' => 'waiter']))['Lama pengalaman'];
    $baru = fn (int $hari) => nilaiPer(saringUji(['pengalaman' => 'waiter'], hari: $hari))['Kebaruan lamaran'];

    expect(array_map($lama, ['LEBIH_3', 'SATU_TIGA', 'KURANG_1', 'BELUM']))->toBe([6, 4, 2, 0])
        ->and(array_map($baru, [0, 30, 31, 90, 91, 180, 181]))->toBe([4, 4, 3, 3, 1, 1, 0]);
});

it('uses the keywords HR set, and gives less for a related one', function () {
    $atur = ['kata_cocok' => ['pramusaji'], 'kata_berkaitan' => ['kasir']];

    expect(nilaiPer(saringUji(['pengalaman' => 'Pramusaji setahun'], saring: $atur))['Pengalaman sesuai posisi'])->toBe(9)
        ->and(nilaiPer(saringUji(['pengalaman' => 'Kasir toko'], saring: $atur))['Pengalaman sesuai posisi'])->toBe(5)
        ->and(nilaiPer(saringUji(['pengalaman' => 'Waiter'], saring: $atur))['Pengalaman sesuai posisi'])->toBe(0);
});

it('takes 3 off only when the experience told is not relevant', function () {
    $tidak = saringUji(['pengalaman_lama' => 'SATU_TIGA', 'pengalaman' => 'Sopir truk']);
    $kosong = saringUji(['pengalaman_lama' => 'SATU_TIGA']);

    expect(nilaiPer($tidak)['Tidak ada pengalaman relevan'])->toBe(-3)->and($tidak['skor'])->toBe(5)
        ->and($kosong['cukup'])->toBeFalse()->and(nilaiPer($kosong))->not->toHaveKey('Tidak ada pengalaman relevan')
        ->and(saringUji(['pengalaman_lama' => 'BELUM'])['cukup'])->toBeTrue();
});

it('does not take a wish or a denial for experience', function () {
    foreach (['Belum pernah jadi waiter', 'Ingin belajar jadi waiter di cafe', 'Saya melamar sebagai waiter'] as $cerita) {
        expect(nilaiPer(saringUji(['pengalaman_lama' => 'BELUM', 'pengalaman' => $cerita]))['Pengalaman sesuai posisi'])->toBe(0);
    }
    expect(nilaiPer(saringUji(['pengalaman' => 'Waiter dua tahun, tidak pernah telat']))['Pengalaman sesuai posisi'])->toBe(9);
});

it('reads an uploaded CV by the same words and says where from, without guessing the date', function () {
    $cv = "Contoh Orang\nMelamar posisi Waiter\nPengalaman Kerja\nWaiter Kafe Contoh 2021 - 2023\nPendidikan\nSMK Contoh";
    $h = saringUji([], $cv, sumber: 'LAINNYA', hari: 0);

    expect($h['rincian'][0])->toMatchArray(['nilai' => 9, 'alasan' => '"waiters" ada di CV.'])
        ->and($h['rincian'][1])->toMatchArray(['nilai' => 4, 'alasan' => 'Terbaca di CV: 2 tahun.'])
        ->and($h['rincian'][2])->toMatchArray(['nilai' => 0, 'alasan' => 'Tanggal melamar tidak diketahui (CV dimasukkan HR).']);
});

it('labels a missed requirement with its reason, and never calls silence a miss', function () {
    $atur = ['pendidikan_min' => 'SMA/SMK', 'wajib_domisili' => true];
    $syarat = fn (array $form, ?string $cv = null) => array_column(saringUji($form, $cv, $atur)['syarat'], 'status', 'syarat');

    expect($syarat(['domisili' => 'Pekanbaru'], 'Pendidikan: SMK Contoh'))->toBe(['Pendidikan minimal SMA/SMK' => 'TERPENUHI', 'Berdomisili di Pekanbaru' => 'TERPENUHI'])
        ->and($syarat(['domisili' => 'Medan'], 'Pendidikan: SMP Contoh'))->toBe(['Pendidikan minimal SMA/SMK' => 'TIDAK', 'Berdomisili di Pekanbaru' => 'TIDAK'])
        ->and($syarat(['pengalaman' => 'waiter']))->toBe(['Pendidikan minimal SMA/SMK' => 'BELUM_JELAS', 'Berdomisili di Pekanbaru' => 'BELUM_JELAS'])
        ->and(saringUji(['domisili' => 'Medan'])['syarat'])->toBe([]);
});

it('places an address the way people type it', function () {
    foreach (['Pekanbaru' => W::DI_DALAM, 'pekan baru' => W::DI_DALAM, 'Payung Sekaki' => W::DI_DALAM, 'Jl. Padang No 3, Pekanbaru' => W::DI_DALAM,
        'Jl. Sudirman Pekanbaru' => W::DI_DALAM, 'Kab. Kampar' => W::DI_LUAR, 'Sukajadi, Bandung' => W::DI_LUAR, 'Jl. Melati 5' => W::BELUM_JELAS, '' => W::BELUM_JELAS] as $alamat => $di) {
        expect(W::cek((string) $alamat, 'Pekanbaru'))->toBe($di, (string) $alamat);
    }
});

it('finds personal traits, and leaves ordinary words alone', function () {
    foreach (['Usia maksimal 30 tahun' => 'umur', 'Perempuan' => 'gender', 'Muslim' => 'agama', 'Suku Melayu' => 'suku', 'Belum menikah' => 'status nikah',
        'Sehat jasmani dan rohani' => 'kesehatan', 'Berpenampilan menarik' => 'penampilan'] as $teks => $jenis) {
        expect(HrisKriteriaTerlarang::jenis($teks))->toBe($jenis);
    }
    foreach (['Paham single origin', 'Mengatur suku cadang', 'Menata penampilan makanan', 'Bisa Excel', 'Pengalaman 1 tahun', 'Menyajikan makanan sehat'] as $teks) {
        expect(HrisKriteriaTerlarang::jenis($teks))->toBeNull();
    }
});

it('refuses such a keyword and leaves such a criterion out of the AI reading', function () {
    expect(fn () => S::bersihkan(['kata_cocok' => ['Waiter', 'Perempuan']]))->toThrow(HrisError::class, 'menyangkut gender')
        ->and(S::bersihkan(['kata_cocok' => [' Waiter ', 'waiter', '']]))->toMatchArray(['kata_cocok' => ['Waiter'], 'kota' => 'Pekanbaru', 'wajib_domisili' => false]);
    $low = new HrisLowongan(['syarat_wajib' => "Perempuan\nSMA", 'kriteria' => "Ramah\nUsia maksimal 25 tahun"]);
    expect(HrisCvAnalisa::kriteria($low))->toBe(['SMA', 'Ramah'])
        ->and(array_column(HrisCvAnalisa::dilewati($low), 'jenis'))->toBe(['gender', 'umur']);
});

it('starts from the position title until HR sets keywords', function () {
    expect(S::atur(new HrisLowongan(['posisi' => 'Kitchen Crew (Cook, Cook Helper & Steward)'])))
        ->toMatchArray(['kata_cocok' => ['kitchen crew', 'cook', 'cook helper', 'steward', 'koki', 'juru masak', 'chef', 'kitchen', 'dishwasher', 'cuci piring'], 'bawaan' => true, 'kota' => 'Pekanbaru'])
        ->and(S::atur(new HrisLowongan(['posisi' => 'Waiters']))['kata_cocok'])->toContain('pramusaji')
        ->and(S::atur(new HrisLowongan(['posisi' => 'Host']))['kata_cocok'])->toBe(['host'])
        ->and(S::atur(new HrisLowongan(['posisi' => 'Waiters', 'saring' => ['kata_cocok' => ['runner']]]))['kata_cocok'])->toBe(['runner']);
});

it('does not read the English word man as a school', function () {
    expect(HrisCvPemindai::profil('Hard working man')['pendidikan'])->toBeNull()
        ->and(HrisCvPemindai::profil('MAN 1 Contoh')['pendidikan'])->toBe('SMA/SMK');
});
