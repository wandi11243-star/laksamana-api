<?php

declare(strict_types=1);

namespace App\Modules\Hris\Services;

use App\Auth\AccountRepository;
use App\Modules\Hris\Models\HrisKaryawan;
use App\Modules\Hris\Models\HrisPengajuan;
use App\Modules\Hris\Models\HrisRosterEvent;
use App\Modules\Hris\Models\HrisSaldoMutasi;
use App\Modules\Jadwal\Services\JadwalService;
use App\Support\Divisi;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * CUTI/PH/IZIN requests (L1): crew file, Kepala Divisi decides first, HRD
 * decides second. Approval deducts the FIFO ledger and writes Jadwal cells
 * (CUTI→CUTI, IZIN→IZIN, PH→OFF with a "PH 25 Des" note) so the old roster
 * screens keep showing a correct roster; the v1 Jadwal contract is untouched.
 *
 * Balance is deducted at APPROVAL, not at filing, so nothing is locked while
 * a request waits. Cancelling an approved request refunds through new earn
 * rows and deletes the written cells.
 */
final class HrisRequestService
{
    public const JENIS = ['CUTI', 'PH', 'IZIN'];

    public const BULAN_ID = ['Jan', 'Feb', 'Mar', 'Apr', 'Mei', 'Jun', 'Jul', 'Agu', 'Sep', 'Okt', 'Nov', 'Des'];

    public function __construct(
        private readonly HrisBalanceService $saldo,
        private readonly HrisAuditService $audit,
        private readonly HrisLingkup $lingkup,
        private readonly JadwalService $jadwal,
        private readonly Divisi $divisi,
        private readonly AccountRepository $users,
        private readonly HrisRosterEventService $event,
        private readonly HrisShiftService $shift,
        private readonly HrisPeriodeKunci $periode,
    ) {}

    /** @var array<string,string> user_id → display name (best-effort, per request) */
    private array $namaCache = [];

    private function namaUser(string $userId): string
    {
        if (! isset($this->namaCache[$userId])) {
            try {
                $u = $this->users->userById($userId);
                $this->namaCache[$userId] = $u ? (string) ($u['name'] ?? $userId) : $userId;
            } catch (\Throwable) {
                $this->namaCache[$userId] = $userId;
            }
        }

        return $this->namaCache[$userId];
    }

    /**
     * Pre-warm the per-request name cache in ONE query (twin of
     * HrisAttendanceService::hangatkanNama for the request list).
     *
     * @param  array<int,string>  $userIds
     */
    private function hangatkanNama(array $userIds): void
    {
        $kurang = [];
        foreach ($userIds as $u) {
            $u = is_array($u) || is_object($u) ? '' : trim((string) $u);
            if ($u !== '' && ! isset($this->namaCache[$u])) {
                $kurang[] = $u;
            }
        }
        if ($kurang === []) {
            return;
        }
        try {
            foreach ($this->users->namesByIds($kurang) as $id => $nama) {
                $id = (string) $id;
                $this->namaCache[$id] = $nama !== '' ? $nama : $id;
            }
        } catch (\Throwable) {
            // Best-effort: unknown names fall back per row in namaUser().
        }
        foreach ($kurang as $u) {
            $this->namaCache[$u] ??= $u;
        }
    }

    private static function s(mixed $v): string
    {
        return is_array($v) || is_object($v) ? '' : trim((string) $v);
    }

    public static function assertJenis(string $jenis): string
    {
        $jenis = strtoupper(trim($jenis));
        if (! in_array($jenis, self::JENIS, true)) {
            throw new HrisError('validation_failed', 'Jenis pengajuan harus CUTI, PH, atau IZIN.', 422);
        }

        return $jenis;
    }

    /** Inclusive calendar-day count. */
    public static function hariInclusive(string $dari, string $sampai): int
    {
        return (int) Carbon::parse($dari, 'Asia/Jakarta')->diffInDays(Carbon::parse($sampai, 'Asia/Jakarta')) + 1;
    }

    // ---------------------------------------------------------------- create

