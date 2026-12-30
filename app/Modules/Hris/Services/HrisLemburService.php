<?php

declare(strict_types=1);

namespace App\Modules\Hris\Services;

use App\Auth\AccountRepository;
use App\Modules\Hris\Models\HrisKaryawan;
use App\Modules\Hris\Models\HrisLembur;
use App\Modules\Hris\Models\HrisPayrollRun;
use App\Modules\Jadwal\Services\JadwalService;
use App\Support\Divisi;
use App\Support\Teks;

/**
 * Overtime filings (Task 3): crew file with mandatory pra-setuju, then a
 * 2-step approval (Kepala Divisi → HR). Every business number comes from
 * pengaturan (Task 2 owns the document): the per-day cap, the hourly rate
 * (via the Task 1 engine) and the eligible-jabatan list. The filing date
 * belongs to the run of its calendar month; a locked run blocks both
 * filing and decisions. Settled rows leave the queue.
 */
final class HrisLemburService
{
    public const MENUNGGU_KEPALA = 'MENUNGGU_KEPALA';

    public const MENUNGGU_HR = 'MENUNGGU_HR';

    public const DISETUJUI = 'DISETUJUI';

    public const DITOLAK = 'DITOLAK';

    /** Crew history cap: enough for the screen, never an unbounded read. */
    private const BATAS_DAFTAR = 200;

    public function __construct(
        private readonly HrisPayrollStrukturService $pengaturan,
        private readonly HrisLingkup $lingkup,
        private readonly HrisAuditService $audit,
        private readonly HrisCalendar $calendar,
        private readonly JadwalService $jadwal,
        private readonly HrisPeriodeKunci $periode,
        private readonly AccountRepository $users,
    ) {}

    /**
     * True when the last create() call inserted a row; false when it
     * replayed an earlier row through an idempotency key. Reset on every
     * call, so the controller can answer 201 vs 200 like the other
     * idempotent submit endpoints (pengajuan, ubah shift, koreksi absen).
     */
    public bool $dibuat = true;

    /** @param  array{id:string,name:string}  $me */
    public function create(array $me, array $in): HrisLembur
    {
        $this->dibuat = true;
        $uid = Teks::s($me['id'] ?? '');
        $nama = Teks::s($me['name'] ?? '');
        if ($uid === '') {
            throw new HrisError('unauthenticated', 'Login required.', 401);
        }
        $tanggal = PunchRules::tglValid($in['tanggal'] ?? '');
        if ($tanggal === '') {
            throw new HrisError('validation_failed', 'Tanggal lembur harus YYYY-MM-DD.', 422);
        }
        $mulai = self::jamValid($in['mulai'] ?? '');
        $selesai = self::jamValid($in['selesai'] ?? '');
        if ($mulai === '' || $selesai === '') {
            throw new HrisError('validation_failed', 'Jam mulai/selesai harus HH:MM.', 422);
        }
        $jam = self::jamDari($mulai, $selesai);
        $alasan = mb_substr(trim(Teks::s($in['alasan'] ?? '')), 0, 255);
        if ($alasan === '') {
            throw new HrisError('validation_failed', 'Alasan lembur wajib diisi.', 422);
        }
        // Ruling: the head's pre-approval is a submit-path validation, not a
        // button-only guard — a filing without pra_setuju is rejected here.
        $pra = $in['pra_setuju'] ?? null;
        if (! ($pra === true || $pra === 1 || $pra === '1')) {
            throw new HrisError('validation_failed',
                'Lembur butuh pra-persetujuan kepala divisi (pra_setuju harus true).', 422);
        }
        $dispensasi = ! empty($in['dispensasi']);
        $kunci = Teks::s($in['idempotency_key'] ?? '');
        if (strlen($kunci) > 64) {
            throw new HrisError('validation_failed', 'idempotency_key maksimal 64 karakter.', 422);
        }

        $atur = $this->pengaturan->pengaturan();
        $maks = (float) ($atur['maksLemburJamHari'] ?? 0);
        if ($jam > $maks + 1e-9) {
            throw new HrisError('validation_failed',
                "Lembur maksimal {$maks} jam per hari.", 422, ['maks' => $maks, 'jam' => $jam]);
        }
        $this->pastikanEligible($uid, $atur['jabatanEligible'] ?? []);
        if ($this->calendar->isHoliday($tanggal) && ! $dispensasi) {
            throw new HrisError('validation_failed',
                'Tanggal merah butuh dispensasi. Minta dispensasi dulu lalu ajukan ulang.', 422);
        }
        $bulan = HrisPayrollHitung::bulanRun($tanggal);
        $this->pastikanRunTerbuka($tanggal, $bulan);

        $row = HrisLembur::query()->getConnection()->transaction(function () use (
            $uid, $tanggal, $mulai, $selesai, $jam, $alasan, $kunci, $dispensasi) {
            if ($kunci !== '') {
                $sama = HrisLembur::query()->where('user_id', $uid)
                    ->where('idempotency_key', $kunci)->lockForUpdate()->first();
                if ($sama) {
                    // Same key + same payload replays the old row (twin of the
                    // pengajuan replay); anything else is a key clash. Only a
                    // still-waiting row replays.
                    $cocok = in_array($sama->status, [self::MENUNGGU_KEPALA, self::MENUNGGU_HR], true)
                        && (string) $sama->tanggal->format('Y-m-d') === $tanggal
                        && (string) $sama->mulai === $mulai && (string) $sama->selesai === $selesai
                        && (string) $sama->alasan === $alasan && (bool) $sama->pra_setuju
                        && (bool) $sama->dispensasi === $dispensasi;
                    if (! $cocok) {
                        throw new HrisError('idempotency_bentrok',
                            'Kunci ini sudah dipakai lembur lain. Pakai kunci baru.', 409);
                    }
                    $this->dibuat = false;

                    return $sama;
                }
            }

            return HrisLembur::query()->create([
                'user_id' => $uid, 'tanggal' => $tanggal, 'mulai' => $mulai, 'selesai' => $selesai,
                'jam' => $jam, 'alasan' => $alasan, 'pra_setuju' => true, 'dispensasi' => $dispensasi,
                'status' => self::MENUNGGU_KEPALA,
                'idempotency_key' => $kunci === '' ? null : $kunci,
            ]);
        });
        $this->audit->record($nama, 'lembur_diajukan', 'hris_lembur', $row->id,
            ['tanggal' => $tanggal, 'jam' => $jam, 'bulan_run' => $bulan]);

        return $row;
    }

