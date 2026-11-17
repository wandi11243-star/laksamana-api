<?php

declare(strict_types=1);

namespace App\Modules\Hris\Services;

use App\Modules\Hris\Models\HrisSaldoMutasi;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * The leave/PH balance ledger (L2): one append-only row per movement,
 * saldo = SUM(delta) per person per jenis.
 *
 *   earn (+)  a PH worked, a CUTI grant, a manual top-up, a refund.
 *             PH earns carry kedaluwarsa and are their own batch
 *             (batch_id = own id).
 *   use (−)   consuming balance splits into one row per batch chunk,
 *             oldest-expiry first (FIFO, L4).
 *   expire    the daily job zeroes leftover earn batches past kedaluwarsa.
 *
 * Idempotency is UNIQUE(sumber_tipe, sumber_id); usage chunks share the
 * source id with a #n suffix. PH is never paid out on resignation (L5):
 * the balance simply sits until it expires.
 *
 * Every multi-row write runs in one transaction, and consuming locks the
 * person's ledger first, so two approvals at once cannot both spend the
 * same day.
 */
final class HrisBalanceService
{
    public const JENIS = ['PH', 'CUTI'];

    public function __construct(private readonly HrisAuditService $audit) {}

    /** @template T @param callable():T $fn @return T */
    private static function atomic(callable $fn): mixed
    {
        return HrisSaldoMutasi::query()->getConnection()->transaction($fn);
    }

    /** Lock one person's ledger for one jenis until the transaction ends. */
    private static function lockLedger(string $userId, string $jenis): void
    {
        HrisSaldoMutasi::query()->where('user_id', $userId)->where('jenis', $jenis)
            ->lockForUpdate()->pluck('id');
    }

    private static function s(mixed $v): string
    {
        return is_array($v) || is_object($v) ? '' : trim((string) $v);
    }

    public static function assertJenis(string $jenis): string
    {
        $jenis = strtoupper(trim($jenis));
        if (! in_array($jenis, self::JENIS, true)) {
            throw new HrisError('validation_failed', 'Jenis saldo harus PH atau CUTI.', 422);
        }

        return $jenis;
    }

    /** Whole-day saldo (earned − used − expired, always exact). */
    public function saldo(string $userId, string $jenis): int
    {
        $jenis = self::assertJenis($jenis);

        return (int) HrisSaldoMutasi::query()->where('user_id', $userId)->where('jenis', $jenis)->sum('delta');
    }

    /** Remainder of one earn batch. */
    public function sisaBatch(string $batchId): int
    {
        return (int) HrisSaldoMutasi::query()->where('batch_id', $batchId)->sum('delta');
    }

    /**
     * Earn batches with remainder, oldest-expiry first (NULL expiry last).
     * One GROUP BY remainder query for all batches (was one SUM per batch).
     *
     * @return array<int,array{id:string,sisa:int,kedaluwarsa:string|null,tanggal:string}>
     */
    public function batchFIFO(string $userId, string $jenis): array
    {
        $jenis = self::assertJenis($jenis);
        $earns = HrisSaldoMutasi::query()->where('user_id', $userId)->where('jenis', $jenis)
            ->whereColumn('batch_id', 'id')
            ->orderByRaw('kedaluwarsa IS NULL, kedaluwarsa ASC')->orderBy('tanggal')->orderBy('id')
            ->get();
        if ($earns->isEmpty()) {
            return [];
        }
        $sisa = HrisSaldoMutasi::query()->whereIn('batch_id', $earns->pluck('id')->all())
            ->groupBy('batch_id')->selectRaw('batch_id, SUM(delta) AS sisa')
            ->pluck('sisa', 'batch_id');
        $out = [];
        foreach ($earns as $e) {
            $s = (int) ($sisa[$e->id] ?? 0);
            if ($s > 0) {
                $out[] = ['id' => $e->id, 'sisa' => $s,
                    'kedaluwarsa' => $e->kedaluwarsa?->format('Y-m-d'),
                    'tanggal' => $e->tanggal->format('Y-m-d')];
            }
        }

        return $out;
    }

