<?php

namespace App\Modules\Bd\Services;

/**
 * BD recurrence patterns — PHP port of the browser engine in
 * laksamana-office/deploy/bd/index.html (`parseUlang`, `labelUlang`,
 * `langkahUlang`, `deadlineBerikut`, `seriBerakhir`) and the agent wording in
 * bd-mysql/lib_agent.php (`agent_label_ulang`, versi 2026-10-27b).
 *
 * `t.ulang` stays one string: old presets keep their meaning, new presets
 * (`bulanan_ke`, `bulanan_akhir`, `tahunan`) read the weekday/date from the
 * deadline on every computation, and custom patterns are
 * `k/<tiap>/<satuan>/<hari csv>/<mode>/<akhir>` where akhir is `` (never),
 * `d:YYYY-MM-DD` or `x:N`. An unreadable string is not recurring (null).
 */
class BdUlang
{
    public const PRESETS = [
        'harian' => ['tiap' => 1, 'satuan' => 'hari'],
        'kerja' => ['tiap' => 1, 'satuan' => 'minggu', 'hari' => [1, 2, 3, 4, 5]],
        'mingguan' => ['tiap' => 1, 'satuan' => 'minggu'],
        'bulanan' => ['tiap' => 1, 'satuan' => 'bulan', 'mode' => 'tgl'],
        'bulanan_ke' => ['tiap' => 1, 'satuan' => 'bulan', 'mode' => 'ke'],
        'bulanan_akhir' => ['tiap' => 1, 'satuan' => 'bulan', 'mode' => 'akhir'],
        'tahunan' => ['tiap' => 1, 'satuan' => 'tahun'],
    ];

    private const HARI = ['Minggu', 'Senin', 'Selasa', 'Rabu', 'Kamis', 'Jumat', 'Sabtu'];

    private const HARI3 = ['Min', 'Sen', 'Sel', 'Rab', 'Kam', 'Jum', 'Sab'];

    /** Parse a pattern; null = not recurring. */
    public static function parse(mixed $u): ?array
    {
        if (! is_string($u)) {
            return null;
        }
        if (isset(self::PRESETS[$u])) {
            $p = self::PRESETS[$u];

            return [
                'tiap' => $p['tiap'], 'satuan' => $p['satuan'],
                'hari' => $p['hari'] ?? [], 'mode' => $p['mode'] ?? 'tgl',
                'akhir' => ['j' => ''], 'preset' => $u,
            ];
        }
        if (! str_starts_with($u, 'k/')) {
            return null;
        }
        $s = explode('/', $u);
        $tiap = (int) ($s[1] ?? 0);
        $sat = $s[2] ?? '';
        if (! ($tiap >= 1 && $tiap <= 99) || ! in_array($sat, ['hari', 'minggu', 'bulan', 'tahun'], true)) {
            return null;
        }
        $hari = [];
        foreach (explode(',', (string) ($s[3] ?? '')) as $x) {
            if (preg_match('/^[0-6]$/', $x) && ! in_array((int) $x, $hari, true)) {
                $hari[] = (int) $x;
            }
        }
        sort($hari);
        $mode = in_array($s[4] ?? '', ['tgl', 'ke', 'akhir'], true) ? $s[4] : 'tgl';
        $ak = (string) ($s[5] ?? '');
        $akhir = ['j' => ''];
        if (preg_match('/^d:\d{4}-\d{2}-\d{2}$/', $ak)) {
            $akhir = ['j' => 'd', 'tgl' => substr($ak, 2)];
        } elseif (preg_match('/^x:\d+$/', $ak) && (int) substr($ak, 2) >= 1) {
            $akhir = ['j' => 'x', 'kali' => (int) substr($ak, 2)];
        }

        return ['tiap' => $tiap, 'satuan' => $sat, 'hari' => $hari, 'mode' => $mode, 'akhir' => $akhir, 'preset' => ''];
    }

    public static function sah(mixed $u): bool
    {
        return self::parse($u) !== null;
    }

