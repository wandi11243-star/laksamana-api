<?php

declare(strict_types=1);

namespace App\Modules\Hris\Services;

use App\Modules\Dw\Services\DwService;
use App\Modules\Hris\Models\HrisDwAkun;
use App\Modules\Hris\Models\HrisKetukan;

/**
 * Pekerja Harian (DW) punching on their own phone (#427 phase 2).
 *
 * Everything that is specific to a DW lives here so HrisAttendanceService only
 * delegates: the schedule (a DW's DISETUJUI assignment is their shift), the
 * activation switch (`absenDw` setting), the automatic kehadiran
 * (`dw_ajuan.hadir`, written with hadir_oleh = ABSEN and never over a manual
 * value), the no-show / forgotten clock-out job, and the extra fields HRIS
 * shows next to an assignment.
 *
 * Pay rules are not touched here: HrisUpahHarianService still pays every
 * approved assignment unless hadir = ALFA.
 */
final class HrisDwKehadiranService
{
    /** How many days back the no-show job looks (older rows are left to HRD). */
    public const LOOKBACK_HARI = 14;

    public function __construct(
        private readonly DwService $dw,
        private readonly HrisSettingsService $settings,
    ) {}

    private static function s(mixed $v): string
    {
        return is_array($v) || is_object($v) ? '' : trim((string) $v);
    }

    /** @var array<string,string> */
    private array $namaCache = [];

    /** Display name of a DW (cached per request); the id itself when unknown. */
    public function nama(string $dwId): string
    {
        if (! isset($this->namaCache[$dwId])) {
            try {
                $p = $this->dw->pekerjaById($dwId);
                $this->namaCache[$dwId] = self::s($p['nama'] ?? '') ?: $dwId;
            } catch (\Throwable) {
                $this->namaCache[$dwId] = $dwId;
            }
        }

        return $this->namaCache[$dwId];
    }

    // ------------------------------------------------------------ activation

    /**
     * Whether a DW may punch now. The divisi list only limits scheduled
     * punches (and the ALFA job): a DW with no assignment has no divisi to
     * check and punches as "dadakan" whenever the switch is on (see
     * HrisDwDadakanService), so the screen must not close for them.
     *
     * @param  array<string,mixed>|null|false  $shift  the DW shift of the work date, if any
     * @return array{aktif:bool,alasan:string,mulai:string}
     */
    public function status(int $nowMs, array|null|false $shift): array
    {
        $cfg = $this->settings->absenDw();
        $hari = PunchRules::tglWib($nowMs);
        if ($cfg['mulai'] === '' || $cfg['mulai'] > $hari) {
            return ['aktif' => false, 'alasan' => 'belum_aktif', 'mulai' => $cfg['mulai']];
        }
        if ($cfg['divisi'] !== [] && is_array($shift)) {
            $div = mb_strtolower(self::s($shift['divisi'] ?? ''), 'UTF-8');
            $boleh = array_map(fn (string $d) => mb_strtolower(trim($d), 'UTF-8'), $cfg['divisi']);
            if ($div === '' || ! in_array($div, $boleh, true)) {
                return ['aktif' => false, 'alasan' => 'divisi', 'mulai' => $cfg['mulai']];
            }
        }

        return ['aktif' => true, 'alasan' => '', 'mulai' => $cfg['mulai']];
    }

    /** Whether the DW switch is on today (the divisi limit is not looked at). */
    public function menyala(int $nowMs): bool
    {
        $mulai = $this->settings->absenDw()['mulai'];

        return $mulai !== '' && $mulai <= PunchRules::tglWib($nowMs);
    }

    /** Early gate: refuse at once while the switch is off, before any other work. */
    public function pastikanMenyala(int $nowMs): void
    {
        $cfg = $this->settings->absenDw();
        if ($cfg['mulai'] === '' || $cfg['mulai'] > PunchRules::tglWib($nowMs)) {
            throw new HrisError('absen_dw_belum_aktif', 'Absen DW belum aktif.', 403);
        }
    }

    /** Full gate (switch + divisi of the assignment). */
    public function pastikanBoleh(int $nowMs, array|null|false $shift): void
    {
        $st = $this->status($nowMs, $shift);
        if (! $st['aktif']) {
            throw new HrisError('absen_dw_belum_aktif',
                $st['alasan'] === 'divisi' ? 'Absen DW belum aktif untuk divisi ini.' : 'Absen DW belum aktif.', 403);
        }
    }