    /**
     * Add balance. Idempotent per (sumber_tipe, sumber_id): a repeated call
     * returns the existing rows instead of earning twice.
     */
    public function earn(string $userId, string $jenis, int $jumlah, string $sumberTipe,
        string $sumberId, string $tanggal, ?string $kedaluwarsa, string $catatan = ''): array
    {
        $jenis = self::assertJenis($jenis);
        $userId = self::s($userId);
        if ($userId === '' || $jumlah < 1) {
            throw new HrisError('validation_failed', 'Penambahan saldo butuh user dan jumlah ≥ 1.', 422);
        }
        $tanggal = PunchRules::tglValid($tanggal);
        if ($tanggal === '') {
            throw new HrisError('validation_failed', 'Tanggal mutasi harus YYYY-MM-DD.', 422);
        }
        if ($kedaluwarsa !== null && PunchRules::tglValid($kedaluwarsa) === '') {
            throw new HrisError('validation_failed', 'Tanggal hangus harus YYYY-MM-DD.', 422);
        }
        $ada = HrisSaldoMutasi::query()->where('sumber_tipe', $sumberTipe)->where('sumber_id', $sumberId)->get();
        if ($ada->isNotEmpty()) {
            return $ada->all();
        }
        try {
            // Row + its batch_id in one step: a half-written earn (no
            // batch_id) would be invisible to FIFO yet count in saldo().
            $row = self::atomic(function () use ($userId, $jenis, $jumlah, $sumberTipe, $sumberId, $tanggal, $kedaluwarsa, $catatan) {
                $row = HrisSaldoMutasi::query()->create([
                    'user_id' => $userId, 'user_ulid' => null, 'jenis' => $jenis, 'delta' => $jumlah,
                    'sumber_tipe' => mb_substr($sumberTipe, 0, 32), 'sumber_id' => mb_substr($sumberId, 0, 96),
                    'tanggal' => $tanggal, 'kedaluwarsa' => $kedaluwarsa,
                    'catatan' => mb_substr(self::s($catatan), 0, 255),
                ]);
                $row->fill(['batch_id' => $row->id])->save();

                return $row;
            });
        } catch (QueryException) {
            // Lost a race with another earner: return the winner's rows.
            return HrisSaldoMutasi::query()->where('sumber_tipe', $sumberTipe)->where('sumber_id', $sumberId)->get()->all();
        }

        return [$row->fresh()];
    }

