<?php

use App\Modules\Event\Services\EventFiles;
use App\Modules\Event\Services\EventRecords;
use App\Modules\Event\Services\EventState;
use App\Modules\Radar\Services\RadarBoard;
use App\Modules\Reservasi\Services\ReservasiState;
use App\Modules\Ticketing\Services\BoxOffice;
use App\Modules\Ticketing\Services\BoxOfficeError;
use App\Modules\Ticketing\Services\TicketRecap;
use App\Modules\Ticketing\Services\TicketShop;
use App\Support\Modules;

require_once __DIR__.'/../Event/helpers.php';

/*
 * The office ticket counter. Every row the tests need is made here (inside the
 * per-test transaction), so they run on an empty copy of the schema too.
 */

function boxUser(string $id, string $tim = '', bool $event = true): array
{
    $db = Modules::db('account');
    $db->insert('REPLACE INTO users (id,name,pin,active,keterangan) VALUES (?,?,?,1,?)', [$id, 'Uji '.$id, '4321', $tim]);
    if ($event) {
        $db->insert("REPLACE INTO grants (user_id,module,access) VALUES (?,'event',1)", [$id]);
    }

    return officeUser($id);
}

/** A ticketed event with a VIP seat class and a standing class. */
function boxEvent(): array
{
    $records = app(EventRecords::class);
    $by = ['id' => 'u-uji', 'name' => 'Uji'];
    $make = fn (string $res, array $d) => $records->create($res, $d, $by)['record'];

    $event = $make('events', ['title' => 'Uji Loket', 'status' => 'Upcoming', 'is_ticketed' => true, 'start_datetime' => '2031-07-10T12:00:00.000Z']);
    $vip = $make('ticket-classes', ['event_id' => $event['id'], 'name' => 'VIP', 'price' => 250000, 'quota' => 3, 'sold' => 0, 'is_seated' => true]);
    $reg = $make('ticket-classes', ['event_id' => $event['id'], 'name' => 'Reguler', 'price' => 75000, 'quota' => 5, 'sold' => 0, 'is_seated' => false]);
    $seats = [];
    foreach (['1', '2', '3'] as $no) {
        $seats[] = $make('seats', ['event_id' => $event['id'], 'ticket_class_id' => $vip['id'], 'tier' => 'VIP', 'kind' => 'seat',
            'table_no' => $no, 'seat_no' => $no, 'meja' => '31', 'floor' => '1', 'capacity' => 1, 'status' => 'Available'])['id'];
    }

    return ['id' => $event['id'], 'vip' => $vip['id'], 'reg' => $reg['id'], 'seats' => $seats];
}

function booking(array $seatIds, array $more = []): array
{
    return $more + ['key' => 'k-'.bin2hex(random_bytes(6)), 'channel' => 'pesan_dulu', 'name' => 'Budi', 'phone' => '0812',
        'seats' => array_map(fn ($id) => ['id' => $id], $seatIds)];
}

function seatStatus(string $eventId, string $seatId): string
{
    return collect(app(TicketShop::class)->seatMap($eventId))->firstWhere('id', $seatId)['status'];
}

it('refuses a guest, a user without the module, and a cashier on planner jobs', function () {
    $ev = boxEvent();
    $this->postJson("/api/v1/event/events/{$ev['id']}/bookings", booking($ev['seats']))->assertStatus(401);

    boxUser('u-luar', '', false);
    $this->withToken(loginAs(officeUser('u-luar')))->postJson("/api/v1/event/events/{$ev['id']}/bookings", booking($ev['seats']))
        ->assertStatus(403)->assertJsonPath('error.code', 'module_not_granted');
});

it('keeps the cashier away from locks and the layout', function () {
    $ev = boxEvent();
    boxUser('u-kasir', 'Kasir');
    $token = loginAs(officeUser('u-kasir'));

    $this->withToken($token)->postJson("/api/v1/event/events/{$ev['id']}/seat-locks", ['seat_ids' => [$ev['seats'][0]], 'locked' => true, 'reason' => 'x'])
        ->assertStatus(403)->assertJsonPath('error.code', 'role_not_allowed');
    $this->withToken($token)->postJson("/api/v1/event/events/{$ev['id']}/seat-map/template")->assertStatus(403);
    $this->withToken($token)->putJson("/api/v1/event/events/{$ev['id']}/promos", ['promos' => []])->assertStatus(403);
    $this->withToken($token)->postJson("/api/v1/event/events/{$ev['id']}/bookings", booking([$ev['seats'][0]]))->assertCreated();
});

it('holds an unpaid seat for one owner only, in the office and in the shop', function () {
    $ev = boxEvent();
    boxUser('u-loket', 'Kasir');
    $token = loginAs(officeUser('u-loket'));
    $url = "/api/v1/event/events/{$ev['id']}/bookings";

    $first = $this->withToken($token)->postJson($url, booking([$ev['seats'][0]]))->assertCreated()
        ->assertJsonPath('data.payment_status', 'Pending')->assertJsonPath('data.total', 250000)
        ->assertJsonMissingPath('data.access_token')->assertJsonMissingPath('data.expires_at');
    expect($first->json('data.due_at'))->not->toBeNull()->and(seatStatus($ev['id'], $ev['seats'][0]))->toBe('held');

    // the second seat is free, the first is not: nothing of this booking may remain
    $this->withToken($token)->postJson($url, booking([$ev['seats'][1], $ev['seats'][0]]))->assertStatus(409)->assertJsonPath('error.code', 'seat_taken');
    expect(seatStatus($ev['id'], $ev['seats'][1]))->toBe('available');

    $shop = app(TicketShop::class)->hold($ev['id'], [$ev['seats'][0]], 'pembeli-online');
    expect($shop['held'])->toBe([]);
});

it('does not sell a seat an online buyer is holding', function () {
    $ev = boxEvent();
    boxUser('u-loket', 'Kasir');
    app(TicketShop::class)->hold($ev['id'], [$ev['seats'][2]], 'pembeli-online');

    $this->withToken(loginAs(officeUser('u-loket')))->postJson("/api/v1/event/events/{$ev['id']}/bookings", booking([$ev['seats'][2]]))
        ->assertStatus(409)->assertJsonPath('error.code', 'seat_taken');
});

it('answers a repeated booking with the same order', function () {
    $ev = boxEvent();
    boxUser('u-loket', 'Kasir');
    $token = loginAs(officeUser('u-loket'));
    $body = booking([$ev['seats'][0]], ['payment' => ['method' => 'cash']]);

    $a = $this->withToken($token)->postJson("/api/v1/event/events/{$ev['id']}/bookings", $body)->assertCreated();
    $b = $this->withToken($token)->postJson("/api/v1/event/events/{$ev['id']}/bookings", $body)->assertCreated();
    expect($b->json('data.id'))->toBe($a->json('data.id'))->and($b->json('data.payments'))->toHaveCount(1);
});

it('issues tickets once on payment and refuses a second payment', function () {
    $ev = boxEvent();
    boxUser('u-loket', 'Kasir');
    $token = loginAs(officeUser('u-loket'));
    $id = $this->withToken($token)->postJson("/api/v1/event/events/{$ev['id']}/bookings", booking([$ev['seats'][0], $ev['seats'][1]]))->json('data.id');
    $pay = ['key' => 'bayar-1', 'method' => 'edc_bri'];

    $this->withToken($token)->postJson("/api/v1/event/bookings/$id/payments", $pay)->assertOk()
        ->assertJsonPath('data.payment_status', 'Paid')->assertJsonPath('data.payments.0.amount', 500000)
        ->assertJsonPath('data.payments.0.method', 'edc_bri');
    $this->withToken($token)->postJson("/api/v1/event/bookings/$id/payments", $pay)->assertOk()->assertJsonCount(1, 'data.payments');
    $this->withToken($token)->postJson("/api/v1/event/bookings/$id/payments", ['key' => 'bayar-2', 'method' => 'cash'])
        ->assertStatus(409)->assertJsonPath('error.code', 'already_paid');
    $this->withToken($token)->postJson("/api/v1/event/bookings/$id/cancel", ['reason' => 'x'])->assertStatus(409);

    $tickets = Modules::db('event')->select(evSql('SELECT status FROM tickets WHERE order_item_id = ?'), [$id]);
    $sold = Modules::db('event')->selectOne(evSql('SELECT sold FROM ticket_classes WHERE id = ?'), [$ev['vip']])->sold;
    expect($tickets)->toHaveCount(2)->and((int) $sold)->toBe(2)->and(seatStatus($ev['id'], $ev['seats'][0]))->toBe('sold');
});

it('frees the seat when an unpaid booking is cancelled', function () {
    $ev = boxEvent();
    boxUser('u-loket', 'Kasir');
    $token = loginAs(officeUser('u-loket'));
    $id = $this->withToken($token)->postJson("/api/v1/event/events/{$ev['id']}/bookings", booking([$ev['seats'][0]]))->json('data.id');

    $this->withToken($token)->postJson("/api/v1/event/bookings/$id/cancel", ['reason' => 'batal datang'])
        ->assertOk()->assertJsonPath('data.payment_status', 'Failed');
    expect(seatStatus($ev['id'], $ev['seats'][0]))->toBe('available');
});

it('asks a reason for a changed price and an approver for a compliment', function () {
    $ev = boxEvent();
    boxUser('u-loket', 'Kasir');
    $token = loginAs(officeUser('u-loket'));
    $url = "/api/v1/event/events/{$ev['id']}/bookings";
    $cheap = fn (array $more) => booking([], ['channel' => 'on_the_spot', 'ticket_only' => true, 'payment' => ['method' => 'qris_bri'],
        'seats' => [['id' => $ev['seats'][0]] + $more]]);

    $this->withToken($token)->postJson($url, $cheap(['price' => 200000]))->assertStatus(422)->assertJsonPath('error.code', 'reason_required');
    $this->withToken($token)->postJson($url, $cheap(['price' => 200000, 'reason' => 'promo pintu']))->assertCreated()
        ->assertJsonPath('data.total', 200000)->assertJsonPath('data.items.0.list_price', 250000)->assertJsonPath('data.ticket_only', true);

    $free = booking([$ev['seats'][1]], ['payment' => ['method' => 'compliment']]);
    $this->withToken($token)->postJson($url, $free)->assertStatus(422)->assertJsonPath('error.code', 'reason_required');
    $free['payment'] += ['approver' => 'Owner', 'reason' => 'tamu band'];
    $this->withToken($token)->postJson($url, $free)->assertCreated()->assertJsonPath('data.total', 0)->assertJsonPath('data.items.0.list_price', 250000);
});

it('counts unpaid standing tickets against the quota', function () {
    $ev = boxEvent();
    boxUser('u-loket', 'Kasir');
    $token = loginAs(officeUser('u-loket'));
    $url = "/api/v1/event/events/{$ev['id']}/bookings";
    $standing = fn (int $qty) => booking([], ['general' => [['class_id' => $ev['reg'], 'qty' => $qty]]]);

    $this->withToken($token)->postJson($url, $standing(4))->assertCreated()->assertJsonPath('data.total', 300000);
    $this->withToken($token)->postJson($url, $standing(2))->assertStatus(409)->assertJsonPath('error.code', 'quota');
});

it('takes a locked seat off sale everywhere, and gives it back', function () {
    $ev = boxEvent();
    boxUser('u-planner', 'Event');
    $token = loginAs(officeUser('u-planner'));
    $lock = fn (bool $on) => $this->withToken($token)->postJson("/api/v1/event/events/{$ev['id']}/seat-locks",
        ['seat_ids' => [$ev['seats'][0]], 'locked' => $on, 'reason' => 'sponsor']);

    $lock(true)->assertOk();
    expect(seatStatus($ev['id'], $ev['seats'][0]))->toBe('held')
        ->and(app(TicketShop::class)->hold($ev['id'], [$ev['seats'][0]], 'pembeli')['held'])->toBe([]);
    $this->withToken($token)->postJson("/api/v1/event/events/{$ev['id']}/bookings", booking([$ev['seats'][0]]))->assertStatus(409);
    $lock(false)->assertOk();
    expect(seatStatus($ev['id'], $ev['seats'][0]))->toBe('available');
});

it('prices a booking by the promo the crew picks', function () {
    $ev = boxEvent();
    boxUser('u-promo', 'Event');
    $token = loginAs(officeUser('u-promo'));
    $base = "/api/v1/event/events/{$ev['id']}";
    $promos = $this->withToken($token)->putJson("$base/promos", ['promos' => [
        ['name' => 'Rombongan', 'type' => 'bertingkat', 'class_ids' => [$ev['vip']], 'tiers' => [['min' => 3, 'price' => 210000]]],
        ['name' => 'Beli 2 Gratis 1', 'type' => 'gratis', 'class_ids' => [$ev['vip']], 'buy' => 2, 'free' => 1],
    ]])->assertOk()->json('data');
    [$tier, $gift] = array_column($promos, 'id');
    $this->withToken($token)->getJson("$base/seat-map")->assertOk()->assertJsonPath('data.promos.1.name', 'Beli 2 Gratis 1');

    // not enough tickets for the free one: nothing is booked
    $this->withToken($token)->postJson("$base/bookings", booking([$ev['seats'][0]], ['promo_id' => $gift]))
        ->assertStatus(422)->assertJsonPath('error.code', 'promo_not_met');
    expect(seatStatus($ev['id'], $ev['seats'][0]))->toBe('available');

    $this->withToken($token)->postJson("$base/bookings", booking($ev['seats'], ['promo_id' => $gift]))->assertCreated()
        ->assertJsonPath('data.total', 500000)->assertJsonPath('data.promo.name', 'Beli 2 Gratis 1')
        ->assertJsonPath('data.items.0.price', 0)->assertJsonPath('data.items.1.price', 250000);

    $other = boxEvent();
    $base = "/api/v1/event/events/{$other['id']}";
    $this->withToken($token)->postJson("$base/bookings", booking($other['seats'], ['promo_id' => $tier]))
        ->assertStatus(409)->assertJsonPath('error.code', 'promo_gone');
    $tier = $this->withToken($token)->putJson("$base/promos", ['promos' => [
        ['name' => 'Rombongan', 'type' => 'bertingkat', 'class_ids' => [$other['vip']], 'tiers' => [['min' => 3, 'price' => 210000]]],
    ]])->json('data.0.id');
    $this->withToken($token)->postJson("$base/bookings", booking($other['seats'], ['promo_id' => $tier]))->assertCreated()
        ->assertJsonPath('data.total', 630000)->assertJsonPath('data.items.0.price_reason', 'Promo: Rombongan');
});

