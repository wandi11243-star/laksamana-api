<?php

namespace App\Modules\Stock\Http\V1;

use App\Modules\Stock\Services\StockCk;
use App\Modules\Stock\Services\StockConflict;
use App\Modules\Stock\Services\StockEntryRecords;
use App\Modules\Stock\Services\StockLog;
use App\Modules\Stock\Services\StockPeran;
use App\Modules\Stock\Services\StockSupport;
use App\Modules\Stock\Services\StockTeamScope;
use App\Support\Api\ApiResponse;
use App\Support\Legacy\Sesi;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use stdClass;

/**
 * /api/v1/stock — the Usage Panel (usage, waste, handovers, opname), the Central
 * Kitchen ledger and the activity log (see docs/api/stock.md).
 *
 * `kind` (usage | waste | handovers | opname | ck) comes from the route defaults.
 * Lists and single reads of usage / waste / handovers are team-scoped like the
 * old endpoints (StockTeamScope, answered from the Bearer user); writes go
 * through the same scoped lookup. `pic` (and a log's `aktor`) is always the
 * acting user's name.
 */
class StockEntriesController
{
    public function __construct(
        private readonly StockEntryRecords $records,
        private readonly StockCk $ck,
        private readonly StockLog $log,
        private readonly StockTeamScope $scope,
    ) {}

    private function teams(): ?array
    {
        return $this->scope->forRequest(null);
    }

    public function index(Request $r, string $kind): JsonResponse
    {
        $gudang = StockCk::gudang(self::q($r, 'gudang'));
        if ($kind === 'ck' && ($tak = StockCk::gudangTakSiap($gudang))) {
            return ApiResponse::error('validation_failed', $tak['message'], 422);
        }
        $rows = $this->records->list($kind, $this->teams(), self::q($r, 'from'), self::q($r, 'to'), $gudang);
        $meta = [];
        if (StockPage::wanted($r)) {
            [$page, $perPage] = StockPage::read($r);
            $out = StockPage::slice(self::saring($rows, self::q($r, 'q'), self::q($r, 'keluar'), self::q($r, 'masuk')), $page, $perPage);
            $rows = $out['rows'];
            $meta = $out['meta'];
        }

        return ApiResponse::ok(array_column($rows, 'record'), ($meta ?: ['total' => count($rows)]) + [
            'versions' => (object) array_combine(array_map(fn ($x) => $x['record']['id'], $rows), array_column($rows, 'version')),
        ]);
    }

    /**
     * Paged-list filters. `q` matches any text of the record (and of its lines,
     * e.g. item names); `keluar=TIM` keeps what TIM sent (tim = TIM); `masuk=TIM`
     * keeps what other teams sent to TIM (tujuan = TIM, tim ≠ TIM).
     */
    private static function saring(array $rows, string $q, string $keluar, string $masuk): array
    {
        return array_filter($rows, function ($x) use ($q, $keluar, $masuk) {
            $rec = $x['record'];
            $tim = (string) ($rec['tim'] ?? '');
            if ($keluar !== '' && $tim !== $keluar) {
                return false;
            }
            if ($masuk !== '' && ((string) ($rec['tujuan'] ?? '') !== $masuk || $tim === $masuk)) {
                return false;
            }
            if ($q === '') {
                return true;
            }
            $teks = [];
            foreach ($rec as $k => $v) {
                if (in_array($k, ['foto', 'thumb'], true)) {
                    continue;
                }
                if (is_array($v)) {
                    foreach ($v as $baris) {
                        $teks = array_merge($teks, array_filter((array) $baris, 'is_scalar'));
                    }
                } elseif (is_scalar($v)) {
                    $teks[] = $v;
                }
            }

            return StockPage::matches($q, $teks);
        });
    }

    public function show(string $id, string $kind): JsonResponse
    {
        $row = $this->records->find($kind, $id, $this->teams());

        return $row ? self::withVersion($row) : self::notFound();
    }

    public function photo(string $id, string $kind): JsonResponse
    {
        $p = $this->records->photo($kind, $id, $this->teams());

        return $p ? ApiResponse::ok($p) : self::notFound();
    }

    public function store(Request $r, string $kind): JsonResponse
    {
        if (($b = self::body($r)) === null) {
            return self::badBody();
        }
        $b->pic = (string) $r->user()->name;

        return $this->write(fn () => $this->records->create($kind, $b, $this->teams()), 201);
    }

    public function update(Request $r, string $id, string $kind): JsonResponse
    {
        if (($b = self::body($r)) === null) {
            return self::badBody();
        }
        if (($v = self::version($r)) === null) {
            return self::versionRequired();
        }
        $b->pic = (string) $r->user()->name;

        return $this->write(fn () => $this->records->patch($kind, $id, $b, $v, $this->teams()));
    }

