<?php

declare(strict_types=1);

namespace App\Modules\Hris\Services;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Uploaded files of contracts and personal documents (F13) on the private
 * disk. The type is sniffed from the bytes (finfo), never trusted from the
 * client; stored names are random, the original name is metadata only.
 */
final class HrisBerkas
{
    /** Accepted types => stored extension. */
    public const MIME = ['application/pdf' => 'pdf', 'image/jpeg' => 'jpg', 'image/png' => 'png'];

    public const MAKS_BAIT = 10 * 1024 * 1024;

    /**
     * Validate an uploaded file and read it.
     *
     * @return array{bytes:string,mime:string,ekstensi:string,sha256:string,nama:string,ukuran:int}
     */
    public static function baca(mixed $file): array
    {
        if (! $file instanceof UploadedFile) {
            throw new HrisError('berkas_tidak_valid', 'Berkas harus dikirim sebagai file (multipart).', 422);
        }
        if (! $file->isValid()) {
            $besar = in_array($file->getError(), [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true);
            throw $besar
                ? new HrisError('berkas_terlalu_besar', 'Berkas melebihi 10 MB.', 422)
                : new HrisError('berkas_gagal_unggah', 'Berkas gagal diunggah. Coba lagi.', 422);
        }
        $ukuran = (int) $file->getSize();
        if ($ukuran > self::MAKS_BAIT) {
            throw new HrisError('berkas_terlalu_besar', 'Berkas melebihi 10 MB.', 422);
        }
        $bytes = (string) file_get_contents($file->getRealPath());
        if ($bytes === '') {
            throw new HrisError('berkas_tidak_valid', 'Berkas kosong.', 422);
        }
        $mime = (new \finfo(FILEINFO_MIME_TYPE))->buffer($bytes) ?: 'application/octet-stream';
        $ekstensi = self::MIME[$mime] ?? null;
        if ($ekstensi === null) {
            throw new HrisError('berkas_tipe_salah', 'Berkas harus PDF, JPG atau PNG.', 422);
        }
        $nama = mb_substr(trim(basename(str_replace('\\', '/', (string) $file->getClientOriginalName()))), 0, 255);
        if ($nama === '') {
            $nama = 'berkas.'.$ekstensi;
        }

        return ['bytes' => $bytes, 'mime' => $mime, 'ekstensi' => $ekstensi,
            'sha256' => hash('sha256', $bytes), 'nama' => $nama, 'ukuran' => strlen($bytes)];
    }

    /**
     * Store the bytes under a random name; returns the file name.
     *
     * @param  array{bytes:string,ekstensi:string}  $b
     */
    public static function simpan(string $folder, array $b): string
    {
        $path = strtolower((string) Str::ulid()).'.'.$b['ekstensi'];
        if (! Storage::disk('local')->put($folder.'/'.$path, $b['bytes'])) {
            throw new HrisError('berkas_gagal_simpan', 'Berkas gagal disimpan. Coba lagi.', 500);
        }

        return $path;
    }

    public static function hapus(string $folder, ?string $path): void
    {
        if ($path !== null && $path !== '') {
            Storage::disk('local')->delete($folder.'/'.basename($path));
        }
    }

    /**
     * File response data for a stored file.
     *
     * @return array{file:string,nama:string,mime:string}
     */
    public static function untukUnduh(string $folder, ?string $path, string $nama, string $mime): array
    {
        $key = $folder.'/'.basename((string) $path);
        if (! $path || ! Storage::disk('local')->exists($key)) {
            throw new HrisError('not_found', 'Berkas tidak ada.', 404);
        }

        return ['file' => Storage::disk('local')->path($key), 'nama' => $nama, 'mime' => $mime];
    }

    /**
     * Metadata block of a row with berkas_* columns, or null without a file.
     *
     * @return array{nama:string,mime:string,ukuran:int,url:string}|null
     */
    public static function meta(object $row, string $url): ?array
    {
        if (! $row->berkas_path) {
            return null;
        }

        return ['nama' => (string) $row->berkas_nama, 'mime' => (string) $row->berkas_mime,
            'ukuran' => (int) $row->berkas_ukuran, 'url' => $url];
    }
}