it('files a proof of payment with a booking and serves only that order its own', function () {
    $ev = boxEvent();
    boxUser('u-bukti', 'Kasir');
    boxUser('u-bos2', 'Manajemen');
    $token = loginAs(officeUser('u-bukti'));
    $order = $this->withToken($token)->postJson("/api/v1/event/events/{$ev['id']}/bookings", booking([$ev['seats'][0]]))->json('data.id');
    $other = $this->withToken($token)->postJson("/api/v1/event/events/{$ev['id']}/bookings", booking([$ev['seats'][1]]))->json('data.id');
    $png = base64_encode('gambar uji');
    $url = "/api/v1/event/bookings/$order/proofs";

    $this->withToken($token)->postJson($url, ['dataBase64' => $png, 'fileName' => 'x.exe'])->assertStatus(422)->assertJsonPath('error.code', 'invalid_file');
    $key = $this->withToken($token)->postJson($url, ['dataBase64' => $png, 'fileName' => 'bukti.png', 'mimeType' => 'image/png'])
        ->assertCreated()->assertJsonPath('data.proofs.0.name', 'bukti.png')->json('data.proofs.0.key');
    $this->withToken($token)->get("$url/$key")->assertOk()->assertHeader('content-type', 'image/png');
    $this->withToken($token)->getJson("/api/v1/event/bookings/$other/proofs/$key")->assertStatus(404);
    $this->withToken($token)->getJson("/api/v1/event/events/{$ev['id']}/bookings?q=1&kolom=kursi")->assertJsonPath('data.0.proofs.0.key', $key);
    $this->withToken($token)->deleteJson("$url/$key")->assertStatus(403);

    $this->app['auth']->forgetGuards();
    $boss = loginAs(officeUser('u-bos2'));
    $this->app['auth']->forgetGuards();
    $this->withToken($boss)->deleteJson("$url/$key")->assertOk();
    $this->withToken($boss)->getJson("$url/$key")->assertStatus(404);
    @unlink(app(EventFiles::class)->path($key));
});

it('lets the Reservasi crew correct money and contact, and keeps the trail', function () {
    $ev = boxEvent();
    boxUser('u-rsv', '', false);
    Modules::db('account')->insert("REPLACE INTO grants (user_id,module,access) VALUES ('u-rsv','reservasi',1)");
    $token = loginAs(officeUser('u-rsv'));
    $order = $this->withToken($token)->postJson("/api/v1/event/events/{$ev['id']}/bookings",
        booking([$ev['seats'][0]], ['payment' => ['method' => 'cash']]))->assertCreated()->json('data');
    $url = "/api/v1/event/bookings/{$order['id']}";

    $this->withToken($token)->postJson("$url/contact", ['name' => 'Nama Benar', 'phone' => '0812999'])->assertOk()
        ->assertJsonPath('data.buyer_name', 'Nama Benar')->assertJsonPath('data.phone', '0812999');
    $this->withToken($token)->postJson("$url/contact", ['name' => ''])->assertStatus(422);
    $this->withToken($token)->postJson("$url/contact", ['name' => 'Nama Benar', 'phone' => '0812999', 'jenis' => 'open_bill'])->assertOk()
        ->assertJsonPath('data.open_bill', true)->assertJsonPath('data.ticket_only', false);
    expect(Modules::db('event')->scalar(evSql('SELECT COUNT(*) FROM tickets WHERE order_item_id = ? AND data LIKE ?'), [$order['id'], '%Nama Benar%']))->toBe(1);
    $this->withToken($token)->postJson("$url/corrections", ['reason' => 'harga teman', 'total' => 250000, 'payment' => ['key' => $order['payments'][0]['key'], 'method' => 'qris_bri', 'amount' => 250000]])->assertOk();
    $row = $this->withToken($token)->getJson("/api/v1/event/events/{$ev['id']}/bookings")->assertOk()->json('data.0');
    expect(array_column($row['log'], 'action'))->toContain('booked', 'contact_corrected', 'payment_corrected', 'price_corrected')
        ->and(collect($row['log'])->firstWhere('action', 'contact_corrected')['note'])->toContain('→ Nama Benar');
    $this->withToken($token)->postJson("$url/void", ['reason' => 'salah catat'])->assertOk()->assertJsonPath('data.payment_status', 'Pending');
    $this->withToken($token)->postJson("$url/corrections", ['reason' => 'dobel', 'remove' => true])->assertOk()->assertJsonPath('data.payment_status', 'Failed');
});

it('takes guests back out when they were marked as arrived by mistake', function () {
    $ev = boxEvent();
    boxUser('u-loket', 'Kasir');
    $token = loginAs(officeUser('u-loket'));
    $url = "/api/v1/event/events/{$ev['id']}/bookings";
    $id = $this->withToken($token)->postJson($url, booking([$ev['seats'][0], $ev['seats'][1]], ['payment' => ['method' => 'cash']]))->assertCreated()->json('data.id');
    $masuk = "/api/v1/event/bookings/$id/arrivals";
    $this->withToken($token)->postJson($masuk, ['arrived' => 2])->assertOk();
    usleep(2000);
    $this->withToken($token)->postJson("$masuk/undo", ['arrived' => 1])->assertOk()->assertJsonPath('data.arrived', 1)->assertJsonPath('data.tickets', 2);
    $this->withToken($token)->postJson("$masuk/undo", ['arrived' => 1])->assertOk()->assertJsonPath('data.arrived', 1);
    $this->withToken($token)->postJson("$masuk/undo", ['arrived' => 0])->assertOk()->assertJsonPath('data.arrived', 0);
    $row = $this->withToken($token)->getJson($url)->json('data.0');
    expect($row['arrived'])->toBe(0)->and(array_column($row['log'], 'action'))->toContain('arrived', 'arrival_undone');
    // and in again
    usleep(2000);
    $this->withToken($token)->postJson($masuk, ['arrived' => 2])->assertOk()->assertJsonPath('data.arrived', 2);
});

it('brings a cancelled or removed booking back, unless its seat is gone', function () {
    $ev = boxEvent();
    boxUser('u-bos', 'Manajemen');
    $token = loginAs(officeUser('u-bos'));
    $url = "/api/v1/event/events/{$ev['id']}/bookings";
    $at = fn (string $id, string $do) => "/api/v1/event/bookings/$id/$do";

    $open = $this->withToken($token)->postJson($url, booking([$ev['seats'][0]]))->assertCreated()->json('data.id');
    $this->withToken($token)->postJson($at($open, 'restore'))->assertStatus(409)->assertJsonPath('error.code', 'not_cancelled');
    $this->withToken($token)->postJson($at($open, 'cancel'), ['reason' => 'salah'])->assertOk();
    $this->withToken($token)->postJson($at($open, 'restore'))->assertOk()->assertJsonPath('data.payment_status', 'Pending');
    expect(seatStatus($ev['id'], $ev['seats'][0]))->toBe('held');

    // the seat was sold on while it was cancelled
    $this->withToken($token)->postJson($at($open, 'cancel'), ['reason' => 'salah'])->assertOk();
    $this->withToken($token)->postJson($url, booking([$ev['seats'][0]]))->assertCreated();
    $this->withToken($token)->postJson($at($open, 'restore'))->assertStatus(409)->assertJsonPath('error.code', 'seat_taken');

    // removed with its money: paid again, with new tickets; a payment voided earlier stays void
    $paid = $this->withToken($token)->postJson($url, booking([$ev['seats'][1]], ['general' => [['class_id' => $ev['reg'], 'qty' => 2]], 'payment' => ['method' => 'cash']]))->assertCreated()->json('data');
    $this->withToken($token)->postJson($at($paid['id'], 'void'), ['reason' => 'salah metode'])->assertOk();
    $this->withToken($token)->postJson($at($paid['id'], 'payments'), ['key' => 'p2', 'method' => 'qris_bca'])->assertOk();
    $this->withToken($token)->postJson($at($paid['id'], 'corrections'), ['reason' => 'dobel', 'remove' => true])->assertOk()->assertJsonPath('data.payment_status', 'Failed');
    $back = $this->withToken($token)->postJson($at($paid['id'], 'restore'))->assertOk()->assertJsonPath('data.payment_status', 'Paid')->json('data');
    expect(BoxOffice::paid($back))->toBe((int) $paid['total'])->and($back)->not->toHaveKey('cancelled_at')
        ->and($this->withToken($token)->getJson($at($paid['id'], 'tickets'))->json('data'))->toHaveCount(3)
        ->and(seatStatus($ev['id'], $ev['seats'][1]))->toBe('sold');

    $free = $this->withToken($token)->postJson($url, booking([$ev['seats'][2]], ['payment' => ['method' => 'compliment', 'approver' => 'Bos', 'reason' => 'media']]))->assertCreated()->json('data.id');
    $this->withToken($token)->postJson($at($free, 'corrections'), ['reason' => 'salah', 'remove' => true])->assertOk();
    $this->withToken($token)->postJson($at($free, 'restore'))->assertOk()->assertJsonPath('data.payment_status', 'Paid')->assertJsonPath('data.total', 0);
});

it('puts extra chairs at a table of the plan', function () {
    $ev = boxEvent();
    boxUser('u-loket', 'Manajemen');
    $token = loginAs(officeUser('u-loket'));
    $url = "/api/v1/event/events/{$ev['id']}/bookings";
    $extra = fn (array $e) => ['seats' => [], 'extra' => [$e + ['class_id' => $ev['vip'], 'qty' => 2, 'price' => 100000]], 'payment' => ['method' => 'cash']];
    $onPlan = fn (string $id) => collect($this->withToken($token)->getJson("/api/v1/event/events/{$ev['id']}/seat-map")->json('data.bookings'))->firstWhere('id', $id);

    $this->withToken($token)->postJson($url, booking([], $extra([])))->assertStatus(422)->assertJsonPath('error.code', 'reason_required');
    $this->withToken($token)->postJson($url, booking([], $extra(['meja' => '99', 'floor' => '1'])))->assertStatus(422)->assertJsonPath('error.code', 'unknown_table');
    // a paid order without a drawn seat is on the plan through its table
    $id = $this->withToken($token)->postJson($url, booking([], $extra(['meja' => '31', 'floor' => '1'])))->assertCreated()->json('data.id');
    expect($onPlan($id)['extras'][0])->toMatchArray(['line' => 0, 'note' => 'Meja 31', 'qty' => 2, 'meja' => '31', 'floor' => '1']);
    $this->withToken($token)->getJson("$url?kolom=meja&q=31")->assertJsonPath('data.0.id', $id);

    // only a note: a table's name counts as that table, anything else can be placed later
    $named = $this->withToken($token)->postJson($url, booking([], $extra(['note' => 'meja 31'])))->assertCreated()->json('data.id');
    expect($onPlan($named)['extras'][0]['meja'])->toBe('31');
    $loose = $this->withToken($token)->postJson($url, booking([$ev['seats'][0]], ['extra' => $extra(['note' => '88A'])['extra']]))->assertCreated()->json('data.id');
    expect($onPlan($loose)['extras'][0])->toMatchArray(['line' => 1, 'meja' => '']);
    $place = "/api/v1/event/bookings/$loose/extras/table";
    $this->withToken($token)->postJson($place, ['line' => 0, 'meja' => '31', 'floor' => '1'])->assertStatus(404);
    $this->withToken($token)->postJson($place, ['line' => 1, 'meja' => '99', 'floor' => '1'])->assertStatus(422);
    $this->withToken($token)->postJson($place, ['line' => 1, 'meja' => '31', 'floor' => '1'])->assertOk()->assertJsonPath('data.items.1.meja', '31');
    expect($onPlan($loose)['extras'][0])->toMatchArray(['note' => '88A', 'meja' => '31']);

    // a note that only names the table follows it, tickets included, so the chairs can still be taken off
    app(EventRecords::class)->create('seats', ['event_id' => $ev['id'], 'ticket_class_id' => $ev['vip'], 'tier' => 'VIP', 'kind' => 'seat',
        'table_no' => '9', 'seat_no' => '9', 'meja' => 'R5', 'floor' => '1', 'capacity' => 1, 'status' => 'Available'], ['id' => 'u-uji', 'name' => 'Uji']);
    $this->withToken($token)->postJson("/api/v1/event/bookings/$named/extras/table", ['line' => 0, 'meja' => 'R5', 'floor' => '1'])->assertOk()->assertJsonPath('data.items.0.label', 'R5');
    expect($onPlan($named)['extras'][0])->toMatchArray(['note' => 'R5', 'meja' => 'R5']);
    $this->withToken($token)->postJson("/api/v1/event/bookings/$named/seats/remove", ['key' => 'x1', 'reason' => 'Salah input', 'extras' => [['line' => 0, 'note' => 'R5', 'qty' => 1]]])
        ->assertOk()->assertJsonPath('data.total', 100000);
});

it('counts the vouchers handed out in the recap', function () {
    foreach (['001, 002, 003' => 3, '001 002' => 2, '001-010' => 10, '1 s/d 5, 9' => 6, 'A-12' => 1, '7 dan 8' => 2, 'voucher biru' => 1, '5 voucher' => 1, '001,' => 1, '' => 0] as $text => $n) {
        expect(TicketRecap::voucherCount((string) $text))->toBe($n, (string) $text);
    }
    $ev = boxEvent();
    boxUser('u-bos', 'Manajemen');
    $token = loginAs(officeUser('u-bos'));
    $url = "/api/v1/event/events/{$ev['id']}/bookings";
    $this->withToken($token)->postJson($url, booking([$ev['seats'][0]], ['voucher' => '001-003', 'payment' => ['method' => 'cash']]))->assertCreated();
    $this->withToken($token)->postJson($url, booking([$ev['seats'][1]], ['voucher' => '010, 011', 'voucher_makan' => true, 'payment' => ['method' => 'qris_bri']]))->assertCreated();
    $off = $this->withToken($token)->postJson($url, booking([$ev['seats'][2]], ['voucher' => '099']))->assertCreated()->json('data.id');
    $recap = '/api/v1/event/ticket-recap?event_id='.$ev['id'];
    $this->withToken($token)->getJson($recap)->assertJsonPath('data.summary.voucher_snack.count', 6)->assertJsonPath('data.summary.voucher_snack.orders', 3);
    $this->withToken($token)->postJson("/api/v1/event/bookings/$off/cancel", ['reason' => 'batal'])->assertOk();
    $s = $this->withToken($token)->getJson($recap)->assertOk()->json('data.summary');
    expect($s['voucher_snack']['count'])->toBe(5)->and($s['voucher_snack']['rows'])->toHaveCount(2)
        ->and($s['voucher_makan'])->toBe(['tickets' => 1, 'orders' => 1, 'amount' => 250000]);
    $this->withToken($token)->getJson("$recap&method=cash")->assertJsonPath('data.summary.voucher_snack.count', 3);
    $this->withToken($token)->getJson("$recap&dari=2099-01-01")->assertJsonPath('data.summary.voucher_snack.count', 0);
    expect($this->withToken($token)->get(str_replace('recap?', 'recap.csv?', $recap))->assertOk()->streamedContent())->toContain('Voucher snack')->toContain('001-003');
});

