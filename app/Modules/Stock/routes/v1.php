<?php

use App\Modules\Stock\Http\PeranPurchasing as PP;
use App\Modules\Stock\Http\V1\BreakLossController as BL;
use App\Modules\Stock\Http\V1\HppController as H;
use App\Modules\Stock\Http\V1\StockAccController as ACC;
use App\Modules\Stock\Http\V1\StockAdminController as A;
use App\Modules\Stock\Http\V1\StockController as C;
use App\Modules\Stock\Http\V1\StockEntriesController as E;
use App\Modules\Stock\Http\V1\StockEventController as EV;
use App\Modules\Stock\Http\V1\StockPeranController as P;
use App\Modules\Stock\Http\V1\StockVendorWaController as VW;
use Illuminate\Support\Facades\Route;

// One Backend, several Panels (Office Modul): ordering, purchasing, hpp, usage.
// Reads are open to any of them; writes follow who does them in the old Panels.
$any = 'module:ordering|purchasing|hpp|usage';
$kind = 'products|vendors';

// G-02 (#178): BD (the Vendor column on purchase orders) and Brankas (payee
// name + account number) read the vendor master without holding a stock
// module — as they already do against the ungated legacy vendors.php. These
// literal routes come first so the generic {kind} group below (stock-only)
// never answers them with 403. Vendor GETs only: products, orders and every
// other stock read keep the stock-only gate, and all vendor writes stay
// purchasing-only. Finance joins them (#260): Kas Kecil's Planning
// Pembayaran shows the same payee details (deploy/finance/kas:7065-7073).
Route::middleware(['auth:sanctum', 'module:ordering|purchasing|hpp|usage|bd|brankas|finance'])->prefix('stock')->group(function () {
    Route::get('vendors', [C::class, 'catalogIndex'])->defaults('kind', 'vendors');
    Route::get('vendors/{nama}', [C::class, 'vendorShow'])->where('nama', '.+');
});

Route::middleware(['auth:sanctum', $any])->prefix('stock')->group(function () use ($kind) {
    Route::get('{kind}', [C::class, 'catalogIndex'])->where('kind', $kind);
    Route::get('{kind}/{nama}', [C::class, 'catalogShow'])->where(['kind' => $kind, 'nama' => '.+']);

    Route::get('orders', [C::class, 'orderIndex']);
    Route::get('orders/batches', [C::class, 'batches']);
    Route::get('orders/stats', [C::class, 'stats']);
    Route::get('orders/{nomor}', [C::class, 'orderShow']);

    Route::get('stock-today', [C::class, 'stockToday']);
    // The caller's own Ordering / Purchasing role + screen permissions (crew lists stay admin-only).
    Route::get('me', [P::class, 'show']);
});

// Literal paths + ->defaults('kind'): route values reach the controller in order
// (URI params first, then defaults), hence the ($r, $nama, $kind) signatures.
// Product database: Purchasing, and HPP (its ingredient editor saves products).
Route::middleware(['auth:sanctum', 'module:purchasing|hpp', PP::class.':database,hpp'])->prefix('stock')->group(function () {
    Route::post('products', [C::class, 'catalogStore'])->defaults('kind', 'products');
    Route::patch('products/{nama}', [C::class, 'catalogUpdate'])->where('nama', '.+')->defaults('kind', 'products');
    Route::delete('products/{nama}', [C::class, 'catalogDestroy'])->where('nama', '.+')->defaults('kind', 'products');
    Route::post('products-import', [C::class, 'catalogImport'])->defaults('kind', 'products');
});

// Crew ordering and check-in happen in both Ordering and Purchasing.
Route::middleware(['auth:sanctum', 'module:ordering|purchasing'])->prefix('stock')->group(function () {
    Route::post('orders/batches', [C::class, 'submitBatch']);
    // Approval Order (ACC Head): the head (or an Ordering admin) decides, the requester may withdraw.
    Route::get('approvals', [ACC::class, 'index']);
    Route::post('approvals/{id}/decision', [ACC::class, 'decide']);
    Route::post('approvals/{id}/cancel', [ACC::class, 'cancel']);
    // Purchasing view may not change orders (Ordering holders check in through the same route).
    Route::patch('orders/{nomor}', [C::class, 'orderUpdate'])->middleware(PP::class.':dashboard|jemput,ordering');
    Route::delete('orders/{nomor}', [C::class, 'orderDestroy'])->middleware(PP::class.':dashboard,ordering');
    Route::put('stock-today', [C::class, 'putStockToday']);
});

