<?php

use App\Modules\Pembayaran\Http\V1\QrisController;
use Illuminate\Support\Facades\Route;

/*
 * Bank payments for the n8n bots (Mandiri SNAP QRIS). Same gate as the
 * automation feeds: a Sanctum token with the `automation:read` ability.
 */
Route::middleware(['auth:sanctum', 'automation.token', 'throttle:30,1'])->prefix('pembayaran')->group(function () {
    Route::get('provider', [QrisController::class, 'provider']);
    Route::post('qris', [QrisController::class, 'store']);
    Route::get('qris/{partnerReferenceNo}', [QrisController::class, 'show']);
});
