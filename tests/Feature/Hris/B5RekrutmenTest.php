<?php

use App\Auth\AccountRepository;
use App\Auth\OfficeAccess;
use App\Modules\Hris\Services\EkstraksiCv;
use App\Modules\Hris\Services\HrisError;
use App\Modules\Hris\Services\RedaksiPii;

require_once __DIR__.'/helpers.php';

/*
 * Recruitment (B5): requests from heads, pure-PHP CV extraction and PII
 * redaction. Kandidat and Lamaran are covered by RekrutmenFase2Test.
 * One HTTP identity per test.
 */

function hrisPdf(array $texts, bool $flate = false): string
{
    $content = "BT /F1 12 Tf 50 750 Td\n";
    foreach ($texts as $t) {
        $content .= '('.str_replace(['\\', '(', ')'], ['\\\\', '\\(', '\\)'], $t).") Tj\n";
    }
    $content .= 'ET';
    $stream = $flate ? gzdeflate($content) : $content;
    $filter = $flate ? "/Filter /FlateDecode\n" : '';
    $pdf = "%PDF-1.4\n1 0 obj\n<< /Length ".strlen($stream)." {$filter}>>\nstream\n".$stream."endstream\nendobj\ntrailer\n<<>>\n";

    return $pdf;
}

function hrisDocx(array $texts): string
{
    $runs = '';
    foreach ($texts as $t) {
        $runs .= '<w:p><w:r><w:t>'.htmlspecialchars($t, ENT_XML1).'</w:t></w:r></w:p>';
    }
    $xml = '<?xml version="1.0"?><w:document xmlns:w="http://x"><w:body>'.$runs.'</w:body></w:document>';
    $tmp = tempnam(sys_get_temp_dir(), 'cvtest');
    $zip = new ZipArchive;
    $zip->open($tmp, ZipArchive::OVERWRITE);
    $zip->addFromString('word/document.xml', $xml);
    $zip->close();
    $bytes = file_get_contents($tmp);
    @unlink($tmp);

    return $bytes;
}

function hrisCvBase64(): string
{
    return base64_encode("Nama: Budi\nNIK 3201010101900001\nHP 0812-3456-7890\nbudi@example.com\nJl. Mawar No. 10 Bandung\nPengalaman: kasir 2 tahun.");
}

function hrisSuperadmin(string $uid): void
{
    app(AccountRepository::class)->grantAdmin($uid, '*');
    app(OfficeAccess::class)->forgetUser($uid);
}

it('extracts text from PDF, flate PDF and DOCX in pure PHP', function () {
    $r = EkstraksiCv::dariBerkas('cv.pdf', hrisPdf(['Halo Budi', 'Kasir']));
    expect($r['teks'])->toContain('Halo Budi')->toContain('Kasir');

    $r = EkstraksiCv::dariBerkas('cv.pdf', hrisPdf(['Teks Flate'], true));
    expect($r['teks'])->toContain('Teks Flate');

    $r = EkstraksiCv::dariBerkas('cv.docx', hrisDocx(['Baris satu', 'Baris dua']));
    expect($r['teks'])->toContain('Baris satu')->toContain('Baris dua');

    try {
        EkstraksiCv::dariBerkas('cv.png', 'bytes');
        expect(false)->toBeTrue('expected 422');
    } catch (HrisError $e) {
        expect($e->status)->toBe(422);
    }
    $scan = EkstraksiCv::dariBerkas('cv.pdf', "%PDF-1.4\n1 0 obj\n<< /Length 5 >>\nstream\nabcde\nendstream\nendobj\ntrailer\n<<>>\n");
    expect($scan['teks'])->toBe('')->and($scan['catatan'])->toContain('pindaian');
});

it('redacts NIK, phones, emails and addresses server-side', function () {
    $r = RedaksiPii::redact('NIK 3201010101900001, HP 0812-3456-7890 atau +62 812 3456 7890, budi@example.com, Jl. Mawar No. 10 Bandung.');
    expect($r['teks'])->toContain('[NIK]')->toContain('[TELEPON]')->toContain('[EMAIL]')->toContain('[ALAMAT]');
    expect($r['teks'])->not->toContain('3201010101900001')->not->toContain('budi@example.com');
    expect($r['temuan'])->toMatchArray(['nik' => 1, 'email' => 1, 'alamat' => 1]);
    expect($r['temuan']['telepon'])->toBeGreaterThanOrEqual(1);
});

it('files manpower requests as head, never as crew', function () {
    $t = hrisToken('u-arif');
    $r = test()->postJson('/api/v1/hris/permintaan',
        ['divisi' => 'bar', 'posisi' => 'Bartender', 'jumlah' => 2, 'jenis' => 'TAMBAHAN',
            'alasan' => 'Outlet baru', 'kualifikasi' => 'Pengalaman 1 tahun', 'dibutuhkan_tgl' => '2026-11-01'],
        ['Authorization' => 'Bearer '.$t])
        ->assertCreated()->json('data');
    expect($r)->toMatchArray(['divisi' => 'bar', 'status' => 'MENUNGGU_HR', 'pemohon_id' => 'u-arif',
        'dibutuhkan_tgl' => '2026-11-01']);
});

it('refuses crew requests', function () {
    $t = hrisToken('u-dwipa');
    test()->postJson('/api/v1/hris/permintaan', ['divisi' => 'bar', 'posisi' => 'X'],
        ['Authorization' => 'Bearer '.$t])->assertStatus(403);
});