    // -------------------------------------------------------------- schedule

    /**
     * The DW's shift on $ymd, shaped like a roster shift (sumber DW).
     *
     * With $ajuanId that very assignment. Else, with $menit (minute of the
     * day of $ymd; add 1440 to ask from the next day, for an overnight shift),
     * the assignment whose window - widened by awalMenit before and
     * pulangLewatMenit after - contains it, else the nearest upcoming, else
     * the first. Without $menit the first.
     *
     * @return array{kode:string,mulai:string,selesai:string,lintas_hari:bool,sumber:string,libur:int,blok:array,ajuan_id:string,divisi:string,posisi:string,urutan:int,jumlah:int}|null|false
     */
    public function jadwal(string $dwId, string $ymd, ?int $menit = null, ?string $ajuanId = null, array $lewati = []): array|null|false
    {
        $ymd = PunchRules::tglValid($ymd);
        if ($dwId === '' || $ymd === '') {
            return null;
        }
        try {
            $daftar = $this->dw->listAssignments(['dwId' => $dwId, 'status' => ['DISETUJUI'], 'dari' => $ymd, 'sampai' => $ymd]);
        } catch (\Throwable) {
            return false;
        }
        $daftar = array_values(array_filter($daftar, fn (array $a) => (string) ($a['tgl'] ?? '') === $ymd
            && PunchRules::jamKeMenit($a['m'] ?? '') >= 0 && PunchRules::jamKeMenit($a['s'] ?? '') >= 0));
        if ($daftar === []) {
            return null;
        }
        usort($daftar, fn (array $a, array $b) => [(string) $a['m'], (string) $a['id']] <=> [(string) $b['m'], (string) $b['id']]);

        $pilih = null;
        $urutan = 1;
        if ($ajuanId !== null && $ajuanId !== '') {
            foreach ($daftar as $i => $a) {
                if ((string) $a['id'] === $ajuanId) {
                    $pilih = $a;
                    $urutan = $i + 1;
                }
            }
        }
        if ($pilih === null && $menit !== null && count($daftar) > 1) {
            $set = $this->settings->all();
            $awal = (int) ($set['awalMenit'] ?? 180);
            $lewat = (int) ($set['pulangLewatMenit'] ?? 180);
            $terdekat = null;
            foreach ($daftar as $i => $a) {
                // An assignment whose MASUK/PULANG pair is already done never
                // takes the next punch, even while its window still overlaps.
                if (in_array($i + 1, $lewati, true)) {
                    continue;
                }
                $m = PunchRules::jamKeMenit($a['m']);
                $s = PunchRules::jamKeMenit($a['s']);
                $akhir = $s <= $m ? $s + 1440 : $s;
                foreach ([$menit, $menit + 1440] as $x) {
                    if ($x >= $m - $awal && $x <= $akhir + $lewat) {
                        $pilih = $a;
                        $urutan = $i + 1;
                        break 2;
                    }
                }
                if ($terdekat === null && $m > $menit) {
                    $terdekat = [$a, $i + 1];
                }
            }
            if ($pilih === null && $terdekat !== null) {
                [$pilih, $urutan] = $terdekat;
            }
        }
        if ($pilih === null) {
            // Everything done: stay on the last assignment of the day.
            $urutan = count($daftar);
            foreach ($daftar as $i => $a) {
                if (! in_array($i + 1, $lewati, true)) {
                    $urutan = $i + 1;
                    break;
                }
            }
            $pilih = $daftar[$urutan - 1];
        }
        $m = (string) $pilih['m'];
        $s = (string) $pilih['s'];

        return ['kode' => mb_substr((string) $pilih['posisi'], 0, 32), 'mulai' => $m, 'selesai' => $s,
            'lintas_hari' => $s <= $m, 'sumber' => 'DW', 'libur' => 0, 'blok' => [],
            'ajuan_id' => (string) $pilih['id'], 'divisi' => (string) $pilih['divisi'],
            'posisi' => (string) $pilih['posisi'], 'urutan' => $urutan, 'jumlah' => count($daftar)];
    }

    // -------------------------------------------------- automatic kehadiran

