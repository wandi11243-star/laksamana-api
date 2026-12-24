<?php

namespace App\Modules\Ticketing\Services;

use App\Modules\Event\Services\EventState;

/**
 * Ticket money, for reconciliation. These rupiah are ALREADY part of the
 * cashier's daily omset, so nothing here is ever added to it.
 *
 * One line per payment received: box-office payments as recorded, the online
 * shop as `xendit`, the old sales form as '' (it never asked how).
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

        $rows = [];
        $unpaid = ['count' => 0, 'amount' => 0];
        $voided = ['count' => 0, 'amount' => 0];
        $classes = [];
        foreach ($this->ems->emsRows('orders', $eventId === '' ? [] : ['event_id' => $eventId]) as $o) {
            $status = (string) ($o['payment_status'] ?? '');
            if ($status === 'Pending' && isset($o['booking_key'])) {
                $unpaid['count']++;
                $unpaid['amount'] += (int) ($o['total'] ?? 0);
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
            foreach ($payments as $p) {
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
                $items = $o['items'] ?? [];
                $n = $tickets[$o['id']] ?? array_sum(array_map(fn ($i) => (int) ($i['capacity'] ?? 1), $items));
                $rows[] = [
                    'order_id' => $o['id'], 'event_id' => (string) ($o['event_id'] ?? ''),
                    'event' => $titles[$o['event_id'] ?? ''] ?? '', 'date' => $day, 'at' => $p['at'] ?? '',
                    'name' => (string) ($o['buyer_name'] ?? ''), 'phone' => (string) ($o['phone'] ?? ''),
                    'method' => (string) ($p['method'] ?? ''), 'amount' => (int) $p['amount'], 'tickets' => $n,
                    'channel' => (string) ($o['channel'] ?? ''), 'ticket_only' => (bool) ($o['ticket_only'] ?? false),
                    'by' => (string) ($p['by'] ?? ''), 'approver' => (string) ($p['approver'] ?? ''), 'reason' => (string) ($p['reason'] ?? ''),
                    'refunded' => $status === 'Refunded', 'box_office' => isset($o['booking_key']),
                ];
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

        $group = function (string $key) use ($rows): array {
            $out = [];
            foreach ($rows as $r) {
                self::add($out, (string) $r[$key], $r['tickets'], $r['amount']);
            }

            return array_values($out);
        };
        $part = function (callable $is) use ($rows): array {
            $hit = array_filter($rows, $is);

            return ['count' => count($hit), 'tickets' => array_sum(array_column($hit, 'tickets')), 'amount' => array_sum(array_column($hit, 'amount'))];
        };

        return [
            'summary' => [
                'total' => $part(fn () => true),
                'methods' => $group('method'),
                'classes' => array_values($classes),
                'channels' => $group('channel'),
                'ticket_only' => $part(fn ($r) => $r['ticket_only']),
                'compliment' => $part(fn ($r) => $r['method'] === 'compliment'),
                'refunded' => $part(fn ($r) => $r['refunded']),
                'unpaid' => $unpaid,
                'voided' => $voided,
            ],
            'rows' => $rows,
            'events' => array_map(fn ($id, $t) => ['id' => (string) $id, 'title' => $t], array_keys($titles), $titles),
        ];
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