// Purchasing only: vendor database, the monitor's archive/restore, the migration import.
Route::middleware(['auth:sanctum', 'module:purchasing'])->prefix('stock')->group(function () {
    Route::post('vendors', [C::class, 'catalogStore'])->defaults('kind', 'vendors')->middleware(PP::class.':database');
    Route::patch('vendors/{nama}', [C::class, 'catalogUpdate'])->where('nama', '.+')->defaults('kind', 'vendors')->middleware(PP::class.':database');
    Route::delete('vendors/{nama}', [C::class, 'catalogDestroy'])->where('nama', '.+')->defaults('kind', 'vendors')->middleware(PP::class.':database');
    Route::post('vendors-import', [C::class, 'catalogImport'])->defaults('kind', 'vendors')->middleware(PP::class.':database');
    Route::post('orders/archive', [C::class, 'archive'])->defaults('to', 'archive')->middleware(PP::class.':dashboard');
    Route::post('orders/unarchive', [C::class, 'archive'])->defaults('to', 'unarchive')->middleware(PP::class.':dashboard');
    Route::post('orders/import', [C::class, 'import']);
    // Monitor Order › Event: bought Prasmanan menus of coming Deal events (Dec 2026).
    Route::get('event-snacks', [EV::class, 'index'])->middleware(PP::class.':dashboard');
    Route::post('event-snacks/{eventId}/order', [EV::class, 'order'])->middleware(PP::class.':dashboard');
    // Monitor Order › Order: one vendor's lines sent straight to its WhatsApp (Dec 2026).
    Route::get('vendor-wa', [VW::class, 'status'])->middleware(PP::class.':dashboard');
    Route::post('vendor-wa', [VW::class, 'kirim'])->middleware([PP::class.':dashboard', 'throttle:60,1']);
    Route::post('vendor-wa/laporan', [VW::class, 'laporan'])->middleware([PP::class.':dashboard', 'throttle:20,1']);
});

// ─── #35: Central Kitchen, Usage Panel records, activity log ───

// CK ledger: everyone who sees stock reads it; manual movements are Purchasing's
// Central Kitchen tab; the outlet → CK delivery is sent from Ordering.
Route::middleware(['auth:sanctum', $any])->prefix('stock/ck')->group(function () {
    Route::get('balance', [E::class, 'ckBalance']);
    Route::get('movements', [E::class, 'index'])->defaults('kind', 'ck');
    Route::get('movements/{id}', [E::class, 'show'])->defaults('kind', 'ck');
});
Route::middleware(['auth:sanctum', 'module:purchasing', PP::class.':ck'])->prefix('stock/ck')->group(function () {
    Route::post('movements', [E::class, 'store'])->defaults('kind', 'ck');
    Route::patch('movements/{id}', [E::class, 'update'])->defaults('kind', 'ck');
    Route::delete('movements/{id}', [E::class, 'destroy'])->defaults('kind', 'ck');
});
Route::middleware(['auth:sanctum', 'module:ordering|purchasing'])->prefix('stock')->group(function () {
    Route::post('ck/deliveries', [E::class, 'ckDeliver']);
    Route::patch('ck/deliveries/{id}', [E::class, 'ckDeliverUpdate']);
    Route::delete('ck/deliveries/{id}', [E::class, 'ckDeliverDelete']);
    Route::post('logs', [E::class, 'logStore']);
});
// Log Aktivitas is an admin page of Purchasing (it names people and what they changed).
Route::middleware(['auth:sanctum', 'module:purchasing,admin'])->get('stock/logs', [E::class, 'logIndex']);

// The Usage Panel (Pemakaian): Daily SO, event usage, waste, serah terima.
Route::middleware(['auth:sanctum', 'module:usage'])->prefix('stock')->group(function () {
    foreach (['usage', 'waste', 'handovers', 'opname'] as $k) {
        Route::get($k, [E::class, 'index'])->defaults('kind', $k);
        Route::post($k, [E::class, 'store'])->defaults('kind', $k);
        Route::get("$k/{id}", [E::class, 'show'])->defaults('kind', $k);
        Route::patch("$k/{id}", [E::class, 'update'])->defaults('kind', $k);
        Route::delete("$k/{id}", [E::class, 'destroy'])->defaults('kind', $k);
    }
    Route::get('waste/{id}/photo', [E::class, 'photo'])->defaults('kind', 'waste');
    Route::get('handovers/{id}/photo', [E::class, 'photo'])->defaults('kind', 'handovers');
});

// ─── #36: HPP & Resep (the HPP Panel) ───
// G-25 (#279, #284): Marketing's Menu Kalkulator reads the live HPP recipe
// graph without holding a stock module — as it already does against the
// ungated legacy hpp.php/items.php. Read-only; every HPP write stays hpp-only.
// `tree` (Resep, the kitchen & bar crew) is NOT here: these reads carry prices,
// and the crew may see quantities only — it reads /hpp/resep-kru (Dec 2026).
// NOTE: each URI below exists exactly once in this file. A duplicate
// identical URI+method collapses to the LAST registration (verified via
// route:list -v), silently re-gating it — see #281.
Route::middleware(['auth:sanctum', 'module:hpp|marketing'])->prefix('stock/hpp')->group(function () {
    Route::get('bundle', [H::class, 'bundle']);
    Route::get('ingredients', [H::class, 'ingredientIndex']);
    Route::get('ingredients/{nama}', [H::class, 'ingredientShow'])->where('nama', '.+');
    Route::get('recipes', [H::class, 'recipeIndex']);
    Route::get('recipes/{id}', [H::class, 'recipeShow']);
    Route::get('settings', [H::class, 'settingsShow']);
});

