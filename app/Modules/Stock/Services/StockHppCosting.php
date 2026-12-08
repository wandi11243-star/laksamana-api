<?php

namespace App\Modules\Stock\Services;

/**
 * Recipe costing — a line-for-line port of laksamana-office-vue
 * `app/utils/stock-hpp.ts` (itself the old `deploy/stock/hpp/index.html`
 * rules, stock.md F.1–F.6), so a paged Daftar Resep can be costed on the
 * server and the client no longer downloads every ingredient, recipe and
 * product to show 25 rows. Keep both in step: the editor still costs live in
 * the browser with the TypeScript copy.
 *
 * Pure: build once per request with the three lists, then ask per recipe.
 */
final class StockHppCosting
{
    /** @var array<string, array> name → ingredient */
    private array $pb = [];

    /** @var array<string, array> "jenis|nama" and the first "nama" → recipe */
    private array $pr = [];

    /** @var array<string, array{satuanDasar:string, isi:array}> name → Purchasing measure */
    private array $produk = [];

    private const FAM = [
        'kg' => ['berat', 1], 'kilo' => ['berat', 1], 'kilogram' => ['berat', 1],
        'gram' => ['berat', 0.001], 'gr' => ['berat', 0.001], 'g' => ['berat', 0.001],
        'liter' => ['volume', 1], 'ltr' => ['volume', 1], 'l' => ['volume', 1],
        'ml' => ['volume', 0.001], 'cc' => ['volume', 0.001],
        'pcs' => ['hitung', 1], 'butir' => ['hitung', 1], 'btr' => ['hitung', 1], 'biji' => ['hitung', 1], 'buah' => ['hitung', 1],
    ];

    /**
     * @param  array<int, array>  $bahan  ingredient records
     * @param  array<int, array>  $resep  recipe records, in the API order (jenis, tipe, nama)
     * @param  iterable<string, object>  $produk  Purchasing products keyed by name
     */
    public function __construct(array $bahan, array $resep, iterable $produk)
    {
        foreach ($bahan as $b) {
            if (($b['nama'] ?? '') !== '' && $b['nama'] !== null) {
                $this->pb[self::low($b['nama'])] = $b;
            }
        }
        foreach ($resep as $r) {
            if (($r['nama'] ?? '') === '' || $r['nama'] === null) {
                continue;
            }
            $this->pr[self::low($r['jenis'] ?? '').'|'.self::low($r['nama'])] = $r;
            $this->pr[self::low($r['nama'])] ??= $r;
        }
        foreach ($produk as $nama => $p) {
            if ((string) $nama !== '') {
                $this->produk[self::low($nama)] = [
                    'satuanDasar' => (string) ($p->satuanDasar ?? ''),
                    'isi' => (array) ($p->isi ?? []),
                ];
            }
        }
    }

    public static function low(mixed $v): string
    {
        return mb_strtolower(trim(is_scalar($v) ? (string) $v : ''));
    }

    public static function num(mixed $v): float
    {
        return StockHpp::num($v);
    }

    public function recipe(array $r): ?array
    {
        return $this->pr[self::low($r['jenis'] ?? '').'|'.self::low($r['nama'] ?? '')] ?? null;
    }

    private function cariResep(string $nama, mixed $jenis): ?array
    {
        return $this->pr[self::low($jenis).'|'.self::low($nama)] ?? $this->pr[self::low($nama)] ?? null;
    }

    public static function per1(?array $b): float
    {
        if (! $b || self::num($b['qty_beli'] ?? 0) <= 0) {
            return 0.0;
        }

        return self::num($b['harga_beli'] ?? 0) / self::num($b['qty_beli']);
    }

    private static function fam(mixed $u): ?array
    {
        return self::FAM[self::low($u)] ?? null;
    }

    public static function konvFam(float $qty, mixed $dari, mixed $ke): ?float
    {
        $a = self::fam($dari);
        $b = self::fam($ke);
        if (! $a || ! $b) {
            return null;
        }
        if ($a[0] !== $b[0]) {
            $cair = fn ($x, $y) => $x === 'berat' && $y === 'volume';
            if (! $cair($a[0], $b[0]) && ! $cair($b[0], $a[0])) {
                return null;
            }
        }

        return $qty * $a[1] / $b[1];
    }