    /**
     * Consume balance FIFO (oldest-expiry first). Idempotent per
     * (sumber_tipe, sumber_id): chunks share the source id with a #n suffix.
     *
     * @return array<int,HrisSaldoMutasi> the usage rows
     */
    public function gunakan(string $userId, string $jenis, int $jumlah, string $sumberTipe,
        string $sumberId, string $catatan = ''): array
    {
        $jenis = self::assertJenis($jenis);
        $userId = self::s($userId);
        if ($userId === '' || $jumlah < 1) {
            throw new HrisError('validation_failed', 'Pemakaian saldo butuh user dan jumlah ≥ 1.', 422);
        }
        $prefix = mb_substr($sumberId, 0, 90);

        return self::atomic(function () use ($userId, $jenis, $jumlah, $sumberTipe, $prefix, $catatan): array {
            // Lock first, then re-read: a concurrent spender waits here and
            // then sees this one's rows (idempotent hit or a smaller saldo).
            self::lockLedger($userId, $jenis);
            $ada = HrisSaldoMutasi::query()->where('sumber_tipe', $sumberTipe)
                ->where(function ($q) use ($prefix) {
                    $q->where('sumber_id', $prefix)->orWhere('sumber_id', 'like', $prefix.'#%');
                })->get();
            if ($ada->isNotEmpty()) {
                return $ada->all();
            }
            $batches = $this->batchFIFO($userId, $jenis);
            $total = array_sum(array_column($batches, 'sisa'));
            if ($total < $jumlah) {
                throw new HrisError('saldo_kurang', "Saldo {$jenis} kurang: sisa {$total}, butuh {$jumlah}.", 422,
                    ['saldo' => $total, 'butuh' => $jumlah]);
            }
            $today = PunchRules::tglWib(PunchRules::ms());
            $out = [];
            $sisa = $jumlah;
            $n = 0;
            foreach ($batches as $b) {
                if ($sisa <= 0) {
                    break;
                }
                $ambil = min($b['sisa'], $sisa);
                $out[] = HrisSaldoMutasi::query()->create([
                    'user_id' => $userId, 'user_ulid' => null, 'jenis' => $jenis, 'delta' => -$ambil,
                    'sumber_tipe' => mb_substr($sumberTipe, 0, 32),
                    'sumber_id' => $prefix.($n === 0 ? '' : '#'.$n),
                    'batch_id' => $b['id'], 'tanggal' => $today, 'kedaluwarsa' => null,
                    'catatan' => mb_substr(self::s($catatan), 0, 255),
                ]);
                $sisa -= $ambil;
                $n++;
            }

            return $out;
        });
    }

    /** HR manual adjustment (positive = earn batch, negative = FIFO consume). */
    public function adjust(string $by, string $userId, string $jenis, int $delta, string $catatan): array
    {
        $jenis = self::assertJenis($jenis);
        $userId = self::s($userId);
        $catatan = self::s($catatan);
        if ($userId === '' || $delta === 0) {
            throw new HrisError('validation_failed', 'Penyesuaian butuh user dan delta ≠ 0.', 422);
        }
        if ($catatan === '') {
            throw new HrisError('validation_failed', 'Penyesuaian saldo wajib disertai alasan.', 422);
        }
        if (abs($delta) > 365) {
            throw new HrisError('validation_failed', 'Penyesuaian maksimal 365 per transaksi.', 422);
        }
        $today = PunchRules::tglWib(PunchRules::ms());
        $key = 'ADJ-'.strtolower((string) Str::ulid());
        if ($delta > 0) {
            $rows = $this->earn($userId, $jenis, $delta, 'PENYESUAIAN', $key, $today,
                $jenis === 'PH' ? self::tambahBulan($today, 3) : null, $catatan);
        } else {
            $rows = $this->gunakan($userId, $jenis, -$delta, 'PENYESUAIAN', $key, $catatan);
        }
        $this->audit->record($by, 'saldo_disesuaikan', 'hris_saldo_mutasi', $userId,
            ['jenis' => $jenis, 'delta' => $delta]);

        return $rows;
    }

