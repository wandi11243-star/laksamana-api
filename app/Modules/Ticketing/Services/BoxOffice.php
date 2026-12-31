<?php

namespace App\Modules\Ticketing\Services;

use App\Auth\AccountRepository;
use App\Auth\OfficeAccess;
use App\Modules\Event\Services\EventFiles;
use App\Modules\Event\Services\EventRecords;
use App\Modules\Event\Services\EventSchema;
use App\Modules\Event\Services\EventState;
use App\Modules\Reservasi\Services\ReservasiRecords;
use App\Support\Modules;
use App\Support\NamedLock;
use Illuminate\Database\ConnectionInterface;
use RuntimeException;
use Symfony\Component\HttpFoundation\Response;

/**
 * Tickets sold by the office crew (booking ahead or on the spot).
 *
 * A booking is an ordinary EMS order, so the old office, the reports and the
 * shop see it. What keeps one seat from having two owners is the same as for
 * the shop: the `tix` lock plus UNIQUE(seat_holds.seat_id). An unpaid booking
 * has no `expires_at`, so no sweep ever releases it; `due_at` only marks it late.
 */
class BoxOffice
{
    /** Cashier method keys (laksamana-office-vue app/utils/cashier.ts). */
    private const MAX_PROOFS = 10;

    public const METHODS = ['qris_bri', 'qris_bca', 'qris_mandiri', 'cash', 'transfer_uob', 'edc_bri', 'edc_bca', 'compliment'];

    /** A crew hold lives until the booking is paid or cancelled. */
    private const HOLD_MS = 315_360_000_000; // ten years

    public function __construct(
        private readonly EventState $ems,
        private readonly EventRecords $records,
        private readonly TicketShop $shop,
        private readonly OfficeAccess $access,
        private readonly AccountRepository $accounts,
        private readonly EventNight $nights,
        private readonly ReservasiRecords $reservations,
        private readonly TicketPromo $promos,
        private readonly EventFiles $files,
        private readonly ReservasiSeller $seller,
    ) {}

    /** The Event Planner role of this user, worked out as the office does it. */
    public function role(string $userId): string
    {
        if ($this->access->isModuleAdmin($userId, 'event')) {
            return 'manajemen';
        }
        // the Reservasi crew sells at the counter only
        if (! $this->access->hasModule($userId, 'event')) {
            return 'kasir';
        }
        $tim = strtolower((string) ($this->accounts->userById($userId)['keterangan'] ?? ''));
        if (preg_match('/manajemen|owner|howandi|direk/', $tim)) {
            return 'manajemen';
        }

        return preg_match('/kasir|ticketing|tiket/', $tim) ? 'kasir' : 'event';
    }

    /** Prices and laying out a floor are not the cashier's job. */
    public function requirePlanner(array $by): void
    {
        if ($this->role($by['id']) === 'kasir') {
            throw new BoxOfficeError('Peran Kasir tidak boleh mengubah denah atau harga.', 'role_not_allowed', 403);
        }
    }

    /**
     * Real places of an event per class id: the chairs drawn on the plan, or the
     * quota for a zone without numbers. Not the capacity typed on the event form.
     *
     * @return array<string, int>
     */
    public function places(string $eventId): array
    {
        $chairs = [];
        foreach ($this->ems->emsRows('seats', ['event_id' => $eventId]) as $s) {
            if (! in_array($s['kind'] ?? 'seat', ['area', 'table'], true) && ! SeatLayout::off($s)) {
                $cid = (string) ($s['ticket_class_id'] ?? '');
                $chairs[$cid] = ($chairs[$cid] ?? 0) + 1;
            }
        }
        $out = [];
        foreach ($this->ems->emsRows('ticketClasses', ['event_id' => $eventId]) as $c) {
            $out[(string) $c['id']] = empty($c['is_seated']) ? (int) $c['quota'] : ($chairs[$c['id']] ?? 0);
        }

        return $out;
    }

    /**
     * Tickets of one event per category: what a ticket costs and how many are
     * taken (booked or paid), paid for, and inside. Reads only, no money taken.
     *
     * @return array{total:int, lunas:int, masuk:int, kelas:list<array{nama:string, harga:int, terjual:int, lunas:int, masuk:int}>, promo:list<array>}
     */
    public function salesSummary(string $eventId): array
    {
        $labels = ['vip' => 'VIP', 'regular+' => 'Regular+', 'regular' => 'Regular'];
        $classNames = [];
        $rows = [];
        foreach ($this->ems->emsRows('ticketClasses', ['event_id' => $eventId]) as $c) {
            $classNames[$c['id']] = (string) $c['name'];
            $key = self::category((string) $c['name']);
            $rows[$key] ??= ['nama' => $labels[$key] ?? (string) $c['name'], 'harga' => (int) $c['price'], 'kapasitas' => 0, 'terjual' => 0, 'lunas' => 0, 'masuk' => 0];
        }
        foreach ($this->places($eventId) as $classId => $n) {
            $key = self::category($classNames[$classId] ?? '');
            if (isset($rows[$key])) {
                $rows[$key]['kapasitas'] += $n;
            }
        }
        $category = fn (string $classId, string $tier = '') => self::category($classNames[$classId] ?? $tier);
        $live = [];
        foreach ($this->ems->emsRows('orders', ['event_id' => $eventId]) as $o) {
            $status = (string) ($o['payment_status'] ?? '');
            if (! in_array($status, ['Pending', 'Paid'], true)
                || ($status === 'Pending' && ! empty($o['expires_at']) && strtotime($o['expires_at']) < time())) {
                continue;
            }
            $live[$o['id']] = true;
            foreach ($o['items'] ?? [] as $i) {
                $key = $category((string) ($i['class_id'] ?? ''), (string) ($i['tier'] ?? ''));
                $rows[$key] ??= ['nama' => $labels[$key] ?? (string) ($i['tier'] ?? ''), 'harga' => 0, 'kapasitas' => 0, 'terjual' => 0, 'lunas' => 0, 'masuk' => 0];
                $n = max(1, (int) ($i['capacity'] ?? 1));
                $rows[$key]['terjual'] += $n;
                $rows[$key]['lunas'] += $status === 'Paid' ? $n : 0;
            }
        }
        $tickets = array_values(array_filter($this->ems->emsColumns('tickets', ['id', 'order_item_id', 'ticket_class_id', 'status']),
            fn ($t) => isset($live[$t->order_item_id]) && $t->status !== 'Cancelled'));
        $scanned = $this->arrived(array_column($tickets, 'id'));
        foreach ($tickets as $t) {
            if ($t->status === 'Checked-In' || isset($scanned[$t->id])) {
                $key = $category((string) $t->ticket_class_id);
                if (isset($rows[$key])) {
                    $rows[$key]['masuk']++;
                }
            }
        }
        $order = array_flip(array_keys($labels));
        uksort($rows, fn ($a, $b) => ($order[$a] ?? 9) <=> ($order[$b] ?? 9));
        $kelas = array_values($rows);

        return [
            'kapasitas' => array_sum(array_column($kelas, 'kapasitas')),
            'total' => array_sum(array_column($kelas, 'terjual')),
            'lunas' => array_sum(array_column($kelas, 'lunas')),
            'masuk' => array_sum(array_column($kelas, 'masuk')),
            'kelas' => $kelas,
            'promo' => array_values(array_map(
                fn ($p) => ['name' => $p['name'], 'type' => $p['type'], 'tiers' => $p['tiers'] ?? [], 'buy' => $p['buy'] ?? 0, 'free' => $p['free'] ?? 0],
                array_filter($this->promos->list($eventId), fn ($p) => ! empty($p['active'])))),
        ];
    }

    // ───────────────────────────── the plan ──

    /**
     * Everything the office draws: each object with its live status, the
     * bookings behind the taken seats, and what is left per class. The whole
     * event at once: a plan is a map, not a paged list.
     *
     * Seat status: free | unpaid | partial (DP) | paid | checked_in | locked | online
     * (an online buyer holds it or is paying for it).
     */
    public function plan(string $eventId): array
    {
        $this->shop->sweepHolds();
        $event = $this->event($eventId);

        $orders = array_column($this->ems->emsRows('orders', ['event_id' => $eventId]), null, 'id');
        $sold = [];
        $tickets = $this->ems->emsColumns('tickets', ['id', 'seat_id', 'status', 'order_item_id']);
        $arrived = $this->arrived(array_column(array_filter($tickets, fn ($t) => isset($orders[$t->order_item_id])), 'id'));
        $inside = [];
        foreach ($tickets as $t) {
            if ($t->status === 'Cancelled') {
                continue;
            }
            $here = $t->status === 'Checked-In' || isset($arrived[$t->id]);
            if ($here) {
                $inside[$t->order_item_id] = ($inside[$t->order_item_id] ?? 0) + 1;
            }
            // a ticket without a chair counts as a guest but colours nothing on the plan
            if ($t->seat_id) {
                $sold[$t->seat_id] = [$here ? 'checked_in' : 'paid', (string) $t->order_item_id];
            }
        }
        $held = [];
        foreach ($this->db()->select('SELECT seat_id, order_id FROM `'.TicketSchema::table('seat_holds').'` WHERE event_id = ?', [$eventId]) as $h) {
            $o = $orders[(string) ($h->order_id ?? '')] ?? null;
            $held[$h->seat_id] = isset($o['booking_key']) ? [self::paid($o) > 0 ? 'partial' : 'unpaid', $o['id']] : ['online', ''];
        }

        $rows = $this->ems->emsRows('seats', ['event_id' => $eventId]);
        $objects = [];
        $count = [];
        $taken = [];
        foreach ($rows as $s) {
            $kind = $s['kind'] ?? 'seat';
            $label = (string) ($s['table_no'] ?? $s['seat_no'] ?? '');
            $o = [
                'id' => $s['id'], 'kind' => $kind, 'shape' => $s['shape'] ?? 'rect', 'label' => $label,
                'meja' => (string) ($s['meja'] ?? ''), 'area' => (string) ($s['zone'] ?? ''), 'floor' => (string) ($s['floor'] ?? '1'),
                'x' => (float) ($s['x'] ?? 0), 'y' => (float) ($s['y'] ?? 0), 'w' => (float) ($s['w'] ?? 44), 'h' => (float) ($s['h'] ?? 44),
            ];
            if ($kind === 'table') {
                $o += ['jenis_meja' => (string) ($s['jenis_meja'] ?? ''), 'jenis_kursi' => (string) ($s['jenis_kursi'] ?? ''), 'nonaktif' => ($s[SeatLayout::OFF] ?? '') === '1'];
            }
            if (! in_array($kind, ['area', 'table'], true)) {
                [$status, $orderId] = $sold[$s['id']] ?? match (true) {
                    ($s['status'] ?? '') === 'Sold' => ['paid', ''],
                    ($s['status'] ?? '') === 'Locked' => ['locked', ''],
                    default => $held[$s['id']] ?? ['free', ''],
                };
                $cid = (string) ($s['ticket_class_id'] ?? '');
                $o += ['class_id' => $cid, 'status' => $status, 'order_id' => $orderId, 'lock_reason' => (string) ($s['lock_reason'] ?? '')];
                // a seat of a table switched off keeps its number on the plan, but is not counted or sold
                if (SeatLayout::off($s)) {
                    $objects[] = $o + ['nonaktif' => true];

                    continue;
                }
                $count[$cid] ??= ['total' => 0, 'free' => 0];
                $count[$cid]['total']++;
                $count[$cid]['free'] += $status === 'free' ? 1 : 0;
                if ($orderId !== '') {
                    $taken[$orderId] = true;
                }
            }
            $objects[] = $o;
        }

        $bookings = [];
        $refunds = $this->liveRefunds();
        $unpaid = ['count' => 0, 'amount' => 0];
        $pendingStanding = [];
        foreach ($orders as $id => $o) {
            $pending = ($o['payment_status'] ?? '') === 'Pending';
            if ($pending && isset($o['booking_key'])) {
                $unpaid['count']++;
                $unpaid['amount'] += (int) $o['total'] - self::paid($o);
            }
            if ($pending && (empty($o['expires_at']) || strtotime($o['expires_at']) >= time())) {
                foreach ($o['items'] ?? [] as $it) {
                    if (($it['seat_id'] ?? '') === '' && ($it['kind'] ?? '') !== 'extra') {
                        $cid = (string) ($it['class_id'] ?? '');
                        $pendingStanding[$cid] = ($pendingStanding[$cid] ?? 0) + max(1, (int) ($it['capacity'] ?? 1));
                    }
                }
            }
            $extras = in_array($o['payment_status'] ?? '', ['Pending', 'Paid'], true) ? array_values(array_filter(self::extras($o, $rows), fn ($e) => ! $e['left'])) : [];
            // standing-only bookings have no seat to hang on, but still need paying;
            // extra chairs are shown at their table
            if (isset($taken[$id]) || $extras || ($pending && isset($o['booking_key']))) {
                $bookings[] = [
                    'id' => $id, 'name' => (string) ($o['buyer_name'] ?? ''), 'phone' => (string) ($o['phone'] ?? ''), 'email' => (string) ($o['email'] ?? ''),
                    'status' => (string) $o['payment_status'], 'total' => (int) $o['total'], 'channel' => (string) ($o['channel'] ?? ''),
                    'ticket_only' => (bool) ($o['ticket_only'] ?? false), 'open_bill' => (bool) ($o['open_bill'] ?? false), 'due_at' => $o['due_at'] ?? null,
                    ...self::money($o), 'extras' => $extras, 'refund' => self::refundView($o, $refunds[$id] ?? null),
                    'standing' => self::standingCount($o['items'] ?? []),
                    'voucher_makan' => (bool) ($o['voucher_makan'] ?? false),
                    'tickets' => array_sum(array_map(fn ($it) => max(1, (int) ($it['capacity'] ?? 1)), $o['items'] ?? [])),
                    'arrived' => $inside[$id] ?? 0, 'left' => count($o['left'] ?? []),
                ];
            }
        }

        $classes = [];
        foreach ($this->ems->emsRows('ticketClasses', ['event_id' => $eventId]) as $c) {
            $seated = ! empty($c['is_seated']);
            $classes[] = [
                'id' => $c['id'], 'name' => (string) $c['name'], 'price' => (int) $c['price'], 'seated' => $seated,
                'total' => $seated ? ($count[$c['id']]['total'] ?? 0) : (int) $c['quota'],
                'free' => $seated ? ($count[$c['id']]['free'] ?? 0)
                    : max(0, TicketShop::unsold($c) - ($pendingStanding[$c['id']] ?? 0)),
            ];
        }

        return [
            'objects' => $objects, 'version' => SeatLayout::version($rows), 'bookings' => $bookings, 'classes' => $classes, 'unpaid' => $unpaid,
            'categories' => self::categories($classes),
            'reservations' => $this->clashingReservations($event),
            'promos' => $this->promos->list($eventId),
        ];
    }

    /** "Reguler", "Regular (standing)" and "Reguler (Lantai 1)" are one category: regular. */
    public static function category(string $name): string
    {
        $key = str_replace([' ', 'reguler'], ['', 'regular'], mb_strtolower((string) preg_replace('/\([^)]*\)/', '', $name)));

        return $key === 'regularplus' ? 'regular+' : $key;
    }

    /** What is left as the crew reads it: VIP, Regular+, Regular, then anything else that has places. */
    private static function categories(array $classes): array
    {
        $names = ['vip' => 'VIP', 'regular+' => 'Regular+', 'regular' => 'Regular'];
        $out = array_fill_keys(array_keys($names), null);
        foreach ($classes as $c) {
            if (! $c['total']) {
                continue;
            }
            $key = self::category($c['name']);
            $now = $out[$key] ?? ['key' => $key, 'name' => $names[$key] ?? $c['name'], 'total' => 0, 'free' => 0, 'price_min' => $c['price'], 'price_max' => $c['price']];
            $now['total'] += $c['total'];
            $now['free'] += $c['free'];
            $now['price_min'] = min($now['price_min'], $c['price']);
            $now['price_max'] = max($now['price_max'], $c['price']);
            $out[$key] = $now;
        }

        return array_values(array_filter($out));
    }

