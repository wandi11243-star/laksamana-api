<?php

declare(strict_types=1);

namespace App\Modules\Hris\Services;

use App\Modules\Dw\Services\DwService;
use App\Modules\Hris\Models\HrisDwAkun;
use App\Modules\Hris\Models\HrisKetukan;
use App\Modules\Hris\Models\HrisKoreksiAbsen;
use Carbon\CarbonImmutable;

/**
 * Attendance corrections of a Pekerja Harian (#427 phase 4).
 *
 * The DW files "I came but I am recorded absent" (jenis HADIR) or "my clock-out
 * is missing or wrong" (jenis PULANG) for one of their own assignments; HRD
 * (never a head) decides in its own queue. No new table: the rows live in
 * hris_koreksi_absen, told apart from staff rows by `user_id = dw:<dwId>`
 * (every staff list excludes them, see HrisKoreksiAbsen::scopeStaf):
 *  - jenis HADIR = arah MASUK + jam (the clock-in), jenis PULANG = arah PULANG + jam;
 *  - blok = the assignment's order within its day (the DW punch block);
 *  - the assignment id lives in idempotency_key as `dwk:<ajuan_id>:<base36 ms>`
 *    (unique per request, parsed back by ajuanDari()).
 *
 * Approval writes the punch like the staff flow (a VALID row, audit kept) and,
 * for HADIR, sets dw_ajuan.hadir = HADIR with hadir_oleh = the HRD's name, so it
 * counts as MANUAL: the no-show job never touches it and pay follows the
 * existing rule. A week already marked LUNAS is never changed.
 */
final class HrisDwKoreksiService
{
    public const KUNCI = 'dwk:';

    public function __construct(
        private readonly DwService $dw,
        private readonly HrisDwKehadiranService $kehadiran,
        private readonly HrisUpahHarianService $upah,
        private readonly HrisLingkup $lingkup,
        private readonly HrisSettingsService $settings,
        private readonly HrisAuditService $audit,
        private readonly HrisIzinAbsen $izin,
    ) {}

    private static function s(mixed $v): string
    {
        return is_array($v) || is_object($v) ? '' : trim((string) $v);
    }

    private static function tglDari(mixed $t): string
    {
        return $t instanceof \DateTimeInterface ? $t->format('Y-m-d') : substr((string) $t, 0, 10);
    }

    /** The assignment id packed in the idempotency key of a DW row. */
    public static function ajuanDari(HrisKoreksiAbsen $r): string
    {
        $p = explode(':', (string) $r->idempotency_key);

        return count($p) >= 3 && $p[0].':' === self::KUNCI ? $p[1] : '';
    }

    public static function jenisDari(HrisKoreksiAbsen $r): string
    {
        return $r->arah === 'MASUK' ? 'HADIR' : 'PULANG';
    }

    /** How many days back a correction may be filed (the staff setting koreksiMaksHari, default 7). */
    public function maksMundurHari(): int
    {
        return max(1, (int) $this->settings->get('koreksiMaksHari', 7));
    }

    /** Oldest work date a correction may still be filed for, given today. */
    public function batasTanggal(string $hariIni): string
    {
        return gmdate('Y-m-d', strtotime($hariIni.' UTC') - $this->maksMundurHari() * 86400);
    }

    /**
     * Which jenis the rules allow for one assignment, ignoring the open-request
     * and week-paid checks (callers add those).
     *
     * @param  array<string,mixed>  $a  DwService::bentukAjuan shape
     * @param  array{masuk:?string,pulang:?string,lupa_pulang:bool}|null  $absen
     * @return array<int,string>
     */
    public static function jenisBoleh(array $a, ?array $absen): array
    {
        $out = [];
        $hadir = strtoupper(self::s($a['hadir'] ?? ''));
        if ($hadir === '' || $hadir === 'ALFA') {
            $out[] = 'HADIR';
        }
        if ($absen !== null && $absen['masuk'] !== null) {
            $out[] = 'PULANG';
        }

        return $out;
    }

