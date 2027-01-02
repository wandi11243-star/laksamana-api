<?php

namespace App\Modules\Reservasi\Services;

use Illuminate\Support\Carbon;
use RuntimeException;

/**
 * The booking rules the owner switches on per day (Dec 2026), master section
 * `aturanReservasi`:
 *
 *   batasJam  {aktif, hari[], tanggal[], jam}  no booking whose ARRIVAL is at or after `jam`
 *   wajibDp   {aktif, hari[], tanggal[]}       a booking needs its DP (amount + proof)
 *
 * `hari` are weekdays (0 Sunday … 6 Saturday), `tanggal` single dates; either
 * one matching is enough. A time before 05:00 belongs to the night before, so
 * "Saturday from 22:00" also covers 00:30 on Sunday.
 *
 * Judged on a new booking or one that moves, never on a row that stays where it
 * is: what was booked before the rule can still be seated, noted or cancelled.
 */
final class ReservasiAturan
{
    public const SECTION = 'aturanReservasi';

    /** The permission row (Kelola Akses) that may set the rules and pass a booking without DP. */
    public const PERM_ROW = 'master';

    private const PAGI = 300;

    private const HARI = ['Minggu', 'Senin', 'Selasa', 'Rabu', 'Kamis', 'Jumat', 'Sabtu'];

    /** @return array{0:string,1:int}|null [night's date, minutes since that date's midnight] */
    public static function malam(string $date, string $time): ?array
    {
        if (! preg_match('/^\d{4}-\d{2}-\d{2}$/D', $date)
            || ! preg_match('/^(\d{1,2}):([0-5]\d)(?::[0-5]\d)?$/D', trim($time), $t) || (int) $t[1] > 23) {
            return null;
        }
        $menit = (int) $t[1] * 60 + (int) $t[2];

        return $menit < self::PAGI ? [Carbon::parse($date)->subDay()->toDateString(), $menit + 1440] : [$date, $menit];
    }

    private static function kena(mixed $aturan, string $date): bool
    {
        if (! is_array($aturan) || empty($aturan['aktif'])) {
            return false;
        }

        return in_array(Carbon::parse($date)->dayOfWeek, (array) ($aturan['hari'] ?? []), true)
            || in_array($date, (array) ($aturan['tanggal'] ?? []), true);
    }

    /** The closing time ("22:00") this arrival is at or past, else null. */
    public static function lewatBatas(string $date, string $time, mixed $aturan): ?string
    {
        $m = self::malam($date, $time);
        $batas = is_array($aturan) ? ($aturan['batasJam'] ?? null) : null;
        if (! $m || ! self::kena($batas, $m[0])) {
            return null;
        }
        $jam = self::malam($m[0], (string) ($batas['jam'] ?? ''));

        return $jam && $m[1] >= $jam[1] ? (string) $batas['jam'] : null;
    }

    public static function wajibDp(string $date, string $time, mixed $aturan): bool
    {
        $m = self::malam($date, $time);

        return $m && self::kena(is_array($aturan) ? ($aturan['wajibDp'] ?? null) : null, $m[0]);
    }

    /** The chat's /dp flow: the table is held first, the payment link follows and an unpaid one is cancelled by itself. */
    private static function lewatLinkBayar(array $row): bool
    {
        return str_starts_with((string) ($row['id'] ?? ''), 'wa-') && ($row['source'] ?? '') === 'whatsapp';
    }

    public static function dpLengkap(array $row): bool
    {
        $dps = array_filter((array) ($row['dps'] ?? []), 'is_array');
        $jumlah = max((int) ($row['dpAmount'] ?? 0), array_sum(array_map(fn ($d) => (int) ($d['amount'] ?? 0), $dps)));
        $bukti = ! empty($row['dpProofData']) || array_filter($dps, fn ($d) => ! empty($d['proofData'])) !== [];

        return ($row['dpStatus'] ?? '') === 'Sudah' && $jumlah > 0 && $bukti;
    }

    /**
     * Refuse a write the rules forbid. $lama is the stored row ([] for a new one).
     *
     * @param  bool  $bolehLewati  the actor may save without DP by giving a reason
     */
    public static function periksa(array $row, array $lama, mixed $aturan, bool $bolehLewati): void
    {
        $walkIn = ($row['source'] ?? '') === 'Walk-in' && ($row['status'] ?? '') === 'Datang';
        if (! is_array($aturan) || ! empty($row['vip']) || $walkIn) {
            return;
        }
        [$date, $time] = [(string) ($row['date'] ?? ''), (string) ($row['time'] ?? '')];
        $malam = self::malam($date, $time);
        if (! $malam) {
            return;
        }
        $malamLama = ! empty($lama['vip']) ? null : self::malam((string) ($lama['date'] ?? ''), (string) ($lama['time'] ?? ''));
        $hari = self::HARI[Carbon::parse($malam[0])->dayOfWeek];

        if ($malam !== $malamLama && ($batas = self::lewatBatas($date, $time, $aturan))) {
            throw new RuntimeException("Reservasi $hari malam hanya untuk jam datang sebelum ".str_replace(':', '.', $batas).'. Pilih jam yang lebih awal.');
        }
        if ($malam[0] === ($malamLama[0] ?? null) || ! self::wajibDp($date, $time, $aturan) || self::dpLengkap($row) || self::lewatLinkBayar($row)) {
            return;
        }
        if (! $bolehLewati) {
            throw new RuntimeException("Reservasi hari $hari wajib DP. Isi nominal dan bukti DP dulu.");
        }
        if (trim((string) ($row['tanpaDpAlasan'] ?? '')) === '') {
            throw new RuntimeException("Reservasi hari $hari wajib DP. Isi DP-nya, atau tulis alasan tanpa DP.");
        }
    }

    /** Request rules of PUT /master/aturanReservasi. */
    public static function validasi(): array
    {
        $r = ['value' => ['required', 'array:batasJam,wajibDp'], 'value.batasJam' => ['required', 'array:aktif,hari,tanggal,jam'],
            'value.batasJam.jam' => ['required', 'date_format:H:i'], 'value.wajibDp' => ['required', 'array:aktif,hari,tanggal']];
        foreach (['batasJam', 'wajibDp'] as $k) {
            $r += ["value.$k.aktif" => ['required', 'boolean:strict'], "value.$k.hari" => ['present', 'array', 'list', 'max:7'],
                "value.$k.hari.*" => ['integer:strict', 'between:0,6', 'distinct'], "value.$k.tanggal" => ['present', 'array', 'list', 'max:200'],
                "value.$k.tanggal.*" => ['date_format:Y-m-d', 'distinct']];
        }

        return $r;
    }
}
