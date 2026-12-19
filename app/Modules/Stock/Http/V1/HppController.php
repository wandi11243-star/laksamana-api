<?php

namespace App\Modules\Stock\Http\V1;

use App\Auth\OfficeAccess;
use App\Modules\Stock\Services\StockCatalog;
use App\Modules\Stock\Services\StockConflict;
use App\Modules\Stock\Services\StockHpp;
use App\Modules\Stock\Services\StockHppCosting;
use App\Modules\Stock\Services\StockHppRecords;
use App\Modules\Stock\Services\StockRecords;
use App\Modules\Stock\Services\StockSupport;
use App\Support\Api\ApiResponse;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use RuntimeException;
use stdClass;

/**
 * /api/v1/stock/hpp — the HPP Panel: Bahan & Harga (+ Barang Floor), Daftar Resep,
 * Pemakaian & Selisih, Pengaturan (see docs/api/stock.md). Dashboard and
 * Kalkulator are computed by the client from these reads, as the old screen does.
 * `by` (updated_by) is always the acting user.
 */
class HppController
{
    public function __construct(
        private readonly StockHppRecords $records,
        private readonly StockHpp $hpp,
        private readonly StockCatalog $catalog,
        private readonly StockRecords $stockRecords,
        private readonly OfficeAccess $officeAccess,
    ) {}

    /** Read the calculator/dashboard datasets in one request. */
    public function bundle(Request $r): JsonResponse
    {
        $settings = $this->records->settings();
        $products = null;
        $canReadProducts = false;
        if ((string) $r->query('products', '') === '1') {
            $userId = (string) $r->user()->getKey();
            foreach (['ordering', 'purchasing', 'hpp', 'usage', 'bd', 'brankas', 'finance'] as $module) {
                if ($this->officeAccess->hasModule($userId, $module)) {
                    $canReadProducts = true;
                    break;
                }
            }
            if ($canReadProducts) {
                $products = array_column($this->stockRecords->catalogList('products'), 'record');
            }
        }

        return ApiResponse::ok([
            'ingredients' => array_column($this->records->ingredients(), 'record'),
            'recipes' => array_column($this->records->recipes(), 'record'),
            'settings' => $settings['record'],
            'products' => $products,
        ], ['settings_version' => $settings['version']]);
    }

    private static function by(Request $r): string
    {
        return (string) $r->user()->name;
    }

    // ─────────────────────────── ingredients ──

    /**
     * Without page/per_page: every ingredient (calculator, recipes). With them:
     * one page + meta {total, page, per_page}, filtered by `q` (name, vendor,
     * category) and `area=floor` (Barang Floor: paired with a Purchasing product
     * whose area includes Floor, by its own name or its `produk`).
     */
    public function ingredientIndex(Request $r): JsonResponse
    {
        $rows = $this->records->ingredients();
        if (! StockPage::wanted($r)) {
            return self::list($rows, 'nama');
        }
        [$page, $perPage] = StockPage::read($r);
        $q = trim((string) $r->query('q', ''));
        if (strtolower(trim((string) $r->query('area', ''))) === 'floor') {
            $floor = [];
            foreach ((array) $this->catalog->products() as $nama => $p) {
                if (array_filter($p->area, fn ($a) => strtolower((string) $a) === 'floor')) {
                    $floor[mb_strtolower((string) $nama)] = true;
                }
            }
            $rows = array_filter($rows, function ($x) use ($floor) {
                $pasangan = mb_strtolower(trim((string) ($x['record']['produk'] ?? '')));

                return isset($floor[mb_strtolower((string) $x['record']['nama'])])
                    || ($pasangan !== '' && $pasangan !== '-' && isset($floor[$pasangan]));
            });
        }
        // Bahan & Harga reads everything it shows from this one page (owner, Dec
        // 2026: "pemanggilan API berdasarkan page yang dibuka"): the page no
        // longer downloads every ingredient, recipe and product to count them.
        $tanpaHarga = fn (array $x) => ! ((float) ($x['record']['harga_beli'] ?? 0) > 0);
        $resep = $this->records->recipes();
        $sisi = $this->sisiPenentu($resep);
        $ringkas = [
            'semua' => count($rows),
            'tanpa_harga' => count(array_filter($rows, $tanpaHarga)),
            'sisi_resep' => count(array_filter($rows, fn ($x) => $sisi($x['record']) === 'resep')),
        ];
        if ($q !== '') {
            $rows = array_filter($rows, fn ($x) => StockPage::matches($q, [$x['record']['nama'] ?? '', $x['record']['vendor'] ?? '', $x['record']['kategori'] ?? '']));
        }
        // "Harga belum diisi (n)" counts the search result.
        $ringkas['tanpa_harga_cocok'] = count(array_filter($rows, $tanpaHarga));
        if ($r->boolean('tanpa_harga')) {
            $rows = array_filter($rows, $tanpaHarga);
        }
        $out = StockPage::slice($rows, $page, $perPage);

        return ApiResponse::ok(array_column($out['rows'], 'record'), $out['meta'] + [
            'versions' => (object) array_combine(array_map(fn ($x) => (string) $x['record']['nama'], $out['rows']), array_column($out['rows'], 'version')),
            'ringkas' => $ringkas,
            'info' => $this->infoBahan($out['rows'], $resep, $sisi),
        ]);
    }

