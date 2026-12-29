<?php

declare(strict_types=1);

namespace App\Modules\Promo\Services;

use Illuminate\Support\Str;

/**
 * The program form as the client sends it, coerced to the canonical shape:
 * known keys only, typed, lists in a fixed order (so two shapes compare).
 */
final class PromoForm
{
    /** @return array<string,mixed> */
    public static function bentuk(array $in, string $jenis): array
    {
        $m = (array) ($in['manfaat'] ?? []);
        $s = (array) ($in['syarat'] ?? []);
        $q = (array) ($in['kuota'] ?? []);
        $e = (array) ($in['event'] ?? []);

        $hari = array_values(array_unique(array_filter(
            array_map('intval', (array) ($s['hari'] ?? [])), fn (int $d) => $d >= 0 && $d <= 6
        )));
        sort($hari);
        $jam = $s['jam'] ?? null;
        $jam = is_array($jam) ? [self::jam($jam[0] ?? ''), self::jam($jam[1] ?? '')] : null;
        $kecuali = array_values(array_unique(array_filter(array_map([self::class, 'tanggal'], (array) ($s['kecuali'] ?? [])))));
        sort($kecuali);
        $div = array_values(array_intersect(PromoRules::DIVISI, (array) ($in['div'] ?? [])));
        $instr = [];
        foreach ((array) ($in['instr'] ?? []) as $d => $t) {
            if (in_array($d, PromoRules::DIVISI, true) && self::teks($t, 2000) !== '') {
                $instr[$d] = self::teks($t, 2000);
            }
        }
        ksort($instr);
        $balik = [];
        foreach ((array) ($in['balik'] ?? []) as $b) {
            $t = self::teks($b['t'] ?? '', 255);
            if ($t !== '') {
                $balik[] = ['t' => $t, 'ok' => (bool) ($b['ok'] ?? false)];
            }
        }
        $tipe = in_array($m['t'] ?? '', PromoRules::MANFAAT, true) ? $m['t'] : 'persen';
        $kodeMode = in_array($in['kodeMode'] ?? '', ['tanpa', 'umum', 'unik'], true) ? $in['kodeMode'] : 'tanpa';
        $mitra = in_array($jenis, ['sponsor', 'partner'], true) ? self::teks($in['mitra'] ?? '', 26) : '';

        return [
            'nama' => self::teks($in['nama'] ?? '', 190),
            'ringkas' => self::teks($in['ringkas'] ?? '', 255),
            'jenis' => $jenis,
            'manfaat' => [
                't' => $tipe,
                'n' => self::angka($m['n'] ?? null),
                'max' => self::angka($m['max'] ?? null),
                'item' => self::teks($m['item'] ?? '', 190),
                'beli' => self::angka($m['beli'] ?? null) ?? 1,
                'dapat' => self::angka($m['dapat'] ?? null) ?? 1,
                'qty' => self::angka($m['qty'] ?? null) ?? 1,
                'normal' => self::angka($m['normal'] ?? null),
            ],
            'syarat' => [
                'min' => self::angka($s['min'] ?? null),
                'hari' => $hari,
                'jam' => $jam,
                'kanal' => array_values(array_intersect(array_keys(PromoRules::KANAL), (array) ($s['kanal'] ?? []))),
                'kecuali' => $kecuali,
                'ultah' => $jenis === 'ultah' ? (self::angka($s['ultah'] ?? null) ?? 0) : null,
                'bukti' => self::teks($s['bukti'] ?? '', 190),
                'gabung' => (bool) ($s['gabung'] ?? false),
                'member' => (bool) ($s['member'] ?? false),
                'catatan' => self::teks($s['catatan'] ?? '', 2000),
            ],
            'mulai' => self::tanggal($in['mulai'] ?? ''),
            'selesai' => self::tanggal($in['selesai'] ?? ''),
            'kuota' => [
                'total' => self::angka($q['total'] ?? null) ?: null,
                'hari' => self::angka($q['hari'] ?? null) ?: null,
                'orang' => self::angka($q['orang'] ?? null) ?: null,
            ],
            'kodeMode' => $kodeMode,
            'kodeUmum' => $kodeMode === 'umum' ? substr(PromoRules::kodeNorm($in['kodeUmum'] ?? ''), 0, 40) : '',
            'awalan' => substr(PromoRules::kodeNorm($in['awalan'] ?? ''), 0, 6),
            'mitra' => $mitra,
            'event' => [
                'nama' => self::teks($e['nama'] ?? '', 190),
                'tgl' => self::tanggal($e['tgl'] ?? ''),
                'lokasi' => self::teks($e['lokasi'] ?? '', 190),
            ],
            'balik' => $balik,
            'hpp' => self::angka($in['hpp'] ?? null),
            'div' => $div,
            'instr' => $instr,
            'publik' => (bool) ($in['publik'] ?? false),
            'pic' => self::teks($in['pic'] ?? '', 64),
        ];
    }

    private static function teks(mixed $v, int $maks): string
    {
        return is_scalar($v) ? Str::substr(trim((string) $v), 0, $maks) : '';
    }

    /** A whole non-negative number, or null. */
    private static function angka(mixed $v): ?int
    {
        return is_numeric($v) && $v >= 0 ? (int) min((float) $v, 999_999_999_999) : null;
    }

    private static function tanggal(mixed $v): string
    {
        return is_string($v) && preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $v, $m) && checkdate((int) $m[2], (int) $m[3], (int) $m[1]) ? $v : '';
    }

    private static function jam(mixed $v): string
    {
        return is_string($v) && preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $v) ? $v : '';
    }
}
