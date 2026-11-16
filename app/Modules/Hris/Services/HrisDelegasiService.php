<?php

declare(strict_types=1);

namespace App\Modules\Hris\Services;

use App\Auth\AccountRepository;
use App\Modules\Hris\Models\HrisDelegasi;
use App\Modules\Hris\Models\HrisDivisi;
use App\Modules\Hris\Models\HrisKaryawan;
use Illuminate\Support\Facades\DB;

/**
 * Approval delegation while a Kepala Divisi is away (F12). HR names a wakil
 * for one Divisi and one Kepala for a date window; during it the wakil takes
 * that Divisi's Kepala step (queue and decision), nothing else: no read scope
 * over the team (HrisLingkup::lingkup() stays `sendiri`).
 *
 * The Divisi is keyed by its kode, the same key HrisLingkup::headDivisi()
 * returns (the Jadwal code of a shift Divisi). Rows are never deleted: ending
 * early is a cancellation. The enforcement itself lives in HrisLingkup,
 * HrisDivisiService and the flows that decide the Kepala step; this service
 * owns the rows and their rules.
 */
final class HrisDelegasiService
{
    /** Heads' upcoming-leave lookahead shown on the create form. */
    public const LOOKAHEAD_HARI = 30;

    public function __construct(
        private readonly HrisDivisiService $divisi,
        private readonly HrisAuditService $audit,
        private readonly AccountRepository $users,
    ) {}

    private static function s(mixed $v): string
    {
        return is_array($v) || is_object($v) ? '' : trim((string) $v);
    }

    public static function hariIni(): string
    {
        return PunchRules::tglWib(PunchRules::ms());
    }

    private static function tambahHari(string $tgl, int $n): string
    {
        return date('Y-m-d', strtotime($tgl.' 12:00:00 UTC') + $n * 86400);
    }

    private static function selisihHari(string $dari, string $ke): int
    {
        return (int) round((strtotime($ke.' 12:00:00 UTC') - strtotime($dari.' 12:00:00 UTC')) / 86400);
    }

    // ------------------------------------------------------------------ reads

    /**
     * @param  string|null  $status  aktif | mendatang | selesai | semua (default semua)
     * @param  string|null  $divisi  Divisi kode
     * @return array<int,array<string,mixed>>
     */
    public function list(?string $status = null, ?string $divisi = null): array
    {
        $status = strtolower(self::s($status ?? ''));
        if ($status !== '' && ! in_array($status, ['aktif', 'mendatang', 'selesai', 'semua'], true)) {
            throw new HrisError('validation_failed', 'Status harus aktif, mendatang, selesai, atau semua.', 422);
        }
        $today = self::hariIni();
        $q = HrisDelegasi::query()->orderByDesc('mulai')->orderByDesc('created_at')->orderByDesc('id');
        $kode = self::s($divisi ?? '');
        if ($kode !== '') {
            $q->where('divisi', $kode);
        }
        match ($status) {
            'aktif' => $q->whereNull('dibatalkan_at')->where('mulai', '<=', $today)->where('sampai', '>=', $today),
            'mendatang' => $q->whereNull('dibatalkan_at')->where('mulai', '>', $today),
            'selesai' => $q->where(fn ($w) => $w->whereNotNull('dibatalkan_at')->orWhere('sampai', '<', $today)),
            default => null,
        };

        return $q->limit(500)->get()->map(fn (HrisDelegasi $d) => $this->bentuk($d, $today))->all();
    }

    /**
     * Active delegations where $userId is the wakil today, as the Divisi
     * they represent. A delegation whose Kepala no longer heads the Divisi
     * has lapsed and is left out.
     *
     * @return array<int,array{divisi:string,divisi_nama:string,kepala_user_id:string,kepala_nama:string,sampai:string}>
     */
    public function aktifUntukWakil(string $userId, ?string $today = null): array
    {
        $today ??= self::hariIni();
        $peta = $this->divisi->petaKepala();
        $out = [];
        foreach (HrisDelegasi::aktif($today)->where('wakil_user_id', $userId)->orderBy('mulai')->get() as $d) {
            if ($d->divisi_id === null || ! in_array((string) $d->divisi_id, $peta[(string) $d->kepala_user_id] ?? [], true)) {
                continue;
            }
            $out[] = ['divisi' => (string) $d->divisi, 'divisi_nama' => (string) $d->divisi_nama,
                'kepala_user_id' => (string) $d->kepala_user_id, 'kepala_nama' => (string) $d->kepala_nama,
                'sampai' => $d->sampai->format('Y-m-d')];
        }

        return $out;
    }

