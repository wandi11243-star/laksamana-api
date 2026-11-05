<?php

declare(strict_types=1);

namespace App\Modules\Hris\Services;

use App\Modules\Hris\Models\HrisGajiStruktur;
use App\Modules\Hris\Models\HrisPayrollPengaturan;

/**
 * Salary structures + payroll settings (Task 2).
 *
 * Structures are one row per user: base pay plus allowance rows, each with
 * its own tax/BPJS flags, plus bank/NPWP/PTKP/probation. Settings are a
 * versioned document (one row per versi); reads return the newest merged
 * over DEFAULTS. Every save is audited: settings carry a field-level
 * old→new diff (rates only), structures carry changed field NAMES only —
 * never rupiah nominals, so individual pay cannot leak through the log.
 */
final class HrisPayrollStrukturService
{
    /** Documented fallbacks; stored rows always win (same rule as HrisSettingsService). */
    public const DEFAULT_PENGATURAN = [
        'tarifLemburJam' => 10000,
        'maksLemburJamHari' => 4,
        'pembagiJam' => 173,
        'overtimeLeaveJam' => 10,
        'overtimeLeaveBerlakuBulan' => 3,
        'hariKerjaSebulan' => 26,
        'pembulatan' => 'ratusan',
        'plafonKlaim' => 0,
        'thrHMinus' => 7,
        'bankUtama' => '',
        'daftarBank' => ['BCA', 'BRI', 'Mandiri', 'BNI'],
        'dendaProbation' => ['aktif' => true, 'telatPerKejadian' => 0, 'alpaPerHari' => 0],
        'jabatanEligible' => [],
        'terPerTahun' => [],
        'bpjsPerTahun' => [],
    ];

    public const PEMBULATAN = ['ratusan', 'ribu', 'satuan'];

    public const PTKP = ['TK/0', 'TK/1', 'TK/2', 'TK/3', 'K/0', 'K/1', 'K/2', 'K/3', 'KI/0', 'KI/1', 'KI/2', 'KI/3'];

    public function __construct(private readonly HrisAuditService $audit) {}

    private static function s(mixed $v): string
    {
        return is_array($v) || is_object($v) ? '' : trim((string) $v);
    }

    private static function idValid(string $v): bool
    {
        return $v !== '' && strlen($v) <= 64 && (bool) preg_match('/^[A-Za-z0-9._-]+$/', $v);
    }

    // ------------------------------------------------------------ pengaturan

    /** Newest settings merged over defaults, plus the version number. */
    public function pengaturan(): array
    {
        $row = HrisPayrollPengaturan::query()->orderByDesc('versi')->first();
        $isi = is_array($row?->isi) ? $row->isi : [];
        // Versions saved before the pay period became the calendar month.
        unset($isi['cutOffTanggal']);

        return ['versi' => (int) ($row?->versi ?? 0)] + $isi + self::DEFAULT_PENGATURAN;
    }

    /** The figures crew screens show next to their own forms; no tax tables or fines. */
    public function pengaturanKru(): array
    {
        $a = $this->pengaturan();

        return ['tarifLemburJam' => $a['tarifLemburJam'], 'maksLemburJamHari' => $a['maksLemburJamHari'],
            'overtimeLeaveJam' => $a['overtimeLeaveJam'], 'overtimeLeaveBerlakuBulan' => $a['overtimeLeaveBerlakuBulan'],
            'plafonKlaim' => $a['plafonKlaim']];
    }

    /**
     * Store a new settings version. Unknown keys are refused; every known
     * key is range-checked here (the controller only checks shapes).
     */
    public function simpanPengaturan(array $in, string $by): array
    {
        $lama = $this->pengaturan();
        unset($lama['versi']);
        $baru = $lama;
        foreach ($in as $k => $v) {
            if (! array_key_exists($k, self::DEFAULT_PENGATURAN)) {
                throw new HrisError('validation_failed', "Pengaturan tidak dikenal: {$k}.", 422);
            }
            $baru[$k] = $this->bersihNilai((string) $k, $v);
        }
        $versi = ((int) (HrisPayrollPengaturan::query()->max('versi') ?? 0)) + 1;
        HrisPayrollPengaturan::query()->create(['versi' => $versi, 'isi' => $baru]);

        $beda = [];
        foreach ($baru as $k => $v) {
            if (($lama[$k] ?? null) !== $v) {
                $beda[$k] = ['lama' => $lama[$k] ?? null, 'baru' => $v];
            }
        }
        $this->audit->record($by, 'pengaturan_payroll_disimpan', 'hris_payroll_pengaturan',
            (string) $versi, ['versi' => $versi, 'berubah' => $beda]);

        return ['versi' => $versi] + $baru;
    }

