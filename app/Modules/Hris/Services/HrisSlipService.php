<?php

declare(strict_types=1);

namespace App\Modules\Hris\Services;

use App\Modules\Jadwal\Services\JadwalService;
use App\Support\Teks;
use DateTime;
use DateTimeZone;
use Dompdf\Dompdf;
use Dompdf\Options;

/**
 * Payslip ESS + payroll report (Task 6): thin readers over the frozen Task 5
 * snapshots — this service owns no money keys, it only gates and shapes.
 *
 *   slip    every user opens their own row; HR and Finance may open anyone's
 *           (payroll for a person who already left still needs a slip), others
 *           asking for another id get 403; a missing month or row reads null
 *           instead of guessing a name.
 *   laporan HR-only month report: division exact-match filter, unmapped
 *           users under "—", row totals via the run service so signed rapel
 *           and slip bonus stay covered.
 *
 * Opening either is audited with ids only, never rupiah nominals.
 */
final class HrisSlipService
{
    public function __construct(
        private readonly HrisPayrollRunService $run,
        private readonly HrisLingkup $lingkup,
        private readonly HrisAuditService $audit,
        private readonly JadwalService $jadwal,
    ) {}

    /**
     * Frozen slip of the caller, or of anyone when the caller is HR/Finance
     * (they handle payroll for people who may already have left). Anyone
     * else asking for another user_id is refused (403) — no peeking.
     */
    public function slip(array $me, string $bulan, ?string $userId): ?array
    {
        $bulan = HrisPayrollRunService::bulanValid($bulan);
        $saya = trim((string) ($me['id'] ?? ''));
        $uid = ($userId !== null && trim($userId) !== '') ? trim($userId) : $saya;
        if ($saya === '') {
            throw new HrisError('forbidden', 'Slip hanya bisa dibuka pemiliknya.', 403);
        }
        if ($uid !== $saya && ! $this->lingkup->isHr($me) && ! $this->lingkup->isFinance($me)) {
            throw new HrisError('forbidden', 'Slip hanya bisa dibuka pemiliknya.', 403);
        }
        $isi = $this->run->slipBeku($bulan, $uid);
        $this->audit->record(Teks::s($me['name'] ?? ''), 'slip_dibuka',
            'hris_payroll_slip', $bulan, ['bulan' => $bulan, 'user_id' => $uid]);

        return $isi;
    }

    /**
     * Month report over the frozen snapshot. HR or Finance; exact division
     * filter, users outside the roster map to "—".
     */
    public function laporan(array $me, string $bulan, ?string $divisi): array
    {
        $this->lingkup->assertHrAtauFinance($me, 'Laporan payroll');
        $bulan = HrisPayrollRunService::bulanValid($bulan);
        $filter = ($divisi !== null && trim($divisi) !== '') ? trim($divisi) : null;
        $peta = $this->petaDivisi();

        $baris = [];
        $total = 0;
        foreach ($this->run->daftarSlipBeku($bulan) as $row) {
            $uid = $row['user_id'];
            // A Talenta import has no HRIS user behind it, so the row names its own division.
            $asal = ($row['isi']['sumber'] ?? '') === HrisGajiTalentaService::SUMBER
                ? (string) ($row['isi']['divisi'] ?? '—') : ($peta[$uid] ?? '—');
            if ($filter !== null && $asal !== $filter) {
                continue;
            }
            $t = HrisPayrollRunService::totalLaporan($row['isi']);
            $baris[] = ['user_id' => $uid,
                'nama' => (string) ($row['isi']['nama'] ?? $uid),
                'divisi' => $asal, 'total' => $t];
            $total += $t;
        }
        usort($baris, fn ($a, $b) => strcmp((string) $a['user_id'], (string) $b['user_id']));

        $this->audit->record(Teks::s($me['name'] ?? ''), 'laporan_dibuka',
            'hris_payroll_run', $bulan, ['bulan' => $bulan, 'divisi' => $filter ?? '']);

        return ['bulan' => $bulan, 'divisi' => $filter, 'baris' => $baris,
            'jumlah_orang' => count($baris), 'total' => $total];
    }

    /** @return array<string,string> user_id → exact division name */
    private function petaDivisi(): array
    {
        $out = [];
        try {
            foreach ($this->jadwal->rosterWithDivisi() as $r) {
                $r = (array) $r;
                $uid = trim((string) ($r['id'] ?? $r['user_id'] ?? ''));
                if ($uid === '') {
                    continue;
                }
                $div = trim((string) ($r['divisi'] ?? ''));
                $out[$uid] = $div !== '' ? $div : '—';
            }
        } catch (\Throwable) {
            // Unreadable roster: everyone reports as unmapped.
        }

        return $out;
    }

