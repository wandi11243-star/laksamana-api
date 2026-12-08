<?php

declare(strict_types=1);

namespace App\Support;

use App\Modules\Stock\Services\StockTeamScope;

/**
 * Tim (the Office `keterangan` column) built from a Karyawan's Divisi and
 * Jabatan, plus what a Tim change does to access. Pure: no DB, no clock.
 *
 * The proposal is the shift Divisi name for crew ("Bar", "Kitchen") or
 * "Office" for every kantor Divisi, then the labels HR set on the Jabatan
 * ("CEO", "HRD", "Head"). A kantor Divisi name is never copied: "HR / GA /
 * Legal" holds the word "hr", which grants Jadwal/DW admin (Divisi::
 * TIM_ADMIN_ROSTER) to everyone placed there.
 *
 * dampak() lists, side by side, every rule in this API that reads Tim words,
 * so HR sees what a change takes away before it is written.
 */
final class TimOtomatis
{
    /** Kept short: the Office column is free text shown on many screens. */
    public const MAKS_LABEL = 120;

    /**
     * @param  string|null  $divisiNama  HRIS Divisi name, null when the Karyawan has none
     * @param  string|null  $divisiJenis  'shift' or 'kantor'
     * @param  string|null  $label  comma-separated labels of the Jabatan
     * @return string|null null when there is no Divisi (nothing safe to propose)
     */
    public static function susun(?string $divisiNama, ?string $divisiJenis, ?string $label): ?string
    {
        $divisiNama = trim((string) $divisiNama);
        if ($divisiNama === '') {
            return null;
        }
        $bagian = [$divisiJenis === 'shift' ? $divisiNama : 'Office'];
        foreach (self::pecah($label) as $l) {
            $bagian[] = $l;
        }

        return implode(', ', self::unik($bagian));
    }

    /** @return array<int,string> labels split on commas, trimmed, empty ones dropped */
    public static function pecah(?string $label): array
    {
        $out = [];
        foreach (explode(',', (string) $label) as $l) {
            $l = trim(preg_replace('/\s+/u', ' ', $l) ?? '');
            if ($l !== '') {
                $out[] = $l;
            }
        }

        return self::unik($out);
    }

    /** Clean a label for storage; null when it is empty. */
    public static function bersihkanLabel(mixed $label): ?string
    {
        if (! is_string($label) && $label !== null) {
            throw new \InvalidArgumentException('Label Tim harus teks.');
        }
        $s = implode(', ', self::pecah($label));
        if (mb_strlen($s) > self::MAKS_LABEL) {
            throw new \InvalidArgumentException('Label Tim maksimal '.self::MAKS_LABEL.' karakter.');
        }

        return $s === '' ? null : $s;
    }

    /**
     * What a Tim grants, per rule that reads it.
     *
     * @param  array<string,string>  $override  Jadwal divOverride (uid => divisi)
     * @return array{akses:array<int,string>,tim:array<int,string>,stock:array<int,string>,jadwal:string}
     */
    public static function hak(string $uid, ?string $tim, array $override = []): array
    {
        $akses = [];
        if (Divisi::timCocok($tim, Divisi::TIM_BAWAAN_JADWAL)) {
            $akses[] = 'Modul Jadwal';
        }
        if (Divisi::timCocok($tim, Divisi::TIM_BOLEH_DW)) {
            $akses[] = 'Modul DW';
        }
        if (Divisi::timCocok($tim, Divisi::TIM_ADMIN_ROSTER)) {
            $akses[] = 'Admin Jadwal & DW';
        }

        return [
            'akses' => $akses,
            'tim' => array_map(fn (array $t) => $t['label'], Tim::of($tim)),
            'stock' => StockTeamScope::teams(['keterangan' => (string) $tim]),
            'jadwal' => Divisi::resolve($uid, $override, ['keterangan' => (string) $tim]),
        ];
    }

    /**
     * The difference a Tim change makes. `hilang` is everything taken away:
     * an access, a Beranda team, a Stock team, or a different Jadwal Divisi
     * (Penempatan Divisi in $override wins, so that one rarely moves).
     *
     * @param  array<string,string>  $override
     * @return array{akses_hilang:array<int,string>,akses_baru:array<int,string>,tim_hilang:array<int,string>,tim_baru:array<int,string>,stock_hilang:array<int,string>,stock_baru:array<int,string>,jadwal:?array{dari:string,ke:string},ada_yang_hilang:bool}
     */
    public static function dampak(string $uid, ?string $lama, ?string $baru, array $override = []): array
    {
        $a = self::hak($uid, $lama, $override);
        $b = self::hak($uid, $baru, $override);
        $beda = fn (array $x, array $y): array => array_values(array_diff($x, $y));
        $jadwal = $a['jadwal'] !== $b['jadwal'] ? ['dari' => $a['jadwal'], 'ke' => $b['jadwal']] : null;
        $out = [
            'akses_hilang' => $beda($a['akses'], $b['akses']),
            'akses_baru' => $beda($b['akses'], $a['akses']),
            'tim_hilang' => $beda($a['tim'], $b['tim']),
            'tim_baru' => $beda($b['tim'], $a['tim']),
            'stock_hilang' => $beda($a['stock'], $b['stock']),
            'stock_baru' => $beda($b['stock'], $a['stock']),
            'jadwal' => $jadwal,
        ];
        $out['ada_yang_hilang'] = $out['akses_hilang'] !== [] || $out['tim_hilang'] !== []
            || $out['stock_hilang'] !== [] || $jadwal !== null;

        return $out;
    }

    /** Same Tim, ignoring case, spacing and comma layout. */
    public static function sama(?string $a, ?string $b): bool
    {
        $n = fn (?string $s): string => mb_strtolower(implode(',', self::pecah($s)));

        return $n($a) === $n($b);
    }

    /**
     * @param  array<int,string>  $xs
     * @return array<int,string> first spelling kept, case-insensitive
     */
    private static function unik(array $xs): array
    {
        $lihat = [];
        $out = [];
        foreach ($xs as $x) {
            $k = mb_strtolower($x);
            if (! isset($lihat[$k])) {
                $lihat[$k] = true;
                $out[] = $x;
            }
        }

        return $out;
    }
}