    // ------------------------------------------------------------------ DW side

    /**
     * @param  array{ajuan_id?:mixed,jenis?:mixed,jam_masuk?:mixed,jam_pulang?:mixed,alasan?:mixed}  $in
     * @return array<string,mixed>
     */
    public function ajukan(string $principalId, string $nama, array $in): array
    {
        $dwId = HrisDwAkun::dwIdDari($principalId);
        if ($dwId === null) {
            throw new HrisError('bukan_dw', 'Akun ini bukan akun pekerja harian.', 403);
        }
        $jenis = strtoupper(self::s($in['jenis'] ?? ''));
        if ($jenis !== 'HADIR' && $jenis !== 'PULANG') {
            throw new HrisError('validation_failed', 'Jenis koreksi harus HADIR atau PULANG.', 422);
        }
        $jam = self::s($in[$jenis === 'HADIR' ? 'jam_masuk' : 'jam_pulang'] ?? '');
        if (PunchRules::jamKeMenit($jam) < 0) {
            throw new HrisError('validation_failed', ($jenis === 'HADIR' ? 'Jam masuk' : 'Jam pulang').' butuh format HH:MM, contoh 08:05.', 422);
        }
        $alasan = mb_substr(self::s($in['alasan'] ?? ''), 0, 500);
        if ($alasan === '') {
            throw new HrisError('validation_failed', 'Alasan koreksi wajib diisi.', 422);
        }
        $bytes = KoreksiFoto::baca($in['foto'] ?? null);
        $ajuanId = self::s($in['ajuan_id'] ?? '');
        $raw = $ajuanId === '' ? null : $this->dw->ajuanById($ajuanId);
        // Somebody else's shift answers the same 404 as a missing one.
        if (! $raw || (string) $raw['dw_id'] !== $dwId || (string) $raw['status'] !== 'DISETUJUI') {
            throw new HrisError('not_found', 'Shift tidak ditemukan.', 404);
        }
        $a = $this->dw->bentukAjuan($raw);
        $tgl = (string) $a['tgl'];
        $hari = PunchRules::tglWib(PunchRules::ms());
        if ($tgl > $hari) {
            throw new HrisError('tanggal_masa_depan', 'Koreksi hanya untuk shift yang sudah lewat atau hari ini.', 422);
        }
        if ($tgl < $this->batasTanggal($hari)) {
            throw new HrisError('terlalu_lama', 'Koreksi maksimal '.$this->maksMundurHari().' hari ke belakang. Hubungi HRD untuk shift yang lebih lama.', 422,
                ['maks_hari' => $this->maksMundurHari()]);
        }
        $this->pastikanMingguBelumLunas($dwId, $tgl);
        $absen = $this->absenAjuan($dwId, $tgl, $ajuanId);
        if (! in_array($jenis, self::jenisBoleh($a, $absen), true)) {
            throw new HrisError($jenis === 'HADIR' ? 'tidak_perlu_koreksi' : 'belum_masuk', $jenis === 'HADIR'
                ? 'Kehadiran shift ini sudah tercatat. Koreksi hanya untuk shift yang tercatat Tidak hadir atau belum dikonfirmasi.'
                : 'Shift ini belum ada absen masuk, jadi belum ada pulang yang bisa dikoreksi. Ajukan koreksi Hadir.', 422);
        }
        $blok = (int) (($this->kehadiran->jadwal($dwId, $tgl, null, $ajuanId) ?: [])['urutan'] ?? 1);

        $row = HrisKoreksiAbsen::query()->getConnection()->transaction(function () use (
            $principalId, $nama, $ajuanId, $tgl, $jenis, $jam, $alasan, $blok, $bytes) {
            $aktif = HrisKoreksiAbsen::query()->where('user_id', $principalId)
                ->where('idempotency_key', 'like', self::KUNCI.$ajuanId.':%')
                ->where('status', HrisKoreksiAbsen::MENUNGGU)->lockForUpdate()->first();
            if ($aktif) {
                throw new HrisError('koreksi_sudah_ada', 'Shift ini sudah punya koreksi yang menunggu. Batalkan dulu sebelum mengajukan lagi.', 409,
                    ['id' => $aktif->id]);
            }

            $baru = HrisKoreksiAbsen::query()->create([
                'user_id' => $principalId, 'user_ulid' => null, 'tanggal_kerja' => $tgl,
                'arah' => $jenis === 'HADIR' ? 'MASUK' : 'PULANG', 'blok' => max(1, $blok), 'jam' => $jam,
                'alasan' => $alasan, 'status' => HrisKoreksiAbsen::MENUNGGU,
                'diajukan_oleh' => mb_substr($nama, 0, 120), 'diajukan_at' => PunchRules::ms(),
                'idempotency_key' => self::KUNCI.$ajuanId.':'.base_convert((string) PunchRules::ms(), 10, 36),
            ]);
            KoreksiFoto::simpan((string) $baru->id, $bytes);

            return $baru;
        });
        $this->audit->record($nama, 'dw_koreksi_diajukan', 'hris_koreksi_absen', $row->id,
            ['ajuan_id' => $ajuanId, 'jenis' => $jenis, 'tanggal' => $tgl, 'jam' => $jam]);

        return $this->bentukSaya($row);
    }

