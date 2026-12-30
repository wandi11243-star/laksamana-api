<?php

declare(strict_types=1);

namespace App\Modules\Hris\Services;

use App\Modules\Dw\Services\DwService;
use App\Modules\Hris\Models\HrisDwAkun;
use App\Modules\Hris\Models\HrisKaryawan;
use App\Modules\Hris\Models\HrisKetukan;
use App\Modules\Jadwal\Services\JadwalService;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Clock-in and clock-out reminders on the HRIS app (owner request, Dec 2026),
 * for staff and Pekerja Harian alike:
 *   - masuk: from 15 minutes before the shift starts, while there is no clock-in yet;
 *   - pulang: from the shift end up to 30 minutes after, while clocked in but not out;
 *     a flexible MASUK (info.fleksibel_menit) ends when its own work hours are done.
 *
 * Runs every 5 minutes (the production cron). Each reminder goes out once
 * (cache key on person + direction + date + start), so a late or repeated run
 * never sends it twice. Staff shifts come from the roster, or the default
 * shift for non-shift staff (skipped on a holiday); a DW's from the approved
 * assignments. Days off (`libur`) get nothing.
 */
final class HrisPengingatAbsen
{
    public const MENIT_SEBELUM = 15;

    public const MENIT_PULANG = 30;

    public function __construct(
        private readonly JadwalService $jadwal,
        private readonly HrisAttendanceService $attendance,
        private readonly DwService $dw,
        private readonly HrisCalendar $kalender,
    ) {}

    /** @return int reminders sent this run */
    public function jalankan(?int $kiniMs = null): int
    {
        $kini = $kiniMs ?? PunchRules::ms();
        $hariIni = PunchRules::tglWib($kini);
        $kemarin = gmdate('Y-m-d', strtotime($hariIni.' UTC') - 86400);

        $shift = [];
        try {
            $shift = $this->shiftStaf($kemarin, $hariIni);
        } catch (Throwable $e) {
            Log::warning('pengingat absen: roster tidak terbaca: '.$e->getMessage());
        }
        try {
            $shift = array_merge($shift, $this->shiftDw($kemarin, $hariIni));
        } catch (Throwable $e) {
            Log::warning('pengingat absen: shift DW tidak terbaca: '.$e->getMessage());
        }

        $jatuh = [];
        foreach ($shift as $s) {
            [$mulai, $selesai] = self::rentangMs($s['tgl'], $s['m'], $s['s']);
            if ($mulai === null) {
                continue;
            }
            if ($mulai > $kini && $mulai - $kini <= self::MENIT_SEBELUM * 60000) {
                $jatuh[] = $s + ['arah' => 'MASUK', 'mulaiMs' => $mulai];
            } elseif ($kini >= $selesai && $kini - $selesai <= self::MENIT_PULANG * 60000) {
                $jatuh[] = $s + ['arah' => 'PULANG', 'mulaiMs' => $mulai];
            }
        }
        $terkirim = $this->pulangFleksibel($kini);
        if ($jatuh === []) {
            return $terkirim;
        }

        $ketukan = [];
        $uids = array_values(array_unique(array_column($jatuh, 'u')));
        foreach (HrisKetukan::query()->whereIn('user_id', $uids)->where('waktu', '>=', $kini - 2 * 86400000)
            ->where('status', '!=', 'DITOLAK')->get(['user_id', 'arah', 'waktu', 'info']) as $k) {
            $ketukan[(string) $k->user_id][] = [(string) $k->arah, (int) $k->waktu, HrisAttendanceService::fleksibelDari($k) !== null];
        }

        foreach ($jatuh as $j) {
            // Punches from 3 hours before the shift count: an early clock-in is still this shift's.
            $sejak = $j['mulaiMs'] - 3 * 3600000;
            $sudah = fn (string $arah) => (bool) array_filter($ketukan[$j['u']] ?? [],
                fn ($k) => $k[0] === $arah && $k[1] >= $sejak);
            if ($j['arah'] === 'MASUK' && $sudah('MASUK')) {
                continue;
            }
            if ($j['arah'] === 'PULANG' && (! $sudah('MASUK') || $sudah('PULANG'))) {
                continue;
            }
            if ($j['arah'] === 'PULANG' && array_filter($ketukan[$j['u']] ?? [],
                fn ($k) => $k[0] === 'MASUK' && $k[2] && $k[1] >= $sejak)) {
                continue;
            }
            if (! Cache::add('hris-ingat:'.$j['arah'].':'.$j['u'].':'.$j['tgl'].':'.$j['m'], 1, now()->addDays(2))) {
                continue;
            }
            $dw = HrisDwAkun::dwIdDari($j['u']) !== null;
            $url = $dw ? '/jadwal-saya' : '/';
            if ($j['arah'] === 'MASUK') {
                HrisPush::kirimSekarang([$j['u']], 'Shift mulai '.$j['m'],
                    'Jangan lupa absen masuk. Shift '.$j['m'].'–'.$j['s'].' dimulai '.self::menitLagi($j['mulaiMs'], $kini).'.',
                    $url, 'hris-ingat-masuk');
            } else {
                HrisPush::kirimSekarang([$j['u']], 'Jangan lupa absen pulang',
                    'Shift '.$j['m'].'–'.$j['s'].' sudah selesai. Absen pulang sekarang.', $url, 'hris-ingat-pulang');
            }
            $terkirim++;
        }

        return $terkirim;
    }

