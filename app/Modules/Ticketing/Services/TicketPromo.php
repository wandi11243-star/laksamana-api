<?php

namespace App\Modules\Ticketing\Services;

use App\Modules\Event\Services\EventRecords;
use App\Modules\Event\Services\EventSchema;
use App\Modules\Event\Services\EventState;
use App\Support\Modules;
use App\Support\RowSync;

/**
 * Promos of one event, chosen by the crew while booking. Kept in the event
 * module's settings (no table of its own). Two kinds:
 *  - `bertingkat`: the price per ticket drops once enough tickets are bought;
 *  - `gratis`: buy `buy`, get `free` (the free ones are among those picked).
 */
class TicketPromo
{
    private const SETTING = 'tiketPromo';

    public function __construct(private readonly EventState $ems, private readonly EventRecords $records) {}

    /** @return list<array<string,mixed>> */
    public function list(string $eventId): array
    {
        return array_values((array) (((array) $this->ems->setting(self::SETTING, []))[$eventId] ?? []));
    }

    /**
     * Replace the event's promos with this list.
     *
     * @param  list<array<string,mixed>>  $promos  validated, see the controller
     * @return list<array<string,mixed>>
     */
    public function save(string $eventId, array $promos): array
    {
        $classes = array_column($this->ems->emsRows('ticketClasses', ['event_id' => $eventId]), 'id');
        if (! $this->ems->emsRow('events', $eventId)) {
            throw new BoxOfficeError('Event tidak ditemukan.', 'not_found', 404);
        }

        $clean = [];
        foreach ($promos as $p) {
            $name = trim($p['name']);
            if (array_diff($p['class_ids'], $classes)) {
                throw new BoxOfficeError('Promo "'.$name.'": kelas tiket tidak ada di event ini.', 'unknown_class');
            }
            $row = [
                'id' => ($p['id'] ?? '') !== '' ? (string) $p['id'] : TicketShop::uid('prm'),
                'name' => $name, 'type' => $p['type'], 'class_ids' => array_values($p['class_ids']),
                'active' => (bool) ($p['active'] ?? true), 'tiers' => [], 'buy' => 0, 'free' => 0,
            ];
            if ($p['type'] === 'gratis') {
                if (empty($p['buy']) || empty($p['free'])) {
                    throw new BoxOfficeError('Promo "'.$name.'": isi jumlah beli dan jumlah gratis.');
                }
                $row['buy'] = (int) $p['buy'];
                $row['free'] = (int) $p['free'];
            } else {
                foreach ($p['tiers'] ?? [] as $t) {
                    $row['tiers'][(int) $t['min']] = ['min' => (int) $t['min'], 'price' => (int) $t['price']];
                }
                if (! $row['tiers']) {
                    throw new BoxOfficeError('Promo "'.$name.'": isi minimal satu tingkat harga.');
                }
                ksort($row['tiers']);
                $row['tiers'] = array_values($row['tiers']);
            }
            $clean[] = $row;
        }

        return $this->records->write(function () use ($eventId, $clean) {
            $all = (array) $this->ems->setting(self::SETTING, []);
            $all[$eventId] = $clean;
            RowSync::putSetting(Modules::db('event'), self::SETTING, $all, EventSchema::table('settings'), EventSchema::onCore());

            return $clean;
        });
    }

    /**
     * Price the booking's items by one promo. Items of other classes stay as they are.
     *
     * @param  list<array<string,mixed>>  $items  as BoxOffice builds them
     * @return array{items: list<array<string,mixed>>, promo: array{id:string,name:string}}
     */
    public function apply(string $eventId, string $promoId, array $items): array
    {
        $promo = array_column($this->list($eventId), null, 'id')[$promoId] ?? null;
        if (! $promo || empty($promo['active'])) {
            throw new BoxOfficeError('Promo ini sudah tidak berlaku. Muat ulang lalu pilih lagi.', 'promo_gone', 409);
        }
        $hit = array_keys(array_filter($items, fn ($it) => in_array($it['class_id'], $promo['class_ids'], true)));
        if (! $hit) {
            throw new BoxOfficeError('Promo "'.$promo['name'].'" tidak berlaku untuk tiket yang dipilih.', 'promo_not_met');
        }
        $count = array_sum(array_map(fn ($i) => (int) $items[$i]['capacity'], $hit));

        $unit = null; // bertingkat: the price of the highest tier reached
        $free = 0;    // gratis: tickets still to be given away
        if ($promo['type'] === 'gratis') {
            $free = intdiv($count, $promo['buy'] + $promo['free']) * $promo['free'];
            if ($free === 0) {
                throw new BoxOfficeError('Promo "'.$promo['name'].'" butuh minimal '.($promo['buy'] + $promo['free']).' tiket (sudah termasuk yang gratis).', 'promo_not_met');
            }
            // the cheapest are the free ones
            usort($hit, fn ($a, $b) => [intdiv($items[$a]['list_price'], $items[$a]['capacity']), $a] <=> [intdiv($items[$b]['list_price'], $items[$b]['capacity']), $b]);
        } else {
            foreach ($promo['tiers'] as $t) {
                $unit = $count >= $t['min'] ? $t['price'] : $unit;
            }
        }

        foreach ($hit as $i) {
            $qty = (int) $items[$i]['capacity'];
            $list = intdiv((int) $items[$i]['list_price'], $qty);
            $given = min($free, $qty);
            $free -= $given;
            $price = $promo['type'] === 'gratis' ? $list * ($qty - $given) : ($unit === null ? $list * $qty : $unit * $qty);
            $items[$i]['price'] = $price;
            $items[$i]['price_reason'] = $price === (int) $items[$i]['list_price'] ? '' : 'Promo: '.$promo['name'];
            $items[$i]['promo_free'] = $given;
        }

        return ['items' => $items, 'promo' => ['id' => $promo['id'], 'name' => $promo['name']]];
    }
}
