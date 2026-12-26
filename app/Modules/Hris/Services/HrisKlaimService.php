<?php

declare(strict_types=1);

namespace App\Modules\Hris\Services;

use App\Auth\AccountRepository;
use App\Modules\Hris\Models\HrisKlaim;
use App\Modules\Hris\Models\HrisPayrollRun;
use App\Modules\Jadwal\Services\JadwalService;
use App\Support\Divisi;
use App\Support\Teks;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Reimbursement claims (Task 4): crew file with a mandatory receipt photo
 * (stored on the private disk), then a 2-step approval (Kepala
 * Divisi → HR). Every business number comes from pengaturan (Task 2 owns
 * the document): the monthly plafon. The filing date
 * belongs to the run of its calendar month; a locked run blocks both
 * filing and decisions. Pending rows eat the plafon; settled rows leave
 * the queue. Kasbon/bonus are NOT built here (see docs; those paths 404).
 */
final class HrisKlaimService
{
    public const MENUNGGU_KEPALA = 'MENUNGGU_KEPALA';

    public const MENUNGGU_HR = 'MENUNGGU_HR';

    public const DISETUJUI = 'DISETUJUI';

    public const DITOLAK = 'DITOLAK';

    /** Crew history cap: enough for the screen, never an unbounded read. */
    private const BATAS_DAFTAR = 200;

    /** Exact claim categories (frontend copy uses these same words). */
    public const KATEGORI = ['BBM', 'parkir', 'ATK', 'medis', 'dinas'];

    /** Receipt types, verified from the bytes (finfo), never from a data-URL header. */
    public const STRUK_MIME = ['image/jpeg' => 'jpg', 'image/png' => 'png'];

    /**
     * Waiting claims with a photo per person. Claims cannot be cancelled and a
     * month of parking receipts is normal, so this sits above the 10 of
     * pengajuan attachments while still closing mass storage hoarding.
     */
    public const MAKS_STRUK_MENUNGGU = 30;

    private const FOLDER_STRUK = 'hris-struk';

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
        // The photo is mandatory server-side, not just in the UI.
        $foto = self::bacaStruk($in['struk'] ?? null);
        $struk = mb_substr(trim(Teks::s($in['struk_nama'] ?? '')), 0, 255);
        if ($struk === '') {
            $struk = 'struk.'.$foto['ekstensi'];
        }
        $kunci = Teks::s($in['idempotency_key'] ?? '');
        if (strlen($kunci) > 64) {
            throw new HrisError('validation_failed', 'idempotency_key maksimal 64 karakter.', 422);
        }

        $atur = $this->pengaturan->pengaturan();
        $bulan = HrisPayrollHitung::bulanRun($tanggal);
        // Precedence: the run lock first (a locked month refuses everything),
        // then the plafon check against what the month already promises.
        $this->pastikanRunTerbuka($tanggal, $bulan);
        $this->pastikanPlafon($uid, $bulan, $nominal, $atur['plafonKlaim'] ?? 0, $kategori);

        $row = HrisKlaim::query()->getConnection()->transaction(function () use (
            $uid, $tanggal, $kategori, $nominal, $struk, $kunci, $foto) {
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
                        && (string) $sama->struk_nama === $struk
                        && (string) $sama->struk_sha256 === $foto['sha256'];
                    if (! $cocok) {
                        throw new HrisError('idempotency_bentrok',
                            'Kunci ini sudah dipakai klaim lain. Pakai kunci baru.', 409);
                    }
                    $this->dibuat = false;

                    return $sama;
                }
            }

            $menunggu = HrisKlaim::query()->where('user_id', $uid)
                ->whereIn('status', [self::MENUNGGU_KEPALA, self::MENUNGGU_HR])
                ->whereNotNull('struk_path')->count();
            if ($menunggu >= self::MAKS_STRUK_MENUNGGU) {
                throw new HrisError('validation_failed',
                    'Terlalu banyak klaim menunggu (maks '.self::MAKS_STRUK_MENUNGGU.'). Tunggu klaim lama diputus dulu.', 422);
            }
            $path = 'struk_'.strtolower((string) Str::ulid()).'.'.$foto['ekstensi'];
            if (! Storage::disk('local')->put(self::FOLDER_STRUK.'/'.$path, $foto['bytes'])) {
                throw new HrisError('struk_gagal_simpan', 'Foto struk gagal disimpan. Coba lagi.', 500);
            }

