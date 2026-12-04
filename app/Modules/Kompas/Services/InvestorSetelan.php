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
 *   feeSembunyi [kunci]  — management fee deposits a plain investor does not see
 *                          (owner, 3 Dec 2026); admin and management always see all
 *   slot    {recordId, penerima: [{akunId, nama, persen}]}  — the dividends of one
 *           investor record (PT. Laksamana Indonesia Nusantara, 2 slots) split
 *           among people like the fee (owner, 4 Dec 2026). recordId null = the
 *           Brankas record whose name contains "Laksamana Indonesia Nusantara".
 *
 * Management fee figures come from Finance → Brankas: every return with
 * jenis `management_fee`, plus every return on the "management-fee" record.
 * A recipient sees the total and only their own share; the full list is the
 * investor admin's (filtered HERE, never in the browser).
 */
class InvestorSetelan
{
    /** Owner, 28 Nov 2026: three roles, each with fixed pages (the matrix is no longer used). */
    public const PERAN = ['investor', 'management', 'admin'];

    /** Roles of the first version, read as their nearest new role. */
    private const PERAN_LAMA = ['mitra' => 'investor', 'pengurus' => 'management'];

    /**
     * Dec 2026: `eventdetail` opens one event's detail from Upcoming Event
     * (1 = without money figures, 2 = full, like a Radar admin) and `hiburan`
     * the MC / DJ / Band roster (Event › Talent Schedule).
     */
    public const HALAMAN = ['labarugi', 'dividen', 'fee', 'event', 'eventdetail', 'hiburan', 'promo', 'akses'];

    private const BERKAS = 'investor/setelan.json';

    /** Owner, 30 Nov 2026: per role, whether Dividen shows every investor or only its own record (fee recipients are always visible). Set in Kelola Akses. */
    public const LIHAT_SEMUA_BAWAAN = ['investor' => false, 'management' => true, 'admin' => true];

    /**
     * Default level per role and page (0 none, 1 view, 2 change); Kelola Akses
     * may override any of them per role (the stored matrix):
     *   investor   — everything except Management Fee; no Kelola Akses
     *   management — everything; no Kelola Akses
     *   admin      — everything, and manages Kelola Akses
     * Laba Rugi is read-only for all: it is refreshed from Analytics only.
     * Dividen: 1 = only the viewer's own investor record, 2 = every investor.
     * Detail event: 1 = without money figures, 2 = full (owner, 4 Dec 2026).
     */
    public const BAWAAN = [
        'investor' => ['labarugi' => 1, 'dividen' => 1, 'fee' => 0, 'event' => 1, 'eventdetail' => 0, 'hiburan' => 1, 'promo' => 1, 'akses' => 0],
        'management' => ['labarugi' => 1, 'dividen' => 2, 'fee' => 1, 'event' => 1, 'eventdetail' => 2, 'hiburan' => 1, 'promo' => 1, 'akses' => 0],
        'admin' => ['labarugi' => 1, 'dividen' => 2, 'fee' => 1, 'event' => 1, 'eventdetail' => 2, 'hiburan' => 1, 'promo' => 1, 'akses' => 2],
    ];

    /**
     * The viewer's level per page, from their role. The module admin of
     * investor counts as role admin. A seat in the fee composition always opens
     * the fee page (their own share), whatever the role. `admin` = may manage
     * Kelola Akses and see every fee recipient.
     *
     * @return array{peran: string, admin: bool, penerimaFee: bool, tingkat: array<string, int>}
     */
    public function izin(string $uid, bool $admin): array
    {
        $s = $this->baca();
        $peran = self::peranDari($s['roles'][$uid] ?? 'investor');
        if ($admin) {
            $peran = 'admin';
        }
        $penerima = $this->penerima($uid) !== null;
        // the role's levels: the stored matrix (Kelola Akses) over the defaults
        $t = [];
        foreach (self::HALAMAN as $h) {
            $t[$h] = (int) ($s['matrix'][$peran][$h] ?? self::BAWAAN[$peran][$h]);
        }
        $t['labarugi'] = min($t['labarugi'], 1); // refresh lives in Analytics
        if ($peran === 'admin') {
            $t['akses'] = 2; // the admin role can never lock itself out of Kelola Akses
        }
        if ($admin) {
            $t = array_map(fn ($v) => max($v, 1), $t); // the module admin opens everything
            $t['akses'] = 2;
            $t['dividen'] = 2;
            $t['eventdetail'] = 2;
            $t['labarugi'] = 1;
        }
        if ($penerima) {
            $t['fee'] = max($t['fee'], 1);
        }
        $semua = $admin || (bool) ($s['lihatSemua'][$peran] ?? self::LIHAT_SEMUA_BAWAAN[$peran]);
        // Dividen: the "see everyone" switch decides own record (1) or every investor (2)
        $t['dividen'] = $t['dividen'] >= 1 ? ($semua ? 2 : 1) : 0;

        return ['peran' => $peran, 'admin' => $t['akses'] >= 2, 'penerimaFee' => $penerima, 'lihatSemua' => $semua, 'tingkat' => $t];
    }

