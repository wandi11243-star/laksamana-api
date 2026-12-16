<?php

declare(strict_types=1);

namespace App\Modules\Hris\Services;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;

/**
 * People a superadmin allowed to change attendance (Kelola Akses), on top of
 * HR/HRD: manual DW attendance, dadakan and correction decisions, DW presence.
 * A grant only adds; it never takes a right away, and nobody decides their own.
 *
 * No table: one JSON file (storage/app/private/hris/izin-ubah-absen.json)
 * holding a list of user ids, like HrisAksesHalaman.
 */
class HrisIzinAbsen
{
    private const BERKAS = 'hris/izin-ubah-absen.json';

    /** @return array<int,string> */
    public function semua(): array
    {
        $disk = Storage::disk('local');
        $d = $disk->exists(self::BERKAS) ? json_decode((string) $disk->get(self::BERKAS), true) : null;

        return is_array($d) ? array_values(array_map('strval', $d)) : [];
    }

    public function punya(mixed $userId): bool
    {
        $id = is_scalar($userId) ? trim((string) $userId) : '';

        return $id !== '' && in_array($id, $this->semua(), true);
    }

    /** @return array<int,string> the ids that hold the grant after the change */
    public function atur(string $userId, bool $boleh): array
    {
        $userId = trim($userId);

        return Cache::lock('hris-izin-ubah-absen', 10)->block(5, function () use ($userId, $boleh) {
            $semua = array_values(array_diff($this->semua(), [$userId]));
            if ($boleh) {
                $semua[] = $userId;
                sort($semua);
            }
            Storage::disk('local')->put(self::BERKAS, (string) json_encode($semua));

            return $semua;
        });
    }
}