    /** @return array<int,array<string,mixed>> the DW's own requests, newest first */
    public function saya(string $principalId): array
    {
        if (HrisDwAkun::dwIdDari($principalId) === null) {
            throw new HrisError('bukan_dw', 'Akun ini bukan akun pekerja harian.', 403);
        }

        return HrisKoreksiAbsen::query()->where('user_id', $principalId)
            ->orderByDesc('created_at')->orderByDesc('id')->limit(100)->get()
            ->map(fn (HrisKoreksiAbsen $r) => $this->bentukSaya($r))->all();
    }

    /** @return array<string,mixed> */
    public function batal(string $principalId, string $nama, string $id): array
    {
        if (HrisDwAkun::dwIdDari($principalId) === null) {
            throw new HrisError('bukan_dw', 'Akun ini bukan akun pekerja harian.', 403);
        }
        $row = HrisKoreksiAbsen::query()->getConnection()->transaction(function () use ($principalId, $nama, $id) {
            $r = HrisKoreksiAbsen::query()->where('user_id', $principalId)->lockForUpdate()->find(self::s($id))
                ?? throw new HrisError('not_found', 'Koreksi tidak ada.', 404);
            if ($r->status !== HrisKoreksiAbsen::MENUNGGU) {
                throw new HrisError('sudah_final', 'Koreksi ini sudah diputus dan tidak bisa dibatalkan.', 422);
            }
            $r->fill(['status' => HrisKoreksiAbsen::DIBATALKAN, 'diputus_oleh_id' => $principalId,
                'diputus_oleh' => mb_substr($nama, 0, 120), 'diputus_at' => PunchRules::ms()])->save();

            return $r;
        });
        $this->audit->record($nama, 'dw_koreksi_dibatalkan', 'hris_koreksi_absen', $row->id, ['ajuan_id' => self::ajuanDari($row)]);

        return $this->bentukSaya($row->fresh());
    }

    /** @return array<string,mixed> */
    private function bentukSaya(HrisKoreksiAbsen $r): array
    {
        return ['id' => (string) $r->id, 'ada_foto' => KoreksiFoto::ada((string) $r->id), 'ajuan_id' => self::ajuanDari($r), 'tgl' => self::tglDari($r->tanggal_kerja),
            'jenis' => self::jenisDari($r),
            'jam_masuk' => $r->arah === 'MASUK' ? (string) $r->jam : null,
            'jam_pulang' => $r->arah === 'PULANG' ? (string) $r->jam : null,
            'alasan' => (string) $r->alasan, 'status' => (string) $r->status,
            'catatan_hrd' => $r->catatan === null ? null : (string) $r->catatan,
            'dibuat' => (int) $r->diajukan_at];
    }