    public function destroy(Request $r, string $id, string $kind): JsonResponse
    {
        if (($v = self::version($r)) === null) {
            return self::versionRequired();
        }

        return $this->write(function () use ($kind, $id, $v) {
            $this->records->delete($kind, $id, $v, $this->teams());

            return null;
        });
    }

    // ─────────────────────────── central kitchen ──

    /** `?gudang=bar` = Gudang Bar; anything else = Central Kitchen. */
    public function ckBalance(Request $r): JsonResponse
    {
        $gudang = StockCk::gudang(self::q($r, 'gudang'));
        if ($tak = StockCk::gudangTakSiap($gudang)) {
            return ApiResponse::error('validation_failed', $tak['message'], 422);
        }

        return ApiResponse::ok($this->ck->balance($gudang), ['gudang' => $gudang]);
    }

    /** Outlet → warehouse delivery (Ordering "Kirim ke CK / Gudang Bar", body `gudang`): the balance rises at once. */
    public function ckDeliver(Request $r): JsonResponse
    {
        if (($b = self::body($r)) === null) {
            return self::badBody();
        }
        if ($tolak = $this->tolakPeran(StockCk::gudang($b->gudang ?? 'ck'))) {
            return $tolak;
        }
        $b->pic = (string) $r->user()->name;
        $res = $this->ck->send($b);
        if ($res['status'] !== 'success') {
            return ApiResponse::error('validation_failed', $res['message'], 422);
        }

        return self::withVersion($this->records->find('ck', $res['id'], null), 201);
    }

    /**
     * Change an outlet delivery (date, qty, unit — never the item). The stock
     * is recomputed from the new numbers; the previous values join
     * `data.diubah` (last 20) and the row answers diubahOleh/diubahAt/nUbah.
     * A separate route from PATCH /ck/movements/{id} on purpose: deliveries
     * have their own guards (kiriman-only, no item change, audit trail) while
     * manual movements allow item/arah/sebab changes with no audit.
     */
    public function ckDeliverUpdate(Request $r, string $id): JsonResponse
    {
        if (($b = self::body($r)) === null) {
            return self::badBody();
        }
        if (($v = self::version($r)) === null) {
            return self::versionRequired();
        }
        $row = StockSupport::db()->selectOne(StockSupport::q('SELECT * FROM {ck_stock} WHERE {id} = ?'), [$id]);
        if ($row && ($tolak = $this->tolakPeran(StockCk::gudang($row->gudang ?? 'ck')))) {
            return $tolak;
        }
        $name = (string) $r->user()->name;
        try {
            $row = StockSupport::db()->transaction(function () use ($id, $b, $v, $name) {
                $cur = $this->records->find('ck', $id, null, true);
                if (! $cur) {
                    throw new StockConflict('not_found');
                }
                if (! hash_equals($cur['version'], $v)) {
                    throw new StockConflict('stale', $cur['record']);
                }
                $res = $this->ck->updateDelivery($id, $b, $name);
                if ($res['status'] !== 'success') {
                    throw new StockConflict('invalid', $res['message']);
                }

                return $this->records->find('ck', $id, null);
            });
        } catch (StockConflict $e) {
            return self::conflict($e);
        }

        return self::withVersion($row, 200);
    }

    /**
     * Delete one history row from Ordering's "Riwayat kiriman" (Central Kitchen / Gudang Bar): a delivery
     * to the warehouse, or a Gudang Bar pick-up. The stock is recomputed from the ledger, so the balance
     * moves back at once. Same guards as the edit (role per warehouse, version required).
     */
    public function ckDeliverDelete(Request $r, string $id): JsonResponse
    {
        if (($v = self::version($r)) === null) {
            return self::versionRequired();
        }
        $row = StockSupport::db()->selectOne(StockSupport::q('SELECT * FROM {ck_stock} WHERE {id} = ?'), [$id]);
        if ($row && ($tolak = $this->tolakPeran(StockCk::gudang($row->gudang ?? 'ck')))) {
            return $tolak;
        }
        try {
            StockSupport::db()->transaction(function () use ($id, $v) {
                $cur = $this->records->find('ck', $id, null, true);
                if (! $cur) {
                    throw new StockConflict('not_found');
                }
                if (! hash_equals($cur['version'], $v)) {
                    throw new StockConflict('stale', $cur['record']);
                }
                $res = $this->ck->deleteDelivery($id);
                if ($res['status'] !== 'success') {
                    throw new StockConflict('invalid', $res['message']);
                }
            });
        } catch (StockConflict $e) {
            return self::conflict($e);
        }

        return ApiResponse::ok(['deleted' => 1]);
    }