it('keeps a table with extra chairs on the plan', function () {
    $ev = boxEvent();
    boxUser('u-bos', 'Manajemen');
    $token = loginAs(officeUser('u-bos'));
    app(EventRecords::class)->create('seats', ['event_id' => $ev['id'], 'ticket_class_id' => $ev['vip'], 'tier' => 'VIP', 'kind' => 'seat',
        'table_no' => '9', 'seat_no' => '9', 'meja' => 'R5', 'floor' => '1', 'capacity' => 1, 'status' => 'Available'], ['id' => 'u-uji', 'name' => 'Uji']);
    $id = $this->withToken($token)->postJson("/api/v1/event/events/{$ev['id']}/bookings", booking([], ['extra' => [['class_id' => $ev['vip'], 'qty' => 1, 'price' => 50000, 'meja' => 'R5', 'floor' => '1']]]))
        ->assertCreated()->json('data.id');
    [$version, $objects] = editable($this, $token, $ev['id']);
    $left = array_values(array_filter($objects, fn ($o) => $o['meja'] !== 'R5'));
    $save = fn () => $this->withToken($token)->putJson("/api/v1/event/events/{$ev['id']}/seat-map", ['version' => $version, 'objects' => $left]);
    $save()->assertStatus(409)->assertJsonPath('error.code', 'seat_in_use');
    $this->withToken($token)->postJson("/api/v1/event/bookings/$id/extras/table", ['line' => 0, 'meja' => '31', 'floor' => '1'])->assertOk();
    $save()->assertOk();
});

it('takes places entered by mistake off a booking', function () {
    $ev = boxEvent();
    boxUser('u-bos', 'Manajemen');
    boxUser('u-loket', 'Kasir');
    $token = loginAs(officeUser('u-bos'));
    $url = "/api/v1/event/events/{$ev['id']}/bookings";
    $row = fn (string $id) => collect($this->withToken($token)->getJson($url)->json('data'))->firstWhere('id', $id);
    $extra = ['class_id' => $ev['vip'], 'qty' => 2, 'price' => 100000, 'meja' => '31', 'floor' => '1'];

    // unpaid: the chair is free again and the booking owes less
    $id = $this->withToken($token)->postJson($url, booking([$ev['seats'][0], $ev['seats'][1]], ['extra' => [$extra]]))->assertCreated()->json('data.id');
    $off = "/api/v1/event/bookings/$id/seats/remove";
    $gone = ['key' => 'r1', 'reason' => 'Salah input', 'seat_ids' => [$ev['seats'][1]], 'extras' => [['line' => 2, 'note' => 'Meja 31', 'qty' => 1]]];
    $this->withToken($token)->postJson($off, $gone)->assertOk()->assertJsonPath('data.total', 350000)->assertJsonCount(2, 'data.items');
    $this->withToken($token)->postJson($off, $gone)->assertOk()->assertJsonPath('data.total', 350000); // pressed twice
    expect(seatStatus($ev['id'], $ev['seats'][1]))->toBe('available')->and($row($id)['extras'][0]['qty'])->toBe(1);
    $this->withToken($token)->postJson($off, ['key' => 'r2'] + $gone)->assertStatus(409)->assertJsonPath('error.code', 'unknown_seat');
    $this->withToken($token)->postJson($off, ['key' => 'r3', 'reason' => 'x', 'seat_ids' => [$ev['seats'][0]], 'extras' => [['line' => 1, 'note' => 'Meja 31', 'qty' => 1]]])
        ->assertStatus(422)->assertJsonPath('error.code', 'all_removed');

    // paid, the money was never there: the payment is lowered, the other tickets keep working
    $this->withToken($token)->postJson("/api/v1/event/bookings/$id/payments", ['key' => 'p1', 'method' => 'cash'])->assertOk();
    $this->withToken($token)->postJson($off, ['key' => 'r4', 'reason' => 'Salah input', 'extras' => [['line' => 1, 'note' => 'Meja 31', 'qty' => 1]]])
        ->assertOk()->assertJsonPath('data.payment_status', 'Paid')->assertJsonPath('data.total', 250000);
    $now = $row($id);
    expect($now['paid'])->toBe(250000)->and($now['tickets'])->toBe(1)->and($now['extras'])->toBe([])
        ->and(array_column($now['payments'], 'void'))->toBe([true, false])->and(array_column($now['log'], 'action'))->toContain('places_removed');

    // paid, the money goes back: Manajemen only
    $two = $this->withToken($token)->postJson($url, booking([$ev['seats'][1], $ev['seats'][2]], ['payment' => ['method' => 'cash']]))->assertCreated()->json('data.id');
    $off = "/api/v1/event/bookings/$two/seats/remove";
    $give = ['key' => 'r5', 'reason' => 'Batal datang', 'seat_ids' => [$ev['seats'][2]], 'method' => 'cash'];
    $kasir = loginAs(officeUser('u-loket'));
    app('auth')->forgetGuards();
    $this->withToken($kasir)->postJson($off, $give)->assertStatus(403);
    app('auth')->forgetGuards();
    $this->withToken($token)->postJson($off, $give)->assertOk()->assertJsonPath('data.total', 250000);
    expect($row($two)['paid'])->toBe(250000)->and(array_column($row($two)['payments'], 'amount'))->toBe([500000, -250000])
        ->and(seatStatus($ev['id'], $ev['seats'][2]))->toBe('available');

    // a guest already sits there
    $three = $this->withToken($token)->postJson($url, booking([$ev['seats'][2]], ['extra' => [$extra], 'payment' => ['method' => 'cash']]))->assertCreated()->json('data.id');
    $this->withToken($token)->postJson("/api/v1/event/bookings/$three/arrivals", ['arrived' => 3])->assertOk();
    $this->withToken($token)->postJson("/api/v1/event/bookings/$three/seats/remove", ['key' => 'r6', 'reason' => 'x', 'seat_ids' => [$ev['seats'][2]]])
        ->assertStatus(409)->assertJsonPath('error.code', 'checked_in');
});

it('takes seats added by mistake off again, with their payment', function () {
    $ev = boxEvent();
    boxUser('u-bos', 'Manajemen');
    $token = loginAs(officeUser('u-bos'));
    $url = "/api/v1/event/events/{$ev['id']}/bookings";
    $id = $this->withToken($token)->postJson($url, booking([$ev['seats'][0]]))->assertCreated()->json('data.id');
    $add = "/api/v1/event/bookings/$id/seats";

    // unpaid
    $this->withToken($token)->postJson($add, ['key' => 'a1', 'seats' => [['id' => $ev['seats'][1]]]])->assertOk()->assertJsonPath('data.total', 500000);
    $this->withToken($token)->postJson("$add/undo", ['key' => 'a1'])->assertOk()->assertJsonPath('data.total', 250000)->assertJsonCount(1, 'data.items');
    $this->withToken($token)->postJson("$add/undo", ['key' => 'a1'])->assertOk()->assertJsonPath('data.total', 250000);
    $this->withToken($token)->postJson("$add/undo", ['key' => 'zz'])->assertStatus(404);
    expect(seatStatus($ev['id'], $ev['seats'][1]))->toBe('available');

    // paid: a chair, standing tickets and an extra chair at once
    $this->withToken($token)->postJson("/api/v1/event/bookings/$id/payments", ['key' => 'p1', 'method' => 'cash'])->assertOk();
    $this->withToken($token)->postJson($add, ['key' => 'a2', 'seats' => [['id' => $ev['seats'][1]]], 'general' => [['class_id' => $ev['reg'], 'qty' => 2]],
        'extra' => [['class_id' => $ev['reg'], 'qty' => 1, 'price' => 50000, 'note' => '88A']], 'payment' => ['method' => 'cash']])->assertOk();
    $row = $this->withToken($token)->getJson($url)->json('data.0');
    expect($row['additions'])->toHaveCount(1)->and($row['additions'][0]['key'])->toBe('a2')->and($row['tickets'])->toBe(5);
    $this->withToken($token)->postJson("$add/undo", ['key' => 'a2'])->assertOk()->assertJsonPath('data.payment_status', 'Paid')->assertJsonPath('data.total', 250000);
    $row = $this->withToken($token)->getJson($url)->json('data.0');
    expect($row['tickets'])->toBe(1)->and($row['paid'])->toBe(250000)->and($row['additions'])->toBe([])
        ->and(seatStatus($ev['id'], $ev['seats'][1]))->toBe('available');

    // a guest already sits there
    $this->withToken($token)->postJson($add, ['key' => 'a3', 'seats' => [['id' => $ev['seats'][1]]], 'payment' => ['method' => 'cash']])->assertOk();
    $this->withToken($token)->postJson("/api/v1/event/bookings/$id/arrivals", ['arrived' => 2])->assertOk();
    $this->withToken($token)->postJson("$add/undo", ['key' => 'a3'])->assertStatus(409)->assertJsonPath('error.code', 'checked_in');
});

it('adds seats to a booking, unpaid or paid, without touching the old tickets', function () {
    $ev = boxEvent();
    boxUser('u-loket', 'Kasir');
    $token = loginAs(officeUser('u-loket'));
    $url = "/api/v1/event/events/{$ev['id']}/bookings";
    $order = $this->withToken($token)->postJson($url, booking([$ev['seats'][0]]))->assertCreated()->json('data');
    $add = "/api/v1/event/bookings/{$order['id']}/seats";

    $this->withToken($token)->postJson($add, ['key' => 'a1', 'seats' => [['id' => $ev['seats'][1]]]])->assertOk()->assertJsonPath('data.total', 500000);
    // the same press twice adds once
    $this->withToken($token)->postJson($add, ['key' => 'a1', 'seats' => [['id' => $ev['seats'][1]]]])->assertOk()->assertJsonPath('data.total', 500000);
    $this->withToken($token)->postJson($add, ['key' => 'a2', 'seats' => [['id' => $ev['seats'][1]]]])->assertStatus(409);
    $this->withToken($token)->postJson("/api/v1/event/bookings/{$order['id']}/payments", ['key' => 'p1', 'method' => 'cash'])->assertOk();
    $old = collect($this->withToken($token)->getJson("/api/v1/event/bookings/{$order['id']}/tickets")->assertOk()->json('data'))->pluck('qr')->all();
    expect($old)->toHaveCount(2);

    $this->withToken($token)->postJson($add, ['key' => 'a3', 'general' => [['class_id' => $ev['reg'], 'qty' => 2]]])
        ->assertStatus(422)->assertJsonPath('error.code', 'payment_required');
    $this->withToken($token)->postJson($add, ['key' => 'a4', 'seats' => [['id' => $ev['seats'][2], 'price' => 200000, 'reason' => 'harga grup']], 'general' => [['class_id' => $ev['reg'], 'qty' => 2]], 'payment' => ['method' => 'qris_bri']])
        ->assertOk()->assertJsonPath('data.payment_status', 'Paid')->assertJsonPath('data.total', 850000);
    $now = collect($this->withToken($token)->getJson("/api/v1/event/bookings/{$order['id']}/tickets")->json('data'))->pluck('qr')->all();
    expect($now)->toHaveCount(5)->and(array_intersect($old, $now))->toHaveCount(2)
        ->and(seatStatus($ev['id'], $ev['seats'][2]))->toBe('sold');
    $row = $this->withToken($token)->getJson($url)->assertOk()->json('data.0');
    expect($row['paid'])->toBe(850000)->and(array_column($row['log'], 'action'))->toContain('seats_added');
});

it('upgrades and downgrades a booking, keeping or returning the difference', function () {
    $ev = boxEvent();
    boxUser('u-loket', 'Kasir');
    $token = loginAs(officeUser('u-loket'));
    $url = "/api/v1/event/events/{$ev['id']}/bookings";
    $order = $this->withToken($token)->postJson($url, booking([], ['general' => [['class_id' => $ev['reg'], 'qty' => 2]], 'payment' => ['method' => 'cash']]))->assertCreated()->json('data');
    $swap = "/api/v1/event/bookings/{$order['id']}/exchange";
    $seats = [['id' => $ev['seats'][0]], ['id' => $ev['seats'][1]]];

    $this->withToken($token)->postJson($swap, ['key' => 'x0', 'give' => ['standing' => 2], 'seats' => [$seats[0]], 'change' => 0])
        ->assertStatus(422)->assertJsonPath('error.code', 'count_differs');
    $this->withToken($token)->postJson($swap, ['key' => 'x1', 'give' => ['standing' => 2], 'seats' => $seats, 'change' => 350000])
        ->assertStatus(422)->assertJsonPath('error.code', 'payment_required');
    $up = ['key' => 'x2', 'give' => ['standing' => 2], 'seats' => $seats, 'change' => 350000, 'method' => 'qris_bri'];
    $this->withToken($token)->postJson($swap, $up)->assertOk()->assertJsonPath('data.total', 500000)->assertJsonPath('data.payment_status', 'Paid');
    $this->withToken($token)->postJson($swap, $up)->assertOk()->assertJsonPath('data.total', 500000);
    expect(seatStatus($ev['id'], $ev['seats'][0]))->toBe('sold')
        ->and($this->withToken($token)->getJson("/api/v1/event/bookings/{$order['id']}/tickets")->json('data'))->toHaveCount(2);

    // the cashier may not hand money back, but may move a guest down at the same price
    $down = ['key' => 'x3', 'give' => ['seat_ids' => [$ev['seats'][1]]], 'general' => [['class_id' => $ev['reg'], 'qty' => 1]], 'change' => -175000, 'method' => 'cash'];
    $this->withToken($token)->postJson($swap, $down)->assertStatus(403);
    $this->withToken($token)->postJson($swap, ['change' => 0, 'key' => 'x4'] + $down)->assertOk()->assertJsonPath('data.total', 500000);
    expect(seatStatus($ev['id'], $ev['seats'][1]))->toBe('available');

    boxUser('u-bos', 'Manajemen');
    app('auth')->forgetGuards();
    $boss = loginAs(officeUser('u-bos'));
    app('auth')->forgetGuards();
    $this->withToken($boss)->postJson($swap, ['key' => 'x5', 'give' => ['seat_ids' => [$ev['seats'][0]]], 'general' => [['class_id' => $ev['reg'], 'qty' => 1]], 'change' => -175000, 'method' => 'cash'])
        ->assertOk()->assertJsonPath('data.total', 325000);
    $row = $this->withToken($boss)->getJson($url)->assertOk()->json('data.0');
    expect($row['paid'])->toBe(325000)->and(array_column($row['log'], 'action'))->toContain('exchanged')
        ->and(collect($row['payments'])->pluck('amount')->all())->toContain(-175000)
        ->and(array_sum(array_column($row['lines'], 'price')))->toBe(325000);
    $this->withToken($boss)->postJson("/api/v1/event/bookings/{$order['id']}/void", ['reason' => 'x', 'key' => 'x5'])
        ->assertStatus(409)->assertJsonPath('error.code', 'refund_line');
});

