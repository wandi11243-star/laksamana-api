<?php

declare(strict_types=1);

namespace App\Modules\Hris\Services;

use InvalidArgumentException;

/**
 * Versioned payroll table lookup (port of tabel.ts).
 *
 * Every rate lives in the caller's pengaturan array (Task 0 owns the JSON);
 * this class only selects the row set for a given year. Pure: no DB,
 * no clock. Array shapes mirror the frontend PengaturanPayroll type:
 *
 *   $pengaturan['terPerTahun']  = [['tahun' => 2026, 'baris' => [
 *       ['kategori' => 'A', 'penghasilanSampai' => 5400000, 'tarifPersen' => 0], ...]], ...]
 *   $pengaturan['bpjsPerTahun'] = [['tahun' => 2026,
 *       'kesehatanPersenKaryawan' => 1, 'kesehatanPersenPerusahaan' => 4,
 *       'batasUpahKesehatan' => 12000000, 'jhtPersenKaryawan' => 2,
 *       'jhtPersenPerusahaan' => 3.7, 'jpPersenKaryawan' => 1,
 *       'jpPersenPerusahaan' => 2, 'batasUpahJp' => 10500000,
 *       'jkkPersenPerusahaan' => 0.24, 'jkmPersenPerusahaan' => 0.3], ...]
 */
final class HrisPayrollTabel
{
    /**
     * Newest table at or before the requested year; when the year predates
     * all stored tables, the earliest table applies so old runs stay
     * reproducible.
     *
     * @param  array<int, array{tahun: int}>  $semua
     */
    public static function pilihTahun(array $semua, int $tahun): array
    {
        $urut = $semua;
        usort($urut, fn (array $a, array $b) => ((int) ($a['tahun'] ?? 0)) <=> ((int) ($b['tahun'] ?? 0)));

        $pilih = null;
        foreach ($urut as $tabel) {
            if (((int) ($tabel['tahun'] ?? 0)) <= $tahun) {
                $pilih = $tabel;
            }
        }

        $hasil = $pilih ?? ($urut[0] ?? null);
        if ($hasil === null) {
            throw new InvalidArgumentException('Tabel payroll belum diatur.');
        }

        return $hasil;
    }

    /**
     * Monthly TER brackets for the year (D1).
     */
    public static function tabelTer(array $pengaturan, int $tahun): array
    {
        return self::pilihTahun($pengaturan['terPerTahun'] ?? [], $tahun);
    }

    /**
     * BPJS rates + wage caps for the year (D2).
     */
    public static function tabelBpjs(array $pengaturan, int $tahun): array
    {
        return self::pilihTahun($pengaturan['bpjsPerTahun'] ?? [], $tahun);
    }
}