    /** Reservations made before the night was set up, sitting where it sells seats. No phone numbers. */
    private function clashingReservations(array $event): array
    {
        $night = $this->nights->of($event);
        if (! $night) {
            return [];
        }
        $layouts = $this->reservations->section('layouts');
        $out = [];
        foreach ($this->reservations->list($night['date'], $night['date']) as $r) {
            if ($this->nights->clashes($night, $r, $layouts)) {
                $out[] = ['name' => (string) ($r['name'] ?? ''), 'time' => (string) ($r['time'] ?? ''), 'table' => (string) ($r['table'] ?? ''), 'pax' => (int) ($r['pax'] ?? 0)];
            }
        }

        return $out;
    }

    /**
     * Tickets scanned in at the door. The check-in log is append-only: the newest
     * row of a ticket wins, and a row with `batalDari` takes the arrival back.
     *
     * @param  list<string>  $ticketIds
     * @return array<string,true>
     */
    private function arrived(array $ticketIds): array
    {
        return array_map(fn () => true, array_filter($this->presence($ticketIds), fn ($l) => $l['in']));
    }

    /** @return array<string,array{key:string,id:string,in:bool}> the newest check-in row per ticket id */
    private function presence(array $ticketIds): array
    {
        $last = [];
        foreach (array_chunk($ticketIds, 500) as $chunk) {
            $rows = Modules::db('event')->select('SELECT data FROM `'.EventSchema::table('checkins').'` WHERE ticket_id IN ('
                .implode(',', array_fill(0, count($chunk), '?')).')', $chunk);
            foreach ($rows as $row) {
                $c = json_decode((string) $row->data, true);
                $key = ($c['checked_in_at'] ?? '').'|'.($c['id'] ?? '');
                $t = (string) ($c['ticket_id'] ?? '');
                if ($t !== '' && (! isset($last[$t]) || $key > $last[$t]['key'])) {
                    $last[$t] = ['key' => $key, 'id' => (string) ($c['id'] ?? ''), 'in' => empty($c['batalDari'])];
                }
            }
        }

        return $last;
    }

    /** @return list<array{id:string,title:string,start:string,venue:string}> ticketed events on sale, soonest first */
    public function events(): array
    {
        $out = [];
        foreach ($this->ems->emsRows('events', [], 'start_datetime ASC') as $e) {
            if (! empty($e['is_ticketed']) && ! in_array($e['status'] ?? '', ['Planning', 'Cancelled', 'Event Done'], true)) {
                $out[] = ['id' => $e['id'], 'title' => (string) ($e['title'] ?? ''), 'start' => (string) ($e['start_datetime'] ?? ''), 'venue' => (string) ($e['venue'] ?? '')];
            }
        }

        return $out;
    }

    // ───────────────────────────── bookings ──

    /**
     * @param  array<string,mixed>  $in  validated input, see the controller
     * @param  array{id:string,name:string}  $by
     * @return array<string,mixed> the order
     */
    public function book(string $eventId, array $in, array $by): array
    {
        $this->shop->sweepHolds();

        return $this->atomic(function () use ($eventId, $in, $by) {
            $event = $this->event($eventId);
            foreach ($this->ems->emsRows('orders', ['event_id' => $eventId]) as $o) {
                if (($o['booking_key'] ?? null) === $in['key']) {
                    return $o; // the same button press arriving twice
                }
            }

            $classes = [];
            foreach ($this->ems->emsRows('ticketClasses', ['event_id' => $eventId]) as $c) {
                $classes[$c['id']] = $c;
            }
            $items = [...$this->seatItems($eventId, $in['seats'] ?? [], $classes), ...$this->standingItems($eventId, $in['general'] ?? [], $classes)];
            $extra = $this->extraItems($eventId, $in['extra'] ?? [], $classes);
            if (! $items && ! $extra) {
                throw new BoxOfficeError('Belum ada kursi atau tiket yang dipilih.');
            }
            // a guest at the counter pays now; only a booking ahead may wait
            if ($in['channel'] === 'on_the_spot' && ! isset($in['payment'])) {
                throw new BoxOfficeError('On The Spot harus dibayar saat itu juga. Kalau belum bayar, pilih Pesan dulu.', 'payment_required');
            }
            $compliment = ($in['payment']['method'] ?? '') === 'compliment';
            $promo = null;
            if (! $compliment && ($in['promo_id'] ?? '') !== '') {
                ['items' => $items, 'promo' => $promo] = $this->promos->apply($eventId, $in['promo_id'], $items);
            }
            $items = [...$items, ...$extra];
            if (! empty($in['voucher_makan'])) {
                foreach ($items as &$line) {
                    $line['price_reason'] = $line['price'] === $line['list_price'] || $line['price_reason'] !== '' ? $line['price_reason'] : 'Harga spesial voucher makan';
                }
                unset($line);
            }
            foreach ($items as $it) {
                if (! $compliment && $it['price'] <= 0 && empty($it['promo_free']) && $it['kind'] !== 'extra') {
                    throw new BoxOfficeError('Harga '.($it['label'] !== '' ? 'kursi '.$it['label'] : $it['tier']).' masih Rp0. Isi harga kelasnya, atau pakai Compliment.', 'no_price');
                }
                if ($it['price'] !== $it['list_price'] && ($it['price_reason'] ?? '') === '') {
                    throw new BoxOfficeError('Harga diubah: alasan wajib diisi.', 'reason_required');
                }
            }

            $now = time();
            $id = TicketShop::uid('ord');
            $total = array_sum(array_column($items, 'price'));
            $order = [
                'id' => $id, 'event_id' => $eventId, 'buyer_name' => $in['name'], 'phone' => $in['phone'] ?? '',
                'email' => mb_strtolower($in['email'] ?? ''), 'birthdate' => '', 'notes' => $in['notes'] ?? '',
                'subtotal' => $total, 'fee' => 0, 'total' => $total,
                'payment_status' => 'Pending', 'payment_ref' => 'LM'.strtoupper(bin2hex(random_bytes(4))),
                'recorded_by' => $by['name'], 'recorded_by_id' => $by['id'], 'recorded_via' => 'office',
                'channel' => $in['channel'], 'ticket_only' => (bool) ($in['ticket_only'] ?? false) && empty($in['open_bill']) && empty($in['voucher_makan']), 'open_bill' => (bool) ($in['open_bill'] ?? false), 'voucher_makan' => (bool) ($in['voucher_makan'] ?? false),
                'due_at' => $in['channel'] === 'on_the_spot' ? null : gmdate('c', self::dueAt((string) ($event['start_datetime'] ?? ''), $now)),
                'items' => $items, 'payments' => [], 'booking_key' => $in['key'],
                'access_token' => TicketShop::randomToken(18), 'created' => gmdate('c', $now),
                'log' => [self::entry($by, 'booked')],
            ];
            if (($voucher = trim((string) ($in['voucher'] ?? ''))) !== '') {
                $order['voucher'] = $voucher;
                $order['log'][0]['note'] = 'Voucher snack '.$voucher;
            }
            if ($promo) {
                $order['promo'] = $promo;
            }
            $this->shop->saveOrder($order);
            foreach ($items as $it) {
                if ($it['seat_id'] !== '') {
                    $this->bindSeat($eventId, $it['seat_id'], $id);
                }
            }

            return isset($in['payment']) ? $this->settle($order, $in['payment'] + ['key' => $in['key']], $by) : $order;
        });
    }

    /**
     * More seats or zone tickets on a booking that exists, for a group that grew.
     * An unpaid booking simply owes more. A paid one takes the difference at once,
     * so it stays paid and the QR codes its guests already hold keep working.
     *
     * @param  array{key:string,seats?:list<array>,general?:list<array>,payment?:array{method:string}}  $in
     * @return array<string,mixed> the order
     */
    public function addSeats(string $orderId, array $in, array $by): array
    {
        $this->shop->sweepHolds();

        return $this->atomic(function () use ($orderId, $in, $by) {
            $order = $this->crewOrder($orderId);
            if (in_array($in['key'], $order['added_keys'] ?? [], true)) {
                return $order; // the same button press arriving twice
            }
            $paid = $order['payment_status'] === 'Paid';
            if (! $paid) {
                $this->requirePending($order);
            }
            $this->requireNoRefund($orderId);

            $eventId = (string) $order['event_id'];
            $classes = [];
            foreach ($this->ems->emsRows('ticketClasses', ['event_id' => $eventId]) as $c) {
                $classes[$c['id']] = $c;
            }
            $items = [...$this->seatItems($eventId, $in['seats'] ?? [], $classes), ...$this->standingItems($eventId, $in['general'] ?? [], $classes),
                ...$this->extraItems($eventId, $in['extra'] ?? [], $classes)];
            if (! $items) {
                throw new BoxOfficeError('Belum ada kursi atau tiket yang dipilih.');
            }
            $this->requireNotLeft($order, array_column($items, 'seat_id'));
            $compliment = (bool) array_filter($order['payments'] ?? [], fn ($p) => empty($p['void']) && ($p['method'] ?? '') === 'compliment');
            foreach ($items as &$it) {
                if ($compliment) {
                    $it['price'] = 0;

                    continue;
                }
                if ($it['kind'] === 'extra') {
                    continue;
                }
                if ($it['price'] <= 0) {
                    throw new BoxOfficeError('Harga tiket tambahan masih Rp0.', 'no_price');
                }
                if ($it['price'] !== $it['list_price'] && $it['price_reason'] === '') {
                    throw new BoxOfficeError('Harga diubah: alasan wajib diisi.', 'reason_required');
                }
            }
            unset($it);
            $more = array_sum(array_column($items, 'price'));
            $method = (string) ($in['payment']['method'] ?? '');
            if ($paid && $more > 0 && ($method === '' || $method === 'compliment')) {
                throw new BoxOfficeError('Pesanan ini sudah lunas: tambahannya dibayar sekarang. Pilih metode bayar.', 'payment_required');
            }
            if (! $paid && $method !== '') {
                throw new BoxOfficeError('Pesanan ini belum lunas: simpan dulu, lalu Terima bayar.', 'bad_request');
            }

            $items = array_map(fn ($i) => $i + ['added' => $in['key']], $items);
            $order['items'] = [...$order['items'], ...$items];
            $order['subtotal'] = $order['total'] = (int) $order['total'] + $more;
            $order['added_keys'][] = $in['key'];
            $names = array_map(fn ($i) => match (true) {
                $i['kind'] === 'extra' => $i['capacity'].' kursi ekstra '.$i['tier'].' ('.implode(', ', array_unique(array_filter([$i['label'], self::tableName($i['meja'] ?? ''), $i['price'] ? '' : 'free']))).')',
                $i['seat_id'] === '' => $i['capacity'].' tiket '.$i['tier'],
                default => 'kursi '.$i['label'],
            }, $items);
            $order['additions'][] = ['key' => $in['key'], 'note' => implode(', ', $names), 'amount' => $more,
                'places' => self::people($items), 'at' => gmdate('c'), 'by' => $by['name']];
            $order['log'][] = self::entry($by, 'seats_added', implode(', ', $names).' (+'.self::rp($more).($paid && $more > 0 ? ', '.$method : '').')');

            if (! $paid) {
                $this->shop->saveOrder($order);
                foreach ($items as $it) {
                    if ($it['seat_id'] !== '') {
                        $this->bindSeat($eventId, $it['seat_id'], $orderId);
                    }
                }

                return $order;
            }
            if ($more > 0) {
                $order['payments'][] = ['key' => $in['key'], 'method' => $method, 'amount' => $more, 'at' => gmdate('c'), 'by' => $by['name'], 'by_id' => $by['id']];
                $order['payment'] = ['status' => 'PAID', 'payment_method' => $method, 'paid_amount' => (int) $order['total']];
            }
            $this->shop->issueTickets($order, $items);

            return $order;
        });
    }

    /**
     * Take one addSeats() back as if it never happened: its places are free
     * again, its tickets stop working and the money it brought in is voided.
     * Only while those places are still as they were added.
     */
    public function undoAddition(string $orderId, string $key, array $by): array
    {
        return $this->atomic(function () use ($orderId, $key, $by) {
            $order = $this->crewOrder($orderId);
            $at = array_search($key, array_column($order['additions'] ?? [], 'key'), true);
            if ($at === false) {
                throw new BoxOfficeError('Tambahan ini tidak ditemukan. Muat ulang dulu.', 'not_found', 404);
            }
            $add = $order['additions'][$at];
            if (! empty($add['undone'])) {
                return $order; // the same button press arriving twice
            }
            $paid = $order['payment_status'] === 'Paid';
            if (! $paid) {
                $this->requirePending($order);
            }
            $this->requireNoRefund($orderId);
            $gone = array_values(array_filter($order['items'], fn ($i) => ($i['added'] ?? '') === $key));
            $amount = array_sum(array_column($gone, 'price'));
            if (self::people($gone) !== (int) $add['places'] || $amount !== (int) $add['amount']) {
                throw new BoxOfficeError('Kursi atau harga tambahan ini sudah diubah, jadi tidak bisa dibatalkan sekaligus. Pakai Upgrade / downgrade atau Refund.', 'addition_changed', 409);
            }
            $line = null;
            foreach ($order['payments'] ?? [] as $i => $p) {
                if (($p['key'] ?? '') === $key && empty($p['void'])) {
                    $line = $i;
                }
            }
            if ($paid && $amount > 0 && $line === null) {
                throw new BoxOfficeError('Tambahan ini sudah dibayar bersama pesanannya. Hapus dulu pembayarannya, atau pakai Refund.', 'has_payment', 409);
            }
            if ($line !== null) {
                $this->requireCorrector($by, 'membatalkan tambahan yang sudah dibayar');
                $order['payments'][$line]['void'] = ['at' => gmdate('c'), 'by' => $by['name'], 'reason' => 'Tambahan dibatalkan'];
            }

            if ($paid) {
                $this->releaseTickets($orderId, $gone);
            } else {
                $this->dropHolds($orderId, $gone);
            }
            $order['items'] = array_values(array_filter($order['items'], fn ($i) => ($i['added'] ?? '') !== $key));
            $order['subtotal'] = $order['total'] = (int) $order['total'] - $amount;
            $order['additions'][$at]['undone'] = ['at' => gmdate('c'), 'by' => $by['name']];
            $order['log'][] = self::entry($by, 'seats_removed', $add['note'].' (-'.self::rp($amount).')');
            if ($paid) {
                if (isset($order['payment'])) {
                    $order['payment']['paid_amount'] = (int) $order['total'];
                }
                $this->shop->saveOrder($order);

                return $order;
            }

            // a DP that covers what is left makes the order paid
            return $this->rebalance($order, $by);
        });
    }