    /** @return array<int,array<string,mixed>> active delegations of one Divisi (by kode) today */
    public function aktifUntukDivisi(string $kode, ?string $today = null): array
    {
        $today ??= self::hariIni();

        return HrisDelegasi::aktif($today)->where('divisi', $kode)->orderBy('mulai')->get()
            ->map(fn (HrisDelegasi $d) => $this->bentuk($d, $today))->all();
    }

    /**
     * Create-form source: every active Divisi that has heads, with each head,
     * whether they are on approved leave today or soon, and the delegations
     * already covering the Divisi.
     *
     * @return array<int,array<string,mixed>>
     */
    public function kepalaDivisi(): array
    {
        $today = self::hariIni();
        $batas = self::tambahHari($today, self::LOOKAHEAD_HARI);
        $divisi = HrisDivisi::query()->where('aktif', true)->orderBy('urutan')->orderBy('nama')->get();
        $heads = [];
        foreach ($divisi as $d) {
            $heads[$d->id] = $this->divisi->kepala($d);
        }
        $semua = array_values(array_unique(array_merge(...array_values($heads) ?: [[]])));
        $nama = $semua === [] ? [] : $this->users->namesByIds($semua);
        $cuti = [];
        foreach (HrisKetersediaanKepala::cutiDisetujui($semua, $today, $batas) as $c) {
            $cuti[$c['user_id']][] = ['jenis' => $c['jenis'], 'dari' => $c['dari'], 'sampai' => $c['sampai']];
        }
        $aktif = HrisDelegasi::aktif($today)->get()->groupBy('divisi');
        $out = [];
        foreach ($divisi as $d) {
            if ($heads[$d->id] === []) {
                continue;
            }
            $kepala = [];
            foreach ($heads[$d->id] as $uid) {
                $rentang = $cuti[$uid] ?? [];
                $kepala[] = ['user_id' => $uid, 'nama' => (string) ($nama[$uid] ?? $uid),
                    'cuti_hari_ini' => (bool) array_filter($rentang, fn (array $c) => $c['dari'] <= $today && $c['sampai'] >= $today),
                    'cuti_mendatang' => array_values(array_filter($rentang, fn (array $c) => $c['dari'] > $today))];
            }
            $out[] = ['divisi' => $d->kode, 'divisi_id' => $d->id, 'nama' => $d->nama, 'jenis' => $d->jenis,
                'kepala' => $kepala,
                'delegasi_aktif' => ($aktif[$d->kode] ?? collect())->map(fn (HrisDelegasi $x) => $this->bentuk($x, $today))->values()->all()];
        }

        return $out;
    }

    /**
     * Heads on approved leave today or within the next $hari days whose
     * Divisi would be left without a Kepala on at least one of those days
     * (every head on leave, no wakil covering). HR takes those approvals.
     *
     * @return array<int,array{user_id:string,nama:string,divisi:string,divisi_nama:string,dari:string,sampai:string}>
     */
    public function kepalaCutiTanpaWakil(string $today, int $hari = 3): array
    {
        $batas = self::tambahHari($today, $hari);
        $heads = [];
        foreach (HrisDivisi::query()->where('aktif', true)->get() as $d) {
            $heads[$d->id] = ['divisi' => $d, 'kepala' => $this->divisi->kepala($d)];
        }
        $semua = array_values(array_unique(array_merge([], ...array_map(fn (array $h) => $h['kepala'], array_values($heads)))));
        $cuti = HrisKetersediaanKepala::cutiDisetujui($semua, $today, $batas);
        if ($cuti === []) {
            return [];
        }
        $delegasi = HrisDelegasi::berlaku()->where('mulai', '<=', $batas)->where('sampai', '>=', $today)->get();
        $nama = $this->users->namesByIds($semua);
        $out = [];
        foreach ($heads as $h) {
            $d = $h['divisi'];
            if ($h['kepala'] === []) {
                continue;
            }
            $hari0 = [];
            for ($t = $today; $t <= $batas; $t = self::tambahHari($t, 1)) {
                $hari0[] = $t;
            }
            $tanpa = false;
            foreach ($hari0 as $t) {
                $semuaCuti = true;
                foreach ($h['kepala'] as $uid) {
                    $cuti_ = array_filter($cuti, fn (array $c) => $c['user_id'] === $uid && $c['dari'] <= $t && $c['sampai'] >= $t);
                    if ($cuti_ === []) {
                        $semuaCuti = false;
                        break;
                    }
                }
                $diwakili = $delegasi->contains(fn (HrisDelegasi $x) => $x->divisi === $d->kode
                    && $x->mulai->format('Y-m-d') <= $t && $x->sampai->format('Y-m-d') >= $t);
                if ($semuaCuti && ! $diwakili) {
                    $tanpa = true;
                    break;
                }
            }
            if (! $tanpa) {
                continue;
            }
            foreach ($cuti as $c) {
                if (in_array($c['user_id'], $h['kepala'], true)) {
                    $out[] = ['user_id' => $c['user_id'], 'nama' => (string) ($nama[$c['user_id']] ?? $c['user_id']),
                        'divisi' => $d->kode, 'divisi_nama' => (string) $d->nama, 'dari' => $c['dari'], 'sampai' => $c['sampai']];
                }
            }
        }

        return $out;
    }