    /** @param  array{id:string,name:string}  $me */
    public function putuskanKepala(array $me, HrisLembur $row, string $status, string $nota): HrisLembur
    {
        return HrisLembur::query()->getConnection()->transaction(fn () => $this->kepalaTerkunci(
            $me, HrisLembur::query()->lockForUpdate()->findOrFail($row->id), $status, $nota));
    }

    /** @param  array{id:string,name:string}  $me */
    public function putuskanHr(array $me, HrisLembur $row, string $status, string $nota): HrisLembur
    {
        return HrisLembur::query()->getConnection()->transaction(fn () => $this->hrTerkunci(
            $me, HrisLembur::query()->lockForUpdate()->findOrFail($row->id), $status, $nota));
    }

    private function kepalaTerkunci(array $me, HrisLembur $row, string $status, string $nota): HrisLembur
    {
        $status = strtoupper(trim($status));
        if ($status !== self::DISETUJUI && $status !== self::DITOLAK) {
            throw new HrisError('validation_failed', 'Keputusan hanya boleh DISETUJUI atau DITOLAK.', 422);
        }
        if ($row->status !== self::MENUNGGU_KEPALA) {
            throw new HrisError('already_decided', 'Lembur ini sudah diputus.', 409);
        }
        $mewakili = $this->pastikanKepala($me, $row->user_id);
        $this->pastikanRunTerbuka((string) $row->tanggal->format('Y-m-d'),
            HrisPayrollHitung::bulanRun((string) $row->tanggal->format('Y-m-d')));
        $nota = mb_substr(trim($nota), 0, 255);
        if ($status === self::DITOLAK && $nota === '') {
            throw new HrisError('validation_failed', 'Penolakan wajib disertai catatan untuk kru.', 422);
        }
        $nama = Teks::s($me['name'] ?? '');
        $row->fill([
            'disetujui_kepala_oleh' => mb_substr($nama, 0, 120),
            'status' => $status === self::DISETUJUI ? self::MENUNGGU_HR : self::DITOLAK,
        ])->save();
        $this->audit->record($nama, 'lembur_diputus_kepala', 'hris_lembur', $row->id,
            ['status' => $row->status] + ($mewakili === null ? []
                : ['mewakili' => $mewakili['kepala_nama'], 'mewakili_id' => $mewakili['kepala_user_id']]));

        return $row->fresh();
    }

