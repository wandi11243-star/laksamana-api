<?php

declare(strict_types=1);

namespace App\Modules\Hris\Services;

use App\Auth\AccountRepository;
use App\Auth\OfficeAccess;
use App\Modules\Hris\Models\HrisKaryawan;
use App\Modules\Hris\Models\HrisKetukan;
use App\Modules\Hris\Models\HrisKoreksiAbsen;
use App\Modules\Jadwal\Services\JadwalService;
use App\Support\Teks;
use Illuminate\Support\Carbon;

/**
 * Attendance corrections for a past work date: the crew files a missing
 * MASUK or PULANG with the clock time and reason, the division head
 * decides directly (HR fallback when no head can), and approval writes
 * the punch row. Nothing lands in hris_ketukan while MENUNGGU.
 *
 * One transaction writes the punch and finalizes the request, so no
 * durable APPLYING state is needed (unlike the roster CAS in
 * HrisUbahShiftService, which spans the core and Jadwal connections).
 */
final class HrisKoreksiAbsenService
{
    public function __construct(
        private readonly OfficeAccess $access,
        private readonly AccountRepository $users,
        private readonly JadwalService $jadwal,
        private readonly HrisShiftService $shift,
        private readonly HrisDivisiService $divisi,
        private readonly HrisAuditService $audit,
        private readonly HrisSettingsService $settings,
        private readonly HrisPeriodeKunci $periode,
        private readonly HrisAttendanceService $attendance,
        private readonly HrisIzinAbsen $izin,
    ) {}

    use HrisRequestGuard;

    /** Corrections only look back this many days (setting koreksiMaksHari). */
    private function maksMundurHari(): int
    {
        return max(1, (int) $this->settings->get('koreksiMaksHari', 7));
    }

    private static function hariIni(): string
    {
        return PunchRules::tglWib(PunchRules::ms());
    }

    // ---------------------------------------------------------------- submit