    /** @param  array{id:string,name:string}  $me */
    public function create(array $me, array $in): HrisPengajuan
    {
        $uid = self::s($me['id'] ?? '');
        $nama = self::s($me['name'] ?? '');
        if ($uid === '') {
            throw new HrisError('unauthenticated', 'Login required.', 401);
        }
        $jenis = self::assertJenis(self::s($in['jenis'] ?? ''));
        $dari = PunchRules::tglValid($in['dari'] ?? '');
        $sampai = PunchRules::tglValid($in['sampai'] ?? $in['dari'] ?? '');
        if ($dari === '' || $sampai === '') {
            throw new HrisError('validation_failed', 'Pengajuan butuh dari & sampai (YYYY-MM-DD).', 422);
        }
        if ($sampai < $dari) {
            [$dari, $sampai] = [$sampai, $dari];
        }
        $hari = self::hariInclusive($dari, $sampai);
        if ($hari > 31) {
            throw new HrisError('validation_failed', 'Satu pengajuan maksimal 31 hari.', 422);
        }
        $alasan = mb_substr(trim(self::s($in['alasan'] ?? '')), 0, 500);
        if ($alasan === '') {
            throw new HrisError('validation_failed', 'Alasan pengajuan wajib diisi.', 422);
        }
        $lampiran = self::storeLampiran($in['lampiran'] ?? null, self::s($in['lampiran_nama'] ?? ''), $uid);
        if ($jenis === 'IZIN' && $lampiran === null) {
            throw new HrisError('validation_failed', 'Pengajuan IZIN wajib melampirkan bukti.', 422);
        }
        if ($jenis !== 'IZIN') {
            $sisa = $this->saldo->saldo($uid, $jenis);
            if ($sisa < $hari) {
                throw new HrisError('saldo_kurang', "Saldo {$jenis} kurang: sisa {$sisa}, butuh {$hari}.", 422,
                    ['saldo' => $sisa, 'butuh' => $hari]);
            }
        }
        $row = HrisPengajuan::query()->create([
            'user_id' => $uid, 'user_ulid' => null, 'jenis' => $jenis,
            'tgl_mulai' => $dari, 'tgl_selesai' => $sampai, 'hari' => $hari, 'alasan' => $alasan,
            'lampiran_path' => $lampiran['path'] ?? null,
            'lampiran_nama' => $lampiran['nama'] ?? null,
            'lampiran_mime' => $lampiran['mime'] ?? null,
            'status' => 'MENUNGGU',
        ]);
        $this->audit->record($nama, 'pengajuan_dibuat', 'hris_pengajuan', $row->id,
            ['jenis' => $jenis, 'hari' => $hari]);

        return $row;
    }

    // ---------------------------------------------------------------- read

    /** @param  array<int,string>|null  $userIds */
    public function list(?array $userIds, ?string $status, ?string $jenis): array
    {
        $q = HrisPengajuan::query()->orderByDesc('created_at');
        if ($userIds !== null) {
            $q->whereIn('user_id', $userIds === [] ? ['__tidak_ada__'] : $userIds);
        }
        $status = strtoupper(self::s($status ?? ''));
        if ($status !== '') {
            $q->where('status', $status);
        }
        $jenis = self::s($jenis ?? '');
        if ($jenis !== '') {
            $q->where('jenis', self::assertJenis($jenis));
        }
        $out = [];
        $rows = $q->limit(500)->get();
        $this->hangatkanNama($rows->pluck('user_id')->all());
        foreach ($rows as $r) {
            $out[] = $this->shape($r);
        }

        return $out;
    }

    public function shape(HrisPengajuan $r): array
    {
        return [
            'id' => $r->id, 'user_id' => $r->user_id, 'nama' => $this->namaUser($r->user_id),
            'jenis' => $r->jenis,
            'tgl_mulai' => $r->tgl_mulai->format('Y-m-d'), 'tgl_selesai' => $r->tgl_selesai->format('Y-m-d'),
            'hari' => (int) $r->hari, 'alasan' => $r->alasan,
            'ada_lampiran' => $r->lampiran_path ? true : false,
            'lampiran_nama' => $r->lampiran_nama,
            'lampiran_url' => $r->lampiran_path ? "/api/v1/hris/requests/{$r->id}/lampiran" : null,
            'status' => $r->status,
            'head_oleh' => $r->head_oleh, 'head_at' => (int) $r->head_at, 'head_nota' => $r->head_nota,
            'hrd_oleh' => $r->hrd_oleh, 'hrd_at' => (int) $r->hrd_at, 'hrd_nota' => $r->hrd_nota,
            'berubah' => (int) $r->version,
        ];
    }

