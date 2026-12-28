<?php

use App\Modules\Stock\Services\StockCatalog;
use App\Modules\Stock\Services\StockOrders;
use App\Modules\Stock\Services\StockOrderWa;
use App\Modules\Stock\Services\StockRecords;
use App\Support\Modules;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;

/* Dec 2026: Monitor Order › Order — one vendor's lines straight to its WhatsApp. */

beforeEach(function () {
    config(['services.gowa.url' => 'https://gowa.test', 'services.gowa.auth' => 'u:p', 'services.gowa.uji' => '',
        'services.gowa.device' => 'testing', 'services.gowa.device_purchasing' => 'purchasing']);
    Http::preventStrayRequests();
    app(StockCatalog::class)->saveVendor('Tes Vendor WA', '081234567890');
    app(StockCatalog::class)->saveVendor('Tes Vendor Jemput', '081234567891', '', true);
    app(StockCatalog::class)->saveVendor('Tes Vendor Rusak', '0812');
});

/** @return list<array{nomorOrder:string, version:string}> */
function vwOrder(array $items, string $batch = 'Tes WA', string $tgl = '2026-12-30'): array
{
    $r = app(StockOrders::class)->batchOrder(array_map(fn ($i) => (object) ($i + ['unit' => 'Kg', 'tglDatang' => $tgl, 'pic' => 'Tegar']), $items),
        (object) ['batchName' => $batch, 'tim' => 'Kitchen']);

    return array_map(fn ($o) => vwItem($o->nomorOrder), $r['orders']);
}
function vwItem(string $nomor): array
{
    return ['nomorOrder' => $nomor, 'version' => app(StockRecords::class)->orderFind($nomor)['version']];
}
function vwBaca(string $nomor): stdClass
{
    return app(StockRecords::class)->orderFind($nomor)['record'];
}
function vwSukses(): void
{
    Http::fake(['gowa.test/send/message' => Http::response(['code' => 'SUCCESS', 'results' => ['message_id' => 'MSG1']])]);
}
function vwKirim(array $body)
{
    return test()->withToken(loginAs(officeUser('u-wandi')))->postJson('/api/v1/stock/vendor-wa', $body);
}

it('sends one message from the Purchasing number, saves qty and vendor, and archives', function () {
    vwSukses();
    [$a, $b] = vwOrder([['item' => 'Tes Ayam', 'qty' => 5, 'note' => 'potong 8'], ['item' => 'Tes Cabe', 'qty' => 2]]);
    $res = vwKirim(['vendor' => 'Tes Vendor WA', 'items' => [$a + ['qty' => 7.5], $b + ['qty' => 2]]])
        ->assertOk()->assertJsonPath('data.status', 'terkirim')->assertJsonPath('data.uji', false);
    expect($res->json('data.teks'))->toContain('Halo Tes Vendor WA', 'Rabu, 30 Des 2026', "1. Tes Ayam — 7,5 Kg\n   Catatan: potong 8", '2. Tes Cabe — 2 Kg', 'PIC: Tegar');
    Http::assertSentCount(1);
    Http::assertSent(fn ($q) => $q->hasHeader('X-Device-Id', 'purchasing') && $q['phone'] === '6281234567890' && $q['message'] === $res->json('data.teks'));
    $o = vwBaca($a['nomorOrder']);
    expect($o->status)->toBe('Arsip')->and($o->qty)->toBe(7.5)->and($o->vendor)->toBe('Tes Vendor WA')
        ->and($o->kirimWa->status)->toBe('terkirim')->and($o->kirimWa->pesan)->toBe('MSG1');

    // Pressing twice never sends twice.
    vwKirim(['vendor' => 'Tes Vendor WA', 'items' => [$a + ['qty' => 7.5]]])->assertStatus(409);
    vwKirim(['vendor' => 'Tes Vendor WA', 'items' => [vwItem($a['nomorOrder']) + ['qty' => 7.5]]])->assertStatus(409);
    Http::assertSentCount(1);
});