    private function bersihNilai(string $kunci, mixed $v): mixed
    {
        return match ($kunci) {
            'tarifLemburJam' => self::rupiah($v, 'Nilai harus rupiah ≥ 0.'),
            'plafonKlaim' => self::bersihPlafon($v),
            'overtimeLeaveBerlakuBulan' => self::intMin($v, 1, 'Masa berlaku minimal 1 bulan.'),
            'pembagiJam' => self::intMin($v, 1, 'Pembagi jam minimal 1.'),
            'maksLemburJamHari', 'overtimeLeaveJam' => self::desimalMin($v, 0, 'Jam harus ≥ 0.'),
            'thrHMinus' => self::intMin($v, 0, 'H-minus THR harus ≥ 0.'),
            'pembulatan' => self::pilihan($v, self::PEMBULATAN, 'Pembulatan harus ratusan, ribu, atau satuan.'),
            'bankUtama' => mb_substr(self::s($v), 0, 64),
            'daftarBank' => self::bersihSenarai($v, 'Daftar bank harus senarai string.'),
            'hariKerjaSebulan' => self::intMin($v, 1, 'Hari kerja sebulan minimal 1.'),
            'dendaProbation' => self::bersihDenda($v),
            'jabatanEligible' => self::bersihSenarai($v, 'Jabatan eligible harus senarai string.'),
            'terPerTahun' => self::bersihTer($v),
            'bpjsPerTahun' => self::bersihBpjs($v),
        };
    }

    /** @return int|array<string,int> one shared figure, or rupiah per claim kategori */
    private static function bersihPlafon(mixed $v): int|array
    {
        if (! is_array($v)) {
            return self::rupiah($v, 'Nilai harus rupiah ≥ 0.');
        }
        $out = [];
        foreach ($v as $kategori => $nilai) {
            if (! in_array($kategori, HrisKlaimService::KATEGORI, true)) {
                throw new HrisError('validation_failed', "Kategori plafon tidak dikenal: {$kategori}.", 422);
            }
            $out[$kategori] = self::rupiah($nilai, 'Nilai harus rupiah ≥ 0.');
        }

        return $out;
    }

    private static function rupiah(mixed $v, string $pesan): int
    {
        if (! is_numeric($v) || (int) $v < 0) {
            throw new HrisError('validation_failed', $pesan, 422);
        }

        return (int) $v;
    }

    private static function intMin(mixed $v, int $min, string $pesan): int
    {
        if (! is_numeric($v) || (int) $v != $v || (int) $v < $min) {
            throw new HrisError('validation_failed', $pesan, 422);
        }

        return (int) $v;
    }

    private static function desimalMin(mixed $v, int|float $min, string $pesan): int|float
    {
        if (! is_numeric($v) || $v < $min) {
            throw new HrisError('validation_failed', $pesan, 422);
        }

        return $v + 0;
    }

    private static function persen(mixed $v, string $pesan): int|float
    {
        if (! is_numeric($v) || $v < 0 || $v > 100) {
            throw new HrisError('validation_failed', $pesan, 422);
        }

        return $v + 0;
    }

    private static function pilihan(mixed $v, array $boleh, string $pesan): string
    {
        $s = self::s($v);
        if (! in_array($s, $boleh, true)) {
            throw new HrisError('validation_failed', $pesan, 422);
        }

        return $s;
    }

    private static function bersihDenda(mixed $v): array
    {
        if (! is_array($v)) {
            throw new HrisError('validation_failed', 'Denda probation harus objek.', 422);
        }
        $d = self::DEFAULT_PENGATURAN['dendaProbation'];

        return [
            'aktif' => (bool) ($v['aktif'] ?? $d['aktif']),
            'telatPerKejadian' => self::rupiah($v['telatPerKejadian'] ?? $d['telatPerKejadian'],
                'Denda telat harus rupiah ≥ 0.'),
            'alpaPerHari' => self::rupiah($v['alpaPerHari'] ?? $d['alpaPerHari'],
                'Denda alpa harus rupiah ≥ 0.'),
        ];
    }