it('shows what a compliment is worth while its total stays 0', function () {
    $ev = boxEvent();
    boxUser('u-loket', 'Kasir');
    $token = loginAs(officeUser('u-loket'));
    $url = "/api/v1/event/events/{$ev['id']}/bookings";
    $this->withToken($token)->postJson($url, booking([$ev['seats'][0], $ev['seats'][1]], ['payment' => ['method' => 'compliment', 'approver' => 'Bos', 'reason' => 'media']]))->assertCreated();
    $row = $this->withToken($token)->getJson($url)->assertOk()->json('data.0');
    expect($row['free_value'])->toBe(500000)->and($row['total'])->toBe(0)->and($row['paid'])->toBe(0);

    boxUser('u-uang', 'Manajemen');
    app('auth')->forgetGuards();
    $boss = loginAs(officeUser('u-uang'));
    app('auth')->forgetGuards();
    $sum = $this->withToken($boss)->getJson("/api/v1/event/ticket-recap?event_id={$ev['id']}")->assertOk()->json('data.summary');
    expect($sum['compliment']['value'])->toBe(500000)->and($sum['compliment']['amount'])->toBe(0)->and($sum['total']['amount'])->toBe(0);
});

it('records the snack voucher as text without touching the bill', function () {
    $ev = boxEvent();
    boxUser('u-loket', 'Kasir');
    $token = loginAs(officeUser('u-loket'));
    $url = "/api/v1/event/events/{$ev['id']}/bookings";
    $order = $this->withToken($token)->postJson($url, booking([$ev['seats'][0]], ['voucher' => 'VS-001']))->assertCreated()
        ->assertJsonPath('data.total', 250000)->json('data');
    $contact = "/api/v1/event/bookings/{$order['id']}/contact";
    $this->withToken($token)->postJson($contact, ['name' => 'Budi', 'phone' => '0812', 'voucher' => 'VS-001, VS-002'])->assertOk();
    // left out: the voucher stays
    $this->withToken($token)->postJson($contact, ['name' => 'Budi Baru', 'phone' => '0812'])->assertOk();
    $row = $this->withToken($token)->getJson($url)->assertOk()->json('data.0');
    expect($row['voucher'])->toBe('VS-001, VS-002')->and($row['total'])->toBe(250000)
        ->and(collect($row['log'])->firstWhere('action', 'booked')['note'])->toContain('VS-001');
});

it('shows Radar how many tickets are taken, their price and the package', function () {
    $ev = boxEvent();
    boxUser('u-loket', 'Kasir');
    $token = loginAs(officeUser('u-loket'));
    $url = "/api/v1/event/events/{$ev['id']}/bookings";
    $this->withToken($token)->postJson($url, booking([$ev['seats'][0]], ['payment' => ['method' => 'cash']]))->assertCreated();
    $this->withToken($token)->postJson($url, booking([$ev['seats'][1]]))->assertCreated();
    app(EventRecords::class)->putDetail($ev['id'], ['briefing' => ['kategori' => [['nama' => 'VIP', 'paket' => 'Main course + soft drink', 'harga' => 250000]], 'posterMenu' => [['key' => 'ev_menu.png', 'name' => 'menu.png']]]], null);

    boxUser('u-rdr', '', false);
    app('auth')->forgetGuards();
    $d = $this->withToken(loginAs(officeUser('u-rdr')))->getJson("/api/v1/radar/agenda/evt/{$ev['id']}")->assertOk()->json('data');
    $t = $d['tiket'];
    // capacity is the places on the plan, not the number typed on the event
    $places = array_sum(app(BoxOffice::class)->places($ev['id']));
    expect($places)->toBeGreaterThan(0)->and($d['event']['capacity'])->toBe($places)->and($d['pax'])->toBe($places)
        ->and($t['kapasitas'])->toBe($places);
    expect($t['total'])->toBe(2)->and($t['lunas'])->toBe(1)
        ->and($t['kelas'][0])->toMatchArray(['nama' => 'VIP', 'harga' => 250000, 'terjual' => 2, 'lunas' => 1, 'masuk' => 0])
        ->and($t['paket'][0]['paket'])->toBe('Main course + soft drink')
        ->and($t['menu'][0]['key'])->toBe('ev_menu.png')
        ->and(app(RadarBoard::class)->menuAllowed('ev_menu.png'))->toBeTrue()
        ->and(app(RadarBoard::class)->menuAllowed('ev_lain.png'))->toBeFalse();
});

it('lays the house plan on an empty event once', function () {
    $by = ['id' => 'u-uji', 'name' => 'Uji'];
    $event = app(EventRecords::class)->create('events', ['title' => 'Denah', 'status' => 'Upcoming', 'is_ticketed' => true], $by)['record'];
    boxUser('u-planner', 'Event');
    $token = loginAs(officeUser('u-planner'));
    $url = "/api/v1/event/events/{$event['id']}/seat-map/template";

    $this->withToken($token)->postJson($url)->assertCreated()->assertJsonPath('data.seats', 397);
    $this->withToken($token)->postJson($url)->assertStatus(409)->assertJsonPath('error.code', 'layout_exists');
});

it('sets the payment deadline at 24 hours, capped at 18:00 the day before', function () {
    $wib = fn (string $s) => (new DateTimeImmutable($s, new DateTimeZone('Asia/Jakarta')))->getTimestamp();

    expect(BoxOffice::dueAt('2031-07-10T12:00:00.000Z', $wib('2031-07-01 10:00')))->toBe($wib('2031-07-02 10:00'))
        ->and(BoxOffice::dueAt('2031-07-10 19:00:00', $wib('2031-07-09 10:00')))->toBe($wib('2031-07-09 18:00'))
        ->and(BoxOffice::dueAt('2031-07-10 19:00:00', $wib('2031-07-10 17:00')))->toBe($wib('2031-07-10 19:00'));
});

it('still issues tickets for an online order paid through the shop', function () {
    $ev = boxEvent();
    $shop = app(TicketShop::class);
    $shop->saveOrder(['id' => 'ord_web', 'event_id' => $ev['id'], 'buyer_name' => 'Web', 'phone' => '1', 'email' => '', 'total' => 250000,
        'payment_status' => 'Pending', 'payment_ref' => 'LMWEB', 'items' => [['seat_id' => $ev['seats'][0], 'label' => '1', 'tier' => 'VIP',
            'class_id' => $ev['vip'], 'kind' => 'seat', 'capacity' => 1, 'price' => 250000]]]);

    expect($shop->markPaid('ord_web'))->toBe(['order_id' => 'ord_web', 'tiket' => 1])
        ->and(seatStatus($ev['id'], $ev['seats'][0]))->toBe('sold')
        ->and($shop->markPaid('ord_web')['sudah'])->toBeTrue();
});

it('draws each seat with its live status and counts what is left', function () {
    $ev = boxEvent();
    boxUser('u-loket', 'Kasir');
    $token = loginAs(officeUser('u-loket'));
    $url = "/api/v1/event/events/{$ev['id']}/bookings";
    $this->withToken($token)->postJson($url, booking([$ev['seats'][0]]));
    $this->withToken($token)->postJson($url, booking([$ev['seats'][1]], ['payment' => ['method' => 'cash']]));
    $this->withToken($token)->postJson($url, booking([], ['general' => [['class_id' => $ev['reg'], 'qty' => 2]]]));

    $plan = $this->withToken($token)->getJson("/api/v1/event/events/{$ev['id']}/seat-map")->assertOk()->json('data');
    $status = collect($plan['objects'])->pluck('status', 'id');
    $free = collect($plan['classes'])->pluck('free', 'name');

    expect([$status[$ev['seats'][0]], $status[$ev['seats'][1]], $status[$ev['seats'][2]]])->toBe(['unpaid', 'paid', 'free'])
        ->and($free['VIP'])->toBe(1)->and($free['Reguler'])->toBe(3)
        ->and($plan['unpaid'])->toBe(['count' => 2, 'amount' => 400000])
        ->and($plan['bookings'])->toHaveCount(3);
});

it('lists orders searched, filtered and paged by the server', function () {
    $ev = boxEvent();
    boxUser('u-loket', 'Kasir');
    $token = loginAs(officeUser('u-loket'));
    $url = "/api/v1/event/events/{$ev['id']}/bookings";
    $this->withToken($token)->postJson($url, booking([$ev['seats'][0]], ['name' => 'Sari', 'phone' => '081299990000']));
    $this->withToken($token)->postJson($url, booking([$ev['seats'][1]], ['name' => 'Andi', 'payment' => ['method' => 'cash']]));
    $names = fn (string $q) => collect($this->withToken($token)->getJson("$url?$q")->assertOk()->json('data'))->pluck('name')->sort()->values()->all();

    expect($names(''))->toBe(['Andi', 'Sari'])
        ->and($names('status=belum'))->toBe(['Sari'])
        ->and($names('method=cash'))->toBe(['Andi'])
        ->and($names('q=sari&kolom=nama'))->toBe(['Sari'])
        ->and($names('q=1&kolom=kursi'))->toBe(['Sari'])
        ->and($names('q=6281299'))->toBe(['Sari']);
    $this->withToken($token)->getJson("$url?perPage=1&page=2")->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('meta.total', 2)->assertJsonPath('meta.page', 2);
    $this->withToken($token)->getJson("$url?perPage=1&page=99")->assertJsonPath('meta.page', 2);
    $this->withToken($token)->getJson("$url?perPage=101")->assertStatus(422);

    $this->withToken($token)->postJson($url, booking([], ['name' => 'Rani', 'general' => [['class_id' => $ev['reg'], 'qty' => 1]]]))->assertStatus(201);
    expect($names('category=vip'))->toBe(['Andi', 'Sari'])
        ->and($names('category=regular'))->toBe(['Rani'])
        ->and($names('category=regular%2B'))->toBe([]);
    $this->withToken($token)->getJson($url)->assertJsonPath('meta.categories', [['key' => 'vip', 'name' => 'VIP', 'tickets' => 2, 'arrived' => 0], ['key' => 'regular', 'name' => 'Regular', 'tickets' => 1, 'arrived' => 0]]);

    $andi = collect($this->withToken($token)->getJson($url)->json('data'))->firstWhere('name', 'Andi')['id'];
    $ticket = $this->withToken($token)->getJson("/api/v1/event/bookings/$andi/tickets")->assertOk()->json('data.0.id');
    app(EventRecords::class)->addCheckin(['ticket_id' => $ticket], 'Uji');
    $this->withToken($token)->getJson("$url?q=andi&kolom=nama")->assertJsonPath('data.0.arrived', 1)->assertJsonPath('meta.categories.0.arrived', 1);

    // a cancelled booking leaves the list and is found only by asking for it
    $sari = collect($this->withToken($token)->getJson($url)->json('data'))->firstWhere('name', 'Sari')['id'];
    $this->withToken($token)->postJson("/api/v1/event/bookings/$sari/cancel", ['reason' => 'batal'])->assertOk();
    expect($names(''))->toBe(['Andi', 'Rani'])->and($names('status=batal'))->toBe(['Sari']);
});

it('marks guests of a paid order as arrived, once per person', function () {
    $ev = boxEvent();
    boxUser('u-loket', 'Kasir');
    $token = loginAs(officeUser('u-loket'));
    $url = "/api/v1/event/events/{$ev['id']}/bookings";
    $unpaid = $this->withToken($token)->postJson($url, booking([$ev['seats'][1]]))->assertCreated()->json('data.id');
    $this->withToken($token)->postJson("/api/v1/event/bookings/$unpaid/arrivals", ['arrived' => 1])->assertStatus(409);

    $paid = $this->withToken($token)->postJson($url, booking([$ev['seats'][0], $ev['seats'][2]], ['payment' => ['method' => 'cash']]))->assertCreated()->json('data.id');
    $masuk = "/api/v1/event/bookings/$paid/arrivals";
    $this->withToken($token)->postJson($masuk, ['arrived' => 1])->assertOk()->assertJsonPath('data.arrived', 1)->assertJsonPath('data.tickets', 2);
    $this->withToken($token)->postJson($masuk, ['arrived' => 1])->assertOk()->assertJsonPath('data.arrived', 1);
    $this->withToken($token)->postJson($masuk, ['arrived' => 3])->assertStatus(422);
    $this->withToken($token)->postJson($masuk, ['arrived' => 2])->assertOk()->assertJsonPath('data.arrived', 2);
    $this->withToken($token)->getJson("$url?status=lunas")->assertJsonPath('data.0.arrived', 2)->assertJsonPath('data.0.tickets', 2);
    $plan = collect($this->withToken($token)->getJson("/api/v1/event/events/{$ev['id']}/seat-map")->json('data.bookings'))->firstWhere('id', $paid);
    expect($plan['arrived'])->toBe(2)->and($plan['tickets'])->toBe(2);
});