it('previews without sending or changing anything', function () {
    Http::fake();
    [$a] = vwOrder([['item' => 'Tes Ayam', 'qty' => 5]]);
    vwKirim(['vendor' => 'Tes Vendor Jemput', 'pratinjau' => true, 'items' => [$a + ['qty' => 3]]])
        ->assertOk()->assertJsonPath('data.status', 'pratinjau');
    Http::assertNothingSent();
    expect(vwItem($a['nomorOrder']))->toBe($a);
});

it('leaves the lines untouched when the message was certainly not sent', function () {
    Http::fake(['gowa.test/*' => Http::response(['code' => 'UNAUTHORIZED'], 401)]);
    [$a] = vwOrder([['item' => 'Tes Ayam', 'qty' => 5]]);
    vwKirim(['vendor' => 'Tes Vendor WA', 'items' => [$a + ['qty' => 9]]])->assertStatus(502)->assertJsonPath('error.code', 'wa_gagal');
    expect(vwItem($a['nomorOrder']))->toBe($a);
});

it('keeps an unsure send in the queue and asks before sending again', function () {
    $mati = true;
    Http::fake(function () use (&$mati) {
        return $mati ? throw new ConnectionException('cURL error 28: Operation timed out') : Http::response(['code' => 'SUCCESS', 'results' => ['message_id' => 'M2']]);
    });
    [$a] = vwOrder([['item' => 'Tes Ayam', 'qty' => 5]]);
    vwKirim(['vendor' => 'Tes Vendor WA', 'items' => [$a + ['qty' => 6]]])->assertOk()->assertJsonPath('data.status', 'ragu');
    expect(vwBaca($a['nomorOrder'])->status)->toBe('Aktif')->and(vwBaca($a['nomorOrder'])->qty)->toBe(5.0);
    $mati = false;
    $lagi = ['vendor' => 'Tes Vendor WA', 'items' => [vwItem($a['nomorOrder']) + ['qty' => 6]]];
    vwKirim($lagi)->assertStatus(409)->assertJsonPath('error.code', 'kirim_ragu');
    vwKirim($lagi + ['paksa' => true])->assertOk()->assertJsonPath('data.status', 'terkirim');
    expect(vwBaca($a['nomorOrder'])->status)->toBe('Arsip')->and(vwBaca($a['nomorOrder'])->qty)->toBe(6.0);
});

it('closes an unsure send as arrived without a second message', function () {
    Http::fake(fn () => throw new ConnectionException('cURL error 28: Operation timed out'));
    [$a, $b] = vwOrder([['item' => 'Tes Ayam', 'qty' => 5], ['item' => 'Tes Cabe', 'qty' => 1]]);
    vwKirim(['vendor' => 'Tes Vendor WA', 'items' => [$a + ['qty' => 6]]])->assertOk()->assertJsonPath('data.status', 'ragu');
    vwKirim(['vendor' => 'Tes Vendor WA', 'sudahMasuk' => true, 'items' => [vwItem($a['nomorOrder']) + ['qty' => 6]]])->assertOk();
    $o = vwBaca($a['nomorOrder']);
    expect($o->status)->toBe('Arsip')->and($o->qty)->toBe(6.0)->and($o->vendor)->toBe('Tes Vendor WA');
    // a line that was never sent cannot be closed this way
    vwKirim(['vendor' => 'Tes Vendor WA', 'sudahMasuk' => true, 'items' => [$b + ['qty' => 1]]])->assertStatus(422);
});