    public function lampiranPath(string $id): ?array
    {
        $row = HrisPengajuan::query()->find(self::s($id));
        if (! $row || ! $row->lampiran_path) {
            return null;
        }
        $key = 'hris-lampiran/'.$row->lampiran_path;
        if (! Storage::disk('local')->exists($key)) {
            return null;
        }

        return ['file' => Storage::disk('local')->path($key),
            'nama' => $row->lampiran_nama ?: 'lampiran',
            'mime' => $row->lampiran_mime ?: 'application/octet-stream'];
    }

    // ---------------------------------------------------------------- cancel

    /**
     * Cancel: the requester while waiting; HR any time before final, and
     * after approval with refund + Jadwal cell cleanup.
     */
    public function cancel(array $me, HrisPengajuan $row, ?int $berubah = null): HrisPengajuan
    {
        return self::atomic(fn () => $this->cancelLocked($me,
            HrisPengajuan::query()->lockForUpdate()->findOrFail($row->id), $berubah));
    }

    private function cancelLocked(array $me, HrisPengajuan $row, ?int $berubah): HrisPengajuan
    {
        $uid = self::s($me['id'] ?? '');
        $nama = self::s($me['name'] ?? '');
        if ($berubah !== null && (int) $row->version !== $berubah) {
            throw new HrisError('version_conflict', 'Pengajuan sudah berubah. Muat ulang dulu.', 409);
        }
        $isHr = $this->lingkup->isHr($me);
        $final = in_array($row->status, ['DISETUJUI', 'DITOLAK', 'DIBATALKAN'], true);
        if ($final && ! ($isHr && $row->status === 'DISETUJUI')) {
            throw new HrisError('validation_failed', 'Pengajuan ini sudah final dan tidak bisa dibatalkan.', 422);
        }
        if (! $isHr && $row->user_id !== $uid) {
            throw new HrisError('forbidden', 'Hanya pengaju atau HR yang bisa membatalkan.', 403);
        }
        if ($row->status === 'DISETUJUI') {
            $mulai = Carbon::parse($row->tgl_mulai, 'Asia/Jakarta');
            for ($i = 0; $i < (int) $row->hari; $i++) {
                $this->periode->pastikanTerbuka($mulai->copy()->addDays($i)->format('Y-m-d'));
            }
            $this->refund($row, $nama);
            $this->writeCells($row, [], true, (string) $row->hrd_oleh, 'pembatalan HR atas pengajuan DISETUJUI');
        }
        self::deleteLampiran($row->lampiran_path);
        $row->fill(['status' => 'DIBATALKAN', 'lampiran_path' => null,
            'lampiran_nama' => null, 'lampiran_mime' => null])->save();
        $this->audit->record($nama, 'pengajuan_dibatalkan', 'hris_pengajuan', $row->id,
            ['jenis' => $row->jenis]);

        return $row->fresh();
    }

    // ---------------------------------------------------------------- decide

    /**
     * One decision endpoint for both steps. MENUNGGU takes the Kepala Divisi
     * of the requester's division (HR only when the division has no head);
     * MENUNGGU_HRD takes HRD. Anything else is already decided.
     */
    public function decide(array $me, HrisPengajuan $row, string $status, string $nota, ?int $berubah = null): HrisPengajuan
    {
        // Locked re-read inside one transaction: two deciders at once queue
        // here, and the second sees the first one's status.
        return self::atomic(fn () => $this->decideLocked($me,
            HrisPengajuan::query()->lockForUpdate()->findOrFail($row->id), $status, $nota, $berubah));
    }

    /** @template T @param callable():T $fn @return T */
    private static function atomic(callable $fn): mixed
    {
        return HrisPengajuan::query()->getConnection()->transaction($fn);
    }

