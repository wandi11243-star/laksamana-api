<?php

use App\Modules\Pembayaran\Http\Snap\QrisNotifyController;
use Illuminate\Support\Facades\Route;

/*
 * SNAP callback URL given to Bank Mandiri. The path follows the ASPI spec
 * (service 52), outside /api/v1 because Mandiri calls it as-is. No session,
 * no CSRF (legacy group); the X-SIGNATURE check is the gate.
 */
Route::post('snap/v1.0/qr/qr-mpm-notify', QrisNotifyController::class)->middleware('throttle:120,1');