it('orders only the addition when the crew raised an ordered line, and all of a restored one', function () {
    vwSukses();
    [$a] = vwOrder([['item' => 'Tes Ayam', 'qty' => 5]]);
    vwKirim(['vendor' => 'Tes Vendor WA', 'items' => [$a + ['qty' => 5]]])->assertOk();
    $s = app(StockOrders::class);
    $s->batchOrder([(object) ['item' => 'Tes Ayam', 'qty' => 3, 'unit' => 'Kg']], (object) ['batchId' => vwBaca($a['nomorOrder'])->batchId]);
    expect(vwBaca($a['nomorOrder'])->qty)->toBe(8.0);
    vwKirim(['vendor' => 'Tes Vendor WA', 'items' => [vwItem($a['nomorOrder']) + ['qty' => 3]]])->assertOk();
    expect(vwBaca($a['nomorOrder'])->qty)->toBe(8.0)->and(vwBaca($a['nomorOrder'])->status)->toBe('Arsip');

    $s->setStatus((object) ['orderIds' => [$a['nomorOrder']]], 'Aktif');
    vwKirim(['vendor' => 'Tes Vendor WA', 'items' => [vwItem($a['nomorOrder']) + ['qty' => 4]]])->assertOk();
    expect(vwBaca($a['nomorOrder'])->qty)->toBe(4.0);
});

it('keeps a line in the queue when the crew adds to it while the message goes out', function () {
    [$a] = vwOrder([['item' => 'Tes Ayam', 'qty' => 5]]);
    Http::fake(function () use ($a) {
        app(StockOrders::class)->batchOrder([(object) ['item' => 'Tes Ayam', 'qty' => 2, 'unit' => 'Kg']], (object) ['batchId' => vwBaca($a['nomorOrder'])->batchId]);

        return Http::response(['code' => 'SUCCESS', 'results' => ['message_id' => 'M']]);
    });
    vwKirim(['vendor' => 'Tes Vendor WA', 'items' => [$a + ['qty' => 5]]])->assertOk();
    $o = vwBaca($a['nomorOrder']);
    expect($o->status)->toBe('Aktif')->and($o->qty)->toBe(7.0)->and((float) $o->kirimWa->qty)->toBe(5.0);
});

it('refuses bad vendors, mixed dates, missing pickup dates and warehouse lines', function () {
    Http::fake(['gowa.test/send/message' => Http::response(['code' => 'SUCCESS', 'results' => ['message_id' => 'M']])]);
    [$a] = vwOrder([['item' => 'Tes Ayam', 'qty' => 5]]);
    [$b] = vwOrder([['item' => 'Tes Cabe', 'qty' => 5]], 'Tes WA 2', '2026-12-31');
    [$ck] = vwOrder([['item' => 'Tes Saus', 'qty' => 5]], 'Central Kitchen');
    $q = ['qty' => 5];
    vwKirim(['vendor' => 'Tidak Ada', 'items' => [$a + $q]])->assertStatus(422);
    vwKirim(['vendor' => 'Tes Vendor Rusak', 'items' => [$a + $q]])->assertStatus(422);
    vwKirim(['vendor' => 'Tes Vendor WA', 'items' => [$a + $q, $b + $q]])->assertStatus(422);
    vwKirim(['vendor' => 'Tes Vendor WA', 'items' => [$ck + $q]])->assertStatus(422);
    vwKirim(['vendor' => 'Tes Vendor WA', 'items' => [$a + ['qty' => 0]]])->assertStatus(422);
    vwKirim(['vendor' => 'Tes Vendor Jemput', 'items' => [$a + $q]])->assertStatus(422);
    Http::assertNothingSent();
    vwKirim(['vendor' => 'Tes Vendor Jemput', 'tglJemput' => '2026-12-31', 'items' => [$a + $q]])->assertOk();
    expect(vwBaca($a['nomorOrder'])->tglJemput)->toBe('2026-12-31');
});