    private function hrTerkunci(array $me, HrisLembur $row, string $status, string $nota): HrisLembur
    {
        $this->lingkup->assertHr($me, 'Memutus lembur');
        $uid = Teks::s($me['id'] ?? '');
        if ($uid === $row->user_id) {
            throw new HrisError('forbidden', 'Lembur sendiri tidak bisa diputus sendiri.', 403);
        }
        $status = strtoupper(trim($status));
        if ($status !== self::DISETUJUI && $status !== self::DITOLAK) {
            throw new HrisError('validation_failed', 'Keputusan hanya boleh DISETUJUI atau DITOLAK.', 422);
        }
        if ($row->status !== self::MENUNGGU_HR) {
            throw new HrisError('already_decided', 'Lembur ini sudah diputus.', 409);
        }
        $this->pastikanRunTerbuka((string) $row->tanggal->format('Y-m-d'),
            HrisPayrollHitung::bulanRun((string) $row->tanggal->format('Y-m-d')));
        $nota = mb_substr(trim($nota), 0, 255);
        if ($status === self::DITOLAK && $nota === '') {
            throw new HrisError('validation_failed', 'Penolakan wajib disertai catatan untuk kru.', 422);
        }
        $nama = Teks::s($me['name'] ?? '');
        $row->fill([
            'disetujui_hr_oleh' => mb_substr($nama, 0, 120),
            'status' => $status,
        ])->save();
        $this->audit->record($nama, 'lembur_diputus_hr', 'hris_lembur', $row->id,
            ['status' => $status]);

        return $row->fresh();
    }

    // ------------------------------------------------------------------ list

    /**
     * The caller's own filings, newest first; bulan narrows to one run month.
     *
     * @param  array{id:string,name:string}  $me
     * @return array<int,array<string,mixed>>
     */
    public function saya(array $me, string $bulan = ''): array
    {
        $uid = Teks::s($me['id'] ?? '');
        if ($uid === '') {
            throw new HrisError('unauthenticated', 'Login required.', 401);
        }

        return array_map(fn (HrisLembur $r) => $this->shape($r),
            $this->barisBulan($bulan, self::BATAS_DAFTAR, $uid));
    }

    /**
     * One run month for the deciders: HR sees everyone, a Kepala Divisi the
     * divisions they head, anyone else is refused.
     *
     * @param  array{id:string,name:string}  $me
     * @return array<int,array<string,mixed>>
     */
    public function daftar(array $me, string $bulan): array
    {
        $hr = $this->lingkup->isHr($me);
        $kepala = $this->lingkup->divisiPutus($me);
        if (! $hr && $kepala === []) {
            throw new HrisError('forbidden', 'Daftar lembur hanya untuk HR dan Kepala Divisi.', 403);
        }
        if (trim($bulan) === '') {
            throw new HrisError('validation_failed', 'Bulan harus YYYY-MM.', 422);
        }
        $rows = $this->barisBulan($bulan, null, null);
        if (! $hr) {
            $rows = array_filter($rows,
                fn (HrisLembur $r) => $this->lingkup->bolehPutusDivisi($me, $this->requesterDivisi($r->user_id), $r->user_id));
        }

        return array_values(array_map(fn (HrisLembur $r) => $this->shape($r), $rows));
    }

    /**
     * Rows of daftar() still waiting for a decision in either run month,
     * counted with the same scope rule. Waiting = anything except
     * DISETUJUI / DITOLAK (the Kotak keputusan reads every other status as
     * a pending stage). The months are distinct date ranges, so a row is
     * never counted twice.
     *
     * @param  array<int,string>  $bulanList  YYYY-MM
     */
    public function hitungMenunggu(array $me, array $bulanList): int
    {
        $hr = $this->lingkup->isHr($me);
        if (! $hr && $this->lingkup->divisiPutus($me) === []) {
            throw new HrisError('forbidden', 'Daftar lembur hanya untuk HR dan Kepala Divisi.', 403);
        }
        $q = HrisLembur::query()->whereNotIn('status', [self::DISETUJUI, self::DITOLAK])
            ->where(function ($w) use ($bulanList): void {
                foreach ($bulanList as $b) {
                    if (! preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $b)) {
                        throw new HrisError('validation_failed', 'Bulan harus YYYY-MM.', 422);
                    }
                    $w->orWhereBetween('tanggal', HrisPayrollHitung::rentangBulan($b));
                }
            });
        if ($hr) {
            return $q->count();
        }
        $n = 0;
        foreach ($q->get(['id', 'user_id']) as $r) {
            if ($this->lingkup->bolehPutusDivisi($me, $this->requesterDivisi($r->user_id), $r->user_id)) {
                $n++;
            }
        }

