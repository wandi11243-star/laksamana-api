<?php

declare(strict_types=1);

namespace App\Modules\Hris\Services;

use App\Auth\AccountRepository;
use App\Modules\Hris\Models\HrisKlaim;
use App\Modules\Hris\Models\HrisPayrollRun;
use App\Modules\Jadwal\Services\JadwalService;
use App\Support\Divisi;
use App\Support\Teks;
use Illuminate\Support\Carbon;

/**
 * Reimbursement claims (Task 4): crew file with a mandatory receipt file
 * NAME (struk_nama only, no upload), then a 2-step approval (Kepala
 * Divisi → HR). Every business number comes from pengaturan (Task 2 owns
 * the document): the monthly plafon and the cut-off day. The filing date
 * maps to its run month through cutOffTanggal; a locked run blocks both
 * filing and decisions. Pending rows eat the plafon; settled rows leave
 * the queue. Kasbon/bonus are NOT built here (see docs; those paths 404).
 */
final class HrisKlaimService
{
    public const MENUNGGU_KEPALA = 'MENUNGGU_KEPALA';

    public const MENUNGGU_HR = 'MENUNGGU_HR';

    public const DISETUJUI = 'DISETUJUI';

    public const DITOLAK = 'DITOLAK';

    /** Exact claim categories (frontend copy uses these same words). */
    public const KATEGORI = ['BBM', 'parkir', 'ATK', 'medis', 'dinas'];

    public function __construct(
        private readonly HrisPayrollStrukturService $pengaturan,
        private readonly HrisLingkup $lingkup,
        private readonly HrisAuditService $audit,
        private readonly HrisPeriodeKunci $periode,
        private readonly JadwalService $jadwal,
        private readonly AccountRepository $users,
    ) {}

    /**
     * True when the last create() call inserted a row; false when it
     * replayed an earlier row through an idempotency key. Reset on every
     * call, so the controller can answer 201 vs 200 like the other
     * idempotent submit endpoints (pengajuan, ubah shift, koreksi absen,
     * lembur).
     */
    public bool $dibuat = true;

    /** @param  array{id:string,name:string}  $me */
    public function create(array $me, array $in): HrisKlaim
    {
        $this->dibuat = true;
        $uid = Teks::s($me['id'] ?? '');
        $nama = Teks::s($me['name'] ?? '');
        if ($uid === '') {
            throw new HrisError('unauthenticated', 'Login required.', 401);
        }
        $tanggal = PunchRules::tglValid($in['tanggal'] ?? '');
        if ($tanggal === '') {
            throw new HrisError('validation_failed', 'Tanggal klaim harus YYYY-MM-DD.', 422);
        }
        $kategori = is_array($in['kategori'] ?? null) || is_object($in['kategori'] ?? null)
            ? '' : trim((string) ($in['kategori'] ?? ''));
        if (! in_array($kategori, self::KATEGORI, true)) {
            throw new HrisError('validation_failed',
                'Kategori klaim harus salah satu: '.implode(', ', self::KATEGORI).'.', 422);
        }
        $nominal = $in['nominal'] ?? null;
        if (! is_numeric($nominal) || (int) $nominal != $nominal || (int) $nominal < 1) {
            throw new HrisError('validation_failed', 'Nominal klaim harus rupiah ≥ 1.', 422);
        }
        $nominal = (int) $nominal;
        // Ruling: the receipt is its FILE NAME (no upload) and it is
        // mandatory server-side, not just in the UI.
        $struk = mb_substr(trim(Teks::s($in['struk_nama'] ?? '')), 0, 255);
        if ($struk === '') {
            throw new HrisError('validation_failed',
                'Struk wajib dilampirkan (struk_nama: nama berkas struk).', 422);
        }
        $kunci = Teks::s($in['idempotency_key'] ?? '');
        if (strlen($kunci) > 64) {
            throw new HrisError('validation_failed', 'idempotency_key maksimal 64 karakter.', 422);
        }

        $atur = $this->pengaturan->pengaturan();
        $bulan = self::bulanRun($tanggal, (int) ($atur['cutOffTanggal'] ?? 25));
        // Precedence: the run lock first (a locked month refuses everything),
        // then the plafon check against what the month already promises.
        $this->pastikanRunTerbuka($tanggal, $bulan);
        $this->pastikanPlafon($uid, $bulan, $nominal, (int) ($atur['plafonKlaim'] ?? 0));

        $row = HrisKlaim::query()->getConnection()->transaction(function () use (
            $uid, $tanggal, $kategori, $nominal, $struk, $kunci) {
            if ($kunci !== '') {
                $sama = HrisKlaim::query()->where('user_id', $uid)
                    ->where('idempotency_key', $kunci)->lockForUpdate()->first();
                if ($sama) {
                    // Same key + same payload replays the old row (twin of the
                    // lembur replay); anything else is a key clash. Only a
                    // still-waiting row replays.
                    $cocok = in_array($sama->status, [self::MENUNGGU_KEPALA, self::MENUNGGU_HR], true)
                        && (string) $sama->tanggal->format('Y-m-d') === $tanggal
                        && (string) $sama->kategori === $kategori
                        && (int) $sama->nominal === $nominal
                        && (string) $sama->struk_nama === $struk;
                    if (! $cocok) {
                        throw new HrisError('idempotency_bentrok',
                            'Kunci ini sudah dipakai klaim lain. Pakai kunci baru.', 409);
                    }
                    $this->dibuat = false;

                    return $sama;
                }
            }

            return HrisKlaim::query()->create([
                'user_id' => $uid, 'tanggal' => $tanggal, 'kategori' => $kategori,
                'nominal' => $nominal, 'struk_nama' => $struk,
                'status' => self::MENUNGGU_KEPALA,
                'idempotency_key' => $kunci === '' ? null : $kunci,
            ]);
        });
        $this->audit->record($nama, 'klaim_diajukan', 'hris_klaim', $row->id,
            ['tanggal' => $tanggal, 'kategori' => $kategori, 'nominal' => $nominal, 'bulan_run' => $bulan]);

        return $row;
    }

