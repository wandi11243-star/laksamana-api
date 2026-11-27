<?php

namespace App\Modules\Kompas\Services;

use App\Modules\Finance\Services\Brankas;
use Illuminate\Support\Facades\Storage;
use Throwable;

/**
 * Investor Compass settings (Nov 2026): the page × role matrix, the role per
 * user, and the Management Fee composition (who receives what share).
 * One JSON file (storage/app/private/investor/setelan.json), replaced whole
 * under If-Match = its version, like the other whole-state parts of kompas.
 *
 *   matrix  {role: {page: 0|1|2}}  — only the DIFF from the defaults is stored
 *   roles   {userId: role}
 *   fee     {penerima: [{akunId, nama, persen}]}  — shares sum to 100
 *
 * Management fee figures come from Finance → Brankas: every return with
 * jenis `management_fee`, plus every return on the "management-fee" record.
 * A recipient sees the total and only their own share; the full list is the
 * investor admin's (filtered HERE, never in the browser).
 */
class InvestorSetelan
{
    public const PERAN = ['investor', 'mitra', 'pengurus'];

    public const HALAMAN = ['labarugi', 'dividen', 'fee', 'event', 'promo', 'akses'];

    private const BERKAS = 'investor/setelan.json';

    /** Default level per role and page (0 none, 1 view, 2 change); the stored matrix overrides. */
    public const BAWAAN = [
        'investor' => ['labarugi' => 1, 'dividen' => 1, 'fee' => 1, 'event' => 1, 'promo' => 1, 'akses' => 0],
        'mitra' => ['labarugi' => 1, 'dividen' => 0, 'fee' => 1, 'event' => 1, 'promo' => 1, 'akses' => 0],
        'pengurus' => ['labarugi' => 2, 'dividen' => 1, 'fee' => 1, 'event' => 1, 'promo' => 1, 'akses' => 1],
    ];

    /**
     * The viewer's level per page. The investor admin has 2 everywhere. The fee
     * page also needs a seat in the fee composition (or admin): its level alone
     * never opens it.
     *
     * @return array{peran: string, admin: bool, penerimaFee: bool, tingkat: array<string, int>}
     */
    public function izin(string $uid, bool $admin): array
    {
        $s = $this->baca();
        $peran = $s['roles'][$uid] ?? 'investor';
        $peran = in_array($peran, self::PERAN, true) ? $peran : 'investor';
        $penerima = $this->penerima($uid) !== null;
        $t = [];
        foreach (self::HALAMAN as $h) {
            $lv = $admin ? 2 : (int) ($s['matrix'][$peran][$h] ?? self::BAWAAN[$peran][$h]);
            if ($h === 'fee' && ! $admin && ! $penerima) {
                $lv = 0;
            }
            $t[$h] = $lv;
        }

        return ['peran' => $peran, 'admin' => $admin, 'penerimaFee' => $penerima, 'tingkat' => $t];
    }

    /** @return array{matrix: array, roles: array, fee: array{penerima: array}} */
    public function baca(): array
    {
        $disk = Storage::disk('local');
        $d = $disk->exists(self::BERKAS) ? json_decode((string) $disk->get(self::BERKAS), true) : null;
        $d = is_array($d) ? $d : [];

        return [
            'matrix' => is_array($d['matrix'] ?? null) ? $d['matrix'] : [],
            'roles' => is_array($d['roles'] ?? null) ? $d['roles'] : [],
            'fee' => ['penerima' => array_values(is_array($d['fee']['penerima'] ?? null) ? $d['fee']['penerima'] : [])],
        ];
    }

    public static function versi(array $s): string
    {
        return substr(hash('sha256', (string) json_encode($s)), 0, 16);
    }

