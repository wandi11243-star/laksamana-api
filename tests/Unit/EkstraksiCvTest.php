<?php

declare(strict_types=1);

use App\Modules\Hris\Services\EkstraksiCv;
use App\Modules\Hris\Services\HrisCvPemindai;
use App\Modules\Hris\Services\HrisError;

require_once __DIR__.'/../Fixtures/hris/cv_pdf.php';

function cvFixture(string $nama): string
{
    return (string) file_get_contents(__DIR__.'/../Fixtures/hris/'.$nama);
}

it('reads a PDF saved by Word', function () {
    $teks = EkstraksiCv::dariBerkas('cv.pdf', cvFixture('cv-word.pdf'))['teks'];

    expect(HrisCvPemindai::kontak($teks))->toBe(['nama' => 'Siti Aminah', 'hp' => '+6281311112222',
        'email' => 'siti@example.com', 'domisili' => 'Bandung'])
        ->and(HrisCvPemindai::profil($teks))->toBe(['pendidikan' => 'SMA/SMK', 'pengalaman_tahun' => 3]);
});

it('reads a PDF printed from a browser', function () {
    $teks = EkstraksiCv::dariBerkas('cv.pdf', cvFixture('cv-chrome.pdf'))['teks'];

    expect($teks)->toContain("Budi Santoso\n")->toContain('Barista, Kedai Contoh 2021 - 2024')
        ->and(HrisCvPemindai::kontak($teks)['hp'])->toBe('+6281234567890');
});

it('reads standard compressed text', function () {
    $r = EkstraksiCv::dariPdf(cvPdf('BT /F1 12 Tf 50 700 Td (Halo Budi) Tj 0 -20 Td (Kasir) Tj ET'));

    expect($r)->toBe(['teks' => "Halo Budi\nKasir", 'catatan' => '']);
});

it('says why a PDF has no text', function (string $pdf, string $catatan) {
    $r = EkstraksiCv::dariPdf($pdf);

    expect($r['teks'])->toBe('')->and($r['catatan'])->toContain($catatan);
})->with([
    'scan' => fn () => [cvPdf('q 1 0 0 1 0 0 cm Q'), 'pindaian'],
    'damaged' => fn () => [substr(cvPdf('BT (x) Tj ET'), 0, 200), 'pindaian'],
    'locked' => fn () => [cvPdf('BT (x) Tj ET', [6 => '<< /Filter /Standard /V 1 /R 2 /O (a) /U (b) /P -4 >>'], '/Encrypt 6 0 R'), 'terkunci'],
]);

it('reads a Word file line by line: header, table, line break and text box', function () {
    $teks = EkstraksiCv::dariBerkas('cv.docx', cvFixture('cv-word.docx'))['teks'];

    expect($teks)->toBe("Siti Aminah\n\nCURRICULUM VITAE\nHP\n:\n0813-1111-2222\nEmail\n:\nsiti@example.com\nAlamat\n:\nBandung\n"
        ."PENGALAMAN KERJA\nBarista, Kedai Contoh 2021 - 2024\nMelayani tamu & kasir\nPENDIDIKAN\nSMK Pariwisata Contoh\nKEAHLIAN\nLatte art")
        ->and(HrisCvPemindai::kontak($teks))->toBe(['nama' => 'Siti Aminah', 'hp' => '+6281311112222',
            'email' => 'siti@example.com', 'domisili' => 'Bandung'])
        ->and(HrisCvPemindai::profil($teks))->toBe(['pendidikan' => 'SMA/SMK', 'pengalaman_tahun' => 3]);
});

it('returns no text for a Word file it cannot trust', function (string $xml) {
    expect(EkstraksiCv::dariDocx(cvDocx($xml)))->toBe(['teks' => '', 'catatan' => 'DOCX tanpa teks terbaca.']);
})->with([
    'cut off' => '<w:document xmlns:w="http://x"><w:p><w:r><w:t>Halo Budi</w:t></w:r></w:p>',
    'with a DTD' => '<!DOCTYPE a [<!ENTITY b "Halo">]><w:document xmlns:w="http://x"><w:p><w:r><w:t>&b;</w:t></w:r></w:p></w:document>',
    'unpacking past the limit' => fn () => '<w:document xmlns:w="http://x">'.str_repeat('<w:p><w:r><w:t>Halo</w:t></w:r></w:p>', 250000).'</w:document>',
]);

it('refuses a file that is not a Word file', function () {
    EkstraksiCv::dariDocx('bukan docx');
})->throws(HrisError::class);

it('finds the phone number when the next line starts with a digit', function () {
    expect(HrisCvPemindai::kontak("0813-1111-2222\n2021 - 2024 Barista")['hp'])->toBe('+6281311112222');
});

it('refuses a file that is not a PDF', function () {
    EkstraksiCv::dariPdf('bukan pdf');
})->throws(HrisError::class);

it('stops on a small PDF that unpacks into gigabytes instead of running out of memory', function () {
    $bom = cvAliran(str_repeat('A ', 1024 * 1024));
    $pdf = cvPdf('BT /F1 12 Tf (Halo) Tj ET', array_fill(6, 600, $bom));
    memory_reset_peak_usage();
    $awal = memory_get_usage();
    $r = EkstraksiCv::dariPdf($pdf);

    expect(strlen($pdf))->toBeLessThan(5 * 1024 * 1024)
        ->and($r['teks'])->toBe('')
        ->and(memory_get_peak_usage() - $awal)->toBeLessThan(128 * 1024 * 1024);
});