    /** Sees every investor and every fee recipient, or only their own data: the role's switch in Kelola Akses. */
    public static function lihatSemua(array $izin): bool
    {
        return (bool) ($izin['lihatSemua'] ?? false);
    }

    private static function peranDari(mixed $p): string
    {
        $p = is_string($p) ? (self::PERAN_LAMA[$p] ?? $p) : 'investor';

        return in_array($p, self::PERAN, true) ? $p : 'investor';
    }

    /** @return array{matrix: array, roles: array, fee: array{penerima: array}, lihatSemua: array, feeSembunyi: list<string>} */
    public function baca(): array
    {
        $disk = Storage::disk('local');
        $d = $disk->exists(self::BERKAS) ? json_decode((string) $disk->get(self::BERKAS), true) : null;
        $d = is_array($d) ? $d : [];

        return [
            'matrix' => is_array($d['matrix'] ?? null) ? $d['matrix'] : [],
            'roles' => array_map(fn ($p) => self::peranDari($p), is_array($d['roles'] ?? null) ? $d['roles'] : []),
            'fee' => ['penerima' => array_values(is_array($d['fee']['penerima'] ?? null) ? $d['fee']['penerima'] : [])],
            'lihatSemua' => array_map('boolval', array_intersect_key(is_array($d['lihatSemua'] ?? null) ? $d['lihatSemua'] : [], self::LIHAT_SEMUA_BAWAAN)),
            'feeSembunyi' => array_values(array_filter(is_array($d['feeSembunyi'] ?? null) ? $d['feeSembunyi'] : [], fn ($k) => is_string($k) && preg_match('/^[0-9a-f]{16}$/', $k))),
            'slot' => [
                'recordId' => is_string($d['slot']['recordId'] ?? null) && $d['slot']['recordId'] !== '' ? $d['slot']['recordId'] : null,
                'penerima' => array_values(is_array($d['slot']['penerima'] ?? null) ? $d['slot']['penerima'] : []),
            ],
        ];
    }

    /**
     * A management fee deposit's key. Brankas returns carry no id, so the key is
     * the record + date + amount + the n-th identical deposit on that record.
     * Finance editing the date or amount of a hidden deposit makes it a new
     * deposit (visible again): the admin hides it again.
     */
    public static function kunciFee(string $record, string $tgl, float $nominal, int $ke): string
    {
        return substr(hash('sha256', $record.'|'.$tgl.'|'.$nominal.'|'.$ke), 0, 16);
    }

    /** Roles that always see every management fee deposit and the full total (owner, 3 Dec 2026). */
    public static function lihatSemuaFee(array $izin): bool
    {
        return in_array($izin['peran'] ?? '', ['admin', 'management'], true);
    }

