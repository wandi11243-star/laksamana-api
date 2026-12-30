<?php

declare(strict_types=1);

namespace App\Modules\Hris\Services;

use App\Auth\AccountRepository;
use App\Modules\Absensi\Services\AbsensiService;
use App\Modules\Hris\Models\HrisAudit;
use App\Modules\Hris\Models\HrisDwAkun;
use App\Modules\Hris\Models\HrisKalender;
use App\Modules\Hris\Models\HrisKaryawan;
use App\Modules\Hris\Models\HrisKetukan;
use App\Modules\Hris\Models\HrisKoreksiAbsen;
use App\Modules\Hris\Models\HrisLokasi;
use App\Modules\Hris\Models\HrisWajah;
use App\Modules\Jadwal\Services\JadwalService;
use App\Support\Divisi;
use App\Support\JsonDoc;
use App\Support\Teks;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * HRIS attendance: faces, punches, the decision queue, locations and the
 * punch-screen bootstrap. Its OWN logic, copied as concepts from
 * AbsensiService (which stays untouched and unused): server time only, the
 * subject from the token, the MASUK window [mulai - awalMenit, selesai],
 * overnight shifts (a PULANG within 18 h belongs to the MASUK date), the
 * PULANG duration measured from the actual MASUK against its target,
 * queue reasons, and MASUK-wins / PULANG-overwrites.
 *
 * Differences from Absensi, all locked in docs/modules/hris.md: the face
 * model is new (descriptors carry their `model`, matched per model), shifts
 * fall back to each person's default shift, HARI_LIBUR comes only from the
 * person's own day off (a public holiday earns PH instead), and enrolment
 * rejects a face that matches anyone else's.
 */
final class HrisAttendanceService
{
    /** Minute of the day until which last night's dadakan MASUK still counts as open on screen (06:00). */
    private const DADAKAN_MALAM_SAMPAI = 360;

    public function __construct(
        private readonly JadwalService $jadwal,
        private readonly HrisSettingsService $settings,
        private readonly HrisAuditService $audit,
        private readonly AbsensiService $absensi,
        private readonly AccountRepository $users,
        private readonly HrisCalendarService $kalender,
        private readonly HrisDwKehadiranService $dwAbsen,
    ) {}

    use HrisRequestGuard;

    /** @var array<string,string> user_id → division (best-effort, per request) */
    private array $divisiCache = [];

    private function divisiUser(string $userId): string
    {
        if (! isset($this->divisiCache[$userId])) {
            try {
                $this->divisiCache[$userId] = $this->jadwal->divisiUser($userId);
            } catch (\Throwable) {
                $this->divisiCache[$userId] = '';
            }
        }

        return $this->divisiCache[$userId];
    }

    /**
     * @var array<string,array<int,array{waktu:int,tanggal_kerja:string,shift_sumber:string,shift_mulai:string,shift_selesai:string}>>|null
     *                                                                                                                                      MASUK partners per user, warmed by punches() for one range.
     */
    private ?array $masukSiap = null;

    /**
     * Prefetch MASUK rows for a date range in ONE query, so rows without a
     * stored info column do not each re-query their MASUK partner.
     *
     * @param  array<int,string>|null  $userIds  null = everyone
     */
    private function siapkanMasuk(?array $userIds, string $dari, string $sampai): void
    {
        $bawah = (int) (strtotime($dari.' 00:00:00') * 1000) - 18 * 3600 * 1000;
        $atas = (int) (strtotime($sampai.' 00:00:00') * 1000) + 2 * 86400 * 1000;
        $q = HrisKetukan::query()
            ->where('arah', 'MASUK')->where('status', '!=', 'DITOLAK')
            ->where('waktu', '>=', $bawah)->where('waktu', '<=', $atas)
            ->orderBy('waktu');
        if ($userIds !== null) {
            $q->whereIn('user_id', $userIds === [] ? ['__tidak_ada__'] : $userIds);
        }
        $peta = [];
        foreach ($q->get(['user_id', 'waktu', 'tanggal_kerja', 'shift_sumber', 'shift_mulai', 'shift_selesai']) as $m) {
            $peta[(string) $m->user_id][] = ['waktu' => (int) $m->waktu,
                'tanggal_kerja' => self::tglDari($m->tanggal_kerja),
                'shift_sumber' => (string) ($m->shift_sumber ?? ''),
                'shift_mulai' => (string) ($m->shift_mulai ?? ''),
                'shift_selesai' => (string) ($m->shift_selesai ?? '')];
        }
        $this->masukSiap = $peta;
    }

    /**
     * Latest MASUK partner for a PULANG row: the prefetched one when warmed,
     * else one query (single-row shape() calls).
     *
     * @return array{waktu:int,tanggal_kerja:string,shift_sumber:string,shift_mulai:string,shift_selesai:string}|null
     */
    private function masukUntuk(HrisKetukan $r): ?array
    {
        $bawah = (int) $r->waktu - 18 * 3600 * 1000;
        if ($this->masukSiap !== null) {
            $ketemu = null;
            foreach ($this->masukSiap[(string) $r->user_id] ?? [] as $m) {
                if ($m['waktu'] >= $bawah && $m['waktu'] <= (int) $r->waktu) {
                    $ketemu = $m;
                }
            }

            return $ketemu;
        }
        $m = HrisKetukan::query()
            ->where('user_id', $r->user_id)->where('arah', 'MASUK')->where('status', '!=', 'DITOLAK')
            ->where('waktu', '>=', $bawah)
            ->where('waktu', '<=', (int) $r->waktu)
            ->orderByDesc('waktu')->first();
        if ($m === null) {
            return null;
        }

        return ['waktu' => (int) $m->waktu,
            'tanggal_kerja' => self::tglDari($m->tanggal_kerja),
            'shift_sumber' => (string) ($m->shift_sumber ?? ''),
            'shift_mulai' => (string) ($m->shift_mulai ?? ''),
            'shift_selesai' => (string) ($m->shift_selesai ?? '')];
    }

    /** A DATE column value (string or Carbon) as YYYY-MM-DD. */
    private static function tglDari(mixed $v): string
    {
        return $v instanceof \DateTimeInterface ? $v->format('Y-m-d') : substr(Teks::s($v), 0, 10);
    }

    // ---------------------------------------------------------------- shifts
    //
    // THREE answers, like Absensi: array = shift found, null = genuinely
    // unscheduled, false = the roster did not answer (record, do not queue).
    // For shift-Divisi crew the roster cell is the ONLY schedule (owner
    // decision 2026-10-24): an empty cell is unscheduled, exactly what the
    // team roster shows as "Belum diatur". Nonshift (kantor) staff have no
    // roster, so their default shift (sumber BAWAAN) is their fixed schedule.

    /**
     * `blok` lists the blocks of a block shift (J4, ADR-0012) and is [] for
     * a plain shift; a block shift ignores a per-cell time override.
     * `toleransi` and `fleksibel_menit` are the shift's own punch rules
     * (PunchRules::aturanShift); a DW assignment has none.
     *
     * A `dw:<id>` principal (Pekerja Harian) has no roster: its shift is its
     * DISETUJUI assignment (sumber DW, see HrisDwKehadiranService::jadwal).
     * `$menit` (minute of the day, +1440 for the next day) and `$ajuanId` only
     * matter there, to choose among two assignments on one day.
     *
     * @return array{kode:string,mulai:string,selesai:string,lintas_hari:bool,sumber:string,libur:int,blok:array}|null|false
     */
    public function shiftFor(string $userId, string $ymd, ?int $menit = null, ?string $ajuanId = null, array $lewati = []): array|null|false
    {
        $userId = Teks::s($userId);
        $ymd = PunchRules::tglValid($ymd);
        if ($userId === '' || $ymd === '') {
            return null;
        }
        $dwId = HrisDwAkun::dwIdDari($userId);
        if ($dwId !== null) {
            return $this->dwAbsen->jadwal($dwId, $ymd, $menit, $ajuanId, $lewati);
        }
        try {
            $d = $this->jadwal->shiftRange($userId, $ymd, $ymd);
        } catch (\Throwable) {
            return false;
        }
        foreach ($d['rows'] ?? [] as $r) {
            if ((string) ($r['u'] ?? '') === $userId) {
                $m = (string) ($r['m'] ?? '');
                $s = (string) ($r['s'] ?? '');

                return ['kode' => (string) ($r['t'] ?? ''), 'mulai' => $m, 'selesai' => $s,
                    'lintas_hari' => $m !== '' && $s !== '' && $s <= $m,
                    'sumber' => 'JADWAL', 'libur' => ! empty($r['libur']) ? 1 : 0]
                    + $this->sifatKode((string) ($r['t'] ?? ''));
            }
        }

        return $this->defaultShift($userId);
    }

    /**
     * Month-range shift map for riwayat(): ONE `shiftRange` for the whole
     * month plus ONE default-shift resolution, instead of one `shiftFor`
     * per day (one roster query plus setting/karyawan lookups each). Every
     * value is built exactly like `shiftFor()` returns it for that day; the
     * block lookup is memoized per distinct shift code.
     *
     * @return array<string,array|null|false>|false tgl → shift, or false when the roster did not answer
     */
    private function petaShiftSebulan(string $userId, string $dari, string $sampai): array|false
    {
        try {
            $rentang = $this->jadwal->shiftRange($userId, $dari, $sampai);
        } catch (\Throwable) {
            return false;
        }
        $sel = [];
        foreach ($rentang['rows'] ?? [] as $r) {
            if ((string) ($r['u'] ?? '') === $userId && isset($r['d'])) {
                $sel[(string) $r['d']] = $r;
            }
        }
        $bawaan = $this->defaultShift($userId);
        $sifat = [];
        $peta = [];
        for ($tgl = $dari; $tgl <= $sampai; $tgl = date('Y-m-d', strtotime($tgl.' +1 day'))) {
            if (! isset($sel[$tgl])) {
                $peta[$tgl] = $bawaan;

                continue;
            }
            $r = $sel[$tgl];
            $kode = (string) ($r['t'] ?? '');
            $m = (string) ($r['m'] ?? '');
            $s = (string) ($r['s'] ?? '');
            $sifat[$kode] ??= $this->sifatKode($kode);
            $peta[$tgl] = ['kode' => $kode, 'mulai' => $m, 'selesai' => $s,
                'lintas_hari' => $m !== '' && $s !== '' && $s <= $m,
                'sumber' => 'JADWAL', 'libur' => ! empty($r['libur']) ? 1 : 0] + $sifat[$kode];
        }

        return $peta;
    }

    /** @return array{kode:string,mulai:string,selesai:string,lintas_hari:bool,sumber:string,libur:int}|null|false */
    private function defaultShift(string $userId): array|null|false
    {
        try {
            $set = JsonDoc::toArray($this->jadwal->setting());
            $divisi = $this->jadwal->divisiUser($userId);
        } catch (\Throwable) {
            return false;
        }
        if ($divisi !== Divisi::NONSHIFT) {
            return null;
        }
        // J8: the Karyawan record first, then the old Jadwal map.
        $kode = (string) (HrisKaryawan::query()->where('user_id', $userId)->value('shift_bawaan') ?? '');
        if ($kode === '') {
            $kru = $set['shiftKru'] ?? [];
            $kode = is_array($kru) ? (string) ($kru[$userId] ?? '') : '';
        }
        if ($kode === '') {
            return null;
        }
        $shifts = $set['shifts'] ?? [];
        $d = (is_array($shifts) && isset($shifts[$kode]) && is_array($shifts[$kode])) ? $shifts[$kode] : [];
        $m = (string) ($d['m'] ?? '');
        $s = (string) ($d['s'] ?? '');
        if ($m === '' || $s === '') {
            return null;
        }

        return ['kode' => $kode, 'mulai' => $m, 'selesai' => $s,
            'lintas_hari' => $s <= $m, 'sumber' => 'BAWAAN',
            'libur' => ! empty($d['libur']) ? 1 : 0, 'blok' => PunchRules::blokDari($d)] + PunchRules::aturanShift($d);
    }