    private function decideLocked(array $me, HrisPengajuan $row, string $status, string $nota, ?int $berubah): HrisPengajuan
    {
        $nama = self::s($me['name'] ?? '');
        $status = strtoupper(self::s($status));
        if ($status !== 'DISETUJUI' && $status !== 'DITOLAK') {
            throw new HrisError('validation_failed', 'Keputusan hanya boleh DISETUJUI atau DITOLAK.', 422);
        }
        $nota = mb_substr(self::s($nota), 0, 255);
        if ($status === 'DITOLAK' && $nota === '') {
            throw new HrisError('validation_failed', 'Penolakan wajib disertai catatan untuk kru.', 422);
        }
        if ($berubah !== null && (int) $row->version !== $berubah) {
            throw new HrisError('version_conflict', 'Pengajuan sudah berubah. Muat ulang dulu.', 409);
        }
        $now = PunchRules::ms();
        $isHr = $this->lingkup->isHr($me);

        if ($row->status === 'MENUNGGU') {
            $this->assertHeadStep($me, $row, $isHr);
            $row->fill([
                'head_oleh_id' => self::s($me['id'] ?? ''), 'head_oleh' => mb_substr($nama, 0, 120),
                'head_at' => $now, 'head_nota' => $nota,
                'status' => $status === 'DISETUJUI' ? 'MENUNGGU_HRD' : 'DITOLAK',
            ])->save();
            $this->audit->record($nama, 'pengajuan_diputus_kepala', 'hris_pengajuan', $row->id,
                ['status' => $row->status]);

            return $row->fresh();
        }
        if ($row->status === 'MENUNGGU_HRD') {
            if (! $isHr) {
                throw new HrisError('forbidden', 'Tahap ini menunggu keputusan HRD.', 403);
            }
            if (self::s($me['id'] ?? '') === $row->user_id) {
                throw new HrisError('forbidden', 'Pengajuan sendiri tidak bisa diputus sendiri.', 403);
            }
            if ($status === 'DISETUJUI') {
                $this->approve($row, $nama);
            }
            $row->fill([
                'hrd_oleh_id' => self::s($me['id'] ?? ''), 'hrd_oleh' => mb_substr($nama, 0, 120),
                'hrd_at' => $now, 'hrd_nota' => $nota, 'status' => $status,
            ])->save();
            $this->audit->record($nama, 'pengajuan_diputus_hrd', 'hris_pengajuan', $row->id,
                ['status' => $status]);

            return $row->fresh();
        }
        throw new HrisError('already_decided', 'Pengajuan ini sudah diputus.', 409);
    }

    // ---------------------------------------------------------------- approval

    private function approve(HrisPengajuan $row, string $hrdName): void
    {
        $mulai = Carbon::parse($row->tgl_mulai, 'Asia/Jakarta');
        for ($i = 0; $i < (int) $row->hari; $i++) {
            $this->periode->pastikanTerbuka($mulai->copy()->addDays($i)->format('Y-m-d'));
        }
        // Deduct first (saldo_kurang leaves the state untouched), then write
        // the cells; a cell failure refunds the deduction.
        $pakai = [];
        if ($row->jenis !== 'IZIN') {
            try {
                $pakai = $this->saldo->gunakan($row->user_id, $row->jenis, (int) $row->hari,
                    'PENGAJUAN', $row->id, $row->jenis.' '.$row->tgl_mulai.' s.d. '.$row->tgl_selesai);
            } catch (HrisError $e) {
                if ($e->errorCode === 'saldo_kurang') {
                    throw new HrisError('saldo_kurang',
                        "Saldo {$row->jenis} tidak cukup lagi (dipakai pengajuan lain). Tetap menunggu.", 422, $e->details);
                }
                throw $e;
            }
        }
        try {
            $this->writeCells($row, $this->cellRows($row), false, $hrdName);
        } catch (\Throwable $e) {
            if ($pakai !== []) {
                $this->saldo->kembalikan('PENGAJUAN', $row->id, 'Gagal tulis Jadwal, dikembalikan');
            }
            $msg = $e instanceof HrisError ? $e->getMessage()
                : trim((string) preg_replace('/^tidak_berhak:\s*/', '', $e->getMessage()));
            throw new HrisError('jadwal_tulis_ditolak',
                'Sel Jadwal gagal ditulis ('.$msg.'). Minta admin Jadwal memberi hak tulis, lalu putuskan lagi.', 422);
        }
    }

    /** Refund an approved request: new earn rows mirroring the usage chunks. */
    private function refund(HrisPengajuan $row, string $by): void
    {
        if ($row->jenis !== 'IZIN') {
            $this->saldo->kembalikan('PENGAJUAN', $row->id, 'Pembatalan pengajuan '.$row->id);
        }
        $this->audit->record($by, 'pengajuan_dikembalikan', 'hris_pengajuan', $row->id, []);
    }

