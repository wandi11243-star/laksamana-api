<?php

declare(strict_types=1);

namespace App\Support;

use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Schema;

/**
 * Encryption for employee personal data at rest (NIK, address, NPWP, bank
 * account). Used by the DataRahasiaCast on the HRIS models.
 *
 * Rollout without downtime: the production schema is changed by hand (deploy
 * never migrates), so until a column is wide enough for ciphertext the value
 * is written as plain text, and every read accepts both plain text and
 * ciphertext. Once the column is widened, new writes are encrypted and the
 * daily `hris:enkripsi-data-pribadi` job encrypts the old rows.
 *
 * The values are encrypted with APP_KEY. Losing APP_KEY makes them unreadable,
 * so a copy of it must be kept outside the server.
 */
final class DataRahasia
{
    /** Ciphertext of a short value needs about 200 characters; anything below this is the old column. */
    private const LEBAR_MINIMAL = 400;

    /** @var array<string,bool> */
    private static array $siap = [];

    public static function terenkripsi(?string $nilai): bool
    {
        if ($nilai === null || ! str_starts_with($nilai, 'eyJ')) {
            return false;
        }
        $isi = json_decode((string) base64_decode($nilai, true), true);

        return is_array($isi) && isset($isi['iv'], $isi['value'], $isi['mac']);
    }

    public static function buka(?string $nilai): ?string
    {
        if (! self::terenkripsi($nilai)) {
            return $nilai;
        }
        try {
            return Crypt::decryptString((string) $nilai);
        } catch (DecryptException) {
            // Not ours after all (or APP_KEY changed): show what is stored rather than failing the screen.
            return $nilai;
        }
    }

    public static function kunci(Model $model, string $kolom, ?string $nilai): ?string
    {
        if ($nilai === null || $nilai === '' || self::terenkripsi($nilai)) {
            return $nilai;
        }

        return self::kolomSiap($model, $kolom) ? Crypt::encryptString($nilai) : $nilai;
    }

    /** Whether the column has been widened for ciphertext. Cached for 10 minutes. */
    public static function kolomSiap(Model $model, string $kolom): bool
    {
        $tabel = $model->getTable();
        $kunci = $model->getConnectionName().'.'.$tabel.'.'.$kolom;
        if (isset(self::$siap[$kunci])) {
            return self::$siap[$kunci];
        }
        $siap = (bool) Cache::remember('data-rahasia:'.$kunci, 600, function () use ($model, $tabel, $kolom): bool {
            foreach (Schema::connection($model->getConnectionName())->getColumns($tabel) as $c) {
                if (($c['name'] ?? '') !== $kolom) {
                    continue;
                }
                $tipe = strtolower((string) ($c['type'] ?? ''));
                if (str_contains($tipe, 'text')) {
                    return true;
                }

                return preg_match('/\((\d+)\)/', $tipe, $m) === 1 && (int) $m[1] >= self::LEBAR_MINIMAL;
            }

            return false;
        });

        return self::$siap[$kunci] = $siap;
    }

    /** Whether the table has this column (the NIK hash arrives with the manual schema change). Cached. */
    public static function adaKolom(Model $model, string $kolom): bool
    {
        $kunci = 'ada:'.$model->getConnectionName().'.'.$model->getTable().'.'.$kolom;
        if (isset(self::$siap[$kunci])) {
            return self::$siap[$kunci];
        }

        return self::$siap[$kunci] = (bool) Cache::remember('data-rahasia:'.$kunci, 600,
            fn (): bool => Schema::connection($model->getConnectionName())->hasColumn($model->getTable(), $kolom));
    }

    /** Keyed hash of a NIK, so "is this NIK already used" works on encrypted rows. */
    public static function sidikNik(?string $nik): ?string
    {
        $nik = preg_replace('/\D+/', '', (string) $nik) ?? '';
        if ($nik === '') {
            return null;
        }

        return hash_hmac('sha256', $nik, 'hris-nik|'.(string) config('app.key'));
    }

    /** Test hook: forget the cached column checks. */
    public static function lupakan(): void
    {
        self::$siap = [];
    }
}
