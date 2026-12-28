<?php

declare(strict_types=1);

namespace App\Modules\Hris\Services;

use App\Modules\Hris\Models\HrisPayrollRun;
use App\Modules\Hris\Models\HrisPayrollSlip;
use App\Support\Teks;
use Carbon\Carbon;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Salaries paid through Talenta before HRIS payroll started, read from its
 * "Salary Report" workbook and stored as a locked run so the month report can
 * total them.
 *
 * Rows are keyed `talenta-<Employee ID>` and never linked to an HRIS user: many
 * of these people have left, no account is created, and a wrong name match
 * would show someone another person's pay. Attendance is not locked and nothing
 * is recalculated; every row and the grand total must add up before saving.
 */
final class HrisGajiTalentaService
{
    public const SUMBER = 'talenta';

    /** First month HRIS computes itself; an import may not take its place. */
    private const BULAN_AWAL_SISTEM = '2027-01';

    /** Talenta's organization names that differ from the HRIS Divisi. */
    private const DIVISI = ['FOH' => 'Floor'];

    public function __construct(
        private readonly HrisTalentaXlsx $xlsx,
        private readonly HrisLingkup $lingkup,
        private readonly HrisAuditService $audit,
    ) {}

    /** Read the workbook without writing. $bulan null means the month in its title. */
    public function pratinjau(array $me, string $path, ?string $bulan): array
    {
        $this->lingkup->assertHr($me, 'Mengimpor gaji Talenta');
        $data = $this->baca($path);

        return $this->bentuk($data, $bulan ?? $data['periode_berkas']);
    }

    /** Store the month. A month imported before is replaced; a computed one refuses. */
    public function simpan(array $me, string $path, string $bulan): array
    {
        $this->lingkup->assertHr($me, 'Mengimpor gaji Talenta');
        $bulan = HrisPayrollRunService::bulanValid($bulan);
        if ($bulan >= self::BULAN_AWAL_SISTEM || $bulan > Carbon::now('Asia/Jakarta')->format('Y-m')) {
            throw new HrisError('bulan_tidak_bisa_diimpor',
                'Impor hanya untuk bulan yang sudah lewat sebelum Januari 2027.', 422, ['bulan' => $bulan]);
        }
        $data = $this->baca($path);
        $nama = Teks::s($me['name'] ?? '');

        HrisPayrollRun::query()->getConnection()->transaction(function () use ($bulan, $data, $nama): void {
            HrisPayrollRun::query()->firstOrCreate(['bulan' => $bulan],
                ['status' => 'DRAF', 'masukan' => ['sumber' => self::SUMBER]]);
            $run = HrisPayrollRun::query()->where('bulan', $bulan)->lockForUpdate()->firstOrFail();
            if (! self::dariImpor($run)) {
                throw new HrisError('run_sudah_ada', "Gaji {$bulan} sudah disusun di HRIS, jadi tidak bisa ditimpa impor.",
                    409, ['bulan' => $bulan]);
            }
            HrisPayrollSlip::query()->where('run_id', $run->id)->delete();
            foreach ($data['baris'] as $b) {
                HrisPayrollSlip::query()->create(['run_id' => $run->id, 'user_id' => $b['user_id'],
                    'isi' => ['bulan' => $bulan] + $b]);
            }
            $run->fill(['status' => 'TERKUNCI', 'kunci_oleh' => mb_substr('Impor Talenta: '.$nama, 0, 120),
                'masukan' => ['sumber' => self::SUMBER, 'periode_berkas' => $data['periode_berkas']]])->save();
        });
        $this->audit->record($nama, 'gaji_talenta_diimpor', 'hris_payroll_run', $bulan,
            ['bulan' => $bulan, 'baris' => count($data['baris'])]);

        return $this->bentuk($data, $bulan);
    }

    private static function dariImpor(HrisPayrollRun $run): bool
    {
        return is_array($run->masukan) && ($run->masukan['sumber'] ?? '') === self::SUMBER;
    }

    private function bentuk(array $data, string $bulan): array
    {
        $run = HrisPayrollRun::query()->where('bulan', $bulan)->first();

        return ['bulan' => $bulan, 'periode_berkas' => $data['periode_berkas'],
            'tersimpan' => $run === null ? null : (self::dariImpor($run) ? 'impor' : 'sistem'),
            'jumlah_orang' => count($data['baris']),
            'total' => array_sum(array_column($data['baris'], 'thp')),
            'baris' => array_map(fn (array $b) => ['user_id' => $b['user_id'], 'nama' => $b['nama'],
                'jabatan' => $b['jabatan'], 'divisi' => $b['divisi'], 'total' => $b['thp']], $data['baris'])];
    }

    /** @return array{periode_berkas:string, baris:array<int,array<string,mixed>>} */
    private function baca(string $path): array
    {
        try {
            return $this->urai($this->xlsx->lembarPertama($path));
        } catch (RuntimeException $e) {
            throw $e instanceof HrisError ? $e : new HrisError('berkas_tidak_valid', $e->getMessage(), 422);
        }
    }

