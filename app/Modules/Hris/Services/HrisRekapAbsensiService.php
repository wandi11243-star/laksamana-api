<?php

declare(strict_types=1);

namespace App\Modules\Hris\Services;

use App\Auth\AccountRepository;
use App\Modules\Hris\Models\HrisKaryawan;
use App\Modules\Hris\Models\HrisKetukan;
use App\Modules\Hris\Models\HrisPengajuan;
use App\Modules\Hris\Models\HrisPeriode;
use App\Modules\Jadwal\Services\JadwalService;
use App\Support\Divisi;
use App\Support\JsonDoc;
use Illuminate\Support\Carbon;

/**
 * Server-side monthly attendance recap (Kelola → Rekap absensi): one status
 * per person per work date, including ALFA, so HR can reconcile with
 * Talenta. Rules and the shared period lock: docs/modules/hris.md.
 */
class HrisRekapAbsensiService
{
    public function __construct(private readonly JadwalService $jadwal, private readonly HrisShiftService $shift,
        private readonly AccountRepository $users,
        private readonly HrisAttendanceService $attendance, private readonly HrisSettingsService $settings,
        private readonly HrisCalendarService $calendar) {}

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
     * HrisRequestService::hangatkanNama for the rekap rows).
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

    /**
     * The default-shift chain of HrisAttendanceService::defaultShift over
     * prefetched data (no query per miss): kantor staff fall back to their
     * Karyawan shift_bawaan then the roster shiftKru map, shift-Divisi crew
     * have no default. A throwing divisiUser stays a false, like the
     * original.
     *
     * @param  array<string,array<string,mixed>>  $defs  shift code → master definition
     * @param  array<string,mixed>  $shiftKru  user_id → default shift code
     * @return array{kode:string,mulai:string,selesai:string,lintas_hari:bool,sumber:string,libur:int,blok:array}|null|false
     */
    private function bawaanBulan(string $userId, mixed $karyawan, array $defs, array $shiftKru): array|null|false
    {
        try {
            $divisi = $this->jadwal->divisiUser($userId);
        } catch (\Throwable) {
            return false;
        }
        if ($divisi !== Divisi::NONSHIFT) {
            return null;
        }
        $kode = (string) ($karyawan->shift_bawaan ?? '');
        if ($kode === '') {
            $kode = (string) ($shiftKru[$userId] ?? '');
        }
        if ($kode === '') {
            return null;
        }
        $d = (isset($defs[$kode]) && is_array($defs[$kode])) ? $defs[$kode] : [];
        $m = (string) ($d['m'] ?? '');
        $s = (string) ($d['s'] ?? '');
        if ($m === '' || $s === '') {
            return null;
        }

        return ['kode' => $kode, 'mulai' => $m, 'selesai' => $s,
            'lintas_hari' => $s <= $m, 'sumber' => 'BAWAAN',
            'libur' => ! empty($d['libur']) ? 1 : 0, 'blok' => PunchRules::blokDari($d)];
    }

    public function rekap(string $bulan, ?array $bolehDivisi = null, ?string $filterDivisi = null): array
    {
        $rekap = $this->rekapLengkap($bulan, $bolehDivisi, $filterDivisi);
        foreach ($rekap['baris'] as &$baris) {
            unset($baris['izin_dibayar_hari']);
        }
        unset($baris);

        return $rekap;
    }

    /** The recap plus the per-day paid flag of each izin day, which payroll needs but the recap contract does not carry. */
    private function rekapLengkap(string $bulan, ?array $bolehDivisi, ?string $filterDivisi): array
    {
        if (HrisMealService::bulanValid($bulan) === '') {
            throw new HrisError('validation_failed', 'Bulan harus YYYY-MM.', 422);
        }
        $awal = Carbon::createFromFormat('Y-m-d', $bulan.'-01', 'Asia/Jakarta');
        $akhir = $awal->copy()->endOfMonth()->format('Y-m-d');
        $tanggal = [];
        for ($d = $awal->copy(); $d->format('Y-m-d') <= $akhir; $d->addDay()) {
            $tanggal[] = $d->format('Y-m-d');
        }
        // Everyone employed for part of the month: payroll pays leavers and joiners too.
        $karyawan = HrisKaryawan::query()->with(['divisi', 'jabatan'])
            ->where(fn ($q) => $q->whereNull('tanggal_keluar')->orWhere('tanggal_keluar', '>=', $bulan.'-01'))
            ->where(fn ($q) => $q->whereNull('tanggal_gabung')->orWhere('tanggal_gabung', '<=', $akhir))
            ->get();
        $this->hangatkanNama($karyawan->pluck('user_id')->all());
        $jadwalCrew = $this->jadwal->rosterWithDivisi();
        $jadwalMap = [];
        foreach ($jadwalCrew as $u) {
            $jadwalMap[(string) ($u['id'] ?? '')] = $u;
        }
        $periode = HrisPeriode::query()->where('bulan', $bulan)->first();
        $kal = [];
        foreach ($this->calendar->list($bulan.'-01', $akhir) as $h) {
            $kal[$h['tanggal']] = true;
        }
        $requests = HrisPengajuan::query()->where('status', 'DISETUJUI')
            ->where('tgl_mulai', '<=', $akhir)
            ->where('tgl_selesai', '>=', $bulan.'-01')
            ->orderBy('tgl_mulai')
            ->orderBy('id')
            ->get();
        $leave = [];
        $leaveMeta = [];
        // PH approval writes an OFF cell noted "PH 25 Des" on the days it
        // charged and none elsewhere, so that note tells a charged PH day from
        // a day off or holiday the span merely covers. Null = roster unreadable.
        $catatanPh = null;
        if ($requests->contains(fn ($r) => $r->jenis === 'PH')) {
            try {
                $catatanPh = [];
                foreach ($this->jadwal->readAll($bulan.'-01', $akhir)['sel'] ?? [] as $c) {
                    $catatanPh[trim((string) ($c['u'] ?? '')).'|'.(string) ($c['d'] ?? '')] = trim((string) ($c['n'] ?? ''));
                }
            } catch (\Throwable) {
                $catatanPh = null;
            }
        }
        foreach ($requests as $r) {
            $mulaiCuti = $r->tgl_mulai->format('Y-m-d');
            $selesaiCuti = $r->tgl_selesai->format('Y-m-d');
            for ($d = max($bulan.'-01', $mulaiCuti); $d <= min($akhir, $selesaiCuti); $d = date('Y-m-d', strtotime($d.' +1 day'))) {
                $leave[$r->user_id][$d] = $r->jenis;
                if ($r->jenis === 'IZIN') {
                    $leaveMeta[$r->user_id][$d] = [
                        'izin_jenis_id' => (string) ($r->izin_jenis_id ?? ''),
                        'dibayar' => (bool) $r->izin_dibayar,
                        'batas' => $r->izin_batas_dibayar_hari !== null ? (int) $r->izin_batas_dibayar_hari : null,
                    ];
                }
            }
        }
        $punches = HrisKetukan::query()->whereBetween('tanggal_kerja', [$bulan.'-01', $akhir])->where('status', 'VALID')->orderBy('waktu')->get()->groupBy(fn ($p) => (string) $p->user_id.'|'.substr((string) $p->tanggal_kerja, 0, 10));
        $rows = [];
        $now = Carbon::now('Asia/Jakarta');
        // Read the shift master once, not per person per day.
        $namaShiftPeta = [];
        foreach ($this->shift->list() as $candidate) {
            $namaShiftPeta[(string) $candidate['kode']] = (string) $candidate['nama'];
        }
        // The roster month in ONE shiftRange (was: one shiftRange per person
        // per day via shiftFor) and the shift master once more for blocks
        // and the shiftKru fallback (was: blokKode() re-read the setting per
        // cell). Misses use the same default-shift chain as shiftFor. An
        // unreadable roster stays a false per cell, like shiftFor's catch.
        $selBulan = [];
        $defsBulan = [];
        $kruBulan = [];
        try {
            foreach (($this->jadwal->shiftRange('', $bulan.'-01', $akhir)['rows'] ?? []) as $r) {
                $r = is_array($r) ? $r : (array) $r;
                $kunci = (string) ($r['u'] ?? '').'|'.(string) ($r['d'] ?? '');
                $selBulan[$kunci] ??= $r;
            }
        } catch (\Throwable) {
            $selBulan = null;
        }
        try {
            $setBulan = JsonDoc::toArray($this->jadwal->setting());
            $defs = is_array($setBulan['shifts'] ?? null) ? $setBulan['shifts'] : [];
            foreach ($defs as $kode => $d) {
                $defsBulan[(string) $kode] = is_array($d) ? $d : [];
            }
            $kru = $setBulan['shiftKru'] ?? [];
            $kruBulan = is_array($kru) ? $kru : [];
        } catch (\Throwable) {
            $defsBulan = [];
            $kruBulan = [];
        }
        foreach ($karyawan as $k) {
            $uid = (string) $k->user_id;
            $legacy = $jadwalMap[$uid] ?? [];
            $divisi = (string) ($k->divisi?->nama ?? $legacy['divisi'] ?? '');
            $divisiId = (string) ($k->divisi_id ?? '');
            if ($bolehDivisi !== null && ! in_array($divisiId, $bolehDivisi, true)) {
                continue;
            }
            if ($filterDivisi !== null && $filterDivisi !== '' && $divisiId !== $filterDivisi) {
                continue;
            }
            $nama = $this->namaUser($uid);
            if (isset($legacy['active']) && (int) $legacy['active'] !== 1 && $k->tanggal_keluar === null) {
                continue;
            }
            $gabung = $k->tanggal_gabung?->format('Y-m-d');
            $keluar = $k->tanggal_keluar?->format('Y-m-d');
            $hari = [];
            $total = array_fill_keys(['hadir', 'telat', 'tidak_lengkap', 'alfa', 'cuti', 'ph', 'izin', 'izin_dibayar', 'izin_tak_dibayar', 'luar_masa', 'libur', 'belum_dijadwalkan', 'akan_datang', 'telat_menit'], 0);
            $izinHari = [];
            $izinCountPerJenis = [];
            $nonshift = (string) ($k->divisi?->jenis ?? '') === 'kantor';
            $uidKunci = trim($uid);
            $defBawaan = null;
            $defBawaanSiap = false;
            foreach ($tanggal as $day) {
                $sel = $selBulan === null ? null : ($selBulan[$uidKunci.'|'.$day] ?? null);
                $kodeLibur = strtoupper((string) ($sel['t'] ?? ''));
                // CUTI/IZIN master shifts are flagged libur, but that cell IS
                // the leave: only a real day off (OFF or another libur shift)
                // outranks the request.
                $liburJadwal = $sel !== null
                    && ! in_array($kodeLibur, ['CUTI', 'IZIN'], true)
                    && ($kodeLibur === 'OFF' || ! empty($sel['libur']));
                if ($selBulan === null) {
                    $def = false;
                } else {
                    if ($sel !== null) {
                        $m = (string) ($sel['m'] ?? '');
                        $s = (string) ($sel['s'] ?? '');
                        $kodeSel = (string) ($sel['t'] ?? '');
                        $def = ['kode' => $kodeSel, 'mulai' => $m, 'selesai' => $s,
                            'lintas_hari' => $m !== '' && $s !== '' && $s <= $m,
                            'sumber' => 'JADWAL', 'libur' => ! empty($sel['libur']) ? 1 : 0,
                            'blok' => PunchRules::blokDari($defsBulan[$kodeSel] ?? null)];
                    } else {
                        if (! $defBawaanSiap) {
                            $defBawaan = $this->bawaanBulan($uidKunci, $k, $defsBulan, $kruBulan);
                            $defBawaanSiap = true;
                        }
                        $def = $defBawaan;
                    }
                }
                $code = strtoupper((string) ($def['kode'] ?? ''));
                $shift = $code;
                $dayPunch = $punches->get($uid.'|'.$day, collect());
                $masuk = $dayPunch->where('arah', 'MASUK');
                $pulang = $dayPunch->where('arah', 'PULANG');
                $hasMasuk = $masuk->isNotEmpty();
                $hasPulang = $pulang->isNotEmpty();
                $blok = $def['blok'] ?? [];
                $end = $blok !== [] ? ($blok[array_key_last($blok)]['selesai'] ?? '') : ($def['selesai'] ?? '');
                $waktuAkhir = $end !== '' ? Carbon::parse($day.' '.$end, 'Asia/Jakarta') : null;
                if ($waktuAkhir && ($def['lintas_hari'] ?? false)) {
                    $waktuAkhir->addDay();
                }
                $closed = $waktuAkhir !== null && $now->getTimestamp() > $waktuAkhir->addMinutes((int) $this->settings->get('pulangLewatMenit', 180))->getTimestamp();
                $st = 'BELUM_DIJADWALKAN';
                if ($hasMasuk) {
                    $tidakLengkap = false;
                    if ($closed) {
                        for ($b = 1; $b <= max(1, count($def['blok'] ?? [])); $b++) {
                            if (! $dayPunch->contains(fn ($p) => (int) $p->blok === $b && $p->arah === 'MASUK') || ! $dayPunch->contains(fn ($p) => (int) $p->blok === $b && $p->arah === 'PULANG')) {
                                $tidakLengkap = true;
                            }
                        }
                    }
                    $st = $tidakLengkap ? 'TIDAK_LENGKAP' : 'HADIR';
                } elseif (($gabung !== null && $day < $gabung) || ($keluar !== null && $day > $keluar)) {
                    $st = 'LUAR_MASA';
                } elseif (isset($leave[$uid][$day])) {
                    $jenis = strtoupper((string) $leave[$uid][$day]);
                    // A day off in the roster (or, for office divisions, a
                    // calendar holiday) stays LIBUR when a CUTI covers it: the
                    // request did not charge that day. A PH day stays PH only
                    // when its own "PH ..." cell is there; an uncharged day off
                    // inside the span is LIBUR, not paid.
                    $liburHari = $liburJadwal || ($nonshift && isset($kal[$day]));
                    if ($jenis === 'PH') {
                        $phDitulis = $catatanPh === null
                            || ($catatanPh[$uidKunci.'|'.$day] ?? '') === HrisRequestService::catatanPh($day);
                        $st = $liburHari && ! $phDitulis ? 'LIBUR' : 'PH';
                    } else {
                        $st = $liburHari ? 'LIBUR' : $jenis;
                    }
                } elseif (! $nonshift && $def === null) {
                    $st = 'BELUM_DIJADWALKAN';
                } elseif (! $nonshift && ($code === 'OFF' || ($def['libur'] ?? false))) {
                    $st = 'LIBUR';
                } elseif ($nonshift && isset($kal[$day])) {
                    $st = 'LIBUR';
                } elseif ($nonshift && $def === null) {
                    $st = 'BELUM_DIJADWALKAN';
                } elseif ($nonshift && ($def['libur'] ?? false)) {
                    $st = 'LIBUR';
                } elseif (! $closed) {
                    $st = 'AKAN_DATANG';
                } else {
                    $st = 'ALFA';
                }
                $late = 0;
                foreach ($masuk as $p) {
                    $late += (int) ($this->attendance->shape($p)['telat_menit'] ?? 0);
                }
                if ($st === 'HADIR' && $late > 0) {
                    $st = 'TELAT';
                }
                $time = fn ($p) => $p ? Carbon::createFromTimestampMs((int) $p->waktu, 'Asia/Jakarta')->format('H:i') : null;
                $namaShift = $namaShiftPeta[$shift] ?? $shift;
                $hari[$day] = ['status' => $st, 'shift' => $namaShift !== '' ? $namaShift : null, 'masuk' => $time($masuk->first()), 'pulang' => $time($pulang->last()), 'telat_menit' => $late];
                $total[self::kunciTotal($st)]++;
                if ($st === 'IZIN') {
                    $meta = $leaveMeta[$uid][$day] ?? null;
                    $dibayar = false;
                    if ($meta !== null && $meta['dibayar']) {
                        if ($meta['batas'] === null) {
                            $dibayar = true;
                        } else {
                            $jid = $meta['izin_jenis_id'];
                            $c = ($izinCountPerJenis[$jid] ?? 0) + 1;
                            $izinCountPerJenis[$jid] = $c;
                            $dibayar = $c <= $meta['batas'];
                        }
                    }
                    $izinHari[$day] = $dibayar;
                    $total[$dibayar ? 'izin_dibayar' : 'izin_tak_dibayar']++;
                }
                $total['telat_menit'] += $late;
            }
            $total['hadir'] += $total['telat'] + $total['tidak_lengkap'];
            $rows[] = ['user_id' => $uid, 'nama' => $nama, 'divisi_id' => $divisiId, 'divisi' => $divisi, 'jabatan' => $k->jabatan?->nama, 'hari' => $hari, 'total' => $total,
                'hari_aktif' => count($tanggal) - $total['luar_masa'], 'hari_bulan' => count($tanggal),
                'izin_dibayar_hari' => $izinHari];
        }
        usort($rows, fn ($a, $b) => strcmp($a['nama'], $b['nama']));

        return ['bulan' => $bulan, 'terkunci' => $periode?->status === 'TERKUNCI', 'dikunci_oleh' => $periode?->dikunci_oleh, 'dikunci_at' => $periode?->dikunci_at === null ? null : (int) $periode->dikunci_at, 'tanggal' => $tanggal, 'baris' => $rows];
    }

    /**
     * The attendance figures payroll pays on, per person, for one month.
     *
     * @return array<string,array<string,int>>
     */
    public function ringkasanGaji(string $bulan): array
    {
        return $this->ringkasanGajiLengkap($bulan)[0];
    }

    /**
     * ringkasanGaji plus each person's status per date, so payroll can total
     * any range of the month (a package that changes mid-month) with the same
     * rules as the whole month. Read the month once, not once per use.
     *
     * @return array{0:array<string,array<string,int>>,1:array<string,array{hari:array<string,string>,izin_dibayar:array<string,bool>}>}
     */
    public function ringkasanGajiLengkap(string $bulan): array
    {
        $ringkas = [];
        $harian = [];
        foreach ($this->rekapLengkap($bulan, null, null)['baris'] as $b) {
            $uid = (string) $b['user_id'];
            $ringkas[$uid] = self::ringkasTotal($b['total'])
                + ['hari_aktif' => (int) $b['hari_aktif'], 'hari_bulan' => (int) $b['hari_bulan']];
            $harian[$uid] = ['hari' => array_map(fn (array $h): string => (string) $h['status'], $b['hari']),
                'izin_dibayar' => $b['izin_dibayar_hari']];
        }

        return [$ringkas, $harian];
    }

    /** Which `total` counter one day status feeds. */
    private static function kunciTotal(string $status): string
    {
        return match ($status) {
            'TELAT' => 'telat', 'TIDAK_LENGKAP' => 'tidak_lengkap', 'ALFA' => 'alfa', 'CUTI' => 'cuti', 'PH' => 'ph',
            'IZIN' => 'izin', 'LIBUR' => 'libur', 'LUAR_MASA' => 'luar_masa', 'BELUM_DIJADWALKAN' => 'belum_dijadwalkan',
            'AKAN_DATANG' => 'akan_datang', default => 'hadir',
        };
    }

    /**
     * The recap `total` of a date range, counted from the day statuses with
     * the rules of the whole-month recap. `dari` and `sampai` are inclusive;
     * null leaves that side open.
     *
     * @param  array<string,string>  $hari  date => status
     * @param  array<string,bool>  $izinDibayar  date => paid izin
     * @return array<string,int>
     */
    public static function totalRentang(array $hari, array $izinDibayar, ?string $dari = null, ?string $sampai = null): array
    {
        $total = array_fill_keys(['hadir', 'telat', 'tidak_lengkap', 'alfa', 'cuti', 'ph', 'izin', 'izin_dibayar',
            'izin_tak_dibayar', 'luar_masa', 'libur', 'belum_dijadwalkan', 'akan_datang'], 0);
        foreach ($hari as $tanggal => $status) {
            if (($dari !== null && $tanggal < $dari) || ($sampai !== null && $tanggal > $sampai)) {
                continue;
            }
            $total[self::kunciTotal($status)]++;
            if ($status === 'IZIN') {
                $total[($izinDibayar[$tanggal] ?? false) ? 'izin_dibayar' : 'izin_tak_dibayar']++;
            }
        }
        $total['hadir'] += $total['telat'] + $total['tidak_lengkap'];

        return $total;
    }

    /**
     * Scheduled days are worked, leave and absent days; days off and unrostered
     * days are not. Everything is paid except ALFA and unpaid izin. Days still
     * ahead count as paid, so a draft made mid-month shows a full month.
     *
     * @param  array<string,int>  $t  one rekap `total`
     * @return array<string,int>
     */
    public static function ringkasTotal(array $t): array
    {
        $hadir = (int) $t['hadir'];
        $dibayarLain = (int) $t['cuti'] + (int) $t['ph'] + (int) $t['izin_dibayar'] + (int) $t['akan_datang'];

        return [
            'hadir' => $hadir,
            'hari_kerja' => $hadir + $dibayarLain + (int) $t['alfa'] + (int) $t['izin_tak_dibayar'],
            'hari_dibayar' => $hadir + $dibayarLain,
            'telat_kali' => (int) $t['telat'],
            'alpa_hari' => (int) $t['alfa'],
            'cuti' => (int) $t['cuti'],
            'ph' => (int) $t['ph'],
            'izin_dibayar' => (int) $t['izin_dibayar'],
            'izin_tak_dibayar' => (int) $t['izin_tak_dibayar'],
            'tidak_lengkap' => (int) $t['tidak_lengkap'],
            'belum_dijadwalkan' => (int) $t['belum_dijadwalkan'],
            'akan_datang' => (int) $t['akan_datang'],
        ];
    }
}