    /** @return array<int,array{u:string,d:string,t:string,m:string,s:string,n:string}> */
    private function cellRows(HrisPengajuan $row): array
    {
        $kode = $row->jenis === 'PH' ? 'OFF' : $row->jenis;
        $mulai = Carbon::parse($row->tgl_mulai, 'Asia/Jakarta');
        $rows = [];
        for ($i = 0; $i < (int) $row->hari; $i++) {
            $d = $mulai->copy()->addDays($i)->format('Y-m-d');
            $rows[] = ['u' => $row->user_id, 'd' => $d, 't' => $kode, 'm' => '', 's' => '',
                'n' => $this->cellNote($row, $d)];
        }

        return $rows;
    }

    private function cellNote(HrisPengajuan $row, string $d): string
    {
        if ($row->jenis === 'PH') {
            $c = Carbon::parse($d, 'Asia/Jakarta');

            return 'PH '.$c->day.' '.self::BULAN_ID[$c->month - 1];
        }

        return $row->jenis === 'CUTI' ? 'Cuti' : 'Izin';
    }

    /**
     * Write (or delete) Jadwal cells with the approving head's authority —
     * the head approved the absence, so the roster consequence carries the
     * same authority as the head writing it themselves. The trail names the
     * acting HRD official: `HRIS:<name>`. Every changed cell also lands a
     * roster event (issue #346), so Kelola can trace it later.
     */
    private function writeCells(HrisPengajuan $row, array $rows, bool $hapus, string $aktor, ?string $catatan = null): void
    {
        $u = ['id' => $row->head_oleh_id, 'name' => $row->head_oleh, 'adminModules' => []];
        $jejak = 'HRIS:'.($aktor !== '' ? $aktor : '?');
        $kunci = [];
        foreach ($rows as $c) {
            $kunci[(string) ($c['u'] ?? '').'|'.(string) ($c['d'] ?? '')] = $c;
        }
        $defs = [];
        foreach ($this->shift->list() as $x) {
            $defs[(string) $x['kode']] = $x;
        }
        if ($hapus) {
            $hapusRows = [];
            foreach ($this->cellRows($row) as $c) {
                $hapusRows[] = ['u' => $c['u'], 'd' => $c['d']];
                $kunci[(string) $c['u'].'|'.(string) $c['d']] = $c + ['hapus' => true];
            }
            $result = $this->jadwal->saveCells([], $hapusRows, $jejak, $u, true);
            $this->catatEvent($row, $kunci, $result['before'] ?? [], $aktor, $catatan ?? (string) $row->alasan, $defs);
        } else {
            $result = $this->jadwal->saveCells($rows, [], $jejak, $u, true);
            $this->catatEvent($row, $kunci, $result['before'] ?? [], $aktor, $catatan ?? (string) $row->alasan, $defs);
        }
    }

    /** One roster event per cell the request actually changed. */
    private function catatEvent(HrisPengajuan $row, array $kunci, array $lama, string $aktor, string $catatan,
        array $defs): void
    {
        $karyawan = HrisKaryawan::query()->where('user_id', $row->user_id)->first();
        $divKode = $karyawan?->divisi?->kode;
        if ($divKode === null || $divKode === '') {
            try {
                $divKode = $this->jadwal->divisiUser($row->user_id);
            } catch (\Throwable) {
                $divKode = '';
            }
        }
        foreach ($kunci as $k => $c) {
            [, $d] = explode('|', $k, 2) + [null, null];
            $sebelum = $lama[$k] ?? null;
            $sesudah = ! empty($c['hapus']) ? null : ['kode' => (string) ($c['t'] ?? ''),
                'm' => (string) ($c['m'] ?? ''), 's' => (string) ($c['s'] ?? ''), 'n' => (string) ($c['n'] ?? '')];
            if ($this->selSama($sebelum, $sesudah)) {
                continue;
            }
            $this->event->catat(HrisRosterEvent::PENGAJUAN, $aktor, [
                'user_id' => $row->user_id, 'divisi_kode' => $divKode,
                'tanggal_kerja' => (string) $d,
                'sel_lama' => $sebelum === null ? null : $this->potretSel($sebelum, $defs),
                'sel_baru' => $sesudah === null ? null : $this->potretSel($sesudah, $defs),
                'ref_pengajuan_id' => $row->id,
                'diajukan_oleh' => $this->namaUser($row->user_id),
                'diajukan_at' => $row->created_at === null ? null : (int) $row->created_at->timestamp * 1000,
                'diputus_oleh' => $aktor, 'diputus_at' => PunchRules::ms(),
                'catatan' => mb_substr($row->jenis.' '.$catatan, 0, 500),
            ]);
        }
    }

