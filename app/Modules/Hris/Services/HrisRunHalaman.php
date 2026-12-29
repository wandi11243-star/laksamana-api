<?php

declare(strict_types=1);

namespace App\Modules\Hris\Services;

/**
 * One page of a payroll run for the screen. The run is still computed whole;
 * what the screen needs about rows it does not hold travels in `meta`: who is
 * in the run, and which columns any of them uses.
 */
final class HrisRunHalaman
{
    /**
     * @param  array<string,mixed>  $run  the full run from HrisPayrollRunService::baca()
     * @param  array<string,mixed>  $input  validated page/per_page
     * @return array{data:array<string,mixed>,meta:array<string,mixed>}
     */
    public static function buat(array $run, array $input): array
    {
        $baris = array_values($run['baris']);
        $hal = HrisHalaman::potong($baris, $input);
        $run['baris'] = $hal['data'];

        return ['data' => $run, 'meta' => $hal['meta'] + [
            'kru' => array_map(fn ($b) => ['user_id' => (string) $b['user_id'], 'nama' => (string) ($b['nama'] ?? $b['user_id'])], $baris),
            'kolom' => self::kolom($baris),
        ]];
    }

    /**
     * @param  array<int,array<string,mixed>>  $baris
     * @return array<string,mixed>
     */
    private static function kolom(array $baris): array
    {
        $ada = fn (callable $f): bool => count(array_filter($baris, $f)) > 0;
        $tanpa = array_values(array_filter($baris, fn ($b) => empty($b['komponen'])));
        $lama = fn (string $k): bool => count(array_filter($tanpa, fn ($b) => ($b[$k] ?? 0) > 0)) > 0;

        $komponen = [];
        $terpakai = [];
        foreach ($baris as $b) {
            foreach ((array) ($b['komponen'] ?? []) as $k) {
                $k = (array) $k;
                $kode = (string) ($k['kode'] ?? '');
                $komponen[$kode] ??= ['kode' => $kode, 'nama' => (string) ($k['nama'] ?? $kode)];
                if (($k['nilai'] ?? 0) > 0) {
                    $terpakai[$kode] = true;
                }
            }
        }

        return [
            'komponen' => array_values(array_intersect_key($komponen, $terpakai)),
            'tunjangan_jabatan' => $lama('tunjangan_jabatan'),
            'transport_makan' => $lama('transport_makan'),
            'tunjangan_kehadiran' => $lama('tunjangan_kehadiran'),
            'uang_makan' => $ada(fn ($b) => ($b['uang_makan'] ?? 0) > 0),
            'lembur' => $ada(fn ($b) => ($b['lembur'] ?? 0) > 0),
            'thr' => $ada(fn ($b) => ($b['thr'] ?? 0) > 0),
            'klaim' => $ada(fn ($b) => ($b['klaim'] ?? 0) > 0),
            'rapel' => $ada(fn ($b) => ($b['rapel'] ?? 0) > 0),
            'pajak' => $ada(fn ($b) => ($b['tunjangan_pajak'] ?? 0) > 0 || ($b['pph_ter'] ?? 0) > 0),
            'bpjs' => $ada(function ($b) {
                $x = (array) ($b['bpjs_karyawan'] ?? []);

                return ($x['total'] ?? (($x['kesehatan'] ?? 0) + ($x['jht'] ?? 0) + ($x['jp'] ?? 0))) > 0;
            }),
            'bonus' => $ada(fn ($b) => ! empty($b['tambahan'])),
            'potongan_lain' => $ada(fn ($b) => ! empty($b['potongan_lain'])),
            'denda' => $ada(fn ($b) => ($b['denda_telat'] ?? 0) + ($b['denda_alpa'] ?? 0) > 0),
            'tanpa_jadwal' => count(array_filter($baris, fn ($b) => ($b['sumber_hadir'] ?? '') === 'bawaan')),
            'talenta' => $ada(fn ($b) => ($b['sumber'] ?? '') === 'talenta'),
        ];
    }
}
