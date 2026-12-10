<?php

/*
 * CK deliveries: unit conversion on send, delivery edit + audit trail, satuanTampil.
 * u-andry: ordering + purchasing (not admin), so it can write products, movements and deliveries.
 */

function ckTestProduct(string $token, string $nama, array $fields): void
{
    test()->withToken($token)->postJson('/api/v1/stock/products', ['nama' => $nama] + $fields)->assertCreated();
}

it('converts Kg and isi-sized units on send, and refuses what it cannot convert', function () {
    $token = loginAs(officeUser('u-andry'));
    ckTestProduct($token, 'CK Tes Gram', ['sumber' => 'both', 'diOutlet' => true, 'packSatuan' => 'Gram',
        'satuanDasar' => 'Gram', 'isi' => ['Kg' => 1000]]);

    // 2 Kg of a Gram-based good stores 2000
    $c = test()->withToken($token)->postJson('/api/v1/stock/ck/deliveries',
        ['item' => 'CK Tes Gram', 'qtyInput' => 2, 'unitInput' => 'Kg', 'tanggal' => '2031-03-01'])
        ->assertCreated();
    $c->assertJsonPath('data.qty', 2000);

    // Liter cannot become Gram: refused, not stored wrong
    test()->withToken($token)->postJson('/api/v1/stock/ck/deliveries',
        ['item' => 'CK Tes Gram', 'qtyInput' => 1, 'unitInput' => 'Liter', 'tanggal' => '2031-03-01'])
        ->assertStatus(422)->assertJsonPath('error.message', 'satuan Liter tidak bisa dikonversi ke Gram untuk CK Tes Gram');

    // exposes what the client needs for the next conversion
    $p = test()->withToken($token)->getJson('/api/v1/stock/products/CK Tes Gram')->assertOk();
    expect($p->json('data.satuanDasar'))->toBe('Gram')->and($p->json('data.isi.Kg'))->toBe(1000);
});

it('converts both ways through satuanDasar and isi (Botol Chubby: 25 Botol = 0,5 Dus)', function () {
    $token = loginAs(officeUser('u-andry'));
    ckTestProduct($token, 'CK Tes Chubby', ['sumber' => 'both', 'diOutlet' => true, 'packSatuan' => 'Dus',
        'satuanDasar' => 'Dus', 'isi' => ['Botol' => 0.02]]);

    $c = test()->withToken($token)->postJson('/api/v1/stock/ck/deliveries',
        ['item' => 'CK Tes Chubby', 'qtyInput' => 25, 'unitInput' => 'Botol', 'tanggal' => '2031-03-02'])
        ->assertCreated();
    $c->assertJsonPath('data.qty', 0.5);
});

it('edits a delivery with an audit trail, and never lets the item change', function () {
    $token = loginAs(officeUser('u-andry'));
    $nama = officeUser('u-andry')['name'];
    ckTestProduct($token, 'CK Tes Ubah', ['sumber' => 'both', 'diOutlet' => true, 'packSatuan' => 'Gram',
        'satuanDasar' => 'Gram', 'isi' => ['Kg' => 1000]]);

    $c = test()->withToken($token)->postJson('/api/v1/stock/ck/deliveries',
        ['item' => 'CK Tes Ubah', 'qtyInput' => 2, 'unitInput' => 'Kg', 'tanggal' => '2031-03-03'])
        ->assertCreated();
    $id = $c->json('data.id');
    expect($c->json('data.nUbah'))->toBe(0);

    // without a version there is no edit
    test()->withToken($token)->patchJson("/api/v1/stock/ck/deliveries/$id", ['qtyInput' => 3])->assertStatus(428);

    // 3 Kg recomputes the stock to 3000 and records who changed it
    $p = test()->withToken($token)->withHeader('If-Match', $c->json('meta.version'))
        ->patchJson("/api/v1/stock/ck/deliveries/$id", ['qtyInput' => 3, 'unitInput' => 'Kg'])
        ->assertOk();
    $p->assertJsonPath('data.qty', 3000)
        ->assertJsonPath('data.diubahOleh', $nama)
        ->assertJsonPath('data.nUbah', 1);

    // the item is fixed: a wrong item goes through penyesuaian, not here
    test()->flushHeaders();
    test()->withToken($token)->withHeader('If-Match', $p->json('meta.version'))
        ->patchJson("/api/v1/stock/ck/deliveries/$id", ['item' => 'CK Tes Gram'])
        ->assertStatus(422)->assertJsonPath('error.message',
            'barang kiriman tidak bisa diganti — salah barang dicatat lewat penyesuaian');

    // a manual movement is not a delivery
    $m = test()->withToken($token)->postJson('/api/v1/stock/ck/movements',
        ['item' => 'CK Tes Ubah', 'arah' => 'masuk', 'qtyInput' => 1, 'unitInput' => 'Gram'])
        ->assertCreated();
    test()->flushHeaders();
    test()->withToken($token)->withHeader('If-Match', $m->json('meta.version'))
        ->patchJson('/api/v1/stock/ck/deliveries/'.$m->json('data.id'), ['qtyInput' => 2])
        ->assertStatus(422)->assertJsonPath('error.message', 'hanya kiriman outlet dan pengambilan gudang yang bisa diubah di sini');

    // a stale version still conflicts
    test()->flushHeaders();
    test()->withToken($token)->withHeader('If-Match', $c->json('meta.version'))
        ->patchJson("/api/v1/stock/ck/deliveries/$id", ['qtyInput' => 4])
        ->assertStatus(409)->assertJsonPath('error.code', 'version_conflict');
});