    /**
     * Take places entered by mistake off a booking that stays: seats, zone
     * tickets or extra chairs. They are free again and their tickets stop
     * working. Money recorded above the new total was either never received (the
     * payment is put right, the old line stays struck out) or, with a `method`,
     * goes back to the guest (Manajemen only, a negative payment line).
     *
     * @param  array{key:string,reason:string,seat_ids?:list<string>,standing?:int,extras?:list<array{line:int,note:string,qty:int}>,method?:?string}  $in
     * @return array<string,mixed> the order
     */
    public function removePlaces(string $orderId, array $in, array $by): array
    {
        $this->shop->sweepHolds();

        return $this->atomic(fn () => $this->records->write(function () use ($orderId, $in, $by) {
            $order = $this->crewOrder($orderId);
            if (in_array($in['key'], $order['added_keys'] ?? [], true)) {
                return $order; // the same button press arriving twice
            }
            $paid = $order['payment_status'] === 'Paid';
            if (! $paid) {
                $this->requirePending($order);
            }
            $this->requireNoRefund($orderId);

            $seatIds = $in['seat_ids'] ?? [];
            $standing = (int) ($in['standing'] ?? 0);
            $extras = [];
            foreach ($in['extras'] ?? [] as $e) {
                $it = $order['items'][$e['line']] ?? null;
                if (($it['kind'] ?? '') !== 'extra' || $it['label'] !== $e['note'] || (int) $it['capacity'] < $e['qty']) {
                    throw new BoxOfficeError('Kursi ekstra ini sudah berubah. Muat ulang dulu.', 'unknown_seat', 409);
                }
                $extras[$e['line']] = (int) $e['qty'];
            }
            $kept = [];
            $gone = [];
            foreach ($order['items'] as $line => $it) {
                $have = max(1, (int) ($it['capacity'] ?? 1));
                if ($it['seat_id'] !== '') {
                    $n = in_array($it['seat_id'], $seatIds, true) ? $have : 0;
                    $seatIds = array_diff($seatIds, [$it['seat_id']]);
                } elseif (($it['kind'] ?? '') === 'extra') {
                    $n = $extras[$line] ?? 0;
                } else {
                    $n = min($standing, $have);
                    $standing -= $n;
                }
                if ($n > 0) {
                    $value = intdiv((int) $it['price'] * $n, $have);
                    $gone[] = array_replace($it, ['capacity' => $n, 'price' => $value]);
                    $it = array_replace($it, ['capacity' => $have - $n, 'price' => (int) $it['price'] - $value,
                        'list_price' => intdiv((int) $it['list_price'] * ($have - $n), $have)]);
                }
                if ($n < $have) {
                    $kept[] = $it;
                }
            }
            if ($seatIds || $standing > 0) {
                throw new BoxOfficeError('Kursi yang dihapus bukan milik pesanan ini. Muat ulang dulu.', 'unknown_seat', 409);
            }
            if (! $gone) {
                throw new BoxOfficeError('Pilih dulu kursi yang mau dihapus.');
            }
            if (! $kept) {
                throw new BoxOfficeError('Itu semua isi pesanannya. Pakai Hapus pesanan.', 'all_removed');
            }

            // ── the money ──
            $compliment = (bool) array_filter($order['payments'] ?? [], fn ($p) => empty($p['void']) && ($p['method'] ?? '') === 'compliment');
            $amount = array_sum(array_column($gone, 'price'));
            $total = (int) $order['total'] - $amount;
            if ($total <= 0 && ! $compliment) {
                throw new BoxOfficeError('Sisa pesanannya jadi Rp0. Hapus pesanannya, lalu catat ulang sebagai Compliment.', 'no_price');
            }
            if ($paid) {
                $this->requireCorrector($by, 'menghapus kursi yang sudah dibayar');
            }
            $back = max(0, self::paid($order) - $total);
            $method = (string) ($in['method'] ?? '');
            if ($back > 0 && $method !== '') {
                if ($this->role($by['id']) !== 'manajemen') {
                    throw new BoxOfficeError('Hanya Manajemen yang boleh mengembalikan uang.', 'role_not_allowed', 403);
                }
                $order['payments'][] = ['key' => $in['key'], 'method' => $method, 'amount' => -$back,
                    'at' => gmdate('c'), 'by' => $by['name'], 'by_id' => $by['id'], 'reason' => $in['reason']];
            } elseif ($back > 0) {
                $this->requireCorrector($by, 'mengoreksi pembayaran');
                $this->lowerPayments($order, $back, $in['reason'], $by);
            }

            if ($paid) {
                $this->releaseTickets($orderId, $gone);
            } else {
                $this->dropHolds($orderId, $gone);
            }
            $order['items'] = $kept;
            $order['subtotal'] = $order['total'] = $total;
            $order['added_keys'][] = $in['key'];
            // an addition with a place gone can no longer be taken back as a whole
            $touched = array_filter(array_column($gone, 'added'));
            foreach ($order['additions'] ?? [] as $i => $a) {
                if (in_array($a['key'], $touched, true) && empty($a['undone'])) {
                    $order['additions'][$i]['undone'] = ['at' => gmdate('c'), 'by' => $by['name']];
                }
            }
            $names = array_map(fn ($i) => match (true) {
                ($i['kind'] ?? '') === 'extra' => $i['capacity'].' kursi ekstra ('.$i['label'].')',
                $i['seat_id'] === '' => $i['capacity'].' tiket '.$i['tier'],
                default => 'kursi '.$i['label'],
            }, $gone);
            $order['log'][] = self::entry($by, 'places_removed', implode(', ', $names).' (-'.self::rp($amount)
                .($back > 0 ? ($method !== '' ? ', uang kembali '.self::rp($back).' '.$method : ', pembayaran dikurangi '.self::rp($back)) : '').') · '.$in['reason']);

            if ($paid) {
                if (isset($order['payment'])) {
                    $order['payment']['paid_amount'] = $total;
                }
                $this->shop->saveOrder($order);

                return $order;
            }

            // a DP that covers what is left makes the order paid
            return $this->rebalance($order, $by);
        }));
    }

    /** Money written down but never received: the latest payments shrink, the old lines stay struck out. */
    private function lowerPayments(array &$order, int $amount, string $reason, array $by): void
    {
        $void = ['at' => gmdate('c'), 'by' => $by['name'], 'reason' => $reason];
        for ($i = count($order['payments']) - 1; $i >= 0 && $amount > 0; $i--) {
            $old = $order['payments'][$i];
            if (! empty($old['void']) || (int) $old['amount'] <= 0) {
                continue;
            }
            $less = min($amount, (int) $old['amount']);
            $amount -= $less;
            $order['payments'][$i]['void'] = $void;
            if ((int) $old['amount'] > $less) {
                $order['payments'][] = ['key' => TicketShop::uid('fix'), 'amount' => (int) $old['amount'] - $less, 'reason' => $reason] + $old;
            }
        }
    }

    /** How many people these lines are for. */
    private static function people(array $items): int
    {
        return array_sum(array_map(fn ($i) => max(1, (int) ($i['capacity'] ?? 1)), $items));
    }

    /** Chairs of an unpaid booking go back on sale. */
    private function dropHolds(string $orderId, array $items): void
    {
        foreach ($items as $it) {
            if ($it['seat_id'] !== '') {
                $this->db()->delete('DELETE FROM `'.TicketSchema::table('seat_holds').'` WHERE order_id = ? AND seat_id = ?', [$orderId, $it['seat_id']]);
            }
        }
    }

    /**
     * Upgrade or downgrade: give up places of a booking and take the same number
     * elsewhere. `change` is how the total moves, chosen by the crew: up (the
     * guest pays the difference), 0 (the price stays) or down (money goes back,
     * Manajemen only, kept as a negative payment line).
     *
     * @param  array{key:string,give:array{seat_ids?:list<string>,standing?:int},seats?:list<array>,general?:list<array>,change:int,method?:string,reason?:string}  $in
     * @return array<string,mixed> the order
     */
    public function exchange(string $orderId, array $in, array $by): array
    {
        $this->shop->sweepHolds();

        return $this->atomic(fn () => $this->records->write(function () use ($orderId, $in, $by) {
            $order = $this->crewOrder($orderId);
            if (in_array($in['key'], $order['added_keys'] ?? [], true)) {
                return $order; // the same button press arriving twice
            }
            $paid = $order['payment_status'] === 'Paid';
            if (! $paid) {
                $this->requirePending($order);
            }
            $this->requireNoRefund($orderId);
            $eventId = (string) $order['event_id'];
            $change = (int) $in['change'];
            $method = (string) ($in['method'] ?? '');
            $reason = trim((string) ($in['reason'] ?? ''));

            // ── what is given up ──
            $seatIds = array_values($in['give']['seat_ids'] ?? []);
            $standing = (int) ($in['give']['standing'] ?? 0);
            $kept = [];
            $gone = [];
            $released = 0;
            $found = 0;
            foreach ($order['items'] as $it) {
                if ($it['seat_id'] !== '') {
                    if (in_array($it['seat_id'], $seatIds, true)) {
                        $gone[] = $it;
                        $released += (int) $it['price'];
                        $found++;
                    } else {
                        $kept[] = $it;
                    }

                    continue;
                }
                if (($it['kind'] ?? '') === 'extra') {
                    $kept[] = $it;

                    continue;
                }
                $have = max(1, (int) ($it['capacity'] ?? 1));
                $n = min($standing, $have);
                $standing -= $n;
                if ($n > 0) {
                    $value = intdiv((int) $it['price'] * $n, $have);
                    $gone[] = array_replace($it, ['capacity' => $n, 'price' => $value]);
                    $released += $value;
                    $it = array_replace($it, ['capacity' => $have - $n, 'price' => (int) $it['price'] - $value,
                        'list_price' => intdiv((int) $it['list_price'] * ($have - $n), $have)]);
                }
                if ($n < $have) {
                    $kept[] = $it;
                }
            }
            if ($found !== count($seatIds) || $standing > 0) {
                throw new BoxOfficeError('Tiket yang ditukar bukan milik pesanan ini.', 'unknown_seat');
            }
            $places = self::people(...);
            if (! $gone) {
                throw new BoxOfficeError('Pilih dulu tiket yang mau ditukar.');
            }

            // ── what is taken instead ──
            $classes = [];
            foreach ($this->ems->emsRows('ticketClasses', ['event_id' => $eventId]) as $c) {
                $classes[$c['id']] = $c;
            }
            $new = [...$this->seatItems($eventId, $in['seats'] ?? [], $classes), ...$this->standingItems($eventId, $in['general'] ?? [], $classes)];
            $this->requireNotLeft($order, array_column($new, 'seat_id'));
            if ($places($new) !== $places($gone)) {
                throw new BoxOfficeError('Penggantinya harus '.$places($gone).' tiket juga. Untuk menambah orang pakai Tambah meja.', 'count_differs');
            }

            // ── the money ──
            $compliment = (bool) array_filter($order['payments'] ?? [], fn ($p) => empty($p['void']) && ($p['method'] ?? '') === 'compliment');
            if ($compliment && $change !== 0) {
                throw new BoxOfficeError('Pesanan compliment tetap Rp0.', 'compliment');
            }
            $value = $released + $change;
            $total = (int) $order['total'] + $change;
            if ($value < 0 || ($total <= 0 && ! $compliment)) {
                throw new BoxOfficeError('Pengembalian lebih besar daripada harga tiket yang ditukar.', 'bad_amount');
            }
            if ($change < 0) {
                $this->requireCorrector($by, 'menurunkan harga');
            }
            $back = max(0, self::paid($order) - $total);
            if ($back > 0 && $this->role($by['id']) !== 'manajemen') {
                throw new BoxOfficeError('Hanya Manajemen yang boleh mengembalikan uang. Pilih harga tetap.', 'role_not_allowed', 403);
            }
            $takes = $paid && $change > 0;
            if (($takes || $back > 0) && ($method === '' || $method === 'compliment')) {
                throw new BoxOfficeError($back > 0 ? 'Pilih cara mengembalikan uangnya.' : 'Pesanan ini sudah lunas: selisihnya dibayar sekarang. Pilih metode bayar.', 'payment_required');
            }

            // the new lines carry exactly the value of the old ones plus the change, shared per person
            $left = $value;
            $rest = $places($new);
            foreach ($new as &$it) {
                $pax = max(1, (int) ($it['capacity'] ?? 1));
                $it['price'] = intdiv($left * $pax, $rest);
                $it['price_reason'] = $it['price'] === $it['list_price'] ? '' : ($reason !== '' ? $reason : 'Tukar tiket');
                $left -= $it['price'];
                $rest -= $pax;
            }
            unset($it);

            if ($paid) {
                $this->releaseTickets($orderId, $gone);
            } else {
                $this->dropHolds($orderId, $gone);
            }

            $label = fn (array $items) => implode(', ', array_map(fn ($i) => $i['seat_id'] === '' ? $i['capacity'].' tiket '.$i['tier'] : 'kursi '.$i['label'].' ('.$i['tier'].')', $items));
            $order['items'] = [...$kept, ...$new];
            $order['subtotal'] = $order['total'] = $total;
            $order['added_keys'][] = $in['key'];
            $money = match (true) {
                $back > 0 => 'uang kembali '.self::rp($back).', '.$method,
                $change > 0 => '+'.self::rp($change).($takes ? ', '.$method : ''),
                $change < 0 => '-'.self::rp(-$change),
                default => 'harga tetap',
            };
            $order['log'][] = self::entry($by, 'exchanged', $label($gone).' → '.$label($new).' ('.$money.')'.($reason !== '' ? ' · '.$reason : ''));
            if ($takes || $back > 0) {
                $order['payments'][] = ['key' => $in['key'], 'method' => $method, 'amount' => $back > 0 ? -$back : $change,
                    'at' => gmdate('c'), 'by' => $by['name'], 'by_id' => $by['id'], 'reason' => $reason !== '' ? $reason : 'Tukar tiket'];
            }

            if ($paid) {
                if ($takes || $back > 0) {
                    $order['payment'] = ['status' => 'PAID', 'payment_method' => $method, 'paid_amount' => $total];
                } elseif (isset($order['payment'])) {
                    $order['payment']['paid_amount'] = $total;
                }
                $this->shop->issueTickets($order, $new);

                return $order;
            }
            $this->shop->saveOrder($order);
            foreach ($new as $it) {
                if ($it['seat_id'] !== '') {
                    $this->bindSeat($eventId, $it['seat_id'], $orderId);
                }
            }

            // a DP that covers the cheaper total makes the order paid
            return $this->rebalance($order, $by);
        }));
    }

    /** Cancel the tickets of places given up in a paid order and put them back on sale. */
    private function releaseTickets(string $orderId, array $gone): void
    {
        $this->requireNotLeft($this->ems->emsRow('orders', $orderId) ?? [], array_column($gone, 'seat_id'));
        $live = array_values(array_filter($this->ems->emsRows('tickets', ['order_item_id' => $orderId]), fn ($t) => ($t['status'] ?? '') !== 'Cancelled'));
        $scanned = $this->arrived(array_column($live, 'id'));
        $in = fn (array $t) => ($t['status'] ?? '') === 'Checked-In' || isset($scanned[$t['id']]);
        $drop = [];
        foreach ($gone as $it) {
            $want = $it['seat_id'] !== '' ? 1 : (int) $it['capacity'];
            foreach ($live as $t) {
                $same = $it['seat_id'] !== '' ? ($t['seat_id'] ?? '') === $it['seat_id']
                    : ($t['seat_id'] ?? '') === '' && (($t['kind'] ?? '') === 'extra') === (($it['kind'] ?? '') === 'extra')
                        && (($it['kind'] ?? '') !== 'extra' || ($t['seat_label'] ?? '') === $it['label']) && ($t['ticket_class_id'] ?? '') === $it['class_id'] && ! $in($t);
                if ($want === 0 || ! $same || isset($drop[$t['id']])) {
                    continue;
                }
                if ($in($t)) {
                    throw new BoxOfficeError('Tamu di kursi '.$it['label'].' sudah masuk, jadi tiketnya tidak bisa ditukar atau dibatalkan. Batalkan masuknya dulu.', 'checked_in', 409);
                }
                $drop[$t['id']] = $t;
                $want--;
            }
            if ($want > 0 && $it['seat_id'] === '') {
                throw new BoxOfficeError('Tamunya sudah masuk, jadi tiketnya tidak bisa ditukar atau dibatalkan. Batalkan masuknya dulu.', 'checked_in', 409);
            }
            if ($it['seat_id'] !== '' && ($seat = $this->ems->emsRow('seats', $it['seat_id']))) {
                $seat['status'] = 'Available';
                $this->ems->emsSetSeatStatus($it['seat_id'], 'Available', $seat, $this->ems->nowMs());
            }
        }
        $back = [];
        foreach ($drop as $t) {
            $t['status'] = 'Cancelled';
            $this->ems->emsSetTicketStatus((string) $t['id'], 'Cancelled', $t, $this->ems->nowMs());
            $back[$t['ticket_class_id']] = ($back[$t['ticket_class_id']] ?? 0) + 1;
        }
        foreach ($back as $classId => $n) {
            if ($c = $this->ems->emsRow('ticketClasses', (string) $classId)) {
                $c['sold'] = max(0, (int) $c['sold'] - $n);
                $this->ems->emsSetClassSold((string) $classId, $c['sold'], $c, $this->ems->nowMs());
            }
        }
    }