it('opens the chairs of guests who went home, and takes them back while free', function () {
    $ev = boxEvent();
    boxUser('u-bos', 'Manajemen');
    $token = loginAs(officeUser('u-bos'));
    $url = "/api/v1/event/events/{$ev['id']}/bookings";
    $post = fn (string $path, array $body) => $this->withToken($token)->postJson("/api/v1/event/bookings/$path", $body);
    $plan = fn () => $this->withToken($token)->getJson("/api/v1/event/events/{$ev['id']}/seat-map")->json('data');
    $free = fn (string $class) => collect($plan()['classes'])->firstWhere('id', $ev[$class])['free'];
    [$a, $b, $c] = $ev['seats'];
    $cash = ['payment' => ['method' => 'cash']];

    $id = $this->withToken($token)->postJson($url, booking([$a, $b], $cash + ['general' => [['class_id' => $ev['reg'], 'qty' => 5]],
        'extra' => [['class_id' => $ev['vip'], 'qty' => 1, 'price' => 0, 'note' => 'Meja 31', 'meja' => '31', 'floor' => '1']]]))->assertCreated()->json('data.id');
    // nobody has come yet, so nobody can go home
    $post("$id/departures", ['key' => 'x', 'seat_ids' => [$a]])->assertStatus(409)->assertJsonPath('error.code', 'guests_changed');
    $post("$id/arrivals", ['arrived' => 8])->assertOk();
    expect($free('reg'))->toBe(0)->and($free('vip'))->toBe(1);
    $line = $this->withToken($token)->getJson("/api/v1/event/bookings/$id/departures")->assertOk()
        ->assertJsonCount(2, 'data.leave.seats')->assertJsonPath('data.leave.standing', 5)->assertJsonPath('data.back.standing', 0)->json('data.leave.extras.0.line');

    $gone = ['key' => 'p1', 'seat_ids' => [$a], 'standing' => 2, 'extras' => [$line]];
    $post("$id/departures", $gone)->assertOk()->assertJsonPath('data.left', 4)->assertJsonPath('data.tickets', 8);
    $post("$id/departures", $gone)->assertOk()->assertJsonPath('data.left', 4); // pressed twice
    expect($free('reg'))->toBe(2)->and($free('vip'))->toBe(2)->and(seatStatus($ev['id'], $a))->toBe('available');
    $row = collect($plan()['bookings'])->firstWhere('id', $id);
    expect($row['arrived'])->toBe(8)->and($row['left'])->toBe(4)->and($row['extras'])->toBe([]);
    $this->withToken($token)->getJson($url)->assertJsonPath('data.0.arrived', 8)->assertJsonPath('data.0.total', 875000);
    expect(collect($this->withToken($token)->getJson($url)->json('data.0.seats'))->where('left', true)->pluck('label')->all())->toBe(['1']);

    // what they gave up cannot be moved, sold back or refunded behind the next guest
    $post("$id/move", ['moves' => [['from' => $a, 'to' => $c]]])->assertStatus(409)->assertJsonPath('error.code', 'guests_left');
    $post("$id/seats/remove", ['key' => 'r', 'reason' => 'x', 'seat_ids' => [$a]])->assertStatus(409)->assertJsonPath('error.code', 'guests_left');
    $post("$id/void", ['reason' => 'x'])->assertStatus(409)->assertJsonPath('error.code', 'guests_left');
    $post("$id/arrivals/undo", ['arrived' => 0])->assertOk()->assertJsonPath('data.arrived', 4);
    $post("$id/arrivals", ['arrived' => 8])->assertOk()->assertJsonPath('data.arrived', 8);

    // the next guests take the chair; the first ones can only come back to what is free
    $next = $this->withToken($token)->postJson($url, booking([$a], $cash + ['name' => 'Sari', 'general' => [['class_id' => $ev['reg'], 'qty' => 1]]]))->assertCreated()->json('data.id');
    $post("$id/departures/undo", ['key' => 'b1', 'seat_ids' => [$a]])->assertStatus(409)->assertJsonPath('error.code', 'seat_taken');
    $post("$id/departures/undo", ['key' => 'b2', 'standing' => 2])->assertStatus(409)->assertJsonPath('error.code', 'quota');
    $post("$id/departures/undo", ['key' => 'b3', 'standing' => 1, 'extras' => [$line]])->assertOk()->assertJsonPath('data.left', 2);
    expect($free('reg'))->toBe(0)->and(collect($plan()['objects'])->firstWhere('id', $a)['order_id'])->toBe($next);

    // and that guest goes home too: the first ones have their chair back
    $post("$next/arrivals", ['arrived' => 2])->assertOk();
    $post("$next/departures", ['key' => 'p2', 'seat_ids' => [$a], 'standing' => 1])->assertOk();
    $post("$id/departures/undo", ['key' => 'b4', 'seat_ids' => [$a], 'standing' => 1])->assertOk()->assertJsonPath('data.left', 0);
    $seat = collect($plan()['objects'])->firstWhere('id', $a);
    expect($seat['status'])->toBe('checked_in')->and($seat['order_id'])->toBe($id)->and($free('reg'))->toBe(0)->and($free('vip'))->toBe(1);
    $post("$next/departures/undo", ['key' => 'b5', 'seat_ids' => [$a]])->assertStatus(409)->assertJsonPath('error.code', 'seat_taken');
});

it('lets Manajemen put right a payment, a price, and remove an order', function () {
    $ev = boxEvent();
    boxUser('u-loket', 'Kasir');
    boxUser('u-bos', 'Manajemen');
    $kasir = loginAs(officeUser('u-loket'));
    $url = "/api/v1/event/events/{$ev['id']}/bookings";
    $order = $this->withToken($kasir)->postJson($url, booking([$ev['seats'][0]], ['key' => 'k-fix', 'payment' => ['method' => 'cash']]))->assertCreated()->json('data');
    $fix = "/api/v1/event/bookings/{$order['id']}/corrections";
    $this->withToken($kasir)->postJson($fix, ['reason' => 'salah', 'remove' => true])->assertStatus(403);

    $this->app['auth']->forgetGuards();
    $bos = loginAs(officeUser('u-bos'));
    $this->app['auth']->forgetGuards();
    $method = $this->withToken($bos)->postJson($fix, ['reason' => 'salah metode', 'payment' => ['key' => 'k-fix', 'method' => 'qris_bri', 'amount' => 250000]])
        ->assertOk()->assertJsonPath('data.payment_status', 'Paid')->assertJsonPath('data.payments.1.method', 'qris_bri');
    $key = $method->json('data.payments.1.key');
    $this->withToken($bos)->postJson($fix, ['reason' => 'ternyata DP', 'payment' => ['key' => $key, 'method' => 'qris_bri', 'amount' => 100000]])
        ->assertOk()->assertJsonPath('data.payment_status', 'Pending');
    $this->withToken($bos)->postJson($fix, ['reason' => 'x', 'total' => 90000])->assertStatus(422);
    $this->withToken($bos)->postJson($fix, ['reason' => 'harga teman', 'total' => 100000])->assertOk()
        ->assertJsonPath('data.payment_status', 'Paid')->assertJsonPath('data.total', 100000)->assertJsonPath('data.items.0.price', 100000);
    $this->withToken($bos)->postJson($fix, ['reason' => 'dobel', 'remove' => true])->assertOk()->assertJsonPath('data.payment_status', 'Failed');
    expect(seatStatus($ev['id'], $ev['seats'][0]))->toBe('available');
    $live = collect(Modules::db('event')->select(evSql('SELECT status FROM tickets WHERE order_item_id = ?'), [$order['id']]))->where('status', '!=', 'Cancelled');
    expect($live)->toHaveCount(0);
});

it('adds up the recap per method to exactly what was received', function () {
    $ev = boxEvent();
    boxUser('u-loket', 'Kasir');
    $token = loginAs(officeUser('u-loket'));
    $url = "/api/v1/event/events/{$ev['id']}/bookings";
    $this->withToken($token)->postJson($url, booking([$ev['seats'][0]], ['payment' => ['method' => 'cash'], 'ticket_only' => true]));
    $this->withToken($token)->postJson($url, booking([$ev['seats'][1]], ['payment' => ['method' => 'compliment', 'approver' => 'O', 'reason' => 'band']]));
    $this->withToken($token)->postJson($url, booking([$ev['seats'][2]], ['name' => '=HYPERLINK("x")']));
    $this->withToken($token)->postJson($url, booking([], ['general' => [['class_id' => $ev['reg'], 'qty' => 2]], 'payment' => ['method' => 'qris_bri']]));

    $s = $this->withToken($token)->getJson('/api/v1/event/ticket-recap?event_id='.$ev['id'])->assertOk()->json('data.summary');
    expect($s['total'])->toBe(['count' => 3, 'tickets' => 4, 'amount' => 400000])
        ->and(array_sum(array_column($s['methods'], 'amount')))->toBe(400000)
        ->and(array_sum(array_column($s['classes'], 'amount')))->toBe(400000)
        ->and($s['ticket_only']['amount'])->toBe(250000)->and($s['compliment']['count'])->toBe(1)
        ->and($s['unpaid'])->toBe(['count' => 1, 'amount' => 250000]);
    $this->withToken($token)->getJson('/api/v1/event/ticket-recap?event_id='.$ev['id'].'&dari=2099-01-01')->assertJsonPath('data.summary.total.count', 0);
    $csv = $this->withToken($token)->get('/api/v1/event/ticket-recap.csv?event_id='.$ev['id'])->assertOk()->streamedContent();
    expect(substr_count($csv, "\n"))->toBe(4)->and($csv)->toContain('qris_bri');
});

it('refuses a void from the cashier', function () {
    $ev = boxEvent();
    boxUser('u-loket', 'Kasir');
    $by = ['id' => 'u-loket', 'name' => 'Loket'];
    $id = app(BoxOffice::class)->book($ev['id'], booking([$ev['seats'][0]], ['payment' => ['method' => 'cash']]), $by)['id'];

    $this->withToken(loginAs(officeUser('u-loket')))->postJson("/api/v1/event/bookings/$id/void", ['reason' => 'x'])
        ->assertStatus(403)->assertJsonPath('error.code', 'role_not_allowed');
});

it('lets Finance void a payment, and never pays it again by replay', function () {
    $ev = boxEvent();
    boxUser('u-uang', '', false);
    Modules::db('account')->insert("REPLACE INTO grants (user_id,module,access) VALUES ('u-uang','finance',1)");
    $box = app(BoxOffice::class);
    $by = ['id' => 'u-loket', 'name' => 'Loket'];
    $id = $box->book($ev['id'], booking([$ev['seats'][0]]), $by)['id'];
    $box->pay($id, ['key' => 'p1', 'method' => 'cash'], $by);

    $this->withToken(loginAs(officeUser('u-uang')))->postJson("/api/v1/event/bookings/$id/void", ['reason' => 'salah metode'])->assertOk()
        ->assertJsonPath('data.payment_status', 'Pending')->assertJsonPath('data.payments.0.void.reason', 'salah metode');

    $sold = Modules::db('event')->selectOne(evSql('SELECT sold FROM ticket_classes WHERE id = ?'), [$ev['vip']])->sold;
    expect(seatStatus($ev['id'], $ev['seats'][0]))->toBe('held')->and((int) $sold)->toBe(0)
        ->and(fn () => $box->pay($id, ['key' => 'p1', 'method' => 'cash'], $by))->toThrow(BoxOfficeError::class, 'sudah pernah dibatalkan')
        ->and($box->pay($id, ['key' => 'p2', 'method' => 'edc_bca'], $by)['payment_status'])->toBe('Paid');
});

it('lets the Reservasi crew do everything at the counter without the Event module', function () {
    $ev = boxEvent();
    boxUser('u-resv', 'Reservasi', false);
    Modules::db('account')->insert("REPLACE INTO grants (user_id,module,access) VALUES ('u-resv','reservasi',1)");
    $token = loginAs(officeUser('u-resv'));
    $event = "/api/v1/event/events/{$ev['id']}";

    $order = $this->withToken($token)->postJson("$event/bookings", booking([$ev['seats'][0]], ['payment' => ['method' => 'cash']]))->assertCreated()->json('data');
    $this->withToken($token)->getJson('/api/v1/event/ticketed-events')->assertOk()->assertJsonFragment(['id' => $ev['id'], 'title' => 'Uji Loket']);
    $this->withToken($token)->postJson("/api/v1/event/bookings/{$order['id']}/arrivals", ['arrived' => 1])->assertOk()->assertJsonPath('data.arrived', 1);
    $lock = fn (bool $on) => $this->withToken($token)->postJson("$event/seat-locks", ['seat_ids' => [$ev['seats'][1]], 'locked' => $on, 'reason' => 'x']);
    $lock(true)->assertOk();
    expect(seatStatus($ev['id'], $ev['seats'][1]))->toBe('held');
    $lock(false)->assertOk();
    expect(seatStatus($ev['id'], $ev['seats'][1]))->toBe('available');
    $proof = $this->withToken($token)->postJson("/api/v1/event/bookings/{$order['id']}/proofs", ['dataBase64' => base64_encode('gambar uji'), 'fileName' => 'bukti.png', 'mimeType' => 'image/png'])->assertCreated()->json('data.proofs.0.key');
    $this->withToken($token)->deleteJson("/api/v1/event/bookings/{$order['id']}/proofs/$proof")->assertOk();
    @unlink(app(EventFiles::class)->path($proof));

    // prices, the plan and the money recap stay with Event and Finance
    $this->withToken($token)->putJson("$event/promos", ['promos' => []])->assertStatus(403);
    $this->withToken($token)->postJson("$event/seat-map/template")->assertStatus(403);
    $this->withToken($token)->putJson("$event/seat-map", ['version' => 'x', 'objects' => []])->assertStatus(403);
    $this->withToken($token)->getJson('/api/v1/event/ticket-recap')->assertStatus(403);
    $this->withToken($token)->postJson('/api/v1/event/refunds/x/approve')->assertStatus(403);
    expect(app(BoxOffice::class)->role('u-resv'))->toBe('kasir');
});

it('refuses every ticket write from a Reservasi role that may only look', function (string $role, int $level) {
    $ev = boxEvent();
    boxUser('u-lihat', '', false);
    Modules::db('account')->insert("REPLACE INTO grants (user_id,module,access) VALUES ('u-lihat','reservasi',1)");
    $state = app(ReservasiState::class);
    $before = $state->readMaster() ?? [];
    $state->saveMasterRaw([...$before, 'users' => [['id' => 'u-lihat', 'name' => 'Uji u-lihat', 'role' => $role]], 'perms' => ['input' => [$role => $level]]]);
    try {
        $token = loginAs(officeUser('u-lihat'));
        $this->withToken($token)->getJson("/api/v1/event/events/{$ev['id']}/seat-map")->assertOk();
        $this->withToken($token)->postJson("/api/v1/event/events/{$ev['id']}/bookings", booking([$ev['seats'][0]]))->assertStatus(403)->assertJsonPath('error.code', 'role_not_allowed');
        $this->withToken($token)->postJson("/api/v1/event/events/{$ev['id']}/seat-locks", ['seat_ids' => [$ev['seats'][0]], 'locked' => true, 'reason' => 'x'])->assertStatus(403);
        foreach (['payments', 'cancel', 'move', 'seats', 'exchange', 'contact', 'refunds', 'proofs', 'arrivals', 'arrivals/undo', 'departures', 'departures/undo', 'seats/undo', 'restore', 'extras/table', 'seats/remove', 'corrections', 'void'] as $path) {
            $this->withToken($token)->postJson("/api/v1/event/bookings/x/$path")->assertStatus(403);
        }
        $this->withToken($token)->deleteJson('/api/v1/event/bookings/x/proofs/k')->assertStatus(403);
    } finally {
        $state->saveMasterRaw($before);
    }
})->with([['viewer', 2], ['cashier', 0], ['host', 1]]);

it('sorts the whole order list before paging it', function () {
    $ev = boxEvent();
    boxUser('u-urut', 'Kasir');
    $token = loginAs(officeUser('u-urut'));
    foreach (['Citra', 'Andi', 'Budi'] as $i => $name) {
        $this->withToken($token)->postJson("/api/v1/event/events/{$ev['id']}/bookings", booking([$ev['seats'][$i]], ['name' => $name]))->assertCreated();
    }
    $url = "/api/v1/event/events/{$ev['id']}/bookings?perPage=2";

    $this->withToken($token)->getJson("{$url}&sort=name")->assertOk()
        ->assertJsonPath('data.0.name', 'Andi')->assertJsonPath('data.1.name', 'Budi')->assertJsonPath('meta.total', 3);
    $this->withToken($token)->getJson("{$url}&sort=name&page=2")->assertJsonPath('data.0.name', 'Citra');
    $this->withToken($token)->getJson("{$url}&sort=seats&dir=desc")->assertJsonPath('data.0.name', 'Budi');
    $this->withToken($token)->getJson("{$url}&sort=phone_secret")->assertStatus(422);
});

