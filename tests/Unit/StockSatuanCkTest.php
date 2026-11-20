<?php

use App\Modules\Stock\Services\StockCk;

/*
 * StockCk::qtyBelumDikonversi — a CK / Gudang Bar ledger row stored before its
 * product got a satuanDasar (Apple Juice Diamond: 7 Botol kept as 7, read as
 * 7 ML once "1 Botol = 946 ML" was set). Pure function, no DB — runs in CI.
 */

$apple = (object) ['satuanDasar' => 'ML', 'isi' => ['Botol' => 946], 'packIsi' => 0, 'packSatuan' => 'Botol'];

it('converts a row typed in a sized unit that was stored unconverted', function () use ($apple) {
    expect(StockCk::qtyBelumDikonversi(7, 7, 'Botol', 'Botol', $apple))->toBe(6622.0)
        // legacy row without qty_input / unit_input: the pack-unit snapshot names the unit
        ->and(StockCk::qtyBelumDikonversi(7, 0, '', 'Botol', $apple))->toBe(6622.0)
        // no snapshot either: today's packSatuan
        ->and(StockCk::qtyBelumDikonversi(2, 0, '', '', $apple))->toBe(1892.0);
});

it('leaves rows that are already right alone', function () use ($apple) {
    // written after the base was set: qty already in ML
    expect(StockCk::qtyBelumDikonversi(946, 1, 'Botol', 'Botol', $apple))->toBeNull()
        // typed in the base unit itself
        ->and(StockCk::qtyBelumDikonversi(500, 500, 'ML', 'Botol', $apple))->toBeNull()
        // Pack goes through packIsi, never touched here
        ->and(StockCk::qtyBelumDikonversi(3, 3, 'Pack', 'Botol', $apple))->toBeNull();
});

it('does nothing without a base unit or with a unit that cannot convert', function () use ($apple) {
    $tanpaDasar = (object) ['satuanDasar' => '', 'isi' => [], 'packIsi' => 0, 'packSatuan' => 'Botol'];
    expect(StockCk::qtyBelumDikonversi(7, 7, 'Botol', 'Botol', $tanpaDasar))->toBeNull()
        ->and(StockCk::qtyBelumDikonversi(7, 7, 'Dus', 'Dus', $apple))->toBeNull();
});

it('uses the weight family when the unit is Kg and the base Gram', function () {
    $kopi = (object) ['satuanDasar' => 'Gram', 'isi' => [], 'packIsi' => 0, 'packSatuan' => 'Kg'];
    expect(StockCk::qtyBelumDikonversi(6, 6, 'Kg', 'Kg', $kopi))->toBe(6000.0)
        ->and(StockCk::qtyBelumDikonversi(6000, 6, 'Kg', 'Kg', $kopi))->toBeNull();
});