    /**
     * Work date and shift for a MASUK at $now. An arrival after midnight
     * belongs to yesterday's overnight shift while that shift has not ended
     * and its last block has no MASUK yet; otherwise it is today's.
     *
     * @return array{0:string,1:array|null|false}
     */
    private function jadwalUntukMasuk(string $uid, int $now): array
    {
        $hariIni = PunchRules::tglWib($now);
        $menit = PunchRules::menitWib($now);
        if ($menit < 720) {
            $kemarin = date('Y-m-d', strtotime($hariIni.' -1 day'));
            // A DW with two assignments yesterday: ask as "tonight" so the overnight one is chosen.
            $s = $this->shiftFor($uid, $kemarin, HrisDwAkun::dwIdDari($uid) !== null ? $menit + 1440 : null, null, $this->urutanDwSelesai($uid, $kemarin));
            if (is_array($s) && empty($s['libur'])) {
                $blok = $s['blok'] ?? [];
                $akhir = $blok !== [] ? $blok[count($blok) - 1] : $s;
                $m = PunchRules::jamKeMenit($akhir['mulai']);
                $e = PunchRules::jamKeMenit($akhir['selesai']);
                if ($m >= 0 && $e >= 0 && $e < $m && $menit <= $e
                    && ! HrisKetukan::query()->where('user_id', $uid)->where('tanggal_kerja', $kemarin)
                        ->where('arah', 'MASUK')->where('status', '!=', 'DITOLAK')
                        ->where('blok', $s['urutan'] ?? max(1, count($blok)))->exists()) {
                    return [$kemarin, $s];
                }
            }
        }

        return [$hariIni, $this->shiftFor($uid, $hariIni, $menit, null, $this->urutanDwSelesai($uid, $hariIni))];
    }

    /**
     * Orders (1-based) of a DW's assignments on $tgl that already have both a
     * MASUK and a PULANG, so the next punch goes to the next assignment of the
     * day. Empty for staff and for a DW with nothing finished.
     *
     * @return list<int>
     */
    private function urutanDwSelesai(string $uid, string $tgl): array
    {
        if (HrisDwAkun::dwIdDari($uid) === null) {
            return [];
        }
        $rows = HrisKetukan::query()->where('user_id', $uid)->where('tanggal_kerja', $tgl)
            ->where('status', '!=', 'DITOLAK')->get(['arah', 'blok']);
        $masuk = $rows->where('arah', 'MASUK')->pluck('blok')->map(fn ($b) => (int) $b)->all();
        $pulang = $rows->where('arah', 'PULANG')->pluck('blok')->map(fn ($b) => (int) $b)->all();

        return array_values(array_intersect($masuk, $pulang));
    }

    /**
     * Shift context of a PULANG at $now: the roster of the work date its
     * MASUK (≤ 18 h earlier) belongs to, so a night shift closing after
     * midnight is never judged by the next day's cell (empty → TANPA_SHIFT,
     * OFF → HARI_LIBUR). The work date itself is set from that MASUK later.
     *
     * @return array{0:string,1:array|null|false}
     */
    private function jadwalUntukPulang(string $uid, int $now): array
    {
        $hariIni = PunchRules::tglWib($now);
        $masuk = HrisKetukan::query()->where('user_id', $uid)->where('arah', 'MASUK')->where('status', '!=', 'DITOLAK')
            ->where('waktu', '>=', $now - 18 * 3600 * 1000)->orderByDesc('waktu')->first();
        $tgl = $masuk ? self::tglDari($masuk->tanggal_kerja) : $hariIni;
        $ajuan = $masuk && is_array($masuk->info) ? (string) ($masuk->info['ajuan_id'] ?? '') : '';

        return [$hariIni, $this->shiftFor($uid, $tgl, $tgl === $hariIni ? PunchRules::menitWib($now) : null, $ajuan)];
    }

    /**
     * Work date and shift on the crew screen: yesterday while a night shift
     * that started yesterday is still open (its MASUK has no PULANG yet and
     * is under 18 h old), else the work date a MASUK now would get.
     *
     * A dadakan MASUK (DW, no assignment) has no hours to tell that it crosses
     * midnight, so it stays open on screen until DADAKAN_MALAM_SAMPAI; later
     * than that it is a forgotten clock-out and must not hide today's shift.
     *
     * @return array{0:string,1:array|null|false}
     */
    private function jadwalLayar(string $uid, int $now): array
    {
        $kemarin = date('Y-m-d', strtotime(PunchRules::tglWib($now).' -1 day'));
        $terbuka = HrisKetukan::query()->where('user_id', $uid)->where('tanggal_kerja', $kemarin)
            ->where('arah', 'MASUK')->where('status', '!=', 'DITOLAK')
            ->when(HrisDwAkun::dwIdDari($uid) !== null && PunchRules::menitWib($now) < self::DADAKAN_MALAM_SAMPAI,
                fn ($q) => $q->where(fn ($w) => $w->where('lintas_hari', true)->orWhere('shift_sumber', 'NONE')),
                fn ($q) => $q->where('lintas_hari', true))
            ->where('waktu', '>=', $now - 18 * 3600 * 1000)->orderByDesc('waktu')->first();
        if ($terbuka && ! HrisKetukan::query()->where('user_id', $uid)->where('tanggal_kerja', $kemarin)
            ->where('arah', 'PULANG')->where('blok', (int) $terbuka->blok)->exists()) {
            $ajuan = is_array($terbuka->info) ? (string) ($terbuka->info['ajuan_id'] ?? '') : '';

            return [$kemarin, $this->shiftFor($uid, $kemarin, null, $ajuan)];
        }

        return $this->jadwalUntukMasuk($uid, $now);
    }

    /**
     * The OLDEST previous work date whose MASUK was never closed: no PULANG
     * (any status but DITOLAK) and no PULANG correction still MENUNGGU or
     * DISETUJUI for that date+block. Looks back koreksiMaksHari days (the
     * same setting the Koreksi absen request uses) from the WIB day of $now.
     * Only dates before $tglTarget count: an open earlier block of the same
     * date never blocks a later block's MASUK.
     *
     * `perlu_koreksi` is false only while a normal PULANG tapped now would
     * still pair to that MASUK (≤ 18 h old) and not be late for its shift;
     * otherwise the crew must file a Koreksi absen with the real time.
     *
     * @return array{tanggal_kerja:string,blok:int,masuk_jam:string,masuk_waktu:int,perlu_koreksi:bool}|null
     */
    public function masukTerbuka(string $uid, string $tglTarget, int $now): ?array
    {
        $set = $this->settings->all();
        $maks = max(1, (int) ($set['koreksiMaksHari'] ?? 7));
        $batas = date('Y-m-d', strtotime(PunchRules::tglWib($now).' -'.$maks.' days'));
        if ($batas >= $tglTarget) {
            return null;
        }

        $masukPerTgl = [];
        $pulang = [];
        foreach (HrisKetukan::query()->where('user_id', $uid)->whereIn('arah', ['MASUK', 'PULANG'])
            ->where('status', '!=', 'DITOLAK')
            ->where('tanggal_kerja', '<', $tglTarget)->where('tanggal_kerja', '>=', $batas)
            ->orderBy('tanggal_kerja')->orderBy('blok')->get() as $r) {
            $d = self::tglDari($r->tanggal_kerja);
            if ($r->arah === 'PULANG') {
                $pulang[$d.'|'.(int) $r->blok] = true;
            } else {
                $masukPerTgl[$d.'|'.(int) $r->blok] = $r; // every block counts, not only the highest
            }
        }
        if ($masukPerTgl === []) {
            return null;
        }
        foreach (HrisKoreksiAbsen::query()->where('user_id', $uid)->where('arah', 'PULANG')
            ->whereIn('status', [HrisKoreksiAbsen::MENUNGGU, HrisKoreksiAbsen::DISETUJUI])
            ->where('tanggal_kerja', '<', $tglTarget)->where('tanggal_kerja', '>=', $batas)
            ->get(['tanggal_kerja', 'blok']) as $k) {
            $pulang[self::tglDari($k->tanggal_kerja).'|'.(int) $k->blok] = true;
        }

        // Query order is date then block, so the oldest open block wins.
        foreach ($masukPerTgl as $kunci => $m) {
            if (isset($pulang[$kunci])) {
                continue;
            }
            $d = self::tglDari($m->tanggal_kerja);
            $waktu = (int) $m->waktu;
            $perlu = true;
            if ($waktu >= $now - 18 * 3600 * 1000) {
                $durasiKerja = $set['durasiKerja'] ?? ['default' => 540, 'orang' => []];
                $info = is_array($m->info) ? $m->info : [];
                if (max((int) ($info['jumlah_blok'] ?? 1), (int) $m->blok) >= 2) {
                    $durasiKerja = ['default' => (int) ($durasiKerja['default'] ?? 540), 'orang' => []];
                }
                $tujuan = PunchRules::tujuanPulang(['waktu' => $waktu, 'tanggal_kerja' => $d,
                    'shift_sumber' => (string) $m->shift_sumber, 'shift_mulai' => (string) $m->shift_mulai,
                    'shift_selesai' => (string) $m->shift_selesai,
                    'fleksibel_menit' => $info['fleksibel_menit'] ?? null], $durasiKerja, $uid);
                $perlu = PunchRules::nilaiPulangPada($now, $tujuan['boleh_pulang_ms'],
                    (int) $set['pulangLewatMenit'])['terlambat'];
            }

            return ['tanggal_kerja' => $d, 'blok' => max(1, (int) $m->blok),
                'masuk_jam' => PunchRules::jamWib($waktu), 'masuk_waktu' => $waktu, 'perlu_koreksi' => $perlu];
        }

        return null;
    }

    /** "Sab, 14 Nov 2026" for a Y-m-d work date. */
    public static function tglIndo(string $ymd): string
    {
        $t = strtotime($ymd.' 12:00:00 UTC');
        $hari = ['Min', 'Sen', 'Sel', 'Rab', 'Kam', 'Jum', 'Sab'];

        return $hari[(int) gmdate('w', $t)].', '.gmdate('j', $t).' '
            .HrisRequestService::BULAN_ID[(int) gmdate('n', $t) - 1].' '.gmdate('Y', $t);
    }

    /**
     * Blocks ([] = plain) and punch rules of one shift code.
     *
     * @return array{blok:array<int,array{mulai:string,selesai:string}>,toleransi:?int,fleksibel_menit:?int}
     */
    private function sifatKode(string $kode): array
    {
        $def = null;
        if ($kode !== '') {
            try {
                $shifts = JsonDoc::toArray($this->jadwal->setting())['shifts'] ?? [];
                $def = is_array($shifts) ? ($shifts[$kode] ?? null) : null;
            } catch (\Throwable) {
                $def = null;
            }
        }

        return ['blok' => PunchRules::blokDari($def)] + PunchRules::aturanShift($def);
    }

    // ---------------------------------------------------------------- locations

    /** @return array<int,array{id:string,nama:string,lat:float,lng:float,radius:int,aktif:bool}> */
    public function locations(bool $onlyActive = true): array
    {
        $q = HrisLokasi::query()->orderBy('nama');
        if ($onlyActive) {
            $q->where('aktif', true);
        }
        $out = [];
        // Only the shaped columns cross the wire (was: full rows).
        foreach ($q->get(['id', 'nama', 'lat', 'lng', 'radius_m', 'aktif']) as $r) {
            $out[] = ['id' => $r->id, 'nama' => $r->nama,
                'lat' => (float) $r->lat, 'lng' => (float) $r->lng,
                'radius' => (int) $r->radius_m, 'aktif' => (bool) $r->aktif];
        }

        return $out;
    }

    public function saveLocation(array $row): HrisLokasi
    {
        $nama = Teks::s($row['nama'] ?? '');
        if ($nama === '') {
            throw new HrisError('validation_failed', 'Nama lokasi wajib diisi.', 422);
        }
        $data = [
            'nama' => mb_substr($nama, 0, 120),
            'lat' => (float) ($row['lat'] ?? 0),
            'lng' => (float) ($row['lng'] ?? 0),
            'radius_m' => PunchRules::clampRadius($row['radius'] ?? 120),
            'aktif' => ! empty($row['aktif']),
        ];
        $id = Teks::s($row['id'] ?? '');
        $lok = $id !== '' ? HrisLokasi::query()->find($id) : null;
        if ($lok) {
            $lok->fill($data)->save();
        } else {
            $lok = HrisLokasi::query()->create($data);
        }

        return $lok;
    }

