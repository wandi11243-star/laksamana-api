<?php

use App\Modules\Kompas\Http\V1\CashierAksesController as CA;
use App\Modules\Kompas\Http\V1\InvestorAnalyticsController as IA;
use App\Modules\Kompas\Http\V1\KompasController as C;
use App\Modules\Kompas\Http\V1\PosKasirController as P;
use App\Modules\Kompas\Http\V1\VoidBriController as V;
use Illuminate\Support\Facades\Route;

// Module checks are per endpoint (several modules read kompas): see KompasController.
Route::middleware('auth:sanctum')->prefix('kompas')->group(function () {
    Route::get('state', [C::class, 'state']);
    Route::put('state', [C::class, 'putState']);
    Route::put('targets', [C::class, 'putTargets']);
    // granular parts of the blob (Cashier / Omset screens): each with its own version
    foreach (['sections' => 'section', 'reports' => 'report', 'days' => 'day'] as $path => $kind) {
        Route::get("$path/{key}", [C::class, 'part'])->defaults('kind', $kind);
        Route::put("$path/{key}", [C::class, 'putPart'])->defaults('kind', $kind);
    }
    Route::put('rekap', [C::class, 'putRekap']);
    Route::get('daily', [C::class, 'daily']);
    Route::get('laporan-pdf', [C::class, 'laporanPdf']);
    Route::get('omset-pic', [C::class, 'omsetPic']);
    Route::get('performa/{divisi}', [C::class, 'performa'])->whereIn('divisi', ['marketing', 'event']);

    // Catatan Void & QRIS BRI matching (module cashier or finance, checked in the controller)
    Route::get('voids', [V::class, 'voids']);
    Route::post('voids', [V::class, 'createVoid']);
    Route::get('voids/settings', [V::class, 'voidSetting']);
    Route::put('voids/settings', [V::class, 'putVoidSetting']);
    Route::put('voids/{id}', [V::class, 'updateVoid']);
    Route::post('voids/{id}/cancel', [V::class, 'cancelVoid']);
    Route::get('bri', [V::class, 'bri']);
    Route::post('bri', [V::class, 'addManual']);
    Route::post('bri/upload', [V::class, 'upload']);
    Route::post('bri/match', [V::class, 'match']);
    Route::post('bri/ignored', [V::class, 'ignoreDp']);
    Route::delete('bri/ignored/{dpId}', [V::class, 'unignoreDp']);
    Route::post('bri/{id}/cancel', [V::class, 'cancelMutation']);

    // Cashier › Kelola Akses: screens closed per crew member (cashier holders read, its admin writes)
    Route::get('cashier/access', [CA::class, 'show']);
    Route::put('cashier/access', [CA::class, 'put']);

    // Investor Compass (module investor; report writes: its admin) and Analytics (module analytics)
    Route::get('investor/summary', [IA::class, 'summary']);
    Route::get('investor/agenda', [IA::class, 'agenda']);
    Route::get('investor/calendar', [IA::class, 'calendar']); // events incl. past + reservations per day
    Route::get('investor/agenda/{sumber}/{id}', [IA::class, 'eventDetail'])->whereIn('sumber', ['mkt', 'evt']); // page eventdetail
    Route::get('investor/files/{key}', [IA::class, 'eventFile'])->where('key', '[A-Za-z0-9._-]+'); // attachments of that detail
    Route::get('investor/entertainment', [IA::class, 'entertainment']); // page hiburan: MC / DJ / Band roster
    Route::get('investor/settings', [IA::class, 'investorSettings']);
    Route::put('investor/settings', [IA::class, 'putInvestorSettings']); // investor admin
    Route::get('investor/management-fee', [IA::class, 'managementFee']); // fee recipients + admin
    Route::put('investor/management-fee/{kunci}/tampil', [IA::class, 'feeTampil']); // admin + management: shown to investors or not
    Route::get('investor/reports', [IA::class, 'reports']);
    Route::get('investor/reports/{bulan}/{jenis}', [IA::class, 'report'])->where('bulan', '\d{4}-\d{2}');
    Route::put('investor/reports/{bulan}/{jenis}', [IA::class, 'putReport']);
    Route::delete('investor/reports/{bulan}/{jenis}', [IA::class, 'deleteReport']);
    Route::get('analytics', [IA::class, 'analytics']);
    Route::put('analytics', [IA::class, 'putAnalytics']);
    Route::put('analytics/access', [IA::class, 'putAccess']);
    Route::get('esb/sales', [IA::class, 'esbSales']); // analytics, cashier or kompas
    Route::get('esb/profit-loss', [IA::class, 'esbProfitLoss']); // module analytics
    Route::get('esb/profit-loss/saved', [IA::class, 'esbProfitLossSaved']); // module analytics
    Route::post('esb/profit-loss/refresh', [IA::class, 'esbProfitLossRefresh']); // module analytics

    // POS cashier app — shared order storage across devices (module pos)
    Route::get('pos/orders', [P::class, 'orders']);
    Route::post('pos/orders', [P::class, 'saveOrder']);
    Route::post('pos/orders/{id}/void', [P::class, 'voidOrder']);
    Route::put('pos/setting', [P::class, 'putSetting']);
    Route::get('pos/backup', [P::class, 'backup']);
    Route::post('pos/restore', [P::class, 'restore']);
});
