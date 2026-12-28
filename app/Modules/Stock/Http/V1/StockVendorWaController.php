<?php

namespace App\Modules\Stock\Http\V1;

use App\Modules\Stock\Services\StockConflict;
use App\Modules\Stock\Services\StockOrderWa;
use App\Support\Api\ApiResponse;
use App\Support\Gowa;
use App\Support\GowaGagal;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Monitor Order › Order: vendor orders straight to WhatsApp (see StockOrderWa). */
class StockVendorWaController
{
    public function __construct(private readonly StockOrderWa $wa) {}

    /** Is the Purchasing number connected, so the pop-up can say so before anyone sends. */
    public function status(): JsonResponse
    {
        return ApiResponse::ok(['siap' => Gowa::tersambung(StockOrderWa::device()), 'uji' => Gowa::modeUji()]);
    }

    public function kirim(Request $r): JsonResponse
    {
        $b = $r->validate([
            'vendor' => ['required', 'string', 'max:120'],
            'items' => ['required', 'array', 'list', 'min:1', 'max:100'],
            'items.*.nomorOrder' => ['required', 'string', 'max:100', 'distinct:strict'],
            'items.*.qty' => ['required', 'numeric', 'gt:0', 'max:1000000'],
            'items.*.version' => ['required', 'string', 'max:100'],
            'tglJemput' => ['nullable', 'date_format:Y-m-d'],
            'pratinjau' => ['nullable', 'boolean'],
            'paksa' => ['nullable', 'boolean'],
            'sudahMasuk' => ['nullable', 'boolean'],
        ]);
        $items = array_map(fn ($i) => ['nomorOrder' => $i['nomorOrder'], 'qty' => (float) $i['qty'], 'version' => $i['version']], $b['items']);
        try {
            return ApiResponse::ok($this->wa->kirim($b['vendor'], $items, (string) ($b['tglJemput'] ?? ''), (string) $r->user()->name,
                (bool) ($b['paksa'] ?? false), (bool) ($b['pratinjau'] ?? false), (bool) ($b['sudahMasuk'] ?? false)));
        } catch (GowaGagal $e) {
            return ApiResponse::error('wa_gagal', $e->getMessage(), 502);
        } catch (StockConflict $e) {
            return match ($e->getMessage()) {
                'invalid' => ApiResponse::error('validation_failed', (string) $e->current, 422),
                'sedang_dikirim' => ApiResponse::error('sedang_dikirim', 'Order ini sedang dikirim orang lain. Tunggu sebentar.', 409),
                'kirim_ragu' => ApiResponse::error('kirim_ragu', 'Pengiriman sebelumnya tidak pasti sampai. Cek chat di HP Purchasing dulu.', 409),
                default => ApiResponse::error('version_conflict', 'Ada barang yang sudah berubah atau sudah diorder. Muat ulang daftarnya.', 409),
            };
        }
    }

    /** Body {ids: [id of each send]}: one recap of the caller's own sends to the Purchasing group. */
    public function laporan(Request $r): JsonResponse
    {
        $b = $r->validate([
            'ids' => ['required', 'array', 'list', 'min:1', 'max:100'],
            'ids.*' => ['required', 'string', 'max:60'],
        ]);
        try {
            return ApiResponse::ok(['dilaporkan' => $this->wa->laporan($b['ids'], (string) $r->user()->name)]);
        } catch (GowaGagal $e) {
            return ApiResponse::error('wa_gagal', $e->getMessage(), 502);
        }
    }
}
