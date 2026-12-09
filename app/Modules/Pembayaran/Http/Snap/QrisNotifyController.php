<?php

declare(strict_types=1);

namespace App\Modules\Pembayaran\Http\Snap;

use App\Modules\Pembayaran\Services\QrisNotify;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Mandiri -> us: QRIS payment notification (SNAP envelope, not the v1 one). */
final class QrisNotifyController
{
    public function __invoke(Request $request, QrisNotify $notify): JsonResponse
    {
        $out = $notify->handle($request);

        return response()->json($out['body'], $out['status']);
    }
}
