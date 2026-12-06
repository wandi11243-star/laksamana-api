<?php

use App\Modules\Stock\Services\StockNotif;

/*
 * StockNotif::headUntuk — who gets the "Order menunggu ACC" push: the heads of
 * the order's division(s), never the requester. Pure function, no DB — runs in CI.
 */

$peta = [
    'u-head-kitchen' => ['Kitchen'],
    'u-head-bar' => ['bar'],
    'u-head-dua' => ['floor', 'kitchen'],
];

it('picks the heads of the held divisions, case-insensitively', function () use ($peta) {
    expect(StockNotif::headUntuk($peta, ['kitchen']))->toBe(['u-head-kitchen', 'u-head-dua'])
        ->and(StockNotif::headUntuk($peta, ['bar']))->toBe(['u-head-bar'])
        ->and(StockNotif::headUntuk($peta, ['Floor', 'bar']))->toBe(['u-head-bar', 'u-head-dua']);
});

it('leaves the requester out and finds nobody for a division without a head', function () use ($peta) {
    expect(StockNotif::headUntuk($peta, ['kitchen'], 'u-head-dua'))->toBe(['u-head-kitchen'])
        ->and(StockNotif::headUntuk($peta, ['gudang']))->toBe([])
        ->and(StockNotif::headUntuk([], ['kitchen']))->toBe([]);
});