    private static function bersihSenarai(mixed $v, string $pesan): array
    {
        if (! is_array($v)) {
            throw new HrisError('validation_failed', $pesan, 422);
        }
        $out = [];
        foreach (array_values($v) as $x) {
            $s = mb_substr(self::s($x), 0, 64);
            if ($s !== '') {
                $out[] = $s;
            }
        }

        return $out;
    }

    private static function bersihTer(mixed $v): array
    {
        if (! is_array($v)) {
            throw new HrisError('validation_failed', 'TER per tahun harus senarai.', 422);
        }
        $out = [];
        foreach (array_values($v) as $t) {
            if (! is_array($t)) {
                throw new HrisError('validation_failed', 'Baris TER tahunan harus objek.', 422);
            }
            $baris = [];
            foreach (array_values($t['baris'] ?? []) as $b) {
                if (! is_array($b)) {
                    throw new HrisError('validation_failed', 'Baris TER harus objek.', 422);
                }
                $kat = self::s($b['kategori'] ?? '');
                if (! in_array($kat, ['A', 'B', 'C'], true)) {
                    throw new HrisError('validation_failed', 'Kategori TER harus A, B, atau C.', 422);
                }
                $baris[] = ['kategori' => $kat,
                    'penghasilanSampai' => self::rupiah($b['penghasilanSampai'] ?? null,
                        'Batas penghasilan TER harus rupiah ≥ 0.'),
                    'tarifPersen' => self::persen($b['tarifPersen'] ?? null,
                        'Tarif TER harus persen 0–100.')];
            }
            $out[] = ['tahun' => self::intMin($t['tahun'] ?? null, 2000, 'Tahun TER tidak valid.'),
                'baris' => $baris];
        }

        return $out;
    }

    private static function bersihBpjs(mixed $v): array
    {
        if (! is_array($v)) {
            throw new HrisError('validation_failed', 'BPJS per tahun harus senarai.', 422);
        }
        $persenKunci = ['kesehatanPersenKaryawan', 'kesehatanPersenPerusahaan', 'jhtPersenKaryawan',
            'jhtPersenPerusahaan', 'jpPersenKaryawan', 'jpPersenPerusahaan',
            'jkkPersenPerusahaan', 'jkmPersenPerusahaan'];
        $batasKunci = ['batasUpahKesehatan', 'batasUpahJp'];
        $out = [];
        foreach (array_values($v) as $t) {
            if (! is_array($t)) {
                throw new HrisError('validation_failed', 'Baris BPJS tahunan harus objek.', 422);
            }
            $r = ['tahun' => self::intMin($t['tahun'] ?? null, 2000, 'Tahun BPJS tidak valid.')];
            foreach ($persenKunci as $k) {
                $r[$k] = self::persen($t[$k] ?? null, 'Tarif BPJS harus persen 0–100.');
            }
            foreach ($batasKunci as $k) {
                $r[$k] = self::rupiah($t[$k] ?? null, 'Batas upah BPJS harus rupiah ≥ 0.');
            }
            $out[] = $r;
        }

        return $out;
    }

    // -------------------------------------------------------------- struktur

    /** Salary structure of one user, or zeroed defaults when never set. */
    public function struktur(string $userId): array
    {
        $uid = self::s($userId);
        if (! self::idValid($uid)) {
            throw new HrisError('validation_failed', 'User id tidak valid.', 422);
        }
        $row = HrisGajiStruktur::query()->where('user_id', $uid)->first();

        return $this->petakan($uid, $row);
    }