    /** Shows (true) or hides (false) one deposit from plain investors. */
    public function aturTampilFee(string $kunci, bool $tampil): array
    {
        $s = $this->baca();
        $set = array_values(array_diff($s['feeSembunyi'], [$kunci]));
        if (! $tampil) {
            $set[] = $kunci;
        }
        $s['feeSembunyi'] = $set;
        Storage::disk('local')->put(self::BERKAS, (string) json_encode($s, JSON_UNESCAPED_UNICODE));

        return $s;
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
        if (array_key_exists('lihatSemua', $body)) {
            if (! is_array($body['lihatSemua'])) {
                return ['ok' => false, 'error' => 'lihatSemua harus objek'];
            }
            $ls = [];
            foreach (self::PERAN as $p) {
                if (array_key_exists($p, $body['lihatSemua'])) {
                    $ls[$p] = (bool) $body['lihatSemua'][$p];
                }
            }
            $s['lihatSemua'] = $ls;
        }
        if (array_key_exists('fee', $body)) {
            $k = self::komposisi($body['fee']['penerima'] ?? null, 'fee.penerima');
            if (isset($k['error'])) {
                return ['ok' => false, 'error' => $k['error']];
            }
            $s['fee'] = ['penerima' => $k['penerima']];
        }
        if (array_key_exists('slot', $body)) {
            $k = self::komposisi($body['slot']['penerima'] ?? null, 'slot.penerima');
            if (isset($k['error'])) {
                return ['ok' => false, 'error' => $k['error']];
            }
            $rec = $body['slot']['recordId'] ?? null;
            $s['slot'] = ['recordId' => is_string($rec) && trim($rec) !== '' ? mb_substr(trim($rec), 0, 64) : null, 'penerima' => $k['penerima']];
        }
        Storage::disk('local')->put(self::BERKAS, (string) json_encode($s, JSON_UNESCAPED_UNICODE));

        return ['ok' => true, 'data' => $s];
    }

    /**
     * A recipient list: distinct Office accounts, each above 0%, summing to 100%
     * (an empty list is allowed: nobody set yet).
     *
     * @return array{penerima?: list<array>, error?: string}
     */
    private static function komposisi(mixed $daftar, string $nama): array
    {
        if (! is_array($daftar)) {
            return ['error' => $nama.' harus daftar'];
        }
        $out = [];
        $total = 0.0;
        $sudah = [];
        foreach ($daftar as $p) {
            $akun = trim((string) ($p['akunId'] ?? ''));
            $persen = round((float) ($p['persen'] ?? 0), 2);
            if ($akun === '' || $persen <= 0 || isset($sudah[$akun])) {
                return ['error' => 'Tiap penerima butuh akun Office yang berbeda dan persen di atas 0.'];
            }
            $sudah[$akun] = true;
            $total += $persen;
            $out[] = ['akunId' => $akun, 'nama' => mb_substr(trim((string) ($p['nama'] ?? '')), 0, 80), 'persen' => $persen];
        }
        if ($out && abs($total - 100) > 0.01) {
            return ['error' => 'Jumlah persen penerima harus 100%, sekarang '.rtrim(rtrim(number_format($total, 2, ',', ''), '0'), ',').'%.'];
        }

        return ['penerima' => $out];
    }

    /** The viewer's row in the fee composition, or (a seat in the 2-slot split) that row; null when in neither. */
    public function penerima(string $uid): ?array
    {
        $s = $this->baca();
        foreach ([...$s['fee']['penerima'], ...$s['slot']['penerima']] as $p) {
            if (($p['akunId'] ?? '') === $uid) {
                return $p;
            }
        }

        return null;
    }

    /** Brankas investor records an admin may pick for the 2-slot split: [{id, nama, kepemilikan}]. */
    public static function pilihanRekaman(?array $inv): array
    {
        $out = [];
        foreach (is_array($inv) ? $inv : [] as $i) {
            if (is_array($i) && ($i['id'] ?? null) !== 'management-fee' && is_string($i['id'] ?? null)) {
                $out[] = ['id' => $i['id'], 'nama' => (string) ($i['name'] ?? ''), 'kepemilikan' => KompasState::num($i['ownership'] ?? 0)];
            }
        }

        return $out;
    }

    /** The Brankas record behind the 2-slot split: the chosen one, else the one named "Laksamana Indonesia Nusantara". */
    private static function rekamanSlot(?array $inv, ?string $recordId): ?array
    {
        foreach (is_array($inv) ? $inv : [] as $i) {
            if (! is_array($i) || ($i['id'] ?? null) === 'management-fee') {
                continue;
            }
            if ($recordId !== null ? ($i['id'] ?? null) === $recordId : stripos((string) ($i['name'] ?? ''), 'laksamana indonesia nusantara') !== false) {
                return $i;
            }
        }

        return null;
    }

