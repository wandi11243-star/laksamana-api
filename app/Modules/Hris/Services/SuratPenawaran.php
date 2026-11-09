<?php

declare(strict_types=1);

namespace App\Modules\Hris\Services;

use Carbon\CarbonImmutable;

final class SuratPenawaran
{
    public static function romawi(int $bulan): string
    {
        return [1 => 'I', 'II', 'III', 'IV', 'V', 'VI', 'VII', 'VIII', 'IX', 'X', 'XI', 'XII'][$bulan] ?? '';
    }

    public static function nomor(int $urut, string $kode, string $ymd): string
    {
        $date = CarbonImmutable::createFromFormat('!Y-m-d', $ymd, 'Asia/Jakarta');

        return sprintf('%03d/%s/%s/%s', $urut, trim($kode, '/'), self::romawi((int) $date->format('n')), $date->format('Y'));
    }

    public static function periodeTraining(string $mulai, int $bulan): array
    {
        $start = CarbonImmutable::parse($mulai)->startOfDay();

        return ['mulai' => $start->format('Y-m-d'), 'selesai' => $start->addMonthsNoOverflow($bulan)->subDay()->format('Y-m-d')];
    }

    public static function periodeKontrak(string $selesaiTraining, int $bulan): array
    {
        $start = CarbonImmutable::parse($selesaiTraining)->addDay()->startOfDay();

        return ['mulai' => $start->format('Y-m-d'), 'selesai' => $start->addMonthsNoOverflow($bulan)->format('Y-m-d')];
    }

    public static function total(array $komponen): int
    {
        return array_sum(array_map(fn (array $item): int => (int) ($item['nominal'] ?? 0), $komponen));
    }

    public static function rupiah(int $n, bool $strip = true): string
    {
        $formatted = 'Rp '.number_format($n, 0, ',', '.');

        return $strip ? $formatted.',-' : $formatted;
    }

    public static function rincianBawaan(array $setelan, int $gajiPokok = 0): array
    {
        $training = array_map(fn (string $nama): array => ['nama' => $nama, 'nominal' => 0], $setelan['komponen_training']);
        foreach ($training as &$item) {
            if (strcasecmp($item['nama'], 'Gaji Pokok') === 0) {
                $item['nominal'] = $gajiPokok;
                break;
            }
        }
        unset($item);
        $kontrak = array_map(fn (array $item): array => ['nama' => $item['nama'], 'nominal' => isset($item['teks']) ? null : 0, 'teks' => $item['teks'] ?? null], $setelan['komponen_kontrak']);

        return ['status_pegawai' => "Training ({$setelan['training_bulan']} Bulan)", 'training_bulan' => $setelan['training_bulan'],
            'waktu_kerja' => $setelan['waktu_kerja'], 'waktu_libur' => $setelan['waktu_libur'], 'komponen_training' => $training,
            'kontrak_bulan' => $setelan['kontrak_bulan'], 'waktu_libur_kontrak' => $setelan['waktu_libur_kontrak'], 'komponen_kontrak' => $kontrak];
    }
}
