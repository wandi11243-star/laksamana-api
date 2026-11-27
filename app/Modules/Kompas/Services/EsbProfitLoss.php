<?php

namespace App\Modules\Kompas\Services;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;

/**
 * ESB Core API — Profit & Loss month-to-month (GET /report/profit-loss/month-to-month),
 * for Analytics › Pengeluaran. Unlike the POS sales API (EsbSales, static token),
 * ESB Core issues a JWT from POST /auth/login; the username/password live in
 * server config only (services.esb_core) and the token is cached server side.
 *
 * The report is reshaped into {periods, sections{key: {total, periods, accounts}}}:
 * the per-area detail rows of ESB are summed per period. EBITDA and "dana keluar"
 * are derived here so every client reads the same figures:
 *   dana keluar = HPP + beban operasional (cash out)
 *   EBITDA      = penjualan − diskon − HPP − beban operasional
 *   depresiasi  = depreciation & amortization, non-cash, shown separately
 *   EBIT        = EBITDA − depresiasi
 */
class EsbProfitLoss
{
    public const DEFAULT_URL = 'https://services.esb.co.id/core';

    private const SECTIONS = ['sales', 'discounts', 'cogs', 'operationalExpenses', 'depreciationAmortizationExpenses', 'otherExpenses', 'interests', 'taxes'];

    private const TOKEN_KEY = 'esb_core_token';

    private const RIWAYAT_MAX = 20;

    /**
     * The report saved by the last Refresh for $year, so opening the page never
     * calls ESB: {laporan: reshaped report|null, diambil: ISO time|null, oleh, riwayat[]}.
     *
     * @return array<string, mixed>
     */
    public function simpanan(mixed $year): array
    {
        $year = filter_var($year, FILTER_VALIDATE_INT);
        if ($year === false || $year < 2000 || $year > 2100) {
            return self::fail('invalid_request', 422, 'Tahun tidak sah.');
        }

        return ['ok' => true, 'data' => self::baca($year)];
    }

    /**
     * Asks ESB again, saves the report on success and logs every attempt (also a
     * failed one) in the year's refresh history. A failure keeps the last good report.
     *
     * @return array<string, mixed>
     */
    public function refresh(mixed $year, string $oleh, array $branchIds = [], array $areaIds = []): array
    {
        $out = $this->monthToMonth($year, $branchIds, $areaIds);
        if (in_array($out['code'] ?? null, ['invalid_request', 'esb_not_configured'], true)) {
            return $out;
        }
        $year = (int) $year;
        $s = self::baca($year);
        $kini = now()->toIso8601String();
        array_unshift($s['riwayat'], array_filter(
            ['waktu' => $kini, 'oleh' => $oleh, 'ok' => (bool) $out['ok'], 'pesan' => $out['ok'] ? null : $out['error']],
            fn ($v) => $v !== null,
        ));
        $s['riwayat'] = array_slice($s['riwayat'], 0, self::RIWAYAT_MAX);
        if ($out['ok']) {
            $s['laporan'] = $out['data'];
            $s['diambil'] = $kini;
            $s['oleh'] = $oleh;
        }
        Storage::disk('local')->put(self::berkas($year), (string) json_encode($s, JSON_UNESCAPED_UNICODE));

        return $out['ok'] ? ['ok' => true, 'data' => $s] : $out;
    }

    private static function berkas(int $year): string
    {
        return "esb-profit-loss/$year.json";
    }

    /** @return array{laporan: ?array, diambil: ?string, oleh: ?string, riwayat: array} */
    private static function baca(int $year): array
    {
        $disk = Storage::disk('local');
        $d = $disk->exists(self::berkas($year)) ? json_decode((string) $disk->get(self::berkas($year)), true) : null;
        $d = is_array($d) ? $d : [];

        return [
            'laporan' => is_array($d['laporan'] ?? null) ? $d['laporan'] : null,
            'diambil' => $d['diambil'] ?? null,
            'oleh' => $d['oleh'] ?? null,
            'riwayat' => is_array($d['riwayat'] ?? null) ? array_values($d['riwayat']) : [],
        ];
    }