    /**
     * @param  array{tanggal_kerja?:mixed,arah?:mixed,blok?:mixed,jam?:mixed,alasan?:mixed,idempotency_key?:mixed}  $in
     */
    public function ajukan(array $me, array $in): array
    {
        $uid = Teks::s($me['id'] ?? '');
        $nama = Teks::s($me['name'] ?? '');
        [$u, $k] = $this->karyawanAktif($uid);
        $tgl = PunchRules::tglValid(Teks::s($in['tanggal_kerja'] ?? ''));
        if ($tgl === '') {
            throw new HrisError('validation_failed', 'Tanggal kerja butuh format YYYY-MM-DD.', 422);
        }
        $arah = strtoupper(Teks::s($in['arah'] ?? ''));
        if ($arah !== 'MASUK' && $arah !== 'PULANG') {
            throw new HrisError('validation_failed', 'Arah harus MASUK (clock-in) atau PULANG (clock-out).', 422);
        }
        $blok = filter_var($in['blok'] ?? 1, FILTER_VALIDATE_INT);
        if ($blok === false || $blok < 1) {
            throw new HrisError('validation_failed', 'Blok harus bilangan bulat minimal 1.', 422);
        }
        $jam = Teks::s($in['jam'] ?? '');
        if (PunchRules::jamKeMenit($jam) < 0) {
            throw new HrisError('validation_failed', 'Jam butuh format HH:MM, contoh 08:05.', 422);
        }
        $alasan = mb_substr(Teks::s($in['alasan'] ?? ''), 0, 500);
        if ($alasan === '') {
            throw new HrisError('validation_failed', 'Alasan koreksi absen wajib diisi.', 422);
        }
        $kunci = Teks::s($in['idempotency_key'] ?? '');
        if ($kunci === '' || strlen($kunci) > 64) {
            throw new HrisError('validation_failed', 'idempotency_key wajib (maks 64 karakter).', 422);
        }
        $this->assertTanggalBisaDiajukan($tgl);
        $foto = $in['foto'] ?? null;
        $shift = $this->attendance->shiftFor($uid, $tgl);
        $jumlahBlok = max(1, count(is_array($shift) ? ($shift['blok'] ?? []) : []));
        if ($blok > $jumlahBlok) {
            throw new HrisError('validation_failed', 'Blok melebihi jumlah blok shift pada tanggal kerja.', 422,
                ['jumlah_blok' => $jumlahBlok]);
        }
        // A decided punch for that date+direction already settles it: only
        // HR can touch recorded punches, through the queue decision.
        $ada = HrisKetukan::query()->where('user_id', $uid)->where('tanggal_kerja', $tgl)
            ->where('arah', $arah)->where('blok', $blok)->where('status', '!=', 'DITOLAK')->first();
        if ($ada) {
            throw new HrisError('sudah_ada_ketukan',
                'Tanggal itu sudah ada ketukan '.$arah.'. Hubungi HR untuk perubahan setelah absen tercatat.', 422);
        }

        $dibuat = true;
        $row = HrisKoreksiAbsen::query()->getConnection()->transaction(function () use (
            $uid, $nama, $tgl, $arah, $blok, $jam, $alasan, $kunci, $foto, &$dibuat) {
            $sama = HrisKoreksiAbsen::query()->where('user_id', $uid)
                ->where('idempotency_key', $kunci)->lockForUpdate()->first();
            if ($sama) {
                if ($sama->status !== HrisKoreksiAbsen::MENUNGGU
                    || (string) $sama->tanggal_kerja->format('Y-m-d') !== $tgl
                    || (string) $sama->arah !== $arah || (int) $sama->blok !== $blok) {
                    throw new HrisError('idempotency_bentrok',
                        'Kunci ini sudah dipakai pengajuan lain. Pakai kunci baru.', 409);
                }
                $dibuat = false;

                return $sama;
            }
            $aktif = HrisKoreksiAbsen::query()->where('user_id', $uid)
                ->where('tanggal_kerja', $tgl)->where('arah', $arah)->where('blok', $blok)
                ->where('status', HrisKoreksiAbsen::MENUNGGU)
                ->lockForUpdate()->first();
            if ($aktif) {
                throw new HrisError('sudah_menunggu',
                    'Tanggal dan arah ini sudah ada pengajuan koreksi yang menunggu. Batalkan dulu sebelum mengajukan lagi.', 409,
                    ['id' => $aktif->id]);
            }

            // Read here so a retry of an already saved request needs no photo.
            $bytes = KoreksiFoto::baca($foto);
            $baru = HrisKoreksiAbsen::query()->create([
                'user_id' => $uid, 'user_ulid' => $this->users->userUlid($uid),
                'tanggal_kerja' => $tgl, 'arah' => $arah, 'blok' => $blok, 'jam' => $jam,
                'alasan' => $alasan, 'status' => HrisKoreksiAbsen::MENUNGGU,
                'diajukan_oleh' => mb_substr($nama, 0, 120), 'diajukan_at' => PunchRules::ms(),
                'idempotency_key' => $kunci,
            ]);
            KoreksiFoto::simpan((string) $baru->id, $bytes);

            return $baru;
        });
        $this->audit->record($nama, 'koreksi_absen_diajukan', 'hris_koreksi_absen', $row->id,
            ['status' => HrisKoreksiAbsen::MENUNGGU, 'tanggal' => $tgl, 'arah' => $arah, 'jam' => $jam]);

        return $this->detail($row) + ['dibuat' => $dibuat];
    }

    /** Submit-time gate: past dates only, inside the correction window. */
    private function assertTanggalBisaDiajukan(string $tgl): void
    {
        if ($tgl > self::hariIni()) {
            throw new HrisError('tanggal_masa_depan',
                'Koreksi hanya untuk tanggal yang sudah lewat, bukan tanggal depan.', 422);
        }
        $maks = $this->maksMundurHari();
        $batas = date('Y-m-d', strtotime(self::hariIni().' -'.$maks.' days'));
        if ($tgl < $batas) {
            throw new HrisError('terlalu_lama',
                'Koreksi maksimal '.$maks.' hari ke belakang. Hubungi HR untuk tanggal yang lebih lama.', 422,
                ['maks_hari' => $maks]);
        }
        $this->periode->pastikanTerbuka($tgl);
    }

    // ------------------------------------------------------------------ read