    /**
     * The price side of an ingredient, as the frontend's sisiHarga(): stated
     * (`beli` / `resep`), bought ready-made → `beli`, else a BASE recipe of the
     * same name → `resep`, else '' (auto).
     *
     * @return callable(array): string
     */
    private function sisiPenentu(array $resep): callable
    {
        $tipe = [];
        foreach ($resep as $x) {
            $n = mb_strtolower(trim((string) ($x['record']['nama'] ?? '')));
            if ($n !== '' && ! isset($tipe[$n])) {
                $tipe[$n] = (string) ($x['record']['tipe'] ?? '');
            }
        }

        return function (array $b) use ($tipe): string {
            $s = strtolower(trim((string) ($b['sisi_harga'] ?? '')));
            if ($s === 'beli' || $s === 'resep') {
                return $s;
            }
            if (! empty($b['dibeli_jadi'])) {
                return 'beli';
            }

            return ($tipe[mb_strtolower(trim((string) ($b['nama'] ?? '')))] ?? '') === 'base' ? 'resep' : '';
        };
    }

    /**
     * Per row of the page: recipes using it, its price side, and the category /
     * main vendor of its Purchasing pair (by `produk`, else the same name).
     */
    private function infoBahan(array $rows, array $resep, callable $sisi): object
    {
        $pakai = [];
        foreach ($resep as $x) {
            $nama = [];
            foreach ((array) ($x['record']['bahan'] ?? []) as $b) {
                $n = mb_strtolower(trim((string) (is_array($b) ? ($b['nama'] ?? '') : '')));
                if ($n !== '') {
                    $nama[$n] = true;
                }
            }
            foreach (array_keys($nama) as $n) {
                $pakai[$n] = ($pakai[$n] ?? 0) + 1;
            }
        }
        $produk = [];
        foreach ((array) $this->catalog->products() as $nama => $p) {
            $produk[mb_strtolower((string) $nama)] = $p;
        }
        $out = [];
        foreach ($rows as $x) {
            $b = $x['record'];
            $nama = (string) $b['nama'];
            $pas = mb_strtolower(trim((string) ($b['produk'] ?? '')));
            $p = ($pas !== '' && $pas !== '-' ? ($produk[$pas] ?? null) : null) ?? ($produk[mb_strtolower($nama)] ?? null);
            $out[$nama] = [
                'dipakai' => $pakai[mb_strtolower(trim($nama))] ?? 0,
                'sisi' => $sisi($b),
                'kategori' => (string) (($p->kategori ?? '') ?: ($b['kategori'] ?? '')),
                'vendor' => (string) (($p->utama ?? '') ?: ($b['vendor'] ?? '')),
                'pasangan' => $p ? true : false,
            ];
        }

        return (object) $out;
    }

    public function ingredientShow(string $nama): JsonResponse
    {
        return self::one($this->records->ingredient($nama));
    }

    public function ingredientStore(Request $r): JsonResponse
    {
        return $this->withBody($r, fn (array $b) => $this->write(fn () => $this->records->saveIngredient(null, $b, null, self::by($r)), 201), false);
    }

    public function ingredientUpdate(Request $r, string $nama): JsonResponse
    {
        return $this->withBody($r, fn (array $b, string $v) => $this->write(fn () => $this->records->saveIngredient($nama, $b, $v, self::by($r))));
    }