    public function deleteLocation(string $id): bool
    {
        $lok = HrisLokasi::query()->find(Teks::s($id));
        if (! $lok) {
            return false;
        }

        return (bool) $lok->delete();
    }

    /**
     * One-time import of the legacy absensi locations as a starting point
     * (A5). Idempotent by nama: re-running updates the same rows.
     */
    public function importLocations(string $by): array
    {
        $dibuat = 0;
        $diperbarui = 0;
        foreach ($this->absensi->locations(false) as $l) {
            $ada = HrisLokasi::query()->where('nama', Teks::s($l['nama'] ?? ''))->first();
            $data = ['lat' => (float) ($l['lat'] ?? 0), 'lng' => (float) ($l['lng'] ?? 0),
                'radius_m' => PunchRules::clampRadius($l['radius'] ?? 120),
                'aktif' => ! empty($l['aktif'])];
            if ($ada) {
                $ada->fill($data)->save();
                $diperbarui++;
            } else {
                HrisLokasi::query()->create(['nama' => mb_substr(Teks::s($l['nama'] ?? ''), 0, 120)] + $data);
                $dibuat++;
            }
        }
        $this->audit->record($by, 'impor_lokasi', 'hris_lokasi', '', ['dibuat' => $dibuat, 'diperbarui' => $diperbarui]);

        return ['dibuat' => $dibuat, 'diperbarui' => $diperbarui];
    }

    // ---------------------------------------------------------------- faces

    /** @return array{descriptor:array,model:string}|null */
    private function storedFace(string $userId): ?array
    {
        $row = HrisWajah::query()->where('user_id', $userId)->where('status', 'AKTIF')->first();
        if (! $row || ! is_array($row->descriptor)) {
            return null;
        }

        return ['descriptor' => array_values($row->descriptor), 'model' => (string) $row->model];
    }

    /**
     * 1:N guard for a punch that matched its owner: when another enrolled
     * face is closer, or nearly as close, the punch is treated as a face
     * mismatch (queued for HR) and audited. About 60 people x 3 descriptors,
     * so one query and a few hundred dot products per punch.
     *
     * @param  array{skor:float|null,ok:bool,terdaftar:bool,metric:string}  $w
     * @param  array{metric:string,ambang:float}  $ambang
     * @return array{skor:float|null,ok:bool,terdaftar:bool,metric:string}
     */
    private function cekOrangLain(string $uid, string $model, mixed $probe, array $w, array $ambang): array
    {
        $lain = [];
        $pemilik = [];
        $rows = HrisWajah::query()->where('status', 'AKTIF')->where('user_id', '!=', $uid)
            ->get(['user_id', 'model', 'descriptor']);
        foreach ($rows as $r) {
            if ((string) $r->model !== $model || ! is_array($r->descriptor)) {
                continue;
            }
            $lain[] = array_values($r->descriptor);
            $pemilik[] = (string) $r->user_id;
        }
        $skorLain = FaceMatcher::pesaing((float) $w['skor'], $probe, $lain, $ambang);
        if ($skorLain === null) {
            return $w;
        }
        $mirip = '';
        foreach ($lain as $i => $stored) {
            if (FaceMatcher::match($stored, $probe, $ambang)['skor'] === $skorLain) {
                $mirip = $pemilik[$i];
                break;
            }
        }
        $this->audit->record($uid, 'wajah_mirip_orang_lain', 'hris_wajah', $uid,
            ['skor' => $w['skor'], 'skor_lain' => $skorLain, 'mirip_dengan' => $mirip, 'model' => $model]);

        return array_merge($w, ['ok' => false]);
    }

    public function faceEnrolled(string $userId): bool
    {
        return $this->wajahAktifQuery($userId)->exists();
    }

    /** AKTIF face of the face service's current model (any model when unset). */
    private function wajahAktifQuery(string $userId): Builder
    {
        $q = HrisWajah::query()->where('user_id', $userId)->where('status', 'AKTIF');
        $model = (string) config('hris.face_model', '');

        return $model === '' ? $q : $q->where('model', $model);
    }

    /** Stored descriptor count for one user (W2): 0 when not enrolled. */
    public function faceCount(string $userId): int
    {
        $row = $this->wajahAktifQuery($userId)->first();
        if (! $row || ! is_array($row->descriptor)) {
            return 0;
        }

        return count(FaceMatcher::storedSet(array_values($row->descriptor)) ?? []);
    }

    /**
     * Self-service enrolment (A3, W2): only for yourself, only when not
     * already AKTIF, and the new face must not match anyone else's AKTIF
     * face. Accepts `descriptors` (1–3, guided poses) or the old single
     * `descriptor` (old PWA). `foto` stays the one straight photo. Within
     * the set, two descriptors farther apart than the threshold mean a
     * different person in one enrolment → 422.
     */
    public function enrol(array $me, array $in): HrisWajah
    {
        $uid = Teks::s($me['id'] ?? '');
        $nama = Teks::s($me['name'] ?? '');
        if ($uid === '') {
            throw new HrisError('unauthenticated', 'Login required.', 401);
        }
        if (empty($in['consent'])) {
            throw new HrisError('validation_failed', 'Persetujuan biometrik wajib dicentang sekali sebelum daftar wajah.', 422);
        }
        $model = mb_substr(Teks::s($in['model'] ?? ''), 0, 64);
        if ($model === '') {
            throw new HrisError('validation_failed', 'Model wajah wajib diisi (mis. auraface-v1).', 422);
        }
        if ($this->faceEnrolled($uid)) {
            throw new HrisError('already_enrolled', 'Wajah sudah terdaftar dan langsung aktif. Minta HR mereset untuk daftar ulang.', 409);
        }
        // Signed proof (S3): an optional `buktiWajah` array parallel to the
        // descriptors. While the flag is on, enrolment without a proof is
        // refused outright.
        $bukti = $in['buktiWajah'] ?? null;
        $adaBukti = is_array($bukti) && $bukti !== [];
        if (! $adaBukti && BuktiWajah::wajib()) {
            throw new HrisError('bukti_wajah_tidak_valid', 'Bukti wajah wajib disertakan saat daftar. Ambil ulang foto wajah.', 422);
        }
        $set = $this->settings->all();
        $ambang = FaceMatcher::ambangUntuk($model, is_array($set['wajahAmbang'] ?? null) ? $set['wajahAmbang'] : []);
        $baru = self::cleanDescriptorSet($in['descriptors'] ?? null, $in['descriptor'] ?? null);
        $sumberWajah = 'klien';
        if ($adaBukti) {
            // One proof per descriptor; the straight enrolment photo binds
            // the first proof.
            if (count($bukti) !== count($baru)) {
                throw new HrisError('bukti_wajah_tidak_valid', 'Jumlah bukti wajah harus sama dengan jumlah sidik yang didaftarkan.', 422);
            }
            $dariBukti = [];
            foreach (array_values($bukti) as $i => $satu) {
                if (! is_string($satu) || trim($satu) === '') {
                    throw new HrisError('bukti_wajah_tidak_valid', 'Bukti wajah tidak valid. Ambil ulang foto wajah.', 422);
                }
                $dariBukti[] = BuktiWajah::verifikasi($satu, $model, $i === 0 && is_string($in['foto'] ?? null) ? $in['foto'] : null);
            }
            $baru = $dariBukti;
            $sumberWajah = 'server';
        }
        foreach ($baru as $i => $satu) {
            foreach (array_slice($baru, $i + 1) as $lain) {
                $jarak = ($ambang['metric'] === 'euclidean'
                    ? FaceMatcher::euclidean($satu, $lain)
                    : FaceMatcher::cosineDistance($satu, $lain));
                if ($jarak > (float) $ambang['ambang']) {
                    throw new HrisError('validation_failed',
                        'Sidik wajah dalam satu pendaftaran tidak saling cocok. Ulangi dengan wajah yang sama.', 422);
                }
            }
        }

        // Duplicate check: EVERY new descriptor against EVERY other
        // enrolled person's set of the same model.
        foreach (HrisWajah::query()->where('status', 'AKTIF')->where('user_id', '!=', $uid)->get() as $other) {
            if ((string) $other->model !== $model || ! is_array($other->descriptor)) {
                continue;
            }
            foreach ($baru as $satu) {
                $m = FaceMatcher::match(array_values($other->descriptor), $satu, $ambang);
                if ($m['ok']) {
                    $this->audit->record($nama, 'wajah_duplikat_ditolak', 'hris_wajah', $uid,
                        ['model' => $model, 'skor' => $m['skor'], 'cocok_dengan' => (string) $other->user_id,
                            'sumber_wajah' => $sumberWajah]);
                    throw new HrisError('wajah_milik_orang_lain',
                        'Wajah ini cocok dengan data orang lain. Pendaftaran ditolak dan HR akan menindaklanjuti.', 409);
                }
            }
        }

        // The enrolment photo is HR's audit trail (A3): no photo, no face.
        if (! is_string($in['foto'] ?? null) || trim($in['foto']) === '') {
            throw new HrisError('validation_failed', 'Foto wajah wajib diambil dari kamera saat daftar.', 422);
        }

        // Re-enrolment after a reset: prune the old DIRESET rows first (the
        // UNIQUE user_id+status allows one AKTIF and one DIRESET row).
        HrisWajah::query()->where('user_id', $uid)->where('status', 'DIRESET')->delete();
        // A face of an older model (model switch) steps aside as DIRESET.
        HrisWajah::query()->where('user_id', $uid)->where('status', 'AKTIF')->update(['status' => 'DIRESET']);
        $fotoPath = self::storePhoto($in['foto']);
        // A multi-descriptor enrolment stores the set; a legacy single
        // enrolment keeps the flat shape (readers accept both, no migration).
        $tersimpan = count($baru) === 1 && ! array_key_exists('descriptors', $in) ? $baru[0] : $baru;
        $row = HrisWajah::query()->create([
            'user_id' => $uid, 'user_ulid' => null, 'model' => $model,
            'descriptor' => $tersimpan, 'foto_path' => $fotoPath,
            'consent_at' => now(), 'status' => 'AKTIF', 'dibuat_oleh' => mb_substr($nama, 0, 120),
        ]);
        $this->audit->record($nama, 'wajah_didaftarkan', 'hris_wajah', $uid,
            ['model' => $model, 'sumber_wajah' => $sumberWajah]);

        return $row;
    }

    /**
     * Complete your own face (W3): append one descriptor to your AKTIF set,
     * up to 3 total. Accepted only when its smallest distance to the stored
     * set is within the threshold (same model only) and it matches nobody
     * else's. Replacing a face still goes through the HR reset (A3).
     *
     * @return array{user_id:string,jumlah_descriptor:int}
     */
    public function tambahWajah(array $me, array $in): array
    {
        $uid = Teks::s($me['id'] ?? '');
        $nama = Teks::s($me['name'] ?? '');
        if ($uid === '') {
            throw new HrisError('unauthenticated', 'Login required.', 401);
        }
        $model = mb_substr(Teks::s($in['model'] ?? ''), 0, 64);
        if ($model === '') {
            throw new HrisError('validation_failed', 'Model wajah wajib diisi (mis. auraface-v1).', 422);
        }
        // Signed proof (S3): a valid `buktiWajah` replaces the client
        // descriptor. While the flag is on, a top-up without a proof is
        // refused before any other check.
        $bukti = is_string($in['buktiWajah'] ?? null) ? trim($in['buktiWajah']) : '';
        $sumberWajah = 'klien';
        if ($bukti !== '') {
            $descriptor = BuktiWajah::verifikasi($bukti, $model);
            $sumberWajah = 'server';
        } else {
            if (BuktiWajah::wajib()) {
                throw new HrisError('bukti_wajah_tidak_valid', 'Bukti wajah wajib disertakan. Ambil ulang foto wajah.', 422);
            }
            $descriptor = self::bersihkanSatu($in['descriptor'] ?? null);
        }
        $row = HrisWajah::query()->where('user_id', $uid)->where('status', 'AKTIF')->first();
        if (! $row || ! is_array($row->descriptor)) {
            throw new HrisError('not_found', 'Wajah belum terdaftar. Daftar dulu sebelum melengkapi.', 404);
        }
        if ((string) $row->model !== $model) {
            throw new HrisError('validation_failed', 'Model sidik baru harus sama dengan yang tersimpan.', 422);
        }
        $set = FaceMatcher::storedSet(array_values($row->descriptor)) ?? [];
        if (count($set) >= 3) {
            throw new HrisError('wajah_lengkap', 'Wajah sudah lengkap (3 sidik). Minta HR mereset untuk ganti wajah.', 409);
        }
        $peta = $this->settings->all()['wajahAmbang'] ?? null;
        $ambang = FaceMatcher::ambangUntuk($model, is_array($peta) ? $peta : []);
        $sendiri = FaceMatcher::match(array_values($row->descriptor), $descriptor, $ambang);
        if (! $sendiri['ok']) {
            throw new HrisError('wajah_tidak_cocok', 'Sidik baru tidak cocok dengan wajah yang tersimpan. Coba foto ulang.', 422);
        }
        foreach (HrisWajah::query()->where('status', 'AKTIF')->where('user_id', '!=', $uid)->get() as $other) {
            if ((string) $other->model !== $model || ! is_array($other->descriptor)) {
                continue;
            }
            $m = FaceMatcher::match(array_values($other->descriptor), $descriptor, $ambang);
            if ($m['ok']) {
                $this->audit->record($nama, 'wajah_duplikat_ditolak', 'hris_wajah', $uid,
                    ['model' => $model, 'skor' => $m['skor'], 'cocok_dengan' => (string) $other->user_id,
                        'sumber_wajah' => $sumberWajah]);
                throw new HrisError('wajah_milik_orang_lain',
                    'Wajah ini cocok dengan data orang lain. Penambahan ditolak dan HR akan menindaklanjuti.', 409);
            }
        }
        $set[] = $descriptor;
        $row->fill(['descriptor' => $set])->save();
        $this->audit->record($nama, 'wajah_dilengkapi', 'hris_wajah', $uid,
            ['model' => $model, 'jumlah_descriptor' => count($set), 'sumber_wajah' => $sumberWajah]);

        return ['user_id' => $uid, 'jumlah_descriptor' => count($set)];
    }