/** The plan of an event as the editor sends it back. */
function editable($test, string $token, string $eventId): array
{
    $plan = $test->withToken($token)->getJson("/api/v1/event/events/{$eventId}/seat-map")->assertOk()->json('data');

    return [$plan['version'], $plan['objects']];
}

it('saves an edited plan: adds, moves and removes, and the class quota follows', function () {
    $ev = boxEvent();
    boxUser('u-edit', 'Event');
    $token = loginAs(officeUser('u-edit'));
    [$version, $objects] = editable($this, $token, $ev['id']);
    $url = "/api/v1/event/events/{$ev['id']}/seat-map";

    $objects[0]['x'] = 500;
    array_pop($objects);
    $objects[] = ['kind' => 'seat', 'shape' => 'circle', 'label' => '9', 'meja' => '31', 'area' => '', 'floor' => '1', 'class_id' => $ev['vip'], 'x' => 10, 'y' => 10, 'w' => 44, 'h' => 44];
    $objects[] = ['kind' => 'seat', 'shape' => 'circle', 'label' => '10', 'meja' => '31', 'area' => '', 'floor' => '1', 'class_id' => $ev['vip'], 'x' => 90, 'y' => 10, 'w' => 44, 'h' => 44];
    $this->withToken($token)->putJson($url, ['version' => $version, 'objects' => $objects])->assertOk()
        ->assertJsonPath('data.added', 2)->assertJsonPath('data.removed', 1);

    $vip = collect($this->withToken($token)->getJson($url)->json('data.classes'))->firstWhere('id', $ev['vip']);
    expect($vip['total'])->toBe(4)->and($vip['free'])->toBe(4)
        ->and((int) app(EventRecords::class)->find('ticket-classes', $ev['vip'])['record']['quota'])->toBe(4);
    // the old version is now stale
    $this->withToken($token)->putJson($url, ['version' => $version, 'objects' => $objects])->assertStatus(409)->assertJsonPath('error.code', 'stale_layout');
});

it('never removes or renumbers a taken seat, and refuses a number used twice', function () {
    $ev = boxEvent();
    boxUser('u-jaga', 'Event');
    $token = loginAs(officeUser('u-jaga'));
    $this->withToken($token)->postJson("/api/v1/event/events/{$ev['id']}/bookings", booking([$ev['seats'][0]]))->assertCreated();
    [$version, $objects] = editable($this, $token, $ev['id']);
    $url = "/api/v1/event/events/{$ev['id']}/seat-map";
    $put = fn (array $o) => $this->withToken($token)->putJson($url, ['version' => $version, 'objects' => array_values($o)]);
    $i = array_search($ev['seats'][0], array_column($objects, 'id'), true);
    $free = array_search($ev['seats'][1], array_column($objects, 'id'), true);

    $gone = $objects;
    unset($gone[$i]);
    $put($gone)->assertStatus(409)->assertJsonPath('error.code', 'seat_in_use');
    $renamed = $objects;
    $renamed[$i]['label'] = '99';
    $put($renamed)->assertStatus(409)->assertJsonPath('error.code', 'seat_in_use');
    $double = $objects;
    $double[$free]['label'] = $objects[$i]['label'];
    $put($double)->assertStatus(422)->assertJsonPath('error.code', 'duplicate_number');
    $moved = $objects;
    $moved[$i]['x'] = 300;
    $put($moved)->assertOk()->assertJsonPath('data.changed', 1);
    expect(seatStatus($ev['id'], $ev['seats'][0]))->not->toBe('available');
});

it('keeps a plan as a template that later changes do not touch', function () {
    $from = boxEvent();
    $to = boxEvent();
    foreach ($to['seats'] as $id) {
        Modules::db('event')->delete('DELETE FROM seats WHERE id = ?', [$id]);
    }
    boxUser('u-tpl', 'Event');
    $token = loginAs(officeUser('u-tpl'));

    $id = $this->withToken($token)->postJson('/api/v1/event/seat-templates', ['name' => 'Malam VIP', 'event_id' => $from['id']])->assertCreated()->json('data.id');
    $this->withToken($token)->postJson('/api/v1/event/seat-templates', ['name' => 'malam vip', 'event_id' => $from['id']])->assertStatus(409);
    $list = collect($this->withToken($token)->getJson('/api/v1/event/seat-templates')->assertOk()->json('data'));
    expect($list->firstWhere('id', 'house')['builtin'])->toBeTrue()->and($list->firstWhere('id', $id)['seats'])->toBe(3);

    $apply = "/api/v1/event/events/{$to['id']}/seat-map/template";
    $this->withToken($token)->postJson($apply, ['template_id' => $id])->assertCreated()->assertJsonPath('data.seats', 3);
    $this->withToken($token)->postJson($apply, ['template_id' => $id])->assertStatus(409)->assertJsonPath('error.code', 'layout_exists');
    $this->withToken($token)->postJson($apply, ['template_id' => $id, 'replace' => true])->assertCreated();

    [$version, $objects] = editable($this, $token, $to['id']);
    expect(array_column($objects, 'class_id'))->not->toContain($from['vip']);
    array_pop($objects);
    $this->withToken($token)->putJson("/api/v1/event/events/{$to['id']}/seat-map", ['version' => $version, 'objects' => $objects])->assertOk();
    $list = collect($this->withToken($token)->getJson('/api/v1/event/seat-templates')->json('data'));
    expect($list->firstWhere('id', $id)['seats'])->toBe(3)
        ->and(app(TicketShop::class)->seatMap($from['id']))->toHaveCount(3);

    $this->withToken($token)->deleteJson("/api/v1/event/seat-templates/{$id}")->assertOk();
    $this->withToken($token)->deleteJson('/api/v1/event/seat-templates/house')->assertStatus(404);
});

it('will not swap the plan once a seat is taken', function () {
    $ev = boxEvent();
    boxUser('u-swap', 'Event');
    $token = loginAs(officeUser('u-swap'));
    $this->withToken($token)->postJson("/api/v1/event/events/{$ev['id']}/bookings", booking([$ev['seats'][2]]))->assertCreated();

    $this->withToken($token)->postJson("/api/v1/event/events/{$ev['id']}/seat-map/template", ['replace' => true])
        ->assertStatus(409)->assertJsonPath('error.code', 'seat_in_use');
});

it('keeps the cashier out of the plan editor and the templates', function () {
    $ev = boxEvent();
    boxUser('u-kas2', 'Kasir');
    $token = loginAs(officeUser('u-kas2'));
    [$version, $objects] = editable($this, $token, $ev['id']);

    $this->withToken($token)->putJson("/api/v1/event/events/{$ev['id']}/seat-map", ['version' => $version, 'objects' => $objects])->assertStatus(403);
    $this->withToken($token)->postJson('/api/v1/event/seat-templates', ['name' => 'x', 'event_id' => $ev['id']])->assertStatus(403);
});

it('saves the house plan back unchanged as no change at all', function () {
    $ev = boxEvent();
    foreach ($ev['seats'] as $id) {
        Modules::db('event')->delete('DELETE FROM seats WHERE id = ?', [$id]);
    }
    boxUser('u-rumah', 'Event');
    $token = loginAs(officeUser('u-rumah'));
    $this->withToken($token)->postJson("/api/v1/event/events/{$ev['id']}/seat-map/template")->assertCreated();
    [$version, $objects] = editable($this, $token, $ev['id']);

    $this->withToken($token)->putJson("/api/v1/event/events/{$ev['id']}/seat-map", ['version' => $version, 'objects' => $objects])->assertOk()
        ->assertJsonPath('data.changed', 0)->assertJsonPath('data.added', 0)->assertJsonPath('data.removed', 0)
        ->assertJsonPath('data.version', $version);
});

it('turns a seat red from the door scan, and back when the scan is taken back', function () {
    $ev = boxEvent();
    boxUser('u-pintu', 'Event');
    $token = loginAs(officeUser('u-pintu'));
    $order = $this->withToken($token)->postJson("/api/v1/event/events/{$ev['id']}/bookings",
        booking([$ev['seats'][0]], ['payment' => ['method' => 'cash']]))->assertCreated()->json('data.id');
    $ticket = app(EventState::class)->emsRows('tickets', ['order_item_id' => $order])[0]['id'];
    $status = fn () => collect($this->withToken($token)->getJson("/api/v1/event/events/{$ev['id']}/seat-map")->json('data.objects'))
        ->firstWhere('id', $ev['seats'][0])['status'];

    $in = $this->withToken($token)->postJson('/api/v1/event/checkins', ['ticket_id' => $ticket, 'result' => 'Valid'])->assertSuccessful()->json('data.id');
    expect($status())->toBe('checked_in');
    $this->travel(2)->seconds();
    $this->withToken($token)->postJson('/api/v1/event/checkins', ['batalDari' => $in, 'ticket_id' => $ticket, 'checked_in_at' => '2099-01-01T00:00:00.000Z'])->assertSuccessful();
    expect($status())->toBe('paid');
});

it('moves a guest to a free seat of the same class, paid or not', function () {
    $ev = boxEvent();
    boxUser('u-pindah', 'Kasir');
    $token = loginAs(officeUser('u-pindah'));
    [$a, $b, $c] = $ev['seats'];
    $url = "/api/v1/event/events/{$ev['id']}/bookings";
    $paid = $this->withToken($token)->postJson($url, booking([$a], ['payment' => ['method' => 'cash']]))->assertCreated()->json('data.id');
    $unpaid = $this->withToken($token)->postJson($url, booking([$b]))->assertCreated()->json('data.id');
    $move = fn (string $order, string $from, string $to) => $this->withToken($token)->postJson("/api/v1/event/bookings/{$order}/move", ['moves' => [['from' => $from, 'to' => $to]]]);

    $move($paid, $a, $b)->assertStatus(409)->assertJsonPath('error.code', 'seat_taken');
    $move($paid, $b, $c)->assertStatus(422)->assertJsonPath('error.code', 'unknown_seat');
    $move($paid, $a, $c)->assertOk()->assertJsonPath('data.items.0.seat_id', $c);
    expect(app(EventState::class)->emsRows('tickets', ['order_item_id' => $paid])[0]['seat_id'])->toBe($c);
    $move($unpaid, $b, $a)->assertOk();
    expect(seatStatus($ev['id'], $b))->toBe('available')->and(seatStatus($ev['id'], $a))->not->toBe('available')
        ->and(seatStatus($ev['id'], $c))->not->toBe('available');
});

it('moves several seats together, or none of them', function () {
    $ev = boxEvent();
    boxUser('u-banyak', 'Kasir');
    $token = loginAs(officeUser('u-banyak'));
    [$a, $b, $c] = $ev['seats'];
    $d = app(EventRecords::class)->create('seats', ['event_id' => $ev['id'], 'ticket_class_id' => $ev['vip'], 'tier' => 'VIP', 'kind' => 'seat',
        'table_no' => '4', 'seat_no' => '4', 'meja' => '31', 'floor' => '1', 'capacity' => 1, 'status' => 'Available'], ['id' => 'u-uji', 'name' => 'Uji'])['record']['id'];
    $url = "/api/v1/event/events/{$ev['id']}/bookings";
    $paid = $this->withToken($token)->postJson($url, booking([$a, $b], ['payment' => ['method' => 'cash']]))->assertCreated()->json('data.id');
    $move = fn (array $moves) => $this->withToken($token)->postJson("/api/v1/event/bookings/{$paid}/move", ['moves' => $moves]);

    // the second target is one of the guest's own seats, still taken
    $move([['from' => $a, 'to' => $c], ['from' => $b, 'to' => $b]])->assertStatus(409);
    expect(seatStatus($ev['id'], $c))->toBe('available')->and(seatStatus($ev['id'], $a))->not->toBe('available');
    $move([['from' => $a, 'to' => $c], ['from' => $b, 'to' => $c]])->assertStatus(422);

    $move([['from' => $a, 'to' => $c], ['from' => $b, 'to' => $d]])->assertOk();
    expect(seatStatus($ev['id'], $a))->toBe('available')->and(seatStatus($ev['id'], $b))->toBe('available')
        ->and(seatStatus($ev['id'], $c))->not->toBe('available')->and(seatStatus($ev['id'], $d))->not->toBe('available');
});

it('refunds a paid order at once, only when Manajemen approves', function () {
    $ev = boxEvent();
    boxUser('u-loket', 'Kasir');
    boxUser('u-bos', 'Manajemen');
    [$a, $b] = $ev['seats'];
    $token = loginAs(officeUser('u-loket'));
    $url = "/api/v1/event/events/{$ev['id']}/bookings";
    $id = $this->withToken($token)->postJson($url, booking([$a, $b], ['email' => 'Tamu@Contoh.test', 'payment' => ['method' => 'cash']]))->assertCreated()
        ->assertJsonPath('data.email', 'tamu@contoh.test')->json('data.id');
    $this->withToken($token)->getJson("/api/v1/event/bookings/{$id}/tickets")->assertOk()->assertJsonCount(2, 'data')->assertJsonPath('data.0.class', 'VIP');

    $ask = fn (array $body) => $this->withToken($token)->postJson("/api/v1/event/bookings/{$id}/refunds", $body + ['method' => 'transfer_uob', 'reason' => 'batal datang']);
    $ask(['amount' => 500001])->assertStatus(422)->assertJsonPath('error.code', 'bad_amount');
    $ask(['amount' => 400000, 'method' => 'compliment'])->assertStatus(422);
    $ref = $ask(['amount' => 400000])->assertCreated()->json('data.id');
    $ask(['amount' => 100000])->assertStatus(409)->assertJsonPath('error.code', 'refund_exists');
    $this->withToken($token)->postJson("/api/v1/event/refunds/{$ref}/approve")->assertStatus(403);
    $this->withToken($token)->getJson("$url")->assertOk()->assertJsonPath('data.0.refund.status', 'Pending')->assertJsonPath('data.0.status', 'Paid');
    expect(seatStatus($ev['id'], $a))->not->toBe('available');

    $this->app['auth']->forgetGuards();
    $boss = loginAs(officeUser('u-bos'));
    app('auth')->forgetGuards();
    $this->app['auth']->forgetGuards();
    $approve = fn () => $this->withToken($boss)->postJson("/api/v1/event/refunds/{$ref}/approve");
    $approve()->assertOk()->assertJsonPath('data.payment_status', 'Refunded')->assertJsonPath('data.refund.amount', 400000);
    $approve()->assertStatus(409)->assertJsonPath('error.code', 'already_refunded');
    expect(seatStatus($ev['id'], $a))->toBe('available')->and(seatStatus($ev['id'], $b))->toBe('available')
        ->and((int) app(EventState::class)->emsRow('ticketClasses', $ev['vip'])['sold'])->toBe(0);
    $this->withToken($boss)->getJson("/api/v1/event/bookings/{$id}/tickets")->assertOk()->assertJsonCount(0, 'data');

    $this->withToken($boss)->getJson("/api/v1/event/ticket-recap?event_id={$ev['id']}")->assertOk()
        ->assertJsonPath('data.summary.total.amount', 500000)->assertJsonPath('data.summary.refund.amount', 400000)
        ->assertJsonPath('data.summary.net', 100000);
});

