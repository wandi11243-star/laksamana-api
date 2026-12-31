<?php

use App\Modules\Ticketing\Http\Middleware\RequireTicketSeller;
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

// The office's own ticket counter (Office users, not Buyers), used from the Event
// and the Reservasi panel; neither needs the other's module. Reading is open to
// both, writing goes through RequireTicketSeller. Roles are checked in the service.
Route::middleware(['auth:sanctum', 'module:event|reservasi'])->prefix('event')->group(function () {
    Route::get('ticketed-events', [BO::class, 'events']);
    Route::get('events/{id}/seat-map', [BO::class, 'plan']);
    Route::get('events/{id}/bookings', [BO::class, 'orders']);
    Route::get('bookings/{orderId}/tickets', [BO::class, 'tickets']);
    Route::get('bookings/{orderId}/departures', [BO::class, 'departures']);
});
Route::middleware(['auth:sanctum', 'module:event|reservasi', RequireTicketSeller::class])->prefix('event')->group(function () {
    Route::post('events/{id}/bookings', [BO::class, 'book']);
    Route::post('events/{id}/seat-locks', [BO::class, 'lock']);
    Route::post('bookings/{orderId}/payments', [BO::class, 'pay']);
    Route::post('bookings/{orderId}/cancel', [BO::class, 'cancel']);
    Route::post('bookings/{orderId}/move', [BO::class, 'move']);
    Route::post('bookings/{orderId}/seats', [BO::class, 'addSeats']);
    Route::post('bookings/{orderId}/exchange', [BO::class, 'exchange']);
    Route::post('bookings/{orderId}/contact', [BO::class, 'contact']);
    Route::post('bookings/{orderId}/refunds', [BO::class, 'refund']);
    Route::post('bookings/{orderId}/arrivals', [BO::class, 'arrive']);
    Route::post('bookings/{orderId}/departures', [BO::class, 'leave']);
    Route::post('bookings/{orderId}/departures/undo', [BO::class, 'comeBack']);
    Route::post('bookings/{orderId}/extras/table', [BO::class, 'placeExtra']);
    Route::post('bookings/{orderId}/seats/remove', [BO::class, 'removePlaces']);
    // taking an action back
    Route::post('bookings/{orderId}/arrivals/undo', [BO::class, 'unarrive']);
    Route::post('bookings/{orderId}/seats/undo', [BO::class, 'undoAddition']);
    Route::post('bookings/{orderId}/restore', [BO::class, 'restore']);
    Route::post('bookings/{orderId}/proofs', [BO::class, 'addProof']);
});

// Prices and layout: the Event panel only.
Route::middleware(['auth:sanctum', 'module:event'])->prefix('event')->group(function () {
    Route::put('events/{id}/promos', [BO::class, 'savePromos']);
    Route::put('events/{id}/seat-map', [BO::class, 'saveLayout']);
    Route::post('events/{id}/seat-map/template', [BO::class, 'template']);
    Route::post('events/{id}/seat-map/refresh', [BO::class, 'refreshLayout']);
    Route::get('seat-templates', [BO::class, 'templates']);
    Route::post('seat-templates', [BO::class, 'saveTemplate']);
    Route::delete('seat-templates/{templateId}', [BO::class, 'deleteTemplate']);
    // filed at the counter, decided by Manajemen (checked in the service)
    Route::post('refunds/{refundId}/approve', [BO::class, 'approveRefund']);
});

// Ticket money: the Event crew and Finance. Who may void is decided in the service.
Route::middleware(['auth:sanctum', 'module:event|finance'])->prefix('event')->group(function () {
    Route::get('ticket-recap', [BO::class, 'recap']);
    Route::get('ticket-recap.csv', [BO::class, 'recapCsv']);
});

// Looking at a proof of payment: whoever sells, runs the night or counts the money.
Route::middleware(['auth:sanctum', 'module:event|reservasi|finance'])
    ->get('event/bookings/{orderId}/proofs/{key}', [BO::class, 'proofFile'])->where('key', '[A-Za-z0-9._-]+');

// Putting recorded money right: also the Reservasi crew (who may is decided in the service).
Route::middleware(['auth:sanctum', 'module:event|finance|reservasi', RequireTicketSeller::class.':finance'])->prefix('event/bookings/{orderId}')->group(function () {
    Route::delete('proofs/{key}', [BO::class, 'removeProof'])->where('key', '[A-Za-z0-9._-]+');
    Route::post('corrections', [BO::class, 'correct']);
    Route::post('void', [BO::class, 'void']);
});