it('sends everything to the test number in test mode and reports the connection', function () {
    config(['services.gowa.uji' => '6289999999999']);
    Http::fake(['gowa.test/send/message' => Http::response(['code' => 'SUCCESS', 'results' => ['message_id' => 'M']]),
        'gowa.test/devices/purchasing/status' => Http::response(['results' => ['is_connected' => true, 'is_logged_in' => true]])]);
    [$a] = vwOrder([['item' => 'Tes Ayam', 'qty' => 5]]);
    vwKirim(['vendor' => 'Tes Vendor WA', 'items' => [$a + ['qty' => 5]]])->assertOk()->assertJsonPath('data.uji', true);
    Http::assertSent(fn ($q) => $q['phone'] === '6289999999999' && str_contains($q['message'], 'UJI'));
    $this->getJson('/api/v1/stock/vendor-wa')->assertOk()->assertJsonPath('data', ['siap' => true, 'uji' => true]);
});

it('tells the Purchasing group once who sent what, in one message', function () {
    config(['services.gowa.grup_purchasing' => 'GRUP@g.us']);
    $grupMati = true;
    Http::fake(function ($q) use (&$grupMati) {
        return match (true) {
            $q['phone'] === 'GRUP@g.us' && $grupMati => Http::response(['code' => 'X'], 400),
            $q['phone'] === '6281234567891' => throw new ConnectionException('cURL error 28: Operation timed out'),
            default => Http::response(['code' => 'SUCCESS', 'results' => ['message_id' => 'M']]),
        };
    });
    [$a, $b, $c] = vwOrder([['item' => 'Tes Ayam', 'qty' => 5], ['item' => 'Tes Cabe', 'qty' => 2], ['item' => 'Tes Tahu', 'qty' => 1]]);
    $x = vwKirim(['vendor' => 'Tes Vendor WA', 'items' => [$a + ['qty' => 7.5], $b + ['qty' => 2]]])->json('data.id');
    $y = vwKirim(['vendor' => 'Tes Vendor Jemput', 'tglJemput' => '2026-12-30', 'items' => [$c + ['qty' => 1]]])->json('data.id');
    $lapor = fn (array $ids) => test()->postJson('/api/v1/stock/vendor-wa/laporan', ['ids' => $ids]);
    $lapor([$x, $y])->assertStatus(502);
    $grupMati = false;
    $lapor([$x, $y, 'WA-tidak-ada'])->assertOk()->assertJsonPath('data.dilaporkan', 2);
    $lapor([$x, $y])->assertOk()->assertJsonPath('data.dilaporkan', 0);
    $pesan = Http::recorded(fn ($q) => $q['phone'] === 'GRUP@g.us')->last()[0]['message'];
    expect($pesan)->toContain('Dikirim oleh: *'.officeUser('u-wandi')['name'].'*', "*Tes Vendor WA*\nDatang Rabu, 30 Des 2026\n1. Tes Ayam — 7,5 Kg\n2. Tes Cabe — 2 Kg")
        ->and(strpos($pesan, 'BELUM PASTI'))->toBeLessThan(strpos($pesan, 'Tes Vendor Jemput'));
    Http::assertSentCount(3); // 1 vendor + 2 to the group; the send that hung up is not recorded

    // someone else's send is not theirs to report
    vwKirim(['vendor' => 'Tes Vendor WA', 'paksa' => true, 'items' => [vwItem($c['nomorOrder']) + ['qty' => 1]]])->assertOk();
    expect(app(StockOrderWa::class)->laporan([vwBaca($c['nomorOrder'])->kirimWa->id], 'Orang Lain'))->toBe(0);
});

it('is closed to people without Purchasing', function () {
    $this->postJson('/api/v1/stock/vendor-wa', [])->assertStatus(401);
    foreach (['admins', 'grants'] as $t) {
        Modules::db('account')->table($t)->where('user_id', 'u-wandi')->whereIn('module', ['*', 'purchasing'])->delete();
    }
    $this->withToken(loginAs(officeUser('u-wandi')))->postJson('/api/v1/stock/vendor-wa', [])->assertStatus(403);
});
