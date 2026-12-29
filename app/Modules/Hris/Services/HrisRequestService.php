<?php

declare(strict_types=1);

namespace App\Modules\Hris\Services;

use App\Auth\AccountRepository;
use App\Modules\Hris\Models\HrisIzinJenis;
use App\Modules\Hris\Models\HrisKaryawan;
use App\Modules\Hris\Models\HrisPengajuan;
use App\Modules\Hris\Models\HrisPengajuanTahap;
use App\Modules\Hris\Models\HrisRosterEvent;
use App\Modules\Hris\Models\HrisSaldoMutasi;
use App\Modules\Jadwal\Services\JadwalService;
use App\Support\Divisi;
use App\Support\Teks;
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

    /** @var callable(string):void|null test seam before the Jadwal cell write */
    public static $ujiGagalTulis = null;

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
        private readonly HrisPolicyResolver $kebijakan,
        private readonly HrisIzinJenisService $izinJenis,
        private readonly HrisAttendanceService $attendance,
        private readonly HrisCalendarService $kalender,
        private readonly HrisSettingsService $settings,
    ) {}

    use HrisRequestGuard;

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

    /**
     * True when the last create() call inserted a row; false when it
     * replayed an earlier row through an idempotency key. Reset on every
     * call, so the controller can answer 201 vs 200 like the other
     * idempotent submit endpoints (ubah shift, koreksi absen, profil).
     */
    public bool $dibuat = true;

    /** @param  array{id:string,name:string}  $me */
    public function create(array $me, array $in): HrisPengajuan
    {
        $this->dibuat = true;
        $uid = Teks::s($me['id'] ?? '');
        $nama = Teks::s($me['name'] ?? '');
        if ($uid === '') {
            throw new HrisError('unauthenticated', 'Login required.', 401);
        }
        [$jenis, $dari, $sampai, $hari] = $this->rentang($in);
        $alasan = mb_substr(trim(Teks::s($in['alasan'] ?? '')), 0, 500);
        if ($alasan === '') {
            throw new HrisError('validation_failed', 'Alasan pengajuan wajib diisi.', 422);
        }
        $adaLampiran = is_string($in['lampiran'] ?? null) && trim((string) $in['lampiran']) !== '';
        $izin = $jenis === 'IZIN' ? $this->izinJenis->untukPengajuan(Teks::s($in['izin_jenis_id'] ?? '')) : null;
        if ($izin !== null && $izin->wajib_bukti && ! $adaLampiran) {
            throw new HrisError('validation_failed', "Izin {$izin->nama} wajib melampirkan bukti.", 422);
        }
        // Back-dated kinds (Sakit) may reach back koreksiMaksHari days; other
        // kinds keep their old behaviour.
        if ($izin !== null && $izin->mundur_koreksi) {
            $today = Carbon::now('Asia/Jakarta')->format('Y-m-d');
            if ($dari < $today) {
                $maks = max(1, (int) $this->settings->get('koreksiMaksHari', 7));
                $batas = date('Y-m-d', strtotime($today.' -'.$maks.' days'));
                if ($dari < $batas) {
                    throw new HrisError('terlalu_lama', "Pengajuan izin maksimal {$maks} hari ke belakang. Hubungi HR untuk tanggal yang lebih lama.", 422, ['maks_hari' => $maks]);
                }
            }
        }
        $kunci = Teks::s($in['idempotency_key'] ?? '');
        if (strlen($kunci) > 64) {
            throw new HrisError('validation_failed', 'idempotency_key maksimal 64 karakter.', 422);
        }
        $namaLampiran = $adaLampiran
            ? (trim(Teks::s($in['lampiran_nama'] ?? '')) !== '' ? mb_substr(trim(Teks::s($in['lampiran_nama'] ?? '')), 0, 180) : 'lampiran')
            : '';
        $row = HrisPengajuan::query()->getConnection()->transaction(function () use (
            $uid, $jenis, $dari, $sampai, $hari, $alasan, $in, $kunci, $adaLampiran, $namaLampiran, $izin) {
            if ($kunci !== '') {
                $sama = HrisPengajuan::query()->where('user_id', $uid)
                    ->where('idempotency_key', $kunci)->lockForUpdate()->first();
                if ($sama) {
                    // Same key + same payload replays the old row (twin of the
                    // ubah-shift/koreksi-absen/profil replay); anything else
                    // is a key clash. Only a still-waiting row replays.
                    $cocok = $sama->status === HrisPengajuan::MENUNGGU
                        && (string) $sama->jenis === $jenis
                        && (string) ($sama->izin_jenis_id ?? '') === (string) ($izin?->id ?? '')
                        && (string) $sama->tgl_mulai->format('Y-m-d') === $dari
                        && (string) $sama->tgl_selesai->format('Y-m-d') === $sampai
                        && (string) $sama->alasan === $alasan
                        && ((bool) $sama->lampiran_path) === $adaLampiran
                        && (string) ($sama->lampiran_nama ?? '') === $namaLampiran;
                    if (! $cocok) {
                        throw new HrisError('idempotency_bentrok',
                            'Kunci ini sudah dipakai pengajuan lain. Pakai kunci baru.', 409);
                    }
                    $this->dibuat = false;

                    return $sama;
                }
            }
            $beban = $this->bebanSaldo($uid, $jenis, $dari, $sampai, $hari);
            $hariSaldo = $beban['hari_saldo'];
            if ($jenis !== 'IZIN' && $hariSaldo === 0) {
                throw new HrisError('semua_hari_libur', 'Semua tanggal yang dipilih adalah hari libur.', 422);
            }
            if ($jenis !== 'IZIN' && ! $beban['cukup']) {
                $sisa = (int) $beban['saldo'];
                throw new HrisError('saldo_kurang', "Saldo {$jenis} kurang: sisa {$sisa}, butuh {$hariSaldo}.", 422,
                    ['saldo' => $sisa, 'butuh' => $hariSaldo]);
            }
            // Stored only on the create branch, so a replay never orphans a file.
            $lampiran = $adaLampiran
                ? self::storeLampiran($in['lampiran'] ?? null, Teks::s($in['lampiran_nama'] ?? ''), $uid)
                : null;

            return HrisPengajuan::query()->create([
                'user_id' => $uid, 'user_ulid' => null, 'jenis' => $jenis,
                'izin_jenis_id' => $izin?->id, 'izin_jenis_nama' => (string) ($izin?->nama ?? ''),
                'tgl_mulai' => $dari, 'tgl_selesai' => $sampai, 'hari' => $hari, 'hari_saldo' => $hariSaldo,
                'alasan' => $alasan,
                'lampiran_path' => $lampiran['path'] ?? null,
                'lampiran_nama' => $lampiran['nama'] ?? null,
                'lampiran_mime' => $lampiran['mime'] ?? null,
                'status' => HrisPengajuan::MENUNGGU,
                'idempotency_key' => $kunci === '' ? null : $kunci,
            ]);
        });
        $this->audit->record($nama, 'pengajuan_dibuat', 'hris_pengajuan', $row->id,
            ['jenis' => $jenis, 'hari' => $hari]);
        // Freeze the winning policy chain, if any. Legacy rows (no policy)
        // keep walking the old 2-step; the snapshot never moves afterwards.
        try {
            $this->kebijakan->snapshot($row->fresh(), $this->requesterDivisi($uid));
        } catch (\Throwable) {
            // Division unreadable: the request still files on the legacy path.
        }
        $row->loadMissing('tahapan');

        return $row;
    }

    /**
     * Validate jenis and dates the way a filing does: dates swapped into
     * order, at most 31 days.
     *
     * @return array{0:string,1:string,2:string,3:int} jenis, dari, sampai, hari
     */
    private function rentang(array $in): array
    {
        $jenis = self::assertJenis(Teks::s($in['jenis'] ?? ''));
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

        return [$jenis, $dari, $sampai, $hari];
    }

    /**
     * What a request over these dates would charge: the single source for
     * both filing (create) and the crew form preview, so they cannot diverge.
     *
     * @return array{hari:int,hari_saldo:int,tanggal_libur:array<int,string>,saldo:int|null,cukup:bool}
     */
    private function bebanSaldo(string $uid, string $jenis, string $dari, string $sampai, int $hari): array
    {
        $libur = $this->tanggalLibur($uid, $dari, $sampai);
        $hariSaldo = $hari - count($libur);
        $saldo = $jenis === 'IZIN' ? null : $this->saldo->saldo($uid, $jenis);

        return ['hari' => $hari, 'hari_saldo' => $hariSaldo, 'tanggal_libur' => $libur, 'saldo' => $saldo,
            'cukup' => $saldo === null || ($hariSaldo > 0 && $saldo >= $hariSaldo)];
    }

    /**
     * Dry run of create() for the logged-in user: the days a request would
     * charge and whether the balance covers them. Writes nothing. Only input
     * errors throw; "all days off" and "not enough balance" come back as
     * `cukup: false`.
     *
     * @param  array{id:string,name:string}  $me
     * @return array{hari:int,hari_saldo:int,tanggal_libur:array<int,string>,saldo:int|null,cukup:bool}
     */
    public function preview(array $me, array $in): array
    {
        $uid = Teks::s($me['id'] ?? '');
        if ($uid === '') {
            throw new HrisError('unauthenticated', 'Login required.', 401);
        }
        [$jenis, $dari, $sampai, $hari] = $this->rentang($in);

        return $this->bebanSaldo($uid, $jenis, $dari, $sampai, $hari);
    }

    // ---------------------------------------------------------------- read

    /** @var array<string,bool>|null */
    private ?array $rahasiaCache = null;

    public function isBuktiRahasia(?string $jenisId): bool
    {
        if ($jenisId === null || $jenisId === '') {
            return false;
        }
        if ($this->rahasiaCache === null) {
            try {
                $this->rahasiaCache = HrisIzinJenis::query()->pluck('bukti_rahasia', 'id')->all();
            } catch (\Throwable) {
                $this->rahasiaCache = [];
            }
        }

        return (bool) ($this->rahasiaCache[$jenisId] ?? false);
    }

    /** @param  array<int,string>|null  $userIds */
    public function list(?array $userIds, ?string $status, ?string $jenis, ?int $page = null, ?int $perPage = null, ?array $viewer = null, ?string $cari = null): array
    {
        $q = HrisPengajuan::query()->with('tahapan')->orderByDesc('created_at');
        if ($page !== null || $perPage !== null) {
            // Paged reads need a deterministic order across pages: filing
            // time (`diajukan_at` is `created_at`), then id as tiebreak for
            // rows filed within the same second.
            $q->orderByDesc('id');
        }
        if ($userIds !== null) {
            $q->whereIn('user_id', $userIds === [] ? ['__tidak_ada__'] : $userIds);
        }
        $status = strtoupper(Teks::s($status ?? ''));
        if ($status !== '') {
            $q->where('status', $status);
        }
        $jenis = Teks::s($jenis ?? '');
        if ($jenis !== '') {
            $q->where('jenis', self::assertJenis($jenis));
        }
        if (($cari = mb_strtolower(Teks::s($cari ?? ''))) !== '') {
            // Names live in the account database, so match them first and
            // search the request rows by those ids or by the reason text.
            $ids = (clone $q)->reorder()->distinct()->pluck('user_id')->map(fn ($id) => (string) $id)->all();
            $cocok = [];
            try {
                foreach ($ids === [] ? [] : $this->users->namesByIds($ids) as $id => $nama) {
                    if (str_contains(mb_strtolower((string) $nama), $cari)) {
                        $cocok[] = (string) $id;
                    }
                }
            } catch (\Throwable) {
                // Account database unreadable: the reason text still searches.
            }
            $q->where(fn ($w) => $w->whereIn('user_id', $cocok === [] ? ['__tidak_ada__'] : $cocok)
                ->orWhere('alasan', 'like', '%'.addcslashes($cari, '%_\\').'%'));
        }
        if ($page === null && $perPage === null) {
            $out = [];
            $rows = $q->limit(500)->get();
            $this->hangatkanNama($rows->pluck('user_id')->all());
            foreach ($rows as $r) {
                $out[] = $this->shape($r, $viewer);
            }

            return $out;
        }
        $page = max(1, $page ?? 1);
        $perPage = min(500, max(1, $perPage ?? 500));
        $total = (clone $q)->count();
        $rows = $q->skip(($page - 1) * $perPage)->take($perPage)->get();
        $this->hangatkanNama($rows->pluck('user_id')->all());
        $out = [];
        foreach ($rows as $r) {
            $out[] = $this->shape($r, $viewer);
        }

        return ['data' => $out, 'meta' => ['total' => $total, 'page' => $page, 'per_page' => $perPage]];
    }

    /**
     * Number of requests list() would return for these statuses in this
     * scope, counted in SQL. Statuses are distinct values, so summing the
     * per-status lists is the same as one whereIn.
     *
     * @param  array<int,string>|null  $userIds  null = everyone
     * @param  array<int,string>  $statuses
     */
    public function hitung(?array $userIds, array $statuses): int
    {
        $q = HrisPengajuan::query()->whereIn('status', array_map(fn ($s) => strtoupper(Teks::s($s)), $statuses));
        if ($userIds !== null) {
            $q->whereIn('user_id', $userIds === [] ? ['__tidak_ada__'] : $userIds);
        }

        return $q->count();
    }

    public function shape(HrisPengajuan $r, ?array $viewer = null): array
    {
        // Never probe the database here: HrisOpenApiTest pins shape() keys
        // with a resolver that throws on any connection. Callers eager-load
        // 'tahapan' (list/queue/create/find/decide), so use only what's loaded.
        $tahapan = [];
        if ($r->relationLoaded('tahapan')) {
            foreach ($r->tahapan->sortBy('urutan') as $t) {
                $tahapan[] = ['id' => $t->id, 'urutan' => (int) $t->urutan, 'peran' => $t->peran,
                    'aturan' => $t->aturan, 'status' => $t->status,
                    'oleh_id' => $t->oleh_id, 'nota' => $t->nota, 'diputus_at' => (int) $t->diputus_at,
                    'mewakili_id' => $t->mewakili_id, 'mewakili' => $t->mewakili];
            }
        }

        $sembunyikanLampiran = false;
        if ($viewer !== null && $r->jenis === 'IZIN' && $this->isBuktiRahasia($r->izin_jenis_id)) {
            $uidViewer = trim((string) ($viewer['id'] ?? ''));
            $isOwner = $uidViewer !== '' && $uidViewer === (string) $r->user_id;
            $isHr = $this->lingkup->isHr($viewer);
            if (! $isOwner && ! $isHr) {
                $sembunyikanLampiran = true;
            }
        }

        return [
            'id' => $r->id, 'user_id' => $r->user_id, 'nama' => $this->namaUser($r->user_id),
            'jenis' => $r->jenis,
            'izin_jenis_id' => $r->izin_jenis_id, 'izin_jenis_nama' => (string) $r->izin_jenis_nama,
            'izin_dibayar' => $r->izin_dibayar === null ? null : (bool) $r->izin_dibayar,
            'izin_batas_dibayar_hari' => $r->izin_batas_dibayar_hari === null ? null : (int) $r->izin_batas_dibayar_hari,
            'tgl_mulai' => $r->tgl_mulai->format('Y-m-d'), 'tgl_selesai' => $r->tgl_selesai->format('Y-m-d'),
            'hari' => (int) $r->hari, 'hari_saldo' => (int) ($r->hari_saldo ?? $r->hari), 'alasan' => $r->alasan,
            'ada_lampiran' => $sembunyikanLampiran ? false : ($r->lampiran_path ? true : false),
            'lampiran_nama' => $sembunyikanLampiran ? null : $r->lampiran_nama,
            'lampiran_url' => $sembunyikanLampiran ? null : ($r->lampiran_path ? "/api/v1/hris/requests/{$r->id}/lampiran" : null),
            'status' => $r->status,
            'head_oleh' => $r->head_oleh, 'head_at' => (int) $r->head_at, 'head_nota' => $r->head_nota,
            'hrd_oleh' => $r->hrd_oleh, 'hrd_at' => (int) $r->hrd_at, 'hrd_nota' => $r->hrd_nota,
            'tahapan' => $tahapan,
            'diajukan_at' => $r->created_at === null ? null : (int) $r->created_at->timestamp * 1000,
            'berubah' => (int) $r->version,
        ];
    }

    public function lampiranPath(string $id): ?array
    {
        $row = HrisPengajuan::query()->find(Teks::s($id));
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
        $uid = Teks::s($me['id'] ?? '');
        $nama = Teks::s($me['name'] ?? '');
        if ($berubah !== null && (int) $row->version !== $berubah) {
            throw new HrisError('version_conflict', 'Pengajuan sudah berubah. Muat ulang dulu.', 409);
        }
        $isHr = $this->lingkup->isHr($me);
        $final = in_array($row->status, [HrisPengajuan::DISETUJUI, HrisPengajuan::DITOLAK, HrisPengajuan::DIBATALKAN], true);
        if ($final && ! ($isHr && $row->status === HrisPengajuan::DISETUJUI)) {
            throw new HrisError('validation_failed', 'Pengajuan ini sudah final dan tidak bisa dibatalkan.', 422);
        }
        if (! $isHr && $row->user_id !== $uid) {
            throw new HrisError('forbidden', 'Hanya pengaju atau HR yang bisa membatalkan.', 403);
        }
        if ($row->status === HrisPengajuan::DISETUJUI) {
            $mulai = Carbon::parse($row->tgl_mulai, 'Asia/Jakarta');
            for ($i = 0; $i < (int) $row->hari; $i++) {
                $this->periode->pastikanTerbuka($mulai->copy()->addDays($i)->format('Y-m-d'));
            }
            $this->refund($row, $nama);
            $this->writeCells($row, [], true, (string) $row->hrd_oleh, 'pembatalan HR atas pengajuan DISETUJUI');
        }
        self::deleteLampiran($row->lampiran_path);
        $row->fill(['status' => HrisPengajuan::DIBATALKAN, 'lampiran_path' => null,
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
    public function decide(array $me, HrisPengajuan $row, string $status, string $nota, ?int $berubah = null, ?string $tahapId = null): HrisPengajuan
    {
        // Locked re-read inside one transaction: two deciders at once queue
        // here, and the second sees the first one's status.
        try {
            return self::atomic(fn () => $this->decideLocked($me,
                HrisPengajuan::query()->lockForUpdate()->findOrFail($row->id),
                $status, $nota, $berubah, $tahapId));
        } catch (HrisError $e) {
            // The decide transaction rolled back, so an unexpected cell-write
            // failure is audited here (it would vanish inside). The internal
            // flag never reaches the client: a clean copy is rethrown.
            if ($e->errorCode === 'jadwal_tulis_ditolak' && ($e->details['tak_terduga'] ?? false)) {
                $this->audit->record(Teks::s($me['name'] ?? ''), 'pengajuan_gagal_tulis', 'hris_pengajuan',
                    (string) $row->id, ['status' => HrisPengajuan::query()->find($row->id)?->status, 'galat' => 'tulis_gagal']);
                throw new HrisError($e->errorCode, $e->getMessage(), $e->status);
            }
            throw $e;
        }
    }

    /** @template T @param callable():T $fn @return T */
    private static function atomic(callable $fn): mixed
    {
        return HrisPengajuan::query()->getConnection()->transaction($fn);
    }

    private function decideLocked(array $me, HrisPengajuan $row, string $status, string $nota, ?int $berubah, ?string $tahapId = null): HrisPengajuan
    {
        $nama = Teks::s($me['name'] ?? '');
        $status = strtoupper(Teks::s($status));
        if ($status !== HrisPengajuan::DISETUJUI && $status !== HrisPengajuan::DITOLAK) {
            throw new HrisError('validation_failed', 'Keputusan hanya boleh DISETUJUI atau DITOLAK.', 422);
        }
        $nota = mb_substr(Teks::s($nota), 0, 255);
        if ($status === HrisPengajuan::DITOLAK && $nota === '') {
            throw new HrisError('validation_failed', 'Penolakan wajib disertai catatan untuk kru.', 422);
        }
        if ($berubah !== null && (int) $row->version !== $berubah) {
            throw new HrisError('version_conflict', 'Pengajuan sudah berubah. Muat ulang dulu.', 409);
        }
        // Policy snapshot present: walk the frozen chain instead of the
        // legacy 2-step. Requests filed before policies keep the old path.
        if (HrisPengajuanTahap::query()->where('pengajuan_id', $row->id)->exists()) {
            return $this->decideTahap($me, $row, $status, $nota, $tahapId);
        }
        $now = PunchRules::ms();
        $isHr = $this->lingkup->isHr($me);

        if ($row->status === HrisPengajuan::MENUNGGU) {
            if ($row->jenis === 'IZIN' && $this->isTanpaKepala($row)) {
                if (! $isHr) {
                    throw new HrisError('forbidden', 'Tahap ini menunggu keputusan HRD.', 403);
                }
                if (Teks::s($me['id'] ?? '') === $row->user_id) {
                    throw new HrisError('forbidden', 'Pengajuan sendiri tidak bisa diputus sendiri.', 403);
                }
                if ($status === HrisPengajuan::DISETUJUI) {
                    $this->approve($row, $nama);
                }
                $row->fill([
                    'hrd_oleh_id' => Teks::s($me['id'] ?? ''), 'hrd_oleh' => mb_substr($nama, 0, 120),
                    'hrd_at' => $now, 'hrd_nota' => $nota, 'status' => $status,
                ])->save();
                $this->audit->record($nama, 'pengajuan_diputus_hrd', 'hris_pengajuan', $row->id,
                    ['status' => $status]);

                return $row->fresh();
            }
            $mewakili = $this->assertHeadStep($me, $row, $isHr);
            $row->fill([
                'head_oleh_id' => Teks::s($me['id'] ?? ''), 'head_oleh' => mb_substr($nama, 0, 120),
                'head_at' => $now, 'head_nota' => $nota,
                'status' => $status === HrisPengajuan::DISETUJUI ? HrisPengajuan::MENUNGGU_HRD : HrisPengajuan::DITOLAK,
            ])->save();
            $this->audit->record($nama, 'pengajuan_diputus_kepala', 'hris_pengajuan', $row->id,
                ['status' => $row->status] + self::metaWakil($mewakili));

            return $row->fresh();
        }
        if ($row->status === HrisPengajuan::MENUNGGU_HRD) {
            if (! $isHr) {
                throw new HrisError('forbidden', 'Tahap ini menunggu keputusan HRD.', 403);
            }
            if (Teks::s($me['id'] ?? '') === $row->user_id) {
                throw new HrisError('forbidden', 'Pengajuan sendiri tidak bisa diputus sendiri.', 403);
            }
            if ($status === HrisPengajuan::DISETUJUI) {
                $this->approve($row, $nama);
            }
            $row->fill([
                'hrd_oleh_id' => Teks::s($me['id'] ?? ''), 'hrd_oleh' => mb_substr($nama, 0, 120),
                'hrd_at' => $now, 'hrd_nota' => $nota, 'status' => $status,
            ])->save();
            $this->audit->record($nama, 'pengajuan_diputus_hrd', 'hris_pengajuan', $row->id,
                ['status' => $status]);

            return $row->fresh();
        }
        throw new HrisError('already_decided', 'Pengajuan ini sudah diputus.', 409);
    }

    /** Next waiting snapshot step, if the request runs on a policy chain. */
    public function tahapBerikutnya(HrisPengajuan|string $pengajuan): ?HrisPengajuanTahap
    {
        $id = $pengajuan instanceof HrisPengajuan ? $pengajuan->id : $pengajuan;

        return HrisPengajuanTahap::query()->where('pengajuan_id', $id)
            ->where('status', HrisPengajuanTahap::MENUNGGU)->orderBy('urutan')->first();
    }

    /**
     * Generic step-by-step decision on the frozen chain. DITOLAK ends the
     * request at any step; DISETUJUI advances, and only the last step
     * approves (deduct + Jadwal cells) like the legacy HRD step.
     */
    private function decideTahap(array $me, HrisPengajuan $row, string $status, string $nota, ?string $tahapId): HrisPengajuan
    {
        $nama = Teks::s($me['name'] ?? '');
        $uid = Teks::s($me['id'] ?? '');
        if ($uid === $row->user_id) {
            throw new HrisError('forbidden', 'Pengajuan sendiri tidak bisa diputus sendiri.', 403);
        }
        // A rejected or cancelled request may still have MENUNGGU steps left.
        if (! in_array($row->status, [HrisPengajuan::MENUNGGU, HrisPengajuan::MENUNGGU_HRD], true)) {
            throw new HrisError('already_decided', 'Pengajuan ini sudah diputus.', 409);
        }
        $tahap = $this->tahapBerikutnya($row);
        if (! $tahap) {
            throw new HrisError('already_decided', 'Pengajuan ini sudah diputus.', 409);
        }
        if ($tahapId !== null && $tahapId !== '' && $tahapId !== $tahap->id) {
            throw new HrisError('version_conflict', 'Tahap sudah berubah. Muat ulang dulu.', 409);
        }
        $mewakili = $this->assertBolehTahap($me, $row, $tahap);
        $now = PunchRules::ms();
        $tahap->fill(['oleh_id' => $uid, 'nota' => $nota, 'diputus_at' => $now, 'status' => $status]
            + ($mewakili === null ? [] : ['mewakili_id' => $mewakili['kepala_user_id'], 'mewakili' => $mewakili['kepala_nama']]))->save();
        if ($status === HrisPengajuan::DITOLAK) {
            $row->fill([
                'hrd_oleh_id' => $uid, 'hrd_oleh' => mb_substr($nama, 0, 120),
                'hrd_at' => $now, 'hrd_nota' => $nota, 'status' => HrisPengajuan::DITOLAK,
            ])->save();
            $this->audit->record($nama, 'pengajuan_diputus_tahap', 'hris_pengajuan', $row->id,
                ['tahap' => $tahap->peran, 'status' => $status] + self::metaWakil($mewakili));

            return $row->fresh();
        }
        // First approver names the legacy head trail; the final approver
        // names the HRD trail, so old roster screens keep their two names.
        if ((int) $tahap->urutan === 1) {
            $row->fill([
                'head_oleh_id' => $uid, 'head_oleh' => mb_substr($nama, 0, 120),
                'head_at' => $now, 'head_nota' => $nota,
            ])->save();
        }
        if ($this->tahapBerikutnya($row)) {
            $row->fill(['status' => HrisPengajuan::MENUNGGU])->save();
            $this->audit->record($nama, 'pengajuan_diputus_tahap', 'hris_pengajuan', $row->id,
                ['tahap' => $tahap->peran, 'status' => $status] + self::metaWakil($mewakili));

            return $row->fresh();
        }
        $this->approve($row, $nama);
        $row->fill([
            'hrd_oleh_id' => $uid, 'hrd_oleh' => mb_substr($nama, 0, 120),
            'hrd_at' => $now, 'hrd_nota' => $nota, 'status' => $status,
        ])->save();
        $this->audit->record($nama, 'pengajuan_diputus_tahap', 'hris_pengajuan', $row->id,
            ['tahap' => $tahap->peran, 'status' => $status] + self::metaWakil($mewakili));

        return $row->fresh();
    }

    /**
     * Who may decide this snapshot step: head, HR, or the named person. A
     * wakil (F12) takes the Kepala step of the delegated Divisi; the
     * `mewakili` identity is returned so the step can record it.
     *
     * @return array{kepala_user_id:string,kepala_nama:string,divisi:string}|null
     */
    private function assertBolehTahap(array $me, HrisPengajuan $row, HrisPengajuanTahap $tahap): ?array
    {
        $uid = Teks::s($me['id'] ?? '');
        $isHr = $this->lingkup->isHr($me);
        switch ($tahap->peran) {
            case 'HR':
            case 'FINANCE':
                if (! $isHr) {
                    throw new HrisError('forbidden', 'Tahap ini menunggu keputusan HRD.', 403);
                }

                return null;
            case 'ORANG_TERTENTU':
                if ($tahap->orang_user_id !== null && $tahap->orang_user_id !== '' && $uid === $tahap->orang_user_id) {
                    return null;
                }
                if ($isHr) {
                    return null;
                }
                throw new HrisError('forbidden', 'Tahap ini menunggu penanggung jawab yang ditunjuk.', 403);
            default: // ATASAN_LANGSUNG | KEPALA_DIVISI
                $div = $this->requesterDivisi($row->user_id);
                if ($this->lingkup->bolehPutusDivisi($me, $div, $row->user_id)) {
                    return $this->lingkup->mewakiliUntuk($me, $div, $row->user_id);
                }
                // No head for this division, or none can take the step
                // (all on approved leave, no wakil): HR takes the step too.
                if ($isHr && $this->lingkup->hrMenggantikanKepala($row->user_id, $div)) {
                    return null;
                }
                throw new HrisError('forbidden', 'Tahap ini menunggu Kepala Divisi yang bersangkutan.', 403);
        }
    }

    /** @param array{kepala_user_id:string,kepala_nama:string,divisi:string}|null $mewakili @return array<string,string> */
    private static function metaWakil(?array $mewakili): array
    {
        return $mewakili === null ? [] : ['mewakili' => $mewakili['kepala_nama'], 'mewakili_id' => $mewakili['kepala_user_id']];
    }

    public function isTanpaKepala(HrisPengajuan $row): bool
    {
        if ($row->jenis !== 'IZIN' || $row->izin_jenis_id === null) {
            return false;
        }

        return (bool) HrisIzinJenis::query()->whereKey($row->izin_jenis_id)->value('tanpa_kepala');
    }

    // ---------------------------------------------------------------- approval

    private function approve(HrisPengajuan $row, string $hrdName): void
    {
        $mulai = Carbon::parse($row->tgl_mulai, 'Asia/Jakarta');
        for ($i = 0; $i < (int) $row->hari; $i++) {
            $this->periode->pastikanTerbuka($mulai->copy()->addDays($i)->format('Y-m-d'));
        }
        // Freeze paid-or-not now: editing the kind later must not move this
        // month's pay. Requests without a kind stay null and count as unpaid.
        if ($row->jenis === 'IZIN' && $row->izin_jenis_id !== null) {
            $jenisModel = HrisIzinJenis::query()->whereKey($row->izin_jenis_id)->first();
            $row->izin_dibayar = (bool) ($jenisModel?->dibayar ?? false);
            $row->izin_batas_dibayar_hari = $jenisModel?->batas_dibayar_hari !== null ? (int) $jenisModel->batas_dibayar_hari : null;
        }
        // Deduct first (saldo_kurang leaves the state untouched), then write
        // the cells; a cell failure refunds the deduction. Recompute the
        // charged days now: the roster may have changed since filing.
        $cells = $this->cellRows($row);
        $hariSaldo = count($cells);
        $row->fill(['hari_saldo' => $hariSaldo])->save();
        $pakai = [];
        if ($row->jenis !== 'IZIN' && $hariSaldo > 0) {
            try {
                $pakai = $this->saldo->gunakan($row->user_id, $row->jenis, $hariSaldo,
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
            $this->writeCells($row, $cells, false, $hrdName);
        } catch (\Throwable $e) {
            if ($pakai !== []) {
                $this->saldo->kembalikan('PENGAJUAN', $row->id, 'Gagal tulis Jadwal, dikembalikan');
            }
            if ($e instanceof HrisError || str_starts_with(trim($e->getMessage()), 'tidak_berhak:')) {
                $msg = $e instanceof HrisError ? $e->getMessage()
                    : trim((string) preg_replace('/^tidak_berhak:\s*/', '', $e->getMessage()));
                throw new HrisError('jadwal_tulis_ditolak',
                    'Sel Jadwal gagal ditulis ('.$msg.'). Minta admin Jadwal memberi hak tulis, lalu putuskan lagi.', 422);
            }
            report($e);
            throw new HrisError('jadwal_tulis_ditolak',
                'Sel Jadwal gagal ditulis. Minta admin Jadwal memberi hak tulis, lalu putuskan lagi.', 422,
                ['tak_terduga' => true]);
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

    /**
     * Dates inside the request that do not charge the balance: the person's
     * day off (shiftFor says OFF or the shift is marked libur) and, for
     * office divisions, dates on the HR holiday calendar. A date without a
     * roster row still counts as a work day — next month's roster is often
     * not filled yet.
     *
     * @return array<int,string>
     */
    private function tanggalLibur(string $uid, string $dari, string $sampai): array
    {
        $kantor = false;
        try {
            $kantor = (string) (HrisKaryawan::query()->with('divisi')
                ->where('user_id', $uid)->first()?->divisi?->jenis ?? '') === 'kantor';
        } catch (\Throwable) {
            $kantor = false;
        }
        $kal = [];
        if ($kantor) {
            try {
                foreach ($this->kalender->list($dari, $sampai) as $h) {
                    $kal[(string) ($h['tanggal'] ?? '')] = true;
                }
            } catch (\Throwable) {
                $kal = [];
            }
        }
        $out = [];
        $akhir = Carbon::parse($sampai, 'Asia/Jakarta');
        for ($d = Carbon::parse($dari, 'Asia/Jakarta'); $d->lte($akhir); $d->addDay()) {
            $ymd = $d->format('Y-m-d');
            $shift = null;
            try {
                $shift = $this->attendance->shiftFor($uid, $ymd);
            } catch (\Throwable) {
                $shift = false;
            }
            $liburShift = is_array($shift)
                && ! in_array(strtoupper((string) ($shift['kode'] ?? '')), ['CUTI', 'IZIN'], true)
                && (strtoupper((string) ($shift['kode'] ?? '')) === 'OFF' || ! empty($shift['libur']));
            if ($liburShift || ($kantor && isset($kal[$ymd]))) {
                $out[] = $ymd;
            }
        }

        return $out;
    }

    /**
     * Cells an approved request covers. Writing skips the person's days off
     * so the roster shows the leave only on working days; deleting keeps only
     * cells that still carry this request's code (a roster change in between
     * must not erase someone else's shift).
     *
     * @return array<int,array{u:string,d:string,t:string,m:string,s:string,n:string}>
     */
    private function cellRows(HrisPengajuan $row, bool $hapus = false): array
    {
        $kode = $row->jenis === 'PH' ? 'OFF' : $row->jenis;
        $mulai = Carbon::parse($row->tgl_mulai, 'Asia/Jakarta');
        $akhir = Carbon::parse($row->tgl_selesai, 'Asia/Jakarta');
        $libur = $hapus ? [] : $this->tanggalLibur($row->user_id,
            $mulai->format('Y-m-d'), $akhir->format('Y-m-d'));
        $liburSet = array_fill_keys($libur, true);
        $sekarang = [];
        if ($hapus) {
            try {
                foreach ($this->jadwal->readAll($mulai->format('Y-m-d'), $akhir->format('Y-m-d'))['sel'] ?? [] as $c) {
                    if ((string) ($c['u'] ?? '') === $row->user_id) {
                        $sekarang[(string) ($c['d'] ?? '')] = $c;
                    }
                }
            } catch (\Throwable) {
                $sekarang = [];
            }
        }
        $rows = [];
        for ($i = 0; $i < (int) $row->hari; $i++) {
            $d = $mulai->copy()->addDays($i)->format('Y-m-d');
            $n = $this->cellNote($row, $d);
            if ($hapus) {
                $c = $sekarang[$d] ?? null;
                if ($c === null || strtoupper((string) ($c['t'] ?? '')) !== strtoupper($kode)) {
                    continue;
                }
                // PH writes OFF itself; an OFF that was already there carries
                // another note and must survive the cancellation.
                if ($row->jenis === 'PH' && trim((string) ($c['n'] ?? '')) !== $n) {
                    continue;
                }
            } elseif (isset($liburSet[$d])) {
                continue;
            }
            $rows[] = ['u' => $row->user_id, 'd' => $d, 't' => $kode, 'm' => '', 's' => '', 'n' => $n];
        }

        return $rows;
    }

    /** The Jadwal cell note approval writes on a charged PH day, e.g. "PH 25 Des". */
    public static function catatanPh(string $d): string
    {
        $c = Carbon::parse($d, 'Asia/Jakarta');

        return 'PH '.$c->day.' '.self::BULAN_ID[$c->month - 1];
    }

    private function cellNote(HrisPengajuan $row, string $d): string
    {
        if ($row->jenis === 'PH') {
            return self::catatanPh($d);
        }
        if ($row->jenis === 'IZIN') {
            return $row->izin_jenis_nama !== '' && $row->izin_jenis_nama !== null
                ? (string) $row->izin_jenis_nama
                : 'Izin';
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
        $headId = (string) ($row->head_oleh_id ?? '');
        $headName = (string) ($row->head_oleh ?? '');
        $adminModules = [];
        if ($headId !== '') {
            try {
                $adminModules = $this->users->adminModules($headId);
            } catch (\Throwable) {
            }
        }
        $hrdId = (string) ($row->hrd_oleh_id ?? '');
        if ($adminModules === [] && $hrdId !== '') {
            try {
                $adminModules = $this->users->adminModules($hrdId);
            } catch (\Throwable) {
            }
        }
        if ($headId === '' || ($this->isTanpaKepala($row) && ! in_array('*', $adminModules, true) && ! in_array('jadwal', $adminModules, true))) {
            $divId = (string) (HrisKaryawan::query()->where('user_id', $row->user_id)->value('divisi_id') ?? '');
            if ($divId !== '') {
                $peta = $this->divisi->petaKepala();
                foreach ($peta as $kUid => $divs) {
                    if (in_array($divId, $divs, true)) {
                        $headId = (string) $kUid;
                        $headName = $this->namaUser($headId);
                        break;
                    }
                }
            }
        }
        $u = ['id' => $headId, 'name' => $headName, 'adminModules' => $adminModules];
        $jejak = 'HRIS:'.($aktor !== '' ? $aktor : '?');
        $kunci = [];
        foreach ($rows as $c) {
            $kunci[(string) ($c['u'] ?? '').'|'.(string) ($c['d'] ?? '')] = $c;
        }
        $defs = [];
        foreach ($this->shift->list() as $x) {
            $defs[(string) $x['kode']] = $x;
        }
        if (self::$ujiGagalTulis) {
            (self::$ujiGagalTulis)('jadwal');
        }
        if ($hapus) {
            $hapusRows = [];
            foreach ($this->cellRows($row, true) as $c) {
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
            && Teks::s($a['m'] ?? '') === Teks::s($b['m'] ?? '')
            && Teks::s($a['s'] ?? '') === Teks::s($b['s'] ?? '');
    }

    private function potretSel(array $c, array $defs): array
    {
        $kode = (string) ($c['t'] ?? $c['kode'] ?? '');
        $def = $defs[$kode] ?? [];
        $m = Teks::s($c['m'] ?? '');
        $s = Teks::s($c['s'] ?? '');

        return ['kode' => $kode, 'nama' => (string) ($def['nama'] ?? ''),
            'mulai' => $m !== '' ? $m : (string) ($def['mulai'] ?? ''),
            'selesai' => $s !== '' ? $s : (string) ($def['selesai'] ?? ''),
            'blok' => $def['blok'] ?? [], 'libur' => (bool) ($def['libur'] ?? false),
            'm' => $m, 's' => $s, 'n' => Teks::s($c['n'] ?? '')];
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
     * the head's division (or in a division the caller represents as wakil,
     * F12), not self, division has a head. HR's no-head cases stay in
     * Kelola; they are not exposed here.
     *
     * @return array<int,array<string,mixed>>
     */
    public function antreanKepala(array $me): array
    {
        $uid = Teks::s($me['id'] ?? '');
        $divs = $this->lingkup->divisiPutus($me);
        if ($uid === '' || $divs === []) {
            return [];
        }
        $out = [];
        $rows = HrisPengajuan::query()->with('tahapan')->where('status', HrisPengajuan::MENUNGGU)->orderBy('created_at')->get();
        $this->hangatkanNama($rows->pluck('user_id')->all());
        // One cached roster scan for every requester (was one resolve per row).
        $divMap = [];
        try {
            foreach ($this->jadwal->rosterWithDivisi() as $m) {
                $m = (array) $m;
                $mid = trim((string) ($m['id'] ?? $m['user_id'] ?? ''));
                if ($mid !== '') {
                    $divMap[$mid] = (string) ($m['divisi'] ?? '');
                }
            }
        } catch (\Throwable) {
            $divMap = [];
        }
        foreach ($rows as $r) {
            if ($r->user_id === $uid) {
                continue;
            }
            $div = $divMap[$r->user_id] ?? $this->requesterDivisi($r->user_id);
            if (! in_array($div, $divs, true) || ! $this->lingkup->bolehPutusDivisi($me, $div, $r->user_id)) {
                continue;
            }
            $out[] = $this->shape($r);
        }

        return $out;
    }

    /** @return array{kepala_user_id:string,kepala_nama:string,divisi:string}|null who the decider represents */
    private function assertHeadStep(array $me, HrisPengajuan $row, bool $isHr): ?array
    {
        $uid = Teks::s($me['id'] ?? '');
        if ($uid === $row->user_id) {
            throw new HrisError('forbidden', 'Pengajuan sendiri tidak bisa diputus sendiri.', 403);
        }
        $div = $this->requesterDivisi($row->user_id);
        if ($this->lingkup->bolehPutusDivisi($me, $div, $row->user_id)) {
            return $this->lingkup->mewakiliUntuk($me, $div, $row->user_id);
        }
        // No head for this division (office staff), or no head can take it
        // (all on approved leave, no wakil): HR takes the head step too,
        // recorded as such — the trail still shows two decisions.
        if ($isHr && $this->lingkup->hrMenggantikanKepala($row->user_id, $div)) {
            return null;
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
                ->where(function ($q) use ($jid) {
                    $q->where('sumber_id', $jid)->orWhere('sumber_id', 'like', $jid.'#%');
                })->exists();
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
