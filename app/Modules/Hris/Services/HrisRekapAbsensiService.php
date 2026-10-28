<?php

declare(strict_types=1);

namespace App\Modules\Hris\Services;

use App\Auth\AccountRepository;
use App\Modules\Hris\Models\HrisKaryawan;
use App\Modules\Hris\Models\HrisKetukan;
use App\Modules\Hris\Models\HrisPengajuan;
use App\Modules\Hris\Models\HrisPeriode;
use App\Modules\Jadwal\Services\JadwalService;
use Illuminate\Support\Carbon;

/**
 * Server-side monthly attendance recap (Kelola → Rekap absensi): one status
 * per person per work date, including ALFA, so HR can reconcile with
 * Talenta. Rules and the shared period lock: docs/modules/hris.md.
 */
final class HrisRekapAbsensiService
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

    public function rekap(string $bulan, ?array $bolehDivisi = null, ?string $filterDivisi = null): array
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
        $karyawan = HrisKaryawan::query()->with(['divisi', 'jabatan'])->whereNull('tanggal_keluar')->get();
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
        $requests = HrisPengajuan::query()->where('status', 'DISETUJUI')->where('tgl_mulai', '<=', $akhir)->where('tgl_selesai', '>=', $bulan.'-01')->get();
        $leave = [];
        foreach ($requests as $r) {
            $mulaiCuti = $r->tgl_mulai->format('Y-m-d');
            $selesaiCuti = $r->tgl_selesai->format('Y-m-d');
            for ($d = max($bulan.'-01', $mulaiCuti); $d <= min($akhir, $selesaiCuti); $d = date('Y-m-d', strtotime($d.' +1 day'))) {
                $leave[$r->user_id][$d] = $r->jenis;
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
            if (isset($legacy['active']) && (int) $legacy['active'] !== 1) {
                continue;
            }
            $hari = [];
            $total = array_fill_keys(['hadir', 'telat', 'tidak_lengkap', 'alfa', 'cuti', 'ph', 'izin', 'libur', 'belum_dijadwalkan', 'akan_datang', 'telat_menit'], 0);
            $nonshift = (string) ($k->divisi?->jenis ?? '') === 'kantor';
            foreach ($tanggal as $day) {
                $def = $this->attendance->shiftFor($uid, $day);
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
                } elseif (isset($leave[$uid][$day])) {
                    $st = $leave[$uid][$day];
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
                $key = match ($st) {
                    'TELAT' => 'telat','TIDAK_LENGKAP' => 'tidak_lengkap','ALFA' => 'alfa','CUTI' => 'cuti','PH' => 'ph','IZIN' => 'izin','LIBUR' => 'libur','BELUM_DIJADWALKAN' => 'belum_dijadwalkan','AKAN_DATANG' => 'akan_datang',default => 'hadir'
                };
                $total[$key]++;
                $total['telat_menit'] += $late;
            }
            $total['hadir'] += $total['telat'] + $total['tidak_lengkap'];
            $rows[] = ['user_id' => $uid, 'nama' => $nama, 'divisi_id' => $divisiId, 'divisi' => $divisi, 'jabatan' => $k->jabatan?->nama, 'hari' => $hari, 'total' => $total];
        }
        usort($rows, fn ($a, $b) => strcmp($a['nama'], $b['nama']));

        return ['bulan' => $bulan, 'terkunci' => $periode?->status === 'TERKUNCI', 'dikunci_oleh' => $periode?->dikunci_oleh, 'dikunci_at' => $periode?->dikunci_at === null ? null : (int) $periode->dikunci_at, 'tanggal' => $tanggal, 'baris' => $rows];
    }
}
