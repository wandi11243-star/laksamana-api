<?php

declare(strict_types=1);

namespace App\Modules\Hris\Services;

use Illuminate\Support\Facades\Schema;

/**
 * The extra personal fields of a Karyawan (owner, Dec 2026: what Talenta
 * keeps and HRIS did not): birth place, religion, marital status, blood
 * group, ID-card address and the two BPJS numbers.
 *
 * They are columns of hris_karyawan added by a core migration that the owner
 * applies on each server by hand (docs/deploy.md "New core migrations"). Until
 * then `tersedia()` is false: the API leaves the keys out of Karyawan
 * responses (so the app can tell "not supported yet" from "empty") and refuses
 * a write that carries a value, instead of losing it silently.
 */
final class HrisProfilTambahan
{
    public const KOLOM = ['tempat_lahir', 'agama', 'status_nikah', 'golongan_darah', 'alamat_ktp', 'bpjs_tk', 'bpjs_kes'];

    public const AGAMA = ['ISLAM', 'KRISTEN', 'KATOLIK', 'HINDU', 'BUDDHA', 'KONGHUCU'];

    public const STATUS_NIKAH = ['BELUM_KAWIN', 'KAWIN', 'CERAI_HIDUP', 'CERAI_MATI'];

    public const GOLONGAN_DARAH = ['A', 'B', 'AB', 'O'];

    private static ?bool $tersedia = null;

    /** True once the migration has run on this server's core database. */
    public static function tersedia(): bool
    {
        if (self::$tersedia === null) {
            try {
                self::$tersedia = Schema::connection('core')->hasColumn('hris_karyawan', self::KOLOM[0]);
            } catch (\Throwable) {
                self::$tersedia = false;
            }
        }

        return self::$tersedia;
    }

    /** For tests: fix the answer of the column check (null forgets it). */
    public static function paksa(?bool $nilai): void
    {
        self::$tersedia = $nilai;
    }

    /** Does the input carry any of these keys? */
    public static function adaDi(array $in): bool
    {
        return array_intersect(self::KOLOM, array_keys($in)) !== [];
    }

    /**
     * The cleaned values for the keys present in `$in` (empty becomes null).
     * Does not look at the database; `tersedia()` is the caller's concern.
     *
     * @return array<string,string|null>
     */
    public static function bersihkan(array $in): array
    {
        $out = [];
        foreach (['tempat_lahir' => 80, 'alamat_ktp' => 500] as $kolom => $maks) {
            if (array_key_exists($kolom, $in)) {
                $teks = trim((string) preg_replace('/\s+/u', ' ', self::teks($in[$kolom])));
                $out[$kolom] = $teks === '' ? null : mb_substr($teks, 0, $maks);
            }
        }
        $pilihan = [
            'agama' => [self::AGAMA, 'Agama'],
            'status_nikah' => [self::STATUS_NIKAH, 'Status nikah'],
            'golongan_darah' => [self::GOLONGAN_DARAH, 'Golongan darah'],
        ];
        foreach ($pilihan as $kolom => [$daftar, $label]) {
            if (array_key_exists($kolom, $in)) {
                $nilai = strtoupper(self::teks($in[$kolom]));
                if ($nilai !== '' && ! in_array($nilai, $daftar, true)) {
                    throw new HrisError('validation_failed', "{$label} harus salah satu dari ".implode(', ', $daftar).'.', 422);
                }
                $out[$kolom] = $nilai === '' ? null : $nilai;
            }
        }
        foreach (['bpjs_tk' => 'BPJS Ketenagakerjaan', 'bpjs_kes' => 'BPJS Kesehatan'] as $kolom => $label) {
            if (array_key_exists($kolom, $in)) {
                $angka = (string) preg_replace('/\D+/', '', self::teks($in[$kolom]));
                if ($angka !== '' && (strlen($angka) < 8 || strlen($angka) > 20)) {
                    throw new HrisError('validation_failed', "Nomor {$label} harus 8 sampai 20 angka.", 422);
                }
                $out[$kolom] = $angka === '' ? null : $angka;
            }
        }

        return $out;
    }

    /**
     * What a write may store: the cleaned values, or an error when the server
     * cannot keep them yet. Empty values are dropped quietly then, because a
     * form that sends every key must still work on a server without the columns.
     *
     * @return array<string,string|null>
     */
    public static function untukTulis(array $in): array
    {
        if (! self::adaDi($in)) {
            return [];
        }
        $bersih = self::bersihkan($in);
        if (self::tersedia()) {
            return $bersih;
        }
        if (array_filter($bersih, fn ($v) => $v !== null) !== []) {
            throw new HrisError('profil_tambahan_belum_siap', 'Kolom data pribadi tambahan belum disiapkan di server ini. Hubungi pengelola server.', 422);
        }

        return [];
    }

    /**
     * The keys to add to a Karyawan response (personal data only).
     *
     * @return array<string,string|null>
     */
    public static function tampil(object $karyawan): array
    {
        if (! self::tersedia()) {
            return [];
        }
        $out = [];
        foreach (self::KOLOM as $kolom) {
            $nilai = $karyawan->{$kolom} ?? null;
            $out[$kolom] = $nilai === null || $nilai === '' ? null : (string) $nilai;
        }

        return $out;
    }

    private static function teks(mixed $v): string
    {
        return is_array($v) || is_object($v) ? '' : trim((string) $v);
    }
}