    /** Rupiah received and not voided. */
    public static function paid(array $order): int
    {
        return array_sum(array_map(fn ($p) => empty($p['void']) ? (int) $p['amount'] : 0, $order['payments'] ?? []));
    }

    /**
     * File a proof of payment (photo or PDF) with a booking. Kept in the event
     * module's file store; the order holds only the pointer.
     *
     * @param  array{dataBase64:string, fileName?:string, mimeType?:string}  $file
     */
    public function addProof(string $orderId, array $file, array $by): array
    {
        $this->crewOrder($orderId); // no file is written for an order that is not ours

        try {
            $saved = $this->files->save($file);
        } catch (RuntimeException $e) {
            throw new BoxOfficeError($e->getMessage(), 'invalid_file');
        }

        return $this->atomic(function () use ($orderId, $saved, $by) {
            $order = $this->crewOrder($orderId);
            if (count(self::proofs($order)) >= self::MAX_PROOFS) {
                throw new BoxOfficeError('Bukti bayar pesanan ini sudah '.self::MAX_PROOFS.'. Hapus yang salah dulu.', 'too_many', 409);
            }
            $order['proofs'][] = ['key' => $saved['key'], 'name' => $saved['name'], 'at' => $saved['at'], 'by' => $by['name']];
            $order['log'][] = self::entry($by, 'proof_added');
            $this->shop->saveOrder($order);

            return $order;
        });
    }

    /** A wrong upload is taken off the order; the file and who did it stay on record. */
    public function removeProof(string $orderId, string $key, array $by): array
    {
        $this->requireCorrector($by, 'menghapus bukti bayar');

        return $this->atomic(function () use ($orderId, $key, $by) {
            $order = $this->crewOrder($orderId);
            foreach ($order['proofs'] ?? [] as $i => $p) {
                if ($p['key'] === $key && empty($p['void'])) {
                    $order['proofs'][$i]['void'] = ['at' => gmdate('c'), 'by' => $by['name']];
                    $order['log'][] = self::entry($by, 'proof_removed');
                    $this->shop->saveOrder($order);

                    return $order;
                }
            }
            throw new BoxOfficeError('Bukti ini sudah tidak ada. Muat ulang dulu.', 'not_found', 404);
        });
    }

    /** Only a proof of this very order: the same store holds staff documents. */
    public function proofFile(string $orderId, string $key): Response
    {
        if (! in_array($key, array_column(self::proofs($this->crewOrder($orderId)), 'key'), true)) {
            throw new BoxOfficeError('Bukti tidak ditemukan.', 'not_found', 404);
        }

        return $this->files->stream($key);
    }

    /** @return list<array{key:string,name:string,at:string,by:string}> */
    private static function proofs(array $order): array
    {
        return array_values(array_filter($order['proofs'] ?? [], fn ($p) => empty($p['void'])));
    }

    /**
     * The extra chairs of an order and the table each stands at. One booked before
     * tables could be chosen counts for the table its note names ("R3", "meja 34").
     *
     * @param  list<array{meja:string,floor:string}>  $seats  the chairs of the plan
     * @return list<array{line:int,note:string,qty:int,price:int,tier:string,left:bool,meja:string,floor:string}>
     */
    private static function extras(array $o, array $seats): array
    {
        $out = [];
        foreach ($o['items'] ?? [] as $n => $i) {
            if (($i['kind'] ?? '') !== 'extra') {
                continue;
            }
            $note = (string) ($i['label'] ?? '');
            $at = ['meja' => (string) ($i['meja'] ?? ''), 'floor' => (string) ($i['floor'] ?? '')];
            if ($at['meja'] === '') {
                $name = preg_replace('/^meja\s+/', '', mb_strtolower(trim($note)));
                $found = [];
                foreach ($seats as $s) {
                    if (($s['meja'] ?? '') !== '' && mb_strtolower((string) $s['meja']) === $name) {
                        $found[(string) ($s['floor'] ?? '1')] = (string) $s['meja'];
                    }
                }
                // the same name on two floors: leave it for the crew to choose
                if (count($found) === 1) {
                    $at = ['meja' => reset($found), 'floor' => (string) array_key_first($found)];
                }
            }
            $out[] = ['line' => $n, 'note' => $note, 'qty' => (int) ($i['capacity'] ?? 1), 'price' => (int) ($i['price'] ?? 0), 'tier' => (string) ($i['tier'] ?? ''),
                'left' => ! empty($i['left_at'])] + $at;
        }

        return $out;
    }

    /** What the screens show of an order's money. */
    private static function money(array $o): array
    {
        $status = (string) ($o['payment_status'] ?? '');
        $payments = $o['payments'] ?? [];
        $live = array_values(array_filter($payments, fn ($p) => empty($p['void'])));
        // the shop and the old sales form keep no payment lines
        $paid = self::received($o);

        return [
            'proofs' => self::proofs($o),
            // seats added later that can still be taken back
            'additions' => array_values(array_map(fn ($a) => array_diff_key($a, ['places' => 1]), array_filter($o['additions'] ?? [], fn ($a) => empty($a['undone'])))),
            'voucher' => (string) ($o['voucher'] ?? ''),
            // what a compliment order would have cost; its total stays 0, so no money is counted
            'free_value' => array_filter($live, fn ($p) => ($p['method'] ?? '') === 'compliment')
                ? array_sum(array_map(fn ($i) => (int) ($i['list_price'] ?? 0), $o['items'] ?? [])) : 0,
            'lines' => array_values(array_map(fn ($i) => [
                'seat_id' => (string) ($i['seat_id'] ?? ''), 'price' => (int) ($i['price'] ?? 0), 'capacity' => max(1, (int) ($i['capacity'] ?? 1)), 'kind' => (string) ($i['kind'] ?? ''),
            ], $o['items'] ?? [])),
            'log' => array_values(array_map(fn ($l) => [
                'at' => $l['at'] ?? null, 'by' => (string) ($l['by'] ?? ''), 'action' => (string) ($l['action'] ?? ''), 'note' => (string) ($l['note'] ?? ''),
            ], $o['log'] ?? [])),
            'paid' => $paid,
            'remaining' => $status === 'Pending' ? max(0, (int) ($o['total'] ?? 0) - $paid) : 0,
            'method' => (string) ($o['payment']['payment_method'] ?? ($live ? $live[count($live) - 1]['method'] : '')),
            'payments' => array_map(fn ($p) => [
                'key' => (string) ($p['key'] ?? ''), 'method' => (string) ($p['method'] ?? ''), 'amount' => (int) ($p['amount'] ?? 0),
                'at' => $p['at'] ?? null, 'by' => (string) ($p['by'] ?? ''), 'void' => ! empty($p['void']),
            ], $payments),
        ];
    }

    /** Receive money for a booking: a part (DP) or, without an amount, all that is left. */
    public function pay(string $orderId, array $payment, array $by): array
    {
        return $this->atomic(function () use ($orderId, $payment, $by) {
            $order = $this->crewOrder($orderId);
            foreach ($order['payments'] ?? [] as $p) {
                if (($p['key'] ?? '') !== $payment['key']) {
                    continue;
                }
                // a late repeat of a request whose payment was voided must not pay again
                if (! empty($p['void'])) {
                    throw new BoxOfficeError('Pembayaran ini sudah pernah dibatalkan. Muat ulang lalu catat lagi.', 'payment_voided', 409);
                }

                return $order; // the same button press arriving twice
            }
            if ($order['payment_status'] === 'Paid') {
                throw new BoxOfficeError('Pesanan ini sudah lunas.', 'already_paid', 409);
            }
            $this->requirePending($order);
            $this->requireNoRefund($orderId);

            return $this->settle($order, $payment, $by);
        });
    }

    /**
     * Release a booking that is not fully paid. With a DP on it, Manajemen says
     * the DP is forfeited; a DP that goes back to the guest is voided first.
     */
    public function cancel(string $orderId, string $reason, array $by, bool $forfeit = false): array
    {
        return $this->atomic(function () use ($orderId, $reason, $by, $forfeit) {
            $order = $this->crewOrder($orderId);
            $this->requirePending($order);
            $this->requireNoRefund($orderId);
            if (($dp = self::paid($order)) > 0) {
                if (! $forfeit) {
                    throw new BoxOfficeError('Pesanan ini sudah ada DP. Nyatakan DP hangus, atau batalkan dulu pembayarannya kalau DP dikembalikan.', 'has_dp', 409);
                }
                if ($this->role($by['id']) !== 'manajemen') {
                    throw new BoxOfficeError('Hanya Manajemen yang boleh menghanguskan DP.', 'role_not_allowed', 403);
                }
                $order['dp_forfeited'] = $dp;
            }
            $order['payment_status'] = 'Failed';
            $order['cancel_reason'] = $reason;
            $order['cancelled_at'] = gmdate('c');
            $order['log'][] = self::entry($by, isset($order['dp_forfeited']) ? 'dp_forfeited' : 'cancelled', $reason);
            $this->shop->saveOrder($order);
            $this->db()->delete('DELETE FROM `'.TicketSchema::table('seat_holds').'` WHERE order_id = ?', [$orderId]);

            return $order;
        });
    }

    /**
     * Put right what the counter typed wrong: a payment line (method, amount),
     * the price of the order, or the whole order ("Hapus"). The old line stays,
     * marked void, so the money trail still shows what was recorded first.
     *
     * @param  array{reason:string, total?:int, payment?:array{key:string, method:string, amount:int}, remove?:bool}  $in
     */
    public function correct(string $orderId, array $in, array $by): array
    {
        $this->requireCorrector($by, 'mengoreksi pesanan');

        return $this->atomic(function () use ($orderId, $in, $by) {
            $order = $this->crewOrder($orderId);
            $this->requireNoRefund($orderId);
            if (! in_array($order['payment_status'], ['Pending', 'Paid'], true)) {
                throw new BoxOfficeError('Pesanan ini sudah dibatalkan.', 'not_pending', 409);
            }
            $reason = $in['reason'];
            $void = ['at' => gmdate('c'), 'by' => $by['name'], 'reason' => $reason];

            if (! empty($in['remove'])) {
                foreach ($order['payments'] ?? [] as $i => $p) {
                    if (empty($p['void'])) {
                        $order['payments'][$i]['void'] = $void + ['removed' => true];
                    }
                }
                if ($order['payment_status'] === 'Paid') {
                    $this->takeBack($order, $by, false);
                }
                $order['payment_status'] = 'Failed';
                $order['cancel_reason'] = $reason;
                $order['cancelled_at'] = gmdate('c');
                $order['log'][] = self::entry($by, 'removed', $reason);
                $this->shop->saveOrder($order);
                $this->db()->delete('DELETE FROM `'.TicketSchema::table('seat_holds').'` WHERE order_id = ?', [$orderId]);

                return $order;
            }

            if (isset($in['payment'])) {
                $fix = $in['payment'];
                $at = null;
                foreach ($order['payments'] ?? [] as $i => $p) {
                    if (empty($p['void']) && ($p['key'] ?? '') === $fix['key']) {
                        $at = $i;
                    }
                }
                if ($at === null) {
                    throw new BoxOfficeError('Pembayaran ini sudah berubah. Muat ulang dulu.', 'payment_voided', 409);
                }
                $old = $order['payments'][$at];
                if ((int) $old['amount'] < 0) {
                    throw new BoxOfficeError('Catatan uang kembali tidak bisa diubah.', 'refund_line', 409);
                }
                if ($old['method'] === 'compliment' || $fix['method'] === 'compliment') {
                    throw new BoxOfficeError('Compliment tidak bisa diubah. Hapus pembayarannya, lalu catat ulang.', 'compliment');
                }
                if ($fix['amount'] > (int) $order['total'] - self::paid($order) + (int) $old['amount']) {
                    throw new BoxOfficeError('Nominal melebihi total pesanan. Ubah harganya dulu.', 'bad_amount');
                }
                $order['payments'][$at]['void'] = $void;
                // same day and same cashier: only what was typed wrong changes
                $order['payments'][] = ['key' => TicketShop::uid('fix'), 'method' => $fix['method'], 'amount' => $fix['amount'], 'reason' => $reason] + array_diff_key($old, ['void' => 1]);
                $order['log'][] = self::entry($by, 'payment_corrected', $old['method'].' '.self::rp((int) $old['amount']).' → '.$fix['method'].' '.self::rp($fix['amount']).' · '.$reason);
            }

            if (isset($in['total'])) {
                $total = $in['total'];
                if ($total < self::paid($order)) {
                    throw new BoxOfficeError('Uang yang sudah diterima lebih besar dari harga baru. Ubah pembayarannya dulu.', 'bad_amount');
                }
                // whole rupiah, shared like the old prices; the last item takes the rest
                $before = (int) array_sum(array_column($order['items'], 'price'));
                $left = $total;
                $last = count($order['items']) - 1;
                foreach ($order['items'] as $i => $it) {
                    $price = $i === $last ? $left : ($before > 0 ? intdiv((int) $it['price'] * $total, $before) : intdiv($total, $last + 1));
                    $order['items'][$i]['price'] = $price;
                    $order['items'][$i]['price_reason'] = $reason;
                    $left -= $price;
                }
                $was = (int) $order['total'];
                $order['subtotal'] = $order['total'] = $total;
                $order['log'][] = self::entry($by, 'price_corrected', self::rp($was).' → '.self::rp($total).' · '.$reason);
            }

            return $this->rebalance($order, $by);
        });
    }

