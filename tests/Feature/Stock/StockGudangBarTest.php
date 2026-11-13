<?php

use App\Modules\Stock\Services\StockCk;

/*
 * Gudang Bar: the second warehouse on the Central Kitchen ledger (`gudang` column of ck_stock).
 * u-andry: ordering + purchasing (not admin), so it can write products, movements, deliveries and batches.
 * Skipped on a database whose ck_stock has no `gudang` column (the old backend adds it at runtime).
 */

beforeEach(function () {
    StockCk::lupakanKolomGudang();
    if (! StockCk::adaKolomGudang()) {
        $this->markTestSkipped('ck_stock has no gudang column on this database');
    }
});

it('keeps sumber bar on a product and forces it diOutlet', function () {
    $token = loginAs(officeUser('u-andry'));
    test()->withToken($token)->postJson('/api/v1/stock/products',
        ['nama' => 'GB Tes Sirup', 'sumber' => 'bar', 'packSatuan' => 'Botol', 'satuan' => ['Dus']])->assertCreated();

    $p = test()->withToken($token)->getJson('/api/v1/stock/products/GB Tes Sirup')->assertOk();
    expect($p->json('data.sumber'))->toBe('bar')
        ->and($p->json('data.diOutlet'))->toBeTrue()
        ->and($p->json('data.satuan'))->toContain('Botol');
});

it('keeps the two warehouses apart: balance, movements and the cross-warehouse guard', function () {
    $token = loginAs(officeUser('u-andry'));
    test()->withToken($token)->postJson('/api/v1/stock/products',
        ['nama' => 'GB Tes Gin', 'sumber' => 'bar', 'packSatuan' => 'Botol'])->assertCreated();

    // a bar good is not a Central Kitchen good
    test()->withToken($token)->postJson('/api/v1/stock/ck/movements',
        ['item' => 'GB Tes Gin', 'arah' => 'masuk', 'qtyInput' => 2, 'sebab' => 'terima'])
        ->assertStatus(422)->assertJsonPath('error.message', 'barang bukan barang Central Kitchen: GB Tes Gin');

    $m = test()->withToken($token)->postJson('/api/v1/stock/ck/movements',
        ['item' => 'GB Tes Gin', 'arah' => 'masuk', 'qtyInput' => 6, 'sebab' => 'terima', 'gudang' => 'bar'])
        ->assertCreated();
    $m->assertJsonPath('data.gudang', 'bar')->assertJsonPath('data.sebab', 'terima');

    $bar = collect(test()->withToken($token)->getJson('/api/v1/stock/ck/balance?gudang=bar')->assertOk()->json('data'));
    expect($bar->firstWhere('item', 'GB Tes Gin')['saldo'])->toEqual(6);
    $ck = collect(test()->withToken($token)->getJson('/api/v1/stock/ck/balance')->assertOk()->json('data'));
    expect($ck->firstWhere('item', 'GB Tes Gin'))->toBeNull();

    $ids = collect(test()->withToken($token)->getJson('/api/v1/stock/ck/movements')->assertOk()->json('data'))->pluck('id');
    expect($ids)->not->toContain($m->json('data.id'));

    // the row cannot be moved into Central Kitchen by an edit
    test()->withToken($token)->withHeader('If-Match', $m->json('meta.version'))
        ->patchJson('/api/v1/stock/ck/movements/'.$m->json('data.id'), ['gudang' => 'ck'])
        ->assertStatus(422)->assertJsonPath('error.message', 'mutasi ini milik Gudang Bar');
});

it('takes a Gudang Bar request at once: Datang + Arsip and the stock drops, without check-in', function () {
    $token = loginAs(officeUser('u-andry'));
    test()->withToken($token)->postJson('/api/v1/stock/products',
        ['nama' => 'GB Tes Rum', 'sumber' => 'bar', 'packSatuan' => 'Botol'])->assertCreated();
    test()->withToken($token)->postJson('/api/v1/stock/ck/deliveries',
        ['item' => 'GB Tes Rum', 'qtyInput' => 10, 'unitInput' => 'Botol', 'gudang' => 'bar', 'batchId' => 'KRM-tes-1'])
        ->assertCreated()->assertJsonPath('data.batchId', 'KRM-tes-1');

    $b = test()->withToken($token)->postJson('/api/v1/stock/orders/batches', [
        'batchName' => 'Gudang Bar', 'tim' => 'Bar',
        'orders' => [['item' => 'GB Tes Rum', 'qty' => 3, 'unit' => 'Botol', 'note' => '', 'tglDatang' => '2031-04-01']],
    ])->assertCreated();
    $b->assertJsonPath('data.langsung.diterima', 1);

    $o = test()->withToken($token)->getJson('/api/v1/stock/orders?batchId='.$b->json('data.batchId'))->assertOk();
    expect($o->json('data.0.kedatangan'))->toBe('Datang')->and($o->json('data.0.status'))->toBe('Arsip');

    $bar = collect(test()->withToken($token)->getJson('/api/v1/stock/ck/balance?gudang=bar')->json('data'));
    expect($bar->firstWhere('item', 'GB Tes Rum')['saldo'])->toEqual(7);

    $keluar = collect(test()->withToken($token)->getJson('/api/v1/stock/ck/movements?gudang=bar')->json('data'))
        ->firstWhere('ref', $o->json('data.0.nomorOrder'));
    expect($keluar['arah'])->toBe('keluar')->and($keluar['batchId'])->toBe($b->json('data.batchId'));
});