    /** @return array<string, mixed> */
    public function monthToMonth(mixed $year, array $branchIds = [], array $areaIds = []): array
    {
        $user = trim((string) config('services.esb_core.username'));
        $pass = (string) config('services.esb_core.password');
        if ($user === '' || $pass === '') {
            return self::fail('esb_not_configured', 503, 'Akun ESB Core belum dipasang di server (ESB_CORE_USERNAME / ESB_CORE_PASSWORD).');
        }
        $year = filter_var($year, FILTER_VALIDATE_INT);
        if ($year === false || $year < 2000 || $year > 2100) {
            return self::fail('invalid_request', 422, 'Tahun tidak sah.');
        }
        foreach ([$branchIds, $areaIds] as $ids) {
            foreach ($ids as $id) {
                if (filter_var($id, FILTER_VALIDATE_INT) === false) {
                    return self::fail('invalid_request', 422, 'ID cabang/area harus angka.');
                }
            }
        }

        $query = array_filter([
            'year' => (string) $year,
            // ESB returns January up to `month`: the current year stops at this month, a past year runs to December
            'month' => $year === (int) now()->format('Y') ? (int) now()->format('n') : ($year > (int) now()->format('Y') ? 1 : 12),
            'branchIDs' => array_map('intval', $branchIds) ?: null,
            'areaIDs' => array_map('intval', $areaIds) ?: null,
        ], fn ($v) => $v !== null);

        try {
            $res = $this->get('/report/profit-loss/month-to-month', $query);
            // a cached token may have expired early: log in again once
            if ($res instanceof Response && in_array($res->status(), [401, 403], true)) {
                Cache::forget(self::TOKEN_KEY);
                $res = $this->get('/report/profit-loss/month-to-month', $query);
            }
        } catch (ConnectionException $e) {
            return self::fail('esb_error', 502, 'ESB tidak terhubung: '.$e->getMessage());
        }
        if (is_array($res)) {
            return $res; // login failure
        }

        $code = $res->status();
        if ($code === 401 || $code === 403) {
            return self::fail('esb_token_rejected', 502, "ESB Core menolak akses laporan (HTTP $code). Cek hak akses akun ESB-nya.");
        }
        $d = $res->json();
        if ($code >= 400 || ! is_array($d) || ! is_array($d['result'] ?? null)) {
            $msg = is_array($d) && isset($d['message']) ? (string) $d['message'] : substr($res->body(), 0, 200);

            return self::fail('esb_error', 502, "ESB menjawab HTTP $code: $msg");
        }

        return ['ok' => true, 'data' => self::reshape($d['result'], $year)];
    }

    /** @return Response|array<string, mixed> */
    private function get(string $path, array $query): Response|array
    {
        $token = $this->token();
        if (is_array($token)) {
            return $token;
        }

        return Http::withToken($token)->acceptJson()->connectTimeout(15)->timeout(60)
            ->get(self::base().$path, $query);
    }

    /** @return string|array<string, mixed> token, or a failure */
    private function token(): string|array
    {
        $t = Cache::get(self::TOKEN_KEY);
        if (is_string($t) && $t !== '') {
            return $t;
        }
        $res = Http::acceptJson()->connectTimeout(15)->timeout(30)->post(self::base().'/auth/login', [
            'username' => trim((string) config('services.esb_core.username')),
            'password' => (string) config('services.esb_core.password'),
        ]);
        $t = $res->json('result.accessToken');
        if ($res->failed() || ! is_string($t) || $t === '') {
            return self::fail('esb_login_failed', 502, 'Login ESB Core gagal (HTTP '.$res->status().'). Username/password di server salah atau akunnya terkunci.');
        }
        // ESB does not document the lifetime; 30 minutes is safe, a 401 forces a new login anyway
        Cache::put(self::TOKEN_KEY, $t, now()->addMinutes(30));

        return $t;
    }