    /** HR reset: flip AKTIF to DIRESET so the person may enrol again. */
    public function resetFace(string $by, string $userId): bool
    {
        $userId = Teks::s($userId);
        $row = HrisWajah::query()->where('user_id', $userId)->where('status', 'AKTIF')->first();
        if (! $row) {
            return false;
        }
        // Keep a single DIRESET row: the UNIQUE user_id+status allows one.
        HrisWajah::query()->where('user_id', $userId)->where('status', 'DIRESET')->delete();
        self::deletePhoto($row->foto_path);
        $row->fill(['status' => 'DIRESET', 'descriptor' => null, 'foto_path' => null])->save();
        $this->audit->record($by, 'wajah_direset', 'hris_wajah', $userId, []);

        return true;
    }

    /** Enrolled faces WITHOUT descriptors — HR screen only (W5, W6). */
    public function listFaces(): array
    {
        $wajah = HrisWajah::query()->where('status', 'AKTIF')->orderBy('user_id')->get();
        $this->hangatkanNama($wajah->pluck('user_id')->all());
        // Fail counts first need the enrolled ids: the audit scan is narrowed
        // to those ref_ids (same 7-day window) instead of loading every
        // `wajah_dicek` row's data. Counts for other ref_ids never reach the
        // output, so the payload is unchanged.
        $gagal = [];
        $terdaftar = $wajah->pluck('user_id')->map(fn ($u) => (string) $u)->all();
        if ($terdaftar !== []) {
            $sejak = PunchRules::ms() - 7 * 24 * 3600 * 1000;
            foreach (HrisAudit::query()->where('aksi', 'wajah_dicek')->where('waktu', '>=', $sejak)
                ->whereIn('ref_id', $terdaftar)->get(['ref_id', 'data']) as $a) {
                $data = is_array($a->data) ? $a->data : [];
                if (array_key_exists('cocok', $data) && $data['cocok'] === false) {
                    $gagal[(string) $a->ref_id] = ($gagal[(string) $a->ref_id] ?? 0) + 1;
                }
            }
        }
        $out = [];
        foreach ($wajah as $r) {
            $set = is_array($r->descriptor) ? FaceMatcher::storedSet(array_values($r->descriptor)) : null;
            $dwId = HrisDwAkun::dwIdDari((string) $r->user_id);
            $out[] = ['user_id' => $r->user_id,
                'nama' => $dwId !== null ? $this->dwAbsen->nama($dwId) : $this->namaUser($r->user_id),
                'model' => $r->model,
                'consent_at' => $r->consent_at?->toIso8601String(),
                'dibuat_oleh' => $r->dibuat_oleh, 'ada_foto' => $r->foto_path ? true : false,
                'jumlah_descriptor' => $set === null ? 0 : count($set),
                'gagal_cek_7h' => $gagal[(string) $r->user_id] ?? 0,
                'version' => (int) $r->version];
        }

        return $out;
    }

    /**
     * Recent `wajah_dicek` rows for one person (W5) — HR only, newest first.
     *
     * @return array<int,array{waktu:int,skor:float|null,cocok:bool,model:string}>
     */
    public function cekLog(string $userId, int $limit = 10): array
    {
        $limit = max(1, min(50, $limit));
        $out = [];
        foreach (HrisAudit::query()->where('aksi', 'wajah_dicek')->where('ref_id', Teks::s($userId))
            ->orderByDesc('waktu')->orderByDesc('id')->limit($limit)->get() as $a) {
            $data = is_array($a->data) ? $a->data : [];
            $out[] = ['waktu' => (int) $a->waktu,
                'skor' => isset($data['skor']) && is_numeric($data['skor']) ? (float) $data['skor'] : null,
                'cocok' => ! empty($data['cocok']),
                'model' => (string) ($data['model'] ?? '')];
        }

        return $out;
    }

    /**
     * Score percentiles per model over the last 90 days of `wajah_dicek`
     * (W6) — HR only. Nearest-rank percentiles over numeric scores.
     *
     * Cached per WIB day: percentiles move slowly and feed only the HR
     * reference screen (no queue/status/score decision reads them), so one
     * 90-day scan a day replaces one per page view. Exact percentiles in SQL
     * would need JSON extraction + window functions in driver-locked raw SQL
     * while still scanning the same rows — the cache bounds the cost without
     * that fragility.
     *
     * @return array<string,array{n:int,p50:float,p90:float,p95:float,p99:float}>
     */
    public function kalibrasi(): array
    {
        $hari = PunchRules::tglWib(PunchRules::ms());

        return Cache::remember('hris:kalibrasi:v1:'.$hari, 26 * 3600, function (): array {
            $sejak = PunchRules::ms() - 90 * 24 * 3600 * 1000;
            $perModel = [];
            foreach (HrisAudit::query()->where('aksi', 'wajah_dicek')->where('waktu', '>=', $sejak)->get(['data']) as $a) {
                $data = is_array($a->data) ? $a->data : [];
                if (! isset($data['skor']) || ! is_numeric($data['skor'])) {
                    continue;
                }
                $model = (string) ($data['model'] ?? '');
                if ($model === '') {
                    continue;
                }
                $perModel[$model][] = (float) $data['skor'];
            }
            $out = [];
            foreach ($perModel as $model => $skor) {
                sort($skor);
                $n = count($skor);
                $persentil = fn (int $p): float => round($skor[max(0, (int) ceil($p / 100 * $n) - 1)], 4);
                $out[$model] = ['n' => $n, 'p50' => $persentil(50), 'p90' => $persentil(90),
                    'p95' => $persentil(95), 'p99' => $persentil(99)];
            }
            ksort($out);

            return $out;
        });
    }

    public function facePhotoPath(string $userId): ?string
    {
        $row = HrisWajah::query()->where('user_id', $userId)->where('status', 'AKTIF')->first();
        if (! $row || ! $row->foto_path) {
            return null;
        }
        $disk = Storage::disk('local');
        $key = 'hris-faces/'.$row->foto_path;

        return $disk->exists($key) ? $disk->path($key) : null;
    }

    // ---------------------------------------------------------------- punches
    //
    // The SUBJECT always comes from the token and the TIME from the server —
    // never from the request body or the phone clock.

    /** Whether a punch carries a face descriptor (the face read from its photo). */
    public static function adaWajah(mixed $descriptor): bool
    {
        if (! is_array($descriptor) || count($descriptor) < 32) {
            return false;
        }
        foreach ($descriptor as $v) {
            if (! is_numeric($v)) {
                return false;
            }
        }

        return true;
    }