    private const BULAN = [
        1 => 'Januari', 'Februari', 'Maret', 'April', 'Mei', 'Juni',
        'Juli', 'Agustus', 'September', 'Oktober', 'November', 'Desember',
    ];

    /** Rupiah format: Rp1.234.000 or -Rp100.000 (no space). */
    public static function rupiah(int|float $n): string
    {
        $prefix = $n < 0 ? '-Rp' : 'Rp';

        return $prefix.number_format(abs($n), 0, ',', '.');
    }

    /**
     * Format number: integers as integer string (e.g. 26), fractions with comma (e.g. 25,5),
     * never trailing zeros like 26.0 or 25.5.
     */
    public static function formatAngka(int|float $n): string
    {
        $f = (float) $n;
        if (abs($f - round($f)) < 1e-6) {
            return (string) ((int) round($f));
        }

        $formatted = number_format($f, 2, ',', '.');

        return rtrim(rtrim($formatted, '0'), ',');
    }

    public static function formatJam(int|float $jam): string
    {
        return self::formatAngka($jam);
    }

    public static function labelBulan(string $ym): string
    {
        $p = explode('-', $ym);
        $bln = (int) ($p[1] ?? 0);

        return (self::BULAN[$bln] ?? $ym).' '.($p[0] ?? '');
    }

    /** 2026-11-22 as "22 November 2026". */
    public static function labelTanggal(string $ymd): string
    {
        $p = explode('-', $ymd);

        return (int) ($p[2] ?? 0).' '.(self::BULAN[(int) ($p[1] ?? 0)] ?? $ymd).' '.($p[0] ?? '');
    }

    public static function labelBulanKapital(string $ym): string
    {
        return mb_strtoupper(self::labelBulan($ym), 'UTF-8');
    }

    public static function terbilang(int $angka): string
    {
        if ($angka === 0) {
            return 'Nol Rupiah';
        }
        $satuan = ['', 'Satu', 'Dua', 'Tiga', 'Empat', 'Lima', 'Enam', 'Tujuh', 'Delapan', 'Sembilan', 'Sepuluh', 'Sebelas'];

        $baca = function (int $n) use (&$baca, $satuan): string {
            if ($n < 12) {
                return $satuan[$n];
            }
            if ($n < 20) {
                return $baca($n - 10).' Belas';
            }
            if ($n < 100) {
                $sisa = $n % 10;

                return $baca((int) ($n / 10)).' Puluh'.($sisa ? ' '.$baca($sisa) : '');
            }
            if ($n < 200) {
                return 'Seratus'.($n > 100 ? ' '.$baca($n - 100) : '');
            }
            if ($n < 1000) {
                $sisa = $n % 100;

                return $baca((int) ($n / 100)).' Ratus'.($sisa ? ' '.$baca($sisa) : '');
            }
            if ($n < 2000) {
                return 'Seribu'.($n > 1000 ? ' '.$baca($n - 1000) : '');
            }
            if ($n < 1000000) {
                $sisa = $n % 1000;

                return $baca((int) ($n / 1000)).' Ribu'.($sisa ? ' '.$baca($sisa) : '');
            }
            if ($n < 1000000000) {
                $sisa = $n % 1000000;

                return $baca((int) ($n / 1000000)).' Juta'.($sisa ? ' '.$baca($sisa) : '');
            }
            if ($n < 1000000000000) {
                $sisa = $n % 1000000000;

                return $baca((int) ($n / 1000000000)).' Miliar'.($sisa ? ' '.$baca($sisa) : '');
            }

            return (string) $n;
        };

        $hasil = $baca(abs($angka));

        return ($angka < 0 ? 'Minus ' : '').trim($hasil).' Rupiah';
    }

    /**
     * Download frozen payslip as PDF bytes. Same access gates as slip().
     * Audited as slip_diunduh (ids only, never rupiah nominals).
     * Missing slip throws 404 not_found.
     */
    public function pdf(array $me, string $bulan, ?string $userId): string
    {
        $bulan = HrisPayrollRunService::bulanValid($bulan);
        $saya = trim((string) ($me['id'] ?? ''));
        $uid = ($userId !== null && trim($userId) !== '') ? trim($userId) : $saya;
        if ($saya === '') {
            throw new HrisError('forbidden', 'Slip hanya bisa dibuka pemiliknya.', 403);
        }
        if ($uid !== $saya && ! $this->lingkup->isHr($me) && ! $this->lingkup->isFinance($me)) {
            throw new HrisError('forbidden', 'Slip hanya bisa dibuka pemiliknya.', 403);
        }
        $isi = $this->run->slipBeku($bulan, $uid);
        if ($isi === null) {
            throw new HrisError('not_found', 'Slip gaji tidak ditemukan.', 404);
        }
        $this->audit->record(Teks::s($me['name'] ?? ''), 'slip_diunduh',
            'hris_payroll_slip', $bulan, ['bulan' => $bulan, 'user_id' => $uid]);

        return $this->buatPdfSlip($isi, $bulan);
    }