    /**
     * @return array{data:array<int,array<string,mixed>>,meta:array{total:int,page:int,per_page:int}}
     */
    public function riwayatSaya(array $me, ?string $status, int $page, int $perPage): array
    {
        $uid = Teks::s($me['id'] ?? '');
        $this->karyawanAktif($uid);
        $q = HrisKoreksiAbsen::query()->where('user_id', $uid)->orderByDesc('tanggal_kerja')->orderByDesc('created_at');
        $status = strtoupper(Teks::s($status ?? ''));
        if ($status !== '') {
            $this->assertStatus($status);
            $q->where('status', $status);
        }
        $total = (clone $q)->count();
        $rows = $q->skip(max(0, ($page - 1) * $perPage))->take($perPage)->get();
        $out = [];
        foreach ($rows as $r) {
            $out[] = $this->detail($r);
        }

        return ['data' => $out, 'meta' => ['total' => $total, 'page' => $page, 'per_page' => $perPage]];
    }

    public function detailSaya(array $me, string $id): array
    {
        $uid = Teks::s($me['id'] ?? '');
        $this->karyawanAktif($uid);
        $row = HrisKoreksiAbsen::query()->find(Teks::s($id))
            ?? throw new HrisError('not_found', 'Pengajuan tidak ada.', 404);
        if ($row->user_id !== $uid) {
            throw new HrisError('not_found', 'Pengajuan tidak ada.', 404);
        }

        return $this->detail($row);
    }

    public function batal(array $me, string $id, array $in): array
    {
        $uid = Teks::s($me['id'] ?? '');
        $nama = Teks::s($me['name'] ?? '');
        $this->karyawanAktif($uid);
        $row = HrisKoreksiAbsen::query()->getConnection()->transaction(function () use ($uid, $nama, $id, $in) {
            $r = HrisKoreksiAbsen::query()->where('user_id', $uid)
                ->lockForUpdate()->find(Teks::s($id))
                ?? throw new HrisError('not_found', 'Pengajuan tidak ada.', 404);
            HrisDivisiService::assertVersion($r->version, $in);
            if ($r->status !== HrisKoreksiAbsen::MENUNGGU) {
                throw new HrisError('sudah_final', 'Pengajuan ini sudah final dan tidak bisa dibatalkan.', 422);
            }
            $r->fill(['status' => HrisKoreksiAbsen::DIBATALKAN,
                'diputus_oleh_id' => $uid, 'diputus_oleh' => mb_substr($nama, 0, 120),
                'diputus_at' => PunchRules::ms()])->save();

            return $r;
        });
        $this->audit->record($nama, 'koreksi_absen_dibatalkan', 'hris_koreksi_absen', $row->id,
            ['status' => HrisKoreksiAbsen::DIBATALKAN]);

        return $this->detail($row->fresh());
    }

    /** Head queue: MENUNGGU rows this caller may decide (head scope, never self). */
    public function antreanKepala(array $me): array
    {
        return $this->antreanKepalaInti(Teks::s($me['id'] ?? ''), HrisKoreksiAbsen::class,
            [HrisKoreksiAbsen::MENUNGGU], null);
    }

    /**
     * @return array{data:array<int,array<string,mixed>>,meta:array{total:int,page:int,per_page:int},menunggu_hr:array<int,array<string,mixed>>}
     */
    public function daftarKelola(array $me, ?string $status, int $page, int $perPage): array
    {
        $this->assertApprover($me);
        $q = HrisKoreksiAbsen::query()->staf()->orderByDesc('tanggal_kerja')->orderByDesc('created_at');
        $status = strtoupper(Teks::s($status ?? ''));
        if ($status !== '') {
            $this->assertStatus($status);
            $q->where('status', $status);
        }
        $total = (clone $q)->count();
        $rows = $q->skip(max(0, ($page - 1) * $perPage))->take($perPage)->get();
        $semua = HrisKoreksiAbsen::query()->staf()->where('status', HrisKoreksiAbsen::MENUNGGU)->get();
        $nama = $this->users->namesByIds(
            $rows->pluck('user_id')->merge($semua->pluck('user_id'))->unique()->all());
        $out = [];
        foreach ($rows as $r) {
            $k = HrisKaryawan::query()->with('divisi')->where('user_id', $r->user_id)->first();
            $out[] = $this->ringkas($r, (string) ($nama[$r->user_id] ?? $r->user_id),
                $k?->divisi ? ['kode' => $k->divisi->kode, 'nama' => $k->divisi->nama] : null);
        }
        $tunggu = [];
        foreach ($semua as $r) {
            if (! $this->butuhHr($r)) {
                continue;
            }
            $k = HrisKaryawan::query()->with('divisi')->where('user_id', $r->user_id)->first();
            $tunggu[] = $this->ringkas($r, (string) ($nama[$r->user_id] ?? $r->user_id),
                $k?->divisi ? ['kode' => $k->divisi->kode, 'nama' => $k->divisi->nama] : null);
        }

        return ['data' => $out, 'meta' => ['total' => $total, 'page' => $page, 'per_page' => $perPage],
            'menunggu_hr' => $tunggu];
    }

