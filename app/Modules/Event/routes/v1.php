<?php

use App\Modules\Event\Http\V1\EventAdminController as AD;
use App\Modules\Event\Http\V1\EventController as C;
use App\Modules\Event\Http\V1\EventDesainController as D;
use Illuminate\Support\Facades\Route;

// The Event Planner's page permissions (Akses Halaman per peran) are enforced by
// the app itself; the old backend was open to every holder, so v1 gates on the
// module only.
//
// The event list is also open to Marketing: its calendar shows the EMS events as
// a read-only band, as the old open backend let it (registered first, so it wins
// over the module:event `{resource}` route below).
Route::middleware(['auth:sanctum', 'module:event|marketing'])->get('event/events', [C::class, 'index'])->defaults('resource', 'events');

// The BD calendar's Event band (read-only, calendar fields only, no money).
Route::middleware(['auth:sanctum', 'module:event|marketing|bd'])->get('event/events-range', [C::class, 'eventsRange']);

// Breakdown Sumber Omset (Finance) is filled by `kompas` holders, cashiers who
// hold no event: this read creates their internal event rows (no money).
Route::middleware(['auth:sanctum', 'module:event|kompas'])->get('event/events-on/{date}', [C::class, 'eventsOn']);

Route::middleware(['auth:sanctum', 'module:event'])->prefix('event')->group(function () {
    Route::get('state', [C::class, 'state']);
    Route::get('stats', [C::class, 'stats']);

    // settings documents: entertainmentRules, role, layoutTemplates
    $keys = 'entertainmentRules|role|layoutTemplates';
    Route::get('settings', [C::class, 'settings']);
    Route::get('settings/{key}', [C::class, 'setting'])->where('key', $keys);
    Route::put('settings/{key}', [C::class, 'putSetting'])->where('key', $keys);

    // v1-only settings document (not in /settings, /state or the legacy routes):
    // default talent hours per category and per talent. Not matched by `$keys` above.
    Route::get('settings/jamTalent', [C::class, 'setting'])->defaults('key', 'jamTalent');
    Route::put('settings/jamTalent', [C::class, 'putJamTalent']);
    // talent days off per date / category / slot (dashboard H-3 warning, Talent Schedule)
    Route::get('settings/jadwalOff', [C::class, 'setting'])->defaults('key', 'jadwalOff');
    Route::put('settings/jadwalOff', [C::class, 'putJadwalOff']);
    // partner database (Event › Database Mitra; picked in a partnership event's briefing)
    Route::get('settings/mitra', [C::class, 'setting'])->defaults('key', 'mitra');
    Route::put('settings/mitra', [C::class, 'putMitra']);

    // Request Design & Content: Event's requests in Marketing's design store (asal=event), read by Konten's queues
    Route::get('design-requests', [D::class, 'index']);
    Route::post('design-requests', [D::class, 'store']);
    Route::get('design-requests/{id}', [D::class, 'show'])->where('id', '[A-Za-z0-9_-]+');
    Route::patch('design-requests/{id}', [D::class, 'patch'])->where('id', '[A-Za-z0-9_-]+');
    Route::delete('design-requests/{id}', [D::class, 'destroy'])->where('id', '[A-Za-z0-9_-]+');

    // Talent schedule roster: many schedule writes in one transaction. Registered
    // before the `{resource}` routes below; `{resource}/{id}` has no POST anyway.
    Route::post('schedules/batch', [C::class, 'scheduleBatch']);

    // event details (rundown, budget, sponsors…): one document per event
    Route::get('event-details', [C::class, 'details']);
    Route::get('event-details/{eventId}', [C::class, 'detail']);
    Route::put('event-details/{eventId}', [C::class, 'putDetail']);
    Route::delete('event-details/{eventId}', [C::class, 'deleteDetail']);

    // check-ins: append-only (no update, no delete)
    Route::get('checkins', [C::class, 'checkins']);
    Route::post('checkins', [C::class, 'addCheckin']);

    // files (talent documents incl. KTP, transfer receipts, posters)
    Route::post('files', [C::class, 'upload']);
    Route::get('files/{key}', [C::class, 'file'])->where('key', '[A-Za-z0-9._-]+');

    $res = 'talents|events|schedules|recurring-rules|talent-payments|ticket-classes|seats|orders|tickets|ideas|refunds|calendar-extra';
    Route::get('{resource}', [C::class, 'index'])->where('resource', $res);
    Route::post('{resource}', [C::class, 'store'])->where('resource', $res);
    Route::get('{resource}/{id}', [C::class, 'show'])->where('resource', $res);
    Route::put('{resource}/{id}', [C::class, 'update'])->where('resource', $res);
    Route::patch('{resource}/{id}', [C::class, 'patch'])->where('resource', $res);
    Route::delete('{resource}/{id}', [C::class, 'destroy'])->where('resource', $res);
});

// G-13 (#187): "KOSONGKAN SEMUA DATA" — module admin, typed confirmation KOSONGKAN.
Route::middleware(['auth:sanctum', 'module:event,admin'])->post('event/admin/reset', [AD::class, 'reset']);