    // ----------------------------------------------------------------- writes

    /** @param array<string,mixed> $in  @return array<string,mixed> */
    public function buat(array $in, string $by): array
    {
        $kode = self::s($in['divisi'] ?? '');
        $d = $kode === '' ? null : HrisDivisi::query()->where('kode', $kode)->where('aktif', true)->first();
        if (! $d) {
            throw new HrisError('validation_failed', 'Divisi tidak dikenal.', 422);
        }
        $kepalaId = self::s($in['kepala_user_id'] ?? '');
        $wakilId = self::s($in['wakil_user_id'] ?? '');
        if ($kepalaId === '' || ! in_array($kepalaId, $this->divisi->kepala($d), true)) {
            throw new HrisError('bukan_kepala_divisi', 'Orang itu bukan Kepala Divisi '.$d->nama.'.', 422);
        }
        if ($wakilId === '') {
            throw new HrisError('validation_failed', 'Wakil wajib dipilih.', 422);
        }
        if ($wakilId === $kepalaId) {
            throw new HrisError('validation_failed', 'Wakil tidak boleh sama dengan Kepala Divisi yang diwakili.', 422);
        }
        $this->assertKaryawanAktif($wakilId);
        [$mulai, $sampai] = $this->rentang($in['mulai'] ?? '', $in['sampai'] ?? '');
        $alasan = self::s($in['alasan'] ?? '');
        if ($alasan === '') {
            throw new HrisError('validation_failed', 'Alasan wajib diisi.', 422);
        }
        if (mb_strlen($alasan) > 200) {
            throw new HrisError('validation_failed', 'Alasan maksimal 200 karakter.', 422);
        }

        $row = DB::connection('core')->transaction(function () use ($d, $kepalaId, $wakilId, $mulai, $sampai, $alasan, $by) {
            // Lock the Divisi row so two HR users cannot create overlapping windows at once.
            HrisDivisi::query()->whereKey($d->id)->lockForUpdate()->first();
            $bentrok = HrisDelegasi::berlaku()->where('divisi', $d->kode)->where('kepala_user_id', $kepalaId)
                ->where('mulai', '<=', $sampai)->where('sampai', '>=', $mulai)->exists();
            if ($bentrok) {
                throw new HrisError('delegasi_tumpang_tindih',
                    'Kepala ini sudah punya wakil di Divisi ini pada tanggal yang tumpang tindih. Batalkan yang lama dulu.', 422);
            }
            $nama = $this->users->namesByIds([$kepalaId, $wakilId]);

            return HrisDelegasi::query()->create([
                'divisi' => $d->kode, 'divisi_id' => $d->id, 'divisi_nama' => mb_substr((string) $d->nama, 0, 120),
                'kepala_user_id' => $kepalaId, 'kepala_nama' => mb_substr((string) ($nama[$kepalaId] ?? $kepalaId), 0, 120),
                'wakil_user_id' => $wakilId, 'wakil_nama' => mb_substr((string) ($nama[$wakilId] ?? $wakilId), 0, 120),
                'mulai' => $mulai, 'sampai' => $sampai, 'alasan' => $alasan,
                'dibuat_oleh' => mb_substr($by, 0, 120),
            ]);
        });
        $this->audit->record($by, 'delegasi_dibuat', 'hris_delegasi', $row->id,
            ['divisi' => $row->divisi, 'kepala' => $kepalaId, 'wakil' => $wakilId, 'mulai' => $mulai, 'sampai' => $sampai]);

        return $this->bentuk($row->fresh(), self::hariIni());
    }