    /**
     * Correct one earn batch's expiry (a wrong first-expiry poisons every
     * later FIFO deduction). Metadata only: no delta moves, so saldo is
     * untouched. Guardrail: a batch that already served usage keeps its
     * FIFO rank — reordering consumed history is refused; correct the rest
     * with a delta adjust instead.
     */
    public function koreksiKedaluwarsa(string $by, string $mutasiId, ?string $kedaluwarsaBaru, string $catatan): HrisSaldoMutasi
    {
        $catatan = self::s($catatan);
        if ($catatan === '') {
            throw new HrisError('validation_failed', 'Koreksi kedaluwarsa wajib disertai alasan.', 422);
        }
        $row = HrisSaldoMutasi::query()->find(self::s($mutasiId));
        if (! $row) {
            throw new HrisError('not_found', 'Mutasi tidak ada.', 404);
        }
        if ((string) $row->batch_id !== (string) $row->id || (int) $row->delta < 1) {
            throw new HrisError('validation_failed', 'Hanya baris perolehan yang bisa dikoreksi kedaluwarsanya.', 422);
        }
        $jenis = self::assertJenis((string) $row->jenis);
        if ($jenis !== 'PH') {
            throw new HrisError('validation_failed', 'Hanya saldo PH yang punya kedaluwarsa.', 422);
        }
        $mentah = $kedaluwarsaBaru === null ? '' : trim($kedaluwarsaBaru);
        $baru = $mentah === '' ? null : PunchRules::tglValid($mentah);
        if ($mentah !== '' && $baru === null) {
            throw new HrisError('validation_failed', 'Tanggal hangus harus YYYY-MM-DD.', 422);
        }
        $lama = $row->kedaluwarsa?->format('Y-m-d');
        if ($baru === $lama) {
            return $row;
        }
        if ($baru !== null && $baru < $row->tanggal->format('Y-m-d')) {
            throw new HrisError('validation_failed', 'Tanggal hangus tidak boleh sebelum tanggal perolehan.', 422);
        }
        $terpakai = HrisSaldoMutasi::query()->where('batch_id', $row->id)->where('id', '!=', $row->id)->exists();
        if ($terpakai && $this->urutanFifo((string) $row->user_id, $jenis, null)
            !== $this->urutanFifo((string) $row->user_id, $jenis, [(string) $row->id => $baru])) {
            throw new HrisError('validation_failed', 'Koreksi ditolak: batch sudah terpakai, urutan FIFO tidak boleh berubah.', 422);
        }

        return self::atomic(function () use ($by, $row, $jenis, $baru, $lama) {
            self::lockLedger((string) $row->user_id, $jenis);
            $row->fill(['kedaluwarsa' => $baru])->save();
            $this->audit->record($by, 'kedaluwarsa_dikoreksi', 'hris_saldo_mutasi', (string) $row->user_id,
                ['mutasi_id' => (string) $row->id, 'jenis' => $jenis, 'dari' => $lama, 'ke' => $baru]);

            return $row->fresh();
        });
    }

    /**
     * Batch ids with remainder, oldest-expiry first (NULL last) — the same
     * order batchFIFO serves, with one expiry overridden but unsaved. The
     * preview half of the koreksi FIFO guard.
     *
     * @param  array<string,string|null>  $ganti  batch id => preview expiry
     * @return array<int,string>
     */
    private function urutanFifo(string $userId, string $jenis, ?array $ganti): array
    {
        $earn = HrisSaldoMutasi::query()->where('user_id', $userId)->where('jenis', $jenis)
            ->whereColumn('batch_id', 'id')->get();
        $list = [];
        foreach ($earn as $e) {
            if ($this->sisaBatch($e->id) <= 0) {
                continue;
            }
            $kunci = (string) $e->id;
            $exp = array_key_exists($kunci, $ganti ?? []) ? $ganti[$kunci] : $e->kedaluwarsa?->format('Y-m-d');
            $list[] = ['id' => $kunci, 'exp' => $exp, 'tgl' => $e->tanggal->format('Y-m-d')];
        }
        usort($list, static fn ($a, $b): int => [($a['exp'] === null), ($a['exp'] ?? ''), $a['tgl'], $a['id']]
            <=> [($b['exp'] === null), ($b['exp'] ?? ''), $b['tgl'], $b['id']]);

        return array_column($list, 'id');
    }