            try {
                return HrisKlaim::query()->create([
                    'user_id' => $uid, 'tanggal' => $tanggal, 'kategori' => $kategori,
                    'nominal' => $nominal, 'struk_nama' => $struk,
                    'struk_path' => $path, 'struk_mime' => $foto['mime'], 'struk_sha256' => $foto['sha256'],
                    'status' => self::MENUNGGU_KEPALA,
                    'idempotency_key' => $kunci === '' ? null : $kunci,
                ]);
            } catch (\Throwable $e) {
                Storage::disk('local')->delete(self::FOLDER_STRUK.'/'.$path);
                throw $e;
            }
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
        $mewakili = $this->pastikanKepala($me, $row->user_id);
        $this->pastikanRunTerbuka((string) $row->tanggal->format('Y-m-d'),
            HrisPayrollHitung::bulanRun((string) $row->tanggal->format('Y-m-d')));
        $nota = mb_substr(trim($nota), 0, 255);
        if ($status === self::DITOLAK && $nota === '') {
            throw new HrisError('validation_failed', 'Penolakan wajib disertai catatan untuk kru.', 422);
        }
        $nama = Teks::s($me['name'] ?? '');
        $row->fill(['status' => $status === self::DISETUJUI ? self::MENUNGGU_HR : self::DITOLAK])->save();
        $this->audit->record($nama, 'klaim_diputus_kepala', 'hris_klaim', $row->id,
            ['status' => $row->status] + ($mewakili === null ? []
                : ['mewakili' => $mewakili['kepala_nama'], 'mewakili_id' => $mewakili['kepala_user_id']]));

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
            HrisPayrollHitung::bulanRun((string) $row->tanggal->format('Y-m-d')));
        $nota = mb_substr(trim($nota), 0, 255);
        if ($status === self::DITOLAK && $nota === '') {
            throw new HrisError('validation_failed', 'Penolakan wajib disertai catatan untuk kru.', 422);
        }
        // The plafon is re-checked at settlement: a lowered plafon (or a
        // crowded month) refuses the payout here, not silently overpays.
        if ($status === self::DISETUJUI) {
            $this->pastikanPlafon($row->user_id,
                HrisPayrollHitung::bulanRun((string) $row->tanggal->format('Y-m-d')),
                0, $atur['plafonKlaim'] ?? 0, (string) $row->kategori);
        }
        $nama = Teks::s($me['name'] ?? '');
        $row->fill(['status' => $status])->save();
        $this->audit->record($nama, 'klaim_diputus_hr', 'hris_klaim', $row->id,
            ['status' => $status]);

        return $row->fresh();
    }

    // ------------------------------------------------------------------ read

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

        return array_map(fn (HrisKlaim $r) => $this->shape($r),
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
            throw new HrisError('forbidden', 'Daftar klaim hanya untuk HR dan Kepala Divisi.', 403);
        }
        if (trim($bulan) === '') {
            throw new HrisError('validation_failed', 'Bulan harus YYYY-MM.', 422);
        }
        $rows = $this->barisBulan($bulan, null, null);
        if (! $hr) {
            $rows = array_filter($rows,
                fn (HrisKlaim $r) => $this->lingkup->bolehPutusDivisi($me, $this->requesterDivisi($r->user_id), $r->user_id));
        }

        return array_values(array_map(fn (HrisKlaim $r) => $this->shape($r), $rows));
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
            throw new HrisError('forbidden', 'Daftar klaim hanya untuk HR dan Kepala Divisi.', 403);
        }
        $q = HrisKlaim::query()->whereNotIn('status', [self::DISETUJUI, self::DITOLAK])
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

    /** @return array<int,HrisKlaim> */
    private function barisBulan(string $bulan, ?int $batas, ?string $uid): array
    {
        $q = HrisKlaim::query()->orderByDesc('tanggal')->orderByDesc('created_at');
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

    /**
     * The receipt photo for its owner, HR, or the Kepala Divisi of the
     * requester's division (the scope of daftar()). A reader other than the
     * owner is audited because medis receipts carry health data.
     *
     * @return array{file:string,nama:string,mime:string}
     */
    public function strukBerkas(array $me, HrisKlaim $row): array
    {
        $uid = Teks::s($me['id'] ?? '');
        $milik = $uid !== '' && $uid === (string) $row->user_id;
        // F12: the wakil decides the claim, so they must see its receipt.
        $kepala = $this->lingkup->bolehPutusDivisi($me, $this->requesterDivisi($row->user_id), (string) $row->user_id);
        if (! $milik && ! $kepala && ! $this->lingkup->isHr($me)) {
            throw new HrisError('forbidden', 'Tidak berhak melihat struk ini.', 403);
        }
        $key = self::FOLDER_STRUK.'/'.$row->struk_path;
        if (! $row->struk_path || ! Storage::disk('local')->exists($key)) {
            throw new HrisError('not_found', 'Foto struk tidak ada.', 404);
        }
        if (! $milik) {
            $this->audit->record(Teks::s($me['name'] ?? ''), 'struk_klaim_dibuka', 'hris_klaim', $row->id, []);
        }
        $ekstensi = self::STRUK_MIME[(string) $row->struk_mime] ?? 'jpg';

        return ['file' => Storage::disk('local')->path($key),
            'nama' => 'struk-'.$row->tanggal->format('Y-m-d').'.'.$ekstensi,
            'mime' => (string) $row->struk_mime];
    }

    /** @return array<string,mixed> */
    public function shape(HrisKlaim $row): array
    {
        $atur = $this->pengaturan->pengaturan();
        $tanggal = (string) $row->tanggal->format('Y-m-d');

        return [
            'id' => $row->id, 'user_id' => $row->user_id, 'nama' => $this->namaUser($row->user_id),
            'tanggal' => $tanggal, 'kategori' => (string) $row->kategori,
            'nominal' => (int) $row->nominal, 'struk_nama' => (string) $row->struk_nama,
            'ada_struk' => (bool) $row->struk_path,
            'struk_url' => $row->struk_path ? "/api/v1/hris/klaim/{$row->id}/struk" : null,
            'status' => $row->status,
            'bulan_run' => HrisPayrollHitung::bulanRun($tanggal),
            'plafon' => self::plafonUntuk($atur['plafonKlaim'] ?? 0, (string) $row->kategori),
            'diajukan_at' => $row->created_at === null ? null : (int) $row->created_at->timestamp * 1000,
            'berubah' => (int) $row->version,
        ];
    }

    // ---------------------------------------------------------------- helpers

    /** @return array{bytes:string,mime:string,ekstensi:string,sha256:string} */
    private static function bacaStruk(mixed $struk): array
    {
        $struk = is_string($struk) ? trim($struk) : '';
        if ($struk === '') {
            throw new HrisError('validation_failed', 'Foto struk wajib dilampirkan.', 422);
        }
        if (str_starts_with($struk, 'data:')) {
            $pos = strpos($struk, ',');
            if ($pos === false) {
                throw new HrisError('validation_failed', 'Foto struk tidak valid.', 422);
            }
            $struk = substr($struk, $pos + 1);
        }
        $bytes = base64_decode($struk, true);
        if ($bytes === false || $bytes === '' || strlen($bytes) > 10 * 1024 * 1024) {
            throw new HrisError('validation_failed', 'Foto struk tidak valid (base64, maks 10 MB).', 422);
        }
        $mime = (new \finfo(FILEINFO_MIME_TYPE))->buffer($bytes) ?: 'application/octet-stream';
        $ekstensi = self::STRUK_MIME[$mime] ?? null;
        if ($ekstensi === null) {
            throw new HrisError('validation_failed', 'Foto struk harus JPG atau PNG.', 422);
        }

        return ['bytes' => $bytes, 'mime' => $mime, 'ekstensi' => $ekstensi, 'sha256' => hash('sha256', $bytes)];
    }

    /** Settings hold one shared figure or a per-kategori map; a missing kategori is 0 (not set). */
    private static function plafonUntuk(mixed $plafon, string $kategori): int
    {
        return is_array($plafon) ? (int) ($plafon[$kategori] ?? 0) : (int) $plafon;
    }

    /**
     * Monthly plafon from pengaturan, counting what is already promised:
     * waiting rows (kepala + HR) plus approved ones. Rejected rows free
     * the plafon again. $tambahan is the new filing on top (0 when the
     * row is already in the queue, e.g. at HR settlement).
     */
    private function pastikanPlafon(string $uid, string $bulan, int $tambahan, mixed $aturPlafon, string $kategori): void
    {
        $plafon = self::plafonUntuk($aturPlafon, $kategori);
        $perKategori = is_array($aturPlafon);
        $pakai = 0;
        // No try/catch on purpose: a DB read failure must propagate (500),
        // never silently pass as an empty queue (fallback-open).
        $rows = HrisKlaim::query()->where('user_id', $uid)
            ->whereIn('status', [self::MENUNGGU_KEPALA, self::MENUNGGU_HR, self::DISETUJUI])->get();
        foreach ($rows as $r) {
            $tgl = (string) $r->tanggal->format('Y-m-d');
            if (HrisPayrollHitung::bulanRun($tgl) === $bulan && (! $perKategori || (string) $r->kategori === $kategori)) {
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

    /** @return array{kepala_user_id:string,kepala_nama:string,divisi:string}|null who a wakil (F12) represents */
    private function pastikanKepala(array $me, string $requesterId): ?array
    {
        $uid = Teks::s($me['id'] ?? '');
        if ($uid === $requesterId) {
            throw new HrisError('forbidden', 'Klaim sendiri tidak bisa diputus sendiri.', 403);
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