    private static function selSama(?array $a, ?array $b): bool
    {
        if ($a === null || $b === null) {
            return $a === $b;
        }

        return (string) ($a['t'] ?? '') === (string) ($b['kode'] ?? '')
            && self::s($a['m'] ?? '') === self::s($b['m'] ?? '')
            && self::s($a['s'] ?? '') === self::s($b['s'] ?? '');
    }

    private function potretSel(array $c, array $defs): array
    {
        $kode = (string) ($c['t'] ?? $c['kode'] ?? '');
        $def = $defs[$kode] ?? [];
        $m = self::s($c['m'] ?? '');
        $s = self::s($c['s'] ?? '');

        return ['kode' => $kode, 'nama' => (string) ($def['nama'] ?? ''),
            'mulai' => $m !== '' ? $m : (string) ($def['mulai'] ?? ''),
            'selesai' => $s !== '' ? $s : (string) ($def['selesai'] ?? ''),
            'blok' => $def['blok'] ?? [], 'libur' => (bool) ($def['libur'] ?? false),
            'm' => $m, 's' => $s, 'n' => self::s($c['n'] ?? '')];
    }

    // ---------------------------------------------------------------- heads

    private function requesterDivisi(string $userId): string
    {
        try {
            return $this->jadwal->divisiUser($userId);
        } catch (\Throwable) {
            return Divisi::NONSHIFT;
        }
    }

    /**
     * Leave requests awaiting THIS head's step (old rules): requester in
     * the head's division, not self, division has a head. HR's no-head
     * cases stay in Kelola; they are not exposed here.
     *
     * @return array<int,array<string,mixed>>
     */
    public function antreanKepala(array $me): array
    {
        $uid = self::s($me['id'] ?? '');
        if ($uid === '' || ! $this->lingkup->isHead($me)) {
            return [];
        }
        $divs = $this->lingkup->headDivisi($me);
        $out = [];
        $rows = HrisPengajuan::query()->where('status', 'MENUNGGU')->orderBy('created_at')->get();
        $this->hangatkanNama($rows->pluck('user_id')->all());
        foreach ($rows as $r) {
            if ($r->user_id === $uid) {
                continue;
            }
            if (! in_array($this->requesterDivisi($r->user_id), $divs, true)) {
                continue;
            }
            $out[] = $this->shape($r);
        }

        return $out;
    }

    private function assertHeadStep(array $me, HrisPengajuan $row, bool $isHr): void
    {
        $uid = self::s($me['id'] ?? '');
        if ($uid === $row->user_id) {
            throw new HrisError('forbidden', 'Pengajuan sendiri tidak bisa diputus sendiri.', 403);
        }
        $div = $this->requesterDivisi($row->user_id);
        if ($this->lingkup->isHead($me) && in_array($div, $this->lingkup->headDivisi($me), true)) {
            return;
        }
        // No head for this division (or office staff): HR takes the head step
        // too, recorded as such — the trail still shows two decisions.
        try {
            $adaKepala = $div !== Divisi::NONSHIFT && $this->jadwal->divHasHead($div);
        } catch (\Throwable) {
            $adaKepala = false;
        }
        if ($isHr && ! $adaKepala) {
            return;
        }
        throw new HrisError('forbidden', 'Tahap ini menunggu Kepala Divisi yang bersangkutan.', 403);
    }

    // ---------------------------------------------------------------- files

    /**
     * Bukti IZIN yang boleh disimpan: PDF, JPEG, atau PNG — diverifikasi dari
     * isi berkas (magic bytes via finfo), BUKAN dari header data-URL yang
     * bisa dipalsukan pengirim. Batas 10 pengajuan menunggu berlampiran per
     * pengguna: 10 berkas x 10 MB = maks ~100 MB blob menggantung per pengguna,
     * cukup untuk kru normal (1-2 pengajuan menunggu) tapi menutup
     * penimbunan penyimpanan massal; pembatalan menghapus blob (lihat
     * cancel()) sehingga kuota bebas lagi.
     */
    public const LAMPIRAN_MIME = [
        'application/pdf' => 'pdf',
        'image/jpeg' => 'jpg',
        'image/png' => 'png',
    ];