    // ----------------------------------------------------------------- HRD side

    /** HRD gate: the DW module's HRD rule, or HRIS HR. Heads never decide DW corrections. */
    public function assertBoleh(array $me, string $apa): void
    {
        if ($this->lingkup->isHr($me) || $this->dw->isHrd($me) || $this->izin->punya($me['id'] ?? '')) {
            return;
        }
        throw new HrisError('forbidden', $apa.' hanya bisa dilakukan HRD.', 403);
    }

    public function hitungMenunggu(array $me): int
    {
        $this->assertBoleh($me, 'Melihat koreksi absen pekerja harian');

        return (int) HrisKoreksiAbsen::query()->where('user_id', 'like', HrisDwAkun::PREFIX.'%')
            ->where('status', HrisKoreksiAbsen::MENUNGGU)->count();
    }

    /**
     * @return array<int,array<string,mixed>> MENUNGGU oldest first; SEMUA (last 62 days) newest first
     */
    public function daftar(array $me, string $status = 'MENUNGGU'): array
    {
        $this->assertBoleh($me, 'Melihat koreksi absen pekerja harian');
        $status = strtoupper(self::s($status)) ?: 'MENUNGGU';
        if (! in_array($status, ['MENUNGGU', 'SEMUA'], true)) {
            throw new HrisError('validation_failed', 'Status harus MENUNGGU atau SEMUA.', 422);
        }
        $q = HrisKoreksiAbsen::query()->where('user_id', 'like', HrisDwAkun::PREFIX.'%');
        if ($status === 'MENUNGGU') {
            $q->where('status', HrisKoreksiAbsen::MENUNGGU)->orderBy('tanggal_kerja')->orderBy('created_at');
        } else {
            $q->where('tanggal_kerja', '>=', gmdate('Y-m-d', strtotime(PunchRules::tglWib(PunchRules::ms()).' UTC') - 62 * 86400))
                ->orderByDesc('tanggal_kerja')->orderByDesc('created_at');
        }
        $rows = $q->limit(500)->get();
        if ($rows->isEmpty()) {
            return [];
        }
        $dwIds = $rows->map(fn (HrisKoreksiAbsen $r) => (string) HrisDwAkun::dwIdDari((string) $r->user_id))->unique()->values()->all();
        $pekerja = $this->dw->pekerjaByIds($dwIds);
        // ONE assignment read for the whole span, then ONE punch read (perkaya).
        $tgls = $rows->map(fn (HrisKoreksiAbsen $r) => self::tglDari($r->tanggal_kerja))->all();
        $ajuan = [];
        foreach ($this->kehadiran->perkaya($this->dw->listAssignments(
            ['status' => ['DISETUJUI'], 'dari' => min($tgls), 'sampai' => max($tgls)])) as $a) {
            $ajuan[(string) $a['id']] = $a;
        }
        $out = [];
        foreach ($rows as $r) {
            $dwId = (string) HrisDwAkun::dwIdDari((string) $r->user_id);
            $a = $ajuan[self::ajuanDari($r)] ?? null;
            $out[] = $this->bentukHrd($r, $dwId, $pekerja[$dwId] ?? [], $a);
        }

        return $out;
    }