    /** @param  array{id:string,name:string}  $me */
    public function putuskanKepala(array $me, HrisKlaim $row, string $status, string $nota): HrisKlaim
    {
        return HrisKlaim::query()->getConnection()->transaction(fn () => $this->kepalaTerkunci(
            $me, HrisKlaim::query()->lockForUpdate()->findOrFail($row->id), $status, $nota));
    }

    /** @param  array{id:string,name:string}  $me */
    public function putuskanHr(array $me, HrisKlaim $row, string $status, string $nota): HrisKlaim
    {
        return HrisKlaim::query()->getConnection()->transaction(fn () => $this->hrTerkunci(
            $me, HrisKlaim::query()->lockForUpdate()->findOrFail($row->id), $status, $nota));
    }

    private function kepalaTerkunci(array $me, HrisKlaim $row, string $status, string $nota): HrisKlaim
    {
        $status = strtoupper(trim($status));
        if ($status !== self::DISETUJUI && $status !== self::DITOLAK) {
            throw new HrisError('validation_failed', 'Keputusan hanya boleh DISETUJUI atau DITOLAK.', 422);
        }
        if ($row->status !== self::MENUNGGU_KEPALA) {
            throw new HrisError('already_decided', 'Klaim ini sudah diputus.', 409);
        }
        $this->pastikanKepala($me, $row->user_id);
        $this->pastikanRunTerbuka((string) $row->tanggal->format('Y-m-d'),
            self::bulanRun((string) $row->tanggal->format('Y-m-d'),
                (int) ($this->pengaturan->pengaturan()['cutOffTanggal'] ?? 25)));
        $nota = mb_substr(trim($nota), 0, 255);
        if ($status === self::DITOLAK && $nota === '') {
            throw new HrisError('validation_failed', 'Penolakan wajib disertai catatan untuk kru.', 422);
        }
        $nama = Teks::s($me['name'] ?? '');
        $row->fill(['status' => $status === self::DISETUJUI ? self::MENUNGGU_HR : self::DITOLAK])->save();
        $this->audit->record($nama, 'klaim_diputus_kepala', 'hris_klaim', $row->id,
            ['status' => $row->status]);

        return $row->fresh();
    }

    private function hrTerkunci(array $me, HrisKlaim $row, string $status, string $nota): HrisKlaim
    {
        $this->lingkup->assertHr($me, 'Memutus klaim');
        $uid = Teks::s($me['id'] ?? '');
        if ($uid === $row->user_id) {
            throw new HrisError('forbidden', 'Klaim sendiri tidak bisa diputus sendiri.', 403);
        }
        $status = strtoupper(trim($status));
        if ($status !== self::DISETUJUI && $status !== self::DITOLAK) {
            throw new HrisError('validation_failed', 'Keputusan hanya boleh DISETUJUI atau DITOLAK.', 422);
        }
        if ($row->status !== self::MENUNGGU_HR) {
            throw new HrisError('already_decided', 'Klaim ini sudah diputus.', 409);
        }
        $atur = $this->pengaturan->pengaturan();
        $this->pastikanRunTerbuka((string) $row->tanggal->format('Y-m-d'),
            self::bulanRun((string) $row->tanggal->format('Y-m-d'),
                (int) ($atur['cutOffTanggal'] ?? 25)));
        $nota = mb_substr(trim($nota), 0, 255);
        if ($status === self::DITOLAK && $nota === '') {
            throw new HrisError('validation_failed', 'Penolakan wajib disertai catatan untuk kru.', 422);
        }
        // The plafon is re-checked at settlement: a lowered plafon (or a
        // crowded month) refuses the payout here, not silently overpays.
        if ($status === self::DISETUJUI) {
            $this->pastikanPlafon($row->user_id,
                self::bulanRun((string) $row->tanggal->format('Y-m-d'),
                    (int) ($atur['cutOffTanggal'] ?? 25)),
                0, (int) ($atur['plafonKlaim'] ?? 0));
        }
        $nama = Teks::s($me['name'] ?? '');
        $row->fill(['status' => $status])->save();
        $this->audit->record($nama, 'klaim_diputus_hr', 'hris_klaim', $row->id,
            ['status' => $status]);

        return $row->fresh();
    }