    /** Human words for a pattern, read against the deadline (agent_label_ulang). */
    public static function label(mixed $u, mixed $deadline = ''): string
    {
        $r = self::parse($u);
        if (! $r) {
            return '';
        }
        $dl = (string) ($deadline ?? '');
        $ok = self::tglSah($dl);
        $w = $ok ? (int) gmdate('w', gmmktime(0, 0, 0, (int) substr($dl, 5, 2), (int) substr($dl, 8, 2), (int) substr($dl, 0, 4))) : -1;
        $H = $w >= 0 ? self::HARI[$w] : '';
        $tgl = $ok ? (int) substr($dl, 8, 2) : 0;

        switch ($r['preset']) {
            case 'harian': return 'Setiap hari';
            case 'kerja': return 'Hari kerja (Sen-Jum)';
            case 'mingguan': return $H !== '' ? 'Setiap minggu hari '.$H : 'Setiap minggu';
            case 'bulanan': return $tgl ? 'Setiap bulan tanggal '.$tgl : 'Setiap bulan';
            case 'bulanan_ke': return $tgl ? 'Setiap bulan, '.$H.' ke-'.(int) ceil($tgl / 7) : 'Setiap bulan';
            case 'bulanan_akhir': return $H !== '' ? 'Setiap bulan, '.$H.' terakhir' : 'Setiap bulan';
            case 'tahunan': return 'Setiap tahun';
        }

        $n = $r['tiap'];
        $teks = $n > 1 ? "Setiap {$n} {$r['satuan']}" : "Setiap {$r['satuan']}";
        if ($r['satuan'] === 'minggu') {
            if (count($r['hari'])) {
                $nm = array_map(fn ($x) => self::HARI[(int) $x], $r['hari']);
                $teks .= ': '.implode(', ', $nm);
            } elseif ($H !== '') {
                $teks .= ' hari '.$H;
            }
        } elseif ($r['satuan'] === 'bulan' && $ok) {
            $d = new \DateTimeImmutable($dl);
            $tgl = (int) $d->format('d');
            $teks .= $r['mode'] === 'ke' ? ', '.$H.' ke-'.(int) ceil($tgl / 7)
                : ($r['mode'] === 'akhir' ? ', '.$H.' terakhir' : ' tanggal '.$tgl);
        } elseif ($r['satuan'] === 'tahun' && $ok) {
            $teks .= ' '.$dl;
        }
        $ak = $r['akhir'];
        if (($ak['j'] ?? '') === 'd') {
            $teks .= ', sampai '.self::tglTeks($ak['tgl']);
        } elseif (($ak['j'] ?? '') === 'x') {
            $teks .= ', '.(int) $ak['kali'].'x saja';
        }

        return $teks;
    }

    /** Alias kept for the agent surface (`berulangTeks`). */
    public static function berulangTeks(mixed $u, mixed $deadline = ''): string
    {
        return self::label($u, $deadline);
    }

    /** One step forward from a deadline. Months without a 5th weekday are skipped. */
    public static function langkah(string $iso, mixed $u): string
    {
        $r = self::parse($u);
        if (! $r) {
            return self::tambahHari($iso, 1);
        }
        $d = new \DateTimeImmutable($iso);
        $dow = (int) $d->format('w');
        if ($r['satuan'] === 'hari') {
            return self::tambahHari($iso, $r['tiap']);
        }
        if ($r['satuan'] === 'minggu') {
            if (! count($r['hari'])) {
                return self::tambahHari($iso, 7 * $r['tiap']);
            }
            for ($k = $dow + 1; $k <= 6; $k++) {
                if (in_array($k, $r['hari'], true)) {
                    return self::tambahHari($iso, $k - $dow);
                }
            }

            return self::tambahHari($iso, 7 * $r['tiap'] - $dow + $r['hari'][0]);
        }
        if ($r['satuan'] === 'tahun') {
            return self::tambahBulan($iso, 12 * $r['tiap']);
        }
        if (($r['mode'] ?? 'tgl') === 'tgl') {
            return self::tambahBulan($iso, $r['tiap']);
        }
        $n = (int) ceil((int) $d->format('d') / 7);
        $aman = 0;
        $m = $r['tiap'];
        while ($aman++ < 60) {
            $x = $d->modify('first day of this month')->modify("+$m months");
            $hasil = ($r['mode'] ?? '') === 'akhir'
                ? self::hariAkhirBulan((int) $x->format('Y'), (int) $x->format('m') - 1, $dow)
                : self::hariKeN((int) $x->format('Y'), (int) $x->format('m') - 1, $dow, $n);
            if ($hasil) {
                return $hasil;
            }
            $m += $r['tiap'];
        }

        return self::tambahBulan($iso, $r['tiap']);
    }

