<?php

namespace App\Modules\Account\Services;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;

/**
 * "Ganti PIN saat login pertama" (owner, Nov 2026). Accounts whose PIN was set
 * by someone else — a new account, a PIN reset by an admin — must choose their
 * own PIN before using the Office. The legacy `users` table gets no new column
 * (CLAUDE.md §0), so the list of account ids lives in one JSON file
 * (storage/app/private/account/pin-wajib-ganti.json). Login and GET /me report
 * `harusGantiPin`; PUT /me/pin clears it. Existing accounts are not listed, so
 * nobody already working is interrupted.
 */
class PinWajibGanti
{
    private const BERKAS = 'account/pin-wajib-ganti.json';

    public function harus(string $id): bool
    {
        return isset($this->baca()[$id]);
    }

    public function tandai(string $id): void
    {
        $id = trim($id);
        if ($id === '') {
            return;
        }
        $this->ubah(fn (array $d) => $d + [$id => now()->toIso8601String()]);
    }

    public function hapus(string $id): void
    {
        $this->ubah(function (array $d) use ($id) {
            unset($d[$id]);

            return $d;
        });
    }

    /** @return array<string, string> id => when it was marked */
    private function baca(): array
    {
        $disk = Storage::disk('local');
        $d = $disk->exists(self::BERKAS) ? json_decode((string) $disk->get(self::BERKAS), true) : null;

        return is_array($d) ? $d : [];
    }

    /** Read-modify-write under a lock, so two saves at once cannot drop an id. */
    private function ubah(callable $fn): void
    {
        Cache::lock('pin-wajib-ganti', 10)->block(5, function () use ($fn) {
            Storage::disk('local')->put(self::BERKAS, (string) json_encode($fn($this->baca())));
        });
    }
}
