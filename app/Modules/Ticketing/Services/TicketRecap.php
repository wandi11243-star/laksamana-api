<?php

namespace App\Modules\Ticketing\Services;

use App\Modules\Event\Services\EventState;

/**
 * Ticket money, for reconciliation. These rupiah are ALREADY part of the
 * cashier's daily omset, so nothing here is ever added to it.
 *
 * One line per payment received: box-office payments as recorded, the online
 * shop as `xendit`, the old sales form as '' (it never asked how). A booking
 * paid in parts splits each part over its classes by their share of the price,
 * so the classes add up to the money received.
 * A refund is its own line on the day it was approved (`out`): money in stays
 * as it was received, and `net` is money in less refunds.
 * Dates are the day the money came in (WIB), not the event's day.
 */
class TicketRecap
{
    public function __construct(private readonly EventState $ems) {}

    /**
     * @param  array{event_id?:string,dari?:string,sampai?:string,method?:string}  $f
     * @return array{summary: array<string,mixed>, rows: list<array<string,mixed>>, events: list<array{id:string,title:string}>}
     */
    public function read(array $f): array
    {
        $eventId = $f['event_id'] ?? '';
        $titles = [];
        foreach ($this->ems->emsRows('events') as $e) {
            if (! empty($e['is_ticketed'])) {
                $titles[$e['id']] = (string) ($e['title'] ?? '');
            }
        }
        $tickets = [];
        foreach ($this->ems->emsColumns('tickets', ['order_item_id', 'status']) as $t) {
            if ($t->status !== 'Cancelled') {
                $tickets[$t->order_item_id] = ($tickets[$t->order_item_id] ?? 0) + 1;
            }
        }

        // old approvals left no record on the order: the day comes from the request
        $approved = [];
        foreach ($this->ems->emsRows('refunds') as $r) {
            if (($r['status'] ?? '') === 'Approved') {
                $approved[$r['order_id'] ?? ''] = $r;
            }
        }

        $rows = [];
        $unpaid = ['count' => 0, 'amount' => 0];
        $voided = ['count' => 0, 'amount' => 0];
        $classes = [];
        $snack = ['count' => 0, 'orders' => 0, 'rows' => []];
        $meal = ['tickets' => 0, 'orders' => 0, 'amount' => 0];
        foreach ($this->ems->emsRows('orders', $eventId === '' ? [] : ['event_id' => $eventId]) as $o) {
            $status = (string) ($o['payment_status'] ?? '');
            if ($status === 'Pending' && isset($o['booking_key'])) {
                $unpaid['count']++;
                $unpaid['amount'] += (int) ($o['total'] ?? 0) - BoxOffice::paid($o);
            }
            $voucher = trim((string) ($o['voucher'] ?? ''));
            if (($voucher !== '' || ! empty($o['voucher_makan'])) && self::handedOut($o, $f)) {
                $n = $tickets[$o['id']] ?? array_sum(array_map(fn ($i) => (int) ($i['capacity'] ?? 1), $o['items'] ?? []));
                if ($voucher !== '') {
                    $snack['orders']++;
                    $snack['count'] += self::voucherCount($voucher);
                    $snack['rows'][] = ['order_id' => $o['id'], 'event' => $titles[$o['event_id'] ?? ''] ?? '', 'name' => (string) ($o['buyer_name'] ?? ''),
                        'voucher' => $voucher, 'count' => self::voucherCount($voucher), 'tickets' => $n];
                }
                if (! empty($o['voucher_makan'])) {
                    $meal['orders']++;
                    $meal['tickets'] += $n;
                    $meal['amount'] += BoxOffice::paid($o);
                }
            }
            if ($status === 'Refunded') {
                $old = $approved[$o['id']] ?? [];
                $back = $o['refund'] ?? [
                    'amount' => BoxOffice::received($o), 'method' => '', 'by' => (string) ($old['penyetuju'] ?? ''),
                    'at' => $old['decided_at'] ?? $old['approved_at'] ?? $o['paid_at'] ?? $o['created'] ?? '', 'reason' => (string) ($old['reason'] ?? ''),
                ];
                $day = self::day((string) ($back['at'] ?? ''));
                if (($day === '' || $day >= ($f['dari'] ?? '')) && (($f['sampai'] ?? '') === '' || $day <= $f['sampai'])
                    && (! isset($f['method']) || $back['method'] === $f['method'])) {
                    $rows[] = [
                        'order_id' => $o['id'], 'event_id' => (string) ($o['event_id'] ?? ''),
                        'event' => $titles[$o['event_id'] ?? ''] ?? '', 'date' => $day, 'at' => $back['at'] ?? '',
                        'name' => (string) ($o['buyer_name'] ?? ''), 'phone' => (string) ($o['phone'] ?? ''),
                        'method' => (string) $back['method'], 'amount' => (int) $back['amount'], 'tickets' => 0,
                        'channel' => (string) ($o['channel'] ?? ''), 'ticket_only' => (bool) ($o['ticket_only'] ?? false),
                        'by' => (string) ($back['by'] ?? ''), 'approver' => '', 'reason' => (string) ($back['reason'] ?? ''),
                        'refunded' => true, 'box_office' => isset($o['booking_key']),
                        'key' => 'refund', 'kind' => 'Refund', 'cancelled' => false, 'remaining' => 0, 'out' => true,
                    ];
                }
            }
            $payments = $o['payments'] ?? null;
            if ($payments === null) {
                if (! in_array($status, ['Paid', 'Refunded'], true)) {
                    continue;
                }
                $payments = [[
                    'method' => ($o['recorded_via'] ?? '') === 'ticketing-web' ? 'xendit' : '',
                    'amount' => (int) ($o['total'] ?? 0),
                    'at' => $o['paid_at'] ?? $o['created'] ?? '',
                    'by' => (string) ($o['recorded_by'] ?? ''),
                ]];
            }
            $items = $o['items'] ?? [];
            $crew = isset($o['booking_key']);
            $total = (int) ($o['total'] ?? 0);
            $before = 0; // received before this payment, voided ones aside
            $counted = false; // the order's tickets are counted on its first payment only
            foreach ($payments as $p) {
                $from = $before;
                $first = ! $counted;
                if (empty($p['void'])) {
                    $before += (int) $p['amount'];
                    $counted = true;
                }
                $day = self::day((string) ($p['at'] ?? ''));
                if (($day !== '' && $day < ($f['dari'] ?? '')) || (($f['sampai'] ?? '') !== '' && $day > $f['sampai'])) {
                    continue;
                }
                if (isset($f['method']) && ($p['method'] ?? '') !== $f['method']) {
                    continue;
                }
                if (! empty($p['void'])) {
                    $voided['count']++;
                    $voided['amount'] += (int) $p['amount'];

                    continue;
                }
                $n = $first ? ($tickets[$o['id']] ?? array_sum(array_map(fn ($i) => (int) ($i['capacity'] ?? 1), $items))) : 0;
                $kind = match (true) {
                    (int) $p['amount'] < 0 => 'Refund selisih',
                    $status === 'Failed' => 'DP hangus',
                    $from + (int) $p['amount'] < $total => 'DP',
                    $from > 0 => 'Pelunasan',
                    default => 'Lunas',
                };
                $rows[] = [
                    'order_id' => $o['id'], 'event_id' => (string) ($o['event_id'] ?? ''),
                    'event' => $titles[$o['event_id'] ?? ''] ?? '', 'date' => $day, 'at' => $p['at'] ?? '',
                    'name' => (string) ($o['buyer_name'] ?? ''), 'phone' => (string) ($o['phone'] ?? ''),
                    'method' => (string) ($p['method'] ?? ''), 'amount' => (int) $p['amount'], 'tickets' => $n,
                    'channel' => (string) ($o['channel'] ?? ''), 'ticket_only' => (bool) ($o['ticket_only'] ?? false),
                    'by' => (string) ($p['by'] ?? ''), 'approver' => (string) ($p['approver'] ?? ''), 'reason' => (string) ($p['reason'] ?? ''),
                    'refunded' => $status === 'Refunded', 'box_office' => $crew,
                    'key' => (string) ($p['key'] ?? ''), 'kind' => $kind, 'cancelled' => $status === 'Failed',
                    'remaining' => $status === 'Pending' ? max(0, $total - BoxOffice::paid($o)) : 0, 'out' => false,
                    // normal price of what was given away; `amount` stays 0, it is not money
                    'voucher' => $first ? $voucher : '', 'voucher_makan' => (bool) ($o['voucher_makan'] ?? false),
                    'free_value' => ($p['method'] ?? '') === 'compliment' ? array_sum(array_map(fn ($i) => (int) ($i['list_price'] ?? 0), $items)) : 0,
                ];
                if ($crew && $total > 0) {
                    $split = self::split($items, $total, $from + (int) $p['amount']);
                    foreach (self::split($items, $total, $from) as $i => $already) {
                        self::add($classes, (string) ($items[$i]['tier'] ?? 'Lainnya'), $first ? (int) ($items[$i]['capacity'] ?? 1) : 0, $split[$i] - $already);
                    }

                    continue;
                }
                $listed = 0;
                foreach ($items as $i) {
                    $price = ($p['method'] ?? '') === 'compliment' ? 0 : (int) ($i['price'] ?? 0);
                    self::add($classes, (string) ($i['tier'] ?? 'Lainnya'), (int) ($i['capacity'] ?? 1), $price);
                    $listed += $price;
                }
                // admin fee of the shop, and sales that carry no lines
                if ((int) $p['amount'] !== $listed) {
                    self::add($classes, $items ? 'Biaya layanan' : 'Tanpa rincian', $items ? 0 : $n, (int) $p['amount'] - $listed);
                }
            }
        }
        usort($rows, fn ($a, $b) => strcmp((string) $b['at'], (string) $a['at']));

        $in = array_values(array_filter($rows, fn ($r) => ! $r['out']));
        $group = function (string $key) use ($in): array {
            $out = [];
            foreach ($in as $r) {
                self::add($out, (string) $r[$key], $r['tickets'], $r['amount']);
            }

            return array_values($out);
        };
        $part = function (callable $is, ?array $of = null) use ($in): array {
            $hit = array_filter($of ?? $in, $is);

            return ['count' => count($hit), 'tickets' => array_sum(array_column($hit, 'tickets')), 'amount' => array_sum(array_column($hit, 'amount'))];
        };

        $total = $part(fn () => true);
        $refund = $part(fn ($r) => $r['out'], $rows);

        return [
            'summary' => [
                'total' => $total,
                'net' => $total['amount'] - $refund['amount'],
                'methods' => $group('method'),
                'classes' => array_values($classes),
                'channels' => $group('channel'),
                'ticket_only' => $part(fn ($r) => $r['ticket_only']),
                'compliment' => $part(fn ($r) => $r['method'] === 'compliment') + ['value' => array_sum(array_column($in, 'free_value'))],
                'refund' => $refund,
                'voucher_snack' => $snack,
                'voucher_makan' => $meal,
                'unpaid' => $unpaid,
                'voided' => $voided,
            ],
            'rows' => $rows,
            'events' => array_map(fn ($id, $t) => ['id' => (string) $id, 'title' => $t], array_keys($titles), $titles),
        ];
    }