    /**
     * Bring a cancelled or removed booking back as it was, as long as nobody
     * took its places meanwhile. Payments struck out by the removal count again;
     * a paid one gets new tickets (the old QR codes stay dead).
     */
    public function restore(string $orderId, array $by): array
    {
        $this->shop->sweepHolds();

        return $this->atomic(function () use ($orderId, $by) {
            $order = $this->crewOrder($orderId);
            if ($order['payment_status'] !== 'Failed') {
                throw new BoxOfficeError('Pesanan ini tidak sedang dibatalkan. Muat ulang dulu.', 'not_cancelled', 409);
            }
            $this->requireNoRefund($orderId);
            $eventId = (string) $order['event_id'];
            $this->event($eventId);

            $ended = array_values(array_filter($order['log'] ?? [], fn ($l) => in_array($l['action'] ?? '', ['cancelled', 'dp_forfeited', 'removed'], true)));
            $removed = ($ended ? $ended[count($ended) - 1]['action'] : '') === 'removed';
            foreach ($order['payments'] ?? [] as $i => $p) {
                $void = $p['void'] ?? null;
                // orders removed before the mark existed: struck out in the same moment, for the same reason
                $same = is_array($void) && (! empty($void['removed']) || (($void['reason'] ?? null) === ($order['cancel_reason'] ?? '')
                    && abs(strtotime((string) ($void['at'] ?? '')) - strtotime((string) ($order['cancelled_at'] ?? ''))) <= 2));
                if ($removed && $same) {
                    unset($order['payments'][$i]['void']);
                }
            }
            $live = array_filter($order['payments'] ?? [], fn ($p) => empty($p['void']));
            if ($live) {
                $this->requireCorrector($by, 'memulihkan pesanan yang sudah ada uangnya');
            }

            $classes = [];
            foreach ($this->ems->emsRows('ticketClasses', ['event_id' => $eventId]) as $c) {
                $classes[$c['id']] = $c;
            }
            $standing = [];
            foreach ($order['items'] as $it) {
                if ($it['seat_id'] !== '') {
                    $this->requireFree($this->seat($eventId, $it['seat_id']));
                } elseif (($it['kind'] ?? '') !== 'extra') {
                    $standing[$it['class_id']] = ($standing[$it['class_id']] ?? 0) + max(1, (int) ($it['capacity'] ?? 1));
                }
            }
            // refuses when the quota is gone
            $this->standingItems($eventId, array_map(fn ($id, $qty) => ['class_id' => (string) $id, 'qty' => $qty], array_keys($standing), $standing), $classes);

            $order['payment_status'] = 'Pending';
            unset($order['cancel_reason'], $order['cancelled_at'], $order['dp_forfeited']);
            $order['log'][] = self::entry($by, 'restored');
            foreach ($order['items'] as $it) {
                if ($it['seat_id'] !== '') {
                    $this->bindSeat($eventId, $it['seat_id'], $orderId);
                }
            }
            if (array_filter($live, fn ($p) => ($p['method'] ?? '') === 'compliment')) {
                $order['payment'] = ['status' => 'PAID', 'payment_method' => 'compliment', 'paid_amount' => 0];
                $order['payment_status'] = 'Paid';
                $order['paid_at'] = gmdate('c');
                $this->shop->issueTickets($order);

                return $order;
            }

            return $this->rebalance($order, $by);
        });
    }

    /** After a correction: fully paid gets tickets, no longer fully paid loses them. */
    private function rebalance(array $order, array $by): array
    {
        $paid = self::paid($order);
        $full = $paid > 0 && $paid >= (int) $order['total'];
        if ($order['payment_status'] === 'Paid') {
            if (! $full) {
                $this->takeBack($order, $by, false);
            } elseif ($full) {
                $last = array_values(array_filter($order['payments'], fn ($p) => empty($p['void'])));
                $order['payment'] = ['status' => 'PAID', 'payment_method' => $last[count($last) - 1]['method'], 'paid_amount' => (int) $order['total']];
            }
            $this->shop->saveOrder($order);

            return $order;
        }
        if (! $full) {
            $this->shop->saveOrder($order);

            return $order;
        }
        $last = array_values(array_filter($order['payments'], fn ($p) => empty($p['void'])));
        $method = $last[count($last) - 1]['method'];
        $order['payment'] = ['status' => 'PAID', 'payment_method' => $method, 'paid_amount' => (int) $order['total']];
        $order['payment_status'] = 'Paid';
        $order['paid_at'] = gmdate('c');
        $order['log'][] = self::entry($by, 'paid', $method);
        $this->shop->issueTickets($order);

        return $order;
    }

    private function requireMoneyRole(array $by, string $what): void
    {
        if ($this->role($by['id']) !== 'manajemen' && ! $this->access->hasModule($by['id'], 'finance')) {
            throw new BoxOfficeError('Hanya Manajemen atau Finance yang boleh '.$what.'.', 'role_not_allowed', 403);
        }
    }

    /** Money already recorded may also be put right by the Reservasi crew; every change is logged. */
    private function requireCorrector(array $by, string $what): void
    {
        if (! $this->seller->may($by['id'])) {
            $this->requireMoneyRole($by, $what);
        }
    }

    /**
     * The guest's name or number typed wrong (the tickets carry the name too),
     * or what the guest gets with the ticket: `jenis` paket | tiket_saja | open_bill.
     *
     * @param  array{name:string, phone?:?string, jenis?:?string}  $in
     */
    public function updateContact(string $orderId, array $in, array $by): array
    {
        return $this->atomic(function () use ($orderId, $in, $by) {
            $order = $this->crewOrder($orderId);
            $name = trim($in['name']);
            $phone = trim((string) ($in['phone'] ?? ''));
            $was = [(string) ($order['buyer_name'] ?? ''), (string) ($order['phone'] ?? '')];
            $notes = [];
            if ($name !== $was[0]) {
                $notes[] = 'Nama: '.$was[0].' → '.$name;
            }
            if ($phone !== $was[1]) {
                $notes[] = 'No. HP: '.($was[1] ?: '(kosong)').' → '.($phone ?: '(kosong)');
            }
            $kinds = ['paket' => 'Menu Paket', 'tiket_saja' => 'Ticket Only', 'open_bill' => 'Open Bill', 'voucher_makan' => 'Voucher Makan'];
            $kind = match (true) {
                ! empty($order['voucher_makan']) => 'voucher_makan',
                ! empty($order['open_bill']) => 'open_bill',
                ! empty($order['ticket_only']) => 'tiket_saja',
                default => 'paket',
            };
            if (($to = $in['jenis'] ?? null) && $to !== $kind) {
                $order['ticket_only'] = $to === 'tiket_saja';
                $order['open_bill'] = $to === 'open_bill';
                $order['voucher_makan'] = $to === 'voucher_makan';
                $notes[] = 'Jenis: '.$kinds[$kind].' → '.$kinds[$to];
            }
            // sent = the new text (empty clears it); left out = leave it as it is
            if (array_key_exists('voucher', $in)) {
                $voucher = trim((string) $in['voucher']);
                $had = (string) ($order['voucher'] ?? '');
                if ($voucher !== $had) {
                    $order['voucher'] = $voucher;
                    $notes[] = 'Voucher snack: '.($had ?: '(tidak ada)').' → '.($voucher ?: '(tidak ada)');
                }
            }
            if (! $notes) {
                return $order;
            }
            $order['buyer_name'] = $name;
            $order['phone'] = $phone;
            $order['log'][] = self::entry($by, 'contact_corrected', implode('; ', $notes));
            $this->shop->saveOrder($order);
            foreach ($this->ems->emsRows('tickets', ['order_item_id' => $orderId]) as $t) {
                $t['buyer_name'] = $name;
                $this->ems->emsSetTicketStatus((string) $t['id'], (string) $t['status'], $t, $this->ems->nowMs());
            }

            return $order;
        });
    }

    /** A paid order goes back to unpaid: tickets cancelled, seats held again. */
    private function takeBack(array &$order, array $by, bool $compliment): void
    {
        $orderId = (string) $order['id'];
        $this->requireNobodyLeft($order);
        $tickets = $this->ems->emsRows('tickets', ['order_item_id' => $orderId]);
        if (array_filter($tickets, fn ($t) => ($t['status'] ?? '') === 'Checked-In') || $this->arrived(array_column($tickets, 'id'))) {
            throw new BoxOfficeError('Sudah ada tamu yang masuk dengan tiket ini. Batalkan masuknya dulu.', 'checked_in', 409);
        }
        $back = [];
        foreach ($tickets as $t) {
            if (($t['status'] ?? '') === 'Cancelled') {
                continue;
            }
            $t['status'] = 'Cancelled';
            $this->ems->emsSetTicketStatus((string) $t['id'], 'Cancelled', $t, $this->ems->nowMs());
            $back[$t['ticket_class_id']] = ($back[$t['ticket_class_id']] ?? 0) + 1;
        }
        foreach ($back as $classId => $n) {
            if ($c = $this->ems->emsRow('ticketClasses', (string) $classId)) {
                $c['sold'] = max(0, (int) $c['sold'] - $n);
                $this->ems->emsSetClassSold((string) $classId, $c['sold'], $c, $this->ems->nowMs());
            }
        }

        foreach ($order['items'] as &$it) {
            if ($compliment) {
                $it['price'] = $it['list_price'];
            }
            if ($it['seat_id'] === '') {
                continue;
            }
            if ($seat = $this->ems->emsRow('seats', $it['seat_id'])) {
                $seat['status'] = 'Available';
                $this->ems->emsSetSeatStatus($it['seat_id'], 'Available', $seat, $this->ems->nowMs());
            }
            $this->bindSeat((string) $order['event_id'], $it['seat_id'], $orderId);
        }
        unset($it);
        $order['subtotal'] = $order['total'] = array_sum(array_column($order['items'], 'price'));
        $order['payment_status'] = 'Pending';
        unset($order['paid_at'], $order['payment']);
    }

    /**
     * A payment recorded wrongly is voided, never deleted; without a key the
     * latest one. A booking that was fully paid goes back to not fully paid: its
     * tickets stop working and its seats are held again.
     */
    public function voidPayment(string $orderId, string $reason, array $by, ?string $key = null): array
    {
        $this->requireCorrector($by, 'membatalkan pembayaran');

        return $this->atomic(function () use ($orderId, $reason, $by, $key) {
            $order = $this->crewOrder($orderId);
            $at = null;
            foreach ($order['payments'] ?? [] as $i => $p) {
                if (empty($p['void']) && ($key === null || ($p['key'] ?? '') === $key)) {
                    $at = $i;
                }
            }
            if ($at === null || ! in_array($order['payment_status'], ['Pending', 'Paid'], true)) {
                throw new BoxOfficeError('Pembayaran ini tidak bisa dibatalkan.', 'not_paid', 409);
            }
            if ((int) $order['payments'][$at]['amount'] < 0) {
                throw new BoxOfficeError('Catatan uang kembali tidak bisa dibatalkan.', 'refund_line', 409);
            }
            $compliment = $order['payments'][$at]['method'] === 'compliment';
            $order['payments'][$at]['void'] = ['at' => gmdate('c'), 'by' => $by['name'], 'reason' => $reason];
            $order['log'][] = self::entry($by, 'payment_voided', $reason);
            // a DP on a booking that was never fully paid has no tickets to take back
            if ($order['payment_status'] === 'Pending') {
                $this->shop->saveOrder($order);

                return $order;
            }
            $this->takeBack($order, $by, $compliment);
            $this->shop->saveOrder($order);

            return $order;
        });
    }

    /**
     * Seat a guest somewhere else in the same class; the money does not change
     * and their QR stays the same. Any order with tickets, or a crew booking.
     * Several seats move together: all of them or none.
     *
     * @param  list<array{from:string,to:string}>  $moves
     */
    public function move(string $orderId, array $moves, array $by): array
    {
        $this->shop->sweepHolds();

        return $this->atomic(fn () => $this->records->write(function () use ($orderId, $moves, $by) {
            $order = $this->ems->emsRow('orders', $orderId);
            $paid = ($order['payment_status'] ?? '') === 'Paid';
            if (! $order || (! $paid && ! (isset($order['booking_key']) && $order['payment_status'] === 'Pending'))) {
                throw new BoxOfficeError('Pesanan tidak ditemukan atau sudah dibatalkan.', 'not_found', 404);
            }
            $notes = [];
            foreach ($moves as $m) {
                $notes[] = $this->moveSeat($order, $m['from'], $m['to'], $paid);
            }
            $order['log'][] = self::entry($by, 'moved', implode(', ', $notes));
            $this->shop->saveOrder($order);

            return $order;
        }));
    }

    /** One seat of move(); returns "old → new" for the log. */
    private function moveSeat(array &$order, string $from, string $to, bool $paid): string
    {
        $orderId = (string) $order['id'];
        $eventId = (string) $order['event_id'];
        $this->requireNotLeft($order, [$from, $to]);
        $tickets = array_filter($this->ems->emsRows('tickets', ['order_item_id' => $orderId]),
            fn ($t) => ($t['status'] ?? '') !== 'Cancelled' && ($t['seat_id'] ?? '') === $from);
        $items = array_keys(array_filter($order['items'] ?? [], fn ($i) => ($i['seat_id'] ?? '') === $from));
        if (! $tickets && ! $items) {
            throw new BoxOfficeError('Kursi itu bukan milik pesanan ini.', 'unknown_seat');
        }
        $old = $this->seat($eventId, $from);
        $new = $this->seat($eventId, $to);
        $this->requireFree($new);
        if (($old['ticket_class_id'] ?? '') !== ($new['ticket_class_id'] ?? '')) {
            throw new BoxOfficeError('Pindah hanya bisa ke kursi di kelas yang sama.', 'class_differs');
        }
        $label = (string) ($new['table_no'] ?? $new['seat_no'] ?? '');

        foreach ($items as $i) {
            $order['items'][$i] = array_replace($order['items'][$i], [
                'seat_id' => $to, 'label' => $label, 'meja' => $new['meja'] ?? '', 'floor' => (string) ($new['floor'] ?? '1'),
            ]);
        }
        foreach ($tickets as $t) {
            $version = $this->records->find('tickets', (string) $t['id'])['version'];
            $this->records->updateUnlocked('tickets', (string) $t['id'], ['seat_id' => $to, 'seat_label' => $label], $version, true);
        }
        if ($paid) {
            foreach ([[$from, $old, 'Available'], [$to, $new, 'Sold']] as [$id, $seat, $status]) {
                $seat['status'] = $status;
                $this->ems->emsSetSeatStatus($id, $status, $seat, $this->ems->nowMs());
            }
        } else {
            $this->db()->delete('DELETE FROM `'.TicketSchema::table('seat_holds').'` WHERE order_id = ? AND seat_id = ?', [$orderId, $from]);
            $this->bindSeat($eventId, $to, $orderId);
        }

        return ($old['table_no'] ?? $old['seat_no'] ?? '').' → '.$label;
    }

    // ───────────────────────────── refunds and tickets ──

    /**
     * Ask to give money back on a whole order: a paid one, or a booking with a
     * DP. Nothing moves until Manajemen approves. `amount` may be less than
     * what was received; the rest stays with the house.
     *
     * @param  array{amount:int,method:string,reason:string}  $in
     * @return array<string,mixed> the request
     */
    public function requestRefund(string $orderId, array $in, array $by): array
    {
        return $this->atomic(fn () => $this->records->write(function () use ($orderId, $in, $by) {
            $order = $this->ems->emsRow('orders', $orderId);
            if (! $order || ($order['payment_status'] ?? '') === 'Failed') {
                throw new BoxOfficeError('Pesanan tidak ditemukan atau sudah dibatalkan.', 'not_found', 404);
            }
            if ($order['payment_status'] === 'Refunded') {
                throw new BoxOfficeError('Pesanan ini sudah direfund.', 'already_refunded', 409);
            }
            $received = self::received($order);
            if ($received < 1) {
                throw new BoxOfficeError('Belum ada uang masuk di pesanan ini. Cukup batalkan.', 'nothing_paid', 409);
            }
            if ($in['amount'] > $received) {
                throw new BoxOfficeError('Nominal refund tidak boleh melebihi uang masuk Rp'.number_format($received, 0, ',', '.').'.', 'bad_amount');
            }
            if (isset($this->liveRefunds()[$orderId])) {
                throw new BoxOfficeError('Refund pesanan ini sudah diajukan.', 'refund_exists', 409);
            }

            return $this->records->create('refunds', [
                'order_id' => $orderId, 'event_id' => (string) $order['event_id'], 'status' => 'Pending',
                'amount' => $in['amount'], 'method' => $in['method'], 'reason' => $in['reason'],
                'oleh' => $by['name'], 'requested_at' => gmdate('c'),
            ], $by)['record'];
        }));
    }

