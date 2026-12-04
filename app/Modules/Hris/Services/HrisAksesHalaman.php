<?php

declare(strict_types=1);

namespace App\Modules\Hris\Services;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;

/**
 * Which HRIS pages a person has been closed out of (owner, Dec 2026: Kelola
 * Akses per page). Only closures are kept, so everyone not listed sees every
 * page their role already allows. A closure hides a page in the HRIS app; it
 * never widens or narrows what the endpoints themselves authorise.
 *
 * No table: like PinWajibGanti, one JSON file
 * (storage/app/private/hris/akses-halaman.json) of userId => [path…]. A
 * Pekerja Harian login is listed under its `dw:<dwId>` principal id.
 */
class HrisAksesHalaman
{
    private const BERKAS = 'hris/akses-halaman.json';

    /** An app path such as `/kelola/payroll/run`; never a query or a full URL. */
    public const POLA_HALAMAN = '#^/[a-z0-9\-]+(/[a-z0-9\-]+){0,4}$|^/kelola$#';

    /** @return array<string, array<int, string>> userId => closed paths */
    public function semua(): array
    {
        $disk = Storage::disk('local');
        $d = $disk->exists(self::BERKAS) ? json_decode((string) $disk->get(self::BERKAS), true) : null;

        return is_array($d) ? $d : [];
    }

    /** @return array<int, string> */
    public function ditutup(string $userId): array
    {
        return array_values($this->semua()[trim($userId)] ?? []);
    }

    /**
     * Opens or closes one page for one person, under a lock so two saves at
     * once cannot drop each other.
     *
     * @return array<int, string> the pages now closed for that person
     */
    public function atur(string $userId, string $halaman, bool $boleh): array
    {
        $userId = trim($userId);

        return Cache::lock('hris-akses-halaman', 10)->block(5, function () use ($userId, $halaman, $boleh) {
            $semua = $this->semua();
            $ditutup = array_values(array_diff($semua[$userId] ?? [], [$halaman]));
            if (! $boleh) {
                $ditutup[] = $halaman;
                sort($ditutup);
            }
            if ($ditutup === []) {
                unset($semua[$userId]);
            } else {
                $semua[$userId] = $ditutup;
            }
            Storage::disk('local')->put(self::BERKAS, (string) json_encode((object) $semua));

            return $ditutup;
        });
    }
}