    /**
     * Management fee deposits and/or the 2-slot record's dividends from Brankas,
     * per month, with the viewer's share. $sumber: `fee` (management fee),
     * `slot` (the 2-slot record, split by its own composition) or `gabung`
     * (both: amounts add up; a person's share = their fee share + their slot share).
     * $admin: every recipient; otherwise only the viewer's own row.
     *
     * @return array<string, mixed>
     */
    public function managementFee(string $uid, bool $admin, string $sumber = 'fee'): array
    {
        $sumber = in_array($sumber, ['fee', 'slot', 'gabung'], true) ? $sumber : 'fee';
        try {
            $inv = app(Brankas::class)->read()['data']['investor'] ?? null;
        } catch (Throwable) {
            $inv = null;
        }
        $s = $this->baca();
        $gagal = ! is_array($inv);

        // management fee: the "management-fee" record plus every return of kind management_fee
        $fee = [];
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
                    $fee[] = ['tgl' => $t, 'nominal' => $n, 'sumber' => 'fee'];
                }
            }
        }

        // the 2-slot record's own dividends (its returns that are not management fee)
        $rek = self::rekamanSlot($inv, $s['slot']['recordId']);
        $slot = [];
        foreach ($rek && is_array($rek['returns'] ?? null) ? $rek['returns'] : [] as $r) {
            if (! is_array($r) || ($r['jenis'] ?? null) === 'management_fee') {
                continue;
            }
            $t = KompasState::tgl($r['date'] ?? '');
            $n = KompasState::num($r['amount'] ?? 0);
            if ($t && $n) {
                $slot[] = ['tgl' => $t, 'nominal' => $n, 'sumber' => 'slot'];
            }
        }
        $totalFee = array_sum(array_column($fee, 'nominal'));
        $totalSlot = array_sum(array_column($slot, 'nominal'));

        $riwayat = match ($sumber) {
            'fee' => $fee, 'slot' => $slot, default => [...$fee, ...$slot],
        };
        usort($riwayat, fn ($a, $b) => strcmp($b['tgl'], $a['tgl']));
        $perBulan = [];
        foreach ($riwayat as $x) {
            $b = substr($x['tgl'], 0, 7);
            $perBulan[$b] = ($perBulan[$b] ?? 0) + $x['nominal'];
        }
        ksort($perBulan);
        $total = array_sum(array_column($riwayat, 'nominal'));

        // per person: their share of each source they sit in
        $orang = [];
        $pakai = ['fee' => $sumber !== 'slot', 'slot' => $sumber !== 'fee'];
        foreach (['fee' => [$s['fee']['penerima'], $totalFee], 'slot' => [$s['slot']['penerima'], $totalSlot]] as $src => [$daftar, $tot]) {
            if (! $pakai[$src]) {
                continue;
            }
            foreach ($daftar as $p) {
                $id = (string) $p['akunId'];
                $o = $orang[$id] ?? ['akunId' => $id, 'nama' => $p['nama'], 'persenFee' => null, 'persenSlot' => null, 'nominalFee' => 0.0, 'nominalSlot' => 0.0];
                $o['nama'] = $o['nama'] !== '' ? $o['nama'] : $p['nama'];
                $o[$src === 'fee' ? 'persenFee' : 'persenSlot'] = $p['persen'];
                $o[$src === 'fee' ? 'nominalFee' : 'nominalSlot'] = round($tot * $p['persen'] / 100);
                $orang[$id] = $o;
            }
        }
        $orang = array_map(function ($o) use ($sumber) {
            $o['nominal'] = $o['nominalFee'] + $o['nominalSlot'];
            // one source: the familiar single percent; combined: no single percent
            $o['persen'] = match ($sumber) {
                'fee' => $o['persenFee'], 'slot' => $o['persenSlot'], default => null,
            };

            return $o;
        }, array_values($orang));
        $saya = null;
        foreach ($orang as $o) {
            if ($o['akunId'] === $uid) {
                $saya = $o;
            }
        }

        return [
            'sumber' => $sumber,
            'total' => $total,
            'totalFee' => $totalFee,
            'totalSlot' => $totalSlot,
            'perBulan' => $perBulan,
            'riwayat' => $riwayat,
            'saya' => $saya,
            'penerima' => $admin ? $orang : null,
            'slot' => $rek ? ['recordId' => (string) ($rek['id'] ?? ''), 'nama' => (string) ($rek['name'] ?? ''), 'kepemilikan' => KompasState::num($rek['ownership'] ?? 0)] : null,
            'gagal' => $gagal,
        ];
    }
}
