<?php

namespace App\Modules\Stock\Http\V1;

use App\Auth\OfficeAccess;
use App\Modules\Marketing\Services\MarketingQueries;
use App\Modules\Marketing\Services\MarketingRecords;
use App\Modules\Stock\Services\StockPesanEvent;
use App\Modules\Stock\Services\StockSupport;
use App\Support\Api\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use RuntimeException;

/**
 * Monitor Order › Event (owner, Dec 2026): the bought Prasmanan menus of the
 * coming Deal events, and Purchasing ordering them with a vendor per line.
 */
class StockEventController
{
    public function __construct(
        private readonly StockPesanEvent $pesan,
        private readonly OfficeAccess $access,
    ) {}

    /** GET ?dari=&sampai= (default today .. +45 days, at most 120 days). */
    public function index(Request $r, MarketingQueries $mkt): JsonResponse
    {
        $hari = StockSupport::now('Y-m-d');
        $dari = self::tgl($r->query('dari')) ?? $hari;
        $sampai = self::tgl($r->query('sampai')) ?? date('Y-m-d', strtotime($dari.' +45 days'));
        if ($sampai < $dari || strtotime($sampai) - strtotime($dari) > 120 * 86400) {
            return ApiResponse::error('validation_failed', 'Rentang tanggal tidak sah (paling panjang 120 hari).', 422);
        }
        $menu = $this->pesan->menuDibeli();
        $events = $menu ? $mkt->menuRentang($dari, $sampai) : [];

        return ApiResponse::ok([
            'menu' => $menu,
            'events' => $events,
            'orders' => (object) $this->pesan->barisBanyak(array_column($events, 'id')),
            'vendorTerakhir' => (object) $this->pesan->vendorTerakhir(),
        ], ['dari' => $dari, 'sampai' => $sampai, 'hariIni' => $hari]);
    }

    /** POST {items:[{item, qty > 0, unit?, note?, vendor?, konfirm?}]} — arrival = the event date. */
    public function order(Request $r, string $eventId, MarketingRecords $records): JsonResponse
    {
        $ev = $records->find('events', $eventId);
        if (! $ev) {
            return ApiResponse::error('not_found', 'Event tidak ditemukan.', 404);
        }
        $tgl = self::tgl($ev['tanggal'] ?? null);
        if ($tgl === null) {
            return ApiResponse::error('validation_failed', 'Event ini belum punya tanggal.', 422);
        }
        $b = $r->json()->all();
        $items = is_array($b) ? ($b['items'] ?? null) : null;
        if (! is_array($items) || ! array_is_list($items) || ! $items || count($items) > 60) {
            return ApiResponse::error('validation_failed', 'Send {"items": [...]} (1 to 60).', 422);
        }
        $bersih = [];
        foreach ($items as $it) {
            $nama = is_array($it) && is_string($it['item'] ?? null) ? trim($it['item']) : '';
            $qty = is_array($it) && is_numeric($it['qty'] ?? null) ? (float) $it['qty'] : 0.0;
            if ($nama === '' || $qty <= 0 || $qty > 100000) {
                return ApiResponse::error('validation_failed', 'Tiap baris perlu nama menu dan jumlah lebih dari 0.', 422);
            }
            $teks = fn (string $k, int $n) => mb_substr(trim((string) (is_scalar($it[$k] ?? null) ? $it[$k] : '')), 0, $n);
            $bersih[] = ['item' => $nama, 'qty' => $qty, 'unit' => $teks('unit', 30), 'note' => $teks('note', 300),
                'vendor' => $teks('vendor', 120), 'konfirm' => ($it['konfirm'] ?? false) === true];
        }
        $pic = (string) ($this->access->userById((string) $r->user()->getKey())['name'] ?? $r->user()->getKey());
        try {
            $res = $this->pesan->pesan($eventId, (string) ($ev['nama'] ?? $eventId), $tgl, $bersih, $pic);
        } catch (RuntimeException $e) {
            return ApiResponse::error('validation_failed', $e->getMessage(), 422);
        }

        return ApiResponse::ok($res);
    }

    private static function tgl(mixed $v): ?string
    {
        $s = is_string($v) ? substr(trim($v), 0, 10) : '';

        return preg_match('/^\d{4}-\d{2}-\d{2}$/', $s) ? $s : null;
    }
}