    /**
     * Create or replace one user's structure. Allowance rows are sanitized
     * per row (TER/BPJS flags default to taxable/liable, like the engine).
     */
    public function simpanStruktur(string $userId, array $in, string $by): array
    {
        $uid = self::s($userId);
        if (! self::idValid($uid)) {
            throw new HrisError('validation_failed', 'User id tidak valid.', 422);
        }
        $pokok = $in['pokok'] ?? 0;
        if (! is_numeric($pokok) || (int) $pokok < 0) {
            throw new HrisError('validation_failed', 'Gaji pokok harus rupiah ≥ 0.', 422);
        }
        $ptkp = self::s($in['ptkp'] ?? 'TK/0');
        if (! in_array($ptkp, self::PTKP, true)) {
            throw new HrisError('validation_failed', 'PTKP tidak dikenal.', 422);
        }
        $data = [
            'pokok' => (int) $pokok,
            'tunjangan' => $this->bersihTunjangan($in['tunjangan'] ?? []),
            'bank_nama' => mb_substr(self::s($in['bank_nama'] ?? ''), 0, 64),
            'bank_no' => mb_substr(self::s($in['bank_no'] ?? ''), 0, 64),
            'npwp' => mb_substr(self::s($in['npwp'] ?? ''), 0, 32),
            'ptkp' => $ptkp,
            'probation' => (bool) ($in['probation'] ?? false),
        ];

        $lama = HrisGajiStruktur::query()->where('user_id', $uid)->first();
        $row = HrisGajiStruktur::query()->updateOrCreate(['user_id' => $uid], $data);

        // Names of changed fields only — nominals never enter the audit log.
        $berubah = [];
        foreach ($data as $k => $v) {
            $dulu = $lama ? $this->nilaiLama($lama, $k) : null;
            if ($lama === null || $dulu !== $v) {
                $berubah[] = $k;
            }
        }
        $this->audit->record($by, 'struktur_gaji_disimpan', 'hris_gaji_struktur', $uid,
            ['user_id' => $uid, 'berubah' => $berubah]);

        return $this->petakan($uid, $row);
    }

    /** @return array<int,array{nama:string,nominal:int,kena_pajak:bool,kena_bpjs:bool}> */
    private function bersihTunjangan(mixed $v): array
    {
        if ($v === null || $v === []) {
            return [];
        }
        if (! is_array($v)) {
            throw new HrisError('validation_failed', 'Tunjangan harus senarai.', 422);
        }
        $rows = array_values($v);
        if (count($rows) > 20) {
            throw new HrisError('validation_failed', 'Maksimal 20 baris tunjangan.', 422);
        }
        $out = [];
        foreach ($rows as $r) {
            if (! is_array($r)) {
                throw new HrisError('validation_failed', 'Baris tunjangan harus objek.', 422);
            }
            $nama = mb_substr(self::s($r['nama'] ?? ''), 0, 64);
            if ($nama === '') {
                throw new HrisError('validation_failed', 'Nama tunjangan wajib diisi.', 422);
            }
            $nominal = $r['nominal'] ?? null;
            if (! is_numeric($nominal) || (int) $nominal < 0) {
                throw new HrisError('validation_failed', 'Nominal tunjangan harus rupiah ≥ 0.', 422);
            }
            $out[] = ['nama' => $nama, 'nominal' => (int) $nominal,
                'kena_pajak' => (bool) ($r['kena_pajak'] ?? true),
                'kena_bpjs' => (bool) ($r['kena_bpjs'] ?? true)];
        }

        return $out;
    }

    private function nilaiLama(HrisGajiStruktur $row, string $kunci): mixed
    {
        $v = $row->getAttribute($kunci);

        return match ($kunci) {
            'pokok' => (int) $v,
            'tunjangan' => is_array($v) ? array_values($v) : [],
            'probation' => (bool) $v,
            default => (string) ($v ?? ''),
        };
    }

    private function petakan(string $userId, ?HrisGajiStruktur $row): array
    {
        return [
            'user_id' => $userId,
            'pokok' => (int) ($row?->pokok ?? 0),
            'tunjangan' => is_array($row?->tunjangan) ? array_values($row->tunjangan) : [],
            'bank_nama' => (string) ($row?->bank_nama ?? ''),
            'bank_no' => (string) ($row?->bank_no ?? ''),
            'npwp' => (string) ($row?->npwp ?? ''),
            'ptkp' => (string) ($row?->ptkp ?? 'TK/0'),
            'probation' => (bool) ($row?->probation ?? false),
        ];
    }
}
