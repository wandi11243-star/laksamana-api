<?php

use App\Modules\Hris\Models\HrisLamaran;
use Illuminate\Support\Facades\Storage;

require_once __DIR__.'/helpers.php';
require_once __DIR__.'/karir_helpers.php';

/*
 * hris:baca-ulang-cv: PDF and Word CVs stored while the readers fell short.
 */

beforeEach(function () {
    Storage::fake('local');
    karirDivisi('bar');
});

function lamaranCv(string $slug, ?string $isi, ?string $teks): HrisLamaran
{
    $low = karirLowongan(['posisi' => ucfirst($slug), 'slug' => $slug]);
    karirKirim(karirIsian($low) + ['cv' => karirCv(karirPdf('awal'))])->assertCreated();
    $l = HrisLamaran::query()->where('lowongan_id', $low->id)->firstOrFail();
    $isi === null ? Storage::disk('local')->delete($l->cv_path) : Storage::disk('local')->put($l->cv_path, $isi);
    HrisLamaran::query()->toBase()->where('id', $l->id)->update(['teks_cv' => $teks]);

    return $l->fresh();
}

it('replaces the glued text of a stored Word CV', function () {
    $l = lamaranCv('barista', (string) file_get_contents(__DIR__.'/../../Fixtures/hris/cv-word.docx'), 'Siti AminahHP: 0813');
    $rusak = lamaranCv('kasir', "PK\x03\x04 rusak", 'teks lama');

    test()->artisan('hris:baca-ulang-cv', ['--jalankan' => true])->expectsOutputToContain('2 CV diperiksa, 1 diperbarui')->assertSuccessful();
    expect($l->fresh()->teks_cv)->toStartWith("Siti Aminah\n")->and($rusak->fresh()->teks_cv)->toBe('teks lama');
});

it('fills the text of stored PDF CVs only with --jalankan, and leaves the rest alone', function () {
    $kosong = lamaranCv('barista', karirPdf('Pengalaman barista 3 tahun'), null);
    $pindaian = lamaranCv('kasir', cvPdf('q Q'), null);
    $foto = lamaranCv('runner', "\xFF\xD8\xFF\xE0 foto", null);
    $hilang = lamaranCv('koki', null, null);
    $lama = lamaranCv('steward', cvPdf('q Q'), 'teks lama');

    test()->artisan('hris:baca-ulang-cv')->expectsOutputToContain('5 CV diperiksa, 1 akan diperbarui, 3 tetap tanpa teks')->assertSuccessful();
    expect($kosong->fresh()->teks_cv)->toBeNull();

    test()->artisan('hris:baca-ulang-cv', ['--jalankan' => true])->expectsOutputToContain('1 diperbarui')->assertSuccessful();
    $baru = $kosong->fresh();
    expect($baru->teks_cv)->toBe('Pengalaman barista 3 tahun')->and($baru->version)->toBe($kosong->version)
        ->and($baru->updated_at->equalTo($kosong->updated_at))->toBeTrue();
    foreach ([$pindaian, $foto, $hilang] as $l) {
        expect($l->fresh()->teks_cv)->toBeNull();
    }
    expect($lama->fresh()->teks_cv)->toBe('teks lama');

    test()->artisan('hris:baca-ulang-cv', ['--jalankan' => true])->expectsOutputToContain(' 0 diperbarui')->assertSuccessful();
});