    /**
     * A DW MASUK became VALID (at once, or when HR approved it): write the
     * assignment's kehadiran. TELAT when the stored telat_menit is above 0
     * (the staff rule), else HADIR. Never over a manual value.
     */
    public function tandaiMasuk(HrisKetukan $k): void
    {
        if ($k->arah !== 'MASUK' || $k->status !== 'VALID' || HrisDwAkun::dwIdDari((string) $k->user_id) === null) {
            return;
        }
        $info = is_array($k->info) ? $k->info : [];
        $ajuan = self::s($info['ajuan_id'] ?? '');
        if ($ajuan === '') {
            return;
        }
        $telat = (int) ($info['telat_menit'] ?? 0) > 0;
        try {
            // A dadakan punch was never judged against a schedule, so it is never TELAT.
            $dadakan = ! empty($info['dadakan']);
            $this->dw->setHadirOtomatis($ajuan, $telat && ! $dadakan ? 'TELAT' : 'HADIR',
                ($dadakan ? 'Dadakan · ' : '').'Masuk '.PunchRules::jamWib((int) $k->waktu), false);
        } catch (\Throwable $e) {
            // The punch itself is recorded; a failed side write must not undo it.
            report($e);
        }
    }

    /**
     * The no-show / forgotten clock-out job (`hris:dw-kehadiran`). Idempotent.
     *
     * @return array{aktif:bool,alfa:array<int,array<string,string>>,lupa_pulang:array<int,array<string,string>>}
     */
    public function proses(bool $cek = false, ?int $nowMs = null): array
    {
        $out = ['aktif' => false, 'alfa' => [], 'lupa_pulang' => []];
        $cfg = $this->settings->absenDw();
        if ($cfg['mulai'] === '') {
            return $out;
        }
        $out['aktif'] = true;
        $now = $nowMs ?? PunchRules::ms();
        $hari = PunchRules::tglWib($now);
        $dari = max($cfg['mulai'], gmdate('Y-m-d', strtotime($hari.' UTC') - self::LOOKBACK_HARI * 86400));
        if ($dari > $hari) {
            return $out;
        }
        $akunAktif = HrisDwAkun::query()->where('aktif', true)->pluck('dw_id')->map(fn ($x) => (string) $x)->flip();
        $boleh = array_map(fn (string $d) => mb_strtolower(trim($d), 'UTF-8'), $cfg['divisi']);
        $lewat = (int) ($this->settings->all()['pulangLewatMenit'] ?? 180) * 60000;

        $daftar = [];
        foreach ($this->dw->listAssignments(['status' => ['DISETUJUI'], 'dari' => $dari, 'sampai' => $hari]) as $a) {
            if (! isset($akunAktif[(string) ($a['dwId'] ?? '')]) || (string) $a['tgl'] < $dari || (string) $a['tgl'] > $hari) {
                continue;
            }
            if ($boleh !== [] && ! in_array(mb_strtolower(self::s($a['divisi'] ?? ''), 'UTF-8'), $boleh, true)) {
                continue;
            }
            $akhir = PunchRules::akhirJadwalMs((string) $a['tgl'], $a['m'], $a['s']);
            if ($akhir === null || $now <= $akhir + $lewat) {
                continue;
            }
            $daftar[] = $a;
        }
        if ($daftar === []) {
            return $out;
        }

        // ONE read of every punch of those DW over the range.
        $prinsipal = array_values(array_unique(array_map(fn (array $a) => HrisDwAkun::principalId((string) $a['dwId']), $daftar)));
        $peta = $this->petaKetukan($prinsipal, $dari, $hari);

        foreach ($daftar as $a) {
            $id = (string) $a['id'];
            $r = $peta['ajuan'][$id] ?? [];
            $baris = ['ajuan_id' => $id, 'dw_id' => (string) $a['dwId'], 'tgl' => (string) $a['tgl'],
                'mulai' => (string) $a['m'], 'selesai' => (string) $a['s']];
            if (! isset($r['MASUK'])) {
                // A punch of that day not linked to any assignment (made before the
                // assignment was approved) is evidence the DW came: leave it to HRD.
                $lepas = $peta['tanpaAjuan'][HrisDwAkun::principalId((string) $a['dwId']).'|'.$a['tgl']] ?? false;
                if (self::s($a['hadir'] ?? '') === '' && self::s($a['hadirOleh'] ?? '') === '' && ! $lepas) {
                    if ($cek || $this->dw->setHadirOtomatis($id, 'ALFA', 'Tidak absen masuk', true)) {
                        $out['alfa'][] = $baris;
                    }
                }

                continue;
            }
            if (! isset($r['PULANG'])) {
                $masuk = $r['MASUK'];
                $info = is_array($masuk->info) ? $masuk->info : [];
                if (empty($info['lupa_pulang'])) {
                    if (! $cek) {
                        $masuk->info = ['lupa_pulang' => true] + $info;
                        $masuk->save();
                    }
                    $out['lupa_pulang'][] = $baris;
                }
            }
        }

        return $out;
    }