    public function ingredientDestroy(Request $r, string $nama): JsonResponse
    {
        return $this->withVersion($r, fn (string $v) => $this->write(function () use ($nama, $v) {
            $this->records->deleteIngredient($nama, $v);

            return null;
        }));
    }

    /** Body {from, into}; If-Match = the version of `from`. */
    public function ingredientMerge(Request $r): JsonResponse
    {
        return $this->withBody($r, function (array $b, string $v) {
            try {
                $res = $this->records->mergeIngredient(StockSupport::str($b['from'] ?? ''), StockSupport::str($b['into'] ?? ''), $v);
            } catch (StockConflict $e) {
                return self::conflict($e);
            }

            return ApiResponse::ok($res['into']['record'] ?? null, ['version' => $res['into']['version'] ?? null, 'recipes' => $res['recipes']]);
        });
    }

    public function ingredientImport(Request $r): JsonResponse
    {
        return $this->rows($r, fn ($rows) => $this->hpp->importIngredients($rows, self::by($r)));
    }

    public function pullProducts(): JsonResponse
    {
        return ApiResponse::ok(['pulled' => $this->hpp->pullProducts()['ditarik']]);
    }

    public function removeShadows(): JsonResponse
    {
        $res = $this->hpp->deleteShadows();

        return ApiResponse::ok(['deleted' => $res['dihapus'], 'names' => $res['nama']]);
    }

    public function alignNames(Request $r): JsonResponse
    {
        $res = $this->hpp->alignNames(self::by($r));

        return ApiResponse::ok(['renamed' => $res['ganti'], 'cleared' => $res['bersih'], 'conflicts' => $res['bentrok']]);
    }

    // ─────────────────────────── recipes ──