    /** A pure Ordering crew member whose role may only view this warehouse ("Check-in Saja") — 403, else null. */
    private function tolakPeran(string $gudang): ?JsonResponse
    {
        return app(StockPeran::class)->bolehUbahOrdering(app(Sesi::class)->user(), $gudang === 'bar' ? 'gb' : 'ck')
            ? null
            : ApiResponse::error('forbidden', 'Peran Ordering kamu tidak boleh mencatat kiriman ke gudang ini.', 403);
    }

    private static function conflict(StockConflict $e): JsonResponse
    {
        return match ($e->getMessage()) {
            'not_found' => self::notFound(),
            'invalid' => ApiResponse::error('validation_failed', (string) $e->current, 422),
            default => ApiResponse::error('version_conflict', 'The record was changed elsewhere. Reload it and apply your change again.', 409,
                ['current' => $e->current]),
        };
    }

    // ─────────────────────────── activity log ──

    /** Without page/per_page: the legacy `limit` list. With them: one page + meta {total, page, per_page, modul}. */
    public function logIndex(Request $r): JsonResponse
    {
        if (StockPage::wanted($r)) {
            [$page, $perPage] = StockPage::read($r);
            $out = $this->log->page(self::q($r, 'from'), self::q($r, 'to'), self::q($r, 'modul'), self::q($r, 'q'), $page, $perPage);

            return ApiResponse::ok($out['rows'], [
                'total' => $out['total'], 'page' => $out['page'], 'per_page' => $perPage, 'modul' => $this->log->modules(),
            ]);
        }
        $limit = $r->query('limit', 300);

        return ApiResponse::ok($this->log->read(self::q($r, 'from'), self::q($r, 'to'), self::q($r, 'modul'), self::q($r, 'q'),
            is_numeric($limit) ? (int) $limit : 300));
    }

    /** Body {entries:[{modul, aksi, tim, ringkas, data}]}; `aktor` = the acting user. Never fails the caller. */
    public function logStore(Request $r): JsonResponse
    {
        $b = json_decode((string) $r->getContent());
        if (! $b instanceof stdClass || ! isset($b->entries) || ! is_array($b->entries)) {
            return ApiResponse::error('validation_failed', 'Send {"entries": [...]}.', 422);
        }
        $name = (string) $r->user()->name;
        foreach ($b->entries as $e) {
            if ($e instanceof stdClass) {
                $e->aktor = $name;
            }
        }

        return ApiResponse::ok(['recorded' => $this->log->write($b->entries)['dicatat']], [], 201);
    }

    // ─────────────────────────── helpers ──

    private function write(\Closure $fn, int $status = 200): JsonResponse
    {
        try {
            $row = $fn();
        } catch (StockConflict $e) {
            return match ($e->getMessage()) {
                'not_found' => self::notFound(),
                'invalid' => ApiResponse::error('validation_failed', (string) $e->current, 422),
                default => ApiResponse::error('version_conflict', 'The record was changed elsewhere. Reload it and apply your change again.', 409,
                    ['current' => $e->current]),
            };
        }

        return $row === null ? ApiResponse::ok(['deleted' => true]) : self::withVersion($row, $status);
    }

    private static function q(Request $r, string $k): string
    {
        $v = $r->query($k, '');

        return is_string($v) ? trim($v) : '';
    }

    private static function body(Request $r): ?stdClass
    {
        $b = json_decode((string) $r->getContent());

        return $b instanceof stdClass ? $b : null;
    }

    private static function version(Request $r): ?string
    {
        $h = $r->header('If-Match');
        if (is_string($h) && $h !== '') {
            return trim($h, ' "W/');
        }
        $q = $r->query('version');

        return is_string($q) && $q !== '' ? $q : null;
    }

    private static function withVersion(array $row, int $status = 200): JsonResponse
    {
        return ApiResponse::ok($row['record'], ['version' => $row['version']], $status, ['ETag' => '"'.$row['version'].'"']);
    }

    private static function versionRequired(): JsonResponse
    {
        return ApiResponse::error('version_required', 'Send the version you edited as If-Match (or ?version=).', 428);
    }

    private static function notFound(): JsonResponse
    {
        return ApiResponse::error('not_found', 'Record not found.', 404);
    }

    private static function badBody(): JsonResponse
    {
        return ApiResponse::error('validation_failed', 'The body must be a JSON object.', 422);
    }
}