    /**
     * Build the frozen payslip A4 portrait PDF bytes using dompdf.
     */
    public function buatPdfSlip(array $isi, string $bulan): string
    {
        $html = $this->htmlSlip($isi, $bulan);

        $opt = new Options;
        $opt->set('defaultFont', 'DejaVu Sans');
        $opt->set('isRemoteEnabled', false);
        $opt->set('isFontSubsettingEnabled', true);
        $opt->set('dpi', 96);
        $opt->set('defaultMediaType', 'print');
        $dompdf = new Dompdf($opt);
        $dompdf->setPaper('A4', 'portrait');
        $dompdf->loadHtml($html, 'UTF-8');
        $dompdf->render();

        return (string) $dompdf->output();
    }

    /** The payslip page as HTML, from the frozen row only. */
    public function htmlSlip(array $isi, string $bulan): string
    {
        $logoPath = resource_path('hris/mark.jpg');
        $logo = '';
        if (is_file($logoPath)) {
            $logo = 'data:image/jpeg;base64,'.base64_encode((string) file_get_contents($logoPath));
        }

        $nama = (string) ($isi['nama'] ?? $isi['user_id'] ?? '');
        $jabatan = trim((string) ($isi['jabatan'] ?? ''));
        $divisi = trim((string) ($isi['divisi'] ?? ''));
        $posisiParts = array_filter([$jabatan, $divisi], fn ($s) => $s !== '');
        $posisiTeks = implode(' · ', $posisiParts);

        $pokok = (int) ($isi['pokok'] ?? 0);
        $tunjanganJabatan = (int) ($isi['tunjangan_jabatan'] ?? 0);
        $transportMakan = (int) ($isi['transport_makan'] ?? 0);
        $tunjanganKehadiran = (int) ($isi['tunjangan_kehadiran'] ?? 0);
        $lembur = (int) ($isi['lembur'] ?? 0);
        $lemburJam = (float) ($isi['lembur_jam'] ?? 0);
        $klaim = (int) ($isi['klaim'] ?? 0);
        $thr = (int) ($isi['thr'] ?? 0);
        $tunjanganPajak = (int) ($isi['tunjangan_pajak'] ?? 0);
        $rapel = (int) ($isi['rapel'] ?? 0);
        $bonus = (int) ($isi['bonus'] ?? 0);

        $daftarTambahan = [];
        $totalTambahan = 0;
        if (is_array($isi['tambahan'] ?? null)) {
            foreach ($isi['tambahan'] as $tb) {
                $nom = (int) ($tb['nominal'] ?? 0);
                if ($nom > 0) {
                    $daftarTambahan[] = [
                        'nama' => (string) ($tb['nama'] ?? 'Bonus'),
                        'nominal' => $nom,
                        'rupiah' => self::rupiah($nom),
                    ];
                    $totalTambahan += $nom;
                }
            }
        } elseif (is_numeric($isi['tambahan'] ?? null) && (int) $isi['tambahan'] > 0) {
            $nom = (int) $isi['tambahan'];
            $daftarTambahan[] = [
                'nama' => 'Tambahan',
                'nominal' => $nom,
                'rupiah' => self::rupiah($nom),
            ];
            $totalTambahan += $nom;
        }
        if ($daftarTambahan === [] && (int) ($isi['total_tambahan'] ?? 0) > 0) {
            $nom = (int) $isi['total_tambahan'];
            $daftarTambahan[] = [
                'nama' => 'Tambahan',
                'nominal' => $nom,
                'rupiah' => self::rupiah($nom),
            ];
            $totalTambahan += $nom;
        }

        $adaKomponen = isset($isi['komponen']) && is_array($isi['komponen']) && count($isi['komponen']) > 0;
        $daftarKomponen = [];
        $totalKomponen = 0;
        $uangMakan = (int) ($isi['uang_makan'] ?? 0);

        if ($adaKomponen) {
            foreach ($isi['komponen'] as $k) {
                $nom = (int) ($k['nilai'] ?? 0);
                if ($nom > 0) {
                    $daftarKomponen[] = [
                        'nama' => (string) ($k['nama'] ?? 'Tunjangan'),
                        'nominal' => $nom,
                        'rupiah' => self::rupiah($nom),
                    ];
                }
                $totalKomponen += $nom;
            }
            $subtotalKotor = $pokok + $totalKomponen + $uangMakan
                + $lembur + $klaim + $thr + $tunjanganPajak + $totalTambahan + $bonus + $rapel;
        } else {
            $subtotalKotor = $pokok + $tunjanganJabatan + $transportMakan + $tunjanganKehadiran
                + $lembur + $klaim + $thr + $tunjanganPajak + $totalTambahan + $bonus + $rapel;
        }

        // Deductions
        $pphTer = (int) ($isi['pph_ter'] ?? 0);
        $bpjsKaryawan = is_array($isi['bpjs_karyawan'] ?? null) ? $isi['bpjs_karyawan'] : [];
        $bpjsKesehatan = (int) ($bpjsKaryawan['kesehatan'] ?? 0);
        $bpjsKetenagakerjaan = (int) (($bpjsKaryawan['jht'] ?? 0) + ($bpjsKaryawan['jp'] ?? 0));
        $bpjsLain = 0;
        if (! empty($bpjsKaryawan)) {
            $bpjsTotal = isset($bpjsKaryawan['total']) ? (int) $bpjsKaryawan['total'] : ($bpjsKesehatan + $bpjsKetenagakerjaan);
            if ($bpjsTotal > ($bpjsKesehatan + $bpjsKetenagakerjaan)) {
                $bpjsLain = $bpjsTotal - ($bpjsKesehatan + $bpjsKetenagakerjaan);
            }
        } elseif (is_numeric($isi['bpjs_karyawan'] ?? null) && (int) $isi['bpjs_karyawan'] > 0) {
            $bpjsLain = (int) $isi['bpjs_karyawan'];
        }

        $dendaTelat = (int) ($isi['denda_telat'] ?? 0);
        $dendaAlpa = (int) ($isi['denda_alpa'] ?? 0);
        $dendaLain = 0;
        if ($dendaTelat === 0 && $dendaAlpa === 0 && isset($isi['denda']) && (int) $isi['denda'] > 0) {
            $dendaLain = (int) $isi['denda'];
        }

        $daftarPotonganLain = [];
        $totalPotonganLain = 0;
        if (is_array($isi['potongan_lain'] ?? null)) {
            foreach ($isi['potongan_lain'] as $pt) {
                $nom = (int) ($pt['nominal'] ?? 0);
                if ($nom > 0) {
                    $daftarPotonganLain[] = [
                        'nama' => (string) ($pt['nama'] ?? 'Potongan'),
                        'nominal' => $nom,
                        'rupiah' => self::rupiah($nom),
                    ];
                    $totalPotonganLain += $nom;
                }
            }
        } elseif (is_numeric($isi['potongan_lain'] ?? null) && (int) $isi['potongan_lain'] > 0) {
            $nom = (int) $isi['potongan_lain'];
            $daftarPotonganLain[] = [
                'nama' => 'Potongan Lain',
                'nominal' => $nom,
                'rupiah' => self::rupiah($nom),
            ];
            $totalPotonganLain += $nom;
        }
        if ($daftarPotonganLain === [] && (int) ($isi['total_potongan_lain'] ?? 0) > 0) {
            $nom = (int) $isi['total_potongan_lain'];
            $daftarPotonganLain[] = [
                'nama' => 'Potongan Lain',
                'nominal' => $nom,
                'rupiah' => self::rupiah($nom),
            ];
            $totalPotonganLain += $nom;
        }

        $totalPotongan = $pphTer + $bpjsKesehatan + $bpjsKetenagakerjaan + $bpjsLain
            + $dendaTelat + $dendaAlpa + $dendaLain + $totalPotonganLain;

        // Frozen THP: always use $isi['thp'] when present without computed fallback
        $thp = array_key_exists('thp', $isi) && $isi['thp'] !== null
            ? (int) $isi['thp']
            : ($subtotalKotor - $totalPotongan);

        // Adjust display kotor with rounding difference so kotor - potongan always equals thp
        $pembulatan = $thp - ($subtotalKotor - $totalPotongan);
        $totalKotor = $subtotalKotor + $pembulatan;

        $dt = new DateTime('now', new DateTimeZone('Asia/Jakarta'));
        $waktuCetak = $dt->format('d M Y H.i').' WIB';

        $hariKerja = array_key_exists('hari_kerja', $isi) && $isi['hari_kerja'] !== null
            ? (float) $isi['hari_kerja']
            : null;
        $hariKerjaTeks = $hariKerja !== null ? self::formatAngka($hariKerja) : null;

        $hadir = (float) ($isi['hadir'] ?? 0);
        $hadirTeks = self::formatAngka($hadir);

        $lemburJamTeks = self::formatJam($lemburJam);

        $html = view('hris.slip-gaji', [
            'logo' => $logo,
            'nama' => $nama,
            'posisiTeks' => $posisiTeks,
            'masaKerjaBulan' => (int) ($isi['masa_kerja_bulan'] ?? 0),
            'labelBulan' => self::labelBulan($bulan),
            'labelBulanKapital' => self::labelBulanKapital($bulan),
            'bank_nama' => (string) ($isi['bank_nama'] ?? ''),
            'bank_no' => (string) ($isi['bank_no'] ?? ''),
            'thp' => $thp,
            'thpRupiah' => self::rupiah($thp),
            'terbilang' => self::terbilang($thp),
            'totalKotor' => $totalKotor,
            'totalKotorRupiah' => self::rupiah($totalKotor),
            'totalPotongan' => $totalPotongan,
            'totalPotonganRupiah' => self::rupiah($totalPotongan),
            // Attendance summary
            'hariKerja' => $hariKerja,
            'hariKerjaTeks' => $hariKerjaTeks,
            'hadir' => $hadir,
            'hadirTeks' => $hadirTeks,
            'hariMakan' => (int) ($isi['hari_makan'] ?? 0),
            'lemburJam' => $lemburJam,
            'lemburJamTeks' => $lemburJamTeks,
            'telatKali' => (int) ($isi['telat_kali'] ?? 0),
            'alpaHari' => (int) ($isi['alpa_hari'] ?? 0),
            // Earnings
            'keteranganPergantian' => is_array($isi['pergantian_gaji'] ?? null) && ($isi['pergantian_gaji']['tanggal'] ?? '') !== ''
                ? 'Gaji berubah mulai '.self::labelTanggal((string) $isi['pergantian_gaji']['tanggal'])
                : null,
            'adaKomponen' => $adaKomponen,
            'daftarKomponen' => $daftarKomponen,
            'uangMakan' => $uangMakan,
            'uangMakanRupiah' => self::rupiah($uangMakan),
            'pokok' => $pokok,
            'pokokRupiah' => self::rupiah($pokok),
            'tunjanganJabatan' => $tunjanganJabatan,
            'tunjanganJabatanRupiah' => self::rupiah($tunjanganJabatan),
            'transportMakan' => $transportMakan,
            'transportMakanRupiah' => self::rupiah($transportMakan),
            'tunjanganKehadiran' => $tunjanganKehadiran,
            'tunjanganKehadiranRupiah' => self::rupiah($tunjanganKehadiran),
            'lembur' => $lembur,
            'lemburRupiah' => self::rupiah($lembur),
            'klaim' => $klaim,
            'klaimRupiah' => self::rupiah($klaim),
            'thr' => $thr,
            'thrRupiah' => self::rupiah($thr),
            'tunjanganPajak' => $tunjanganPajak,
            'tunjanganPajakRupiah' => self::rupiah($tunjanganPajak),
            'rapel' => $rapel,
            'rapelRupiah' => self::rupiah($rapel),
            'bonus' => $bonus,
            'bonusRupiah' => self::rupiah($bonus),
            'daftarTambahan' => $daftarTambahan,
            'pembulatan' => $pembulatan,
            'pembulatanRupiah' => self::rupiah($pembulatan),
            // Deductions
            'pphTer' => $pphTer,
            'pphTerRupiah' => self::rupiah($pphTer),
            'bpjsKesehatan' => $bpjsKesehatan,
            'bpjsKesehatanRupiah' => self::rupiah($bpjsKesehatan),
            'bpjsKetenagakerjaan' => $bpjsKetenagakerjaan,
            'bpjsKetenagakerjaanRupiah' => self::rupiah($bpjsKetenagakerjaan),
            'bpjsLain' => $bpjsLain,
            'bpjsLainRupiah' => self::rupiah($bpjsLain),
            'dendaTelat' => $dendaTelat,
            'dendaTelatRupiah' => self::rupiah($dendaTelat),
            'dendaAlpa' => $dendaAlpa,
            'dendaAlpaRupiah' => self::rupiah($dendaAlpa),
            'dendaLain' => $dendaLain,
            'dendaLainRupiah' => self::rupiah($dendaLain),
            'daftarPotonganLain' => $daftarPotonganLain,
            'waktuCetak' => $waktuCetak,
        ])->render();

        return $html;
    }
}
