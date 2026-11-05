<?php

declare(strict_types=1);

namespace App\Modules\Hris\Services;

use InvalidArgumentException;

/**
 * Pure payroll engine (port of hitung.ts + ter.ts + bpjs.ts).
 *
 * Salary math only: no DB queries, no clock. Every business number arrives
 * via $pengaturan (Task 0 owns the JSON); standalone helpers below keep
 * documented defaults only so single-argument calls stay valid, while
 * hitung() always forwards the configured values.
 *
 *   $struktur = ['pokok' => 3000000,
 *       'tunjanganJabatan'   => ['nilai' => 0, 'kenaPajak' => true, 'kenaBpjs' => true],
 *       'tunjanganTransport' => [...], 'tunjanganMakan' => [...], 'tunjanganKehadiran' => [...],
 *       'kategoriTer' => 'A', 'bulan' => '2026-10', 'tahun' => 2026,
 *       'thrBulanKerja' => null]; // months of service when THR is paid; absent = no THR
 *   $hadir = ['hadir' => 26, 'hariKerja' => 26, 'lemburJam' => 0, 'klaimDisetujui' => 0,
 *       'alpaHari' => 0, 'sakitHari' => 0, 'telatKali' => 0,
 *       'prorataHari' => null, // paid-day basis override for mid-month joiners; defaults to hadir
 *       'statusKaryawan' => 'tetap', 'rapel' => 0];
 *   $pengaturan = ['tarifLemburJam' => 10000, 'pembulatan' => 'ratusan',
 *       'dendaProbation' => ['aktif' => true, 'telatPerKejadian' => 0, 'alpaPerHari' => 0],
 *       'terPerTahun' => [...], 'bpjsPerTahun' => [...]];
 *
 * Returns the slip: pokok, tunjanganJabatan, transportMakan (meal merged
 * into transport, A4), tunjanganKehadiran, lembur, thr, rapel,
 * tunjanganPajak, klaim, brutoPajak, upahBpjs, pphTer,
 * bpjsKaryawan [kesehatan, jht, jp, total],
 * bpjsPerusahaan [kesehatan, jht, jp, jkk, jkm, total],
 * dendaTelat, dendaAlpa, thp, adalahDesember, faktorProrata.
 */
final class HrisPayrollHitung
{
    /**
     * Flat overtime pay (B1): the /173 base below is audit-only, never the payout.
     * NOTE (Task 4+ callers): pass pengaturan['tarifLemburJam'] explicitly; the
     * default only preserves single-argument calls.
     */
    public static function tarifLemburFlat(int|float $jam, int|float $tarifPerJam = 10000): int
    {
        return (int) round(max(0, $jam) * max(0, $tarifPerJam));
    }

    /**
     * Hourly base for audit/validation only (B2).
     * NOTE (Task 4+ callers): pass pengaturan['pembagiJam'] explicitly; the
     * default only preserves single-argument calls.
     */
    public static function dasarPerJam(int|float $gajiSebulan, int|float $pembagi = 173): float
    {
        if (! ($pembagi > 0)) {
            return 0.0;
        }

        return max(0, $gajiSebulan) / $pembagi;
    }

    /**
     * Earned leave days from accumulated overtime (B1).
     * NOTE (Task 4+ callers): pass pengaturan['overtimeLeaveJam'] explicitly;
     * the default only preserves single-argument calls.
     */
    public static function overtimeLeave(int|float $jamAkumulasi, int|float $ambangJam = 10): int
    {
        if (! ($ambangJam > 0)) {
            return 0;
        }

        return (int) floor(max(0, $jamAkumulasi) / $ambangJam);
    }

    public static function bulatkanRatusan(int|float $n): int
    {
        return (int) (round($n / 100) * 100);
    }

    public static function bulatkan(int|float $n, string $mode): int
    {
        if ($mode === 'ribu') {
            return (int) (round($n / 1000) * 1000);
        }
        if ($mode === 'ratusan') {
            return self::bulatkanRatusan($n);
        }

        return (int) round($n);
    }

    /**
     * Proportional THR for months of service, capped at one full salary (D3).
     */
    public static function hitungTHR(int|float $gaji, int|float $bulanKerja): int
    {
        $bulan = min(12, max(0, $bulanKerja));

        return (int) round((max(0, $gaji) * $bulan) / 12);
    }

    /** Pay period: a work date belongs to the run of its own calendar month. */
    public static function bulanRun(string $tanggal): string
    {
        return substr($tanggal, 0, 7);
    }