Route::middleware(['auth:sanctum', 'module:hpp'])->prefix('stock/hpp')->group(function () {
    Route::post('ingredients', [H::class, 'ingredientStore']);
    Route::patch('ingredients/{nama}', [H::class, 'ingredientUpdate'])->where('nama', '.+');
    Route::delete('ingredients/{nama}', [H::class, 'ingredientDestroy'])->where('nama', '.+');
    Route::post('ingredients-import', [H::class, 'ingredientImport']);
    Route::post('ingredients-merge', [H::class, 'ingredientMerge']);
    Route::post('pull-products', [H::class, 'pullProducts']);
    Route::post('remove-shadows', [H::class, 'removeShadows']);
    Route::post('align-names', [H::class, 'alignNames']);

    Route::post('recipes', [H::class, 'recipeStore']);
    Route::patch('recipes/{id}', [H::class, 'recipeUpdate']);
    Route::delete('recipes/{id}', [H::class, 'recipeDestroy']);
    Route::put('recipes/{id}/dibeli', [H::class, 'recipeDibeli']);
    Route::post('recipes-import', [H::class, 'recipeImport']);

    Route::get('usage/{bulan}', [H::class, 'monthShow']);
    Route::patch('usage/{bulan}', [H::class, 'monthUpdate']);
    Route::patch('settings', [H::class, 'settingsUpdate']);
});
// The one-time move from Excel can wipe HPP (`replace`): HPP admins only.
Route::middleware(['auth:sanctum', 'module:hpp,admin'])->post('stock/hpp/import', [H::class, 'import']);

// Resep (Modul `tree`): every active recipe with its quantities and NO price
// field — the screen the kitchen & bar crew reads (owner, Dec 2026).
Route::middleware(['auth:sanctum', 'module:tree|hpp'])->get('stock/hpp/resep-kru', [H::class, 'crewRecipes']);

// #37: Purchasing crew, Ordering crew, Akses Halaman settings and the training archive.
Route::middleware(['auth:sanctum', 'module:purchasing,admin'])->prefix('stock')->group(function () {
    Route::get('users', [A::class, 'userIndex'])->defaults('kind', 'purchasing');
    Route::post('users', [A::class, 'userStore'])->defaults('kind', 'purchasing');
    Route::get('users/{id}', [A::class, 'userShow'])->defaults('kind', 'purchasing');
    Route::patch('users/{id}', [A::class, 'userUpdate'])->defaults('kind', 'purchasing');
    Route::delete('users/{id}', [A::class, 'userDestroy'])->defaults('kind', 'purchasing');
    Route::get('settings/purchasing', [A::class, 'settingsShow'])->defaults('module', 'purchasing');
    Route::put('settings/purchasing', [A::class, 'settingsPut'])->defaults('module', 'purchasing');
});
Route::middleware(['auth:sanctum', 'module:ordering,admin'])->prefix('stock')->group(function () {
    Route::get('ordering-users', [A::class, 'userIndex'])->defaults('kind', 'ordering');
    Route::post('ordering-users', [A::class, 'userStore'])->defaults('kind', 'ordering');
    Route::post('ordering-users-import', [A::class, 'userImport']);
    Route::get('ordering-users/{id}', [A::class, 'userShow'])->defaults('kind', 'ordering');
    Route::patch('ordering-users/{id}', [A::class, 'userUpdate'])->defaults('kind', 'ordering');
    Route::delete('ordering-users/{id}', [A::class, 'userDestroy'])->defaults('kind', 'ordering');
    Route::get('settings/ordering', [A::class, 'settingsShow'])->defaults('module', 'ordering');
    Route::put('settings/ordering', [A::class, 'settingsPut'])->defaults('module', 'ordering');

    Route::get('training', [A::class, 'trainingSummary']);
    Route::post('training', [A::class, 'trainingStore']);
    Route::get('training/{target}', [A::class, 'trainingList']);
    Route::get('training/{target}/{name}', [A::class, 'trainingDownload'])->where('name', '.+');
});

// Break & Loss Panel (legacy 9 Oct 2026, its own key `breakloss`): inventory that
// breaks or goes missing. No DELETE: movements are cancelled, items deactivated.
Route::middleware(['auth:sanctum', 'module:breakloss'])->prefix('stock/breakloss')->group(function () {
    Route::get('/', [BL::class, 'index']);
    Route::post('items', [BL::class, 'storeItem']);
    Route::patch('items/{id}', [BL::class, 'updateItem']);
    Route::put('items/{id}/active', [BL::class, 'setActive']);
    Route::get('items/{id}/photo', [BL::class, 'itemPhoto']);
    Route::post('movements', [BL::class, 'storeMovement']);
    Route::patch('movements/{id}', [BL::class, 'updateMovement']);
    Route::post('movements/{id}/cancel', [BL::class, 'cancelMovement']);
    Route::get('movements/{id}/photo', [BL::class, 'movementPhoto']);
});