    /**
     * Without page/per_page: every recipe (editor pickers, calculator). With
     * them: Daftar Resep's one page, costed on the server (StockHppCosting) so
     * the screen downloads only what it shows. Filters: `tab` (dish|base|pras),
     * `jenis` (food|drink), `status` (aktif|nonaktif), `q` (name, section);
     * sort `urut` (nama|jenis|seksi|yield_qty|bahan|modal|perunit|harga_baru|
     * cogs|aktif) + `arah`. Meta adds `ringkas` (stat cards over every recipe),
     * `jumlah` (chip counts) and `hitung` (per row id: modal, perunit, cogs, bahan).
     */
    public function recipeIndex(Request $r): JsonResponse
    {
        $rows = $this->records->recipes();
        if (! StockPage::wanted($r)) {
            return self::list($rows, 'id');
        }
        [$page, $perPage] = StockPage::read($r);
        $rec = array_column($rows, 'record');
        $hitung = new StockHppCosting(array_column($this->records->ingredients(), 'record'), $rec, (array) $this->catalog->products());
        $buffer = $this->records->settings()['record']['buffer'] ?? 0.05;

        $ringkas = ['dish' => 0, 'base' => 0, 'pras' => 0];
        foreach ($rec as $x) {
            $t = (string) ($x['tipe'] ?? '');
            if ($t === 'dish' || $t === 'base') {
                $ringkas[$t]++;
            }
            if (StockHppCosting::kategori($x) === 'pras') {
                $ringkas['pras']++;
            }
        }

        $tab = (string) $r->query('tab', 'dish');
        $q = trim((string) $r->query('q', ''));
        $rows = array_values(array_filter($rows, fn ($x) => StockHppCosting::kategori($x['record']) === $tab
            && ($q === '' || StockPage::matches($q, [$x['record']['nama'] ?? '', $x['record']['seksi'] ?? '']))));
        $jenisOf = fn (array $x) => (string) ($x['record']['jenis'] ?? 'food');
        $aktifOf = fn (array $x) => (int) ($x['record']['aktif'] ?? 1) !== 0;
        $jenis = (string) $r->query('jenis', '');
        $cocokJenis = array_values(array_filter($rows, fn ($x) => $jenis === '' || $jenis === 'semua' || $jenisOf($x) === $jenis));
        $nAktif = count(array_filter($cocokJenis, $aktifOf));
        $jumlah = [
            'jenis' => ['semua' => count($rows), 'food' => count(array_filter($rows, fn ($x) => $jenisOf($x) === 'food')), 'drink' => count(array_filter($rows, fn ($x) => $jenisOf($x) === 'drink'))],
            'status' => ['semua' => count($cocokJenis), 'aktif' => $nAktif, 'nonaktif' => count($cocokJenis) - $nAktif],
        ];
        $status = (string) $r->query('status', '');
        $rows = array_values(array_filter($cocokJenis, fn ($x) => $status !== 'aktif' && $status !== 'nonaktif' || $aktifOf($x) === ($status === 'aktif')));

        // Cost only what is needed: every filtered row when sorting by a cost, else the page.
        $biaya = function (array $x) use ($hitung, $buffer): array {
            $modal = $hitung->modalMenu($hitung->recipe($x['record']) ?? $x['record'], $buffer);

            return [
                'modal' => $modal,
                'perunit' => $modal / StockHppCosting::porsi($x['record']),
                'cogs' => StockHppCosting::cogs($modal, $x['record']),
                'bahan' => StockHppCosting::nBahan($x['record']),
            ];
        };
        $nama = fn (array $x) => mb_strtolower((string) ($x['record']['nama'] ?? ''));
        usort($rows, fn ($a, $b) => strcmp($nama($a), $nama($b)));
        $urut = (string) $r->query('urut', '');
        $kunci = [
            'nama' => $nama,
            'jenis' => $jenisOf,
            'seksi' => fn ($x) => mb_strtolower((string) ($x['record']['seksi'] ?? '')),
            'yield_qty' => fn ($x) => (float) ($x['record']['yield_qty'] ?? 0),
            'harga_baru' => fn ($x) => (float) ($x['record']['harga_baru'] ?? 0),
            'aktif' => fn ($x) => $aktifOf($x) ? 1 : 0,
            'bahan' => fn ($x) => StockHppCosting::nBahan($x['record']),
        ];
        $info = [];
        if (in_array($urut, ['modal', 'perunit', 'cogs'], true)) {
            foreach ($rows as $x) {
                $info[(string) $x['record']['id']] = $biaya($x);
            }
            $kunci[$urut] = fn ($x) => $info[(string) $x['record']['id']][$urut];
        }
        if (isset($kunci[$urut])) {
            $desc = strtolower((string) $r->query('arah', 'asc')) === 'desc';
            $f = $kunci[$urut];
            // Stable; an empty COGS (no price) always goes last.
            usort($rows, function ($a, $b) use ($f, $desc) {
                $x = $f($a);
                $y = $f($b);
                if ($x === null || $y === null) {
                    return ($x === null) <=> ($y === null);
                }
                $c = is_string($x) ? strcmp($x, $y) : $x <=> $y;

                return $desc ? -$c : $c;
            });
        }
        $out = StockPage::slice($rows, $page, $perPage);
        $hal = [];
        foreach ($out['rows'] as $x) {
            $id = (string) $x['record']['id'];
            $hal[$id] = $info[$id] ?? $biaya($x);
        }

        return ApiResponse::ok(array_column($out['rows'], 'record'), $out['meta'] + [
            'versions' => (object) array_combine(array_map(fn ($x) => (string) $x['record']['id'], $out['rows']), array_column($out['rows'], 'version')),
            'ringkas' => $ringkas,
            'jumlah' => $jumlah,
            'hitung' => (object) $hal,
        ]);
    }

    /**
     * Resep for the kitchen & bar crew: active recipes with quantities only.
     * Built from a whitelist, so a price column added to the table later can
     * never leak here (harga_*, modal_manual, costs are all left out).
     * Which kind follows the Office Tim column (owner, Dec 2026): Bar reads
     * drinks, Kitchen reads food, both read both; HPP holders and admins of
     * Resep read everything. Anyone else gets an empty list.
     */
    public function crewRecipes(Request $r): JsonResponse
    {
        $jenis = $this->crewKinds((string) $r->user()->getKey());
        $baris = ['nama', 'qty', 'satuan', 'ref', 'catatan'];
        $out = [];
        foreach ($this->records->recipes() as $x) {
            $r = $x['record'];
            if ((int) ($r['aktif'] ?? 1) === 0 || ! in_array((string) ($r['jenis'] ?? 'food'), $jenis, true)) {
                continue;
            }
            $out[] = [
                'id' => (string) ($r['id'] ?? ''),
                'nama' => (string) ($r['nama'] ?? ''),
                'jenis' => (string) ($r['jenis'] ?? 'food'),
                'tipe' => (string) ($r['tipe'] ?? 'dish'),
                'seksi' => (string) ($r['seksi'] ?? ''),
                'yield_qty' => $r['yield_qty'] ?? null,
                'yield_unit' => (string) ($r['yield_unit'] ?? ''),
                'catatan' => (string) ($r['catatan'] ?? ''),
                'bahan' => array_values(array_map(
                    fn ($b) => array_intersect_key((array) $b, array_flip($baris)),
                    array_filter((array) ($r['bahan'] ?? []), 'is_array'),
                )),
            ];
        }

        return ApiResponse::ok($out, ['total' => count($out), 'jenis' => $jenis]);
    }

