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
 * nobody already working is interrupted — except accounts on a WEAK PIN
 * (owner, Des 2026): the default 1111, one digit repeated, or a well-known
 * sequence. They must change it too, listed or not, and no weak PIN is ever
 * accepted as a new PIN.
 *
 * Since 2026-12 (LM-SEC-006) the server enforces it: WajibGantiPin lets such a
 * login reach only /me, PUT /me/pin and logout, and `account:kunci-pin-lemah`
 * locks an account still on a weak PIN 7 days after it was asked to change.
 */
class PinWajibGanti
{
    private const BERKAS = 'account/pin-wajib-ganti.json';

    /** The PIN every new or reset account used to start with (AccountRepository, AccountService). */
    public const PIN_BAWAAN = '1111';

    /** Days an account may keep a weak PIN before `account:kunci-pin-lemah` locks it. */
    public const TENGGAT_HARI = 7;

    /** Sequences people pick that are not one digit repeated (those are caught by the pattern). */
    private const UMUM = ['1212', '121212', '1122', '112233', '2580', '1004', '2468', '1357', '1010', '2020',
        '123123', '1313', '6969', '696969', '7777777', '0852', '1478', '3690'];

    public static function pinBawaan(?string $pin): bool
    {
        return $pin !== null && trim($pin) === self::PIN_BAWAAN;
    }

    /**
     * Weak = easy to guess: empty, the default 1111, one digit repeated (0000, 999999),
     * a straight run up or down (1234, 456789, 9876, 3210) or a well-known pattern.
     */
    public static function lemah(?string $pin): bool
    {
        $p = trim((string) $pin);
        if ($p === '' || self::pinBawaan($p) || preg_match('/^(\d)\1+$/', $p) || in_array($p, self::UMUM, true)) {
            return true;
        }
        if (! ctype_digit($p) || strlen($p) < 4) {
            return false;
        }
        $naik = $turun = true;
        for ($i = 1, $n = strlen($p); $i < $n; $i++) {
            $d = (int) $p[$i] - (int) $p[$i - 1];
            $naik = $naik && $d === 1;
            $turun = $turun && $d === -1;
        }

        return $naik || $turun;
    }

    /** Listed, or on a weak PIN (pass the account's current PIN). */
    public function harus(string $id, ?string $pin = null): bool
    {
        return ($pin !== null && self::lemah($pin)) || isset($this->baca()[$id]);
    }

    /** When the account was asked to change its PIN (ISO time), or null when it is not listed. */
    public function sejak(string $id): ?string
    {
        return $this->baca()[trim($id)] ?? null;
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
