<?php

declare(strict_types=1);

use App\Modules\Hris\Models\HrisLowongan;
use App\Modules\Hris\Services\HrisCvAnalisa;
use App\Modules\Hris\Services\HrisError;
use App\Modules\Hris\Services\RedaksiPii;

it('sends work, education and skills to the AI, never who the person is', function () {
    $cv = <<<'T'
    SITI AMINAH
    CURRICULUM VITAE
    Nama
    :
    Siti Aminah
    Tempat, Tanggal Lahir : Bandung, 12 Mei 1999
    Jenis Kelamin: Perempuan
    Agama
    Islam
    Status: Belum menikah
    HP: 0813-1111-2222
    2021 - 2024 Barista, Kedai Contoh
    siti@example.com | instagram.com/sitiaminah | @siti.aminah
    Jl. Mawar No. 10, Bandung
    Usia 27 tahun, terbiasa kerja shift
    Nama perusahaan: PT Contoh Kopi
    Menjaga operasional tetap jalan lancar
    SMK Pariwisata Contoh
    Bu Siti dikenal teliti
    T;
    $aman = RedaksiPii::untukAi($cv, 'Siti Aminah');

    foreach (['Siti', 'Aminah', '1999', 'Perempuan', 'Islam', 'menikah', '0813', '2222', 'example.com', 'instagram', 'Mawar', '27 tahun'] as $x) {
        expect(mb_strtolower($aman))->not->toContain(mb_strtolower($x));
    }
    expect($aman)->toContain('2021 - 2024 Barista, Kedai Contoh')->toContain('terbiasa kerja shift')->toContain('PT Contoh Kopi')
        ->toContain('Menjaga operasional tetap jalan lancar')->toContain('SMK Pariwisata Contoh')->toContain('dikenal teliti');
});

it('counts a criterion only when its quote is really in the CV', function () {
    $r = HrisCvAnalisa::periksa(['lowongan' => [
        ['no' => 2, 'kriteria' => [['no' => 1, 'status' => 'SEBAGIAN', 'kutipan' => '2021 - 2024']]],
        ['no' => 1, 'kriteria' => [
            ['no' => 1, 'status' => 'TERPENUHI', 'kutipan' => "Barista,  Kedai\nContoh"],
            ['no' => 2, 'status' => 'TERPENUHI', 'kutipan' => 'Juara latte art nasional'],
            ['no' => 3, 'status' => 'SEBAGIAN', 'kutipan' => ''],
            ['no' => 4, 'status' => 'HEBAT', 'kutipan' => 'Kedai Contoh'],
            ['no' => 99, 'status' => 'TERPENUHI', 'kutipan' => 'Kedai Contoh'],
        ]],
        ['no' => 9, 'kriteria' => [['no' => 1, 'status' => 'TERPENUHI', 'kutipan' => 'Kedai Contoh']]],
    ]], [['Barista', 'Latte art', 'Excel', 'Ramah'], ['Pengalaman kasir']], 'Barista, Kedai Contoh 2021 - 2024');

    expect(array_keys($r))->toBe([0, 1])
        ->and(array_column($r[0], 'status'))->toBe(['TERPENUHI', 'TIDAK_TERLIHAT', 'TIDAK_TERLIHAT', 'TIDAK_TERLIHAT'])
        ->and($r[0][1]['kutipan'])->toBeNull()
        ->and($r[1])->toBe([['teks' => 'Pengalaman kasir', 'status' => 'SEBAGIAN', 'kutipan' => '2021 - 2024']]);
});

it('keeps only text in the summary and the lists', function () {
    expect(HrisCvAnalisa::uraian(['ringkasan' => ' Tiga tahun  barista. ', 'kekuatan' => ['Teliti', ['x'], ''], 'pertanyaan' => 'bukan daftar']))
        ->toBe(['ringkasan' => 'Tiga tahun barista.', 'kekuatan' => ['Teliti'], 'perlu_digali' => [], 'pertanyaan' => []]);
});

it('refuses an answer that skips a vacancy', function () {
    HrisCvAnalisa::periksa(['lowongan' => [['no' => 1, 'kriteria' => [['no' => 1, 'status' => 'TERPENUHI', 'kutipan' => 'Barista']]]]],
        [['Barista'], ['Kasir']], 'Barista');
})->throws(HrisError::class);

it('groups by fixed rules, and silence is never Kurang Cocok', function (array $status, string $kelompok, int $skor) {
    expect(HrisCvAnalisa::nilai(array_map(fn ($s) => ['status' => $s], $status)))->toBe([$kelompok, $skor]);
})->with([
    'all met' => [['TERPENUHI', 'TERPENUHI', 'SEBAGIAN'], 'POTENSIAL', 83],
    'met but one contradicts' => [['TERPENUHI', 'TERPENUHI', 'TERPENUHI', 'BERTENTANGAN'], 'PERLU_DICEK', 75],
    'nothing mentioned' => [['TIDAK_TERLIHAT', 'TIDAK_TERLIHAT'], 'PERLU_DICEK', 0],
    'contradicts and little met' => [['BERTENTANGAN', 'TIDAK_TERLIHAT', 'TERPENUHI'], 'KURANG_COCOK', 33],
]);

it('sets apart only who clearly fails a must-have', function (string $wajib, string $kelompok) {
    $lain = array_fill(0, 4, ['status' => 'TERPENUHI', 'wajib' => false]);
    expect(HrisCvAnalisa::nilai([['status' => $wajib, 'wajib' => true], ...$lain])[0])->toBe($kelompok);
})->with([
    'fails' => ['BERTENTANGAN', 'TIDAK_SYARAT'],
    'CV is silent' => ['TIDAK_TERLIHAT', 'PERLU_DICEK'],
    'partly' => ['SEBAGIAN', 'POTENSIAL'],
    'met' => ['TERPENUHI', 'POTENSIAL'],
]);

it('reads one criterion per line and falls back to the public requirements', function () {
    $low = new HrisLowongan(['kriteria' => "1. Pengalaman 2 tahun\n- Excel, Word\n\n• Ramah; Teliti\nRamah"]);
    expect(HrisCvAnalisa::kriteria($low))->toBe(['Pengalaman 2 tahun', 'Excel, Word', 'Ramah', 'Teliti']);
    expect(HrisCvAnalisa::kriteria(new HrisLowongan(['kriteria' => ' ', 'kualifikasi_publik' => '- Rapi'])))->toBe(['Rapi'])
        ->and(HrisCvAnalisa::kriteria(new HrisLowongan(['syarat_wajib' => "Lulusan IT\nTeliti", 'kriteria' => "Teliti\nExcel"])))->toBe(['Lulusan IT', 'Teliti', 'Excel'])
        ->and(HrisCvAnalisa::kriteria(new HrisLowongan))->toBe([]);
});