    /**
     * @param  array{keputusan?:mixed,catatan?:mixed}  $in
     * @return array<string,mixed>
     */
    public function putus(array $me, string $id, array $in): array
    {
        $this->assertBoleh($me, 'Memutus koreksi absen pekerja harian');
        $by = self::s($me['name'] ?? '');
        $uid = self::s($me['id'] ?? '');
        $keputusan = strtoupper(self::s($in['keputusan'] ?? ''));
        if ($keputusan !== 'SETUJU' && $keputusan !== 'TOLAK') {
            throw new HrisError('validation_failed', 'Keputusan harus SETUJU atau TOLAK.', 422);
        }
        $catatan = mb_substr(self::s($in['catatan'] ?? ''), 0, 500);
        if ($keputusan === 'TOLAK' && $catatan === '') {
            throw new HrisError('validation_failed', 'Penolakan wajib disertai catatan untuk pekerja.', 422);
        }
        $status = $keputusan === 'SETUJU' ? HrisKoreksiAbsen::DISETUJUI : HrisKoreksiAbsen::DITOLAK;

        $rincian = [];
        $row = HrisKoreksiAbsen::query()->getConnection()->transaction(function () use ($id, $uid, $by, $status, $catatan, &$rincian) {
            $r = HrisKoreksiAbsen::query()->where('user_id', 'like', HrisDwAkun::PREFIX.'%')->lockForUpdate()->find(self::s($id))
                ?? throw new HrisError('not_found', 'Koreksi tidak ada.', 404);
            if ($r->status !== HrisKoreksiAbsen::MENUNGGU) {
                if ($r->status === $status) {
                    return $r;
                }
                throw new HrisError('already_decided', 'Koreksi ini sudah diputus.', 409);
            }
            if ($status === HrisKoreksiAbsen::DISETUJUI) {
                $rincian = $this->terapkan($r, $by);
            }
            $r->fill(['status' => $status, 'diputus_oleh_id' => $uid, 'diputus_oleh' => mb_substr($by, 0, 120),
                'diputus_at' => PunchRules::ms(), 'catatan' => $catatan === '' ? null : $catatan])->save();
            // Last on purpose: a failure here rolls the punch and the verdict back with it.
            if ($status === HrisKoreksiAbsen::DISETUJUI && $r->arah === 'MASUK') {
                $this->dw->saveHadir(self::ajuanDari($r), 'HADIR', 'Koreksi: masuk '.$r->jam, $by);
            }

            return $r;
        });
        $this->audit->record($by, $status === HrisKoreksiAbsen::DISETUJUI ? 'dw_koreksi_disetujui' : 'dw_koreksi_ditolak',
            'hris_koreksi_absen', $row->id, ['ajuan_id' => self::ajuanDari($row), 'jenis' => self::jenisDari($row),
                'tanggal' => self::tglDari($row->tanggal_kerja), 'jam' => (string) $row->jam] + $rincian);

        $dwId = (string) HrisDwAkun::dwIdDari((string) $row->user_id);
        $a = null;
        foreach ($this->kehadiran->perkaya($this->dw->listAssignments(
            ['dwId' => $dwId, 'status' => ['DISETUJUI'], 'dari' => self::tglDari($row->tanggal_kerja), 'sampai' => self::tglDari($row->tanggal_kerja)])) as $x) {
            $a = (string) $x['id'] === self::ajuanDari($row) ? $x : $a;
        }

        return $this->bentukHrd($row->fresh(), $dwId, $this->dw->pekerjaById($dwId) ?? [], $a);
    }