    /** @param  array{id:string,name:string}  $me */
    public function recordPunch(array $me, array $in, ?int $nowMs = null): array
    {
        $set = $this->settings->all();
        $uid = Teks::s($me['id'] ?? '');
        $nama = Teks::s($me['name'] ?? '');
        if ($uid === '') {
            throw new HrisError('unauthenticated', 'Login required.', 401);
        }
        // #427 phase 2: a Pekerja Harian punches like staff once HR switched it on
        // (setting absenDw). While it is off the old refusal stands.
        $isDw = HrisDwAkun::dwIdDari($uid) !== null;
        if ($isDw) {
            $this->dwAbsen->pastikanMenyala($nowMs ?? PunchRules::ms());
        }
        $arah = strtoupper(Teks::s($in['arah'] ?? ''));
        if ($arah !== 'MASUK' && $arah !== 'PULANG') {
            throw new HrisError('validation_failed', 'Arah absen harus MASUK atau PULANG.', 422);
        }
        $now = $nowMs ?? PunchRules::ms();
        $lat = (float) ($in['lat'] ?? 0);
        $lng = (float) ($in['lng'] ?? 0);
        $akurasi = (int) ($in['akurasi'] ?? 0);

        $semuaLokasi = $this->locations(true);
        $dekat = ($lat || $lng) ? PunchRules::nearestLocation($lat, $lng, $semuaLokasi) : null;
        $dalamArea = $dekat
            ? PunchRules::dalamArea($dekat['jarak'], $dekat['lokasi']['radius'], $akurasi, (int) $set['akurasiMaks'])
            : false;
        if ($semuaLokasi === []) {
            // Not set up yet: calling everybody "outside" would queue the whole first day.
            $dalamArea = true;
        }

        $menit = PunchRules::menitWib($now);
        [$tgl, $shift] = $arah === 'MASUK' ? $this->jadwalUntukMasuk($uid, $now) : $this->jadwalUntukPulang($uid, $now);
        $shiftArr = is_array($shift) ? $shift : null;
        $adaShift = $shiftArr !== null && empty($shiftArr['libur']);
        // A DW with two assignments in one day keeps one MASUK/PULANG pair per
        // assignment: the unique index is per block, so the block is the
        // assignment's order of the day (there are no real block shifts).
        $urutanDw = $isDw && $shiftArr !== null ? max(1, (int) ($shiftArr['urutan'] ?? 1)) : 1;
        if ($arah === 'MASUK' && ! $isDw) {
            // A forgotten clock-out of an earlier work date locks clock-in
            // until it is closed (a PULANG correction counts once submitted).
            // Not for a DW: a forgotten clock-out is flagged (lupa_pulang),
            // never a lock, or one forgotten tap would block the next shift.
            $buka = $this->masukTerbuka($uid, $tgl, $now);
            if ($buka !== null) {
                throw new HrisError('belum_pulang', 'Kamu belum absen pulang untuk '.self::tglIndo($buka['tanggal_kerja'])
                    .' (masuk '.$buka['masuk_jam'].'). Absen pulang dulu sebelum absen masuk.', 409, $buka);
            }
        }
        $durasiKerja = $set['durasiKerja'] ?? ['default' => 540, 'orang' => []];

        // Block shifts (J4): a MASUK belongs to the block its time falls in
        // (the last block after midnight of yesterday's shift); a PULANG to
        // the block of the MASUK it closes (set below).
        $blokList = $shiftArr['blok'] ?? [];
        $blok = $blokList === [] ? $urutanDw
            : ($tgl !== PunchRules::tglWib($now) ? count($blokList) : PunchRules::blokUntuk($blokList, $menit));
        if ($blokList !== []) {
            // The block's own duration is the target, never a per-person override.
            $durasiKerja = ['default' => (int) ($durasiKerja['default'] ?? 540), 'orang' => []];
        }
        $telat = null;
        $target = null;
        $durasi = null;
        $pulangAwal = false;
        $kurang = 0;
        $luarWaktu = false;
        $dalamShift = false;
        $tanpaMasuk = false;
        $masuk = null;
        $masukDitolak = null;
        $alasanKru = mb_substr(trim(Teks::s($in['alasan'] ?? '')), 0, 255);
        $toleransi = (int) ($shiftArr['toleransi'] ?? $set['toleransiTelat']);
        $fleksibel = null;
        $telatJadwal = null;
        // #427 phase 3: a DW with no assignment punches anyway ("dadakan"); HRD
        // validates it later in its own queue (HrisDwDadakanService).
        $dadakan = $isDw && $shift === null;

        if ($arah === 'MASUK') {
            // VALID inside [mulai - awalMenit, selesai]; late inside the
            // shift stays VALID and is only stamped telat_menit.
            $jendela = $blokList !== [] ? $blokList[$blok - 1] : $shiftArr;
            if ($adaShift) {
                $dalamShift = PunchRules::masukDalamJendela($menit,
                    $jendela['mulai'], $jendela['selesai'], (int) $set['awalMenit']);
                $luarWaktu = ! $dalamShift;
                $telat = PunchRules::telatMenit($menit, $jendela['mulai'], $toleransi);
                // Flexible hours: the work counts from a MASUK outside the hours,
                // never queued for it. Late or far too early needs a note; a
                // normal early arrival does not.
                $fleksMenit = (int) ($shiftArr['fleksibel_menit'] ?? 0);
                if ($fleksMenit > 0 && PunchRules::diLuarJamMasuk($menit, $jendela['mulai'], $toleransi)) {
                    if ($alasanKru === '' && ($telat > 0 || $luarWaktu)) {
                        throw new HrisError('validation_failed',
                            'Absen di luar jam shift. Tulis catatan dulu, lalu kerja dihitung '
                            .self::durasiIndo($fleksMenit).' dari absen masuk.', 422);
                    }
                    $fleksibel = $fleksMenit;
                    $telatJadwal = $telat;
                    $telat = 0;
                    $luarWaktu = false;
                    $dalamShift = true;
                }
            }
            $target = $fleksibel ?? PunchRules::targetDurasiMenit(
                $shiftArr['sumber'] ?? null, $jendela['mulai'] ?? '', $jendela['selesai'] ?? '',
                $durasiKerja, $uid);
        } else {
            $masuk = HrisKetukan::query()
                ->where('user_id', $uid)->where('arah', 'MASUK')->where('status', '!=', 'DITOLAK')
                ->where('waktu', '>=', $now - 18 * 3600 * 1000)
                ->orderByDesc('waktu')->first();
            if ($masuk !== null && $blokList !== []) {
                // J4: once a block is closed, a PULANG in a later block does
                // not overwrite it — that later block simply had no MASUK.
                $blokJam = PunchRules::blokUntuk($blokList, $menit);
                if ($blokJam > (int) $masuk->blok && HrisKetukan::query()->where('user_id', $uid)
                    ->where('tanggal_kerja', $masuk->tanggal_kerja)->where('arah', 'PULANG')
                    ->where('blok', (int) $masuk->blok)->exists()) {
                    $masuk = null;
                    $blok = $blokJam;
                }
            }
            if ($masuk === null) {
                $tanpaMasuk = true;
            } else {
                $blok = max(1, (int) $masuk->blok);
                $tgl = PunchRules::workDateForPulang(self::tglDari($masuk->tanggal_kerja), PunchRules::tglWib($now));
                if ($isDw) {
                    // The PULANG belongs to the assignment its MASUK was made for.
                    $ajuanMasuk = is_array($masuk->info) ? (string) ($masuk->info['ajuan_id'] ?? '') : '';
                    // A MASUK with no assignment was a dadakan one: so is its PULANG.
                    $dadakan = $dadakan || $ajuanMasuk === '';
                    if ($ajuanMasuk !== '') {
                        $shift = $this->shiftFor($uid, $tgl, null, $ajuanMasuk);
                        $shiftArr = is_array($shift) ? $shift : null;
                        $adaShift = $shiftArr !== null;
                    }
                }
                // The goal comes from the MASUK row's shift snapshot, never
                // a re-read: a roster edited mid-day must not move it.
                $tujuan = PunchRules::tujuanPulang(['waktu' => (int) $masuk->waktu, 'tanggal_kerja' => $tgl,
                    'shift_sumber' => (string) $masuk->shift_sumber, 'shift_mulai' => (string) $masuk->shift_mulai,
                    'shift_selesai' => (string) $masuk->shift_selesai,
                    'fleksibel_menit' => self::fleksibelDari($masuk)], $durasiKerja, $uid);
                $target = $tujuan['target_menit'];
                $durasi = (int) floor(($now - (int) $masuk->waktu) / 60000);
                $nilai = PunchRules::nilaiPulangPada($now, $tujuan['boleh_pulang_ms'], (int) $set['pulangLewatMenit']);
                $luarWaktu = $nilai['terlambat'];
                $dalamShift = ! $nilai['terlambat'];
                $pulangAwal = $nilai['pulang_awal'];
                $kurang = $nilai['kurang_menit'];
            }
        }

        if ($isDw && ! $dadakan) {
            // Switch on and the divisi of the assignment allowed. A dadakan punch
            // has no assignment and so no divisi: the divisi list does not limit it.
            $this->dwAbsen->pastikanBoleh($now, $shiftArr);
        }

        // A PULANG already decided by HR is final for the crew: only a
        // correction can change it. Checked before any photo is stored.
        if ($arah === 'PULANG') {
            $lama = HrisKetukan::query()->where('user_id', $uid)
                ->where('tanggal_kerja', $tgl)->where('arah', 'PULANG')->where('blok', $blok)->first();
            if ($lama !== null && ((int) $lama->diputus_at > 0 || trim((string) $lama->diputus_oleh) !== '')) {
                throw new HrisError('sudah_diputus',
                    'Clock out tanggal ini sudah diputus HR. Ajukan koreksi absen kalau perlu diubah.', 409);
            }
        }

        // ALWAYS matched, even when no descriptor was sent: skipping the check
        // for a missing descriptor lets anyone through as "unenrolled".
        $stored = $this->storedFace($uid);
        $probeModel = mb_substr(Teks::s($in['model'] ?? ''), 0, 64);
        // Signed proof (S3): a valid `buktiWajah` replaces the client
        // descriptor (bound to the request model and photo). While the flag
        // is on, a punch without a proof ignores the client descriptor, so
        // it queues like a face mismatch instead of validating.
        $bukti = is_string($in['buktiWajah'] ?? null) ? trim($in['buktiWajah']) : '';
        if ($bukti !== '') {
            $in['descriptor'] = BuktiWajah::verifikasi($bukti, $probeModel,
                is_string($in['foto'] ?? null) ? $in['foto'] : null);
        } elseif (BuktiWajah::wajib()) {
            $in['descriptor'] = null;
        }
        // No readable face, no punch (owner, Dec 2026): refused before any
        // photo is stored, so it never reaches the HR queue.
        if (config('hris.wajah_wajib_absen', true) && ! self::adaWajah($in['descriptor'] ?? null)) {
            throw new HrisError('wajah_tidak_terbaca',
                'Wajah tidak terbaca di foto. Hadap kamera di tempat terang lalu foto ulang.', 422);
        }
        if ($stored && $probeModel !== '' && $stored['model'] !== '' && $stored['model'] !== $probeModel) {
            // A descriptor of another model proves nothing either way.
            $w = ['skor' => null, 'ok' => false, 'terdaftar' => true];
        } else {
            $ambang = FaceMatcher::ambangUntuk($stored['model'] ?? $probeModel,
                is_array($set['wajahAmbang'] ?? null) ? $set['wajahAmbang'] : []);
            $w = FaceMatcher::match($stored['descriptor'] ?? null, $in['descriptor'] ?? null, $ambang);
            if ($w['ok'] && $w['skor'] !== null) {
                $w = $this->cekOrangLain($uid, $stored['model'] ?? $probeModel, $in['descriptor'], $w, $ambang);
            }
        }
        // Whoever was never enrolled always queues WAJAH_KOSONG (A18): the
        // punch screen locks until Daftar Wajah, and the server never lets a
        // stranger through as "unenrolled".
        $wajahHalangi = $w['terdaftar'] ? ! $w['ok'] : true;

        $alasan = PunchRules::tentukanAlasan($dalamArea, $shift,
            $wajahHalangi, $w['terdaftar'], $tanpaMasuk, (bool) $set['tanpaShiftBoleh'], $luarWaktu);
        if ($dadakan && $alasan === '') {
            // Never VALID at once (setting tanpaShiftBoleh): HRD decides every dadakan punch.
            $alasan = 'TANPA_SHIFT';
        }
        $status = $alasan === '' ? 'VALID' : 'MENUNGGU';
        if ($status === 'MENUNGGU' && $alasanKru === '') {
            throw new HrisError('validation_failed',
                'Absen ini di luar ketentuan, jadi harus disertai alasan untuk diajukan.', 422);
        }

        // MASUK: the first one wins. A second MASUK is no error — the crew
        // member tapping twice on a slow signal just needs to be told.
        if ($arah === 'MASUK') {
            $ada = HrisKetukan::query()->where('user_id', $uid)
                ->where('tanggal_kerja', $tgl)->where('arah', 'MASUK')->where('blok', $blok)->first();
            if ($ada && $ada->status !== 'DITOLAK') {
                return ['duplikat' => true, 'punch' => $this->shape($ada), 'wajahTerdaftar' => $w['terdaftar']];
            }
            // A rejected MASUK is retried in place (the unique index keeps
            // one row per date+block).
            $masukDitolak = $ada;
        }

        // Suspicion flags (A16): computed now, stored in info, never a queue
        // reason. A PULANG overwrite excludes the row it replaces (the same
        // submission being corrected is not "the previous punch").
        $gantiId = $masukDitolak?->id;
        if ($arah === 'PULANG') {
            $gantiId = HrisKetukan::query()->where('user_id', $uid)
                ->where('tanggal_kerja', $tgl)->where('arah', 'PULANG')->where('blok', $blok)->value('id');
        }
        $curiga = $this->tandaCurigaUntuk($uid, $now, $lat, $lng, $akurasi, $dekat,
            $gantiId !== null ? (string) $gantiId : null);

        $data = [
            'user_id' => $uid, 'user_ulid' => null, 'tanggal_kerja' => $tgl, 'arah' => $arah,
            'blok' => $blok, 'waktu' => $now, 'lat' => $lat, 'lng' => $lng, 'akurasi_m' => (int) ($in['akurasi'] ?? 0),
            'lokasi_id' => $dekat ? $dekat['lokasi']['id'] : null,
            'jarak_m' => $dekat ? $dekat['jarak'] : -1, 'dalam_area' => $dalamArea,
            'shift_kode' => is_array($shift) ? mb_substr((string) $shift['kode'], 0, 32) : '',
            // A block shift snapshots its block's hours: the target and
            // lateness of each block are read back from these.
            'shift_mulai' => is_array($shift) ? (string) ($blokList[$blok - 1]['mulai'] ?? $shift['mulai']) : '',
            'shift_selesai' => is_array($shift) ? (string) ($blokList[$blok - 1]['selesai'] ?? $shift['selesai']) : '',
            'lintas_hari' => is_array($shift) ? ($blokList !== []
                ? $blokList[$blok - 1]['selesai'] <= $blokList[$blok - 1]['mulai'] : (bool) $shift['lintas_hari']) : false,
            // NONE = genuinely unscheduled, TAK_TERBACA = the roster could not
            // be read then. The difference is only asked about months later,
            // and nothing else stores the answer.
            'shift_sumber' => is_array($shift) ? (string) $shift['sumber'] : ($shift === false ? 'TAK_TERBACA' : 'NONE'),
            'dalam_shift' => $dalamShift,
            'skor_wajah' => isset($w['skor']) && $w['skor'] !== null ? min(9.9999, max(0.0, (float) $w['skor'])) : null,
            'wajah_model' => $probeModel !== '' ? $probeModel : ($stored['model'] ?? ''),
            'wajah_ok' => (bool) $w['ok'],
            'foto_path' => self::storePhoto($in['foto'] ?? null),
            'status' => $status, 'alasan_antrean' => $alasan === '' ? null : [$alasan],
            'alasan_kru' => $alasanKru,
        ];
        if ($this->kolomInfoAda()) {
            // The info column is new: servers whose owner has not applied the
            // migration yet read live values through shape() instead.
            $data['info'] = [
                'telat_menit' => $telat,
                'pulang_awal' => $pulangAwal,
                'kurang_menit' => $kurang,
                'target_menit' => $target,
                'durasi_menit' => $durasi,
                'jumlah_blok' => count($blokList),
                'curiga' => $curiga,
            ];
            if ($arah === 'MASUK' && $adaShift) {
                // Snapshot of the rule used, so a later change of the shift or
                // the setting never rewrites an old day.
                $data['info']['toleransi_menit'] = $toleransi;
                if ($fleksibel !== null) {
                    $data['info']['fleksibel_menit'] = $fleksibel;
                    $data['info']['telat_jadwal'] = $telatJadwal;
                }
            }
            if ($isDw) {
                $info = $data['info'];
                $data['info'] = $info + ($dadakan
                    ? ['ajuan_id' => null, 'divisi' => '', 'posisi' => '', 'dadakan' => true]
                    : ['ajuan_id' => $shiftArr['ajuan_id'] ?? null,
                        'divisi' => $shiftArr['divisi'] ?? '', 'posisi' => $shiftArr['posisi'] ?? '']);
            }
        }
        if ($arah === 'PULANG') {
            // The last one wins — and a new punch is a new submission, so a
            // previous decision trail is cleared with it.
            $row = HrisKetukan::query()->where('user_id', $uid)
                ->where('tanggal_kerja', $tgl)->where('arah', 'PULANG')->where('blok', $blok)->first();
            if ($row) {
                $row = self::timpaKetukan($row, $data);
            } else {
                try {
                    $row = HrisKetukan::query()->create($data);
                } catch (QueryException $e) {
                    // Two PULANG taps landing together: UNIQUE(user, date,
                    // arah) lets one in; the other overwrites it like any
                    // repeat instead of answering 500.
                    $row = HrisKetukan::query()->where('user_id', $uid)
                        ->where('tanggal_kerja', $tgl)->where('arah', 'PULANG')->where('blok', $blok)->first();
                    if (! $row) {
                        self::deletePhoto($data['foto_path'] ?? null);
                        throw $e;
                    }
                    $row = self::timpaKetukan($row, $data);
                }
            }
        } elseif ($masukDitolak !== null) {
            $row = self::timpaKetukan($masukDitolak, $data);
        } else {
            try {
                $row = HrisKetukan::query()->create($data);
            } catch (QueryException $e) {
                // Two MASUK taps landing together: UNIQUE(user, date, arah)
                // lets one in; the other gets the same answer as any repeat.
                $ada = HrisKetukan::query()->where('user_id', $uid)
                    ->where('tanggal_kerja', $tgl)->where('arah', 'MASUK')->where('blok', $blok)->first();
                if (! $ada) {
                    throw $e;
                }
                self::deletePhoto($data['foto_path']);

                return ['duplikat' => true, 'punch' => $this->shape($ada), 'wajahTerdaftar' => $w['terdaftar']];
            }
        }

        if ($arah === 'PULANG' && $masuk !== null) {
            self::nilaiMasukFleksibel($masuk, $pulangAwal);
        }
        if ($arah === 'MASUK' && $blok > 1 && ! $isDw) {
            $this->tandaiPulangTerlewat($uid, $tgl, $blok - 1);
        }
        $row = $row->fresh();
        if ($isDw) {
            // Pay follows the punch: a VALID MASUK sets the assignment's kehadiran.
            $this->dwAbsen->tandaiMasuk($row);
        }

        return ['duplikat' => false, 'punch' => $this->shape($row), 'wajahTerdaftar' => $w['terdaftar']];
    }