    /**
     * Whether an order's vouchers belong in this recap: it still stands, and its
     * first payment (or the booking itself, while unpaid) falls in the filter.
     */
    private static function handedOut(array $o, array $f): bool
    {
        if (! in_array($o['payment_status'] ?? '', ['Paid', 'Pending'], true)) {
            return false;
        }
        $live = array_values(array_filter($o['payments'] ?? [], fn ($p) => empty($p['void'])));
        if (isset($f['method']) && ! in_array($f['method'], array_column($live, 'method'), true)) {
            return false;
        }
        $day = self::day((string) ($live[0]['at'] ?? $o['created'] ?? ''));

        return $day === '' || ($day >= ($f['dari'] ?? '') && (($f['sampai'] ?? '') === '' || $day <= $f['sampai']));
    }

    /**
     * How many vouchers a typed list of numbers stands for: "001, 002", "001 002"
     * and "001-010" (ten). Words without a number count as one.
     */
    public static function voucherCount(string $text): int
    {
        $n = 0;
        $rest = preg_replace_callback('/(?<![\w-])(\d+)\s*(?:-|–|s\/d|sd|sampai)\s*(\d+)(?![\w-])/iu', function ($m) use (&$n) {
            $many = (int) $m[2] - (int) $m[1] + 1;
            if ($many < 2 || $many > 1000) {
                return $m[0];
            }
            $n += $many;

            return ',';
        }, $text) ?? $text;
        foreach (preg_split('/[,;\n&+]|\bdan\b/iu', $rest) ?: [] as $part) {
            $words = preg_split('/\s+/', trim($part), -1, PREG_SPLIT_NO_EMPTY) ?: [];
            $numbers = array_filter($words, fn ($w) => preg_match('/\d/', $w));
            $n += count($words) === count($numbers) ? count($words) : 1;
        }

        return $n;
    }

    /**
     * The first `$upTo` rupiah of an order shared over its lines by price; the
     * last line takes the rounding, so the shares add up to `$upTo` exactly.
     *
     * @return list<int>
     */
    private static function split(array $items, int $total, int $upTo): array
    {
        $out = [];
        foreach ($items as $i) {
            $out[] = intdiv($upTo * (int) ($i['price'] ?? 0), $total);
        }
        if ($out) {
            $out[count($out) - 1] += $upTo - array_sum($out);
        }

        return $out;
    }

    private static function add(array &$into, string $key, int $tickets, int $amount): void
    {
        $into[$key] ??= ['key' => $key, 'count' => 0, 'tickets' => 0, 'amount' => 0];
        $into[$key]['count']++;
        $into[$key]['tickets'] += $tickets;
        $into[$key]['amount'] += $amount;
    }

    private static function day(string $at): string
    {
        try {
            return $at === '' ? '' : (new \DateTimeImmutable($at))->setTimezone(new \DateTimeZone('Asia/Jakarta'))->format('Y-m-d');
        } catch (\Exception) {
            return '';
        }
    }
}