it('returns a DP through a refund, and holds payment while it is being decided', function () {
    $ev = boxEvent();
    boxUser('u-bos2', 'Manajemen');
    $token = loginAs(officeUser('u-bos2'));
    [$a] = $ev['seats'];
    $url = "/api/v1/event/events/{$ev['id']}/bookings";
    $id = $this->withToken($token)->postJson($url, booking([$a], ['payment' => ['method' => 'cash', 'amount' => 100000]]))->assertCreated()->json('data.id');
    $ref = $this->withToken($token)->postJson("/api/v1/event/bookings/{$id}/refunds", ['amount' => 100000, 'method' => 'cash', 'reason' => 'sakit'])->assertCreated()->json('data.id');
    $this->withToken($token)->postJson("/api/v1/event/bookings/{$id}/payments", ['key' => 'k-lunas', 'method' => 'cash'])->assertStatus(409)->assertJsonPath('error.code', 'refund_pending');
    $this->withToken($token)->postJson("/api/v1/event/bookings/{$id}/cancel", ['reason' => 'x', 'forfeit' => true])->assertStatus(409)->assertJsonPath('error.code', 'refund_pending');

    $this->withToken($token)->postJson("/api/v1/event/refunds/{$ref}/approve")->assertOk()->assertJsonPath('data.payment_status', 'Refunded');
    expect(seatStatus($ev['id'], $a))->toBe('available');
    $this->withToken($token)->getJson("/api/v1/event/ticket-recap?event_id={$ev['id']}")->assertOk()->assertJsonPath('data.summary.net', 0);
});

it('closes the floors of a ticketed night to table reservations', function () {
    $ev = boxEvent(); // 19:00 WIB, seats on floor 1
    boxUser('u-meja', 'Reservasi', false);
    Modules::db('account')->insert("REPLACE INTO grants (user_id,module,access) VALUES ('u-meja','reservasi',1)");
    $token = loginAs(officeUser('u-meja'));
    $post = fn (string $time, string $table, string $date = '2031-07-10') => $this->withToken($token)->postJson('/api/v1/reservasi/reservations',
        ['name' => 'Tamu', 'phone' => '0812', 'date' => $date, 'time' => $time, 'pax' => 2, 'table' => $table, 'status' => 'Confirmed']);

    $post('19:00', '11')->assertStatus(422);
    $post('16:00', '12, M1')->assertStatus(422);
    $post('15:00', '13')->assertStatus(201);
    $post('19:00', 'M1')->assertStatus(201);
    $post('19:00', '11', '2031-07-11')->assertStatus(201);
    $this->withToken($token)->getJson('/api/v1/reservasi/event-closures?date=2031-07-10')->assertOk()
        ->assertJsonPath('data.0.from', '16:00')->assertJsonPath('data.0.floors', [1]);

    $ours = collect($this->withToken($token)->getJson("/api/v1/event/events/{$ev['id']}/seat-map")->assertOk()->json('data.reservations'));
    expect($ours)->toHaveCount(0); // the 15:00 booking leaves before the doors
});

it('groups the classes into the three categories the crew reads', function () {
    expect(BoxOffice::category('Reguler (Lantai 1)'))->toBe('regular')
        ->and(BoxOffice::category('Regular (standing)'))->toBe('regular')
        ->and(BoxOffice::category('Reguler+'))->toBe('regular+')
        ->and(BoxOffice::category('Regular +'))->toBe('regular+')
        ->and(BoxOffice::category('VIP Table'))->toBe('viptable');
});

it('takes the quota of a seated class from the plan only', function () {
    $ev = boxEvent();
    boxUser('u-kuota', 'Event');
    $token = loginAs(officeUser('u-kuota'));
    $records = app(EventRecords::class);
    $patch = fn (string $id, array $body) => $this->withToken($token)
        ->patchJson("/api/v1/event/ticket-classes/{$id}?version=".$records->find('ticket-classes', $id)['version'], $body);

    $patch($ev['vip'], ['quota' => 50])->assertStatus(422)->assertJsonPath('error.code', 'quota_from_plan');
    $patch($ev['vip'], ['is_seated' => false])->assertStatus(422);
    $patch($ev['vip'], ['price' => 300000, 'quota' => 3])->assertOk();
    $patch($ev['reg'], ['quota' => 50])->assertOk();
});

it('refreshes a house plan in place without touching a booking', function () {
    $ev = boxEvent();
    foreach ($ev['seats'] as $id) {
        Modules::db('event')->delete('DELETE FROM seats WHERE id = ?', [$id]);
    }
    boxUser('u-baru', 'Event');
    $token = loginAs(officeUser('u-baru'));
    $base = "/api/v1/event/events/{$ev['id']}/seat-map";
    $this->withToken($token)->postJson("$base/template")->assertCreated();
    [, $objects] = editable($this, $token, $ev['id']);
    $seat = collect($objects)->first(fn ($o) => $o['kind'] === 'seat' && $o['label'] === '72');
    // the house plan's classes come without a price; a free seat cannot be booked
    $priced = app(EventRecords::class);
    $class = $priced->find('ticket-classes', $seat['class_id']);
    $priced->update('ticket-classes', $seat['class_id'], ['price' => 100000], $class['version'], true);
    $this->withToken($token)->postJson("/api/v1/event/events/{$ev['id']}/bookings", booking([$seat['id']]))->assertCreated();

    // an older plan: the seat sits elsewhere and a table without seats is still drawn
    $records = app(EventRecords::class);
    $records->update('seats', $seat['id'], ['x' => 5], $records->find('seats', $seat['id'])['version'], true);
    $records->create('seats', ['event_id' => $ev['id'], 'kind' => 'table', 'table_no' => 'SF1', 'floor' => '2', 'x' => 1, 'y' => 1], ['id' => 'u', 'name' => 'U']);

    $last = collect($objects)->first(fn ($o) => $o['kind'] === 'seat' && $o['label'] === '83');
    $records->delete('seats', $last['id'], $records->find('seats', $last['id'])['version']);

    $look = $this->withToken($token)->postJson("$base/refresh")->assertOk()
        ->assertJsonPath('data.applied', false)->assertJsonPath('data.moved', 1)->assertJsonPath('data.added', 1)
        ->assertJsonPath('data.removed_tables', ['SF1']);
    $this->withToken($token)->postJson("$base/refresh", ['version' => 'lama'])->assertStatus(409);
    $this->withToken($token)->postJson("$base/refresh", ['version' => $look->json('data.version')])->assertOk()->assertJsonPath('data.applied', true);

    expect((int) $records->find('seats', $seat['id'])['record']['x'])->toBe((int) $seat['x'])
        ->and(seatStatus($ev['id'], $seat['id']))->toBe('held');
    $this->withToken($token)->postJson("$base/refresh")->assertOk()->assertJsonPath('data.moved', 0)->assertJsonPath('data.added', 0)->assertJsonPath('data.removed', 0);
});

it('leaves a plan of another making alone, and the cashier out', function () {
    $ev = boxEvent();
    foreach (['1', '2', '3'] as $i => $no) {
        Modules::db('event')->delete('DELETE FROM seats WHERE id = ?', [$ev['seats'][$i]]);
    }
    app(EventRecords::class)->create('seats', ['event_id' => $ev['id'], 'kind' => 'seat', 'table_no' => 'A1', 'floor' => '1'], ['id' => 'u', 'name' => 'U']);
    boxUser('u-kas3', 'Kasir');
    $this->withToken(loginAs(officeUser('u-kas3')))->postJson("/api/v1/event/events/{$ev['id']}/seat-map/refresh")->assertStatus(403);
    $this->app['auth']->forgetGuards();
    boxUser('u-lain', 'Event');
    $url = "/api/v1/event/events/{$ev['id']}/seat-map/refresh";

    $token = loginAs(officeUser('u-lain'));
    $this->app['auth']->forgetGuards();
    $this->withToken($token)->postJson($url)->assertStatus(409)->assertJsonPath('error.code', 'not_house');
});

it('takes a DP, then the rest, and issues tickets only when fully paid', function () {
    $ev = boxEvent();
    boxUser('u-dp', 'Kasir');
    $token = loginAs(officeUser('u-dp'));
    $order = $this->withToken($token)->postJson("/api/v1/event/events/{$ev['id']}/bookings",
        booking([$ev['seats'][0], $ev['seats'][1]], ['payment' => ['method' => 'cash', 'amount' => 100000]]))->assertCreated()
        ->assertJsonPath('data.payment_status', 'Pending')->assertJsonPath('data.total', 500000)->json('data.id');
    $tickets = fn () => app(EventState::class)->emsRows('tickets', ['order_item_id' => $order]);
    $pay = fn (array $body) => $this->withToken($token)->postJson("/api/v1/event/bookings/{$order}/payments", $body);

    expect(seatStatus($ev['id'], $ev['seats'][0]))->toBe('held')->and($tickets())->toBe([]);
    $plan = $this->withToken($token)->getJson("/api/v1/event/events/{$ev['id']}/seat-map")->json('data');
    expect(collect($plan['objects'])->firstWhere('id', $ev['seats'][0])['status'])->toBe('partial')
        ->and($plan['unpaid'])->toBe(['count' => 1, 'amount' => 400000]);

    $pay(['key' => 'a', 'method' => 'cash', 'amount' => 400001])->assertStatus(422)->assertJsonPath('error.code', 'bad_amount');
    $pay(['key' => 'b', 'method' => 'qris_bri', 'amount' => 150000])->assertOk()->assertJsonPath('data.payment_status', 'Pending');
    // the same press again records nothing more
    $pay(['key' => 'b', 'method' => 'qris_bri', 'amount' => 150000])->assertOk()->assertJsonCount(2, 'data.payments');
    $pay(['key' => 'c', 'method' => 'compliment', 'approver' => 'O', 'reason' => 'x'])->assertStatus(409)->assertJsonPath('error.code', 'has_dp');
    $row = $this->withToken($token)->getJson("/api/v1/event/events/{$ev['id']}/bookings?status=dp")->assertOk()->json('data.0');
    expect([$row['paid'], $row['remaining']])->toBe([250000, 250000])->and($tickets())->toBe([]);

    $pay(['key' => 'd', 'method' => 'edc_bca'])->assertOk()->assertJsonPath('data.payment_status', 'Paid');
    expect($tickets())->toHaveCount(2)->and(seatStatus($ev['id'], $ev['seats'][0]))->toBe('sold');

    $recap = $this->withToken($token)->getJson('/api/v1/event/ticket-recap?event_id='.$ev['id'])->assertOk()->json('data');
    expect($recap['summary']['total'])->toBe(['count' => 3, 'tickets' => 2, 'amount' => 500000])
        ->and(array_sum(array_column($recap['summary']['classes'], 'amount')))->toBe(500000)
        ->and(array_sum(array_column($recap['summary']['classes'], 'tickets')))->toBe(2)
        ->and(collect($recap['rows'])->pluck('kind')->sort()->values()->all())->toBe(['DP', 'DP', 'Pelunasan']);
});

it('keeps On The Spot to full payment at once', function () {
    $ev = boxEvent();
    boxUser('u-ots', 'Kasir');
    $token = loginAs(officeUser('u-ots'));
    $url = "/api/v1/event/events/{$ev['id']}/bookings";
    $spot = ['channel' => 'on_the_spot'];
    $this->withToken($token)->postJson($url, booking([$ev['seats'][0]], $spot))->assertStatus(422)->assertJsonPath('error.code', 'payment_required');
    $this->withToken($token)->postJson($url, booking([$ev['seats'][0]], $spot + ['payment' => ['method' => 'cash', 'amount' => 1000]]))
        ->assertStatus(422)->assertJsonPath('error.code', 'full_only');
    // a refused payment leaves nothing behind
    expect(seatStatus($ev['id'], $ev['seats'][0]))->toBe('available');
    $this->withToken($token)->postJson($url, booking([$ev['seats'][0]], $spot + ['payment' => ['method' => 'cash']]))
        ->assertCreated()->assertJsonPath('data.payment_status', 'Paid')->assertJsonPath('data.due_at', null);
});

it('forfeits a DP only by Manajemen, and voids one payment line at a time', function () {
    $ev = boxEvent();
    boxUser('u-kas4', 'Kasir');
    boxUser('u-bos', 'Manajemen');
    $token = loginAs(officeUser('u-kas4'));
    $order = $this->withToken($token)->postJson("/api/v1/event/events/{$ev['id']}/bookings",
        booking([$ev['seats'][0]], ['payment' => ['method' => 'cash', 'amount' => 50000]]))->json('data.id');
    $base = "/api/v1/event/bookings/{$order}";
    $this->withToken($token)->postJson("$base/payments", ['key' => 'z', 'method' => 'cash', 'amount' => 20000])->assertOk();
    $this->withToken($token)->postJson("$base/cancel", ['reason' => 'batal'])->assertStatus(409)->assertJsonPath('error.code', 'has_dp');
    $this->withToken($token)->postJson("$base/cancel", ['reason' => 'batal', 'forfeit' => true])->assertStatus(403);

    $this->app['auth']->forgetGuards();
    $boss = loginAs(officeUser('u-bos'));
    app('auth')->forgetGuards();
    $this->app['auth']->forgetGuards();
    $this->withToken($boss)->postJson("$base/void", ['reason' => 'salah catat', 'key' => 'z'])->assertOk()
        ->assertJsonPath('data.payment_status', 'Pending')->assertJsonPath('data.payments.1.void.reason', 'salah catat');
    $this->withToken($boss)->postJson("$base/void", ['reason' => 'lagi', 'key' => 'z'])->assertStatus(409);
    $this->withToken($boss)->postJson("$base/cancel", ['reason' => 'tidak datang', 'forfeit' => true])->assertOk()
        ->assertJsonPath('data.payment_status', 'Failed')->assertJsonPath('data.dp_forfeited', 50000);

    expect(seatStatus($ev['id'], $ev['seats'][0]))->toBe('available');
    $s = $this->withToken($boss)->getJson('/api/v1/event/ticket-recap?event_id='.$ev['id'])->json('data.summary');
    expect($s['total']['amount'])->toBe(50000)->and(array_sum(array_column($s['classes'], 'amount')))->toBe(50000)
        ->and($s['unpaid']['count'])->toBe(0);
});