    // ------------------------------------------------------------------ read

    /** @return array<string,mixed> */
    public function shape(HrisKlaim $row): array
    {
        $atur = $this->pengaturan->pengaturan();
        $tanggal = (string) $row->tanggal->format('Y-m-d');

        return [
            'id' => $row->id, 'user_id' => $row->user_id, 'nama' => $this->namaUser($row->user_id),
            'tanggal' => $tanggal, 'kategori' => (string) $row->kategori,
            'nominal' => (int) $row->nominal, 'struk_nama' => (string) $row->struk_nama,
            'status' => $row->status,
            'bulan_run' => self::bulanRun($tanggal, (int) ($atur['cutOffTanggal'] ?? 25)),
            'plafon' => (int) ($atur['plafonKlaim'] ?? 0),
            'diajukan_at' => $row->created_at === null ? null : (int) $row->created_at->timestamp * 1000,
            'berubah' => (int) $row->version,
        ];
    }

    // ---------------------------------------------------------------- helpers

    /**
     * Run month for a work date through the Task 1 cut-off gate: dates up
     * to cutOffTanggal belong to their own month, later dates roll into the
     * next run (same rule as lembur).
     */
    public static function bulanRun(string $tanggal, int $cutOff): string
    {
        $bulan = substr($tanggal, 0, 7);
        if (HrisPayrollHitung::dalamPeriodeCutOff($tanggal, $bulan, $cutOff)) {
            return $bulan;
        }

        return Carbon::parse($tanggal, 'Asia/Jakarta')->addMonthNoOverflow()->format('Y-m');
    }

    /**
     * Monthly plafon from pengaturan, counting what is already promised:
     * waiting rows (kepala + HR) plus approved ones. Rejected rows free
     * the plafon again. $tambahan is the new filing on top (0 when the
     * row is already in the queue, e.g. at HR settlement).
     */
    private function pastikanPlafon(string $uid, string $bulan, int $tambahan, int $plafon): void
    {
        $cutOff = (int) ($this->pengaturan->pengaturan()['cutOffTanggal'] ?? 25);
        $pakai = 0;
        // No try/catch on purpose: a DB read failure must propagate (500),
        // never silently pass as an empty queue (fallback-open).
        $rows = HrisKlaim::query()->where('user_id', $uid)
            ->whereIn('status', [self::MENUNGGU_KEPALA, self::MENUNGGU_HR, self::DISETUJUI])->get();
        foreach ($rows as $r) {
            $tgl = (string) $r->tanggal->format('Y-m-d');
            if (self::bulanRun($tgl, $cutOff) === $bulan) {
                $pakai += (int) $r->nominal;
            }
        }
        if ($pakai + $tambahan > $plafon) {
            throw new HrisError('plafon_terlampaui',
                "Plafon klaim bulan {$bulan} terlampaui (terpakai {$pakai}, plafon {$plafon}).", 422,
                ['bulan' => $bulan, 'terpakai' => $pakai, 'plafon' => $plafon]);
        }
    }

    private function pastikanRunTerbuka(string $tanggal, string $bulan): void
    {
        $this->periode->pastikanTerbuka($tanggal);
        // No try/catch on purpose: a DB read failure must propagate (500),
        // never silently pass as an unlocked run (fallback-open).
        $run = HrisPayrollRun::query()->where('bulan', $bulan)->first();
        if ($run && strtoupper((string) $run->status) === 'TERKUNCI') {
            throw new HrisError('run_terkunci',
                "Run {$bulan} sudah dikunci. Klaim tanggal {$tanggal} ikut run berikutnya.", 409,
                ['bulan' => $bulan]);
        }
    }

    private function pastikanKepala(array $me, string $requesterId): void
    {
        $uid = Teks::s($me['id'] ?? '');
        if ($uid === $requesterId) {
            throw new HrisError('forbidden', 'Klaim sendiri tidak bisa diputus sendiri.', 403);
        }
        $div = $this->requesterDivisi($requesterId);
        if ($this->lingkup->isHead($me) && in_array($div, $this->lingkup->headDivisi($me), true)) {
            return;
        }
        // No head for this division: HR takes the head step too.
        try {
            $adaKepala = $div !== Divisi::NONSHIFT && $this->jadwal->divHasHead($div);
        } catch (\Throwable) {
            $adaKepala = false;
        }
        if ($this->lingkup->isHr($me) && ! $adaKepala) {
            return;
        }
        throw new HrisError('forbidden', 'Tahap ini menunggu Kepala Divisi yang bersangkutan.', 403);
    }

    private function requesterDivisi(string $userId): string
    {
        try {
            return $this->jadwal->divisiUser($userId);
        } catch (\Throwable) {
            return Divisi::NONSHIFT;
        }
    }

    private function namaUser(string $userId): string
    {
        try {
            $u = $this->users->userById($userId);

            return $u ? (string) ($u['name'] ?? $userId) : $userId;
        } catch (\Throwable) {
            return $userId;
        }
    }
}
