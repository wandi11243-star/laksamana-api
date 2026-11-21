<?php

declare(strict_types=1);

namespace App\Modules\Hris\Services;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * Private CV files of a Lamaran on the local disk under hris-cv/. Text is
 * extracted in pure PHP (EkstraksiCv) for the later AI phase; photos of a CV
 * are stored without text. Every Lamaran owns its own copy of the file, so
 * deleting one never breaks another.
 */
final class CvBerkas
{
    private const FOLDER = 'hris-cv/';

    private const GAMBAR = ['jpg', 'jpeg', 'png'];

    /** Largest CV a candidate may upload on the public career website. */
    public const MAKS_PUBLIK = 5 * 1024 * 1024;

    public const PESAN_UKURAN = 'Ukuran CV maksimal 5 MB. Simpan ulang dari Canva atau aplikasi lain dengan ukuran lebih kecil.';

    public const PESAN_BUKAN_PDF = 'CV harus berupa PDF.';

    /** @return array{path:string,nama:string,teks:?string} */
    public function unggah(string $base64, string $nama): array
    {
        $b64 = trim($base64);
        if (str_starts_with($b64, 'data:')) {
            $pos = strpos($b64, ',');
            $b64 = $pos === false ? '' : substr($b64, $pos + 1);
        }
        $bytes = base64_decode($b64, true);
        if ($bytes === false || $bytes === '') {
            throw new HrisError('validation_failed', 'Berkas CV tidak bisa dibaca. Pilih ulang berkasnya.', 422);
        }
        if (strlen($bytes) > EkstraksiCv::MAKS_BAIT) {
            throw new HrisError('validation_failed', 'Berkas CV melebihi 10 MB.', 422);
        }
        $nama = mb_substr(trim($nama) !== '' ? trim($nama) : 'cv', 0, 180);
        $ext = strtolower((string) pathinfo($nama, PATHINFO_EXTENSION));
        $teks = null;
        if (in_array($ext, self::GAMBAR, true)) {
            if (@getimagesizefromstring($bytes) === false) {
                throw new HrisError('validation_failed', 'Foto CV tidak bisa dibaca.', 422);
            }
        } else {
            // Refuses anything that is not PDF, DOCX or TXT.
            $hasil = EkstraksiCv::dariBerkas($nama, $bytes);
            $teks = $hasil['teks'] !== '' ? $hasil['teks'] : null;
        }
        $path = self::FOLDER.strtolower((string) Str::ulid()).'.bin';
        Storage::disk('local')->put($path, $bytes);

        return ['path' => $path, 'nama' => $nama, 'teks' => $teks];
    }

    /**
     * Public career upload check (multipart, PDF only). The type comes from the
     * file's first bytes, never from its name or the browser's MIME claim.
     *
     * @return string|null the message for the candidate, or null when the file is acceptable
     */
    public static function periksaPdf(UploadedFile $f): ?string
    {
        if (! $f->isValid()) {
            return in_array($f->getError(), [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true)
                ? self::PESAN_UKURAN : 'CV gagal diunggah. Coba pilih ulang berkasnya.';
        }
        $ukuran = (int) $f->getSize();
        if ($ukuran > self::MAKS_PUBLIK) {
            return self::PESAN_UKURAN;
        }
        $path = (string) $f->getRealPath();
        $kepala = $ukuran > 0 && $path !== '' ? (string) @file_get_contents($path, false, null, 0, 5) : '';

        return $kepala === '%PDF-' ? null : self::PESAN_BUKAN_PDF;
    }

    /**
     * Store a PDF that periksaPdf() accepted. Text extraction is best effort:
     * a failure (or an image-only PDF) leaves `teks` null and never rejects the CV.
     *
     * @return array{path:string,nama:string,teks:?string,sha256:string}
     */
    public function simpanPdf(UploadedFile $f): array
    {
        $bytes = (string) file_get_contents((string) $f->getRealPath());
        $nama = trim((string) preg_replace('/[^\pL\pN._ -]+/u', '', basename((string) $f->getClientOriginalName())));
        $nama = mb_substr($nama, 0, 150);
        if (! str_ends_with(strtolower($nama), '.pdf')) {
            $nama = ($nama === '' ? 'cv' : $nama).'.pdf';
        }
        try {
            $teks = EkstraksiCv::dariPdf($bytes)['teks'];
        } catch (\Throwable) {
            $teks = '';
        }
        $path = self::FOLDER.strtolower((string) Str::ulid()).'.bin';
        Storage::disk('local')->put($path, $bytes);

        return ['path' => $path, 'nama' => $nama, 'teks' => $teks !== '' ? $teks : null, 'sha256' => hash('sha256', $bytes)];
    }

    public function salin(string $path): ?string
    {
        if (! $this->milikCv($path) || ! Storage::disk('local')->exists($path)) {
            return null;
        }
        $salinan = self::FOLDER.strtolower((string) Str::ulid()).'.bin';
        Storage::disk('local')->copy($path, $salinan);

        return $salinan;
    }

    public function hapus(?string $path): void
    {
        if ($path !== null && $this->milikCv($path)) {
            Storage::disk('local')->delete($path);
        }
    }

    public function unduh(string $path, string $nama): BinaryFileResponse
    {
        if (! $this->milikCv($path) || ! Storage::disk('local')->exists($path)) {
            throw new HrisError('not_found', 'Berkas CV tidak ditemukan.', 404);
        }

        $response = response()->download(
            Storage::disk('local')->path($path),
            basename($nama),
        );
        $response->setPrivate();
        $response->headers->set('Cache-Control', 'no-store, private');

        return $response;
    }

    private function milikCv(string $path): bool
    {
        return str_starts_with($path, self::FOLDER) && ! str_contains($path, '..');
    }
}