    /**
     * Size of daftarKelola()['menunggu_hr']: MENUNGGU rows no head can
     * decide. Same gate and same butuhHr() rule, without building the rows.
     */
    public function hitungMenungguHr(array $me): int
    {
        $this->assertApprover($me);
        $n = 0;
        foreach (HrisKoreksiAbsen::query()->staf()->where('status', HrisKoreksiAbsen::MENUNGGU)->get(['id', 'user_id']) as $r) {
            if ($this->butuhHr($r)) {
                $n++;
            }
        }

        return $n;
    }

    public function detailKelola(array $me, string $id): array
    {
        $this->assertApprover($me);
        $row = HrisKoreksiAbsen::query()->staf()->find(Teks::s($id))
            ?? throw new HrisError('not_found', 'Pengajuan tidak ada.', 404);

        return $this->detail($row);
    }

    /** Decision detail is visible to the current head or the HR fallback. */
    public function detailPemutus(array $me, string $id): array
    {
        $uid = Teks::s($me['id'] ?? '');
        $row = HrisKoreksiAbsen::query()->staf()->find(Teks::s($id))
            ?? throw new HrisError('not_found', 'Pengajuan tidak ada.', 404);
        $this->assertBolehPutus($uid, $row);

        return $this->detail($row);
    }

    // ---------------------------------------------------------------- decide

    /**
     * @param  array{status?:mixed,catatan?:mixed,berubah?:mixed,version?:mixed}  $in
     */
    public function putuskan(array $me, string $id, array $in): array
    {
        $uid = Teks::s($me['id'] ?? '');
        $nama = Teks::s($me['name'] ?? '');
        $status = strtoupper(Teks::s($in['status'] ?? ''));
        if ($status !== HrisKoreksiAbsen::DISETUJUI && $status !== HrisKoreksiAbsen::DITOLAK) {
            throw new HrisError('validation_failed', 'Keputusan hanya boleh DISETUJUI atau DITOLAK.', 422);
        }
        $catatan = mb_substr(Teks::s($in['catatan'] ?? ''), 0, 500);
        if ($status === HrisKoreksiAbsen::DITOLAK && $catatan === '') {
            throw new HrisError('validation_failed', 'Penolakan wajib disertai catatan untuk kru.', 422);
        }

        $row = HrisKoreksiAbsen::query()->getConnection()->transaction(function () use (
            $uid, $nama, $id, $in, $status, $catatan) {
            $r = HrisKoreksiAbsen::query()->staf()->lockForUpdate()->find(Teks::s($id))
                ?? throw new HrisError('not_found', 'Pengajuan tidak ada.', 404);
            HrisDivisiService::assertVersion($r->version, $in);
            $this->assertBolehPutus($uid, $r);
            if (in_array($r->status, [HrisKoreksiAbsen::DISETUJUI, HrisKoreksiAbsen::DITOLAK,
                HrisKoreksiAbsen::DIBATALKAN], true)) {
                if ($r->status === $status) {
                    return $r;
                }
                throw new HrisError('already_decided', 'Pengajuan ini sudah diputus.', 409);
            }
            if ($status === HrisKoreksiAbsen::DITOLAK) {
                $r->fill(['status' => HrisKoreksiAbsen::DITOLAK,
                    'diputus_oleh_id' => $uid, 'diputus_oleh' => mb_substr($nama, 0, 120),
                    'diputus_at' => PunchRules::ms(), 'catatan' => $catatan])->save();

                return $r;
            }
            $this->periode->pastikanTerbuka((string) $r->tanggal_kerja->format('Y-m-d'));
            $this->terapkan($r, $uid, $nama, $catatan);

            return $r;
        });

        if ($row->status === HrisKoreksiAbsen::DITOLAK) {
            $this->audit->record($nama, 'koreksi_absen_ditolak', 'hris_koreksi_absen', $row->id,
                ['status' => HrisKoreksiAbsen::DITOLAK,
                    'tanggal' => (string) $row->tanggal_kerja->format('Y-m-d'), 'arah' => (string) $row->arah]
                + $this->metaMewakili());
        } else {
            $this->audit->record($nama, 'koreksi_absen_disetujui', 'hris_koreksi_absen', $row->id,
                ['status' => HrisKoreksiAbsen::DISETUJUI,
                    'tanggal' => (string) $row->tanggal_kerja->format('Y-m-d'), 'arah' => (string) $row->arah]
                + $this->metaMewakili());
        }

        return $this->detail($row->fresh());
    }

