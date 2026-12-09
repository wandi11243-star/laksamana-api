<?php

declare(strict_types=1);

namespace App\Modules\Pembayaran\Http\V1;

use App\Modules\Pembayaran\Services\MandiriSnap;
use App\Support\Api\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use RuntimeException;

/**
 * n8n -> us: create / check a Mandiri dynamic QRIS for a reservation DP.
 * Same automation token as the feeds. Answers 503 until Mandiri is set up,
 * so the bots keep using Xendit.
 */
final class QrisController
{
    public function provider(): JsonResponse
    {
        return ApiResponse::ok([
            'provider' => (string) config('snap.payment_provider', 'xendit'),
            'mandiriReady' => MandiriSnap::ready(),
        ]);
    }

    public function store(Request $request, MandiriSnap $snap): JsonResponse
    {
        $v = $request->validate([
            'partnerReferenceNo' => ['required', 'string', 'max:64', 'regex:/^[A-Za-z0-9._-]+$/'],
            'amount' => ['required', 'integer', 'min:1000', 'max:100000000'],
            'validityMinutes' => ['nullable', 'integer', 'min:5', 'max:1440'],
        ]);
        if (! MandiriSnap::ready()) {
            return ApiResponse::error('mandiri_not_ready', 'Mandiri SNAP is not configured yet.', 503);
        }

        try {
            $qr = $snap->generateQr($v['partnerReferenceNo'], (int) $v['amount'], $v['validityMinutes'] ?? null);
        } catch (RuntimeException $e) {
            Log::error('snap.mandiri.qr: '.$e->getMessage(), ['ref' => $v['partnerReferenceNo']]);

            return ApiResponse::error('mandiri_error', $e->getMessage(), 502);
        }
        unset($qr['raw']);

        return ApiResponse::created($qr);
    }

    public function show(Request $request, MandiriSnap $snap, string $partnerReferenceNo): JsonResponse
    {
        if (! MandiriSnap::ready()) {
            return ApiResponse::error('mandiri_not_ready', 'Mandiri SNAP is not configured yet.', 503);
        }
        try {
            $res = $snap->queryQr($partnerReferenceNo, (string) $request->query('referenceNo', ''));
        } catch (RuntimeException $e) {
            return ApiResponse::error('mandiri_error', $e->getMessage(), 502);
        }

        return ApiResponse::ok([
            'partnerReferenceNo' => $partnerReferenceNo,
            'status' => (string) ($res['latestTransactionStatus'] ?? ''),
            'paid' => ($res['latestTransactionStatus'] ?? '') === '00',
            'statusDesc' => (string) ($res['transactionStatusDesc'] ?? ''),
            'responseCode' => (string) ($res['responseCode'] ?? ''),
        ]);
    }
}