    /**
     * Write the punch of an approved correction. Runs inside the verdict
     * transaction; the HADIR attendance itself is written by the caller.
     *
     * @return array<string,mixed> audit details
     */
    private function terapkan(HrisKoreksiAbsen $r, string $by): array
    {
        $dwId = (string) HrisDwAkun::dwIdDari((string) $r->user_id);
        $ajuanId = self::ajuanDari($r);
        $tgl = self::tglDari($r->tanggal_kerja);
        $raw = $ajuanId === '' ? null : $this->dw->ajuanById($ajuanId);
        if (! $raw || (string) $raw['dw_id'] !== $dwId || (string) $raw['status'] !== 'DISETUJUI') {
            throw new HrisError('shift_tidak_aktif', 'Shift ini sudah tidak berlaku. Tolak koreksi ini.', 422);
        }
        $a = $this->dw->bentukAjuan($raw);
        $this->pastikanMingguBelumLunas($dwId, $tgl);

        $k = HrisKetukan::query()->where('user_id', $r->user_id)->where('tanggal_kerja', $tgl)
            ->whereIn('arah', ['MASUK', 'PULANG'])->lockForUpdate()->get();
        $punya = fn (string $arah) => $k->first(fn (HrisKetukan $x) => $x->arah === $arah && (int) $x->blok === (int) $r->blok);
        $masuk = $k->first(fn (HrisKetukan $x) => $x->arah === 'MASUK' && $x->status !== 'DITOLAK'
            && self::s((is_array($x->info) ? $x->info : [])['ajuan_id'] ?? '') === $ajuanId);

        if ($r->arah === 'MASUK') {
            if (! in_array(strtoupper(self::s($a['hadir'] ?? '')), ['', 'ALFA'], true)) {
                throw new HrisError('tidak_perlu_koreksi', 'Kehadiran shift ini sudah tercatat HADIR atau TELAT. Tolak koreksi ini.', 422);
            }
            $waktu = $this->waktu($tgl, (string) $r->jam);
            $baris = $punya('MASUK');
            $sebelum = $baris === null ? null : PunchRules::jamWib((int) $baris->waktu);
            $info = ['telat_menit' => 0] + ($baris !== null && is_array($baris->info) ? $baris->info : []);
            $info['ajuan_id'] = $ajuanId;
            $info['koreksi'] = true;
            $info['telat_menit'] = 0;
            $info['dadakan'] = $info['dadakan'] ?? false;
            $this->tulis($baris, $r, 'MASUK', $a, $waktu, $info, $by);

            return ['punch' => 'MASUK', 'jam' => (string) $r->jam, 'sebelum' => $sebelum];
        }

        if ($masuk === null) {
            throw new HrisError('belum_masuk', 'Shift ini belum ada absen masuk. Tolak koreksi ini.', 422);
        }
        $waktu = $this->waktu($tgl, (string) $r->jam);
        if ($waktu <= (int) $masuk->waktu) {
            $waktu += 86400000; // clock-out after midnight
        }
        $baris = $punya('PULANG');
        $sebelum = $baris === null ? null : PunchRules::jamWib((int) $baris->waktu);
        $info = $baris !== null && is_array($baris->info) ? $baris->info : [];
        $info['ajuan_id'] = $ajuanId;
        $info['koreksi'] = true;
        $this->tulis($baris, $r, 'PULANG', $a, $waktu, $info, $by);
        // The forgotten-clock-out flag lives on the MASUK punch.
        $mi = is_array($masuk->info) ? $masuk->info : [];
        if (array_key_exists('lupa_pulang', $mi)) {
            unset($mi['lupa_pulang']);
            $masuk->info = $mi === [] ? null : $mi;
            $masuk->save();
        }

        return ['punch' => 'PULANG', 'jam' => (string) $r->jam, 'sebelum' => $sebelum];
    }

    private function waktu(string $tgl, string $jam): int
    {
        try {
            return (int) CarbonImmutable::createFromFormat('Y-m-d H:i', $tgl.' '.$jam, 'Asia/Jakarta')->getTimestampMs();
        } catch (\Throwable) {
            throw new HrisError('validation_failed', 'Jam koreksi tidak valid.', 422);
        }
    }

    /**
     * Create the punch, or replace the one holding the same user/date/direction/block
     * (the table is unique on it), as a VALID punch decided by HRD.
     *
     * @param  array<string,mixed>  $a
     * @param  array<string,mixed>  $info
     */
    private function tulis(?HrisKetukan $baris, HrisKoreksiAbsen $r, string $arah, array $a, int $waktu, array $info, string $by): void
    {
        $lintas = PunchRules::jamKeMenit($a['s']) <= PunchRules::jamKeMenit($a['m']);
        $nilai = [
            'waktu' => $waktu, 'shift_kode' => mb_substr((string) $a['posisi'], 0, 32),
            'shift_mulai' => (string) $a['m'], 'shift_selesai' => (string) $a['s'], 'lintas_hari' => $lintas,
            'shift_sumber' => 'DW', 'dalam_shift' => true, 'info' => $info, 'status' => 'VALID',
            'alasan_kru' => mb_substr((string) $r->alasan, 0, 255),
            'diputus_oleh' => mb_substr($by, 0, 120), 'diputus_at' => PunchRules::ms(),
            'nota' => mb_substr('Koreksi: '.($arah === 'MASUK' ? 'masuk ' : 'pulang ').$r->jam, 0, 255),
        ];
        if ($baris !== null) {
            $baris->fill($nilai)->save();

            return;
        }
        HrisKetukan::query()->create($nilai + [
            'user_id' => $r->user_id, 'user_ulid' => null, 'tanggal_kerja' => self::tglDari($r->tanggal_kerja),
            'arah' => $arah, 'blok' => max(1, (int) $r->blok), 'lat' => 0, 'lng' => 0, 'akurasi_m' => 0]);
    }

