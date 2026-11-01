<?php

use App\Modules\Automation\Maps\VenueLayouts;
use App\Modules\Automation\Maps\VenueMaster;

/* VenueMaster: the public denah must follow the Office Editor Denah
 * (master.layouts / layoutOverrides / layoutTanggal), with the built-in
 * VenueLayouts as fallback. Pure resolution — no DB needed. */

function masterTables(string ...$ids): array
{
    return array_map(fn ($id) => ['id' => $id, 'x' => 0, 'y' => 0, 'w' => 10, 'h' => 10, 'cap' => '4', 'zone' => 'green'], $ids);
}

it('venue master: falls back to built-in plans when master is empty', function () {
    // 2026-10-31 is a Saturday -> weekend plans.
    $plans = VenueMaster::resolve([], '2026-10-31', VenueLayouts::all());

    $ids1 = array_column($plans['lt1']['tables'], 'id');
    $ids2 = array_column($plans['lt2']['tables'], 'id');

    expect($ids1)->toContain('U1')
        ->and($ids2)->not->toBeEmpty();
});

it('venue master: custom layouts edit in master overrides built-in tables', function () {
    // Editor Denah removed table 16: the custom weekend layout no longer has it.
    $master = [
        'layouts' => [
            'weekend' => ['name' => 'Weekend edit', 'fixed' => [], 'tables' => masterTables('U1', 'U2')],
        ],
    ];

    $plans = VenueMaster::resolve($master, '2026-10-31', VenueLayouts::all());
    $ids = array_column($plans['lt1']['tables'], 'id');

    expect($ids)->toBe(['U1', 'U2']);
});

it('venue master: per-date override wins over the weekday default', function () {
    // A Wednesday event uses the weekend map for one night only.
    $master = [
        'layoutOverrides' => ['2026-11-04' => 'weekend'],
    ];

    $plans = VenueMaster::resolve($master, '2026-11-04', VenueLayouts::all());
    $ids = array_column($plans['lt1']['tables'], 'id');

    expect($ids)->toContain('U1')
        ->and($ids)->not->toContain('35'); // 35 is weekday-only
});

it('venue master: full per-date map wins over everything', function () {
    $master = [
        'layoutOverrides' => ['2026-11-04' => 'weekend'],
        'layoutTanggal' => [
            'tgl:2026-11-04:1' => ['name' => 'Event malam', 'fixed' => [], 'tables' => masterTables('VIP 1')],
        ],
    ];

    $plans = VenueMaster::resolve($master, '2026-11-04', VenueLayouts::all());

    expect(array_column($plans['lt1']['tables'], 'id'))->toBe(['VIP 1']);
});

it('venue master: garbage entries fall back instead of rendering empty', function () {
    $master = [
        'layouts' => [],
        'layoutOverrides' => [],
        'layoutTanggal' => ['tgl:2026-10-31:1' => 'bukan-array'],
    ];

    $plans = VenueMaster::resolve($master, '2026-10-31', VenueLayouts::all());

    expect($plans['lt1']['tables'])->not->toBeEmpty()
        ->and($plans['lt2']['tables'])->not->toBeEmpty();
});