    /**
     * Non-rejected punches of the given DW principals in a work-date range,
     * grouped by the assignment they belong to (info.ajuan_id).
     *
     * @param  array<int,string>  $prinsipal
     * @return array{ajuan:array<string,array{MASUK?:HrisKetukan,PULANG?:HrisKetukan}>,tanpaAjuan:array<string,bool>}
     */
    public function petaKetukan(array $prinsipal, string $dari, string $sampai): array
    {
        $peta = ['ajuan' => [], 'tanpaAjuan' => []];
        if ($prinsipal === []) {
            return $peta;
        }
        $rows = HrisKetukan::query()->whereIn('user_id', $prinsipal)
            ->whereBetween('tanggal_kerja', [$dari, $sampai])
            ->whereIn('arah', ['MASUK', 'PULANG'])->where('status', '!=', 'DITOLAK')
            ->orderBy('waktu')->get();
        foreach ($rows as $k) {
            $info = is_array($k->info) ? $k->info : [];
            $aj = self::s($info['ajuan_id'] ?? '');
            if ($aj === '') {
                if ($k->arah === 'MASUK') {
                    $tgl = $k->tanggal_kerja instanceof \DateTimeInterface ? $k->tanggal_kerja->format('Y-m-d') : substr((string) $k->tanggal_kerja, 0, 10);
                    $peta['tanpaAjuan'][$k->user_id.'|'.$tgl] = true;
                }

                continue;
            }
            // Oldest MASUK wins, the latest PULANG wins (rows come in time order).
            if ($k->arah === 'MASUK') {
                $peta['ajuan'][$aj]['MASUK'] ??= $k;
            } else {
                $peta['ajuan'][$aj]['PULANG'] = $k;
            }
        }

        return $peta;
    }

    // ------------------------------------------------------- dadakan punches

    /**
     * Whether a punch belongs to the dadakan flow: a DW punch made without an
     * assignment (`info.dadakan`), kept while HRD has not decided it and
     * after it was linked to an assignment. A DW punch with no `ajuan_id` is
     * dadakan even when the flag is missing (made before the flag existed),
     * so no punch falls between the generic HR queue and the dadakan queue.
     */
    public static function adalahDadakan(HrisKetukan $k): bool
    {
        if (HrisDwAkun::dwIdDari((string) $k->user_id) === null) {
            return false;
        }
        $info = is_array($k->info) ? $k->info : [];

        return ! empty($info['dadakan']) || self::s($info['ajuan_id'] ?? '') === '';
    }

    /**
     * Dadakan punches (every status) in a work-date range. $prinsipal null =
     * every DW; one query.
     *
     * @param  array<int,string>|null  $prinsipal
     * @return array<int,HrisKetukan>
     */
    public function dadakanKetukan(?array $prinsipal, string $dari, string $sampai): array
    {
        $q = HrisKetukan::query()->where('user_id', 'like', 'dw:%')
            ->whereBetween('tanggal_kerja', [$dari, $sampai])->whereIn('arah', ['MASUK', 'PULANG'])
            ->orderBy('waktu');
        if ($prinsipal !== null) {
            $q->whereIn('user_id', $prinsipal === [] ? ['__tidak_ada__'] : $prinsipal);
        }

        return array_values(array_filter($q->get()->all(), fn (HrisKetukan $k) => self::adalahDadakan($k)));
    }