    /** @return array<string,mixed> */
    public function batal(string $id, mixed $alasan, string $by): array
    {
        $row = HrisDelegasi::query()->find(self::s($id)) ?? throw new HrisError('not_found', 'Delegasi tidak ada.', 404);
        if ($row->dibatalkan_at !== null) {
            throw new HrisError('delegasi_dibatalkan', 'Delegasi ini sudah dibatalkan.', 409);
        }
        $alasan = mb_substr(self::s($alasan), 0, 200);
        $row->fill(['dibatalkan_at' => now(), 'dibatalkan_oleh' => mb_substr($by, 0, 120),
            'alasan_batal' => $alasan === '' ? null : $alasan])->save();
        $this->audit->record($by, 'delegasi_dibatalkan', 'hris_delegasi', $row->id,
            ['divisi' => $row->divisi, 'kepala' => $row->kepala_user_id, 'wakil' => $row->wakil_user_id, 'alasan' => $alasan]);

        return $this->bentuk($row->fresh(), self::hariIni());
    }

    // ---------------------------------------------------------------- helpers

    /** @return array<string,mixed> */
    public function bentuk(HrisDelegasi $d, string $today): array
    {
        $mulai = $d->mulai->format('Y-m-d');
        $sampai = $d->sampai->format('Y-m-d');
        $status = match (true) {
            $d->dibatalkan_at !== null => 'DIBATALKAN',
            $sampai < $today => 'SELESAI',
            $mulai > $today => 'AKAN_DATANG',
            default => 'AKTIF',
        };

        return ['id' => $d->id, 'divisi' => $d->divisi, 'divisi_id' => $d->divisi_id, 'divisi_nama' => $d->divisi_nama,
            'kepala_user_id' => $d->kepala_user_id, 'kepala_nama' => $d->kepala_nama,
            'wakil_user_id' => $d->wakil_user_id, 'wakil_nama' => $d->wakil_nama,
            'mulai' => $mulai, 'sampai' => $sampai, 'alasan' => $d->alasan, 'status' => $status,
            'dibuat_oleh' => $d->dibuat_oleh,
            'dibatalkan_at' => $d->dibatalkan_at?->toIso8601String(),
            'dibatalkan_oleh' => $d->dibatalkan_oleh, 'alasan_batal' => $d->alasan_batal,
            'berubah' => (int) $d->version];
    }

    /** @return array{0:string,1:string} */
    private function rentang(mixed $mulai, mixed $sampai): array
    {
        $m = PunchRules::tglValid($mulai);
        $s = PunchRules::tglValid($sampai);
        if ($m === '' || $s === '') {
            throw new HrisError('validation_failed', 'Tanggal mulai dan sampai wajib diisi (YYYY-MM-DD).', 422);
        }
        if ($s < $m) {
            throw new HrisError('validation_failed', 'Tanggal sampai tidak boleh sebelum tanggal mulai.', 422);
        }
        if (self::selisihHari($m, $s) + 1 > HrisDelegasi::MAKS_HARI) {
            throw new HrisError('validation_failed', 'Delegasi maksimal '.HrisDelegasi::MAKS_HARI.' hari.', 422);
        }
        if ($s < self::hariIni()) {
            throw new HrisError('validation_failed', 'Delegasi yang sudah lewat tidak bisa dibuat.', 422);
        }

        return [$m, $s];
    }

    /** The wakil must be a User that is still active and still employed. */
    private function assertKaryawanAktif(string $userId): void
    {
        $u = $this->users->userById($userId);
        $k = HrisKaryawan::query()->where('user_id', $userId)->first();
        $keluar = $k?->tanggal_keluar?->format('Y-m-d');
        if (! $u || (int) ($u['active'] ?? 0) !== 1 || ! $k || ($keluar !== null && $keluar < self::hariIni())) {
            throw new HrisError('karyawan_nonaktif', 'Wakil harus karyawan yang masih aktif.', 422);
        }
    }
}