    /** Write the approved punch inside the same transaction as the verdict. */
    private function terapkan(HrisKoreksiAbsen $r, string $uid, string $nama, string $catatan): void
    {
        $tgl = (string) $r->tanggal_kerja->format('Y-m-d');
        $arah = (string) $r->arah;
        // A decided punch for that date+direction settles it first: the
        // requester cannot approve over recorded attendance.
        $blok = max(1, (int) $r->blok);
        $ada = HrisKetukan::query()->where('user_id', $r->user_id)->where('tanggal_kerja', $tgl)
            ->where('arah', $arah)->where('blok', $blok)->where('status', '!=', 'DITOLAK')->lockForUpdate()->first();
        if ($ada) {
            throw new HrisError('sudah_ada_ketukan',
                'Tanggal itu sudah ada ketukan '.$arah.'. Tolak pengajuan ini bila ketukan tercatat sudah benar.', 409);
        }
        [$u, $k] = $this->karyawanAktif($r->user_id, utamakanPesan: true);
        try {
            $waktu = (int) (Carbon::createFromFormat('Y-m-d H:i', $tgl.' '.(string) $r->jam, 'Asia/Jakarta')->getTimestampMs());
        } catch (\Throwable) {
            throw new HrisError('validation_failed', 'Jam koreksi tidak valid.', 422);
        }
        $sel = $this->jadwal->readCell($r->user_id, $tgl);
        $shift = $this->attendance->shiftFor($r->user_id, $tgl);
        $def = is_array($shift) ? $shift : null;
        $mulai = Teks::s($sel['m'] ?? '');
        if ($mulai === '') {
            $mulai = $def === null ? '' : (string) ($def['mulai'] ?? '');
        }
        $selesai = Teks::s($sel['s'] ?? '');
        if ($selesai === '') {
            $selesai = $def === null ? '' : (string) ($def['selesai'] ?? '');
        }
        $blocks = $def['blok'] ?? [];
        $jendela = $blocks[$blok - 1] ?? null;
        $shiftMulai = $jendela['mulai'] ?? ($def['mulai'] ?? $mulai);
        $shiftSelesai = $jendela['selesai'] ?? ($def['selesai'] ?? $selesai);
        $masuk = null;
        if ($arah === 'PULANG') {
            $masuk = HrisKetukan::query()->where('user_id', $r->user_id)->where('tanggal_kerja', $tgl)
                ->where('arah', 'MASUK')->where('blok', $blok)->where('status', '!=', 'DITOLAK')->first();
            // A clock-out on a shift that crosses midnight happens on the
            // next calendar day while tanggal_kerja stays the start day. The
            // proposed time is next-day when it is not after the MASUK punch
            // (or, without one, not after the shift start).
            $mM = PunchRules::jamKeMenit($shiftMulai);
            $mS = PunchRules::jamKeMenit($shiftSelesai);
            $lintas = ($mM >= 0 && $mS >= 0 && $mS <= $mM)
                || ($masuk !== null && (bool) $masuk->lintas_hari);
            $sudahLewat = $masuk !== null
                ? $waktu <= (int) $masuk->waktu
                : PunchRules::jamKeMenit((string) $r->jam) <= $mM;
            if ($lintas && $sudahLewat) {
                $waktu += 86400000;
            }
        }
        $menit = PunchRules::menitWib($waktu);
        $dalamShift = $arah === 'MASUK' && $def !== null && empty($def['libur'])
            ? PunchRules::masukDalamJendela($menit, $shiftMulai, $shiftSelesai,
                (int) $this->settings->get('awalMenit', 180)) : false;
        $aturan = [];
        $telat = null;
        if ($arah === 'MASUK' && $def !== null && empty($def['libur'])) {
            $toleransi = (int) ($def['toleransi'] ?? $this->settings->get('toleransiTelat', 5));
            $telat = PunchRules::telatMenit($menit, $shiftMulai, $toleransi);
            $aturan['toleransi_menit'] = $toleransi;
            // The approved correction carries its own reason, which is the note flexible hours ask for.
            $fleks = (int) ($def['fleksibel_menit'] ?? 0);
            if ($fleks > 0 && PunchRules::diLuarJamMasuk($menit, $shiftMulai, $toleransi)) {
                $aturan += ['fleksibel_menit' => $fleks, 'telat_jadwal' => $telat];
                $telat = 0;
                $dalamShift = true;
            }
        }
        $pulangAwal = false;
        $kurangMenit = 0;
        $targetMenit = null;
        if ($arah === 'PULANG') {
            if ($masuk !== null) {
                $tujuan = PunchRules::tujuanPulang([
                    'waktu' => (int) $masuk->waktu, 'tanggal_kerja' => $tgl,
                    'shift_sumber' => (string) $masuk->shift_sumber,
                    'shift_mulai' => (string) $masuk->shift_mulai,
                    'shift_selesai' => (string) $masuk->shift_selesai,
                    'fleksibel_menit' => HrisAttendanceService::fleksibelDari($masuk),
                ], $this->settings->get('durasiKerja', ['default' => 540, 'orang' => []]), $r->user_id);
                $nilai = PunchRules::nilaiPulangPada($waktu, $tujuan['boleh_pulang_ms'],
                    (int) $this->settings->get('pulangLewatMenit', 180));
                $dalamShift = ! $nilai['terlambat'];
                $pulangAwal = $nilai['pulang_awal'];
                $kurangMenit = $nilai['kurang_menit'];
                $targetMenit = $tujuan['target_menit'];
                HrisAttendanceService::nilaiMasukFleksibel($masuk, $pulangAwal);
            }
        }
        HrisKetukan::query()->create([
            'user_id' => $r->user_id, 'user_ulid' => $this->users->userUlid($r->user_id),
            'tanggal_kerja' => $tgl, 'arah' => $arah, 'blok' => $blok, 'waktu' => $waktu,
            'lat' => 0, 'lng' => 0, 'akurasi_m' => 0,
            'shift_kode' => $def === null ? '' : mb_substr((string) ($def['kode'] ?? ''), 0, 32),
            'shift_mulai' => $shiftMulai, 'shift_selesai' => $shiftSelesai,
            'lintas_hari' => $jendela !== null
                ? $shiftSelesai <= $shiftMulai
                : (bool) ($def['lintas_hari'] ?? false),
            'shift_sumber' => $def === null ? 'NONE' : (string) ($def['sumber'] ?? 'JADWAL'),
            'dalam_shift' => $dalamShift,
            'info' => ['telat_menit' => $telat, 'pulang_awal' => $pulangAwal,
                'kurang_menit' => $kurangMenit, 'target_menit' => $targetMenit] + $aturan,
            // VALID like a queued punch HR approved: every recap (meal
            // allowance, Kehadiran, PH) counts VALID punches only.
            'status' => 'VALID',
            'alasan_kru' => mb_substr((string) $r->alasan, 0, 255),
            'diputus_oleh' => mb_substr($nama, 0, 120), 'diputus_at' => PunchRules::ms(),
            'nota' => mb_substr($catatan, 0, 255),
        ]);
        $r->fill(['status' => HrisKoreksiAbsen::DISETUJUI,
            'diputus_oleh_id' => $uid, 'diputus_oleh' => mb_substr($nama, 0, 120),
            'diputus_at' => PunchRules::ms(), 'catatan' => $catatan === '' ? null : $catatan])->save();
    }