    /**
     * J4: the next block started while the previous one was never closed.
     * The MASUK of that block keeps its status; it is only flagged.
     */
    private function tandaiPulangTerlewat(string $uid, string $tgl, int $blok): void
    {
        if (! $this->kolomInfoAda()) {
            return;
        }
        $base = HrisKetukan::query()->where('user_id', $uid)->where('tanggal_kerja', $tgl)->where('blok', $blok);
        $masuk = (clone $base)->where('arah', 'MASUK')->first();
        if ($masuk && ! (clone $base)->where('arah', 'PULANG')->exists()) {
            $masuk->info = ['pulang_terlewat' => true] + (is_array($masuk->info) ? $masuk->info : []);
            $masuk->save();
        }
    }

    /**
     * Pre-send face check (A19, W5): {terdaftar, cocok}, no score served.
     * Every check writes a `wajah_dicek` audit row {skor, cocok, model} —
     * no photo, no descriptor. Rate-limited per user by the caller, and the
     * 429 answer never reaches (never audits) here.
     *
     * @return array{terdaftar:bool,cocok:bool}
     */
    public function cekWajah(array $me, array $in): array
    {
        $uid = Teks::s($me['id'] ?? '');
        if ($uid === '') {
            throw new HrisError('unauthenticated', 'Login required.', 401);
        }
        $model = mb_substr(Teks::s($in['model'] ?? ''), 0, 64);
        if ($model === '') {
            throw new HrisError('validation_failed', 'Model wajah wajib diisi (mis. auraface-v1).', 422);
        }
        // Signed proof (S3): a valid `buktiWajah` replaces the client
        // descriptor. While the flag is on, a check without a proof is
        // refused before any other check.
        $bukti = is_string($in['buktiWajah'] ?? null) ? trim($in['buktiWajah']) : '';
        $sumberWajah = 'klien';
        if ($bukti !== '') {
            $descriptor = BuktiWajah::verifikasi($bukti, $model);
            $sumberWajah = 'server';
        } else {
            if (BuktiWajah::wajib()) {
                throw new HrisError('bukti_wajah_tidak_valid', 'Bukti wajah wajib disertakan. Ambil ulang foto wajah.', 422);
            }
            $descriptor = self::cleanDescriptor($in['descriptor'] ?? null);
        }
        $stored = $this->storedFace($uid);
        if ($stored === null) {
            $this->audit->record(Teks::s($me['name'] ?? ''), 'wajah_dicek', 'hris_wajah', $uid,
                ['skor' => null, 'cocok' => false, 'model' => $model, 'sumber_wajah' => 'tanpa']);

            return ['terdaftar' => false, 'cocok' => false];
        }
        if ($stored['model'] !== '' && $stored['model'] !== $model) {
            // A descriptor of another model proves nothing either way.
            $this->audit->record(Teks::s($me['name'] ?? ''), 'wajah_dicek', 'hris_wajah', $uid,
                ['skor' => null, 'cocok' => false, 'model' => $model, 'sumber_wajah' => 'tanpa']);

            return ['terdaftar' => true, 'cocok' => false];
        }
        $set = $this->settings->all();
        $ambang = FaceMatcher::ambangUntuk($stored['model'] !== '' ? $stored['model'] : $model,
            is_array($set['wajahAmbang'] ?? null) ? $set['wajahAmbang'] : []);
        $m = FaceMatcher::match($stored['descriptor'], $descriptor, $ambang);
        $this->audit->record(Teks::s($me['name'] ?? ''), 'wajah_dicek', 'hris_wajah', $uid,
            ['skor' => $m['skor'], 'cocok' => $m['ok'], 'model' => $model, 'sumber_wajah' => $sumberWajah]);

        return ['terdaftar' => true, 'cocok' => $m['ok']];
    }

    /** Whether hris_ketukan.info exists (read-only information_schema check, cached per request). */
    private ?bool $kolomInfo = null;

    private function kolomInfoAda(): bool
    {
        if ($this->kolomInfo !== null) {
            return $this->kolomInfo;
        }
        try {
            $ada = HrisKetukan::query()->getConnection()->selectOne(
                'SELECT COUNT(*) c FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?',
                ['hris_ketukan', 'info']);

            return $this->kolomInfo = ((int) ($ada->c ?? 0)) > 0;
        } catch (\Throwable) {
            return $this->kolomInfo = false;
        }
    }

    /**
     * Suspicion inputs from the database for one punch (A16): the person's
     * previous punch and whether another user sent the same point within
     * ±5 minutes.
     *
     * @param  array{lokasi:array,jarak:int}|null  $dekat
     * @return array<int,string>
     */
    private function tandaCurigaUntuk(string $uid, int $now, float $lat, float $lng, int $akurasi, ?array $dekat, ?string $kecualiId): array
    {
        $sebelum = HrisKetukan::query()->where('user_id', $uid)->where('waktu', '<', $now)
            ->when($kecualiId !== null, fn ($q) => $q->where('id', '!=', $kecualiId))
            ->orderByDesc('waktu')->first();
        $kembar = HrisKetukan::query()->where('user_id', '!=', $uid)
            ->whereRaw('ABS(`lat` - ?) < 0.000000001', [$lat])
            ->whereRaw('ABS(`lng` - ?) < 0.000000001', [$lng])
            ->where('waktu', '>=', $now - 5 * 60 * 1000)
            ->where('waktu', '<=', $now + 5 * 60 * 1000)
            ->exists();

        return PunchRules::tandaCuriga($lat, $lng, $akurasi,
            $dekat ? ['lat' => (float) $dekat['lokasi']['lat'], 'lng' => (float) $dekat['lokasi']['lng']] : null,
            $sebelum ? ['lat' => (float) $sebelum->lat, 'lng' => (float) $sebelum->lng] : null,
            $kembar);
    }

    /**
     * Punch metrics for shape(): the stored info row, or recomputed live
     * with pure PunchRules helpers when the row (or the server) predates
     * the info column — with curiga [] since flags need punch-time context.
     */
    private function infoUntuk(HrisKetukan $r): array
    {
        $tersimpan = $r->getAttribute('info');
        if (is_array($tersimpan) && $tersimpan !== []) {
            return $tersimpan;
        }

        return $this->hitungInfoLive($r);
    }

    private function hitungInfoLive(HrisKetukan $r): array
    {
        $set = $this->settings->all();
        $kerja = $set['durasiKerja'] ?? ['default' => 540, 'orang' => []];
        if ($r->arah === 'PULANG') {
            $masuk = $this->masukUntuk($r);
            if ($masuk === null) {
                return ['telat_menit' => null, 'pulang_awal' => false, 'kurang_menit' => 0,
                    'target_menit' => null, 'durasi_menit' => null, 'curiga' => []];
            }
            $tujuan = PunchRules::tujuanPulang($masuk, $kerja, (string) $r->user_id);
            $target = $tujuan['target_menit'];
            $durasi = (int) floor(((int) $r->waktu - $masuk['waktu']) / 60000);
            $nilai = PunchRules::nilaiPulangPada((int) $r->waktu, $tujuan['boleh_pulang_ms'], (int) $set['pulangLewatMenit']);

            return ['telat_menit' => null, 'pulang_awal' => $nilai['pulang_awal'],
                'kurang_menit' => $nilai['kurang_menit'],
                'target_menit' => $target, 'durasi_menit' => $durasi, 'curiga' => []];
        }
        $telat = PunchRules::jamKeMenit($r->shift_mulai) >= 0
            ? PunchRules::telatMenit(PunchRules::menitWib((int) $r->waktu), $r->shift_mulai, (int) $set['toleransiTelat'])
            : null;
        $target = PunchRules::targetDurasiMenit(
            $r->shift_sumber !== '' ? $r->shift_sumber : null,
            $r->shift_mulai, $r->shift_selesai, $kerja, (string) $r->user_id);

        return ['telat_menit' => $telat, 'pulang_awal' => false, 'kurang_menit' => 0,
            'target_menit' => $target, 'durasi_menit' => null, 'curiga' => []];
    }