    /** First occurrence not in the past; a late Done skips ahead, never twins. */
    public static function deadlineBerikut(array $t, ?string $hariIni = null): ?string
    {
        $u = $t['ulang'] ?? '';
        $dl = $t['deadline'] ?? '';
        $pattern = self::parse($u);
        if (! $pattern || ! self::tglSah($dl)) {
            return null;
        }
        $hari = $hariIni ?? gmdate('Y-m-d');
        $n = self::langkah($dl, $u);
        if (self::tglSah($n) && $n < $hari && in_array($pattern['satuan'], ['hari', 'minggu'], true)) {
            $cycleDays = $pattern['tiap'] * ($pattern['satuan'] === 'minggu' ? 7 : 1);
            $days = (new \DateTimeImmutable($n))->diff(new \DateTimeImmutable($hari))->days;
            $n = self::tambahHari($n, intdiv($days, $cycleDays) * $cycleDays);
        }
        while (self::tglSah($n) && $n < $hari) {
            $n = self::langkah($n, $u);
        }

        return self::tglSah($n) ? $n : null;
    }

    /**
     * A custom `sampai tanggal / N kali` series is spent: `d:` past the next
     * date, `x:` once chain length (+ missed dates) reaches the quota. Ended
     * series birth nothing (`lahirkanUlang`) and never roll (`gulirUlang`).
     */
    public static function seriBerakhir(array $t, string $berikut, int $rantai = 0, int $terlewat = 0): bool
    {
        $r = self::parse($t['ulang'] ?? '');
        if (! $r || ($r['akhir']['j'] ?? '') === '') {
            return false;
        }
        if (($r['akhir']['j'] ?? '') === 'd') {
            return $berikut > $r['akhir']['tgl'];
        }

        return ($rantai + $terlewat) >= (int) $r['akhir']['kali'];
    }

    // ── dates (local calendar days, never UTC-shifted) ──

    public static function tglSah(mixed $d): bool
    {
        return is_string($d) && (bool) preg_match('/^\d{4}-\d{2}-\d{2}$/', $d);
    }

    private static function tambahHari(string $iso, int $n): string
    {
        return (new \DateTimeImmutable($iso))->modify("{$n} days")->format('Y-m-d');
    }

    private static function tambahBulan(string $iso, int $n): string
    {
        $d = new \DateTimeImmutable($iso);
        $tg = (int) $d->format('d');
        $x = $d->modify('first day of this month')->modify("+$n months");
        $akhir = (int) $x->format('t');

        return $x->setDate((int) $x->format('Y'), (int) $x->format('m'), min($tg, $akhir))->format('Y-m-d');
    }

    private static function hariKeN(int $th, int $bl0, int $dow, int $n): ?string
    {
        $x = new \DateTimeImmutable(sprintf('%04d-%02d-01', $th, $bl0 + 1));
        $geser = ($dow - (int) $x->format('w') + 7) % 7;
        $tg = 1 + $geser + ($n - 1) * 7;

        return $tg <= (int) $x->format('t') ? sprintf('%04d-%02d-%02d', $th, $bl0 + 1, $tg) : null;
    }

    private static function hariAkhirBulan(int $th, int $bl0, int $dow): string
    {
        $x = new \DateTimeImmutable(sprintf('%04d-%02d-%02d', $th, $bl0 + 1, cal_days_in_month(CAL_GREGORIAN, $bl0 + 1, $th)));
        $x = $x->modify('-'.(($x->format('w') - $dow + 7) % 7).' days');

        return $x->format('Y-m-d');
    }

    private static function tglTeks(string $d): string
    {
        if (! self::tglSah($d)) {
            return '';
        }
        $bln = ['Jan', 'Feb', 'Mar', 'Apr', 'Mei', 'Jun', 'Jul', 'Ags', 'Sep', 'Okt', 'Nov', 'Des'];
        $p = explode('-', $d);
        $w = (int) gmdate('w', gmmktime(0, 0, 0, (int) $p[1], (int) $p[2], (int) $p[0]));

        return self::HARI3[$w].', '.(int) $p[2].' '.$bln[(int) $p[1] - 1].' '.$p[0];
    }
}
