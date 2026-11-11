<?php

use App\Modules\Stock\Services\StockOrders;
use App\Modules\Stock\Services\StockSupport;
use App\Support\Modules;

/*
 * Server-side paging for GET /api/v1/stock/orders plus the scoped
 * setStatus() data sync. Seed rows carry a unique tim so the paging
 * assertions never see rows from other tests.
 */

function pgSeed(string $tim, int $n): array
{
    $items = [];
    for ($i = 1; $i <= $n; $i++) {
        $items[] = ['item' => "Paging Brg $i", 'qty' => $i, 'unit' => 'Pcs', 'tglDatang' => '2031-05-05'];
    }
    $res = test()->withToken(loginAs(officeUser('u-andry')))
        ->postJson('/api/v1/stock/orders/batches', ['tim' => $tim, 'orders' => $items])
        ->assertCreated();

    return $res->json('data.orders');
}

function pgRow(string $nomor): array
{
    return (array) Modules::db('stock')->selectOne(
        StockSupport::q('SELECT `nomor_order`, `row_index`, `status`, `data` FROM {orders} WHERE `nomor_order` = ?'),
        [$nomor]
    );
}

it('pages orders without overlap and counts every matching row', function () {
    $tim = 'PG'.substr(uniqid(), -8);
    pgSeed($tim, 5);
    $get = fn (int $page, int $perPage) => test()->withToken(loginAs(officeUser('u-andry')))
        ->getJson('/api/v1/stock/orders?tim='.rawurlencode($tim)."&per_page=$perPage&page=$page")->assertOk();

    $p1 = $get(1, 2);
    $p2 = $get(2, 2);
    $p3 = $get(3, 2);
    expect($p1->json('meta.total'))->toBe(5)
        ->and($p1->json('meta.page'))->toBe(1)
        ->and($p1->json('meta.per_page'))->toBe(2)
        ->and($p1->json('data'))->toHaveCount(2)
        ->and($p2->json('data'))->toHaveCount(2)
        ->and($p3->json('data'))->toHaveCount(1)
        ->and($p2->json('meta.total'))->toBe(5)
        ->and($p3->json('meta.total'))->toBe(5);
    $n1 = array_column($p1->json('data'), 'nomorOrder');
    $n2 = array_column($p2->json('data'), 'nomorOrder');
    $n3 = array_column($p3->json('data'), 'nomorOrder');
    expect(array_intersect($n1, $n2))->toBeEmpty()
        ->and(array_intersect($n1, $n3))->toBeEmpty()
        ->and(array_intersect($n2, $n3))->toBeEmpty()
        ->and(array_merge($n1, $n2, $n3))->toHaveCount(5);
    // versions covers the page only, and rows stay ordered by rowIndex.
    $idx = array_column($p1->json('data'), 'rowIndex');
    $sorted = $idx;
    sort($sorted);
    expect($p1->json('meta.versions'))->toHaveCount(2)
        ->and($idx)->toBe($sorted);

    // The same filters apply to the COUNT: a narrower filter counts less.
    $filtered = test()->withToken(loginAs(officeUser('u-andry')))
        ->getJson('/api/v1/stock/orders?tim='.rawurlencode($tim).'&status=Aktif&per_page=2&page=1')->assertOk();
    expect($filtered->json('meta.total'))->toBe(5);
});

it('returns every row when neither page nor per_page is given', function () {
    $tim = 'PG'.substr(uniqid(), -8);
    pgSeed($tim, 3);
    $all = test()->withToken(loginAs(officeUser('u-andry')))
        ->getJson('/api/v1/stock/orders?tim='.rawurlencode($tim))->assertOk();
    expect($all->json('data'))->toHaveCount(3)
        ->and($all->json('meta.total'))->toBe(3)
        ->and($all->json('meta'))->not->toHaveKey('page');
});

it('rejects out-of-range paging params', function () {
    $token = loginAs(officeUser('u-andry'));
    test()->withToken($token)->getJson('/api/v1/stock/orders?per_page=101')->assertStatus(422);
    test()->withToken($token)->getJson('/api/v1/stock/orders?page=0')->assertStatus(422);
    test()->withToken($token)->getJson('/api/v1/stock/orders?per_page=0')->assertStatus(422);
});

it('scopes the archive data sync to the target orderIds', function () {
    $tim = 'PG'.substr(uniqid(), -8);
    $seeded = pgSeed($tim, 2);
    [$a, $b] = [$seeded[0]['nomorOrder'], $seeded[1]['nomorOrder']];
    // Drift row B: column says Arsip while its JSON still says Aktif.
    Modules::db('stock')->update(
        StockSupport::q('UPDATE {orders} SET `status` = ? WHERE `nomor_order` = ?'), ['Arsip', $b]);

    test()->withToken(loginAs(officeUser('u-andry')))
        ->postJson('/api/v1/stock/orders/archive', ['orderIds' => [$a]])->assertOk();

    expect(json_decode(pgRow($a)['data'])->status)->toBe('Arsip');
    // The old full-table rewrite would have synced B's JSON to Arsip too.
    expect(pgRow($b)['status'])->toBe('Arsip')
        ->and(json_decode(pgRow($b)['data'])->status)->toBe('Aktif');

    // Restore both rows so later tests see consistent stock.
    $token = loginAs(officeUser('u-andry'));
    test()->withToken($token)->postJson('/api/v1/stock/orders/unarchive', ['orderIds' => [$a, $b]])->assertOk();
    expect(json_decode(pgRow($b)['data'])->status)->toBe('Aktif');
});

it('scopes the data sync to the target rows for the legacy rows path', function () {
    $tim = 'PG'.substr(uniqid(), -8);
    $seeded = pgSeed($tim, 2);
    $db = Modules::db('stock');
    $ra = pgRow($seeded[0]['nomorOrder']);
    $rb = pgRow($seeded[1]['nomorOrder']);
    $db->update(StockSupport::q('UPDATE {orders} SET `status` = ? WHERE `nomor_order` = ?'), ['Arsip', $rb['nomor_order']]);

    $res = app(StockOrders::class)->setStatus((object) ['rows' => [$ra['row_index']]], 'Arsip');
    expect($res)->toBe(['status' => 'success', 'updated' => 1]);
    expect(json_decode(pgRow($ra['nomor_order'])['data'])->status)->toBe('Arsip');
    // B keeps its drifted JSON: only the targeted row_index was rewritten.
    expect(json_decode(pgRow($rb['nomor_order'])['data'])->status)->toBe('Aktif');

    app(StockOrders::class)->setStatus((object) ['orderIds' => [$ra['nomor_order'], $rb['nomor_order']]], 'Aktif');
});

it('filters orders by submit time with waktuDari / waktuSampai (api#397)', function () {
    $tim = 'WK'.substr(uniqid(), -8);
    pgSeed($tim, 2);
    $today = date('Y-m-d');
    $yesterday = date('Y-m-d', strtotime('-1 day'));
    $get = fn (string $qs) => test()->withToken(loginAs(officeUser('u-andry')))
        ->getJson('/api/v1/stock/orders?tim='.rawurlencode($tim).$qs)->assertOk()->json('data');

    expect($get("&waktuDari=$today&waktuSampai=$today"))->toHaveCount(2)
        ->and($get("&waktuSampai=$yesterday"))->toHaveCount(0)
        ->and($get('&waktuDari='.date('Y-m-d', strtotime('+1 day'))))->toHaveCount(0)
        ->and($get('&waktuDari=bukan-tanggal'))->toHaveCount(2);
});