    /**
     * Group dadakan punches per DW per work date.
     *
     * @param  array<int,HrisKetukan>  $rows
     * @return array<string,array{user_id:string,tgl:string,MASUK:?HrisKetukan,PULANG:?HrisKetukan,rows:array<int,HrisKetukan>}> keyed `<principal>|<tgl>`
     */
    public static function kelompokDadakan(array $rows): array
    {
        $out = [];
        foreach ($rows as $k) {
            $tgl = $k->tanggal_kerja instanceof \DateTimeInterface ? $k->tanggal_kerja->format('Y-m-d') : substr((string) $k->tanggal_kerja, 0, 10);
            $key = $k->user_id.'|'.$tgl;
            $out[$key] ??= ['user_id' => (string) $k->user_id, 'tgl' => $tgl, 'MASUK' => null, 'PULANG' => null, 'rows' => []];
            $out[$key]['rows'][] = $k;
        }
        // Rows come in time order: the oldest live MASUK and the latest live
        // PULANG show; a day whose punches were all rejected shows the rejected ones.
        foreach ($out as $key => $g) {
            foreach (['MASUK', 'PULANG'] as $arah) {
                $mau = null;
                foreach ($g['rows'] as $k) {
                    if ($k->arah !== $arah) {
                        continue;
                    }
                    if ($k->status === 'DITOLAK') {
                        $mau ??= $k;
                    } elseif ($mau === null || $mau->status === 'DITOLAK' || $arah === 'PULANG') {
                        $mau = $k;
                    }
                }
                $out[$key][$arah] = $mau;
            }
        }

        return $out;
    }

    /** MENUNGGU (HRD has not decided), DISAHKAN (linked to an assignment) or DITOLAK (every punch rejected). */
    public static function statusDadakan(array $g): string
    {
        $ditolak = true;
        foreach ($g['rows'] as $k) {
            $info = is_array($k->info) ? $k->info : [];
            if (self::s($info['ajuan_id'] ?? '') !== '' && $k->status !== 'DITOLAK') {
                return 'DISAHKAN';
            }
            if ($k->status !== 'DITOLAK') {
                $ditolak = false;
            }
        }

        return $ditolak ? 'DITOLAK' : 'MENUNGGU';
    }

    /**
     * The DW's own view of their dadakan punches of the last 14 days
     * (`me/today`, `me/dw-jadwal`): one row per work date, newest first.
     *
     * @return array<int,array{tgl:string,masuk:?string,pulang:?string,status:string,catatan:string}>
     */
    public function dadakanSaya(string $dwId, int $nowMs): array
    {
        $hari = PunchRules::tglWib($nowMs);
        $dari = gmdate('Y-m-d', strtotime($hari.' UTC') - 14 * 86400);
        $grup = self::kelompokDadakan($this->dadakanKetukan([HrisDwAkun::principalId($dwId)], $dari, $hari));
        $out = [];
        foreach ($grup as $g) {
            $status = self::statusDadakan($g);
            $catatan = '';
            foreach ($g['rows'] as $k) {
                // What HRD wrote when it decided, else the DW's own reason.
                $nota = self::s($k->nota ?? '');
                $catatan = $catatan !== '' ? $catatan : ($status !== 'MENUNGGU' && $nota !== '' ? $nota : '');
            }
            if ($catatan === '') {
                foreach ($g['rows'] as $k) {
                    $catatan = $catatan !== '' ? $catatan : self::s($k->alasan_kru ?? '');
                }
            }
            $out[] = ['tgl' => $g['tgl'],
                'masuk' => $g['MASUK'] ? PunchRules::jamWib((int) $g['MASUK']->waktu) : null,
                'pulang' => $g['PULANG'] ? PunchRules::jamWib((int) $g['PULANG']->waktu) : null,
                'status' => $status, 'catatan' => $catatan];
        }
        usort($out, fn (array $a, array $b) => strcmp($b['tgl'], $a['tgl']));

        return $out;
    }

    // ---------------------------------------------------------------- expose

    /** `ABSEN` when the punch system wrote hadir, `MANUAL` when a person did, else ''. */
    public static function sumberHadir(mixed $hadir, mixed $oleh): string
    {
        $oleh = self::s($oleh);
        if ($oleh === DwService::HADIR_OLEH_ABSEN) {
            return 'ABSEN';
        }

        return ($oleh !== '' || self::s($hadir) !== '') ? 'MANUAL' : '';
    }

