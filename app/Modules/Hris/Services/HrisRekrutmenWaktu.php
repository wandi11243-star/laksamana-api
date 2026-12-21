<?php

declare(strict_types=1);

namespace App\Modules\Hris\Services;

/**
 * Day counting for recruitment (Dec 2026): how long a candidate has sat in one
 * stage, and how long a manpower request took. Pure functions over epoch
 * milliseconds, no database, so the rules are tested without one.
 *
 * Days are WIB calendar days: 23:50 to 00:10 counts as one day.
 */
final class HrisRekrutmenWaktu
{
    /** Stages that have a time limit; final stages do not. */
    public const TAHAP_BATAS = ['BARU', 'DISARING', 'INTERVIEW', 'DITAWARI'];

    public const BATAS_AWAL = ['BARU' => 1, 'DISARING' => 2, 'INTERVIEW' => 4, 'DITAWARI' => 3];

    public const TARGET_AWAL = 21;

    private const HARI_MS = 86_400_000;

    private const WIB_MS = 7 * 3_600_000;

    /** Whole WIB calendar days from one moment to another; never negative. */
    public static function hari(int $dariMs, int $keMs): int
    {
        $a = intdiv($dariMs + self::WIB_MS, self::HARI_MS);
        $b = intdiv($keMs + self::WIB_MS, self::HARI_MS);

        return max(0, $b - $a);
    }

    /** ok: within the limit. batas: on the last allowed day. lewat: past it. */
    public static function statusSla(int $hari, int $batas): string
    {
        return $hari > $batas ? 'lewat' : ($hari === $batas ? 'batas' : 'ok');
    }

    /**
     * Time limit per active stage. Anything missing or invalid falls back to
     * the default, so a half-saved setting never breaks the list.
     *
     * @return array<string,int>
     */
    public static function batasHari(mixed $setting): array
    {
        $out = self::BATAS_AWAL;
        if (is_array($setting)) {
            foreach (self::TAHAP_BATAS as $t) {
                $v = $setting[$t] ?? null;
                if (is_numeric($v) && (int) $v >= 1 && (int) $v <= 60) {
                    $out[$t] = (int) $v;
                }
            }
        }

        return $out;
    }

    /**
     * The three waiting times of one request, in days.
     *
     *  menunggu_persetujuan  submitted until approved (not HR's to speed up)
     *  proses_hr             approved until the last needed offer is accepted,
     *                        minus paused days; this is what HR is judged on
     *  menunggu_mulai        offers accepted until the last person starts
     *
     * @param  ?int  $setujuMs  final approval time
     * @param  ?int  $hrSelesaiMs  when the last needed candidate accepted
     * @param  ?int  $selesaiMs  when the last person started; null while open
     * @return array{menunggu_persetujuan:int,proses_hr:int,menunggu_mulai:int,total:int,target:int,lewat:bool,sisa:int,selesai:bool}
     */
    public static function lama(int $ajukanMs, ?int $setujuMs, ?int $hrSelesaiMs, ?int $selesaiMs, int $nowMs, int $jedaHari, int $target): array
    {
        $akhir = $selesaiMs ?? $nowMs;
        $persetujuan = self::hari($ajukanMs, $setujuMs ?? $akhir);
        $hr = 0;
        $masuk = 0;
        if ($setujuMs !== null) {
            $hr = max(0, self::hari($setujuMs, $hrSelesaiMs ?? $akhir) - max(0, $jedaHari));
            if ($hrSelesaiMs !== null) {
                $masuk = self::hari($hrSelesaiMs, $akhir);
            }
        }

        return ['menunggu_persetujuan' => $persetujuan, 'proses_hr' => $hr, 'menunggu_mulai' => $masuk,
            'total' => $persetujuan + $hr + $masuk, 'target' => $target,
            'lewat' => $setujuMs !== null && $hr > $target, 'sisa' => $target - $hr,
            'selesai' => $selesaiMs !== null];
    }
}