    /**
     * Bulk opening-balance import for the Talenta comparison: validates
     * every row, reports per-row failures, writes via earn() (idempotent
     * per kunci). With $coba the whole batch rolls back after reporting —
     * the same --coba semantics as hris:impor-karyawan.
     *
     * @param  array<int,array<string,mixed>>  $rows
     * @return array{dibuat:int, dilewati:int, galat:array<int,array{baris:int,pesan:string}>, coba:bool}
     */
    public function impor(array $rows, string $by, bool $coba = false): array
    {
        $lapor = ['dibuat' => 0, 'dilewati' => 0, 'galat' => [], 'coba' => $coba];
        DB::connection('core')->beginTransaction();
        try {
            $n = 0;
            foreach ($rows as $r) {
                $n++;
                try {
                    if (! is_array($r)) {
                        throw new HrisError('validation_failed', "Baris {$n}: baris harus objek.", 422);
                    }
                    $lapor[$this->imporBaris($r, $n)]++;
                } catch (HrisError $e) {
                    $lapor['galat'][] = ['baris' => $n, 'pesan' => $e->getMessage()];
                }
            }
            $this->audit->record($by, 'saldo_diimpor', 'hris_saldo_mutasi', '',
                ['dibuat' => $lapor['dibuat'], 'coba' => $coba]);
            if ($coba) {
                DB::connection('core')->rollBack();
            } else {
                DB::connection('core')->commit();
            }
        } catch (\Throwable $e) {
            DB::connection('core')->rollBack();
            throw $e;
        }

        return $lapor;
    }

    /** One import row: validated, idempotent per kunci. @return 'dibuat'|'dilewati' */
    private function imporBaris(array $r, int $baris): string
    {
        try {
            $jenis = self::assertJenis(self::s($r['jenis'] ?? ''));
        } catch (HrisError) {
            throw new HrisError('validation_failed', "Baris {$baris}: jenis saldo harus PH atau CUTI.", 422);
        }
        $user = self::s($r['user'] ?? $r['user_id'] ?? '');
        $jumlah = (int) ($r['jumlah'] ?? 0);
        $tanggal = PunchRules::tglValid($r['tanggal'] ?? '');
        $mentahHangus = self::s($r['kedaluwarsa'] ?? '');
        $kedaluwarsa = $mentahHangus === '' ? null : PunchRules::tglValid($mentahHangus);
        if ($user === '' || $jumlah < 1 || $tanggal === '') {
            throw new HrisError('validation_failed', "Baris {$baris}: butuh user, jumlah ≥ 1 dan tanggal YYYY-MM-DD.", 422);
        }
        if ($mentahHangus !== '' && $kedaluwarsa === null) {
            throw new HrisError('validation_failed', "Baris {$baris}: tanggal hangus harus YYYY-MM-DD.", 422);
        }
        // A PH row without an expiry gets the same default as earns and
        // adjustments (tanggal + 3 months); CUTI never expires.
        if ($kedaluwarsa === null && $jenis === 'PH') {
            $kedaluwarsa = self::tambahBulan($tanggal, 3);
        }
        $kunci = self::s($r['kunci'] ?? '');
        $sumberId = $kunci !== '' ? mb_substr($kunci, 0, 96) : 'IMPOR-'.strtolower((string) Str::ulid());
        if (HrisSaldoMutasi::query()->where('sumber_tipe', 'IMPOR')->where('sumber_id', $sumberId)->exists()) {
            return 'dilewati';
        }
        $this->earn($user, $jenis, $jumlah, 'IMPOR', $sumberId, $tanggal, $kedaluwarsa, self::s($r['catatan'] ?? ''));

        return 'dibuat';
    }

