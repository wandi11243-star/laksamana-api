<?php

use App\Modules\Stock\Services\StockHpp;
use App\Modules\Stock\Services\StockOrders;
use App\Modules\Stock\Services\StockPesanEvent;
use App\Modules\Stock\Services\StockSupport;
use App\Support\Modules;

/* Dec 2026: Prasmanan menus bought from a vendor -> an event's one batch in Monitor Order. */

function pePrasmanan(string $nama, string $seksi = 'PRASMANAN - SNACK'): string
{
    return test()->call('POST', '/stock-api-mysql/hpp.php', [], [], [], ['CONTENT_TYPE' => 'text/plain;charset=utf-8'],
        json_encode(['action' => 'simpanResep', 'data' => ['nama' => $nama, 'seksi' => $seksi, 'yield_qty' => 1, 'yield_unit' => 'Pcs', 'bahan' => []]]))
        ->assertOk()->json('id');
}

it('marks only Prasmanan recipes as bought, for hpp holders', function () {
    $pras = pePrasmanan('Tes Bolu Vendor');
    $bukan = pePrasmanan('Tes Menu Biasa', 'MAIN');
    $t = loginAs(officeUser('u-jb'));
    $this->withToken($t)->putJson("/api/v1/stock/hpp/recipes/$pras/dibeli", ['dibeli' => true])
        ->assertOk()->assertJsonPath('data.dibeli', true);
    $this->withToken($t)->putJson("/api/v1/stock/hpp/recipes/$bukan/dibeli", ['dibeli' => true])->assertStatus(422);
    $this->withToken($t)->putJson("/api/v1/stock/hpp/recipes/$pras/dibeli", ['dibeli' => 'ya'])->assertStatus(422);
    $this->withToken($t)->getJson('/api/v1/stock/hpp/settings')->assertOk()->assertJsonPath('data.prasmananDibeli', [$pras]);
});

it('keeps a vendor per bought menu, drops it when the menu is cooked again', function () {
    $pras = pePrasmanan('Tes Nona Manis Vendor');
    $t = loginAs(officeUser('u-jb'));
    $this->withToken($t)->putJson("/api/v1/stock/hpp/recipes/$pras/dibeli", ['dibeli' => true, 'vendor' => ' Toko Kue A '])
        ->assertOk()->assertJsonPath('data.vendor', 'Toko Kue A');
    expect(collect(app(StockPesanEvent::class)->menuDibeli())->keyBy('id')[$pras]['vendor'])->toBe('Toko Kue A');
    // a switch without vendor keeps it; saving the number settings never touches it
    app(StockHpp::class)->setDibeli($pras, true);
    app(StockHpp::class)->saveSettings((object) ['buffer' => 0.1, StockHpp::VENDOR_DIBELI => []]);
    expect(app(StockHpp::class)->settings()[StockHpp::VENDOR_DIBELI])->toBe([$pras => 'Toko Kue A']);
    $this->withToken($t)->putJson("/api/v1/stock/hpp/recipes/$pras/dibeli", ['dibeli' => true, 'vendor' => 5])->assertStatus(422);
    $this->withToken($t)->putJson("/api/v1/stock/hpp/recipes/$pras/dibeli", ['dibeli' => false])
        ->assertOk()->assertJsonPath('data.vendor', '');
    expect((array) app(StockHpp::class)->settings()[StockHpp::VENDOR_DIBELI])->toBe([]);
});

it('keeps one batch per event: re-orders untouched lines, never handled ones, refuses other names', function () {
    $s = app(StockPesanEvent::class);
    $bolu = pePrasmanan('Tes Bolu Vendor');
    $sus = pePrasmanan('Tes Kue Sus Vendor');
    app(StockHpp::class)->setDibeli($bolu, true);
    app(StockHpp::class)->setDibeli($sus, true);

    expect(fn () => $s->pesan('ev-tes', 'Tes Event', '2026-12-30', [['item' => 'Gula', 'qty' => 1]], 'Tes'))
        ->toThrow(RuntimeException::class);

    $r = $s->pesan('ev-tes', 'Tes Event', '2026-12-30', [
        ['item' => 'tes bolu vendor', 'qty' => 50, 'vendor' => 'Toko A', 'konfirm' => true],
        ['item' => 'Tes Kue Sus Vendor', 'qty' => 10],
    ], 'Tes');
    $b = collect($r['baris'])->keyBy('item');
    expect($r['batchId'])->toBe('EVT-ev-tes')->and($r['dibuat'])->toBe(2)
        ->and($b['Tes Bolu Vendor']['vendor'])->toBe('Toko A')->and($b['Tes Bolu Vendor']['konfirmMkt'])->toBeTrue()
        ->and($b['Tes Bolu Vendor']['tim'])->toBe('Kitchen')->and($b['Tes Kue Sus Vendor']['konfirmMkt'])->toBeFalse()
        ->and($s->vendorTerakhir()['tes bolu vendor'])->toBe('Toko A');

    // Purchasing handles the Kue Sus line; ordering both again changes only the Bolu.
    Modules::db('stock')->update(StockSupport::q("UPDATE {orders} SET `kedatangan` = 'Datang' WHERE `nomor_order` = ?"), [$b['Tes Kue Sus Vendor']['nomorOrder']]);
    $r2 = $s->pesan('ev-tes', 'Tes Event', '2026-12-30', [
        ['item' => 'Tes Bolu Vendor', 'qty' => 70, 'vendor' => 'Toko B'],
        ['item' => 'Tes Kue Sus Vendor', 'qty' => 99],
    ], 'Tes');
    $b2 = collect($r2['baris'])->keyBy('item');
    expect($r2['diubah'])->toBe(1)->and($r2['dibuat'])->toBe(0)->and($r2['terkunci'])->toBe(['Tes Kue Sus Vendor'])
        ->and($b2['Tes Bolu Vendor']['qty'])->toEqual(70.0)->and($b2['Tes Bolu Vendor']['vendor'])->toBe('Toko B')
        ->and($b2['Tes Kue Sus Vendor']['qty'])->toEqual(10.0);

    // never offered as a joinable batch, and cannot be joined
    expect(collect(app(StockOrders::class)->batches())->pluck('batchId'))->not->toContain('EVT-ev-tes')
        ->and(app(StockOrders::class)->batchOrder([(object) ['item' => 'Gula', 'qty' => 1]], (object) ['batchId' => 'EVT-ev-tes'])['status'])->toBe('error');
});