    private static function base(): string
    {
        return rtrim(trim((string) config('services.esb_core.url')) ?: self::DEFAULT_URL, '/');
    }

    /** @return array<string, mixed> */
    public static function reshape(array $r, int $year): array
    {
        // ESB (seen live, Nov 2026): details[].periods hold the months BEFORE the asked
        // month, keyed "January 2026"; the asked month itself is the row's `total`,
        // named by dynamicHeaders.totalInCurrentPeriod; `allTotal` is all of them.
        $current = (string) ($r['dynamicHeaders']['totalInCurrentPeriod'] ?? '');
        $periods = [];
        $series = function (array $row) use ($current, &$periods): array {
            $per = [];
            foreach (is_array($row['details'] ?? null) ? $row['details'] : [] as $det) {
                foreach (is_array($det['periods'] ?? null) ? $det['periods'] : [] as $p) {
                    $k = (string) ($p['key'] ?? '');
                    if ($k !== '') {
                        $periods[$k] = true;
                        $per[$k] = ($per[$k] ?? 0) + (float) ($p['value'] ?? 0);
                    }
                }
            }
            if ($current !== '' && ! isset($per[$current])) {
                $periods[$current] = true;
                $per[$current] = (float) ($row['total'] ?? 0);
            }

            return $per;
        };

        $sections = [];
        foreach (self::SECTIONS as $key) {
            $accounts = [];
            $sum = [];
            foreach (is_array($r[$key] ?? null) ? $r[$key] : [] as $acc) {
                if (! is_array($acc)) {
                    continue;
                }
                $per = $series($acc);
                foreach ($per as $k => $v) {
                    $sum[$k] = ($sum[$k] ?? 0) + $v;
                }
                $accounts[] = ['account' => (string) ($acc['account'] ?? ''), 'description' => (string) ($acc['description'] ?? ''), 'total' => array_sum($per), 'periods' => $per];
            }
            usort($accounts, fn ($a, $b) => abs($b['total']) <=> abs($a['total']));
            $sections[$key] = ['total' => array_sum($sum), 'periods' => $sum, 'accounts' => $accounts];
        }
        // ESB's own subtotals (netSales, EBITDA, EBIT) win over our arithmetic when sent
        $official = [];
        foreach (['netSales', 'earningBeforeInterestTaxDepreciationAmortization', 'earningBeforeInterestTax'] as $s) {
            if (is_array($r['summaries'][$s] ?? null)) {
                $official[$s] = $series($r['summaries'][$s]);
            }
        }

        $keys = array_keys($periods); // ESB order: January first
        $at = fn (string $s, ?string $k) => $k === null ? $sections[$s]['total'] : ($sections[$s]['periods'][$k] ?? 0);
        $of = fn (string $s, ?string $k) => isset($official[$s]) ? ($k === null ? array_sum($official[$s]) : ($official[$s][$k] ?? 0)) : null;
        $calc = function (?string $k) use ($at, $of) {
            $net = $of('netSales', $k) ?? $at('sales', $k) - abs($at('discounts', $k));
            $out = abs($at('cogs', $k)) + abs($at('operationalExpenses', $k));
            $dep = abs($at('depreciationAmortizationExpenses', $k));
            $ebitda = $of('earningBeforeInterestTaxDepreciationAmortization', $k) ?? $net - $out;

            return ['penjualanBersih' => $net, 'danaKeluar' => $out, 'hpp' => abs($at('cogs', $k)), 'operasional' => abs($at('operationalExpenses', $k)), 'ebitda' => $ebitda, 'depresiasi' => $dep, 'ebit' => $of('earningBeforeInterestTax', $k) ?? $ebitda - $dep];
        };

        return [
            'year' => $year,
            'periods' => $keys,
            'sections' => $sections,
            'ringkasan' => ['total' => $calc(null), 'perPeriode' => array_combine($keys, array_map($calc, $keys)) ?: []],
        ];
    }

    private static function fail(string $code, int $status, string $error): array
    {
        return ['ok' => false, 'code' => $code, 'status' => $status, 'error' => $error];
    }
}