    /**
     * Replaces the parts present in $body. Returns the new state, or an error.
     *
     * @return array{ok: bool, error?: string, data?: array}
     */
    public function simpan(array $body): array
    {
        $s = $this->baca();
        if (array_key_exists('matrix', $body)) {
            if (! is_array($body['matrix'])) {
                return ['ok' => false, 'error' => 'matrix harus objek'];
            }
            $m = [];
            foreach ($body['matrix'] as $peran => $baris) {
                if (! in_array($peran, self::PERAN, true) || ! is_array($baris)) {
                    continue;
                }
                foreach ($baris as $hal => $tk) {
                    if (in_array($hal, self::HALAMAN, true) && in_array($tk, [0, 1, 2], true)) {
                        $m[$peran][$hal] = $tk;
                    }
                }
            }
            $s['matrix'] = $m;
        }
        if (array_key_exists('roles', $body)) {
            if (! is_array($body['roles'])) {
                return ['ok' => false, 'error' => 'roles harus objek'];
            }
            $r = [];
            foreach ($body['roles'] as $uid => $peran) {
                if (is_string($peran) && in_array($peran, self::PERAN, true) && trim((string) $uid) !== '') {
                    $r[trim((string) $uid)] = $peran;
                }
            }
            $s['roles'] = $r;
        }
        if (array_key_exists('fee', $body)) {
            $daftar = $body['fee']['penerima'] ?? null;
            if (! is_array($daftar)) {
                return ['ok' => false, 'error' => 'fee.penerima harus daftar'];
            }
            $out = [];
            $total = 0.0;
            $sudah = [];
            foreach ($daftar as $p) {
                $akun = trim((string) ($p['akunId'] ?? ''));
                $persen = round((float) ($p['persen'] ?? 0), 2);
                if ($akun === '' || $persen <= 0 || isset($sudah[$akun])) {
                    return ['ok' => false, 'error' => 'Tiap penerima butuh akun Office yang berbeda dan persen di atas 0.'];
                }
                $sudah[$akun] = true;
                $total += $persen;
                $out[] = ['akunId' => $akun, 'nama' => mb_substr(trim((string) ($p['nama'] ?? '')), 0, 80), 'persen' => $persen];
            }
            if ($out && abs($total - 100) > 0.01) {
                return ['ok' => false, 'error' => 'Jumlah persen penerima harus 100%, sekarang '.rtrim(rtrim(number_format($total, 2, ',', ''), '0'), ',').'%.'];
            }
            $s['fee'] = ['penerima' => $out];
        }
        Storage::disk('local')->put(self::BERKAS, (string) json_encode($s, JSON_UNESCAPED_UNICODE));

        return ['ok' => true, 'data' => $s];
    }

    /** The viewer's row in the fee composition, or null. */
    public function penerima(string $uid): ?array
    {
        foreach ($this->baca()['fee']['penerima'] as $p) {
            if (($p['akunId'] ?? '') === $uid) {
                return $p;
            }
        }

        return null;
    }

    /**
     * Management fee deposits from Brankas, per month, with the viewer's share.
     * $admin: the whole composition; otherwise only the viewer's own row.
     *
     * @return array<string, mixed>
     */
    public function managementFee(string $uid, bool $admin): array
    {
        try {
            $inv = app(Brankas::class)->read()['data']['investor'] ?? null;
        } catch (Throwable) {
            $inv = null;
        }
        $riwayat = [];
        $gagal = ! is_array($inv);
        foreach (is_array($inv) ? $inv : [] as $i) {
            if (! is_array($i)) {
                continue;
            }
            $barisFee = ($i['id'] ?? null) === 'management-fee';
            foreach (is_array($i['returns'] ?? null) ? $i['returns'] : [] as $r) {
                if (! is_array($r) || (! $barisFee && ($r['jenis'] ?? null) !== 'management_fee')) {
                    continue;
                }
                $t = KompasState::tgl($r['date'] ?? '');
                $n = KompasState::num($r['amount'] ?? 0);
                if ($t && $n) {
                    $riwayat[] = ['tgl' => $t, 'nominal' => $n];
                }
            }
        }
        usort($riwayat, fn ($a, $b) => strcmp($b['tgl'], $a['tgl']));
        $perBulan = [];
        foreach ($riwayat as $x) {
            $b = substr($x['tgl'], 0, 7);
            $perBulan[$b] = ($perBulan[$b] ?? 0) + $x['nominal'];
        }
        ksort($perBulan);
        $total = array_sum(array_column($riwayat, 'nominal'));
        $semua = $this->baca()['fee']['penerima'];
        $saya = null;
        foreach ($semua as $p) {
            if ($p['akunId'] === $uid) {
                $saya = $p + ['nominal' => round($total * $p['persen'] / 100)];
            }
        }

        return [
            'total' => $total,
            'perBulan' => $perBulan,
            'riwayat' => $riwayat,
            'saya' => $saya,
            'penerima' => $admin ? array_map(fn ($p) => $p + ['nominal' => round($total * $p['persen'] / 100)], $semua) : null,
            'gagal' => $gagal,
        ];
    }
}