    /**
     * Manajemen approves and it happens at once, all or nothing: order
     * Refunded, tickets cancelled, seats free, class quota back. Also finishes
     * an old approval that only changed the request.
     *
     * @return array<string,mixed> the order
     */
    public function approveRefund(string $refundId, array $by): array
    {
        if ($this->role($by['id']) !== 'manajemen') {
            throw new BoxOfficeError('Hanya Manajemen yang boleh menyetujui refund.', 'role_not_allowed', 403);
        }
        $this->shop->sweepHolds();

        return $this->atomic(fn () => $this->records->write(function () use ($refundId, $by) {
            $refund = $this->ems->emsRow('refunds', $refundId);
            $order = $refund ? $this->ems->emsRow('orders', (string) ($refund['order_id'] ?? '')) : null;
            if (! $refund || ! $order || ($refund['status'] ?? '') === 'Rejected') {
                throw new BoxOfficeError('Pengajuan refund tidak ditemukan.', 'not_found', 404);
            }
            if ($order['payment_status'] === 'Refunded') {
                throw new BoxOfficeError('Refund ini sudah dijalankan.', 'already_refunded', 409);
            }
            if ($order['payment_status'] === 'Failed') {
                throw new BoxOfficeError('Pesanannya sudah dibatalkan.', 'not_found', 409);
            }
            $orderId = (string) $order['id'];
            $this->requireNobodyLeft($order);
            $tickets = array_filter($this->ems->emsRows('tickets', ['order_item_id' => $orderId]), fn ($t) => ($t['status'] ?? '') !== 'Cancelled');
            if (array_filter($tickets, fn ($t) => ($t['status'] ?? '') === 'Checked-In') || $this->arrived(array_column($tickets, 'id'))) {
                throw new BoxOfficeError('Sudah ada tamu yang masuk dengan tiket ini. Batalkan masuknya dulu.', 'checked_in', 409);
            }
            // requests filed before amounts existed give everything back
            $received = self::received($order);
            $amount = min((int) ($refund['amount'] ?? $received), $received);

            $back = [];
            foreach ($tickets as $t) {
                $t['status'] = 'Cancelled';
                $this->ems->emsSetTicketStatus((string) $t['id'], 'Cancelled', $t, $this->ems->nowMs());
                if (($t['seat_id'] ?? '') !== '' && ($seat = $this->ems->emsRow('seats', (string) $t['seat_id']))) {
                    $seat['status'] = 'Available';
                    $this->ems->emsSetSeatStatus((string) $t['seat_id'], 'Available', $seat, $this->ems->nowMs());
                }
                $back[$t['ticket_class_id'] ?? ''] = ($back[$t['ticket_class_id'] ?? ''] ?? 0) + 1;
            }
            foreach ($back as $classId => $n) {
                if ($c = $this->ems->emsRow('ticketClasses', (string) $classId)) {
                    $c['sold'] = max(0, (int) $c['sold'] - $n);
                    $this->ems->emsSetClassSold((string) $classId, $c['sold'], $c, $this->ems->nowMs());
                }
            }
            $this->db()->delete('DELETE FROM `'.TicketSchema::table('seat_holds').'` WHERE order_id = ?', [$orderId]);

            $now = gmdate('c');
            $order['payment_status'] = 'Refunded';
            $order['refund'] = ['amount' => $amount, 'method' => (string) ($refund['method'] ?? ''), 'at' => $now, 'by' => $by['name'], 'reason' => (string) ($refund['reason'] ?? '')];
            $order['log'][] = self::entry($by, 'refunded', (string) $amount);
            $this->shop->saveOrder($order);
            $version = $this->records->find('refunds', $refundId)['version'];
            $this->records->updateUnlocked('refunds', $refundId, ($refund['status'] ?? '') === 'Approved'
                ? ['diselesaikan_oleh' => $by['name'], 'diselesaikan_at' => $now]
                : ['status' => 'Approved', 'penyetuju' => $by['name'], 'decided_at' => $now, 'approved_at' => $now], $version, true);

            return $order;
        }));
    }

    /** @return list<array<string,mixed>> the order's tickets, for the e-ticket screen */
    /**
     * Guests of a paid order walking in without their QR at hand: brings the number
     * of this order's tickets that are inside up to `$count`. Saying the same number
     * twice changes nothing, so a repeated press cannot let in more people.
     */
    public function arrive(string $orderId, int $count, string $staff): array
    {
        return $this->atomic(function () use ($orderId, $count, $staff) {
            $order = $this->ems->emsRow('orders', $orderId);
            if (! $order) {
                throw new BoxOfficeError('Pesanan tidak ditemukan.', 'not_found', 404);
            }
            if (($order['payment_status'] ?? '') !== 'Paid') {
                throw new BoxOfficeError('Pesanan belum lunas, jadi belum punya tiket. Terima bayar dulu.', 'not_paid', 409);
            }
            $ids = array_column($this->tickets($orderId), 'id');
            if ($count > count($ids)) {
                throw new BoxOfficeError('Pesanan ini hanya punya '.count($ids).' tiket.', 'too_many');
            }
            $scanned = $this->arrived($ids);
            $inside = 0;
            $waiting = [];
            foreach ($this->tickets($orderId) as $t) {
                if ($t['status'] === 'Checked-In' || isset($scanned[$t['id']])) {
                    $inside++;
                } else {
                    $waiting[] = $t['id'];
                }
            }
            $new = array_slice($waiting, 0, max(0, $count - $inside));
            foreach ($new as $id) {
                $this->records->addCheckin(['ticket_id' => $id, 'result' => 'Valid', 'gate' => 'Pesanan'], $staff);
                $inside++;
            }
            if ($new) {
                $order['log'][] = ['at' => gmdate('c'), 'by' => $staff, 'action' => 'arrived', 'note' => count($new).' orang masuk ('.$inside.'/'.count($ids).')'];
                $this->shop->saveOrder($order);
            }

            return ['arrived' => $inside, 'tickets' => count($ids)];
        });
    }

    /**
     * Pressed for the wrong guest: brings the number of this order's tickets that
     * are inside down to `$count`, the last ones in first. The check-in rows stay;
     * a cancellation row is added for each (docs/api/event.md "Presence rule").
     */
    public function unarrive(string $orderId, int $count, array $by): array
    {
        return $this->atomic(function () use ($orderId, $count, $by) {
            $order = $this->ems->emsRow('orders', $orderId);
            $live = $this->tickets($orderId);
            $rows = $this->presence(array_column($live, 'id'));
            $inside = array_values(array_filter($live, fn ($t) => $t['status'] === 'Checked-In' || ($rows[$t['id']]['in'] ?? false)));
            $total = count($inside);
            // guests who already went home did come; only those still here can be taken back
            $home = array_column($order['left'] ?? [], 'ticket_id');
            $inside = array_values(array_filter($inside, fn ($t) => ! in_array($t['id'], $home, true)));
            usort($inside, fn ($a, $b) => strcmp($rows[$b['id']]['key'] ?? '', $rows[$a['id']]['key'] ?? ''));
            $out = array_slice($inside, 0, max(0, $total - $count));
            foreach ($out as $t) {
                if ($rows[$t['id']]['in'] ?? false) {
                    $this->records->addCheckin(['batalDari' => $rows[$t['id']]['id'], 'ticket_id' => $t['id']], $by['name']);
                }
                if ($t['status'] === 'Checked-In' && ($row = $this->ems->emsRow('tickets', $t['id']))) {
                    $row['status'] = 'Valid';
                    $this->ems->emsSetTicketStatus($t['id'], 'Valid', $row, $this->ems->nowMs());
                }
            }
            $left = $total - count($out);
            if ($out) {
                $order['log'][] = self::entry($by, 'arrival_undone', count($out).' orang dibatalkan masuknya ('.$left.'/'.count($live).')');
                $this->shop->saveOrder($order);
            }

            return ['arrived' => $left, 'tickets' => count($live)];
        });
    }

    /**
     * Which guests of an order can go home now, and which can come back.
     *
     * @return array{leave:array<string,mixed>, back:array<string,mixed>}
     */
    public function departures(string $orderId): array
    {
        $order = $this->ems->emsRow('orders', $orderId);
        if (! $order) {
            throw new BoxOfficeError('Pesanan tidak ditemukan.', 'not_found', 404);
        }
        $out = [];
        foreach (['leave' => false, 'back' => true] as $side => $left) {
            $guests = $this->guests($order, $left);
            $seats = [];
            foreach (array_keys($guests['seats']) as $id) {
                $s = $this->ems->emsRow('seats', (string) $id);
                $seats[] = ['id' => (string) $id, 'label' => (string) ($s['table_no'] ?? $s['seat_no'] ?? $guests['seats'][$id]['seat_label'] ?? ''),
                    'meja' => (string) ($s['meja'] ?? ''), 'floor' => (string) ($s['floor'] ?? '1')];
            }
            $lines = array_filter(self::extras($order, $this->ems->emsRows('seats', ['event_id' => $order['event_id']])), fn ($e) => isset($guests['extras'][$e['line']]));
            $out[$side] = ['seats' => $seats, 'standing' => count($guests['standing']), 'extras' => array_values($lines)];
        }

        return $out;
    }

    /**
     * Guests go home: their chairs (or standing places) are open for the next
     * guests. Tickets, money and the arrival count stay as they are; the ticket
     * remembers the chair it had, so the same guests can come back to it.
     *
     * @param  array{key:string,seat_ids?:list<string>,standing?:int,extras?:list<int>}  $in
     * @return array{left:int,tickets:int}
     */
    public function leave(string $orderId, array $in, array $by): array
    {
        return $this->changeOver($orderId, $in, $by, false);
    }

    /** The same guests are back: into the same chairs, as long as nobody took them. */
    public function comeBack(string $orderId, array $in, array $by): array
    {
        $this->shop->sweepHolds();

        return $this->changeOver($orderId, $in, $by, true);
    }

    private function changeOver(string $orderId, array $in, array $by, bool $back): array
    {
        return $this->atomic(fn () => $this->records->write(function () use ($orderId, $in, $by, $back) {
            $order = $this->ems->emsRow('orders', $orderId);
            if (! $order) {
                throw new BoxOfficeError('Pesanan tidak ditemukan.', 'not_found', 404);
            }
            $total = array_sum(array_map(fn ($i) => max(1, (int) ($i['capacity'] ?? 1)), $order['items'] ?? []));
            if (in_array($in['key'], $order['left_keys'] ?? [], true)) {
                return ['left' => count($order['left'] ?? []), 'tickets' => $total]; // the same button press arriving twice
            }
            if (($order['payment_status'] ?? '') !== 'Paid') {
                throw new BoxOfficeError('Pesanan belum lunas. Terima bayar dulu.', 'not_paid', 409);
            }
            $guests = $this->guests($order, $back);
            $changed = new BoxOfficeError('Datanya sudah berubah. Muat ulang dulu.', 'guests_changed', 409);
            $moving = [];
            $names = [];
            foreach ($in['seat_ids'] ?? [] as $id) {
                $t = $guests['seats'][$id] ?? throw $changed;
                $moving[] = $t;
                $names[] = (string) ($t['seat_label'] ?? '');
            }
            $names = $names ? ['kursi '.implode(', ', $names)] : [];
            $standing = array_slice($guests['standing'], 0, (int) ($in['standing'] ?? 0));
            if (count($standing) !== (int) ($in['standing'] ?? 0)) {
                throw $changed;
            }
            if ($standing) {
                $names[] = count($standing).' tiket tanpa kursi';
                if ($back) {
                    $this->requireRoom((string) $order['event_id'], $standing);
                }
            }
            $extras = [];
            foreach ($in['extras'] ?? [] as $line) {
                $extras = [...$extras, ...($guests['extras'][$line] ?? throw $changed)];
                $names[] = count($guests['extras'][$line]).' kursi ekstra '.$order['items'][$line]['label'];
                if ($back) {
                    unset($order['items'][$line]['left_at']);
                } else {
                    $order['items'][$line]['left_at'] = gmdate('c');
                }
            }
            $moving = [...$moving, ...$standing, ...$extras];
            if (! $moving) {
                throw new BoxOfficeError($back ? 'Pilih dulu tamu yang masuk lagi.' : 'Pilih dulu tamu yang pulang.');
            }

            $byClass = [];
            foreach ($moving as $t) {
                $seatId = (string) ($back ? $t['left_seat_id'] ?? '' : $t['seat_id'] ?? '');
                if ($seatId !== '') {
                    $seat = $this->seat((string) $order['event_id'], $seatId);
                    if ($back) {
                        if (SeatLayout::off($seat)) {
                            throw new BoxOfficeError('Meja kursi '.($t['seat_label'] ?? '').' sedang nonaktif.', 'table_off', 409);
                        }
                        $this->requireFree($seat);
                    }
                    $seat['status'] = $back ? 'Sold' : 'Available';
                    $this->ems->emsSetSeatStatus($seatId, $seat['status'], $seat, $this->ems->nowMs());
                }
                $version = $this->records->find('tickets', (string) $t['id'])['version'];
                $this->records->updateUnlocked('tickets', (string) $t['id'], $back
                    ? ['seat_id' => $seatId, 'left_seat_id' => '', 'left_at' => '']
                    : ['seat_id' => '', 'left_seat_id' => $seatId, 'left_at' => gmdate('c')], $version, true);
                $byClass[$t['ticket_class_id'] ?? ''] = ($byClass[$t['ticket_class_id'] ?? ''] ?? 0) + 1;
            }
            foreach ($byClass as $classId => $n) {
                if ($c = $this->ems->emsRow('ticketClasses', (string) $classId)) {
                    $c['left'] = max(0, (int) ($c['left'] ?? 0) + ($back ? -$n : $n));
                    $this->ems->emsSetClassSold((string) $classId, (int) $c['sold'], $c, $this->ems->nowMs());
                }
            }

            $ids = array_column($moving, 'id');
            $order['left'] = $back
                ? array_values(array_filter($order['left'] ?? [], fn ($l) => ! in_array($l['ticket_id'], $ids, true)))
                : [...$order['left'] ?? [], ...array_map(fn ($t) => ['ticket_id' => $t['id'], 'seat_id' => (string) ($t['seat_id'] ?? '')], $moving)];
            $order['left_keys'][] = $in['key'];
            $order['log'][] = self::entry($by, $back ? 'came_back' : 'left', count($moving).' orang: '.implode(', ', $names));
            $this->shop->saveOrder($order);

            return ['left' => count($order['left']), 'tickets' => $total];
        }));
    }

    /**
     * Tickets of guests who are inside, or (`$left`) who went home. An extra
     * chair line goes as a whole.
     *
     * @return array{seats:array<string,array>, standing:list<array>, extras:array<int,list<array>>}
     */
    private function guests(array $order, bool $left): array
    {
        $live = array_filter($this->ems->emsRows('tickets', ['order_item_id' => $order['id']]), fn ($t) => ($t['status'] ?? '') !== 'Cancelled');
        $scanned = $this->arrived(array_values(array_column($live, 'id')));
        $home = array_column($order['left'] ?? [], 'ticket_id');
        $out = ['seats' => [], 'standing' => [], 'extras' => []];
        $extra = [];
        foreach ($live as $t) {
            if (in_array($t['id'], $home, true) !== $left || (! $left && ($t['status'] ?? '') !== 'Checked-In' && ! isset($scanned[$t['id']]))) {
                continue;
            }
            $seatId = (string) ($left ? $t['left_seat_id'] ?? '' : $t['seat_id'] ?? '');
            if ($seatId !== '') {
                $out['seats'][$seatId] = $t;
            } elseif (($t['kind'] ?? '') === 'extra') {
                $extra[($t['ticket_class_id'] ?? '').'|'.($t['seat_label'] ?? '')][] = $t;
            } else {
                $out['standing'][] = $t;
            }
        }
        foreach ($order['items'] ?? [] as $line => $it) {
            if (($it['kind'] ?? '') === 'extra' && ! empty($it['left_at']) === $left) {
                $key = $it['class_id'].'|'.$it['label'];
                $qty = max(1, (int) ($it['capacity'] ?? 1));
                if (count($extra[$key] ?? []) >= $qty) {
                    $out['extras'][$line] = array_splice($extra[$key], 0, $qty);
                }
            }
        }

        return $out;
    }

