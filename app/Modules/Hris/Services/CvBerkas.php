<?php

declare(strict_types=1);

namespace App\Modules\Hris\Services;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\ResponseHeaderBag;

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

    public const PESAN_FORMAT = 'CV harus berupa PDF atau foto (JPG, PNG).';

    /** Kinds of file the career website accepts: extension, MIME and the `cv_jenis` HR sees. */
    private const JENIS = [
        'pdf' => ['ext' => ['pdf'], 'mime' => 'application/pdf', 'jenis' => 'PDF'],
        'jpeg' => ['ext' => ['jpg', 'jpeg'], 'mime' => 'image/jpeg', 'jenis' => 'GAMBAR'],
        'png' => ['ext' => ['png'], 'mime' => 'image/png', 'jenis' => 'GAMBAR'],
        'webp' => ['ext' => ['webp'], 'mime' => 'image/webp', 'jenis' => 'GAMBAR'],
    ];

    /** The bytes of an uploaded CV, sent as base64 or as a data URL. */
    public static function isi(string $base64): string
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

        return $bytes;
    }

    /** @return array{path:string,nama:string,teks:?string} */
    public function unggah(string $base64, string $nama): array
    {
        $bytes = self::isi($base64);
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
     * What a file is, from its first bytes only (never its name or the MIME the
     * browser claims): pdf, jpeg, png, webp, or null for anything else.
     */
    public static function jenisDariKepala(string $kepala): ?string
    {
        return match (true) {
            str_starts_with($kepala, '%PDF') => 'pdf',
            str_starts_with($kepala, "\xFF\xD8\xFF") => 'jpeg',
            str_starts_with($kepala, "\x89PNG") => 'png',
            strlen($kepala) >= 12 && str_starts_with($kepala, 'RIFF') && substr($kepala, 8, 4) === 'WEBP' => 'webp',
            default => null,
        };
    }

    /** @return string|null `pdf|jpeg|png|webp` of a stored file, null when unknown or missing (e.g. a DOCX from HR) */
    private function jenisTersimpan(string $path): ?string
    {
        if (! $this->milikCv($path) || ! Storage::disk('local')->exists($path)) {
            return null;
        }
        $kepala = (string) @file_get_contents(Storage::disk('local')->path($path), false, null, 0, 12);

        return self::jenisDariKepala($kepala);
    }

    /** `PDF` | `GAMBAR` | null, the `cv_jenis` of a Lamaran. */
    public function jenisBerkas(?string $path): ?string
    {
        $j = $path === null ? null : $this->jenisTersimpan($path);

        return $j === null ? null : self::JENIS[$j]['jenis'];
    }

    /**
     * Public career upload check (multipart): PDF, JPEG, PNG or WEBP by content, up to 5 MB.
     *
     * @return string|null the message for the candidate, or null when the file is acceptable
     */
    public static function periksa(UploadedFile $f): ?string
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
        $kepala = $ukuran > 0 && $path !== '' ? (string) @file_get_contents($path, false, null, 0, 12) : '';

        return self::jenisDariKepala($kepala) !== null ? null : self::PESAN_FORMAT;
    }

    /**
     * Store a file that periksa() accepted. Only a PDF is read for text, and
     * that is best effort: a failure (or an image-only PDF) leaves `teks` null
     * and never rejects the CV. A photo is stored as is with `teks` null.
     *
     * @return array{path:string,nama:string,teks:?string,sha256:string}
     */
    public function simpan(UploadedFile $f): array
    {
        $bytes = (string) file_get_contents((string) $f->getRealPath());
        $jenis = self::jenisDariKepala(substr($bytes, 0, 12)) ?? 'pdf';
        $nama = trim((string) preg_replace('/[^\pL\pN._ -]+/u', '', basename((string) $f->getClientOriginalName())));
        $nama = mb_substr($nama, 0, 150);
        // The saved name always ends in an extension that matches the real content.
        if (! in_array(strtolower((string) pathinfo($nama, PATHINFO_EXTENSION)), self::JENIS[$jenis]['ext'], true)) {
            $dasar = trim((string) pathinfo($nama, PATHINFO_FILENAME));
            $nama = ($dasar === '' ? 'cv' : $dasar).'.'.self::JENIS[$jenis]['ext'][0];
        }
        $teks = '';
        if ($jenis === 'pdf') {
            try {
                $teks = EkstraksiCv::dariPdf($bytes)['teks'];
            } catch (\Throwable) {
                $teks = '';
            }
        }
        $path = self::FOLDER.strtolower((string) Str::ulid()).'.bin';
        Storage::disk('local')->put($path, $bytes);

        return ['path' => $path, 'nama' => $nama, 'teks' => $teks !== '' ? $teks : null, 'sha256' => hash('sha256', $bytes)];
    }

    /** Text of a stored PDF or DOCX read again; null when the file is missing, is another kind, or has no readable text. */
    public function bacaUlang(string $path): ?string
    {
        if (! $this->milikCv($path) || ! Storage::disk('local')->exists($path)) {
            return null;
        }
        $bytes = (string) Storage::disk('local')->get($path);
        try {
            $teks = match (true) {
                str_starts_with($bytes, '%PDF-') => EkstraksiCv::dariPdf($bytes)['teks'],
                str_starts_with($bytes, "PK\x03\x04") => EkstraksiCv::dariDocx($bytes)['teks'],
                default => '',
            };
        } catch (HrisError) {
            $teks = '';
        }

        return $teks !== '' ? $teks : null;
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

    /**
     * PDF and photos go out inline with their real Content-Type; anything else
     * (a DOCX or TXT HR uploaded) stays a download.
     */
    public function unduh(string $path, string $nama): BinaryFileResponse
    {
        if (! $this->milikCv($path) || ! Storage::disk('local')->exists($path)) {
            throw new HrisError('not_found', 'Berkas CV tidak ditemukan.', 404);
        }

        $jenis = $this->jenisTersimpan($path);
        if ($jenis === null) {
            $response = response()->download(Storage::disk('local')->path($path), basename($nama));
        } else {
            $response = response()->file(Storage::disk('local')->path($path), ['Content-Type' => self::JENIS[$jenis]['mime']]);
            $fallback = (string) preg_replace('~[^\x20-\x7E]|[%"\\\\/]~', '_', basename($nama));
            $response->setContentDisposition(ResponseHeaderBag::DISPOSITION_INLINE, basename($nama), $fallback !== '' ? $fallback : 'cv');
            $response->headers->set('X-Content-Type-Options', 'nosniff');
        }
        $response->setPrivate();
        $response->headers->set('Cache-Control', 'no-store, private');

        return $response;
    }

    private function milikCv(string $path): bool
    {
        return str_starts_with($path, self::FOLDER) && ! str_contains($path, '..');
    }
}