    public const MAKS_LAMPIRAN_MENUNGGU = 10;

    /** @return array{path:string,nama:string,mime:string}|null */
    private static function storeLampiran(mixed $lampiran, string $nama, string $uid): ?array
    {
        $lampiran = is_string($lampiran) ? trim($lampiran) : '';
        if ($lampiran === '') {
            return null;
        }
        $menunggu = HrisPengajuan::query()->where('user_id', $uid)
            ->whereIn('status', ['MENUNGGU', 'MENUNGGU_HRD'])
            ->whereNotNull('lampiran_path')->count();
        if ($menunggu >= self::MAKS_LAMPIRAN_MENUNGGU) {
            throw new HrisError('validation_failed',
                'Terlalu banyak lampiran menunggu (maks 10). Selesaikan atau batalkan pengajuan lama dulu.', 422);
        }
        if (str_starts_with($lampiran, 'data:')) {
            $pos = strpos($lampiran, ',');
            if ($pos === false) {
                throw new HrisError('validation_failed', 'Lampiran tidak valid.', 422);
            }
            $lampiran = substr($lampiran, $pos + 1);
        }
        $bytes = base64_decode($lampiran, true);
        if ($bytes === false || $bytes === '' || strlen($bytes) > 10 * 1024 * 1024) {
            throw new HrisError('validation_failed', 'Lampiran tidak valid (base64, maks 10 MB).', 422);
        }
        $disadap = (new \finfo(FILEINFO_MIME_TYPE))->buffer($bytes) ?: 'application/octet-stream';
        $ekstensi = self::LAMPIRAN_MIME[$disadap] ?? null;
        if ($ekstensi === null) {
            throw new HrisError('validation_failed', 'Lampiran harus PDF, JPG, atau PNG.', 422);
        }
        $key = 'lampiran_'.strtolower((string) Str::ulid()).'.'.$ekstensi;
        Storage::disk('local')->put('hris-lampiran/'.$key, $bytes);
        $nama = trim($nama) !== '' ? mb_substr(trim($nama), 0, 180) : 'lampiran';

        return ['path' => $key, 'nama' => $nama, 'mime' => mb_substr($disadap, 0, 120)];
    }

    public static function deleteLampiran(?string $key): void
    {
        if ($key) {
            Storage::disk('local')->delete('hris-lampiran/'.$key);
        }
    }

    // ---------------------------------------------------------------- transition

    /**
     * Deduct approved CUTI requests made in the old Jadwal panel that the
     * ledger has not seen yet (L1 transition). Requests that exceed the
     * balance are SKIPPED and reported — HR tops up through penyesuaian.
     *
     * @return array{dipakai:int,terlewat:array<int,string>}
     */
    public function syncCutiJadwalLama(): array
    {
        $dipakai = 0;
        $terlewat = [];
        try {
            $rows = $this->jadwal->listRequests(['status' => ['DISETUJUI']]);
        } catch (\Throwable) {
            return ['dipakai' => 0, 'terlewat' => ['jadwal_tidak_terbaca']];
        }
        foreach ($rows as $r) {
            if (strtoupper((string) ($r['jenis'] ?? '')) !== 'CUTI') {
                continue;
            }
            $jid = (string) ($r['id'] ?? '');
            $uid = (string) ($r['userId'] ?? '');
            if ($jid === '' || $uid === '') {
                continue;
            }
            $sudah = HrisSaldoMutasi::query()->where('sumber_tipe', 'JADWAL_LAMA')
                ->where('sumber_id', 'like', $jid.'%')->exists();
            if ($sudah) {
                continue;
            }
            $dari = PunchRules::tglValid($r['dari'] ?? '');
            $sampai = PunchRules::tglValid($r['sampai'] ?? $r['dari'] ?? '');
            if ($dari === '' || $sampai === '') {
                continue;
            }
            $hari = min(62, self::hariInclusive($dari, $sampai));
            try {
                $this->saldo->gunakan($uid, 'CUTI', $hari, 'JADWAL_LAMA', $jid, 'Cuti panel Jadwal lama');
                $dipakai++;
            } catch (HrisError $e) {
                if ($e->errorCode === 'saldo_kurang') {
                    $terlewat[] = $jid;

                    continue;
                }
                throw $e;
            }
        }

        return ['dipakai' => $dipakai, 'terlewat' => array_values($terlewat)];
    }
}
