<?php

declare(strict_types=1);

namespace App\Modules\Hris\Services;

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
