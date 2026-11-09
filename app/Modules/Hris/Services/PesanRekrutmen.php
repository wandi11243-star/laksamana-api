<?php

declare(strict_types=1);

namespace App\Modules\Hris\Services;

use DateTimeImmutable;
use DateTimeZone;

final class PesanRekrutmen
{
    private const HARI = ['Minggu', 'Senin', 'Selasa', 'Rabu', 'Kamis', 'Jumat', 'Sabtu'];

    public static function render(string $template, array $vars): string
    {
        $text = preg_replace_callback('/\{([a-z_]+)\}/', fn ($m) => array_key_exists($m[1], $vars) ? (string) $vars[$m[1]] : $m[0], $template) ?? $template;

        return preg_replace('/ {2,}/u', ' ', $text) ?? $text;
    }

    public static function hari(string $ymd): string
    {
        return self::HARI[(int) (new DateTimeImmutable($ymd, new DateTimeZone('Asia/Jakarta')))->format('w')];
    }

    public static function tanggal(string $ymd): string
    {
        $date = new DateTimeImmutable($ymd, new DateTimeZone('Asia/Jakarta'));
        $bulan = [1 => 'Januari', 'Februari', 'Maret', 'April', 'Mei', 'Juni', 'Juli', 'Agustus', 'September', 'Oktober', 'November', 'Desember'];

        return (int) $date->format('j').' '.$bulan[(int) $date->format('n')].' '.$date->format('Y');
    }

    public static function tanggalDenganHari(string $ymd): string
    {
        return self::hari($ymd).', '.self::tanggal($ymd);
    }

    public static function jam(int $ms): string
    {
        return (new DateTimeImmutable('@'.(int) floor($ms / 1000)))->setTimezone(new DateTimeZone('Asia/Jakarta'))->format('H.i');
    }

    public static function tanggalJam(int $ms): array
    {
        $date = (new DateTimeImmutable('@'.(int) floor($ms / 1000)))->setTimezone(new DateTimeZone('Asia/Jakarta'));
        $ymd = $date->format('Y-m-d');

        return ['hari' => self::hari($ymd), 'tanggal' => self::tanggal($ymd), 'jam' => $date->format('H.i')];
    }

    public static function yangDibawa(string $s): string
    {
        $s = trim($s);

        return $s === '' ? '' : 'Mohon membawa '.rtrim($s, '.').'. ';
    }

    public static function catatan(string $s): string
    {
        $s = trim($s);

        return $s === '' ? '' : rtrim($s, '.').'. ';
    }

    public static function gaji(int $nominal, string $satuan): string
    {
        $satuan = strtoupper($satuan);
        $label = $satuan === 'BULAN' ? 'gaji' : 'upah';
        $periode = match ($satuan) {
            'BULAN' => 'bulan', 'HARI' => 'hari', 'SHIFT' => 'shift', default => throw new HrisError('validation_failed', 'Satuan upah tidak dikenal.', 422)
        };

        return $label.' Rp '.number_format($nominal, 0, ',', '.').' per '.$periode;
    }

    public static function waUrl(string $hp, string $teks): string
    {
        $digit = preg_replace('/\D/', '', $hp) ?? '';
        if (str_starts_with($digit, '0')) {
            $digit = '62'.substr($digit, 1);
        }

        return 'https://wa.me/'.$digit.'?text='.rawurlencode($teks);
    }
}
