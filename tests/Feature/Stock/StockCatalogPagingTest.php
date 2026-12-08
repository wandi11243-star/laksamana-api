<?php

/*
 * Opt-in paging for GET /api/v1/stock/products and /stock/vendors
 * (Database & Vendor). Seeds carry a unique prefix and are searched with
 * `q`, so other rows in the restored DB never enter the counts.
 */

function cpSeedProduk(string $pre, array $baris): void
{
    foreach ($baris as $b) {
        test()->withToken(loginAs(officeUser('u-andry')))
            ->postJson('/api/v1/stock/products', ['nama' => $pre.' '.$b['nama']] + $b)
            ->assertCreated();
    }
}

it('pages products with search, source filter, source counts and sort', function () {
    $pre = 'CP'.substr(uniqid(), -8);
    cpSeedProduk($pre, [
        ['nama' => 'C', 'sumber' => '', 'kategori' => 'B'],
        ['nama' => 'A', 'sumber' => 'ck', 'kategori' => 'C'],
        ['nama' => 'B', 'sumber' => '', 'kategori' => 'A'],
    ]);

    $p = test()->withToken(loginAs(officeUser('u-andry')))
        ->getJson('/api/v1/stock/products?q='.rawurlencode($pre).'&sumber=vendor&per_page=1&page=2&urut=kategori&arah=desc')
        ->assertOk();

    expect($p->json('meta.total'))->toBe(2)
        ->and($p->json('meta.page'))->toBe(2)
        ->and($p->json('meta.per_page'))->toBe(1)
        ->and($p->json('meta.per_sumber.vendor'))->toBe(2)
        ->and($p->json('meta.per_sumber.ck'))->toBe(1)
        ->and(array_column($p->json('data'), 'nama'))->toBe(["$pre B"])
        ->and($p->json('meta.versions'))->toHaveCount(1);
});

it('clamps a page past the end and keeps the unpaged list unchanged', function () {
    $pre = 'CP'.substr(uniqid(), -8);
    cpSeedProduk($pre, [['nama' => 'X', 'sumber' => '']]);

    $p = test()->withToken(loginAs(officeUser('u-andry')))
        ->getJson('/api/v1/stock/products?q='.rawurlencode($pre).'&page=9')
        ->assertOk();
    expect($p->json('meta.page'))->toBe(1)
        ->and($p->json('data'))->toHaveCount(1);

    $semua = test()->withToken(loginAs(officeUser('u-andry')))->getJson('/api/v1/stock/vendors')->assertOk();
    expect($semua->json('meta'))->not->toHaveKey('page');
});

it('counts the products of each vendor on a vendor page', function () {
    $pre = 'CV'.substr(uniqid(), -8);
    test()->withToken(loginAs(officeUser('u-andry')))
        ->postJson('/api/v1/stock/vendors', ['nama' => "$pre Vendor", 'whatsapp' => '6281200000000'])
        ->assertCreated();
    cpSeedProduk($pre, [['nama' => 'P1', 'utama' => "$pre Vendor"], ['nama' => 'P2', 'utama' => '', 'cadangan' => ["$pre Vendor"]]]);

    $v = test()->withToken(loginAs(officeUser('u-andry')))
        ->getJson('/api/v1/stock/vendors?q='.rawurlencode($pre).'&per_page=25')
        ->assertOk();
    expect($v->json('meta.total'))->toBe(1)
        ->and($v->json("meta.jumlah_bahan.$pre Vendor"))->toBe(2);
});

it('rejects an unknown source', function () {
    test()->withToken(loginAs(officeUser('u-andry')))
        ->getJson('/api/v1/stock/products?per_page=5&sumber=gudang')
        ->assertStatus(422);
});
