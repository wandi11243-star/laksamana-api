<?php

use App\Modules\Reservasi\Http\V1\GoogleClaimController;
use App\Modules\Reservasi\Http\V1\ReservasiController as C;
use App\Modules\Reservasi\Http\V1\ReservasiMemberController as Member;
use App\Modules\Reservasi\Http\V1\ReservasiRecapController as Recap;
use Illuminate\Support\Facades\Route;

// Reservasi and Service Excellent are two Panels of the same Backend and the same
// master blob, so either Modul opens this contract; page-level Akses Halaman stays
// in master (perms / sePerms), exactly as the old client-side matrix did —
// except DELETE reservations/{id}, which the API checks (HapusReservasiGate, #241).
Route::middleware(['auth:sanctum', 'module:reservasi|service_excellent'])->prefix('reservasi')->group(function () {
    Route::post('reservations', [C::class, 'store']);
    Route::put('reservations/{id}', [C::class, 'update']);
    Route::delete('reservations/{id}', [C::class, 'destroy']);

    Route::get('master', [C::class, 'master']);
    Route::put('master', [C::class, 'putMaster']);
    Route::put('master/{section}', [C::class, 'putSection']);
    Route::put('master/{section}/{id}', [C::class, 'putItem']);
    Route::delete('master/{section}/{id}', [C::class, 'deleteItem']);
    Route::get('audit', [C::class, 'audit']);
    Route::put('files/{key}', [C::class, 'putFile'])->where('key', '.+');
});

// Members: reservation guests the crew registered (MB-…). Removing one is for the Modul's admin.
Route::middleware(['auth:sanctum', 'module:reservasi|service_excellent'])->prefix('reservasi')->group(function () {
    Route::get('members', [Member::class, 'index']);
    Route::post('members', [Member::class, 'store']);
});
Route::middleware(['auth:sanctum', 'module:reservasi,admin'])->delete('reservasi/members/{phone}', [Member::class, 'destroy']);

// Database Klien marks a client who is also a member: codes by phone only, no guest history.
Route::middleware(['auth:sanctum', 'module:reservasi|service_excellent|marketing'])->get('reservasi/member-codes', [Member::class, 'codes']);

// Dana Masuk (G-14): the old Office opened this one page to `cashier` and
// `finance` too (deploy/reservasi/?embed=finance), with verify/reject rights.
// These are the endpoints that page uses. For a holder of cashier/finance
// WITHOUT reservasi|service_excellent the controller narrows them further
// (see DanaMasukGate): PATCH writes DP/transfer fields only, master reads
// only `dpMethods`. Everyone else sees no difference.
Route::middleware(['auth:sanctum', 'module:reservasi|service_excellent|cashier|finance'])->prefix('reservasi')->group(function () {
    Route::get('recap', [Recap::class, 'show']);
    Route::get('analytics', [C::class, 'analytics']);
    Route::get('dps', [C::class, 'dps']);
    Route::get('dana-masuk', [C::class, 'danaMasuk']);
    Route::get('guests/summary', [C::class, 'guestSummary']);
    Route::get('ver', [C::class, 'ver']);
    Route::get('event-closures', [C::class, 'eventClosures']);
    Route::get('reservations', [C::class, 'index']);
    Route::get('reservations/export', [C::class, 'export']);
    Route::get('reservations/{id}', [C::class, 'show']);
    Route::patch('reservations/{id}', [C::class, 'patch']);
    Route::get('master/{section}', [C::class, 'section']);
    Route::get('master-sections', [C::class, 'sections']);
    Route::post('audit', [C::class, 'storeAudit']);
    Route::get('files/{key}', [C::class, 'file'])->where('key', '.+');
});

// Event calendar: daily totals only (no guest data). Event is the one Modul that has
// no other door into Reservasi; the Reservasi holders may read it too.
Route::middleware(['auth:sanctum', 'module:reservasi|service_excellent|event'])->prefix('reservasi')->group(function () {
    Route::get('calendar-range', [C::class, 'calendarRange']);
});

// Narrow read for the manual Service Excellent Google check.
Route::middleware(['auth:sanctum', 'module:service_excellent'])->get('service-excellent/google-claim-candidates', [GoogleClaimController::class, 'index']);