    /**
     * HR decides a queued punch. Only while still MENUNGGU with the version
     * the decider saw: two HR staff opening the queue together must be TOLD
     * the second decision landed on an already-decided row.
     *
     * @return array{ok:bool,error?:string,current?:int}
     */
    public function decide(string $id, string $status, string $nota, string $by, int $berubah): array
    {
        $status = strtoupper(Teks::s($status));
        if ($status !== 'VALID' && $status !== 'DITOLAK') {
            throw new HrisError('validation_failed', 'Keputusan hanya boleh VALID atau DITOLAK.', 422);
        }
        $row = HrisKetukan::query()->find(Teks::s($id));
        if (! $row || $row->status !== 'MENUNGGU') {
            return ['ok' => false, 'error' => 'already_decided'];
        }
        if ((int) $row->version !== $berubah) {
            return ['ok' => false, 'error' => 'konflik', 'current' => (int) $row->version];
        }
        $row->fill(['status' => $status, 'diputus_oleh' => mb_substr($by, 0, 120),
            'diputus_at' => PunchRules::ms(), 'nota' => mb_substr(Teks::s($nota), 0, 255)])->save();
        $this->audit->record($by, 'ketukan_diputus', 'hris_ketukan', $row->id,
            ['status' => $status, 'user_id' => $row->user_id]);
        // A DW MASUK that HR approved counts as attendance, like one that was VALID at once.
        $this->dwAbsen->tandaiMasuk($row->fresh());

        return ['ok' => true];
    }

    /** @param  array<int,string>|null  $userIds  null = everyone */
    public function punches(?array $userIds, string $dari, string $sampai, bool $denganCuriga = false): array
    {
        $dari = PunchRules::tglValid($dari);
        $sampai = PunchRules::tglValid($sampai);
        if ($dari === '' || $sampai === '') {
            throw new HrisError('validation_failed', 'Perlu from & to (YYYY-MM-DD).', 422);
        }
        if ($sampai < $dari) {
            [$dari, $sampai] = [$sampai, $dari];
        }
        $q = HrisKetukan::query()->whereBetween('tanggal_kerja', [$dari, $sampai])->orderBy('tanggal_kerja')->orderBy('waktu');
        if ($userIds !== null) {
            $q->whereIn('user_id', $userIds === [] ? ['__tidak_ada__'] : $userIds);
        }
        $rows = $q->get();
        $this->hangatkanNama($rows->pluck('user_id')->all());
        $this->siapkanMasuk($userIds, $dari, $sampai);
        $out = [];
        try {
            foreach ($rows as $r) {
                $out[] = $this->shape($r, $denganCuriga);
            }
        } finally {
            $this->masukSiap = null;
        }

        return ['dari' => $dari, 'sampai' => $sampai, 'ketukan' => $out];
    }

    /**
     * Monthly attendance log for one user (the Riwayat screen): one row per
     * calendar day with that day's punches, roster shift and public holiday,
     * plus the Talenta-style summary. Only VALID punches count; MENUNGGU rows
     * are reported but never counted; DITOLAK rows are ignored entirely.
     *
     * @return array{bulan:string,dari:string,sampai:string,hari:array<int,array<string,mixed>>,ringkasan:array<string,int>,rosterTakTerbaca:bool,lokasi:array<int,array<string,mixed>>}
     */
    public function riwayat(string $userId, string $bulan, bool $denganCuriga = false): array
    {
        $userId = Teks::s($userId);
        if ($userId === '') {
            throw new HrisError('validation_failed', 'User tidak dikenal.', 422);
        }
        if (preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $bulan) !== 1) {
            throw new HrisError('validation_failed', 'Bulan harus YYYY-MM.', 422);
        }
        $dari = $bulan.'-01';
        $sampai = date('Y-m-t', strtotime($dari));
        $kini = PunchRules::tglWib(PunchRules::ms());

        $perTgl = [];
        foreach (HrisKetukan::query()->where('user_id', $userId)
            ->whereBetween('tanggal_kerja', [$dari, $sampai])
            ->orderBy('waktu')->get() as $r) {
            $perTgl[$r->tanggal_kerja][] = $r;
        }
        try {
            $kal = [];
            $kantor = null;
            foreach ($this->kalender->list($dari, $sampai) as $h) {
                // Cuti bersama is a day off for office staff only; shift crew
                // work it as a normal day (absen/terjadwal as usual).
                if (($h['jenis'] ?? '') === HrisKalender::CUTI_BERSAMA) {
                    $kantor ??= (string) (HrisKaryawan::query()->with('divisi')
                        ->where('user_id', $userId)->first()?->divisi?->jenis ?? '') === 'kantor';
                    if (! $kantor) {
                        continue;
                    }
                }
                $kal[(string) ($h['tanggal'] ?? '')] = $h;
            }
        } catch (\Throwable) {
            $kal = [];
        }

        $hari = [];
        $rosterTakTerbaca = false;
        // ONE roster range for the whole month (was one shiftFor per day).
        $petaShift = $this->petaShiftSebulan($userId, $dari, $sampai);
        $ringkas = ['terlambat' => 0, 'pulang_awal' => 0, 'absen' => 0,
            'tidak_clock_in' => 0, 'hadir' => 0, 'menunggu' => 0, 'terjadwal' => 0];

        for ($tgl = $dari; $tgl <= $sampai; $tgl = date('Y-m-d', strtotime($tgl.' +1 day'))) {
            $daftar = $perTgl[$tgl] ?? [];
            $masuk = $this->bentukRiwayat($daftar, 'MASUK', $denganCuriga);
            $pulang = $this->bentukRiwayat($daftar, 'PULANG', $denganCuriga);
            $libur = $kal[$tgl] ?? null;
            $shift = $petaShift === false ? false : ($petaShift[$tgl] ?? null);
            if ($shift === false) {
                $rosterTakTerbaca = true;
                $shift = null;
            }
            $jenis = 'tanpa-jadwal';
            if ($tgl > $kini) {
                $jenis = 'masa-depan';
            } elseif ($masuk !== null || $pulang !== null) {
                $jenis = 'kerja';
            } elseif ($libur !== null) {
                $jenis = 'libur-umum';
            } elseif (is_array($shift)) {
                $kode = strtoupper((string) ($shift['kode'] ?? ''));
                if ($kode === 'CUTI') {
                    $jenis = 'cuti';
                } elseif ($kode === 'IZIN') {
                    $jenis = 'izin';
                } elseif ($kode === 'OFF' || $kode === '') {
                    $jenis = 'off';
                } elseif (! empty($shift['libur'])) {
                    $jenis = 'libur-jadwal';
                } elseif ($tgl === $kini) {
                    $jenis = 'tak-diketahui';
                } else {
                    $jenis = 'absen';
                }
            } elseif ($rosterTakTerbaca) {
                $jenis = 'tak-diketahui';
            }
            if ($jenis !== 'masa-depan') {
                if ($masuk !== null && ($masuk['status'] ?? '') === 'VALID') {
                    $ringkas['hadir']++;
                    if ((int) ($masuk['telat_menit'] ?? 0) > 0) {
                        $ringkas['terlambat']++;
                    }
                }
                if ($pulang !== null && ($pulang['status'] ?? '') === 'VALID' && ! empty($pulang['pulang_awal'])) {
                    $ringkas['pulang_awal']++;
                }
                if ((($masuk['status'] ?? '') === 'MENUNGGU') || (($pulang['status'] ?? '') === 'MENUNGGU')) {
                    $ringkas['menunggu']++;
                }
                if ($jenis === 'absen') {
                    $ringkas['absen']++;
                }
                if (is_array($shift)) {
                    $kode = strtoupper((string) ($shift['kode'] ?? ''));
                    if ($kode !== '' && ! in_array($kode, ['OFF', 'CUTI', 'IZIN'], true) && empty($shift['libur'])) {
                        $ringkas['terjadwal']++;
                    }
                }
                if ($tgl !== $kini && (($masuk !== null) !== ($pulang !== null))) {
                    $ringkas['tidak_clock_in']++;
                }
            }
            $hari[] = ['tanggal' => $tgl, 'jenis' => $jenis, 'masuk' => $masuk,
                'pulang' => $pulang, 'tanpaMasuk' => $masuk === null && $pulang !== null,
                'kalender' => $libur, 'shift' => $shift];
        }