    /** @return list<string> the recipe kinds (`food`, `drink`) this user may read on Resep. */
    private function crewKinds(string $userId): array
    {
        if ($this->officeAccess->hasModule($userId, 'hpp') || $this->officeAccess->isModuleAdmin($userId, 'tree')) {
            return ['food', 'drink'];
        }
        $tim = (string) ($this->officeAccess->userById($userId)['keterangan'] ?? '');
        $out = [];
        if (OfficeAccess::timCocok($tim, ['kitchen', 'dapur'])) {
            $out[] = 'food';
        }
        if (OfficeAccess::timCocok($tim, ['bar', 'barista'])) {
            $out[] = 'drink';
        }

        return $out;
    }

    public function recipeShow(string $id): JsonResponse
    {
        return self::one($this->records->recipe($id));
    }

    public function recipeStore(Request $r): JsonResponse
    {
        return $this->withBody($r, fn (array $b) => $this->write(fn () => $this->records->saveRecipe(null, $b, null, self::by($r)), 201), false);
    }

    public function recipeUpdate(Request $r, string $id): JsonResponse
    {
        return $this->withBody($r, fn (array $b, string $v) => $this->write(fn () => $this->records->saveRecipe($id, $b, $v, self::by($r))));
    }

    /** PUT {dibeli: bool}: a Prasmanan menu bought from a vendor goes to Monitor Order from an event. */
    public function recipeDibeli(Request $r, string $id): JsonResponse
    {
        $b = json_decode((string) $r->getContent());
        if (! $b instanceof stdClass || ! isset($b->dibeli) || ! is_bool($b->dibeli)) {
            return ApiResponse::error('validation_failed', 'Send {"dibeli": true|false, "vendor"?: string}.', 422);
        }
        $vendor = $b->vendor ?? null;
        if ($vendor !== null && (! is_string($vendor) || mb_strlen(trim($vendor)) > 120)) {
            return ApiResponse::error('validation_failed', 'vendor: teks, paling panjang 120 huruf.', 422);
        }
        try {
            $hasil = $this->records->setDibeli($id, $b->dibeli, $vendor);
        } catch (StockConflict $e) {
            return self::conflict($e);
        }

        return ApiResponse::ok(['id' => $id, 'dibeli' => in_array($id, $hasil['ids'], true), 'vendor' => $hasil['vendor'][$id] ?? '',
            'prasmananDibeli' => $hasil['ids'], 'prasmananVendor' => (object) $hasil['vendor']]);
    }

    public function recipeDestroy(Request $r, string $id): JsonResponse
    {
        return $this->withVersion($r, fn (string $v) => $this->write(function () use ($id, $v) {
            $this->records->deleteRecipe($id, $v);

            return null;
        }));
    }

    public function recipeImport(Request $r): JsonResponse
    {
        return $this->rows($r, fn ($rows) => $this->hpp->importRecipes($rows, self::by($r)));
    }

    // ─────────────────────────── usage & settings ──

    public function monthShow(string $bulan): JsonResponse
    {
        if (! preg_match('/^\d{4}-\d{2}$/', $bulan)) {
            return ApiResponse::error('validation_failed', 'The month must be YYYY-MM.', 422);
        }

        return self::one($this->records->month($bulan));
    }

    /** Body {baris?:[{bahan, sa, beli, resep, spoil, team, rnd, comp, opname}], penjualan?, catatan?}. */
    public function monthUpdate(Request $r, string $bulan): JsonResponse
    {
        if (! preg_match('/^\d{4}-\d{2}$/', $bulan)) {
            return ApiResponse::error('validation_failed', 'The month must be YYYY-MM.', 422);
        }

        return $this->withBody($r, fn (array $b, string $v) => $this->write(fn () => $this->records->saveMonth($bulan, $b, $v, self::by($r))));
    }

    public function settingsShow(): JsonResponse
    {
        return self::one($this->records->settings());
    }