    private function infoPur(?array $b): ?array
    {
        if (! $b) {
            return null;
        }
        $p = $this->produk[self::low($b['nama'] ?? '')] ?? null;
        if ($p) {
            return $p;
        }
        $pas = (string) ($b['produk'] ?? '');

        return ($pas !== '' && $pas !== '-') ? ($this->produk[self::low($pas)] ?? null) : null;
    }

    private static function isiDari(?array $p, mixed $u): ?float
    {
        foreach ((array) ($p['isi'] ?? []) as $k => $v) {
            if (self::low($k) === self::low($u) && (float) $v > 0) {
                return (float) $v;
            }
        }

        return null;
    }

    private static function keDasar(float $qty, mixed $u, ?array $p): ?float
    {
        $d = trim((string) ($p['satuanDasar'] ?? ''));
        if ($d === '') {
            return null;
        }
        if (self::low($u) === self::low($d)) {
            return $qty;
        }
        $isi = self::isiDari($p, $u);

        return $isi !== null ? $qty * $isi : self::konvFam($qty, $u, $d);
    }

    private static function dariDasar(float $qty, mixed $u, ?array $p): ?float
    {
        $d = trim((string) ($p['satuanDasar'] ?? ''));
        if ($d === '') {
            return null;
        }
        if (self::low($u) === self::low($d)) {
            return $qty;
        }
        $isi = self::isiDari($p, $u);

        return $isi !== null ? $qty / $isi : self::konvFam($qty, $d, $u);
    }

    public static function konvSatuan(float $qty, mixed $dari, mixed $ke, ?array $pur): ?float
    {
        $f = self::konvFam($qty, $dari, $ke);
        if ($f !== null) {
            return $f;
        }
        if (! $pur) {
            return null;
        }
        $b = self::keDasar($qty, $dari, $pur);

        return $b === null ? null : self::dariDasar($b, $ke, $pur);
    }

    /** @return array{qty: float, campur: bool} */
    public static function qtySesuai(float $qty, mixed $dari, mixed $ke, ?array $pur = null): array
    {
        $d = trim(is_scalar($dari) ? (string) $dari : '');
        $k = trim(is_scalar($ke) ? (string) $ke : '');
        if ($d === '' || $k === '' || self::low($d) === self::low($k)) {
            return ['qty' => $qty, 'campur' => false];
        }
        $c = self::konvSatuan($qty, $d, $k, $pur);

        return $c === null ? ['qty' => $qty, 'campur' => true] : ['qty' => $c, 'campur' => false];
    }

    /** Price side as the costing context sees it (stated, else a BASE recipe of the same name → resep). */
    private function sisiHarga(?array $b): string
    {
        if (! $b) {
            return '';
        }
        $s = self::low($b['sisi_harga'] ?? '');
        if ($s === 'beli' || $s === 'resep') {
            return $s;
        }
        $r = $this->pr[self::low($b['nama'] ?? '')] ?? null;

        return $r && ($r['tipe'] ?? '') === 'base' ? 'resep' : '';
    }

    private function lewatResep(array $b): bool
    {
        if (($b['ref'] ?? '') === 'resep') {
            return true;
        }
        $it = $this->pb[self::low($b['nama'] ?? '')] ?? null;

        return $it !== null && $this->sisiHarga($it) === 'resep';
    }

