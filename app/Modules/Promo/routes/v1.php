<?php

use App\Modules\Promo\Http\V1\PromoController as C;
use Illuminate\Support\Facades\Route;

/* Database Klien shows what a client redeemed: open to Marketing as well. */
Route::middleware(['auth:sanctum', 'module:promo|marketing'])->get('promo/riwayat-klien', [C::class, 'riwayatKlien']);

/*
 * The module gate says who may open it; the role kept by the module
 * (PromoAccess) says what each person may do inside.
 */
Route::middleware(['auth:sanctum', 'module:promo'])->prefix('promo')->group(function () {
    Route::get('state', [C::class, 'state']);
    Route::get('pemakaian', [C::class, 'pemakaian']);
    Route::get('tamu', [C::class, 'tamu']);
    Route::get('klien', [C::class, 'klien']);
    Route::get('akun', [C::class, 'akun']);

    Route::post('program', [C::class, 'store']);
    Route::get('program/{id}', [C::class, 'show']);
    Route::put('program/{id}', [C::class, 'update']);
    Route::delete('program/{id}', [C::class, 'destroy']);
    Route::post('program/{id}/status', [C::class, 'status']);
    Route::post('program/{id}/setuju', [C::class, 'setuju']);
    Route::post('program/{id}/kembalikan', [C::class, 'kembalikan']);
    Route::post('program/{id}/baca', [C::class, 'baca']);
    Route::patch('program/{id}/imbalan/{imbalan}', [C::class, 'imbalan']);
    Route::post('program/{id}/voucher/bagikan', [C::class, 'bagikan']);
    Route::patch('voucher/{id}', [C::class, 'voucher']);

    Route::post('cek', [C::class, 'cek']);
    Route::post('pemakaian', [C::class, 'pakai']);
    Route::post('pemakaian/{id}/batal', [C::class, 'batal']);

    Route::put('pengaturan', [C::class, 'pengaturan']);
    Route::put('anggota/{key}', [C::class, 'anggota']);
    Route::delete('anggota/{key}', [C::class, 'hapusAnggota']);
    Route::post('mitra', [C::class, 'mitraBaru']);
    Route::put('mitra/{id}', [C::class, 'mitraUbah']);
    Route::post('hari', [C::class, 'hari']);
});
