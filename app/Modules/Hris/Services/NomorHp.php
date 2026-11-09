<?php

declare(strict_types=1);

namespace App\Modules\Hris\Services;

final class NomorHp
{
    public static function normal(string $nomor): string
    {
        $v = preg_replace('/[ .()-]+/', '', trim($nomor)) ?? '';
        if (preg_match('/^0[0-9]{8,14}$/', $v)) {
            return '+62'.substr($v, 1);
        }
        if (preg_match('/^62[0-9]{8,14}$/', $v)) {
            return '+'.$v;
        }
        if (preg_match('/^\+[1-9][0-9]{7,14}$/', $v)) {
            return $v;
        }
        throw new HrisError('validation_failed', 'Nomor HP tidak valid. Gunakan contoh 081234567890 atau +6281234567890.', 422);
    }

    public static function hash(string $nomor): string
    {
        $key = (string) config('hris.hp_kunci');
        if ($key === '') {
            $key = hash('sha256', 'hris-hp:'.(string) config('app.key'));
        }

        return hash_hmac('sha256', self::normal($nomor), $key);
    }

    public static function samar(string $nomor): string
    {
        $n = preg_replace('/\D/', '', self::normal($nomor)) ?? '';
        if (str_starts_with($n, '62')) {
            $n = '0'.substr($n, 2);
        }

        return substr($n, 0, 4).' •••• '.substr($n, -4);
    }
}
