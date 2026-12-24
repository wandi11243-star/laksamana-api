<?php

use App\Modules\Ticketing\Http\V1\BoxOfficeController as BO;
use App\Modules\Ticketing\Http\V1\BuyerController as B;
use App\Modules\Ticketing\Http\V1\ShopController as C;
use Illuminate\Support\Facades\Route;

// The public ticket shop: Buyers are not Office Users (see ShopController).
Route::prefix('tickets')->group(function () {
    Route::get('events', [C::class, 'events']);
    Route::get('events/{id}', [C::class, 'event']);
    Route::get('events/{id}/seatmap', [C::class, 'seatMap']);
    Route::get('events/{id}/poster', [C::class, 'poster']);

    Route::post('holds', [C::class, 'hold']);
    Route::delete('holds/{token}', [C::class, 'release']);

    Route::post('checkout', [C::class, 'checkout']);
    Route::post('upgrades', [C::class, 'upgrade']);

    Route::post('buyers', [B::class, 'register']);
    Route::post('sessions', [B::class, 'login']);
    Route::delete('sessions', [B::class, 'logout']);
    Route::get('me', [B::class, 'me']);
    Route::get('me/orders', [B::class, 'orders']);
    Route::post('password/forgot', [B::class, 'forgotPassword']);
    Route::post('password/reset', [B::class, 'resetPassword']);

    Route::get('orders/{ref}', [C::class, 'order']);
    Route::get('orders/{ref}/eticket.pdf', [C::class, 'eticket']);
    Route::post('orders/{ref}/simulate-payment', [C::class, 'simulatePayment']);
});

// The office's own ticket counter (Office users, not Buyers). Roles are checked in the service.
Route::middleware(['auth:sanctum', 'module:event'])->prefix('event')->group(function () {
    Route::get('events/{id}/seat-map', [BO::class, 'plan']);
    Route::post('events/{id}/bookings', [BO::class, 'book']);
    Route::post('events/{id}/seat-locks', [BO::class, 'lock']);
    Route::post('events/{id}/seat-map/template', [BO::class, 'template']);
    Route::post('bookings/{orderId}/payments', [BO::class, 'pay']);
    Route::post('bookings/{orderId}/cancel', [BO::class, 'cancel']);
});