    private function urai(array $lembar): array
    {
        $periode = '';
        $kepala = null;
        foreach ($lembar as $n => $r) {
            if (preg_match('/^Salary Report (\d{1,2}) (\d{4})$/i', (string) ($r[1] ?? ''), $m) && $m[1] >= 1 && $m[1] <= 12) {
                $periode = sprintf('%04d-%02d', (int) $m[2], (int) $m[1]);
            }
            if (($r[1] ?? '') === 'Employee ID') {
                $kepala = $n;
                break;
            }
        }
        if ($periode === '' || $kepala === null) {
            throw new RuntimeException('Berkas bukan laporan gaji (Salary Report) dari Talenta.');
        }
        $atas = array_map('strval', $lembar[$kepala]);
        $bawah = $lembar[$kepala + 1] ?? [];
        $kolom = function (string $judul) use ($atas): int {
            $c = array_search($judul, $atas, true);
            if ($c === false) {
                throw new RuntimeException("Kolom {$judul} tidak ditemukan di laporan gaji.");
            }

            return (int) $c;
        };
        $cNama = $kolom('Full Name');
        $cJabatan = $kolom('Job Position');
        $cDivisi = $kolom('Organization');
        $cPokok = $kolom('Basic Salary');
        $cTunjangan = $kolom('Total Allowance');
        $cPotongan = $kolom('Total Deduction');
        $cThp = $kolom('Take Home Pay');
        $grup = function (int $dari, int $sampai) use ($bawah): array {
            $out = [];
            for ($c = $dari; $c < $sampai; $c++) {
                $out[$c] = trim((string) ($bawah[$c] ?? '')) ?: 'Lainnya';
            }

            return $out;
        };
        $kolTunjangan = $grup($kolom('Allowance'), $cTunjangan);
        $kolPotongan = $grup($kolom('Deduction'), $cPotongan);

        $baris = [];
        $jumlah = [$cPokok => 0, $cTunjangan => 0, $cPotongan => 0, $cThp => 0];
        $akhir = null;
        foreach ($lembar as $n => $r) {
            if ($n <= $kepala + 1 || array_filter($r, fn ($v) => $v !== '') === []) {
                continue;
            }
            $id = (string) ($r[1] ?? '');
            // The total row spans the text columns, so its figures sit under the same headers.
            if (strtoupper($id) === 'GRAND TOTAL') {
                $akhir = $r;
                break;
            }
            $nama = trim((string) ($r[$cNama] ?? ''));
            if ($id === '' || $nama === '') {
                throw new RuntimeException("Employee ID atau nama di baris {$n} kosong.");
            }
            $uid = 'talenta-'.trim((string) preg_replace('/[^A-Za-z0-9]+/', '-', $id), '-');
            if (strlen($uid) > 64 || isset($baris[$uid])) {
                throw new RuntimeException("Employee ID di baris {$n} ganda atau terlalu panjang.");
            }
            $rp = fn (int $c): int => self::rupiah($r[$c] ?? '', $n);
            $tunjangan = [];
            foreach ($kolTunjangan as $c => $judul) {
                if ($rp($c) !== 0) {
                    $tunjangan[] = ['kode' => 'talenta-'.Str::slug($judul), 'nama' => $judul, 'nilai' => $rp($c)];
                }
            }
            $potongan = [];
            foreach ($kolPotongan as $c => $judul) {
                if ($rp($c) !== 0) {
                    $potongan[] = ['nama' => $judul, 'nominal' => $rp($c)];
                }
            }
            // Talenta pays Rp0, never a negative amount, when deductions exceed the pay.
            // One rupiah of slack per summed column: Talenta rounds each figure on its own.
            $beda = fn (int $a, int $b, int $kali): bool => abs($a - $b) > $kali;
            if ($beda(array_sum(array_column($tunjangan, 'nilai')), $rp($cTunjangan), count($kolTunjangan))
                || $beda(array_sum(array_column($potongan, 'nominal')), $rp($cPotongan), count($kolPotongan))
                || $beda(max(0, $rp($cPokok) + $rp($cTunjangan) - $rp($cPotongan)), $rp($cThp), 2)) {
                throw new RuntimeException("Angka gaji {$nama} (baris {$n}) tidak cocok dengan totalnya.");
            }
            foreach ($jumlah as $c => $v) {
                $jumlah[$c] = $v + $rp($c);
            }
            $divisi = trim((string) ($r[$cDivisi] ?? ''));
            $baris[$uid] = ['user_id' => $uid, 'sumber' => self::SUMBER, 'nama' => $nama,
                'jabatan' => trim((string) ($r[$cJabatan] ?? '')),
                'divisi' => (self::DIVISI[$divisi] ?? $divisi) ?: '—',
                'bank_nama' => '', 'bank_no' => '',
                'pokok' => $rp($cPokok), 'komponen' => $tunjangan, 'tambahan' => [], 'potongan_lain' => $potongan,
                'total_potongan_lain' => array_sum(array_column($potongan, 'nominal')), 'thp' => $rp($cThp)];
        }
        if ($baris === [] || $akhir === null) {
            throw new RuntimeException('Laporan gaji tidak punya data karyawan atau baris GRAND TOTAL.');
        }
        foreach ($jumlah as $c => $v) {
            if (abs($v - self::rupiah($akhir[$c] ?? '', 0)) > count($baris)) {
                throw new RuntimeException('Jumlah semua karyawan tidak cocok dengan GRAND TOTAL di berkas.');
            }
        }

        return ['periode_berkas' => $periode, 'baris' => array_values($baris)];
    }

    private static function rupiah(string $v, int $n): int
    {
        if ($v === '') {
            return 0;
        }
        if (! is_numeric($v)) {
            throw new RuntimeException($n > 0 ? "Baris {$n} berisi nominal yang bukan angka." : 'GRAND TOTAL berisi nominal yang bukan angka.');
        }

        return (int) round((float) $v);
    }
}
