<?php

declare(strict_types=1);

use App\Modules\Hris\Services\HrisCvPemindai;
use App\Modules\Hris\Services\HrisError;

const CV_CONTOH = "BUDI SANTOSO\nCurriculum Vitae\nAlamat: Jl. Melati 5, Batam\nHP 0812-3456-7890 | budi@contoh.id\n\nPengalaman kasir toko 3 tahun. Orangnya ramah, ketelitian tinggi, bisa Excel.";

it('reads name, phone, email and address from the CV text', function () {
    $k = HrisCvPemindai::kontak(CV_CONTOH);

    expect($k['nama'])->toBe('Budi Santoso')
        ->and($k['hp'])->toBe('+6281234567890')
        ->and($k['email'])->toBe('budi@contoh.id')
        ->and($k['domisili'])->toBe('Jl. Melati 5, Batam');
});

it('returns null for what the CV does not show', function () {
    $k = HrisCvPemindai::kontak("Pengalaman kerja\nkasir\n");

    expect($k)->toBe(['nama' => null, 'hp' => null, 'email' => null, 'domisili' => null]);
});

it('splits criteria into separate items', function () {
    expect(HrisCvPemindai::butir("Ramah dan teliti\n- Bisa Excel, pengalaman kasir; SIM C"))
        ->toBe(['ramah', 'teliti', 'bisa excel', 'pengalaman kasir', 'sim c']);
});

it('counts the criteria found in the CV', function () {
    $c = HrisCvPemindai::cocok(CV_CONTOH, "Ramah dan teliti\nBisa Excel\nSIM C");

    expect($c['persen'])->toBe(75)
        ->and($c['ditemukan'])->toBe(['ramah', 'teliti', 'bisa excel'])
        ->and($c['belum'])->toBe(['sim c']);
});

it('has no score without criteria', function () {
    expect(HrisCvPemindai::cocok(CV_CONTOH, null))->toBeNull()
        ->and(HrisCvPemindai::cocok(CV_CONTOH, '  '))->toBeNull();
});

it('scans a text CV without storing it', function () {
    $r = HrisCvPemindai::pindai(base64_encode(CV_CONTOH), 'cv.txt', 'Ramah');

    expect($r['teks_terbaca'])->toBeTrue()
        ->and($r['kontak']['nama'])->toBe('Budi Santoso')
        ->and($r['cocok']['persen'])->toBe(100);
});

it('says so when a photo cannot be read', function () {
    $png = "\x89PNG\r\n\x1a\n".str_repeat("\0", 20);
    $r = HrisCvPemindai::pindai(base64_encode($png), 'cv.png', 'Ramah');

    expect($r['teks_terbaca'])->toBeFalse()
        ->and($r['catatan'])->toContain('Foto')
        ->and($r['cocok'])->toBeNull();
});

it('refuses unknown file kinds', function () {
    HrisCvPemindai::pindai(base64_encode('abc'), 'cv.exe', null);
})->throws(HrisError::class);

it('splits the match into position, skills and experience', function () {
    $c = HrisCvPemindai::cocok(CV_CONTOH, "Bisa Excel\nSIM C\nPengalaman minimal 4 tahun\nUsia maksimal 30 tahun", 'Kasir');

    expect($c['rincian'])->toBe([
        ['bagian' => 'POSISI', 'persen' => 100],
        ['bagian' => 'KEAHLIAN', 'persen' => 33],
        ['bagian' => 'PENGALAMAN', 'persen' => 75],
    ])
        ->and($c['persen'])->toBe(69)
        ->and($c['belum'])->toBe(['sim c', 'pengalaman minimal 4 tahun', 'usia maksimal 30 tahun']);
});

it('reads education and years of work without counting school years or age', function () {
    $cv = "Usia 24 tahun\nPendidikan\nSMK Negeri 1 2015 - 2018\nPengalaman Kerja\nBarista Kopi A 2019 - 2021\nKasir Toko B 2020 - 2022\n";

    expect(HrisCvPemindai::profil($cv))->toBe(['pendidikan' => 'SMA/SMK', 'pengalaman_tahun' => 3])
        ->and(HrisCvPemindai::profil('Ramah dan rajin'))->toBe(['pendidikan' => null, 'pengalaman_tahun' => null]);
});
