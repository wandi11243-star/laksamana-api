<?php

require_once __DIR__.'/helpers.php';
require_once __DIR__.'/../Kompas/helpers.php';

use App\Modules\Dw\Services\DwService;
use App\Modules\Kompas\Services\KompasState;

/*
 * An active DW cashier lands in Finance's cashier list (employees.kasir), so
 * the daily cashier breakdown has a row for them without anyone typing it in.
 */

function kasirKompas(): array
{
    return kpBlob()['employees']['kasir'] ?? [];
}

function simpanDw(array $row): string
{
    return app(DwService::class)->savePekerja($row + ['hp' => '080000000041'], 'HR Uji')['id'];
}

it('adds an active DW cashier to the Finance cashier list once', function () {
    $sebelum = count(kasirKompas());
    $id = simpanDw(['nama' => 'Kasir Harian', 'divisi' => 'cashier', 'posisi' => 'Cashier']);

    $baru = collect(kasirKompas())->firstWhere('dwId', $id);
    expect($baru)->toMatchArray(['name' => 'Kasir Harian', 'target' => 0, 'dwId' => $id])
        ->and(count(kasirKompas()))->toBe($sebelum + 1);

    // saving again (or reactivating) never duplicates the row
    simpanDw(['id' => $id, 'nama' => 'Kasir Harian', 'divisi' => 'cashier', 'posisi' => 'Cashier', 'area' => 'Pekanbaru']);
    expect(collect(kasirKompas())->where('dwId', $id))->toHaveCount(1);
});

it('links a cashier Finance typed in by hand instead of adding a twin', function () {
    $state = kpBlob();
    $state['employees']['kasir'][] = ['id' => 'kmsmanual1', 'name' => 'Sulis Uji', 'target' => 0, 'officeUserId' => 'u-sulisuji'];
    app(KompasState::class)->saveAll($state, null);
    $sebelum = count(kasirKompas());

    $id = simpanDw(['nama' => 'sulis uji', 'divisi' => 'cashier', 'posisi' => 'Cashier']);

    expect(count(kasirKompas()))->toBe($sebelum)
        ->and(collect(kasirKompas())->firstWhere('id', 'kmsmanual1'))->toMatchArray(['dwId' => $id, 'officeUserId' => 'u-sulisuji']);
});

it('leaves the list alone for other posts and inactive workers', function () {
    $sebelum = kasirKompas();
    simpanDw(['nama' => 'Helper Dapur', 'divisi' => 'kitchen', 'posisi' => 'Kitchen Helper']);
    simpanDw(['nama' => 'Kasir Nonaktif', 'hp' => '080000000042', 'divisi' => 'cashier', 'posisi' => 'Cashier', 'status' => 'NONAKTIF']);

    expect(kasirKompas())->toBe($sebelum);
});

it('keeps a cashier row when the DW is switched off', function () {
    $id = simpanDw(['nama' => 'Kasir Lama', 'divisi' => 'cashier', 'posisi' => 'Waiter/Waitress,Cashier']);
    simpanDw(['id' => $id, 'nama' => 'Kasir Lama', 'divisi' => 'cashier', 'posisi' => 'Cashier', 'status' => 'NONAKTIF']);

    expect(collect(kasirKompas())->where('dwId', $id))->toHaveCount(1);
});