    public function settingsUpdate(Request $r): JsonResponse
    {
        return $this->withBody($r, fn (array $b, string $v) => $this->write(fn () => $this->records->saveSettings($b, $v)));
    }

    /**
     * The one-time move from Excel {bahan:[…], resep:[…], replace?}. Refused (409)
     * when HPP already holds data unless `replace` (which wipes both tables).
     * Unlike legacy, all-or-nothing: a bad row rolls the whole import back.
     */
    public function import(Request $r): JsonResponse
    {
        $b = json_decode((string) $r->getContent());
        if (! $b instanceof stdClass) {
            return self::badBody();
        }
        try {
            $res = StockSupport::db()->transaction(fn () => $this->hpp->import($b, self::by($r), ! empty($b->replace)));
        } catch (RuntimeException $e) {
            return ApiResponse::error('validation_failed', $e->getMessage(), 422);
        }
        if ($res['status'] === 'error') {
            return ApiResponse::error('hpp_not_empty', $res['message'], 409);
        }

        return ApiResponse::ok(['ingredients' => $res['bahan'], 'recipes' => $res['resep']], [], 201);
    }

    // ─────────────────────────── helpers ──

    private static function list(array $rows, string $key): JsonResponse
    {
        return ApiResponse::ok(array_column($rows, 'record'), [
            'total' => count($rows),
            'versions' => (object) array_combine(array_map(fn ($x) => (string) $x['record'][$key], $rows), array_column($rows, 'version')),
        ]);
    }

    private static function one(?array $row, int $status = 200): JsonResponse
    {
        return $row ? ApiResponse::ok($row['record'], ['version' => $row['version']], $status, ['ETag' => '"'.$row['version'].'"'])
            : ApiResponse::error('not_found', 'Record not found.', 404);
    }

    private function write(Closure $fn, int $status = 200): JsonResponse
    {
        try {
            $res = $fn();
        } catch (StockConflict $e) {
            return self::conflict($e);
        }
        if ($res === null) {
            return ApiResponse::ok(['deleted' => true]);
        }
        if (isset($res['row'])) { // {row, report}
            return ApiResponse::ok($res['row']['record'], ['version' => $res['row']['version']] + ($res['report'] ? ['report' => $res['report']] : []),
                $status, ['ETag' => '"'.$res['row']['version'].'"']);
        }

        return self::one($res, $status);
    }

    /** Parse the JSON object body; with $needVersion the If-Match (or ?version=) too. */
    private function withBody(Request $r, Closure $fn, bool $needVersion = true): JsonResponse
    {
        $b = json_decode((string) $r->getContent());
        if (! $b instanceof stdClass) {
            return self::badBody();
        }
        if (! $needVersion) {
            return $fn((array) $b);
        }

        return $this->withVersion($r, fn (string $v) => $fn((array) $b, $v));
    }

    private function withVersion(Request $r, Closure $fn): JsonResponse
    {
        $h = $r->header('If-Match');
        $v = is_string($h) && $h !== '' ? trim($h, ' "W/') : $r->query('version');
        if (! is_string($v) || $v === '') {
            return ApiResponse::error('version_required', 'Send the version you edited as If-Match (or ?version=).', 428);
        }

        return $fn($v);
    }

    private function rows(Request $r, Closure $fn): JsonResponse
    {
        $b = json_decode((string) $r->getContent());
        if (! $b instanceof stdClass || ! isset($b->rows) || ! is_array($b->rows)) {
            return ApiResponse::error('validation_failed', 'Send {"rows": [...]}.', 422);
        }
        $res = $fn($b->rows);

        return ApiResponse::ok(array_diff_key($res, ['status' => 1, 'saved' => 1]));
    }

    private static function conflict(StockConflict $e): JsonResponse
    {
        return match ($e->getMessage()) {
            'not_found' => ApiResponse::error('not_found', 'Record not found.', 404),
            'exists' => ApiResponse::error('already_exists', 'A record with this name or id already exists.', 409),
            'invalid' => ApiResponse::error('validation_failed', (string) $e->current, 422),
            default => ApiResponse::error('version_conflict', 'The record was changed elsewhere. Reload it and apply your change again.', 409,
                ['current' => $e->current]),
        };
    }

    private static function badBody(): JsonResponse
    {
        return ApiResponse::error('validation_failed', 'The body must be a JSON object.', 422);
    }
}
