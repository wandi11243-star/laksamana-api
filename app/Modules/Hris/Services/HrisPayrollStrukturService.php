<?php

declare(strict_types=1);

namespace App\Modules\Hris\Services;

use App\Modules\Hris\Models\HrisGajiPerubahan;
use App\Modules\Hris\Models\HrisGajiStruktur;
use App\Modules\Hris\Models\HrisPayrollPengaturan;
use App\Modules\Hris\Models\HrisPayrollRun;
use Illuminate\Support\Carbon;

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
        'pergantianGaji' => 'prorata',
        'plafonKlaim' => 0,
        'thrHMinus' => 7,
        'bankUtama' => '',
        'daftarBank' => ['BCA', 'BRI', 'Mandiri', 'BNI'],
        'dendaProbation' => ['aktif' => true, 'telatPerKejadian' => 0, 'alpaPerHari' => 0],
        'pajakAktif' => false,
        'bpjsAktif' => false,
        'jabatanEligible' => [],
        'terPerTahun' => [],
        'bpjsPerTahun' => [],
        'komponenGaji' => [
            ['kode' => 'jabatan', 'nama' => 'Tunjangan Jabatan', 'aktif' => true, 'dibayar_saat' => ['cuti', 'ph', 'izin_dibayar']],
            ['kode' => 'transport', 'nama' => 'Tunjangan Transport', 'aktif' => true, 'dibayar_saat' => ['cuti', 'ph', 'izin_dibayar']],
            ['kode' => 'kehadiran', 'nama' => 'Tunjangan Kehadiran', 'aktif' => true, 'dibayar_saat' => ['cuti', 'ph', 'izin_dibayar']],
            ['kode' => 'kesehatan', 'nama' => 'TJ Kesehatan', 'aktif' => true, 'dibayar_saat' => ['cuti', 'ph', 'izin_dibayar']],
            ['kode' => 'project', 'nama' => 'TJ Project', 'aktif' => true, 'dibayar_saat' => ['cuti', 'ph', 'izin_dibayar']],
            ['kode' => 'kerajinan', 'nama' => 'TJ Kerajinan', 'aktif' => true, 'dibayar_saat' => []],
        ],
    ];

    public const PEMBULATAN = ['ratusan', 'ribu', 'satuan'];

    /** How a change dated inside a month pays: split by day, or from the next month. */
    public const PERGANTIAN_GAJI = ['prorata', 'bulan_berikutnya'];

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
            $baru[$k] = $this->bersihNilai((string) $k, $v, $lama[$k] ?? null);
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

    /**
     * Compare submitted component catalog with stored catalog ignoring row and tag order.
     */
    public function komponenGajiSama(mixed $kirim, mixed $tersimpan = null): bool
    {
        if ($tersimpan === null) {
            $tersimpan = $this->pengaturan()['komponenGaji'] ?? [];
        }
        if (! is_array($kirim) || ! is_array($tersimpan)) {
            return false;
        }

        $normalkan = function (array $daftar): ?array {
            $peta = [];
            foreach ($daftar as $item) {
                if (! is_array($item)) {
                    return null;
                }
                $kode = mb_strtolower(trim(self::s($item['kode'] ?? '')));
                if ($kode === '' || isset($peta[$kode])) {
                    return null;
                }
                $dibayarSaatRaw = $item['dibayar_saat'] ?? [];
                if (! is_array($dibayarSaatRaw)) {
                    return null;
                }
                $dibayarSaat = array_values(array_unique(array_filter(
                    array_map(fn ($d) => mb_strtolower(trim(self::s($d))), $dibayarSaatRaw),
                    fn ($d) => $d !== ''
                )));
                sort($dibayarSaat);

                $peta[$kode] = [
                    'kode' => $kode,
                    'nama' => trim(self::s($item['nama'] ?? '')),
                    'aktif' => (bool) ($item['aktif'] ?? true),
                    'dibayar_saat' => $dibayarSaat,
                ];
            }
            ksort($peta);

            return $peta;
        };

        $petaKirim = $normalkan($kirim);
        $petaTersimpan = $normalkan($tersimpan);

        if ($petaKirim === null || $petaTersimpan === null) {
            return false;
        }

        return $petaKirim === $petaTersimpan;
    }

    private function bersihNilai(string $kunci, mixed $v, mixed $lama = null): mixed
    {
        return match ($kunci) {
            'tarifLemburJam' => self::rupiah($v, 'Nilai harus rupiah ≥ 0.'),
            'plafonKlaim' => self::bersihPlafon($v),
            'overtimeLeaveBerlakuBulan' => self::intMin($v, 1, 'Masa berlaku minimal 1 bulan.'),
            'pembagiJam' => self::intMin($v, 1, 'Pembagi jam minimal 1.'),
            'maksLemburJamHari', 'overtimeLeaveJam' => self::desimalMin($v, 0, 'Jam harus ≥ 0.'),
            'thrHMinus' => self::intMin($v, 0, 'H-minus THR harus ≥ 0.'),
            'pembulatan' => self::pilihan($v, self::PEMBULATAN, 'Pembulatan harus ratusan, ribu, atau satuan.'),
            'pergantianGaji' => self::pilihan($v, self::PERGANTIAN_GAJI, 'Pergantian gaji harus prorata atau bulan_berikutnya.'),
            'bankUtama' => mb_substr(self::s($v), 0, 64),
            'daftarBank' => self::bersihSenarai($v, 'Daftar bank harus senarai string.'),
            'hariKerjaSebulan' => self::intMin($v, 1, 'Hari kerja sebulan minimal 1.'),
            'dendaProbation' => self::bersihDenda($v),
            'pajakAktif', 'bpjsAktif' => (bool) $v,
            'jabatanEligible' => self::bersihSenarai($v, 'Jabatan eligible harus senarai string.'),
            'terPerTahun' => self::bersihTer($v),
            'bpjsPerTahun' => self::bersihBpjs($v),
            'komponenGaji' => self::bersihKomponenGaji($v, $lama),
        };
    }

    private static function bersihKomponenGaji(mixed $v, mixed $lama = null): array
    {
        if (! is_array($v)) {
            throw new HrisError('validation_failed', 'Komponen gaji harus senarai.', 422);
        }
        $kodeAda = [];
        $out = [];
        $izinBoleh = ['cuti', 'ph', 'izin_dibayar'];
        foreach (array_values($v) as $item) {
            if (! is_array($item)) {
                throw new HrisError('validation_failed', 'Baris komponen gaji harus objek.', 422);
            }
            $kode = mb_strtolower(trim(self::s($item['kode'] ?? '')));
            if ($kode === '' || ! preg_match('/^[a-z0-9_]+$/', $kode)) {
                throw new HrisError('validation_failed', 'Kode komponen gaji harus huruf kecil, angka, atau garis bawah.', 422);
            }
            if ($kode === 'pokok' || $kode === 'makan') {
                throw new HrisError('validation_failed', "Komponen {$kode} tidak boleh didefinisikan di katalog.", 422);
            }
            if (isset($kodeAda[$kode])) {
                throw new HrisError('validation_failed', "Kode komponen gaji duplikat: {$kode}.", 422);
            }
            $kodeAda[$kode] = true;

            $nama = mb_substr(trim(self::s($item['nama'] ?? '')), 0, 64);
            if ($nama === '') {
                throw new HrisError('validation_failed', 'Nama komponen gaji wajib diisi.', 422);
            }

            $aktif = (bool) ($item['aktif'] ?? true);

            $dibayarSaatRaw = $item['dibayar_saat'] ?? [];
            if (! is_array($dibayarSaatRaw)) {
                throw new HrisError('validation_failed', 'dibayar_saat harus senarai.', 422);
            }
            $dibayarSaat = [];
            foreach ($dibayarSaatRaw as $d) {
                $ds = strtolower(trim(self::s($d)));
                if (! in_array($ds, $izinBoleh, true)) {
                    throw new HrisError('validation_failed', "dibayar_saat hanya boleh berisi cuti, ph, izin_dibayar (ditemukan: {$ds}).", 422);
                }
                if (! in_array($ds, $dibayarSaat, true)) {
                    $dibayarSaat[] = $ds;
                }
            }

            $out[] = [
                'kode' => $kode,
                'nama' => $nama,
                'aktif' => $aktif,
                'dibayar_saat' => $dibayarSaat,
            ];
        }

        // Existing codes cannot disappear (must only be deactivated with aktif: false)
        if (is_array($lama)) {
            $kodeLama = [];
            foreach ($lama as $l) {
                if (is_array($l) && isset($l['kode']) && trim((string) $l['kode']) !== '') {
                    $kodeLama[] = mb_strtolower(trim((string) $l['kode']));
                }
            }
            foreach ($kodeLama as $kl) {
                if (! isset($kodeAda[$kl])) {
                    throw new HrisError('validation_failed', "Komponen {$kl} sudah ada dan tidak boleh dihapus dari katalog (nonaktifkan saja).", 422);
                }
            }
        }

        return $out;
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

    /**
     * Structure for multiple users in a month via a single batch query, without storing state.
     *
     * @param  array<int,string>  $userIds
     * @return array<string,array<string,mixed>> user_id => structure
     */
    public function strukturUntukBulanBanyak(array $userIds, string $bulan): array
    {
        return $this->paketBulan($userIds, $bulan)[0];
    }

    /**
     * Structures plus the people whose package changes inside this month. The
     * structure is the package the month ends on; a split person also carries
     * the package before the change and its first day. A change paid from the
     * next month (pergantianGaji = bulan_berikutnya) is not a split: the
     * month stays on the old package.
     *
     * @param  array<int,string>  $userIds
     * @return array{0:array<string,array<string,mixed>>,1:array<string,array{tanggal:string,lama:array{pokok:int,tunjangan:array<int,array<string,mixed>>}}>}
     */
    public function paketBulan(array $userIds, string $bulan): array
    {
        $uids = [];
        foreach ($userIds as $uid) {
            $u = is_array($uid) || is_object($uid) ? '' : trim((string) $uid);
            if ($u !== '') {
                $uids[] = $u;
            }
        }
        if ($uids === []) {
            return [[], []];
        }
        $uids = array_values(array_unique($uids));
        $mode = self::modePergantian($this->pengaturan());
        $dasarMap = HrisGajiStruktur::query()->whereIn('user_id', $uids)->get()->keyBy(fn (HrisGajiStruktur $s) => (string) $s->user_id);
        $ubahMap = [];
        foreach (HrisGajiPerubahan::query()->whereIn('user_id', $uids)
            ->where('berlaku_bulan', '<=', $bulan)->orderByDesc('berlaku_bulan')->get() as $ub) {
            if (self::bulanEfektif($ub, $mode) <= $bulan) {
                $ubahMap[(string) $ub->user_id][] = $ub;
            }
        }
        $out = [];
        $pergantian = [];
        foreach ($uids as $uid) {
            $hasil = $this->petakan($uid, $dasarMap->get($uid));
            $baru = $ubahMap[$uid][0] ?? null;
            if ($baru !== null) {
                $dasar = ['pokok' => $hasil['pokok'], 'tunjangan' => $hasil['tunjangan']];
                $hasil['pokok'] = (int) $baru->pokok;
                $hasil['tunjangan'] = is_array($baru->tunjangan) ? array_values($baru->tunjangan) : [];
                $tanggal = $mode === 'prorata' ? self::tanggalPergantian($baru, $bulan) : null;
                if ($tanggal !== null) {
                    $sebelum = $ubahMap[$uid][1] ?? null;
                    $pergantian[$uid] = ['tanggal' => $tanggal, 'lama' => $sebelum === null ? $dasar
                        : ['pokok' => (int) $sebelum->pokok,
                            'tunjangan' => is_array($sebelum->tunjangan) ? array_values($sebelum->tunjangan) : []]];
                }
            }
            $out[$uid] = $hasil;
        }

        return [$out, $pergantian];
    }

    private static function modePergantian(array $pengaturan): string
    {
        $mode = (string) ($pengaturan['pergantianGaji'] ?? 'prorata');

        return in_array($mode, self::PERGANTIAN_GAJI, true) ? $mode : 'prorata';
    }

    /** Month from which a change pays: its own month, or the next one when a mid-month date waits for it. */
    private static function bulanEfektif(HrisGajiPerubahan $p, string $mode): string
    {
        $bulan = (string) $p->berlaku_bulan;
        $tanggal = $p->berlaku_tanggal?->format('Y-m-d');
        if ($tanggal === null || $mode !== 'bulan_berikutnya' || substr($tanggal, 8, 2) === '01') {
            return $bulan;
        }

        return Carbon::parse($bulan.'-01', 'Asia/Jakarta')->addMonthNoOverflow()->format('Y-m');
    }

    /** First day of the new package when it starts after the 1st of this month, else null. */
    private static function tanggalPergantian(HrisGajiPerubahan $p, string $bulan): ?string
    {
        $tanggal = $p->berlaku_tanggal?->format('Y-m-d');
        if ($tanggal === null || (string) $p->berlaku_bulan !== $bulan || substr($tanggal, 0, 7) !== $bulan
            || substr($tanggal, 8, 2) === '01') {
            return null;
        }

        return $tanggal;
    }

    /** Salary structure of one user as it stands this month, or zeroed defaults when never set. */
    public function struktur(string $userId): array
    {
        $uid = self::s($userId);
        if (! self::idValid($uid)) {
            throw new HrisError('validation_failed', 'User id tidak valid.', 422);
        }

        return $this->strukturUntukBulan($uid, self::bulanIni());
    }

    /** The structure a run of this month pays: the newest change that has started, else the base row. */
    public function strukturUntukBulan(string $userId, string $bulan): array
    {
        $uid = self::s($userId);
        $peta = $this->strukturUntukBulanBanyak([$uid], $bulan);

        return $peta[$uid] ?? $this->petakan($uid, null);
    }

    /** Everyone with a structure, as it stands this month. */
    public function strukturSemua(): array
    {
        $uids = HrisGajiStruktur::query()->orderBy('user_id')->pluck('user_id')
            ->map(fn ($uid) => (string) $uid)->all();
        $peta = $this->strukturUntukBulanBanyak($uids, self::bulanIni());

        return array_values($peta);
    }

    /**
     * Save many people at once, all or nothing. A key a row leaves out keeps
     * its stored value.
     *
     * @param  array<int,array<string,mixed>>  $baris
     */
    public function simpanMassal(array $baris, string $by): array
    {
        return HrisGajiStruktur::query()->getConnection()->transaction(function () use ($baris, $by): array {
            foreach ($baris as $b) {
                $uid = self::s($b['user_id'] ?? '');
                $isi = array_filter($b, fn ($v) => $v !== null) + $this->struktur($uid);
                unset($isi['user_id']);
                $this->simpanStruktur($uid, $isi, $by);
            }

            return ['tersimpan' => count($baris)];
        });
    }

    /** A user's salary changes, newest month first. */
    public function daftarPerubahan(string $userId): array
    {
        return HrisGajiPerubahan::query()->where('user_id', self::s($userId))->orderByDesc('berlaku_bulan')->get()
            ->map(fn (HrisGajiPerubahan $p) => $this->bentukPerubahan($p))->all();
    }

    /**
     * Set the pay from one month on, or from one day of it (berlaku_tanggal).
     * Allowances left out stay as they are in that month. Same month again
     * replaces the earlier entry, its date included.
     */
    public function jadwalkanPerubahan(string $userId, array $in, string $by): array
    {
        $uid = self::s($userId);
        if (! HrisGajiStruktur::query()->where('user_id', $uid)->exists()) {
            throw new HrisError('struktur_belum_ada', 'Isi struktur gajinya dulu sebelum menjadwalkan perubahan.', 422);
        }
        $bulan = HrisPayrollRunService::bulanValid($in['berlaku_bulan'] ?? '');
        self::tolakBulanTerkunci($bulan);
        $pokok = $in['pokok'] ?? null;
        if (! is_numeric($pokok) || (int) $pokok < 0) {
            throw new HrisError('validation_failed', 'Gaji pokok harus rupiah ≥ 0.', 422);
        }
        $tanggal = null;
        if (($in['berlaku_tanggal'] ?? null) !== null && $in['berlaku_tanggal'] !== '') {
            $tanggal = PunchRules::tglValid($in['berlaku_tanggal']);
            if ($tanggal === '') {
                throw new HrisError('validation_failed', 'Tanggal berlaku harus YYYY-MM-DD.', 422);
            }
            if (substr($tanggal, 0, 7) !== $bulan) {
                throw new HrisError('validation_failed', "Tanggal berlaku harus di dalam bulan {$bulan}.", 422);
            }
        }
        $tunjangan = array_key_exists('tunjangan', $in) && $in['tunjangan'] !== null
            ? $this->bersihTunjangan($in['tunjangan'])
            : $this->strukturUntukBulan($uid, $bulan)['tunjangan'];
        $row = HrisGajiPerubahan::query()->updateOrCreate(['user_id' => $uid, 'berlaku_bulan' => $bulan], [
            'berlaku_tanggal' => $tanggal,
            'pokok' => (int) $pokok, 'tunjangan' => $tunjangan,
            'alasan' => mb_substr(self::s($in['alasan'] ?? ''), 0, 255), 'oleh' => mb_substr($by, 0, 120),
        ]);
        // Month and date only: nominals never enter the audit log.
        $this->audit->record($by, 'perubahan_gaji_dijadwalkan', 'hris_gaji_perubahan', $uid,
            ['user_id' => $uid, 'berlaku_bulan' => $bulan, 'berlaku_tanggal' => $tanggal]);

        return $this->bentukPerubahan($row);
    }

    public function batalPerubahan(string $userId, string $id, string $by): void
    {
        $uid = self::s($userId);
        $row = HrisGajiPerubahan::query()->where('user_id', $uid)->where('id', $id)->first();
        if ($row === null) {
            throw new HrisError('not_found', 'Perubahan gaji tidak ditemukan.', 404);
        }
        self::tolakBulanTerkunci((string) $row->berlaku_bulan);
        $row->delete();
        $this->audit->record($by, 'perubahan_gaji_dibatalkan', 'hris_gaji_perubahan', $uid,
            ['user_id' => $uid, 'berlaku_bulan' => (string) $row->berlaku_bulan]);
    }

    /** The change in force for this month: newest one already paying, a held-back mid-month date excluded. */
    private function perubahanBerlaku(string $userId, string $bulan): ?HrisGajiPerubahan
    {
        $mode = self::modePergantian($this->pengaturan());
        foreach (HrisGajiPerubahan::query()->where('user_id', $userId)
            ->where('berlaku_bulan', '<=', $bulan)->orderByDesc('berlaku_bulan')->get() as $p) {
            if (self::bulanEfektif($p, $mode) <= $bulan) {
                return $p;
            }
        }

        return null;
    }

    /** A locked month from here on already paid the old figures: fix those with rapel. */
    private static function tolakBulanTerkunci(string $bulan): void
    {
        $kunci = HrisPayrollRun::query()->where('status', 'TERKUNCI')->where('bulan', '>=', $bulan)->min('bulan');
        if ($kunci !== null) {
            throw new HrisError('run_terkunci', "Run {$kunci} sudah dikunci. Selisih bulan yang sudah dibayar lewat rapel.", 409,
                ['bulan' => (string) $kunci]);
        }
    }

    private function bentukPerubahan(HrisGajiPerubahan $p): array
    {
        return ['id' => (string) $p->id, 'user_id' => (string) $p->user_id, 'berlaku_bulan' => (string) $p->berlaku_bulan,
            'berlaku_tanggal' => $p->berlaku_tanggal?->format('Y-m-d'),
            'pokok' => (int) $p->pokok, 'tunjangan' => is_array($p->tunjangan) ? array_values($p->tunjangan) : [],
            'alasan' => (string) $p->alasan, 'oleh' => (string) $p->oleh];
    }

    private static function bulanIni(): string
    {
        return Carbon::now('Asia/Jakarta')->format('Y-m');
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

        $lama = HrisGajiStruktur::query()->where('user_id', $uid)->exists() ? $this->struktur($uid) : null;
        // Once a change has started it is the pay in force, so this form corrects
        // that change. Bank and tax details always live on the base row.
        $aktif = $this->perubahanBerlaku($uid, self::bulanIni());
        if ($aktif !== null) {
            $aktif->fill(['pokok' => $data['pokok'], 'tunjangan' => $data['tunjangan']])->save();
        }
        HrisGajiStruktur::query()->updateOrCreate(['user_id' => $uid],
            $aktif !== null ? array_diff_key($data, ['pokok' => 1, 'tunjangan' => 1]) : $data);

        // Names of changed fields only — nominals never enter the audit log.
        $berubah = [];
        foreach ($data as $k => $v) {
            if ($lama === null || $lama[$k] !== $v) {
                $berubah[] = $k;
            }
        }
        $this->audit->record($by, 'struktur_gaji_disimpan', 'hris_gaji_struktur', $uid,
            ['user_id' => $uid, 'berubah' => $berubah]);

        return $this->struktur($uid);
    }

    /**
     * Stateless simulation: calculates payroll from provided figures without writing anything.
     * HR or Finance only. Validates day bounds.
     */
    public function simulasi(array $in): array
    {
        $pokok = $in['pokok'] ?? 0;
        if (! is_numeric($pokok) || (int) $pokok < 0) {
            throw new HrisError('validation_failed', 'Gaji pokok harus rupiah ≥ 0.', 422);
        }
        $hariKerja = $in['hari_kerja'] ?? null;
        if (! is_numeric($hariKerja) || (float) $hariKerja < 1 || (float) $hariKerja > 31) {
            throw new HrisError('validation_failed', 'hari_kerja harus antara 1 dan 31.', 422);
        }
        $hariKerja = (float) $hariKerja;

        $cekHari = function (string $kunci, mixed $v): float {
            if (! is_numeric($v) || (float) $v < 0 || (float) $v > 31) {
                throw new HrisError('validation_failed', "{$kunci} harus antara 0 dan 31.", 422);
            }

            return (float) $v;
        };

        $hadir = $cekHari('hadir', $in['hadir'] ?? 0);
        $cuti = $cekHari('cuti', $in['cuti'] ?? 0);
        $ph = $cekHari('ph', $in['ph'] ?? 0);
        $izinDibayar = $cekHari('izin_dibayar', $in['izin_dibayar'] ?? 0);
        $izinTakDibayar = $cekHari('izin_tak_dibayar', $in['izin_tak_dibayar'] ?? 0);
        $alpa = $cekHari('alpa', $in['alpa'] ?? 0);

        if (($hadir + $cuti + $ph + $izinDibayar + $izinTakDibayar + $alpa) > 31) {
            throw new HrisError('validation_failed', 'Total hari dalam sebulan tidak boleh lebih dari 31.', 422);
        }

        $telatKali = (int) ($in['telat_kali'] ?? 0);
        if ($telatKali < 0) {
            throw new HrisError('validation_failed', 'telat_kali harus ≥ 0.', 422);
        }

        $tarifHarian = $in['tarif_harian'] ?? null;
        if ($tarifHarian !== null && $tarifHarian !== '') {
            if (! is_numeric($tarifHarian) || (int) $tarifHarian < 0) {
                throw new HrisError('validation_failed', 'tarif_harian harus rupiah ≥ 0.', 422);
            }
            $tarifHarianNominal = (int) $tarifHarian;
            $uangMakan = (int) round($hadir * $tarifHarianNominal);
        } else {
            $tarifHarianNominal = null;
            $uangMakan = 0;
        }

        $statusRaw = $in['status'] ?? 'tetap';
        $status = strtolower(trim((string) $statusRaw));
        if (! in_array($status, ['probation', 'tetap'], true)) {
            throw new HrisError('validation_failed', 'status harus probation atau tetap.', 422);
        }

        $ptkp = trim((string) ($in['ptkp'] ?? 'TK/0'));
        if ($ptkp === '') {
            $ptkp = 'TK/0';
        }
        $kategoriTer = HrisPayrollHitung::kategoriTerDariPtkp($ptkp);

        $tunjanganBersih = $this->bersihTunjangan($in['tunjangan'] ?? []);

        $atur = $this->pengaturan();
        $sekarang = Carbon::now('Asia/Jakarta');
        $bulan = $sekarang->format('Y-m');
        $tahun = (int) $sekarang->format('Y');

        $struktur = [
            'pokok' => (int) $pokok,
            'tunjangan' => $tunjanganBersih,
            'kategoriTer' => $kategoriTer,
            'ptkp' => $ptkp,
            'bulan' => $bulan,
            'tahun' => $tahun,
            'thrBulanKerja' => null,
            'statusKaryawan' => $status,
        ];

        $dibayarLain = $cuti + $ph + $izinDibayar;
        $hariDibayar = $hadir + $dibayarLain;

        $hadirPayload = [
            'hadir' => $hadir,
            'hariKerja' => $hariKerja,
            'prorataHari' => min($hariDibayar, $hariKerja),
            'telatKali' => $telatKali,
            'alpaHari' => (int) round($alpa),
            'uangMakan' => $uangMakan,
            'statusKaryawan' => $status,
            'sumber' => 'absensi',
            'rincian' => [
                'hadir' => (int) round($hadir),
                'cuti' => (int) round($cuti),
                'ph' => (int) round($ph),
                'izin_dibayar' => (int) round($izinDibayar),
                'izin_tak_dibayar' => (int) round($izinTakDibayar),
                'alpa_hari' => (int) round($alpa),
                'akan_datang' => 0,
            ],
        ];

        $slip = HrisPayrollHitung::hitung($struktur, $hadirPayload, $atur);
        $totalPotongan = (int) ($slip['dendaTelat'] + $slip['dendaAlpa'] + ($slip['bpjsKaryawan']['total'] ?? 0) + $slip['pphTer']);

        return [
            'komponen' => $slip['komponen'],
            'tarif_harian' => $tarifHarianNominal,
            'uang_makan' => $uangMakan,
            'potongan' => [
                'denda_telat' => (int) $slip['dendaTelat'],
                'denda_alpa' => (int) $slip['dendaAlpa'],
                'bpjs_karyawan' => $slip['bpjsKaryawan'],
                'pph_ter' => (int) $slip['pphTer'],
                'total' => $totalPotongan,
            ],
            'total_potongan' => $totalPotongan,
            'thp' => (int) $slip['thp'],
        ];
    }

    /** @return array<int,array{nama:string,nominal:int,kena_pajak:bool,kena_bpjs:bool,kode?:string,tarif_harian?:int}> */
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

        $katalog = $this->pengaturan()['komponenGaji'] ?? [];
        $katalogKodes = array_values(array_filter(array_map(fn ($k) => is_array($k) ? (string) ($k['kode'] ?? '') : '', $katalog)));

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
            $item = [
                'nama' => $nama,
                'nominal' => (int) $nominal,
                'kena_pajak' => (bool) ($r['kena_pajak'] ?? true),
                'kena_bpjs' => (bool) ($r['kena_bpjs'] ?? true),
            ];
            if (isset($r['kode']) && trim((string) $r['kode']) !== '') {
                $kode = mb_strtolower(trim((string) $r['kode']));
                if (! preg_match('/^[a-z0-9_]+$/', $kode)) {
                    throw new HrisError('validation_failed', 'Kode tunjangan tidak valid.', 422);
                }
                if ($kode !== 'makan' && ! in_array($kode, $katalogKodes, true)) {
                    throw new HrisError('validation_failed', "Kode komponen gaji tidak dikenal: {$kode}.", 422);
                }
                $item['kode'] = $kode;
            }
            if (array_key_exists('tarif_harian', $r) && $r['tarif_harian'] !== null && $r['tarif_harian'] !== '') {
                if (($item['kode'] ?? '') !== 'makan') {
                    throw new HrisError('validation_failed', 'tarif_harian hanya boleh pada baris makan.', 422);
                }
                if (! is_numeric($r['tarif_harian']) || (int) $r['tarif_harian'] < 0) {
                    throw new HrisError('validation_failed', 'Tarif harian harus rupiah ≥ 0.', 422);
                }
                $item['tarif_harian'] = (int) $r['tarif_harian'];
            }
            $out[] = $item;
        }

        return $out;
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