    /** Clock-out reminders of flexible MASUK rows, at the end of the hours counted from each. */
    private function pulangFleksibel(int $kini): int
    {
        $terkirim = 0;
        foreach (HrisKetukan::query()->where('arah', 'MASUK')->where('status', '!=', 'DITOLAK')
            ->whereBetween('waktu', [$kini - 86400000, $kini])->get()
            ->filter(fn (HrisKetukan $k) => HrisAttendanceService::fleksibelDari($k) !== null) as $m) {
            $selesai = (int) $m->waktu + (int) HrisAttendanceService::fleksibelDari($m) * 60000;
            if ($kini < $selesai || $kini - $selesai > self::MENIT_PULANG * 60000) {
                continue;
            }
            $uid = (string) $m->user_id;
            if (HrisKetukan::query()->where('user_id', $uid)->where('arah', 'PULANG')
                ->where('status', '!=', 'DITOLAK')->where('waktu', '>=', (int) $m->waktu)->exists()) {
                continue;
            }
            if (! Cache::add('hris-ingat:PULANG:'.$uid.':'.$m->waktu, 1, now()->addDays(2))) {
                continue;
            }
            HrisPush::kirimSekarang([$uid], 'Jangan lupa absen pulang',
                'Jam kerjamu selesai '.PunchRules::jamWib($selesai).'. Absen pulang sekarang.', '/', 'hris-ingat-pulang');
            $terkirim++;
        }

        return $terkirim;
    }

    /**
     * Start and end in epoch ms for a shift on WIB date `$tgl`; the end moves
     * to the next day when it is not after the start (a night shift).
     *
     * @return array{0:int|null,1:int|null}
     */
    public static function rentangMs(string $tgl, string $m, string $s): array
    {
        if (! preg_match('/^\d{4}-\d{2}-\d{2}$/', $tgl) || ! preg_match('/^\d{1,2}:\d{2}$/', $m) || ! preg_match('/^\d{1,2}:\d{2}$/', $s)) {
            return [null, null];
        }
        $hari = strtotime($tgl.' 00:00:00 UTC') * 1000 - 7 * 3600000;
        $menit = fn (string $j) => ((int) explode(':', $j)[0]) * 60 + (int) explode(':', $j)[1];
        $mulai = $hari + $menit($m) * 60000;
        $selesai = $hari + $menit($s) * 60000;
        if ($selesai <= $mulai) {
            $selesai += 86400000;
        }

        return [$mulai, $selesai];
    }

    private static function menitLagi(int $mulai, int $kini): string
    {
        $n = max(1, (int) round(($mulai - $kini) / 60000));

        return $n.' menit lagi';
    }

    /** @return array<int,array{u:string,tgl:string,m:string,s:string}> */
    private function shiftStaf(string $dari, string $sampai): array
    {
        $aktif = HrisKaryawan::query()
            ->where(fn ($q) => $q->whereNull('tanggal_keluar')->orWhere('tanggal_keluar', '>', $sampai))
            ->pluck('user_id')->map(fn ($u) => (string) $u)->filter(fn ($u) => $u !== '' && HrisDwAkun::dwIdDari($u) === null)
            ->flip()->all();
        if ($aktif === []) {
            return [];
        }
        $sel = [];
        foreach ($this->jadwal->shiftRange('', $dari, $sampai)['rows'] ?? [] as $r) {
            $sel[(string) $r['u'].'|'.(string) $r['d']] = $r;
        }
        $out = [];
        foreach (array_keys($aktif) as $uid) {
            foreach ([$dari, $sampai] as $tgl) {
                $r = $sel[$uid.'|'.$tgl] ?? null;
                if ($r !== null) {
                    if (empty($r['libur'])) {
                        $out[] = ['u' => $uid, 'tgl' => $tgl, 'm' => (string) $r['m'], 's' => (string) $r['s']];
                    }

                    continue;
                }
                // No roster cell: a non-shift worker's default shift, except on a holiday.
                if ($tgl !== $sampai || $this->kalender->isHoliday($tgl)) {
                    continue;
                }
                // Cached for the hour: this runs every 5 minutes for every worker without a cell.
                $d = Cache::remember('hris-ingat-bawaan:'.$uid.':'.$tgl, 3600,
                    fn () => ['v' => $this->attendance->shiftFor($uid, $tgl)])['v'];
                if (is_array($d) && empty($d['libur'])) {
                    $out[] = ['u' => $uid, 'tgl' => $tgl, 'm' => (string) $d['mulai'], 's' => (string) $d['selesai']];
                }
            }
        }

        return $out;
    }

    /** @return array<int,array{u:string,tgl:string,m:string,s:string}> */
    private function shiftDw(string $dari, string $sampai): array
    {
        $out = [];
        foreach ($this->dw->listAssignments(['status' => ['DISETUJUI'], 'dari' => $dari, 'sampai' => $sampai]) as $a) {
            $tgl = (string) ($a['tgl'] ?? '');
            if (($a['status'] ?? '') !== 'DISETUJUI' || $tgl < $dari || $tgl > $sampai || (string) ($a['dwId'] ?? '') === '') {
                continue;
            }
            $out[] = ['u' => HrisDwAkun::principalId((string) $a['dwId']), 'tgl' => $tgl,
                'm' => (string) ($a['m'] ?? ''), 's' => (string) ($a['s'] ?? '')];
        }

        return $out;
    }
}
