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
        // Workday proration (E2): paid fraction of scheduled days.
        $hariKerja = max(0, (float) ($hadir['hariKerja'] ?? $hadir['hari_kerja'] ?? 0));
        $hadirHari = (float) ($hadir['hadir'] ?? 0);
        $prorataHari = $hadir['prorataHari'] ?? $hadir['prorata_hari'] ?? $hadirHari;
        $hariDibayar = min(max(0, (float) $prorataHari), $hariKerja);
        $faktorProrata = $hariKerja > 0 ? $hariDibayar / $hariKerja : 0.0;

        $pokokPenuh = max(0, (float) ($struktur['pokok'] ?? 0));
        $pokok = self::rupiah($pokokPenuh * $faktorProrata);

        // Catalog of components for dibayar_saat
        $katalog = [];
        foreach ($pengaturan['komponenGaji'] ?? [] as $k) {
            if (is_array($k) && isset($k['kode'])) {
                $katalog[(string) $k['kode']] = (array) ($k['dibayar_saat'] ?? []);
            }
        }
        $bawaanDibayarSaat = [
            'jabatan' => ['cuti', 'ph', 'izin_dibayar'],
            'transport' => ['cuti', 'ph', 'izin_dibayar'],
            'kehadiran' => ['cuti', 'ph', 'izin_dibayar'],
            'kesehatan' => ['cuti', 'ph', 'izin_dibayar'],
            'project' => ['cuti', 'ph', 'izin_dibayar'],
            'kerajinan' => [],
        ];

        // Normalise allowance rows: new array shape, or legacy 4-bucket keys
        $daftarTunjangan = [];
        if (isset($struktur['tunjangan']) && is_array($struktur['tunjangan'])) {
            $daftarTunjangan = $struktur['tunjangan'];
        } elseif (isset($struktur['komponen']) && is_array($struktur['komponen'])) {
            $daftarTunjangan = $struktur['komponen'];
        }

        $ember = [
            'tunjanganJabatan' => ['nilai' => 0.0, 'kenaPajak' => false, 'kenaBpjs' => false, 'ada' => false],
            'tunjanganTransport' => ['nilai' => 0.0, 'kenaPajak' => false, 'kenaBpjs' => false, 'ada' => false],
            'tunjanganMakan' => ['nilai' => 0.0, 'kenaPajak' => false, 'kenaBpjs' => false, 'ada' => false],
            'tunjanganKehadiran' => ['nilai' => 0.0, 'kenaPajak' => false, 'kenaBpjs' => false, 'ada' => false],
        ];

        $sudahAdaEmber = false;
        foreach (['tunjanganJabatan', 'tunjanganTransport', 'tunjanganMakan', 'tunjanganKehadiran'] as $ek) {
            if (isset($struktur[$ek]) && is_array($struktur[$ek])) {
                $sudahAdaEmber = true;
                $ember[$ek]['ada'] = true;
                $ember[$ek]['nilai'] = (float) ($struktur[$ek]['nilai'] ?? 0);
                $ember[$ek]['kenaPajak'] = (bool) ($struktur[$ek]['kenaPajak'] ?? true);
                $ember[$ek]['kenaBpjs'] = (bool) ($struktur[$ek]['kenaBpjs'] ?? true);
            }
        }

        $barisBerkode = [];
        $adaBaris = false;
        foreach ($daftarTunjangan as $t) {
            if (! is_array($t)) {
                continue;
            }
            $adaBaris = true;
            $punyaKode = isset($t['kode']) && trim((string) $t['kode']) !== '';
            if ($punyaKode) {
                $barisBerkode[] = $t;
                $kode = mb_strtolower(trim((string) $t['kode']));
                if ($kode === 'makan') {
                    $ember['tunjanganMakan']['kenaPajak'] = $ember['tunjanganMakan']['kenaPajak'] || (bool) ($t['kena_pajak'] ?? $t['kenaPajak'] ?? true);
                    $ember['tunjanganMakan']['kenaBpjs'] = $ember['tunjanganMakan']['kenaBpjs'] || (bool) ($t['kena_bpjs'] ?? $t['kenaBpjs'] ?? true);
                }
            } else {
                $k = self::emberUntuk((string) ($t['nama'] ?? ''));
                $ember[$k]['ada'] = true;
                if (! $sudahAdaEmber) {
                    $nominal = max(0, (float) ($t['nominal'] ?? $t['nilai'] ?? 0));
                    $ember[$k]['nilai'] += $nominal;
                    $ember[$k]['kenaPajak'] = $ember[$k]['kenaPajak'] || (bool) ($t['kena_pajak'] ?? $t['kenaPajak'] ?? true);
                    $ember[$k]['kenaBpjs'] = $ember[$k]['kenaBpjs'] || (bool) ($t['kena_bpjs'] ?? $t['kenaBpjs'] ?? true);
                }
            }
        }

        // If no allowance rows existed at all, default buckets to tax/bpjs compliant true
        if (! $adaBaris && ! $sudahAdaEmber) {
            foreach ($ember as $k => $v) {
                $ember[$k]['kenaPajak'] = true;
                $ember[$k]['kenaBpjs'] = true;
            }
        }

        $skala = fn (array $k): int => self::rupiah(max(0, (float) ($k['nilai'] ?? 0)) * $faktorProrata);

        $legacyJabatan = $skala($ember['tunjanganJabatan']);
        $legacyTransport = $skala($ember['tunjanganTransport']);
        $legacyMakan = $skala($ember['tunjanganMakan']);
        $legacyKehadiran = $skala($ember['tunjanganKehadiran']);

        $pajak = fn (array $k): int => ($k['kenaPajak'] ?? true) ? $skala($k) : 0;
        $bpjs = fn (array $k): int => ($k['kenaBpjs'] ?? true) ? $skala($k) : 0;

        $brutoTunjangan = $pajak($ember['tunjanganJabatan'])
            + $pajak($ember['tunjanganTransport'])
            + $pajak($ember['tunjanganMakan'])
            + $pajak($ember['tunjanganKehadiran']);

        $upahTunjangan = $bpjs($ember['tunjanganJabatan'])
            + $bpjs($ember['tunjanganTransport'])
            + $bpjs($ember['tunjanganMakan'])
            + $bpjs($ember['tunjanganKehadiran']);

        $komponenKeluar = [];

        if ($ember['tunjanganJabatan']['ada'] || $ember['tunjanganJabatan']['nilai'] > 0) {
            $komponenKeluar[] = [
                'kode' => 'jabatan',
                'nama' => 'Tunjangan Jabatan',
                'nilai' => $legacyJabatan,
            ];
        }
        if ($ember['tunjanganTransport']['ada'] || $ember['tunjanganTransport']['nilai'] > 0) {
            $komponenKeluar[] = [
                'kode' => 'transport',
                'nama' => 'Tunjangan Transport',
                'nilai' => $legacyTransport,
            ];
        }
        if ($ember['tunjanganKehadiran']['ada'] || $ember['tunjanganKehadiran']['nilai'] > 0) {
            $komponenKeluar[] = [
                'kode' => 'kehadiran',
                'nama' => 'Tunjangan Kehadiran',
                'nilai' => $legacyKehadiran,
            ];
        }
        if ($ember['tunjanganMakan']['ada'] || $ember['tunjanganMakan']['nilai'] > 0) {
            $komponenKeluar[] = [
                'kode' => 'makan',
                'nama' => 'Uang Makan',
                'nilai' => $legacyMakan,
            ];
        }

        $sumber = (string) ($hadir['sumber'] ?? ($hadir['rincian'] ?? null ? 'absensi' : 'bawaan'));
        $hariManual = (bool) ($hadir['hari_manual'] ?? $hadir['hariManual'] ?? $hadir['prorata_hari_manual'] ?? $hadir['prorataHariManual'] ?? false);
        $rincian = is_array($hadir['rincian'] ?? null) ? $hadir['rincian'] : [];

        $pakaiFaktorRata = $rincian === []
            || in_array($sumber, ['keluar', 'bawaan'], true)
            || $hariManual;

        $cuti = (float) ($rincian['cuti'] ?? 0);
        $ph = (float) ($rincian['ph'] ?? 0);
        $izinDibayar = (float) ($rincian['izin_dibayar'] ?? 0);

        $gajiSebulan = $pokokPenuh
            + $ember['tunjanganJabatan']['nilai']
            + $ember['tunjanganTransport']['nilai']
            + $ember['tunjanganMakan']['nilai']
            + $ember['tunjanganKehadiran']['nilai'];

        $codedJabatanSum = 0;
        $codedTransportSum = 0;
        $codedKehadiranSum = 0;

        $adaCodedMakan = false;
        $codedMakanKenaPajak = false;
        $codedMakanKenaBpjs = false;

        foreach ($barisBerkode as $t) {
            $nama = (string) ($t['nama'] ?? '');
            $nominal = max(0, (float) ($t['nominal'] ?? $t['nilai'] ?? 0));
            $kode = mb_strtolower(trim((string) $t['kode']));
            $kenaPajak = (bool) ($t['kena_pajak'] ?? $t['kenaPajak'] ?? true);
            $kenaBpjs = (bool) ($t['kena_bpjs'] ?? $t['kenaBpjs'] ?? true);

            if ($kode === 'makan') {
                $adaCodedMakan = true;
                $codedMakanKenaPajak = $kenaPajak;
                $codedMakanKenaBpjs = $kenaBpjs;

                continue;
            }

            $gajiSebulan += $nominal;

            if ($pakaiFaktorRata) {
                $faktorKomponen = $faktorProrata;
            } else {
                $dibayarSaat = (array) ($katalog[$kode] ?? $bawaanDibayarSaat[$kode] ?? ['cuti', 'ph', 'izin_dibayar']);
                $hariTidakDibayar = 0.0;
                if (! in_array('cuti', $dibayarSaat, true)) {
                    $hariTidakDibayar += $cuti;
                }
                if (! in_array('ph', $dibayarSaat, true)) {
                    $hariTidakDibayar += $ph;
                }
                if (! in_array('izin_dibayar', $dibayarSaat, true)) {
                    $hariTidakDibayar += $izinDibayar;
                }
                $hariKomponen = max(0.0, $hariDibayar - $hariTidakDibayar);
                $faktorKomponen = $hariKerja > 0 ? min($hariKomponen, $hariKerja) / $hariKerja : 0.0;
            }

            $nilai = self::rupiah($nominal * $faktorKomponen);

            $komponenKeluar[] = [
                'kode' => $kode,
                'nama' => $nama,
                'nilai' => $nilai,
            ];

            if ($kode === 'transport') {
                $codedTransportSum += $nilai;
            } elseif ($kode === 'kehadiran') {
                $codedKehadiranSum += $nilai;
            } else {
                $codedJabatanSum += $nilai;
            }

            if ($kenaPajak) {
                $brutoTunjangan += $nilai;
            }
            if ($kenaBpjs) {
                $upahTunjangan += $nilai;
            }
        }

        $uangMakan = self::rupiah((float) ($hadir['uangMakan'] ?? 0));

        if ($adaCodedMakan) {
            $makanKenaPajak = $codedMakanKenaPajak;
            $makanKenaBpjs = $codedMakanKenaBpjs;
        } else {
            $makanKenaPajak = (bool) $ember['tunjanganMakan']['kenaPajak'];
            $makanKenaBpjs = (bool) $ember['tunjanganMakan']['kenaBpjs'];
        }

        if ($makanKenaPajak) {
            $brutoTunjangan += $uangMakan;
        }
        if ($makanKenaBpjs) {
            $upahTunjangan += $uangMakan;
        }

        $tunjanganJabatan = $legacyJabatan + $codedJabatanSum;
        $transportMakan = $legacyTransport + $legacyMakan + $codedTransportSum + $uangMakan;
        $tunjanganKehadiran = $legacyKehadiran + $codedKehadiranSum;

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
            'komponen' => $komponenKeluar,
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

    public static function kodeEmberDariNama(string $nama): string
    {
        $ember = self::emberUntuk($nama);

        return match ($ember) {
            'tunjanganTransport' => 'transport',
            'tunjanganMakan' => 'makan',
            'tunjanganKehadiran' => 'kehadiran',
            default => 'jabatan',
        };
    }

    public static function emberUntuk(string $nama): string
    {
        $n = mb_strtolower($nama);
        if (str_contains($n, 'jabat')) {
            return 'tunjanganJabatan';
        }
        if (str_contains($n, 'makan') || str_contains($n, 'meal') || str_contains($n, 'konsumsi')) {
            return 'tunjanganMakan';
        }
        if (str_contains($n, 'hadir')) {
            return 'tunjanganKehadiran';
        }
        if (str_contains($n, 'transport') || str_contains($n, 'bbm')
            || str_contains($n, 'bensin') || str_contains($n, 'parkir') || str_contains($n, 'dinas')) {
            return 'tunjanganTransport';
        }

        return 'tunjanganJabatan';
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
