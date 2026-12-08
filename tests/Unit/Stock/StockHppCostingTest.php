<?php

use App\Modules\Stock\Services\StockHppCosting;

it('costs a menu through a base recipe, with Purchasing unit sizes and the spare buffer', function () {
    $bahan = [
        ['nama' => 'Gula', 'satuan' => 'Kg', 'qty_beli' => 1, 'harga_beli' => 20000, 'produk' => '', 'sisi_harga' => ''],
        ['nama' => 'Susu', 'satuan' => 'Liter', 'qty_beli' => 1, 'harga_beli' => 18000, 'produk' => '', 'sisi_harga' => ''],
    ];
    $resep = [
        ['id' => 'b1', 'nama' => 'Sirup', 'jenis' => 'drink', 'tipe' => 'base', 'seksi' => '', 'yield_qty' => 1000, 'yield_unit' => 'ML', 'harga_baru' => 0, 'modal_manual' => 0,
            'bahan' => [['nama' => 'Gula', 'qty' => 500, 'satuan' => 'Gram']]],
        ['id' => 'd1', 'nama' => 'Es Susu', 'jenis' => 'drink', 'tipe' => 'dish', 'seksi' => 'PRASMANAN - DRINK', 'yield_qty' => 1, 'yield_unit' => 'Gelas', 'harga_baru' => 10000, 'modal_manual' => 0,
            'bahan' => [['nama' => 'Sirup', 'qty' => 100, 'satuan' => 'ML', 'ref' => 'resep'], ['nama' => 'Susu', 'qty' => 1, 'satuan' => 'Kotak'], ['catatan' => 'aduk']]],
    ];
    // Products arrive as the stdClass map StockCatalog::products() returns, cast to an array.
    $produk = (array) (object) ['Susu' => (object) ['satuanDasar' => 'ML', 'isi' => (object) ['Kotak' => 200]]];
    $c = new StockHppCosting($bahan, $resep, $produk);

    // Sirup: 0.5 Kg x 20 000 = 10 000 per 1000 ML. Es Susu: 100 ML -> 1 000; 1 Kotak = 200 ML = 0.2 L -> 3 600.
    expect($c->modalResep($resep[1])['total'])->toEqualWithDelta(4600, 0.0001)
        ->and($c->modalMenu($resep[1], 0.05))->toEqualWithDelta(4830, 0.0001)
        ->and(StockHppCosting::cogs(4830, $resep[1]))->toEqualWithDelta(0.483, 0.0001)
        ->and(StockHppCosting::nBahan($resep[1]))->toBe(2)
        ->and(StockHppCosting::kategori($resep[1]))->toBe('pras')
        ->and($c->modalMenu($resep[0], 0.05))->toEqualWithDelta(10000, 0.0001);
});
