<?php

use App\Modules\Marketing\Http\V1\MarketingController as C;
use Illuminate\Support\Facades\Route;

// DP Event (G-15): the Dana Masuk page (Reservasi, and Cashier / Kas Kecil
// through it) shows event & VIP payments next to reservation DPs. The legacy
// endpoint (dpMasuk) had no module gate; this one opens to those Modules only.
// It is deliberately narrow — payments only, no CRM, pipeline or invoice.
Route::middleware(['auth:sanctum', 'module:marketing|reservasi|cashier|finance'])->prefix('marketing')->group(function () {
    Route::get('dp', [C::class, 'dp']);
});

// Design queue (G-16): Konten's production crew reads and finishes Marketing's
// design requests. The old Konten page called the legacy designReqs/designReq/
// designReqSet/designReqOpsi actions, which had no module gate; these four
// routes open to both modules. Creating, replacing or deleting design requests
// stays marketing-only (the generic /{resource} routes below).
Route::middleware(['auth:sanctum', 'module:marketing|konten'])->prefix('marketing')->group(function () {
    Route::get('design-queue', [C::class, 'designQueue']);
    Route::get('design-requests/{id}', [C::class, 'designRequest']);
    Route::put('design-requests/{id}/progress', [C::class, 'designProgress']);
    Route::put('design-options', [C::class, 'designOptions']);
});

// Agenda range: the BD calendar's Marketing band (read-only, calendar fields
// only, no money). The old backend was open to every holder, so this opens to
// both modules, like the Event side (event/events-range).
Route::middleware(['auth:sanctum', 'module:marketing|bd'])->prefix('marketing')->group(function () {
    Route::get('agenda-range', [C::class, 'agendaRange']);
});

// Breakdown Sumber Omset (Finance) is filled by `kompas` holders, cashiers who
// hold no marketing: this read creates their Marketing and VIP rows. One day only.
Route::middleware(['auth:sanctum', 'module:marketing|kompas'])->prefix('marketing')->group(function () {
    Route::get('events-on/{date}', [C::class, 'eventsOn'])->where('date', '\d{4}-\d{2}-\d{2}');
});

// Event calendar: its Marketing band for an account with module event but not
// marketing (calendar fields only; Deal / Event Done only unless it holds marketing).
Route::middleware(['auth:sanctum', 'module:marketing|event'])->prefix('marketing')->group(function () {
    Route::get('calendar-range', [C::class, 'calendarRange']);
});

Route::middleware(['auth:sanctum', 'module:marketing'])->prefix('marketing')->group(function () {
    // bootstrap + read models
    Route::get('state', [C::class, 'state']);

    // timeline
    Route::get('activities', [C::class, 'activities']);
    Route::post('activities', [C::class, 'logActivity']);

    // settings documents (settings, baseline, rolePerms, roleNav, menuDb, katalog, fbFormats, fbSubs, roleAcc, kalkHistori)
    Route::get('documents/{doc}', [C::class, 'document']);
    Route::put('documents/{doc}', [C::class, 'putDocument']);

    // files
    Route::post('files', [C::class, 'upload']);
    Route::post('files/chunks', [C::class, 'uploadChunk']);
    Route::get('files/{key}', [C::class, 'file'])->where('key', '[A-Za-z0-9._-]+');

    // Bought Prasmanan menus of one event, read-only (owner, Dec 2026): Marketing
    // confirms rows in the Menu Final; Purchasing orders them (Stock event-snacks).
    Route::get('events/{id}/purchase', [C::class, 'eventPurchase']);

    // records: clients, events, followups, approvals, users, staff, task-templates,
    // task-categories, categories, notifications, vip, design-requests
    $res = 'clients|events|followups|approvals|users|staff|task-templates|task-categories|categories|notifications|vip|design-requests';
    Route::get('{resource}', [C::class, 'index'])->where('resource', $res);
    Route::post('{resource}', [C::class, 'store'])->where('resource', $res);
    Route::get('{resource}/{id}', [C::class, 'show'])->where('resource', $res);
    Route::put('{resource}/{id}', [C::class, 'update'])->where('resource', $res);
    Route::patch('{resource}/{id}', [C::class, 'patch'])->where('resource', $res);
    Route::delete('{resource}/{id}', [C::class, 'destroy'])->where('resource', $res);
});
