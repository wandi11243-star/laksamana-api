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

it('keeps one batch per event: updates untouched lines, never handled ones, refuses other names', function () {
    $s = app(StockPesanEvent::class);
    $bolu = pePrasmanan('Tes Bolu Vendor');
    $sus = pePrasmanan('Tes Kue Sus Vendor');
    app(StockHpp::class)->setDibeli($bolu, true);
    app(StockHpp::class)->setDibeli($sus, true);

    expect(fn () => $s->kirim('ev-tes', 'Tes Event', '2026-12-30', [['item' => 'Gula', 'qty' => 1]], 'Tes'))
        ->toThrow(RuntimeException::class);

    $r = $s->kirim('ev-tes', 'Tes Event', '2026-12-30', [
        ['item' => 'tes bolu vendor', 'qty' => 50, 'note' => 'Welcome'],
        ['item' => 'Tes Bolu Vendor', 'qty' => 20, 'note' => 'Sore'],
        ['item' => 'Tes Kue Sus Vendor', 'qty' => 10],
    ], 'Tes');
    expect($r['batchId'])->toBe('EVT-ev-tes')->and($r['dibuat'])->toBe(2)
        ->and(collect($r['baris'])->firstWhere('item', 'Tes Bolu Vendor')['qty'])->toEqual(70.0)
        ->and(collect($r['baris'])->firstWhere('item', 'Tes Bolu Vendor')['tim'])->toBe('Kitchen');

    // Purchasing handles the Kue Sus line; Marketing then changes both and drops the Bolu.
    $sus1 = collect($r['baris'])->firstWhere('item', 'Tes Kue Sus Vendor');
    Modules::db('stock')->update(StockSupport::q("UPDATE {orders} SET `kedatangan` = 'Datang' WHERE `nomor_order` = ?"), [$sus1['nomorOrder']]);
    $r2 = $s->kirim('ev-tes', 'Tes Event', '2026-12-31', [['item' => 'Tes Kue Sus Vendor', 'qty' => 99]], 'Tes');
    expect($r2['dihapus'])->toBe(1)->and($r2['terkunci'])->toBe(['Tes Kue Sus Vendor'])
        ->and($r2['baris'])->toHaveCount(1)->and($r2['baris'][0]['qty'])->toEqual(10.0);

    // never offered as a joinable batch, and cannot be joined
    expect(collect(app(StockOrders::class)->batches())->pluck('batchId'))->not->toContain('EVT-ev-tes')
        ->and(app(StockOrders::class)->batchOrder([(object) ['item' => 'Gula', 'qty' => 1]], (object) ['batchId' => 'EVT-ev-tes'])['status'])->toBe('error');
});