    /**
     * Parse an uploaded .json or .csv import file into impor rows. CSV
     * columns: user,jenis,jumlah,tanggal[,kedaluwarsa,catatan,kunci] with an
     * optional header row. Mirrors HrisCalendarService::parseFile.
     *
     * @return array<int,array<string,mixed>>
     */
    public static function parseFile(string $bytes, string $nama): array
    {
        $ext = strtolower((string) pathinfo($nama, PATHINFO_EXTENSION));
        if ($ext === 'json') {
            $d = json_decode($bytes, true);
            if (! is_array($d)) {
                throw new HrisError('validation_failed', 'Berkas JSON tidak valid.', 422);
            }
            // Accept both [{…}] and {"mutasi":[{…}]}.
            if (isset($d['mutasi']) && is_array($d['mutasi'])) {
                $d = $d['mutasi'];
            }

            return array_values(array_filter($d, 'is_array'));
        }
        if ($ext === 'csv') {
            $out = [];
            foreach (preg_split('/\r\n|\r|\n/', $bytes) as $line) {
                $line = trim($line);
                if ($line === '') {
                    continue;
                }
                $c = str_getcsv($line);
                if (count($c) < 4) {
                    continue;
                }
                if (strtolower(trim((string) $c[0])) === 'user') {
                    continue; // header
                }
                $out[] = ['user' => trim((string) $c[0]), 'jenis' => trim((string) $c[1]),
                    'jumlah' => trim((string) $c[2]), 'tanggal' => trim((string) $c[3]),
                    'kedaluwarsa' => trim((string) ($c[4] ?? '')),
                    'catatan' => trim((string) ($c[5] ?? '')),
                    'kunci' => trim((string) ($c[6] ?? ''))];
            }

            return $out;
        }
        throw new HrisError('validation_failed', 'Berkas harus .json atau .csv.', 422);
    }

    /**
     * Give back what one source consumed (approved request cancelled, or a
     * cell write that failed after deduction): new earn rows mirroring each
     * usage chunk. Idempotent per (PENGEMBALIAN, source): a repeated call
     * returns the existing refund rows.
     *
     * @return array<int,HrisSaldoMutasi>
     */
    public function kembalikan(string $sumberTipe, string $sumberId, string $catatan): array
    {
        $prefix = mb_substr(trim($sumberId), 0, 90);
        $pakai = HrisSaldoMutasi::query()->where('sumber_tipe', $sumberTipe)
            ->where(function ($q) use ($prefix) {
                $q->where('sumber_id', $prefix)->orWhere('sumber_id', 'like', $prefix.'#%');
            })->where('delta', '<', 0)
            ->orderBy('sumber_id')->get();
        if ($pakai->isEmpty()) {
            return [];
        }
        $u0 = $pakai->first();

        return self::atomic(function () use ($pakai, $prefix, $catatan, $u0): array {
            self::lockLedger((string) $u0->user_id, (string) $u0->jenis);
            $ada = HrisSaldoMutasi::query()->where('sumber_tipe', 'PENGEMBALIAN')
                ->where(function ($q) use ($prefix) {
                    $q->where('sumber_id', $prefix)->orWhere('sumber_id', 'like', $prefix.'#%');
                })->get();
            if ($ada->isNotEmpty()) {
                return $ada->all();
            }
            $today = PunchRules::tglWib(PunchRules::ms());
            // One query for every consumed batch's expiry (was one find per usage row).
            $batchIds = array_values(array_unique(array_filter(
                $pakai->pluck('batch_id')->all(), fn ($v) => is_string($v) || is_int($v))));
            $batchRows = $batchIds === []
                ? collect()
                : HrisSaldoMutasi::query()->whereIn('id', $batchIds)->get()->keyBy('id');
            $out = [];
            $n = 0;
            foreach ($pakai as $u) {
                $batch = $u->batch_id ? ($batchRows[$u->batch_id] ?? null) : null;
                $hangus = ($batch && $batch->kedaluwarsa) ? $batch->kedaluwarsa->format('Y-m-d') : null;
                if ($u->jenis === 'PH' && ($hangus === null || $hangus < $today)) {
                    // The original batch is gone or past: return usable balance.
                    $hangus = self::tambahBulan($today, 3);
                }
                $row = HrisSaldoMutasi::query()->create([
                    'user_id' => $u->user_id, 'user_ulid' => null, 'jenis' => $u->jenis, 'delta' => -$u->delta,
                    'sumber_tipe' => 'PENGEMBALIAN', 'sumber_id' => $prefix.($n === 0 ? '' : '#k'.$n),
                    'tanggal' => $today, 'kedaluwarsa' => $u->jenis === 'PH' ? $hangus : null,
                    'catatan' => mb_substr(trim($catatan), 0, 255),
                ]);
                $row->fill(['batch_id' => $row->id])->save();
                $out[] = $row->fresh();
                $n++;
            }

            return $out;
        });
    }