    /**
     * Inclusive YYYY-MM-DD bounds of a run month, for querying rows by date.
     *
     * @return array{0:string,1:string}
     */
    public static function rentangBulan(string $bulan): array
    {
        $tahun = (int) substr($bulan, 0, 4);
        $mon = (int) substr($bulan, 5, 2);

        return [gmdate('Y-m-d', gmmktime(0, 0, 0, $mon, 1, $tahun)), gmdate('Y-m-d', gmmktime(0, 0, 0, $mon + 1, 0, $tahun))];
    }

    /**
     * Rate for one monthly gross: first row whose ceiling covers the gross
     * wins; above every ceiling the top row applies.
     */
    public static function tarifTer(int|float $brutoBulanan, string $kategori, array $baris): float
    {
        $urut = array_values(array_filter(
            $baris,
            fn ($b) => ($b['kategori'] ?? null) === $kategori
        ));
        usort($urut, function (array $a, array $b): int {
            return (float) ($a['penghasilanSampai'] ?? 0) <=> (float) ($b['penghasilanSampai'] ?? 0);
        });

        $teratas = $urut[count($urut) - 1] ?? null;
        if ($teratas === null) {
            return 0.0;
        }

        foreach ($urut as $b) {
            if ($brutoBulanan <= (float) ($b['penghasilanSampai'] ?? 0)) {
                return (float) ($b['tarifPersen'] ?? 0);
            }
        }

        return (float) ($teratas['tarifPersen'] ?? 0);
    }

    /**
     * DJP TER category from the salary-structure PTKP (PP 58/2023 buckets):
     * A = TK/0, TK/1, K/0; B = TK/2, TK/3, K/1, K/2; C = K/3.
     * KI/* (combined income) mirrors K by dependent count; anything
     * unrecognized falls back to A (the engine validates anyway).
     */
    public static function kategoriTerDariPtkp(string $ptkp): string
    {
        return match (strtoupper(trim($ptkp))) {
            'TK/2', 'TK/3', 'K/1', 'K/2', 'KI/1', 'KI/2' => 'B',
            'K/3', 'KI/3' => 'C',
            default => 'A',
        };
    }

    /**
     * Employer-borne PPh under the net method (A2): computed on the gross
     * before the tax allowance, then returned to gross it up.
     */
    public static function hitungPphTer(int|float $brutoBulanan, string $kategori, array $baris): int
    {
        $dasar = max(0, $brutoBulanan);

        return (int) round(($dasar * self::tarifTer($dasar, $kategori, $baris)) / 100);
    }

    /**
     * December uses the same monthly TER until year-to-date income is tracked;
     * the annual reconciliation lands at run level (Task 6).
     */
    public static function adalahBulanDesember(string $bulan): bool
    {
        return str_ends_with($bulan, '-12');
    }

    /**
     * Employee share: Kesehatan 1% and JP 1% honor their wage caps; JHT 2% does not.
     */
    public static function hitungBpjsKaryawan(int|float $upahBpjs, array $tabel): array
    {
        $kesehatan = self::persen(min($upahBpjs, $tabel['batasUpahKesehatan'] ?? 0), $tabel['kesehatanPersenKaryawan'] ?? 0);
        $jht = self::persen($upahBpjs, $tabel['jhtPersenKaryawan'] ?? 0);
        $jp = self::persen(min($upahBpjs, $tabel['batasUpahJp'] ?? 0), $tabel['jpPersenKaryawan'] ?? 0);

        return ['kesehatan' => $kesehatan, 'jht' => $jht, 'jp' => $jp, 'total' => $kesehatan + $jht + $jp];
    }

    /**
     * Employer share (cost report + slips): JKK/JKM ride on the full BPJS wage.
     */
    public static function hitungBpjsPerusahaan(int|float $upahBpjs, array $tabel): array
    {
        $kesehatan = self::persen(min($upahBpjs, $tabel['batasUpahKesehatan'] ?? 0), $tabel['kesehatanPersenPerusahaan'] ?? 0);
        $jht = self::persen($upahBpjs, $tabel['jhtPersenPerusahaan'] ?? 0);
        $jp = self::persen(min($upahBpjs, $tabel['batasUpahJp'] ?? 0), $tabel['jpPersenPerusahaan'] ?? 0);
        $jkk = self::persen($upahBpjs, $tabel['jkkPersenPerusahaan'] ?? 0);
        $jkm = self::persen($upahBpjs, $tabel['jkmPersenPerusahaan'] ?? 0);

        return [
            'kesehatan' => $kesehatan, 'jht' => $jht, 'jp' => $jp,
            'jkk' => $jkk, 'jkm' => $jkm,
            'total' => $kesehatan + $jht + $jp + $jkk + $jkm,
        ];
    }