it('still saves an identical retype after the master units went stale', function () {
    $token = loginAs(officeUser('u-andry'));
    ckTestProduct($token, 'CK Tes Basi', ['sumber' => 'both', 'diOutlet' => true, 'packSatuan' => 'Gram',
        'satuanDasar' => 'Gram', 'isi' => ['Kg' => 1000]]);

    $c = test()->withToken($token)->postJson('/api/v1/stock/ck/deliveries',
        ['item' => 'CK Tes Basi', 'qtyInput' => 2, 'unitInput' => 'Kg', 'tanggal' => '2031-03-04'])
        ->assertCreated();
    $c->assertJsonPath('data.qty', 2000);

    // the master changes after the delivery: 1 Kg is now 100 Gram
    $g = test()->withToken($token)->getJson('/api/v1/stock/products/CK Tes Basi')->assertOk();
    test()->withToken($token)->withHeader('If-Match', $g->json('meta.version'))
        ->patchJson('/api/v1/stock/products/CK Tes Basi', ['isi' => ['Kg' => 100]])->assertOk();

    // typing back the identical numbers is saved, not refused as "no change"
    $p = test()->withToken($token)->withHeader('If-Match', $c->json('meta.version'))
        ->patchJson('/api/v1/stock/ck/deliveries/'.$c->json('data.id'), ['qtyInput' => 2, 'unitInput' => 'Kg'])
        ->assertOk();
    $p->assertJsonPath('data.qty', 200)->assertJsonPath('data.nUbah', 1);
});

it('saves satuanTampil on CK goods, preserves it when unsent, and clears it off CK', function () {
    $token = loginAs(officeUser('u-andry'));

    test()->withToken($token)->postJson('/api/v1/stock/products',
        ['nama' => 'CK Tes Tampil', 'sumber' => 'ck', 'satuanTampil' => 'Dus'])->assertCreated();
    test()->withToken($token)->getJson('/api/v1/stock/products/CK Tes Tampil')->assertOk()
        ->assertJsonPath('data.satuanTampil', 'Dus');
    // exposed on the CK product too
    expect(collect(test()->withToken($token)->getJson('/api/v1/stock/ck/balance')->assertOk()->json('data'))
        ->firstWhere('item', 'CK Tes Tampil')['satuanTampil'])->toBe('Dus');

    // a PATCH that does not send it keeps it
    $g = test()->withToken($token)->getJson('/api/v1/stock/products/CK Tes Tampil')->assertOk();
    test()->withToken($token)->withHeader('If-Match', $g->json('meta.version'))
        ->patchJson('/api/v1/stock/products/CK Tes Tampil', ['kategori' => 'KERING'])->assertOk()
        ->assertJsonPath('data.satuanTampil', 'Dus');
    test()->flushHeaders();

    // off CK it stores ''
    test()->withToken($token)->postJson('/api/v1/stock/products',
        ['nama' => 'V Tes Tampil', 'satuanTampil' => 'Dus'])->assertCreated();
    test()->withToken($token)->getJson('/api/v1/stock/products/V Tes Tampil')->assertOk()
        ->assertJsonPath('data.satuanTampil', '');
});