    /**
     * Head in current scope (never self) or HR fallback (division without
     * a head, or the requester is a head themself).
     */
    private function assertBolehPutus(string $uid, HrisKoreksiAbsen $row): void
    {
        // A Kelola Akses grant decides anyone's correction except their own.
        if ($uid !== (string) $row->user_id && $this->izin->punya($uid)) {
            return;
        }
        $this->assertBolehPutusInti($uid, (string) $row->user_id, $this->butuhHr($row),
            'Putusan koreksi absen hanya oleh kepala divisi atau HR.',
            'Putusan koreksi absen hanya oleh kepala divisi kru tersebut atau HR pengganti.');
    }

    /** True when no head can decide this row, so HR steps in via Kelola. */
    private function butuhHr(HrisKoreksiAbsen $row): bool
    {
        $k = HrisKaryawan::query()->with('divisi')->where('user_id', $row->user_id)->first();

        return $this->divisi->butuhHr((string) $row->user_id, $k?->divisi_id === null ? null : (string) $k->divisi_id);
    }

    private function assertApprover(array $me): string
    {
        $uid = Teks::s($me['id'] ?? '');
        if ($uid === '' || ! ($this->access->isModuleAdmin($uid, 'hris') || $this->izin->punya($uid))) {
            throw new HrisError('forbidden', 'Koreksi absen Kelola hanya untuk Admin Modul HRIS.', 403);
        }

        return $uid;
    }