        return ['bulan' => $bulan, 'dari' => $dari, 'sampai' => $sampai,
            'hari' => $hari, 'ringkasan' => $ringkas,
            'rosterTakTerbaca' => $rosterTakTerbaca, 'lokasi' => $this->locations(true)];
    }

    /** Latest non-DITOLAK punch of one direction, shaped for the client. */
    private function bentukRiwayat(array $daftar, string $arah, bool $denganCuriga): ?array
    {
        $best = null;
        foreach ($daftar as $r) {
            if ($r->arah !== $arah || $r->status === 'DITOLAK') {
                continue;
            }
            if ($best === null || (int) $r->waktu > (int) $best->waktu) {
                $best = $r;
            }
        }

        return $best === null ? null : $this->shape($best, $denganCuriga);
    }

    /**
     * Keep the dadakan punches of a DW (no assignment) out of the generic
     * punch queue: HRD decides them only in the dadakan queue, so nobody
     * approves one twice. Without the `info` column no DW punch has an assignment link.
     *
     * @param  Builder<HrisKetukan>  $q
     */
    private function tanpaDadakan($q): void
    {
        if ($this->kolomInfoAda()) {
            $q->whereRaw("NOT (`user_id` LIKE 'dw:%' AND COALESCE(JSON_UNQUOTE(JSON_EXTRACT(`info`, '$.ajuan_id')), '') IN ('', 'null'))");
        }
    }

    /** Queued punches, longest-waiting first. @param  array<int,string>|null  $userIds */
    public function queue(?array $userIds, bool $denganCuriga = false): array
    {
        $q = HrisKetukan::query()->where('status', 'MENUNGGU')->orderBy('waktu')->limit(500);
        $this->tanpaDadakan($q);
        if ($userIds !== null) {
            $q->whereIn('user_id', $userIds === [] ? ['__tidak_ada__'] : $userIds);
        }
        $out = [];
        foreach ($q->get() as $r) {
            $out[] = $this->shape($r, $denganCuriga);
        }

        return $out;
    }

    /**
     * How many items queue() would return for the same scope: the same
     * MENUNGGU filter and the same 500-row cap, counted in SQL.
     *
     * @param  array<int,string>|null  $userIds
     */
    public function hitungQueue(?array $userIds): int
    {
        $q = HrisKetukan::query()->where('status', 'MENUNGGU');
        $this->tanpaDadakan($q);
        if ($userIds !== null) {
            $q->whereIn('user_id', $userIds === [] ? ['__tidak_ada__'] : $userIds);
        }

        return min(500, $q->count());
    }

    public function punchPhotoPath(string $id): ?string
    {
        $row = HrisKetukan::query()->find(Teks::s($id));
        if (! $row || ! $row->foto_path) {
            return null;
        }
        $disk = Storage::disk('local');
        $key = 'hris-faces/'.$row->foto_path;

        return $disk->exists($key) ? $disk->path($key) : null;
    }

    /** Work minutes counted from this MASUK (flexible hours), or null. */
    public static function fleksibelDari(HrisKetukan $masuk): ?int
    {
        $menit = is_array($masuk->info) ? (int) ($masuk->info['fleksibel_menit'] ?? 0) : 0;

        return $menit > 0 ? $menit : null;
    }

    /**
     * A flexible MASUK counts as on time only while its hours are fulfilled:
     * leaving early brings back the lateness against the shift start, and a
     * later PULANG that completes the hours clears it again.
     */
    public static function nilaiMasukFleksibel(HrisKetukan $masuk, bool $pulangAwal): void
    {
        if (self::fleksibelDari($masuk) === null) {
            return;
        }
        $info = $masuk->info;
        $telat = $pulangAwal ? (int) ($info['telat_jadwal'] ?? 0) : 0;
        if ((int) ($info['telat_menit'] ?? 0) !== $telat) {
            $masuk->info = ['telat_menit' => $telat] + $info;
            $masuk->save();
        }
    }

    /** "9 jam" or "8 jam 30 menit". */
    private static function durasiIndo(int $menit): string
    {
        $sisa = $menit % 60;

        return trim(intdiv($menit, 60).' jam'.($sisa > 0 ? ' '.$sisa.' menit' : ''));
    }

    /** The one-call punch-screen bootstrap: shift, today's punches, locations, server time. */
    public function meToday(array $me): array
    {
        $uid = Teks::s($me['id'] ?? '');
        $now = PunchRules::ms();
        [$tgl, $shift] = $this->jadwalLayar($uid, $now);
        $semua = HrisKetukan::query()->where('user_id', $uid)->where('tanggal_kerja', $tgl)
            ->orderBy('waktu')->get()->map(fn ($r) => $this->shape($r))->values()->all();
        $blokList = is_array($shift) ? ($shift['blok'] ?? []) : [];
        // The block on screen (J4): one still open (MASUK without PULANG)
        // stays current; otherwise the block the clock is in (the last one
        // after midnight of yesterday's shift).
        $isDw = HrisDwAkun::dwIdDari($uid) !== null;
        // A DW's "block" is the assignment's order of the day (see recordPunch).
        $blokAktif = $blokList === [] ? ($isDw && is_array($shift) ? max(1, (int) ($shift['urutan'] ?? 1)) : 1)
            : ($tgl !== PunchRules::tglWib($now) ? count($blokList) : PunchRules::blokUntuk($blokList, PunchRules::menitWib($now)));
        foreach ($semua as $p) {
            if ($p['arah'] === 'MASUK' && $p['status'] !== 'DITOLAK'
                && ! array_filter($semua, fn ($q) => $q['arah'] === 'PULANG' && $q['blok'] === $p['blok'])) {
                $blokAktif = $p['blok'];
            }
        }
        $punches = array_values(array_filter($semua, fn ($p) => $p['blok'] === $blokAktif));
        $masuk = null;
        $pulang = null;
        foreach ($punches as $p) {
            if ($p['arah'] === 'MASUK') {
                $masuk = $p;
            } else {
                $pulang = $p;
            }
        }
        $set = $this->settings->all();
        // Clock-out goal (A23, A26): the scheduled end of the latest
        // non-rejected MASUK's shift snapshot, or MASUK + duration without
        // a schedule; null without a MASUK.
        $targetMenit = null;
        $bolehPulang = null;
        $targetAsal = null;
        foreach (array_reverse($punches) as $p) {
            if ($p['arah'] === 'MASUK' && $p['status'] !== 'DITOLAK') {
                $durasiKerja = $set['durasiKerja'] ?? ['default' => 540, 'orang' => []];
                // Block count is recorded with new MASUK snapshots. Older
                // rows with block > 1 are unambiguous; never infer a historic
                // block 1 from a master shift that may have changed since.
                $blokGanda = max((int) ($p['jumlah_blok'] ?? 1), (int) ($p['blok'] ?? 1)) >= 2;
                if ($blokGanda) {
                    $durasiKerja = ['default' => (int) ($durasiKerja['default'] ?? 540), 'orang' => []];
                }
                $tujuan = PunchRules::tujuanPulang(['waktu' => (int) $p['waktu'], 'tanggal_kerja' => $tgl,
                    'shift_sumber' => (string) $p['shift_sumber'], 'shift_mulai' => (string) $p['shift_mulai'],
                    'shift_selesai' => (string) $p['shift_selesai'],
                    'fleksibel_menit' => $p['fleksibel_menit']], $durasiKerja, $uid);
                $targetMenit = $tujuan['target_menit'];
                $targetAsal = $tujuan['asal'];
                $bolehPulang = PunchRules::jamWib($tujuan['boleh_pulang_ms']);
                break;
            }
        }
        // Oldest unclosed MASUK of a past work date (forgot clock-out): it
        // locks clock-in until closed through a PULANG correction.
        $sisaKemarin = null;
        $buka = $isDw ? null : $this->masukTerbuka($uid, $tgl, $now);
        if ($buka !== null) {
            $sisaKemarin = ['tanggal_kerja' => $buka['tanggal_kerja'], 'arah' => 'PULANG', 'blok' => $buka['blok'],
                'masuk_jam' => $buka['masuk_jam'], 'masuk_waktu' => $buka['masuk_waktu'],
                'perlu_koreksi' => $buka['perlu_koreksi']];
        }

        // ONE face row for both flags below (was: exists + first).
        $wajahAktif = HrisWajah::query()->where('user_id', $uid)->where('status', 'AKTIF')->first();

        return [
            'siapa' => ['id' => $uid, 'nama' => Teks::s($me['name'] ?? '')],
            'tgl' => $tgl,
            'waktuServer' => $now,
            'jam' => PunchRules::jamWib($now),
            'shift' => $shift,
            'blokAktif' => $blokAktif,
            'masuk' => $masuk,
            'pulang' => $pulang,
            'ketukanHariIni' => $semua,
            'sisaKemarin' => $sisaKemarin,
            'wajahTerdaftar' => $wajahAktif !== null,
            'wajahJumlah' => $wajahAktif !== null && is_array($wajahAktif->descriptor)
                ? count(FaceMatcher::storedSet(array_values($wajahAktif->descriptor)) ?? []) : 0,
            'lokasi' => $this->locations(true),
            'aturan' => [
                'akurasiMaks' => (int) $set['akurasiMaks'],
                'awalMenit' => (int) $set['awalMenit'],
                'pulangLewatMenit' => (int) $set['pulangLewatMenit'],
                'toleransiTelat' => (int) ((is_array($shift) ? ($shift['toleransi'] ?? null) : null) ?? $set['toleransiTelat']),
                'koreksiMaksHari' => (int) $set['koreksiMaksHari'],
            ],
            'targetMenit' => $targetMenit,
            'targetAsal' => $targetAsal,
            'bolehPulang' => $bolehPulang,
        ];
    }

    /**
     * Public projection of a punch (never the raw photo bytes).
     * curiga[] is HR/head-only: crew (and the puncher's own response) get [].
     */
    public function shape(HrisKetukan $r, bool $denganCuriga = false): array
    {
        $info = $this->infoUntuk($r);
        $curiga = [];
        if ($denganCuriga) {
            foreach ((array) ($info['curiga'] ?? []) as $c) {
                if (is_string($c) && $c !== '') {
                    $curiga[] = $c;
                }
            }
        }

        $dwId = HrisDwAkun::dwIdDari((string) $r->user_id);

        return [
            'id' => $r->id, 'user_id' => $r->user_id,
            // A DW is not an Office User: name from the DW pool, divisi from the assignment it was made for.
            'nama' => $dwId !== null ? $this->dwAbsen->nama($dwId) : $this->namaUser($r->user_id),
            'divisi' => $dwId !== null ? (string) ($info['divisi'] ?? '') : $this->divisiUser($r->user_id),
            'tanggal_kerja' => $r->tanggal_kerja,
            'arah' => $r->arah, 'blok' => max(1, (int) $r->blok), 'waktu' => (int) $r->waktu,
            'jam' => PunchRules::jamWib((int) $r->waktu),
            'lat' => (float) $r->lat, 'lng' => (float) $r->lng, 'akurasi_m' => (int) $r->akurasi_m,
            'lokasi_id' => $r->lokasi_id, 'jarak_m' => (int) $r->jarak_m,
            'dalam_area' => (bool) $r->dalam_area,
            'shift_kode' => $r->shift_kode, 'shift_mulai' => $r->shift_mulai,
            'shift_selesai' => $r->shift_selesai, 'lintas_hari' => (bool) $r->lintas_hari,
            'shift_sumber' => $r->shift_sumber, 'dalam_shift' => (bool) $r->dalam_shift,
            'telat_menit' => $info['telat_menit'] ?? null,
            'pulang_awal' => (bool) ($info['pulang_awal'] ?? false),
            'kurang_menit' => (int) ($info['kurang_menit'] ?? 0),
            'target_menit' => $info['target_menit'] ?? null,
            'jumlah_blok' => isset($info['jumlah_blok']) ? (int) $info['jumlah_blok'] : null,
            'fleksibel_menit' => isset($info['fleksibel_menit']) ? (int) $info['fleksibel_menit'] : null,
            'durasi_menit' => $info['durasi_menit'] ?? null,
            'curiga' => $curiga,
            'skor_wajah' => $r->skor_wajah === null ? null : (float) $r->skor_wajah,
            'wajah_ok' => (bool) $r->wajah_ok,
            'status' => $r->status, 'alasan_antrean' => $r->alasan_antrean ?? [],
            'alasan_kru' => $r->alasan_kru,
            'diputus_oleh' => $r->diputus_oleh, 'diputus_at' => (int) $r->diputus_at,
            'nota' => $r->nota, 'berubah' => (int) $r->version,
            'ada_foto' => $r->foto_path ? true : false,
            'foto_url' => $r->foto_path ? "/api/v1/hris/punches/{$r->id}/photo" : null,
        ];
    }

    // ---------------------------------------------------------------- photos
    //
    // Face and audit photos live private under storage/app/hris-faces (never
    // public, never logged). The client sends base64 (EXIF GPS already
    // stripped on device); the server stores bytes under a made-up key.

    public static function storePhoto(mixed $foto): ?string
    {
        $foto = is_string($foto) ? trim($foto) : '';
        if ($foto === '') {
            return null;
        }
        if (str_starts_with($foto, 'data:')) {
            $pos = strpos($foto, ',');
            $foto = $pos === false ? '' : substr($foto, $pos + 1);
        }
        $bytes = base64_decode($foto, true);
        if ($bytes === false || $bytes === '' || strlen($bytes) > 5 * 1024 * 1024) {
            throw new HrisError('validation_failed', 'Foto tidak valid (base64, maks 5 MB).', 422);
        }
        $key = 'foto_'.strtolower((string) Str::ulid()).'.jpg';
        Storage::disk('local')->put('hris-faces/'.$key, $bytes);

        return $key;
    }

    public static function deletePhoto(?string $key): void
    {
        if ($key) {
            Storage::disk('local')->delete('hris-faces/'.$key);
        }
    }

    /**
     * Overwrite a PULANG row (or a rejected MASUK retried). The replaced photo is deleted only after the
     * save lands, so a failed save keeps the old evidence; a newly stored
     * photo of a failed save is removed instead of orphaned.
     */
    private static function timpaKetukan(HrisKetukan $row, array $data): HrisKetukan
    {
        $lama = $row->foto_path;
        try {
            $row->fill($data + [
                'diputus_oleh' => '', 'diputus_at' => 0, 'nota' => '',
            ])->save();
        } catch (\Throwable $e) {
            if (($data['foto_path'] ?? null) !== $lama) {
                self::deletePhoto($data['foto_path'] ?? null);
            }
            throw $e;
        }
        if ($lama && $lama !== $row->foto_path) {
            self::deletePhoto($lama);
        }

        return $row;
    }

    /** @return array<int,float> */
    private static function cleanDescriptor(mixed $d): array
    {
        return self::bersihkanSatu($d);
    }

    /**
     * Public alias of the descriptor cleaner for the signed proof
     * (BuktiWajah verifies through the same rules; its failures surface as
     * bukti_wajah_tidak_valid instead of validation_failed).
     *
     * @return array<int,float>
     */
    public static function bersihkanDeskriptor(mixed $d): array
    {
        return self::bersihkanSatu($d);
    }

    /**
     * Normalize enrolment input to a descriptor set (W2): `descriptors`
     * (1–3, each validated like a single descriptor) wins; otherwise the
     * old single `descriptor`. The PWA sends both for old-API compat.
     *
     * @return array<int,array<int,float>>
     */
    private static function cleanDescriptorSet(mixed $banyak, mixed $satu): array
    {
        if ($banyak !== null) {
            if (! is_array($banyak) || $banyak === []) {
                throw new HrisError('validation_failed', 'Sidik wajah tidak lengkap. Coba daftarkan ulang.', 422);
            }
            $banyak = array_values($banyak);
            if (count($banyak) > 3) {
                throw new HrisError('validation_failed', 'Pendaftaran wajah maksimal 3 sidik.', 422);
            }
            $out = [];
            foreach ($banyak as $d) {
                $out[] = self::bersihkanSatu($d);
            }

            return $out;
        }

        return [self::bersihkanSatu($satu)];
    }

    /** @return array<int,float> */
    private static function bersihkanSatu(mixed $d): array
    {
        if (! is_array($d)) {
            throw new HrisError('validation_failed', 'Sidik wajah tidak lengkap. Coba daftarkan ulang.', 422);
        }
        $d = array_values($d);
        if (count($d) < 32 || count($d) > 1024) {
            throw new HrisError('validation_failed', 'Sidik wajah tidak lengkap. Coba daftarkan ulang.', 422);
        }
        $out = [];
        foreach ($d as $v) {
            if (! is_numeric($v)) {
                throw new HrisError('validation_failed', 'Sidik wajah berisi nilai bukan angka.', 422);
            }
            $out[] = (float) $v;
        }

        return $out;
    }
}