    /** Standing guests can only come back while their class has places. */
    private function requireRoom(string $eventId, array $tickets): void
    {
        $classes = array_column($this->ems->emsRows('ticketClasses', ['event_id' => $eventId]), null, 'id');
        foreach (array_count_values(array_column($tickets, 'ticket_class_id')) as $classId => $qty) {
            $this->standingItems($eventId, [['class_id' => (string) $classId, 'qty' => $qty]], $classes);
        }
    }

    /** @return array<string,true> chairs this order gave up when its guests went home */
    private static function leftSeats(array $order): array
    {
        return array_fill_keys(array_filter(array_column($order['left'] ?? [], 'seat_id')), true);
    }

    /** @param  list<string>  $seatIds */
    private function requireNotLeft(array $order, array $seatIds): void
    {
        if (array_intersect_key(self::leftSeats($order), array_flip($seatIds))) {
            throw new BoxOfficeError('Tamu pesanan ini sudah pulang dari kursi itu. Tekan Masuk lagi dulu.', 'guests_left', 409);
        }
    }

    private function requireNobodyLeft(array $order): void
    {
        if (! empty($order['left'])) {
            throw new BoxOfficeError('Tamu pesanan ini sudah datang dan pulang. Tekan Masuk lagi, lalu Batalkan masuk dulu.', 'guests_left', 409);
        }
    }

    public function tickets(string $orderId): array
    {
        if (! $this->ems->emsRow('orders', $orderId)) {
            throw new BoxOfficeError('Pesanan tidak ditemukan.', 'not_found', 404);
        }
        $out = [];
        foreach ($this->ems->emsRows('tickets', ['order_item_id' => $orderId]) as $t) {
            if (($t['status'] ?? '') === 'Cancelled') {
                continue;
            }
            // the e-ticket of a guest who went home still names the chair they had
            $seatId = (string) (($t['seat_id'] ?? '') !== '' ? $t['seat_id'] : ($t['left_seat_id'] ?? ''));
            $seat = $seatId !== '' ? $this->ems->emsRow('seats', $seatId) : null;
            $class = $this->ems->emsRow('ticketClasses', (string) ($t['ticket_class_id'] ?? ''));
            $out[] = [
                'id' => $t['id'], 'number' => (string) ($t['ticket_number'] ?? ''), 'qr' => (string) ($t['qr_token'] ?? ''),
                'status' => (string) ($t['status'] ?? ''), 'class' => (string) ($class['name'] ?? ''),
                'seat' => (string) ($seat['table_no'] ?? $seat['seat_no'] ?? ''), 'table' => (string) ($seat['meja'] ?? ''),
                'floor' => (string) ($seat['floor'] ?? ''),
            ];
        }
        usort($out, fn ($a, $b) => strnatcasecmp($a['number'], $b['number']));

        return $out;
    }

    /** Money the house holds for an order; a paid one without payment lines (online, old form) paid its total. */
    public static function received(array $order): int
    {
        return isset($order['payments']) ? self::paid($order)
            : (in_array($order['payment_status'] ?? '', ['Paid', 'Refunded'], true) ? (int) ($order['total'] ?? 0) : 0);
    }

    /** @return array<string,array<string,mixed>> the request still alive per order id */
    private function liveRefunds(): array
    {
        $out = [];
        foreach ($this->ems->emsRows('refunds') as $r) {
            if (($r['status'] ?? '') !== 'Rejected') {
                $out[(string) ($r['order_id'] ?? '')] = $r;
            }
        }

        return $out;
    }

    /** What a screen shows of an order's refund; null when none was asked. */
    private static function refundView(array $order, ?array $request): ?array
    {
        if (isset($order['refund'])) {
            return ['status' => 'Approved', 'amount' => (int) $order['refund']['amount'], 'method' => (string) $order['refund']['method'], 'reason' => (string) $order['refund']['reason']];
        }

        return $request ? [
            'status' => (string) $request['status'], 'amount' => (int) ($request['amount'] ?? self::received($order)),
            'method' => (string) ($request['method'] ?? ''), 'reason' => (string) ($request['reason'] ?? ''),
        ] : null;
    }

    private function requireNoRefund(string $orderId): void
    {
        if (isset($this->liveRefunds()[$orderId])) {
            throw new BoxOfficeError('Pesanan ini sedang diajukan refund. Tunggu keputusannya.', 'refund_pending', 409);
        }
    }

    // ───────────────────────────── the list ──

    /**
     * The event's orders, newest first, searched and paged here.
     *
     * @param  array{q?:string,kolom?:string,status?:string,area?:string,method?:string,page?:int,perPage?:int}  $f
     * @return array{rows: list<array<string,mixed>>, total: int, page: int, perPage: int, areas: list<string>}
     */
    public function orders(string $eventId, array $f): array
    {
        $this->shop->sweepHolds();
        $this->event($eventId);
        $seats = [];
        foreach ($this->ems->emsRows('seats', ['event_id' => $eventId]) as $s) {
            $seats[$s['id']] = [
                'id' => $s['id'], 'label' => (string) ($s['table_no'] ?? $s['seat_no'] ?? ''), 'meja' => (string) ($s['meja'] ?? ''),
                'area' => (string) ($s['zone'] ?? ''), 'floor' => (string) ($s['floor'] ?? '1'),
            ];
        }
        $held = [];
        $tickets = $this->ems->emsColumns('tickets', ['id', 'order_item_id', 'ticket_class_id', 'seat_id', 'status']);
        foreach ($tickets as $t) {
            if ($t->status !== 'Cancelled' && $t->seat_id) {
                $held[$t->order_item_id][] = $t->seat_id;
            }
        }

        // the class as it is named now; `tier` covers an item of a class that is gone
        $classNames = array_column($this->ems->emsRows('ticketClasses', ['event_id' => $eventId]), 'name', 'id');
        $labels = ['vip' => 'VIP', 'regular+' => 'Regular+', 'regular' => 'Regular'];
        $present = [];
        foreach ($classNames as $name) {
            $present[self::category((string) $name)] = (string) $name;
        }
        $orders = $this->ems->emsRows('orders', ['event_id' => $eventId], 'created_at DESC');
        // totals of the whole event, whatever the list is filtered to
        $count = [];
        foreach ($orders as $o) {
            if (! in_array($o['payment_status'] ?? '', ['Pending', 'Paid'], true)
                || (! empty($o['expires_at']) && strtotime($o['expires_at']) < time() && $o['payment_status'] === 'Pending')) {
                continue;
            }
            foreach ($o['items'] ?? [] as $i) {
                $key = self::category((string) ($classNames[$i['class_id'] ?? ''] ?? $i['tier'] ?? ''));
                $count[$key] = ($count[$key] ?? 0) + max(1, (int) ($i['capacity'] ?? 1));
            }
        }
        $here = array_column($orders, null, 'id');
        $live = array_filter($tickets, fn ($t) => isset($here[$t->order_item_id]) && $t->status !== 'Cancelled');
        $scanned = $this->arrived(array_values(array_column($live, 'id')));
        $inOrder = $inClass = [];
        foreach ($live as $t) {
            if ($t->status === 'Checked-In' || isset($scanned[$t->id])) {
                $inOrder[$t->order_item_id] = ($inOrder[$t->order_item_id] ?? 0) + 1;
                $key = self::category((string) ($classNames[$t->ticket_class_id] ?? ''));
                $inClass[$key] = ($inClass[$key] ?? 0) + 1;
            }
        }
        $categories = [];
        foreach (array_keys(array_intersect_key($labels, $present) + $present) as $key) {
            $categories[] = ['key' => (string) $key, 'name' => $labels[$key] ?? $present[$key], 'tickets' => $count[$key] ?? 0, 'arrived' => $inClass[$key] ?? 0];
        }

        $q = mb_strtolower(trim($f['q'] ?? ''));
        $column = $f['kolom'] ?? 'semua';
        $want = ['belum' => 'Pending', 'dp' => 'Pending', 'lunas' => 'Paid', 'batal' => 'Failed', 'refund' => 'Refunded'][$f['status'] ?? ''] ?? null;
        $rows = [];
        $refunds = $this->liveRefunds();
        foreach ($orders as $o) {
            $ids = array_values(array_unique(array_filter([...array_column($o['items'] ?? [], 'seat_id'), ...($held[$o['id']] ?? [])])));
            $sold = array_column($o['items'] ?? [], null, 'seat_id');
            // a chair given up by guests who went home is history: no id, so nothing can be done with it
            $gone = self::leftSeats($o);
            $mine = array_values(array_filter(array_map(fn ($id) => isset($seats[$id]) ? (isset($gone[$id]) ? ['id' => '', 'left' => true] : []) + $seats[$id] : (isset($sold[$id]['label']) ? [
                'id' => '', 'label' => (string) $sold[$id]['label'], 'meja' => (string) ($sold[$id]['meja'] ?? ''), 'area' => '', 'floor' => (string) ($sold[$id]['floor'] ?? '1'),
            ] : null), $ids)));
            $status = (string) ($o['payment_status'] ?? '');
            $money = self::money($o);
            $extras = self::extras($o, array_values($seats));
            // without a status filter only bookings that still stand; cancelled and refunded are asked for
            if (($want !== null ? $status !== $want : ! in_array($status, ['Pending', 'Paid'], true))
                || (in_array($f['status'] ?? '', ['belum', 'dp'], true) && ($money['paid'] > 0) !== ($f['status'] === 'dp'))
                || (($f['method'] ?? '') !== '' && $money['method'] !== $f['method'])
                || (($f['area'] ?? '') !== '' && ! in_array($f['area'], array_column($mine, 'area'), true))
                || (($f['category'] ?? '') !== '' && ! in_array($f['category'], array_map(
                    fn ($i) => self::category((string) ($classNames[$i['class_id'] ?? ''] ?? $i['tier'] ?? '')), $o['items'] ?? []), true))
                || ($q !== '' && ! self::matches($o, [...$mine, ...array_map(fn ($e) => ['label' => $e['note'], 'meja' => $e['meja']], $extras)], $q, $column))) {
                continue;
            }
            $rows[] = [
                'id' => $o['id'], 'ref' => (string) ($o['payment_ref'] ?? ''), 'name' => (string) ($o['buyer_name'] ?? ''),
                'phone' => (string) ($o['phone'] ?? ''), 'email' => (string) ($o['email'] ?? ''), 'status' => $status, 'total' => (int) ($o['total'] ?? 0),
                'channel' => (string) ($o['channel'] ?? ''), ...$money, 'extras' => $extras, 'ticket_only' => (bool) ($o['ticket_only'] ?? false), 'open_bill' => (bool) ($o['open_bill'] ?? false),
                'due_at' => $o['due_at'] ?? null, 'created' => $o['created'] ?? null, 'by' => (string) ($o['recorded_by'] ?? ''),
                'promo' => (string) ($o['promo']['name'] ?? ''),
                'box_office' => isset($o['booking_key']), 'seats' => $mine, 'arrived' => $inOrder[$o['id']] ?? 0, 'left' => count($o['left'] ?? []),
                'tickets' => array_sum(array_map(fn ($i) => max(1, (int) ($i['capacity'] ?? 1)), $o['items'] ?? [])),
                'refund' => self::refundView($o, $refunds[$o['id']] ?? null),
                'standing' => self::standingCount($o['items'] ?? []),
                'voucher_makan' => (bool) ($o['voucher_makan'] ?? false),
            ];
        }
        if (isset($f['sort'])) {
            // the whole list is sorted before it is paged; natural order, so seat 9 comes before 10
            $value = static fn (array $r) => match ($f['sort']) {
                'seats' => implode(' ', array_map(fn ($s) => $s['meja'].' '.$s['label'], $r['seats'])),
                default => (string) $r[$f['sort']],
            };
            $sign = ($f['dir'] ?? 'asc') === 'desc' ? -1 : 1;
            usort($rows, fn ($a, $b) => $sign * strnatcasecmp($value($a), $value($b)));
        }
        $per = $f['perPage'] ?? 20;
        $total = count($rows);
        $page = min(max(1, $f['page'] ?? 1), max(1, (int) ceil($total / $per)));

        return [
            'rows' => array_slice($rows, ($page - 1) * $per, $per), 'total' => $total, 'page' => $page, 'perPage' => $per,
            'areas' => array_values(array_unique(array_filter(array_column($seats, 'area')))),
            'categories' => $categories,
        ];
    }

    private static function matches(array $order, array $seats, string $q, string $column): bool
    {
        $digits = static fn (string $v) => preg_replace('/^(62|0)/', '', preg_replace('/\D/', '', $v));
        $tests = [
            'meja' => fn () => in_array($q, array_map(fn ($s) => mb_strtolower($s['meja']), $seats), true),
            'kursi' => fn () => in_array($q, array_map(fn ($s) => mb_strtolower($s['label']), $seats), true),
            'nama' => fn () => str_contains(mb_strtolower((string) ($order['buyer_name'] ?? '')), $q),
            'hp' => fn () => strlen($digits($q)) > 2 && str_contains($digits((string) ($order['phone'] ?? '')), $digits($q)),
        ];
        foreach ($column === 'semua' ? $tests : [$tests[$column]] as $test) {
            if ($test()) {
                return true;
            }
        }

        return false;
    }

    // ───────────────────────────── locks and layout ──

    /** @param  list<string>  $seatIds */
    public function lockSeats(string $eventId, array $seatIds, bool $locked, string $reason, array $by): array
    {
        // the Event cashier may not; the Reservasi crew at the front desk may
        if ($this->role($by['id']) === 'kasir' && ! $this->seller->may($by['id'])) {
            throw new BoxOfficeError('Peran Kasir tidak boleh mengunci atau membuka kunci kursi.', 'role_not_allowed', 403);
        }
        $this->shop->sweepHolds();

        return $this->atomic(function () use ($eventId, $seatIds, $locked, $reason, $by) {
            $this->event($eventId);
            foreach ($seatIds as $sid) {
                $seat = $this->seat($eventId, $sid);
                if ($locked) {
                    $this->requireFree($seat);
                    $seat['status'] = 'Locked';
                    $seat['lock_reason'] = $reason;
                    $seat['locked_by'] = $by['name'];
                } else {
                    if (($seat['status'] ?? '') !== 'Locked') {
                        continue;
                    }
                    if (SeatLayout::off($seat)) {
                        $label = $seat['table_no'] ?? $seat['seat_no'] ?? '';
                        throw new BoxOfficeError("Kursi $label ada di meja yang dinonaktifkan. Aktifkan mejanya lewat Ubah denah.", 'table_off', 409);
                    }
                    $seat['status'] = 'Available';
                    unset($seat['lock_reason'], $seat['locked_by']);
                    $seat['unlocked_by'] = $by['name'];
                }
                $seat['updatedAt'] = $this->ems->nowMs();
                $this->ems->emsSetSeatStatus($sid, $seat['status'], $seat, $seat['updatedAt']);
            }

            return ['seats' => count($seatIds), 'locked' => $locked];
        });
    }

    // ───────────────────────────── internals ──

