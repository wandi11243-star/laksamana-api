<?php

use App\Modules\Hris\Models\HrisDivisi;
use App\Modules\Hris\Models\HrisLowongan;
use App\Modules\Hris\Models\HrisPermintaanTenaga;
use App\Modules\Hris\Services\HrisKarirService;
use App\Modules\Hris\Services\HrisRekrutmenService;
use App\Modules\Hris\Services\PunchRules;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Str;

/*
 * Shared fixtures for the career website tests (recruitment phase 4).
 * Not a test file: KarirWebsiteTest and KarirUndanganTest require it.
 */

function karirDivisi(string $kode = 'bar', array $over = []): HrisDivisi
{
    return HrisDivisi::query()->firstOrCreate(['kode' => $kode], $over + ['nama' => ucfirst($kode), 'jenis' => 'shift', 'urutan' => 10, 'aktif' => true]);
}

/** A published (BUKA) Lowongan with every secret field filled, so a leak cannot hide behind an empty value. */
function karirLowongan(array $over = []): HrisLowongan
{
    $posisi = $over['posisi'] ?? 'Barista';
    $p = HrisPermintaanTenaga::query()->create(['divisi' => $over['divisi'] ?? 'bar', 'posisi' => $posisi, 'jumlah' => 2,
        'status' => 'DISETUJUI', 'pemohon_id' => 'u-arif']);

    return HrisLowongan::query()->create($over + ['permintaan_id' => $p->id, 'divisi' => 'bar', 'posisi' => $posisi,
        'jenis_kerja' => 'KARYAWAN', 'jumlah' => 2, 'biaya_per_orang' => 3500000, 'kriteria' => 'RAHASIA-KRITERIA',
        'deskripsi' => 'RAHASIA-DESKRIPSI', 'status' => 'BUKA', 'terbit_at' => now(), 'slug' => Str::slug($posisi),
        'kode_link' => 'abcd2345', 'tampil' => 'WEBSITE', 'tentang_peran' => 'Meracik kopi.', 'tanggung_jawab' => "- Menyeduh\n- Bersih-bersih",
        'kualifikasi_publik' => '- Rapi', 'waktu_kerja' => ['PAGI', 'SORE'], 'usia_min' => 18]);
}

function karirPdf(string $teks = 'Barista berpengalaman'): string
{
    $stream = "BT /F1 12 Tf 50 750 Td\n(".$teks.") Tj\nET";

    return "%PDF-1.4\n1 0 obj\n<< /Length ".strlen($stream)." >>\nstream\n".$stream."endstream\nendobj\ntrailer\n<<>>\n";
}

function karirIsian(HrisLowongan $low, array $over = []): array
{
    return $over + [
        'slug' => $low->slug, 'nama' => 'Rina Pratiwi', 'hp' => '0812 7788 1020', 'domisili' => 'Payung Sekaki',
        'pengalaman_lama' => 'SATU_TIGA', 'pengalaman' => 'Dua tahun jadi barista.', 'kesiapan' => 'SEMINGGU',
        'ketersediaan_slot' => ['SEN_MALAM', 'SEN_PAGI'], 'ketersediaan' => 'Senin sampai Jumat malam',
        'setuju_rekrutmen' => '1', 'setuju_simpan' => '1', 'versi_persetujuan' => app(HrisKarirService::class)->persetujuan()['versi'],
        'kunci' => Str::random(24), 'situs' => '', 'mulai_ms' => PunchRules::ms() - 20000,
    ];
}

function karirKirim(array $data, string $uri = '/api/v1/karir/lamaran')
{
    return test()->post($uri, $data, ['Accept' => 'application/json']);
}

function karirCv(?string $isi = null, string $nama = 'cv.pdf'): UploadedFile
{
    return UploadedFile::fake()->createWithContent($nama, $isi ?? karirPdf());
}

function karirRekrutmen(): HrisRekrutmenService
{
    return app(HrisRekrutmenService::class);
}

/** A tiny file whose first bytes make it a JPEG, PNG or WEBP (the career upload checks content, not decoding). */
function karirFoto(string $jenis = 'jpeg', ?string $nama = null): UploadedFile
{
    $kepala = ['jpeg' => "\xFF\xD8\xFF\xE0\x00\x10JFIF", 'png' => "\x89PNG\r\n\x1a\n", 'webp' => "RIFF\x24\x00\x00\x00WEBPVP8 "][$jenis];

    return UploadedFile::fake()->createWithContent($nama ?? 'foto.'.($jenis === 'jpeg' ? 'jpg' : $jenis), $kepala.str_repeat('x', 200));
}