    /**
     * Expire leftover PH batches past kedaluwarsa (L4). Idempotent per batch.
     *
     * @return array{hangus:int,baris:int}
     */
    public function hanguskan(string $today): array
    {
        $today = PunchRules::tglValid($today);
        $hangus = 0;
        $baris = 0;
        $jatuh = HrisSaldoMutasi::query()->where('jenis', 'PH')
            ->whereColumn('batch_id', 'id')
            ->whereNotNull('kedaluwarsa')->where('kedaluwarsa', '<', $today)->get();
        if ($jatuh->isEmpty()) {
            return ['hangus' => 0, 'baris' => 0];
        }
        // One GROUP BY remainder query for all expired batches (was one SUM per batch).
        $sisaMap = HrisSaldoMutasi::query()->whereIn('batch_id', $jatuh->pluck('id')->all())
            ->groupBy('batch_id')->selectRaw('batch_id, SUM(delta) AS sisa')
            ->pluck('sisa', 'batch_id');
        foreach ($jatuh as $e) {
            $sisa = (int) ($sisaMap[$e->id] ?? 0);
            if ($sisa <= 0) {
                continue;
            }
            $ada = HrisSaldoMutasi::query()->where('sumber_tipe', 'KEDALUWARSA')
                ->where('sumber_id', $e->id)->exists();
            if ($ada) {
                continue;
            }
            try {
                HrisSaldoMutasi::query()->create([
                    'user_id' => $e->user_id, 'user_ulid' => null, 'jenis' => 'PH', 'delta' => -$sisa,
                    'sumber_tipe' => 'KEDALUWARSA', 'sumber_id' => $e->id, 'batch_id' => $e->id,
                    'tanggal' => $today, 'kedaluwarsa' => null,
                    'catatan' => 'Hangus '.($e->kedaluwarsa?->format('Y-m-d') ?? ''),
                ]);
                $hangus += $sisa;
                $baris++;
            } catch (QueryException) {
                // Lost a race with another run; the winner's row stands.
            }
        }

        return ['hangus' => $hangus, 'baris' => $baris];
    }

    /**
     * The crew-facing summary: balances, the nearest PH expiry, and the
     * annual CUTI quota (manual grants for now — TODO(mentor) per contract).
     */
    public function ringkas(string $userId, int $jatahCuti): array
    {
        return $this->ringkasBanyak([$userId], [$userId => $jatahCuti])[$userId];
    }

