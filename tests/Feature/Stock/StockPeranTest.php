<?php

use App\Modules\Stock\Services\StockPeran;
use App\Modules\Stock\Services\StockSupport;
use App\Support\Modules;

/*
 * GET /stock/me and the Ordering role guard. u-andry: ordering + purchasing (not admin).
 */

it('answers the caller\'s own roles and screen permissions', function () {
    $token = loginAs(officeUser('u-andry'));
    $r = test()->withToken($token)->getJson('/api/v1/stock/me')->assertOk();

    expect($r->json('data.ordering.role'))->toBeString()
        ->and($r->json('data.ordering.perms'))->toHaveKeys(['order', 'ck', 'gb', 'checkin'])
        ->and($r->json('data.purchasing.perms'))->toHaveKeys(['dashboard', 'jemput', 'ck', 'overview', 'database']);
});

it('maps a Check-in Saja crew row to its narrower Ordering screens', function () {
    $u = officeUser('u-andry');
    Modules::db('stock')->statement(StockSupport::q('DELETE FROM {ordering_users} WHERE {id} = ?'), [$u['id']]);
    Modules::db('stock')->insert(StockSupport::q('INSERT INTO {ordering_users} ({id},`nama`,`pin`,`role`,`keterangan`,`data`) VALUES (?,?,?,?,?,?)'),
        [$u['id'], $u['name'], '', 'checkin', 'Kitchen', '{}']);

    $orderingOnly = ['id' => $u['id'], 'name' => $u['name'], 'modules' => ['ordering'], 'adminModules' => []];
    $p = app(StockPeran::class);
    $perms = $p->untuk($orderingOnly)['ordering'];
    expect($perms['role'])->toBe('checkin')
        ->and($perms['perms']['order'])->toBe(0)
        ->and($perms['perms']['gb'])->toBe(1)
        ->and($perms['perms']['checkin'])->toBe(2)
        ->and($p->bolehUbahOrdering($orderingOnly, 'order'))->toBeFalse()
        ->and($p->bolehUbahOrdering(array_merge($orderingOnly, ['modules' => ['ordering', 'purchasing']]), 'order'))->toBeTrue()
        ->and($p->bolehUbahOrdering(['adminModules' => ['ordering']] + $orderingOnly, 'order'))->toBeTrue();
});

it('keeps a Purchasing view role read-only unless another Panel does the same write', function () {
    $u = officeUser('u-andry');
    Modules::db('stock')->statement(StockSupport::q('DELETE FROM {users} WHERE {id} = ?'), [$u['id']]);
    Modules::db('stock')->insert(StockSupport::q('INSERT INTO {users} ({id},`nama`,`pin`,`role`,`keterangan`,`data`) VALUES (?,?,?,?,?,?)'),
        [$u['id'], $u['name'], '', 'view', '', '{}']);

    $view = ['id' => $u['id'], 'name' => $u['name'], 'modules' => ['purchasing'], 'adminModules' => []];
    $p = app(StockPeran::class);
    expect($p->untuk($view)['purchasing']['perms']['database'])->toBe(1)
        ->and($p->bolehUbahPurchasing($view, 'database'))->toBeFalse()
        ->and($p->bolehUbahPurchasing($view, 'dashboard|jemput'))->toBeFalse()
        ->and($p->bolehUbahPurchasing(array_merge($view, ['modules' => ['purchasing', 'hpp']]), 'database', ['hpp']))->toBeTrue()
        ->and($p->bolehUbahPurchasing(['adminModules' => ['purchasing']] + $view, 'database'))->toBeTrue();
});