    // ---------------------------------------------------------------- helpers

    /**
     * Per-flow wrapper: this flow says "Fitur ini hanya untuk karyawan
     * aktif." — the gate itself lives in HrisRequestGuard::karyawanAktifInti.
     *
     * @return array{0:array<string,mixed>,1:HrisKaryawan}
     */
    private function karyawanAktif(string $uid, bool $utamakanPesan = false): array
    {
        return $this->karyawanAktifInti($uid, 'Fitur ini hanya untuk karyawan aktif.', $utamakanPesan);
    }

    private function assertStatus(string $status): void
    {
        if (! in_array($status, [HrisKoreksiAbsen::MENUNGGU, HrisKoreksiAbsen::DISETUJUI,
            HrisKoreksiAbsen::DITOLAK, HrisKoreksiAbsen::DIBATALKAN], true)) {
            throw new HrisError('validation_failed', 'Status tidak dikenal.', 422);
        }
    }

    private function ringkas(HrisKoreksiAbsen $r, string $nama, ?array $divisi): array
    {
        return [
            'id' => $r->id, 'user_id' => $r->user_id, 'nama' => $nama, 'divisi' => $divisi,
            'tanggal_kerja' => $r->tanggal_kerja->format('Y-m-d'), 'arah' => (string) $r->arah, 'blok' => (int) $r->blok,
            'jam' => (string) $r->jam,
            'status' => $r->status, 'diajukan_oleh' => $r->diajukan_oleh, 'diajukan_at' => (int) $r->diajukan_at,
            'diputus_oleh' => $r->diputus_oleh,
            'diputus_at' => $r->diputus_at === null ? null : (int) $r->diputus_at,
            'berubah' => (int) $r->version,
        ];
    }

    private function detail(HrisKoreksiAbsen $r): array
    {
        $k = HrisKaryawan::query()->with('divisi')->where('user_id', $r->user_id)->first();

        return [
            'id' => $r->id, 'user_id' => $r->user_id,
            'nama' => (string) ($this->users->namesByIds([$r->user_id])[$r->user_id] ?? $r->user_id),
            'divisi' => $k?->divisi ? ['kode' => $k->divisi->kode, 'nama' => $k->divisi->nama] : null,
            'tanggal_kerja' => $r->tanggal_kerja->format('Y-m-d'), 'arah' => (string) $r->arah, 'blok' => (int) $r->blok,
            'jam' => (string) $r->jam,
            'status' => $r->status, 'alasan' => $r->alasan, 'ada_foto' => KoreksiFoto::ada((string) $r->id),
            'diajukan_oleh' => $r->diajukan_oleh, 'diajukan_at' => (int) $r->diajukan_at,
            'diputus_oleh' => $r->diputus_oleh,
            'diputus_at' => $r->diputus_at === null ? null : (int) $r->diputus_at,
            'catatan' => $r->catatan, 'berubah' => (int) $r->version,
        ];
    }
}