    // ---------------------------------------------------------------- helpers

    /** 422 `minggu_lunas` when the week of $tgl was marked transferred for this DW's account. */
    public function pastikanMingguBelumLunas(string $dwId, string $tgl): void
    {
        $senin = HrisUpahHarianService::seninDari($tgl);
        if (($this->upah->statusLunas($dwId, [$senin])[$senin] ?? null) !== null) {
            throw new HrisError('minggu_lunas', 'Upah minggu itu sudah ditransfer, jadi absennya tidak bisa dikoreksi lagi. Hubungi HRD.', 422);
        }
    }

    /** @return array{masuk:?string,pulang:?string,lupa_pulang:bool}|null */
    private function absenAjuan(string $dwId, string $tgl, string $ajuanId): ?array
    {
        $peta = $this->kehadiran->petaKetukan([HrisDwAkun::principalId($dwId)], $tgl, $tgl)['ajuan'][$ajuanId] ?? [];
        $masuk = $peta['MASUK'] ?? null;
        $pulang = $peta['PULANG'] ?? null;
        if ($masuk === null && $pulang === null) {
            return null;
        }

        return ['masuk' => $masuk ? PunchRules::jamWib((int) $masuk->waktu) : null,
            'pulang' => $pulang ? PunchRules::jamWib((int) $pulang->waktu) : null, 'lupa_pulang' => false];
    }

    /**
     * @param  array<string,mixed>  $p  raw dw_pekerja row
     * @param  array<string,mixed>|null  $a  a perkaya()'d assignment
     * @return array<string,mixed>
     */
    private function bentukHrd(HrisKoreksiAbsen $r, string $dwId, array $p, ?array $a): array
    {
        return ['id' => (string) $r->id, 'ada_foto' => KoreksiFoto::ada((string) $r->id), 'dw_id' => $dwId, 'nama' => self::s($p['nama'] ?? '') ?: $dwId,
            'hp' => self::s($p['no_hp'] ?? ''),
            'ajuan_id' => self::ajuanDari($r), 'tgl' => self::tglDari($r->tanggal_kerja),
            'ajuan' => $a === null ? null : ['mulai' => (string) $a['m'], 'selesai' => (string) $a['s'],
                'divisi' => (string) $a['divisi'], 'posisi' => (string) $a['posisi'],
                'hadir' => (string) ($a['hadir'] ?? ''), 'hadir_nota' => (string) ($a['hadirNota'] ?? ''),
                'hadir_sumber' => (string) ($a['hadir_sumber'] ?? ''),
                'absen' => isset($a['absen']) ? ['masuk' => $a['absen']['masuk'], 'pulang' => $a['absen']['pulang'],
                    'lupa_pulang' => $a['absen']['lupa_pulang']] : null],
            'jenis' => self::jenisDari($r),
            'jam_masuk' => $r->arah === 'MASUK' ? (string) $r->jam : null,
            'jam_pulang' => $r->arah === 'PULANG' ? (string) $r->jam : null,
            'alasan' => (string) $r->alasan, 'status' => (string) $r->status,
            'catatan_hrd' => $r->catatan === null ? null : (string) $r->catatan,
            'diputus_oleh' => $r->diputus_oleh, 'dibuat' => (int) $r->diajukan_at];
    }
}