        return $n;
    }

    /** @return array<int,HrisLembur> */
    private function barisBulan(string $bulan, ?int $batas, ?string $uid): array
    {
        $q = HrisLembur::query()->orderByDesc('tanggal')->orderByDesc('created_at');
        if ($uid !== null) {
            $q->where('user_id', $uid);
        }
        if ($batas !== null) {
            $q->limit($batas);
        }
        if (trim($bulan) === '') {
            return $q->get()->all();
        }
        if (! preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $bulan)) {
            throw new HrisError('validation_failed', 'Bulan harus YYYY-MM.', 422);
        }
        $q->whereBetween('tanggal', HrisPayrollHitung::rentangBulan($bulan));

        return $q->get()->all();
    }

    // ------------------------------------------------------------------ read

    /** @return array<string,mixed> */
    public function shape(HrisLembur $row): array
    {
        $atur = $this->pengaturan->pengaturan();
        $tarif = (int) ($atur['tarifLemburJam'] ?? 0);
        $jam = (float) $row->jam;
        $tanggal = (string) $row->tanggal->format('Y-m-d');

        return [
            'id' => $row->id, 'user_id' => $row->user_id, 'nama' => $this->namaUser($row->user_id),
            'tanggal' => $tanggal, 'mulai' => (string) $row->mulai, 'selesai' => (string) $row->selesai,
            'jam' => $jam, 'tarif_per_jam' => $tarif,
            // Task 1 engine, explicit configured rate — never a hard-coded guess.
            'nominal' => HrisPayrollHitung::tarifLemburFlat($jam, $tarif),
            'alasan' => (string) $row->alasan, 'pra_setuju' => (bool) $row->pra_setuju,
            'dispensasi' => (bool) $row->dispensasi,
            'status' => $row->status,
            'bulan_run' => HrisPayrollHitung::bulanRun($tanggal),
            'disetujui_kepala_oleh' => (string) $row->disetujui_kepala_oleh,
            'disetujui_hr_oleh' => (string) $row->disetujui_hr_oleh,
            'diajukan_at' => $row->created_at === null ? null : (int) $row->created_at->timestamp * 1000,
            'berubah' => (int) $row->version,
        ];
    }

    // ---------------------------------------------------------------- helpers

    private static function jamValid(mixed $v): string
    {
        $s = is_array($v) || is_object($v) ? '' : trim((string) $v);
        if (! preg_match('/^(\d{2}):(\d{2})$/', $s, $m)) {
            return '';
        }
        if ((int) $m[1] > 23 || (int) $m[2] > 59) {
            return '';
        }

        return $s;
    }

    /** Hours between HH:MM pair; the end must be after the start. */
    private static function jamDari(string $mulai, string $selesai): float
    {
        [$mh, $mm] = array_map('intval', explode(':', $mulai));
        [$sh, $sm] = array_map('intval', explode(':', $selesai));
        $beda = ($sh * 60 + $sm) - ($mh * 60 + $mm);
        if ($beda <= 0) {
            throw new HrisError('validation_failed', 'Jam selesai harus setelah jam mulai.', 422);
        }

        return round($beda / 60, 2);
    }

    /** Empty list = every jabatan may file; otherwise the name must match. */
    private function pastikanEligible(string $uid, mixed $eligible): void
    {
        $daftar = is_array($eligible) ? array_values($eligible) : [];
        if ($daftar === []) {
            return;
        }
        $nama = null;
        try {
            $nama = HrisKaryawan::query()->with('jabatan')->where('user_id', $uid)->first()?->jabatan?->nama;
        } catch (\Throwable) {
            $nama = null;
        }
        if (! is_string($nama) || $nama === '' || ! in_array($nama, $daftar, true)) {
            throw new HrisError('jabatan_tidak_eligible', 'Jabatan tidak eligible lembur.', 422);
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
                "Run {$bulan} sudah dikunci. Lembur tanggal {$tanggal} ikut run berikutnya.", 409,
                ['bulan' => $bulan]);
        }
    }

    /** @return array{kepala_user_id:string,kepala_nama:string,divisi:string}|null who a wakil (F12) represents */
    private function pastikanKepala(array $me, string $requesterId): ?array
    {
        $uid = Teks::s($me['id'] ?? '');
        if ($uid === $requesterId) {
            throw new HrisError('forbidden', 'Lembur sendiri tidak bisa diputus sendiri.', 403);
        }
        $div = $this->requesterDivisi($requesterId);
        if ($this->lingkup->bolehPutusDivisi($me, $div, $requesterId)) {
            return $this->lingkup->mewakiliUntuk($me, $div, $requesterId);
        }
        // No head for this division, or none can take the step (all on
        // approved leave, no wakil) or the requester is a head: HR takes it.
        if ($this->lingkup->isHr($me) && $this->lingkup->hrMenggantikanKepala($requesterId, $div)) {
            return null;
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

            return $u ? (string) ($u['name'] ?? $userId) : ($this->users->archivedName($userId) ?? $userId);
        } catch (\Throwable) {
            return $userId;
        }
    }
}
