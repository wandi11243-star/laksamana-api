<?php

declare(strict_types=1);

namespace App\Modules\Hris\Services;

use Illuminate\Support\Facades\Storage;

/**
 * The photo a correction is filed with. The file is named after the request
 * id, so it needs no column of its own.
 */
final class KoreksiFoto
{
    /** The decoded JPEG, or null when nothing was sent and none is required. */
    public static function baca(mixed $foto): ?string
    {
        $foto = is_string($foto) ? trim($foto) : '';
        if ($foto === '') {
            if (config('hris.koreksi_wajib_foto', true)) {
                throw new HrisError('foto_wajib', 'Lampirkan foto sebagai bukti absen.', 422);
            }

            return null;
        }
        $bytes = base64_decode((string) preg_replace('/^data:[^,]*,/', '', $foto), true);
        if ($bytes === false || strlen($bytes) > 5 * 1024 * 1024 || ! str_starts_with($bytes, "\xFF\xD8\xFF")) {
            throw new HrisError('validation_failed', 'Foto tidak valid (JPEG, maks 5 MB).', 422);
        }

        return $bytes;
    }

    public static function simpan(string $id, ?string $bytes): void
    {
        if ($bytes !== null) {
            Storage::disk('local')->put(self::kunci($id), $bytes);
        }
    }

    public static function ada(string $id): bool
    {
        return Storage::disk('local')->exists(self::kunci($id));
    }

    public static function path(string $id): ?string
    {
        return self::ada($id) ? Storage::disk('local')->path(self::kunci($id)) : null;
    }

    private static function kunci(string $id): string
    {
        return 'hris-koreksi/'.preg_replace('/[^A-Za-z0-9]+/', '', $id).'.jpg';
    }
}