    public static function hitung(array $struktur, array $hadir, array $pengaturan): array
    {
        $komponen = ['tunjanganJabatan', 'tunjanganTransport', 'tunjanganMakan', 'tunjanganKehadiran'];
        $tunjangan = [];
        foreach ($komponen as $nama) {
            $k = $struktur[$nama] ?? [];
            $tunjangan[$nama] = [
                'nilai' => (float) ($k['nilai'] ?? 0),
                'kenaPajak' => (bool) ($k['kenaPajak'] ?? true),
                'kenaBpjs' => (bool) ($k['kenaBpjs'] ?? true),
            ];
        }

        $pokokPenuh = max(0, (float) ($struktur['pokok'] ?? 0));
        $gajiSebulan = $pokokPenuh;
        foreach ($tunjangan as $t) {
            $gajiSebulan += max(0, $t['nilai']);
        }

        // Workday proration (E2): paid fraction of scheduled days.
        $hariKerja = max(0, (float) ($hadir['hariKerja'] ?? 0));
        $hadirHari = (float) ($hadir['hadir'] ?? 0);
        $prorataHari = $hadir['prorataHari'] ?? $hadirHari;
        $hariDibayar = min(max(0, (float) $prorataHari), $hariKerja);
        $faktorProrata = $hariKerja > 0 ? $hariDibayar / $hariKerja : 0.0;

        $pokok = self::rupiah($pokokPenuh * $faktorProrata);
        $skala = fn (array $k): int => self::rupiah(max(0, $k['nilai']) * $faktorProrata);
        $tunjanganJabatan = $skala($tunjangan['tunjanganJabatan']);
        // The meal allowance comes from the attendance recap (P2): it already
        // counts days, so it is never prorated again.
        $uangMakan = self::rupiah((float) ($hadir['uangMakan'] ?? 0));
        $transportMakan = $skala($tunjangan['tunjanganTransport']) + $skala($tunjangan['tunjanganMakan']) + $uangMakan;
        $tunjanganKehadiran = $skala($tunjangan['tunjanganKehadiran']);

        $pajak = fn (array $k): int => $k['kenaPajak'] ? $skala($k) : 0;
        $bpjs = fn (array $k): int => $k['kenaBpjs'] ? $skala($k) : 0;
        $brutoTunjangan = 0;
        $upahTunjangan = 0;
        foreach ($tunjangan as $t) {
            $brutoTunjangan += $pajak($t);
            $upahTunjangan += $bpjs($t);
        }

        if ($tunjangan['tunjanganMakan']['kenaPajak']) {
            $brutoTunjangan += $uangMakan;
        }
        if ($tunjangan['tunjanganMakan']['kenaBpjs']) {
            $upahTunjangan += $uangMakan;
        }

        $lembur = self::rupiah(self::tarifLemburFlat(
            (float) ($hadir['lemburJam'] ?? 0),
            (float) ($pengaturan['tarifLemburJam'] ?? 10000)
        ));

        $thrBulanKerja = $struktur['thrBulanKerja'] ?? $hadir['thrBulanKerja'] ?? null;
        $thr = $thrBulanKerja === null ? 0 : self::hitungTHR($gajiSebulan, (float) $thrBulanKerja);
        // Correction carried from a locked prior run; never edits history (F2).
        // Rapel keeps its sign: a negative value lowers this run's payout.
        $rapel = (int) round((float) ($hadir['rapel'] ?? 0));
        $klaim = self::rupiah((float) ($hadir['klaimDisetujui'] ?? 0));
        // One-off lines HR adds to this month's draft: bonuses count as income,
        // other deductions only lower the take-home.
        $tambahan = self::rupiah((float) ($hadir['tambahan'] ?? 0));
        $potonganLain = self::rupiah((float) ($hadir['potonganLain'] ?? 0));

        // Net method (A2): fixed-point gross-up. The tax allowance is itself
        // taxable, so re-apply TER on (gross + allowance) up to 3 passes until
        // the allowance converges.
        $kategori = (string) ($struktur['kategoriTer'] ?? $hadir['kategoriTer'] ?? 'A');
        if (! in_array($kategori, ['A', 'B', 'C'], true)) {
            $kategori = 'A';
        }
        $bulan = (string) ($struktur['bulan'] ?? $hadir['bulan'] ?? '');
        // No clock fallback on purpose: guessing the current year would pin
        // the wrong TER/BPJS table, so a missing year is a caller bug (500),
        // never silent payroll math.
        $tahunMentah = $struktur['tahun'] ?? $hadir['tahun'] ?? null;
        if ($tahunMentah === null) {
            $awalan = substr($bulan, 0, 4);
            $tahunMentah = ($awalan !== '' && ctype_digit($awalan)) ? (int) $awalan : null;
        }
        if ($tahunMentah === null) {
            throw new InvalidArgumentException('Tahun payroll wajib diisi (tahun atau bulan).');
        }
        $tahun = (int) $tahunMentah;

        $brutoPajak = $pokok + $brutoTunjangan + $lembur + $thr + $rapel + $tambahan;
        // Tax and BPJS are off unless HR turns them on; no rows means every rate is 0.
        $barisTer = ($pengaturan['pajakAktif'] ?? false) === true
            ? (HrisPayrollTabel::tabelTer($pengaturan, $tahun)['baris'] ?? [])
            : [];
        $tunjanganPajak = 0;
        for ($pass = 0; $pass < 3; $pass++) {
            $pph = self::hitungPphTer($brutoPajak + $tunjanganPajak, $kategori, $barisTer);
            if ($pph === $tunjanganPajak) {
                break;
            }
            $tunjanganPajak = $pph;
        }
        $pphTer = $tunjanganPajak;

        // Ruling: BPJS wage = pokok + BPJS-liable allowances only; overtime,
        // THR, rapel, claims, and the tax allowance are excluded.
        $upahBpjs = $pokok + $upahTunjangan;
        $tabel = ($pengaturan['bpjsAktif'] ?? false) === true
            ? HrisPayrollTabel::tabelBpjs($pengaturan, $tahun)
            : [];
        $bpjsKaryawan = self::hitungBpjsKaryawan($upahBpjs, $tabel);
        $bpjsPerusahaan = self::hitungBpjsPerusahaan($upahBpjs, $tabel);

        // Attendance (E2): hadir already excludes alpa/sakit days, so the
        // workday proration above is the single wage mechanism (no per-day
        // wage cut here). Probation adds configured fines on top: per telat
        // event, per alpa day.
        $denda = $pengaturan['dendaProbation'] ?? [];
        $probation = (($hadir['statusKaryawan'] ?? $struktur['statusKaryawan'] ?? 'tetap') === 'probation')
            && (($denda['aktif'] ?? true) === true);
        $dendaTelat = $probation
            ? self::rupiah((float) ($hadir['telatKali'] ?? 0)) * (int) ($denda['telatPerKejadian'] ?? 0)
            : 0;
        $dendaAlpa = $probation
            ? self::rupiah((float) ($hadir['alpaHari'] ?? 0)) * (int) ($denda['alpaPerHari'] ?? 0)
            : 0;

        $total = $pokok + $tunjanganJabatan + $transportMakan + $tunjanganKehadiran
            + $lembur + $thr + $rapel + $tunjanganPajak + $klaim + $tambahan
            - $bpjsKaryawan['total'] - $dendaTelat - $dendaAlpa - $potonganLain;

        return [
            'pokok' => $pokok,
            'tunjanganJabatan' => $tunjanganJabatan,
            'transportMakan' => $transportMakan,
            'tunjanganKehadiran' => $tunjanganKehadiran,
            'lembur' => $lembur,
            'thr' => $thr,
            'rapel' => $rapel,
            'tunjanganPajak' => $tunjanganPajak,
            'klaim' => $klaim,
            'tambahan' => $tambahan,
            'potonganLain' => $potonganLain,
            'brutoPajak' => $brutoPajak,
            'upahBpjs' => $upahBpjs,
            'pphTer' => $pphTer,
            'bpjsKaryawan' => $bpjsKaryawan,
            'bpjsPerusahaan' => $bpjsPerusahaan,
            'dendaTelat' => $dendaTelat,
            'dendaAlpa' => $dendaAlpa,
            'thp' => self::bulatkan($total, (string) ($pengaturan['pembulatan'] ?? 'ratusan')),
            'adalahDesember' => self::adalahBulanDesember($bulan),
            'faktorProrata' => $faktorProrata,
        ];
    }

    private static function rupiah(int|float $n): int
    {
        return (int) round(max(0, $n));
    }

    private static function persen(int|float $upah, int|float $persen): int
    {
        return (int) round((max(0, $upah) * $persen) / 100);
    }
}
