<?php

declare(strict_types=1);

namespace App\Modules\Account\Services;

use Illuminate\Support\Facades\RateLimiter;

/**
 * Failed-PIN lock shared by every door that checks a name/username + PIN:
 * v1 POST auth/login (staff and DW), the legacy login and the legacy
 * callerName+callerPin gates.
 *
 * The counter is per account, not per IP: an attacker who rotates IPs still
 * gets only MAKS_GAGAL guesses before the account locks for KUNCI_DETIK.
 * The price is that anyone typing a name wrongly five times locks that name
 * out for 15 minutes; HR can tell the person to wait.
 */
final class BatasLogin
{
    public const MAKS_GAGAL = 5;

    public const KUNCI_DETIK = 15 * 60;

    public static function kunci(string $login): string
    {
        return 'login-akun:'.mb_strtolower(trim($login), 'UTF-8');
    }

    public static function terkunci(string $login): bool
    {
        return RateLimiter::tooManyAttempts(self::kunci($login), self::MAKS_GAGAL);
    }

    public static function sisaDetik(string $login): int
    {
        return RateLimiter::availableIn(self::kunci($login));
    }

    public static function gagal(string $login): void
    {
        RateLimiter::hit(self::kunci($login), self::KUNCI_DETIK);
    }

    public static function berhasil(string $login): void
    {
        RateLimiter::clear(self::kunci($login));
    }
}