it('keeps the furniture picked for a table, and clears it only when sent empty', function () {
    $ev = boxEvent();
    boxUser('u-furni', 'Event');
    $token = loginAs(officeUser('u-furni'));
    [$version, $objects] = editable($this, $token, $ev['id']);
    $url = "/api/v1/event/events/{$ev['id']}/seat-map";
    $table = ['kind' => 'table', 'shape' => 'rect', 'label' => '31', 'meja' => '', 'area' => '', 'floor' => '1', 'x' => 200, 'y' => 200, 'w' => 92, 'h' => 92];
    $read = fn () => collect($this->withToken($token)->getJson($url)->json('data.objects'))->firstWhere('kind', 'table');
    $save = function (array $table) use ($token, $url) {
        [$v, $objects] = editable($this, $token, basename(dirname($url)));
        $rows = [...array_filter($objects, fn ($o) => $o['kind'] !== 'table'), $table];

        return $this->withToken($token)->putJson($url, ['version' => $v, 'objects' => array_values($rows)])->assertOk();
    };

    $this->withToken($token)->putJson($url, ['version' => $version, 'objects' => [...$objects, $table + ['jenis_meja' => 'bm', 'jenis_kursi' => '']]])->assertOk();
    expect($read())->toMatchArray(['jenis_meja' => 'bm', 'jenis_kursi' => '']);

    $id = $read()['id'];
    $save(['id' => $id] + $table);
    expect($read()['jenis_meja'])->toBe('bm');

    $save(['id' => $id, 'jenis_meja' => '', 'jenis_kursi' => 'santai'] + $table);
    expect($read())->toMatchArray(['jenis_meja' => '', 'jenis_kursi' => 'santai']);
});

it('keeps Regular tables without seats, and lets go of numbered seats whose table is switched off', function () {
    $ev = boxEvent();
    foreach ($ev['seats'] as $id) {
        Modules::db('event')->delete('DELETE FROM seats WHERE id = ?', [$id]);
    }
    boxUser('u-kuota', 'Event');
    $token = loginAs(officeUser('u-kuota'));
    $base = "/api/v1/event/events/{$ev['id']}/seat-map";
    $this->withToken($token)->postJson("$base/template")->assertCreated();
    [$version, $objects] = editable($this, $token, $ev['id']);
    $class = collect($objects)->first(fn ($o) => $o['kind'] === 'seat' && $o['floor'] === '2')['class_id'];
    $at = ['area' => 'Reguler kiri', 'floor' => '2'];
    $table = ['kind' => 'table', 'shape' => 'rect', 'label' => '51', 'meja' => '', 'x' => 33, 'y' => 120, 'w' => 110, 'h' => 60, 'nonaktif' => true] + $at;
    $seat = ['kind' => 'seat', 'shape' => 'circle', 'label' => '84', 'meja' => '51', 'x' => 40, 'y' => 60, 'w' => 44, 'h' => 44, 'class_id' => $class] + $at;
    $this->withToken($token)->putJson($base, ['version' => $version, 'objects' => [...$objects, $table, $seat]])->assertOk();

    // the numbered seat goes in one save, though its table is still switched off
    [$version, $objects] = editable($this, $token, $ev['id']);
    $left = array_map(
        fn ($o) => $o['kind'] === 'table' && $o['label'] === '51' ? ['nonaktif' => false] + $o : $o,
        array_values(array_filter($objects, fn ($o) => ! ($o['kind'] === 'seat' && $o['meja'] === '51'))),
    );
    $this->withToken($token)->putJson($base, ['version' => $version, 'objects' => $left])->assertOk()->assertJsonPath('data.removed', 1);

    // a refresh leaves the table standing without seats
    $look = $this->withToken($token)->postJson("$base/refresh")->assertOk();
    $this->withToken($token)->postJson("$base/refresh", ['version' => $look->json('data.version')])->assertOk();
    $table = collect($this->withToken($token)->getJson($base)->json('data.objects'))->where('floor', '2')->where('kind', 'table');
    expect($table->pluck('label')->all())->toBe(['51'])->and($table->first()['nonaktif'])->toBeFalse();
});

it('takes along the seats the house plan does not know when it moves their table', function () {
    $ev = boxEvent();
    foreach ($ev['seats'] as $id) {
        Modules::db('event')->delete('DELETE FROM seats WHERE id = ?', [$id]);
    }
    boxUser('u-ikut', 'Event');
    $token = loginAs(officeUser('u-ikut'));
    $base = "/api/v1/event/events/{$ev['id']}/seat-map";
    $this->withToken($token)->postJson("$base/template")->assertCreated();
    [$version, $objects] = editable($this, $token, $ev['id']);
    $of = fn (array $all, string $kind, string $label) => collect($all)->first(fn ($o) => $o['kind'] === $kind && $o['label'] === $label && $o['floor'] === '1');
    $class = $of($objects, 'seat', '207')['class_id'];
    // an older plan: KC 1 and table 19 stood 400 to the left, KC 1 with four chairs left behind, table 19 with one the crew added
    $home = $of($objects, 'table', '19');
    $objects = array_map(fn ($o) => $o['floor'] === '1' && $o['kind'] === 'table' && in_array($o['label'], ['KC 1', '19'], true) ? ['x' => $o['x'] - 400] + $o : $o, $objects);
    $seat = fn (string $label, string $meja, float $x, float $y) => ['kind' => 'seat', 'shape' => 'circle', 'label' => $label, 'meja' => $meja, 'area' => '', 'floor' => '1', 'class_id' => $class, 'x' => $x, 'y' => $y, 'w' => 44, 'h' => 44];
    $added = [$seat('209', 'KC 1', 3400, 1803), $seat('210', 'KC 1', 3460, 1803), $seat('901', '19', $home['x'] - 400 + 206, $home['y'] + 20)];
    $this->withToken($token)->putJson($base, ['version' => $version, 'objects' => [...$objects, ...$added]])->assertOk();
    $booked = $of(editable($this, $token, $ev['id'])[1], 'seat', '210')['id'];
    $this->withToken($token)->postJson("/api/v1/event/events/{$ev['id']}/seat-locks", ['seat_ids' => [$booked], 'locked' => true, 'reason' => 'Tamu'])->assertOk();

    $look = $this->withToken($token)->postJson("$base/refresh")->assertOk()->assertJsonPath('data.removed', 1);
    $this->withToken($token)->postJson("$base/refresh", ['version' => $look->json('data.version')])->assertOk();
    $now = editable($this, $token, $ev['id'])[1];
    $kc = $of($now, 'table', 'KC 1');
    $kept = $of($now, 'seat', '210');
    expect($of($now, 'seat', '209'))->toBeNull()
        ->and($kept['id'])->toBe($booked)
        ->and(hypot($kept['x'] + 22 - $kc['x'] - 35, $kept['y'] + 22 - $kc['y'] - 35))->toBeLessThan(110.0)
        ->and($of($now, 'seat', '901')['x'])->toEqual($of($now, 'table', '19')['x'] + 206);
    foreach (['207', '208'] as $other) {
        $o = $of($now, 'seat', $other);
        expect(hypot($o['x'] - $kept['x'], $o['y'] - $kept['y']))->toBeGreaterThan(44.0);
    }

    // and it stays put
    $this->withToken($token)->postJson("$base/refresh")->assertOk()->assertJsonPath('data.moved', 0)->assertJsonPath('data.removed', 0);
});

it('takes a table out of use: not counted, shown or sold, kept by an older screen, and given back', function () {
    $ev = boxEvent();
    boxUser('u-nonaktif', 'Event');
    $token = loginAs(officeUser('u-nonaktif'));
    $url = "/api/v1/event/events/{$ev['id']}/seat-map";
    $bookings = "/api/v1/event/events/{$ev['id']}/bookings";
    [$version, $objects] = editable($this, $token, $ev['id']);
    $objects[] = ['kind' => 'table', 'shape' => 'rect', 'label' => '31', 'meja' => '', 'area' => '', 'floor' => '1', 'x' => 200, 'y' => 200, 'w' => 92, 'h' => 92];
    $this->withToken($token)->putJson($url, ['version' => $version, 'objects' => $objects])->assertOk();

    // null = a screen that does not know the switch and leaves it out
    $switch = function (?bool $off) use ($token, $url, $ev) {
        [$version, $objects] = editable($this, $token, $ev['id']);
        $objects = array_map(function ($o) use ($off) {
            unset($o['nonaktif']);

            return $o + ($o['kind'] === 'table' && $off !== null ? ['nonaktif' => $off] : []);
        }, $objects);

        return $this->withToken($token)->putJson($url, ['version' => $version, 'objects' => $objects]);
    };
    $plan = fn () => $this->withToken($token)->getJson($url)->assertOk()->json('data');
    $vip = fn () => collect($plan()['classes'])->firstWhere('id', $ev['vip']);

    $switch(true)->assertOk();
    expect($vip()['total'] ?? 0)->toBe(0)
        ->and(collect(app(TicketShop::class)->seatMap($ev['id']))->whereIn('id', $ev['seats']))->toBeEmpty();
    $this->withToken($token)->postJson($bookings, booking([$ev['seats'][0]]))->assertStatus(409);

    $switch(null)->assertOk();
    expect(collect($plan()['objects'])->firstWhere('kind', 'table')['nonaktif'])->toBeTrue();

    $switch(false)->assertOk();
    expect($vip())->toMatchArray(['total' => 3, 'free' => 3]);
    $this->withToken($token)->postJson($bookings, booking([$ev['seats'][0]]))->assertCreated();
    $switch(true)->assertStatus(409)->assertJsonPath('error.code', 'seat_in_use');
});

it('lays VIP 1–3 switched off, keeps that in a template and a refresh, and lets the crew sell them', function () {
    $ev = boxEvent();
    foreach ($ev['seats'] as $id) {
        Modules::db('event')->delete('DELETE FROM seats WHERE id = ?', [$id]);
    }
    boxUser('u-kaca', 'Event');
    $token = loginAs(officeUser('u-kaca'));
    $base = "/api/v1/event/events/{$ev['id']}/seat-map";
    $this->withToken($token)->postJson("$base/template")->assertCreated();
    $plan = fn () => $this->withToken($token)->getJson($base)->assertOk()->json('data');
    $off = fn () => collect($plan()['objects'])->where('kind', 'table')->where('nonaktif', true)->pluck('label')->sort()->values()->all();
    $vip = fn () => collect($plan()['classes'])->firstWhere('id', $ev['vip'])['total'];
    expect($off())->toBe(['VIP 1', 'VIP 2', 'VIP 3'])->and($vip())->toBe(296);

    // seats locked only by the switch do not stop another plan
    $id = $this->withToken($token)->postJson('/api/v1/event/seat-templates', ['name' => 'Kaca', 'event_id' => $ev['id']])->assertCreated()->json('data.id');
    $this->withToken($token)->postJson("$base/template", ['template_id' => $id, 'replace' => true])->assertCreated();
    expect($off())->toBe(['VIP 1', 'VIP 2', 'VIP 3'])->and($vip())->toBe(296);

    // an older plan without the room gets it switched off
    $records = app(EventRecords::class);
    foreach ($plan()['objects'] as $o) {
        if (in_array('VIP 1', [$o['meja'], $o['label']], true)) {
            $records->delete('seats', $o['id'], $records->find('seats', $o['id'])['version']);
        }
    }
    $look = $this->withToken($token)->postJson("$base/refresh")->assertOk()->assertJsonPath('data.added', 7);
    $this->withToken($token)->postJson("$base/refresh", ['version' => $look->json('data.version')])->assertOk();
    expect($off())->toBe(['VIP 1', 'VIP 2', 'VIP 3'])->and($vip())->toBe(296);

    // switched on, it is sold, and a refresh leaves it on
    [$version, $objects] = editable($this, $token, $ev['id']);
    $objects = array_map(fn ($o) => ($o['label'] === 'VIP 1' ? ['nonaktif' => false] : []) + $o, $objects);
    $this->withToken($token)->putJson($base, ['version' => $version, 'objects' => $objects])->assertOk();
    $version = $this->withToken($token)->postJson("$base/refresh")->assertOk()->json('data.version');
    $this->withToken($token)->postJson("$base/refresh", ['version' => $version])->assertOk();
    expect($off())->toBe(['VIP 2', 'VIP 3'])->and($vip())->toBe(302);
});

it('does not draw the loose Regular chairs again under real Regular tables', function () {
    $ev = boxEvent();
    foreach ($ev['seats'] as $id) {
        Modules::db('event')->delete('DELETE FROM seats WHERE id = ?', [$id]);
    }
    boxUser('u-reguler', 'Event');
    $token = loginAs(officeUser('u-reguler'));
    $base = "/api/v1/event/events/{$ev['id']}/seat-map";
    $this->withToken($token)->postJson("$base/template")->assertCreated();
    [$version, $objects] = editable($this, $token, $ev['id']);
    $class = collect($objects)->first(fn ($o) => $o['kind'] === 'seat' && $o['floor'] === '2')['class_id'];
    $at = ['area' => 'Reguler kiri', 'floor' => '2', 'class_id' => $class];
    $real = [
        ['kind' => 'table', 'shape' => 'rect', 'label' => '51', 'meja' => '', 'x' => 33, 'y' => 120, 'w' => 110, 'h' => 60] + $at,
        ['kind' => 'seat', 'shape' => 'circle', 'label' => '84', 'meja' => '51', 'x' => 40, 'y' => 60, 'w' => 44, 'h' => 44] + $at,
    ];
    $refresh = function () use ($token, $base) {
        $look = $this->withToken($token)->postJson("$base/refresh")->assertOk();
        $this->withToken($token)->postJson("$base/refresh", ['version' => $look->json('data.version')])->assertOk();

        return $look->json('data');
    };
    $drawn = fn () => collect($this->withToken($token)->getJson($base)->json('data.objects'))
        ->filter(fn ($o) => $o['kind'] === 'area' && ($o['shape'] === 'chair' || $o['label'] === 'REGULER'))->count();
    $before = $drawn();

    // a plan that already got them back loses them again
    $this->withToken($token)->putJson($base, ['version' => $version, 'objects' => [...$objects, ...$real]])->assertOk();
    expect($before)->toBeGreaterThan(100)->and($refresh()['removed'])->toBe($before)->and($drawn())->toBe(0);

    expect($refresh())->toMatchArray(['moved' => 0, 'added' => 0, 'removed' => 0]);
    expect(collect($this->withToken($token)->getJson($base)->json('data.objects'))->where('meja', '51')->count())->toBe(1);
});