    /** H+24h, but no later than 18:00 WIB the day before; already past that = the event start. */
    public static function dueAt(string $start, int $now): int
    {
        $due = $now + 86400;
        $wib = new \DateTimeZone('Asia/Jakarta');
        try {
            // an ISO value carries its own offset; a bare one is WIB
            $at = $start === '' ? null : new \DateTimeImmutable($start, $wib);
        } catch (\Exception) {
            $at = null;
        }
        if (! $at) {
            return $due;
        }
        $begin = $at->getTimestamp();
        $eve = $at->setTimezone($wib)->modify('-1 day')->setTime(18, 0)->getTimestamp();

        return $eve > $now ? min($due, $eve) : max($now, min($due, $begin));
    }

    private function db(): ConnectionInterface
    {
        return Modules::db('ticketing');
    }

    /** The shop's lock, and one transaction so a refused seat leaves nothing behind. */
    public function atomic(\Closure $fn): mixed
    {
        $busy = 'Server sedang sibuk, coba lagi sebentar.';
        try {
            return NamedLock::run('ticketing', 'tix', fn () => $this->db()->transaction($fn), 10, $busy);
        } catch (RuntimeException $e) {
            throw $e->getMessage() === $busy ? new BoxOfficeError($busy, 'busy', 503) : $e;
        }
    }

    public function event(string $id): array
    {
        $e = $this->ems->emsRow('events', $id);
        if (! $e) {
            throw new BoxOfficeError('Event tidak ditemukan.', 'not_found', 404);
        }
        if (empty($e['is_ticketed']) || in_array($e['status'] ?? '', ['Planning', 'Cancelled'], true)) {
            throw new BoxOfficeError('Event ini belum dibuka untuk penjualan tiket.', 'not_on_sale', 409);
        }

        return $e;
    }

    private function seat(string $eventId, string $seatId): array
    {
        $s = $this->ems->emsRow('seats', $seatId);
        if (! $s || ($s['event_id'] ?? '') !== $eventId || in_array($s['kind'] ?? 'seat', ['area', 'table'], true)) {
            throw new BoxOfficeError('Kursi tidak ada di denah event ini.', 'unknown_seat');
        }

        return $s;
    }

    private function requireFree(array $seat): void
    {
        $label = $seat['table_no'] ?? $seat['seat_no'] ?? '';
        if (($seat['status'] ?? '') === 'Locked') {
            throw new BoxOfficeError("Kursi $label dikunci panitia.", 'seat_taken', 409);
        }
        $live = array_filter($this->ems->emsColumns('tickets', ['status'], ['seat_id' => $seat['id']]), fn ($t) => $t->status !== 'Cancelled');
        if (($seat['status'] ?? '') === 'Sold' || $live) {
            throw new BoxOfficeError("Kursi $label sudah terjual.", 'seat_taken', 409);
        }
        if ($this->db()->selectOne('SELECT 1 FROM `'.TicketSchema::table('seat_holds').'` WHERE seat_id = ?', [$seat['id']])) {
            throw new BoxOfficeError("Kursi $label sedang dipesan orang lain.", 'seat_taken', 409);
        }
    }

    /** @param  list<array{id:string,price?:int,reason?:string}>  $picked */
    private function seatItems(string $eventId, array $picked, array $classes): array
    {
        $byName = array_column($classes, null, 'name');
        $items = [];
        foreach ($picked as $p) {
            $seat = $this->seat($eventId, $p['id']);
            $this->requireFree($seat);
            $class = $classes[$seat['ticket_class_id'] ?? ''] ?? $byName[$seat['tier'] ?? ($seat['zone'] ?? '')] ?? null;
            if (! $class) {
                throw new BoxOfficeError('Kursi '.($seat['table_no'] ?? '').' belum punya kelas tiket.', 'no_class');
            }
            $list = (int) $class['price'];
            $items[] = [
                'seat_id' => $seat['id'], 'label' => (string) ($seat['table_no'] ?? $seat['seat_no'] ?? ''),
                'meja' => $seat['meja'] ?? '', 'floor' => (string) ($seat['floor'] ?? '1'),
                'tier' => $class['name'], 'class_id' => $class['id'], 'kind' => 'seat', 'capacity' => 1,
                'list_price' => $list, 'price' => (int) ($p['price'] ?? $list), 'price_reason' => trim($p['reason'] ?? ''),
            ];
        }

        return $items;
    }

    /**
     * Places added by hand, not drawn on the plan (an extra chair at a full
     * table): the table and/or a note, and its own price per person, 0 = free.
     *
     * @param  list<array{class_id:string,qty:int,price:int,note?:?string,meja?:?string,floor?:?string}>  $picked
     */
    private function extraItems(string $eventId, array $picked, array $classes): array
    {
        $items = [];
        foreach ($picked as $p) {
            $c = $classes[$p['class_id']] ?? null;
            if (! $c) {
                throw new BoxOfficeError('Kelas tiket tidak ditemukan.', 'unknown_class');
            }
            $qty = (int) $p['qty'];
            $at = ($p['meja'] ?? '') !== '' ? $this->table($eventId, (string) $p['meja'], (string) ($p['floor'] ?? '1')) : [];
            $note = trim($p['note'] ?? '') ?: self::tableName($at['meja'] ?? '');
            if ($note === '') {
                throw new BoxOfficeError('Pilih meja atau isi catatan kursi ekstra.', 'reason_required');
            }
            $items[] = [
                'seat_id' => '', 'label' => $note, 'tier' => $c['name'], 'class_id' => $c['id'], 'kind' => 'extra', 'capacity' => $qty,
                'list_price' => (int) $c['price'] * $qty, 'price' => (int) $p['price'] * $qty, 'price_reason' => $note,
            ] + $at;
        }

        return $items;
    }

    /** @return array{meja:string,floor:string} a table drawn on this event's plan */
    private function table(string $eventId, string $name, string $floor): array
    {
        $rows = $this->ems->emsRows('seats', ['event_id' => $eventId]);
        foreach ($rows as $s) {
            if (($s['kind'] ?? '') === 'table' && (string) ($s['table_no'] ?? '') === $name && (string) ($s['floor'] ?? '1') === $floor && ($s[SeatLayout::OFF] ?? '') === '1') {
                throw new BoxOfficeError(self::tableName($name).' sedang nonaktif.', 'table_off', 409);
            }
        }
        foreach ($rows as $s) {
            if ((string) ($s['meja'] ?? '') === $name && (string) ($s['floor'] ?? '1') === $floor) {
                return ['meja' => $name, 'floor' => $floor];
            }
        }
        throw new BoxOfficeError('Meja tidak ada di denah event ini.', 'unknown_table');
    }

    /**
     * Tables with extra chairs on a live booking, which the plan must keep.
     *
     * @param  list<array<string,mixed>>  $seats  the plan's rows
     * @return array<string, array{table:string,name:string}> by "floor|table"
     */
    public function extraTables(string $eventId, array $seats): array
    {
        $out = [];
        foreach ($this->ems->emsRows('orders', ['event_id' => $eventId]) as $o) {
            if (! in_array($o['payment_status'] ?? '', ['Pending', 'Paid'], true)) {
                continue;
            }
            foreach (self::extras($o, $seats) as $e) {
                if ($e['meja'] !== '') {
                    $out[$e['floor'].'|'.$e['meja']] = ['table' => self::tableName($e['meja']), 'name' => (string) ($o['buyer_name'] ?? '')];
                }
            }
        }

        return $out;
    }

    private static function tableName(string $meja): string
    {
        return ctype_digit($meja) ? 'Meja '.$meja : $meja;
    }

    /** Put an extra chair at another table; money and tickets stay as they are. */
    public function placeExtra(string $orderId, int $line, string $meja, string $floor, array $by): array
    {
        return $this->atomic(fn () => $this->records->write(function () use ($orderId, $line, $meja, $floor, $by) {
            $order = $this->crewOrder($orderId);
            if (! in_array($order['payment_status'], ['Pending', 'Paid'], true)) {
                throw new BoxOfficeError('Pesanan ini sudah dibatalkan.', 'not_pending', 409);
            }
            $item = $order['items'][$line] ?? null;
            if (($item['kind'] ?? '') !== 'extra') {
                throw new BoxOfficeError('Kursi ekstra ini sudah berubah. Muat ulang dulu.', 'not_found', 404);
            }
            $eventId = (string) $order['event_id'];
            $was = array_column(self::extras($order, $this->ems->emsRows('seats', ['event_id' => $eventId])), 'meja', 'line')[$line];
            $order['items'][$line] = array_replace($item, $this->table($eventId, $meja, $floor));
            // a note that only named the old table follows to the new one, on the tickets too
            if ($was !== '' && in_array(mb_strtolower($item['label']), [mb_strtolower($was), mb_strtolower('meja '.$was)], true)) {
                $label = self::tableName($meja);
                $order['items'][$line]['label'] = $order['items'][$line]['price_reason'] = $label;
                $tickets = array_filter($this->ems->emsRows('tickets', ['order_item_id' => $orderId]), fn ($t) => ($t['status'] ?? '') !== 'Cancelled'
                    && ($t['kind'] ?? '') === 'extra' && ($t['seat_label'] ?? '') === $item['label'] && ($t['ticket_class_id'] ?? '') === $item['class_id']);
                foreach (array_slice($tickets, 0, (int) $item['capacity']) as $t) {
                    $version = $this->records->find('tickets', (string) $t['id'])['version'];
                    $this->records->updateUnlocked('tickets', (string) $t['id'], ['seat_label' => $label], $version, true);
                }
            }
            $order['log'][] = self::entry($by, 'moved', 'Kursi ekstra '.$item['label'].' → '.self::tableName($meja));
            $this->shop->saveOrder($order);

            return $order;
        }));
    }

    /** How many people of these lines stand: no chair and not an extra one. */
    private static function standingCount(array $items): int
    {
        return array_sum(array_map(fn ($i) => ($i['seat_id'] ?? '') === '' && ($i['kind'] ?? '') !== 'extra' ? (int) ($i['capacity'] ?? 1) : 0, $items));
    }

    /** Standing tickets: quota minus sold minus unpaid bookings. */
    private function standingItems(string $eventId, array $picked, array $classes): array
    {
        $items = [];
        foreach ($picked as $p) {
            $c = $classes[$p['class_id']] ?? null;
            if (! $c || ! empty($c['is_seated'])) {
                throw new BoxOfficeError('Kelas tiket ini tidak dijual tanpa kursi.', 'unknown_class');
            }
            $left = TicketShop::unsold($c);
            foreach ($this->ems->emsRows('orders', ['event_id' => $eventId, 'payment_status' => 'Pending']) as $o) {
                if (! empty($o['expires_at']) && strtotime($o['expires_at']) < time()) {
                    continue;
                }
                foreach ($o['items'] ?? [] as $it) {
                    $left -= ($it['class_id'] ?? '') === $c['id'] ? max(1, (int) ($it['capacity'] ?? 1)) : 0;
                }
            }
            $qty = (int) $p['qty'];
            if ($qty > $left) {
                throw new BoxOfficeError('Sisa tiket "'.$c['name'].'" tinggal '.max(0, $left).' lembar.', 'quota', 409);
            }
            $list = (int) $c['price'] * $qty;
            $items[] = [
                'seat_id' => '', 'label' => '', 'tier' => $c['name'], 'class_id' => $c['id'], 'kind' => 'general', 'capacity' => $qty,
                'list_price' => $list, 'price' => isset($p['price']) ? (int) $p['price'] * $qty : $list, 'price_reason' => trim($p['reason'] ?? ''),
            ];
        }

        return $items;
    }

    private function bindSeat(string $eventId, string $seatId, string $orderId): void
    {
        $table = TicketSchema::table('seat_holds');
        $row = [TicketShop::uid('hold'), $eventId, $seatId, 'office', $orderId, TicketShop::nowMs() + self::HOLD_MS, TicketShop::nowMs()];
        if (TicketSchema::onCore()) {
            $this->db()->insert("INSERT INTO `$table` (id,legacy_id,event_id,seat_id,hold_token,order_id,expires_at,created_at,version) VALUES (?,?,?,?,?,?,?,?,1)",
                [TicketSchema::newId(), ...$row]);

            return;
        }
        $this->db()->insert("INSERT INTO `$table` (id,event_id,seat_id,hold_token,order_id,expires_at,created_at) VALUES (?,?,?,?,?,?,?)", $row);
    }

    private function crewOrder(string $id): array
    {
        $o = $this->ems->emsRow('orders', $id);
        if (! $o || ($o['recorded_via'] ?? '') !== 'office' || ! isset($o['booking_key'])) {
            throw new BoxOfficeError('Pesanan loket tidak ditemukan.', 'not_found', 404);
        }

        return $o;
    }

    private function requirePending(array $order): void
    {
        if ($order['payment_status'] !== 'Pending') {
            throw new BoxOfficeError($order['payment_status'] === 'Paid' ? 'Pesanan ini sudah lunas.' : 'Pesanan ini sudah dibatalkan.', 'not_pending', 409);
        }
    }

    /**
     * Record one payment; when nothing is left, mark paid and issue the tickets.
     * Runs inside the caller's lock.
     */
    private function settle(array $order, array $payment, array $by): array
    {
        $method = $payment['method'];
        $paid = self::paid($order);
        if ($method === 'compliment') {
            if (trim($payment['approver'] ?? '') === '' || trim($payment['reason'] ?? '') === '') {
                throw new BoxOfficeError('Compliment wajib mencantumkan pemberi izin dan alasan.', 'reason_required');
            }
            if ($paid > 0) {
                throw new BoxOfficeError('Pesanan ini sudah ada DP, jadi tidak bisa Compliment.', 'has_dp', 409);
            }
            foreach ($order['items'] as &$it) {
                $it['price'] = 0;
            }
            unset($it);
            $order['subtotal'] = $order['total'] = 0;
            $amount = 0;
        } else {
            if ((int) $order['total'] <= 0) {
                throw new BoxOfficeError('Pesanan Rp0 hanya bisa lewat Compliment.', 'no_price');
            }
            $left = (int) $order['total'] - $paid;
            $amount = isset($payment['amount']) ? (int) $payment['amount'] : $left;
            if ($amount < 1 || $amount > $left) {
                throw new BoxOfficeError('Nominal harus antara Rp1 dan sisa tagihan Rp'.number_format($left, 0, ',', '.').'.', 'bad_amount');
            }
            if ($amount < $left && ($order['channel'] ?? '') === 'on_the_spot') {
                throw new BoxOfficeError('On The Spot harus dibayar penuh. DP hanya untuk Pesan dulu.', 'full_only');
            }
        }
        $order['payments'][] = array_filter([
            'key' => $payment['key'], 'method' => $method, 'amount' => $amount,
            'at' => gmdate('c'), 'by' => $by['name'], 'by_id' => $by['id'],
            'approver' => $payment['approver'] ?? '', 'reason' => $payment['reason'] ?? '',
        ], fn ($v) => $v !== '');

        if ($paid + $amount < (int) $order['total']) {
            $order['log'][] = self::entry($by, 'dp', $method.' '.$amount);
            $this->shop->saveOrder($order);

            return $order;
        }
        $order['payment'] = ['status' => 'PAID', 'payment_method' => $method, 'paid_amount' => (int) $order['total']];
        $order['payment_status'] = 'Paid';
        $order['paid_at'] = gmdate('c');
        $order['log'][] = self::entry($by, 'paid', $method);
        $this->shop->issueTickets($order);

        return $order;
    }

    private static function rp(int $amount): string
    {
        return 'Rp'.number_format($amount, 0, ',', '.');
    }

    private static function entry(array $by, string $action, string $note = ''): array
    {
        return array_filter(['at' => gmdate('c'), 'by' => $by['name'], 'by_id' => $by['id'], 'action' => $action, 'note' => $note], fn ($v) => $v !== '');
    }
}