    /**
     * Add `hadir_sumber` and `absen` to v1 assignment shapes (DwService::bentukAjuan
     * output). ONE punch query for the whole list. Existing keys are untouched.
     *
     * `absen` is null when the DW has no non-rejected punch for that assignment.
     *
     * @param  array<int,array<string,mixed>>  $rows
     * @return array<int,array<string,mixed>>
     */
    public function perkaya(array $rows): array
    {
        $dwIds = [];
        $dari = null;
        $sampai = null;
        foreach ($rows as $a) {
            if (($a['status'] ?? '') === 'DISETUJUI' && self::s($a['dwId'] ?? '') !== '') {
                $dwIds[HrisDwAkun::principalId((string) $a['dwId'])] = true;
                $t = (string) ($a['tgl'] ?? '');
                $dari = $dari === null || $t < $dari ? $t : $dari;
                $sampai = $sampai === null || $t > $sampai ? $t : $sampai;
            }
        }
        $peta = $dwIds === [] ? ['ajuan' => []] : $this->petaKetukan(array_keys($dwIds), (string) $dari, (string) $sampai);
        foreach ($rows as $i => $a) {
            $rows[$i]['hadir_sumber'] = self::sumberHadir($a['hadir'] ?? '', $a['hadirOleh'] ?? '');
            $rows[$i]['absen'] = $this->ringkasAbsen($peta['ajuan'][(string) ($a['id'] ?? '')] ?? []);
        }

        return $rows;
    }

    /**
     * Extra keys of `me/today` for a DW: whether punching is on, and the
     * assignments of the work date on screen with their kehadiran and punches.
     *
     * @param  array<string,mixed>|null|false  $shift
     * @return array{absen_dw:array,ajuan_hari_ini:array<int,array<string,mixed>>,dadakan:array<int,array<string,mixed>>}
     */
    public function untukLayar(string $dwId, string $tgl, int $nowMs, array|null|false $shift): array
    {
        $daftar = $this->perkaya($this->dw->listAssignments(
            ['dwId' => $dwId, 'status' => ['DISETUJUI'], 'dari' => $tgl, 'sampai' => $tgl]));
        usort($daftar, fn (array $a, array $b) => [(string) $a['m'], (string) $a['id']] <=> [(string) $b['m'], (string) $b['id']]);

        return ['absen_dw' => $this->status($nowMs, $shift),
            'ajuan_hari_ini' => array_map(fn (array $a) => self::baris($a), $daftar),
            'dadakan' => $this->dadakanSaya($dwId, $nowMs)];
    }

    /** @param array{MASUK?:HrisKetukan,PULANG?:HrisKetukan} $r */
    private function ringkasAbsen(array $r): ?array
    {
        if ($r === []) {
            return null;
        }
        $masuk = $r['MASUK'] ?? null;
        $pulang = $r['PULANG'] ?? null;
        $info = $masuk !== null && is_array($masuk->info) ? $masuk->info : [];

        return [
            'masuk' => $masuk ? PunchRules::jamWib((int) $masuk->waktu) : null,
            'pulang' => $pulang ? PunchRules::jamWib((int) $pulang->waktu) : null,
            'lupa_pulang' => $masuk !== null && $pulang === null && ! empty($info['lupa_pulang']),
            'masuk_status' => $masuk?->status,
        ];
    }

    /**
     * The row the DW's own screens list for one assignment: schedule, hadir
     * and the punch summary.
     *
     * @param  array<string,mixed>  $a  a perkaya()'d assignment
     * @return array<string,mixed>
     */
    public static function baris(array $a): array
    {
        return ['id' => (string) $a['id'], 'tgl' => (string) $a['tgl'], 'mulai' => (string) $a['m'], 'selesai' => (string) $a['s'],
            'divisi' => (string) $a['divisi'], 'posisi' => (string) $a['posisi'], 'status' => (string) $a['status'],
            'catatan' => (string) ($a['catatan'] ?? ''),
            'hadir' => (string) ($a['hadir'] ?? ''), 'hadir_nota' => (string) ($a['hadirNota'] ?? ''),
            'hadir_sumber' => (string) ($a['hadir_sumber'] ?? ''), 'absen' => $a['absen'] ?? null];
    }
}