    /**
     * Batch twin of ringkas(): the same summary for many users using a fixed
     * number of queries (saldo SUM, PH earn batches, batch remainders)
     * instead of several per person. Both entry points share bentukRingkas().
     *
     * @param  array<int,string>  $userIds
     * @param  array<string,int>  $jatahPerUser  user id => annual CUTI quota
     * @return array<string,array> user id => same shape as ringkas()
     */
    public function ringkasBanyak(array $userIds, array $jatahPerUser): array
    {
        $ids = array_values(array_unique(array_map(fn ($v) => (string) $v, $userIds)));
        if ($ids === []) {
            return [];
        }
        $today = PunchRules::tglWib(PunchRules::ms());
        // Same 14-day window as the perhatian box (HrisPerhatianService::phSegeraHangus).
        $ambang = date('Y-m-d', strtotime($today.' +14 days'));

        $saldo = [];
        $earns = [];
        $sisa = [];
        foreach (array_chunk($ids, 500) as $chunk) {
            $rows = HrisSaldoMutasi::query()->whereIn('user_id', $chunk)->whereIn('jenis', self::JENIS)
                ->groupBy('user_id', 'jenis')->selectRaw('user_id, jenis, SUM(delta) AS total')->get();
            foreach ($rows as $r) {
                $saldo[(string) $r->user_id][(string) $r->jenis] = (int) $r->total;
            }
            // Same ordering as batchFIFO(); grouping per user in PHP keeps it.
            foreach (HrisSaldoMutasi::query()->whereIn('user_id', $chunk)->where('jenis', 'PH')
                ->whereColumn('batch_id', 'id')
                ->orderByRaw('kedaluwarsa IS NULL, kedaluwarsa ASC')->orderBy('tanggal')->orderBy('id')
                ->get() as $e) {
                $earns[(string) $e->user_id][] = $e;
            }
        }
        $batchIds = [];
        foreach ($earns as $list) {
            foreach ($list as $e) {
                $batchIds[] = $e->id;
            }
        }
        foreach (array_chunk($batchIds, 500) as $chunk) {
            $sisa += HrisSaldoMutasi::query()->whereIn('batch_id', $chunk)
                ->groupBy('batch_id')->selectRaw('batch_id, SUM(delta) AS sisa')
                ->pluck('sisa', 'batch_id')->all();
        }

        $out = [];
        foreach ($ids as $uid) {
            $out[$uid] = self::bentukRingkas(
                $saldo[$uid]['PH'] ?? 0, $saldo[$uid]['CUTI'] ?? 0,
                $earns[$uid] ?? [], $sisa, (int) ($jatahPerUser[$uid] ?? 0), $ambang);
        }

        return $out;
    }

    /**
     * Pure core of ringkas(): shapes already-loaded ledger data.
     *
     * @param  array<int,HrisSaldoMutasi>  $earnsPh  PH earn batches, oldest-expiry first
     * @param  array<string,int|string>  $sisa  batch id => remainder
     */
    private static function bentukRingkas(int $phSaldo, int $cutiSaldo, array $earnsPh, array $sisa, int $jatahCuti, string $ambang): array
    {
        $dekat = [];
        foreach ($earnsPh as $e) {
            $s = (int) ($sisa[$e->id] ?? 0);
            $ked = $e->kedaluwarsa?->format('Y-m-d');
            if ($s > 0 && $ked !== null && $ked <= $ambang) {
                $dekat[] = ['id' => $e->id, 'sisa' => $s, 'kedaluwarsa' => $ked,
                    'tanggal' => $e->tanggal->format('Y-m-d')];
            }
        }

        return [
            'PH' => ['saldo' => $phSaldo, 'hangus_dekat' => $dekat],
            'CUTI' => ['saldo' => $cutiSaldo, 'jatah_tahunan' => $jatahCuti],
        ];
    }

    /**
     * Ledger history, newest first — the console "riwayat mutasi" (C2).
     * Scoping happens in the controller; this only reads one person's rows.
     *
     * @return array<int,array{id:string,tanggal:string,jenis:string,delta:int,sumber:string,catatan:string,kedaluwarsa:string|null}>
     */
    public function riwayat(string $userId, int $batas = 50): array
    {
        $out = [];
        foreach (HrisSaldoMutasi::query()->where('user_id', self::s($userId))
            ->orderByDesc('tanggal')->orderByDesc('id')->limit(max(1, min(200, $batas)))->get() as $m) {
            $out[] = ['id' => $m->id, 'tanggal' => $m->tanggal->format('Y-m-d'),
                'jenis' => $m->jenis, 'delta' => (int) $m->delta,
                'sumber' => trim($m->sumber_tipe.' '.$m->sumber_id),
                'catatan' => (string) $m->catatan,
                'kedaluwarsa' => $m->kedaluwarsa?->format('Y-m-d')];
        }

        return $out;
    }

    public static function tambahBulan(string $ymd, int $n): string
    {
        return Carbon::parse($ymd, 'Asia/Jakarta')->addMonthsNoOverflow($n)->format('Y-m-d');
    }
}
