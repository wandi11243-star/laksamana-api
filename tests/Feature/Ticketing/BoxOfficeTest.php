<?php

use App\Modules\Event\Services\EventRecords;
use App\Modules\Ticketing\Services\BoxOffice;
use App\Modules\Ticketing\Services\BoxOfficeError;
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

it('lays the house plan on an empty event once', function () {
    $by = ['id' => 'u-uji', 'name' => 'Uji'];
    $event = app(EventRecords::class)->create('events', ['title' => 'Denah', 'status' => 'Upcoming', 'is_ticketed' => true], $by)['record'];
    boxUser('u-planner', 'Event');
    $token = loginAs(officeUser('u-planner'));
    $url = "/api/v1/event/events/{$event['id']}/seat-map/template";

    $this->withToken($token)->postJson($url)->assertCreated()->assertJsonPath('data.seats', 374);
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

it('lets the Reservasi crew sell at the counter, but not lock seats', function () {
    $ev = boxEvent();
    boxUser('u-resv', 'Reservasi', false);
    Modules::db('account')->insert("REPLACE INTO grants (user_id,module,access) VALUES ('u-resv','reservasi',1)");
    $token = loginAs(officeUser('u-resv'));

    $this->withToken($token)->postJson("/api/v1/event/events/{$ev['id']}/bookings", booking([$ev['seats'][0]]))->assertCreated();
    $this->withToken($token)->getJson('/api/v1/event/ticketed-events')->assertOk()->assertJsonFragment(['id' => $ev['id'], 'title' => 'Uji Loket']);
    $this->withToken($token)->postJson("/api/v1/event/events/{$ev['id']}/seat-locks", ['seat_ids' => [$ev['seats'][1]], 'locked' => true, 'reason' => 'x'])->assertStatus(403);
    expect(app(BoxOffice::class)->role('u-resv'))->toBe('kasir');
});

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