    /**
     * Cascading cost BEFORE the spare buffer. Missing lines are reported, never
     * zeroed silently; a cycle stops with `siklus`.
     *
     * @return array{total: float, hilang: list<string>, siklus: bool, campur: list<string>}
     */
    public function modalResep(?array $r): array
    {
        $memo = [];
        $jalan = function (?array $rec, array &$jalur) use (&$jalan, &$memo): array {
            if (! $rec) {
                return ['total' => 0.0, 'hilang' => [], 'siklus' => false, 'campur' => []];
            }
            $kunci = (string) (($rec['id'] ?? null) ?? (self::low($rec['jenis'] ?? '').'|'.self::low($rec['nama'] ?? '')));
            if (isset($memo[$kunci])) {
                return $memo[$kunci];
            }
            if (! empty($jalur[$kunci])) {
                return ['total' => 0.0, 'hilang' => [], 'siklus' => true, 'campur' => []];
            }
            $jalur[$kunci] = 1;
            $total = 0.0;
            $hilang = [];
            $campur = [];
            $siklus = false;
            foreach ((array) ($rec['bahan'] ?? []) as $b) {
                if (! is_array($b) || ($b['nama'] ?? '') === '' || $b['nama'] === null) {
                    continue;
                }
                $nama = (string) $b['nama'];
                if ($this->lewatResep($b)) {
                    $sub = $this->cariResep($nama, $rec['jenis'] ?? '');
                    if (! $sub) {
                        $hilang[] = $nama;

                        continue;
                    }
                    $m = $jalan($sub, $jalur);
                    $siklus = $siklus || $m['siklus'];
                    $y = self::num($sub['yield_qty'] ?? 0);
                    $perUnit = $y > 0 ? $m['total'] / $y : 0.0;
                    $q = self::qtySesuai(self::num($b['qty'] ?? 0), $b['satuan'] ?? '', $sub['yield_unit'] ?? '');
                    if ($q['campur']) {
                        $campur[] = $nama;
                    }
                    $total += $perUnit * $q['qty'];
                    $hilang = array_merge($hilang, $m['hilang']);
                    $campur = array_merge($campur, $m['campur']);
                } else {
                    $it = $this->pb[self::low($nama)] ?? null;
                    if (! $it) {
                        $hilang[] = $nama;

                        continue;
                    }
                    $q = self::qtySesuai(self::num($b['qty'] ?? 0), $b['satuan'] ?? '', $it['satuan'] ?? '', $this->infoPur($it));
                    if ($q['campur']) {
                        $campur[] = $nama;
                    }
                    $total += self::per1($it) * $q['qty'];
                }
            }
            $jalur[$kunci] = 0;

            return $memo[$kunci] = ['total' => $total, 'hilang' => $hilang, 'siklus' => $siklus, 'campur' => $campur];
        };
        $jalur = [];

        return $jalan($r, $jalur);
    }

    /** Named ingredient lines only: `{catatan}` lines never count (F.5). */
    public static function nBahan(array $r): int
    {
        return count(array_filter((array) ($r['bahan'] ?? []), fn ($b) => is_array($b) && ($b['nama'] ?? '') !== '' && $b['nama'] !== null));
    }

    /** Menu cost: typed-in modal for a recipe without lines, buffer only on `dish` (F.1–F.3). */
    public function modalMenu(array $r, mixed $buffer): float
    {
        $dasar = (self::nBahan($r) === 0 && self::num($r['modal_manual'] ?? 0) > 0)
            ? self::num($r['modal_manual'])
            : $this->modalResep($r)['total'];
        $p = ($r['tipe'] ?? '') === 'dish' ? max(0.0, self::num($buffer)) : 0.0;

        return $dasar + $dasar * $p;
    }

    public static function porsi(array $r): float
    {
        $y = self::num($r['yield_qty'] ?? 0);

        return $y > 0 ? $y : 1.0;
    }

    /** COGS = portion cost / selling price; null without a price (F.4). */
    public static function cogs(float $modal, array $r): ?float
    {
        $h = self::num($r['harga_baru'] ?? 0);

        return $h > 0 ? ($modal / self::porsi($r)) / $h : null;
    }

    /** Daftar Resep tabs (T-17): Prasmanan from the section text, else base / dish. */
    public static function kategori(array $r): string
    {
        if (preg_match('/^PRASMANAN\b/i', (string) ($r['seksi'] ?? ''))) {
            return 'pras';
        }

        return ($r['tipe'] ?? '') === 'base' ? 'base' : 'dish';
    }
}
