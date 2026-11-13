<?php

namespace App\Modules\Stock\Http\V1;

use App\Modules\Stock\Services\StockPeran;
use App\Support\Api\ApiResponse;
use App\Support\Legacy\Sesi;
use Illuminate\Http\JsonResponse;

/** GET /api/v1/stock/me — the caller's own Ordering / Purchasing role and screen permissions (StockPeran). */
class StockPeranController
{
    public function __construct(private readonly StockPeran $peran, private readonly Sesi $sesi) {}

    public function show(): JsonResponse
    {
        $u = $this->sesi->user();
        if (! $u) {
            return ApiResponse::error('unauthenticated', 'Sesi tidak dikenali.', 401);
        }

        return ApiResponse::ok((object) $this->peran->untuk($u));
    }
}
