<?php

namespace App\Modules\Stock\Services;

use RuntimeException;
use Throwable;

/**
 * Bought Prasmanan menus of a Marketing event -> Monitor Order (owner, Dec 2026).
 *
 * Some Prasmanan menus (Bolu, Kue Sus, Nona Manis, ...) are bought from a vendor
 * instead of cooked; HPP marks them in settings (`StockHpp::DIBELI`). Marketing
 * confirms each such row in the event's Menu Final; Purchasing sees every Deal
 * event's bought rows in Monitor Order › Event and orders them (from H-2), one
 * vendor per line, even when Marketing has not confirmed yet (`konfirmMkt` false).
 *
 * All lines of one event live in ONE batch, `EVT-<event id>`. Ordering a menu
 * again updates its line while Purchasing has not handled it (no arrival status,
 * still Aktif); a handled line never changes (`terkunci`). Only names on the
 * bought list are accepted, so this is not an open order form. The batch is
 * hidden from the crew's "join a batch" list (StockOrders::batches).
 */
class StockPesanEvent
{
    public const AWALAN = 'EVT-';

    public function __construct(private readonly StockHpp $hpp) {}

    public static function batchId(string $eventId): string
    {
        return self::AWALAN.substr((string) preg_replace('/[^A-Za-z0-9_-]/', '', $eventId), 0, 40);
    }

    /** @return list<array{id:string, nama:string, satuan:string, jenis:string, vendor:string}> active bought Prasmanan menus; `vendor` = HPP's vendor for it */
    public function menuDibeli(): array
    {
        $s = $this->hpp->settings();
        $ids = $s[StockHpp::DIBELI] ?? [];
        $vendor = (array) ($s[StockHpp::VENDOR_DIBELI] ?? []);
        if (! $ids) {
            return [];
        }
        $tanda = implode(',', array_fill(0, count($ids), '?'));
        $out = [];
        foreach (StockSupport::db()->select(StockSupport::q("SELECT {id} AS `id`, nama, jenis, seksi, yield_unit, aktif FROM {hpp_resep} WHERE {id} IN ($tanda) ORDER BY nama"), $ids) as $r) {
            if ((string) $r->aktif === '0' || ! preg_match('/^PRASMANAN\b/i', (string) $r->seksi)) {
                continue;
            }
            $out[] = ['id' => (string) $r->id, 'nama' => trim((string) $r->nama),
                'satuan' => trim((string) $r->yield_unit) ?: 'Porsi', 'jenis' => (string) $r->jenis === 'drink' ? 'drink' : 'food',
                'vendor' => (string) ($vendor[(string) $r->id] ?? '')];
        }

        return $out;
    }

    /** @return list<array<string,mixed>> one event's order lines as Monitor Order holds them */
    public function baris(string $eventId): array
    {
        return $this->barisBanyak([$eventId])[$eventId] ?? [];
    }

    /**
     * @param  list<string>  $eventIds
     * @return array<string, list<array<string,mixed>>> lines per event id
     */
    public function barisBanyak(array $eventIds): array
    {
        if (! $eventIds) {
            return [];
        }
        $peta = [];
        foreach ($eventIds as $id) {
            $peta[self::batchId($id)] = $id;
        }
        $tanda = implode(',', array_fill(0, count($peta), '?'));
        $out = [];
        foreach (StockSupport::rows(StockSupport::db()->select(
            StockSupport::q("SELECT {*orders} FROM {orders} WHERE `batch_id` IN ($tanda) ORDER BY `row_index`"), array_keys($peta))) as $r) {
            $out[$peta[$r['batch_id']]][] = self::keluar(StockOrders::fromRow($r));
        }

        return $out;
    }

    /** @return array<string,string> lower-case item => the vendor of its latest event order, for the suggestion */
    public function vendorTerakhir(): array
    {
        $out = [];
        foreach (StockSupport::db()->select(StockSupport::q(
            "SELECT `item`, `data` FROM {orders} WHERE `batch_id` LIKE 'EVT-%' ORDER BY `row_index` DESC LIMIT 1000")) as $r) {
            $k = StockSupport::lower(trim((string) $r->item));
            $v = trim((string) (StockSupport::obj($r->data)->vendor ?? ''));
            if ($v !== '' && ! isset($out[$k])) {
                $out[$k] = $v;
            }
        }

        return $out;
    }

    /**
     * Order (or re-order) bought menus of one event.
     *
     * @param  list<array{item:string, qty:float, unit?:string, note?:string, vendor?:string, konfirm?:bool}>  $items
     * @return array{batchId:string, dibuat:int, diubah:int, terkunci:list<string>, baris:list<array<string,mixed>>}
     */
    public function pesan(string $eventId, string $namaEvent, string $tgl, array $items, string $pic): array
    {
        $menu = [];
        foreach ($this->menuDibeli() as $m) {
            $menu[StockSupport::lower($m['nama'])] = $m;
        }
        $mau = [];
        foreach ($items as $it) {
            $k = StockSupport::lower(trim($it['item']));
            if (! isset($menu[$k])) {
                throw new RuntimeException('"'.$it['item'].'" bukan menu Prasmanan yang ditandai dibeli di HPP.');
            }
            $mau[$k] = ['item' => $menu[$k]['nama'], 'qty' => (float) $it['qty'],
                'unit' => trim((string) ($it['unit'] ?? '')) ?: $menu[$k]['satuan'],
                'note' => trim((string) ($it['note'] ?? '')), 'vendor' => trim((string) ($it['vendor'] ?? '')),
                'konfirm' => (bool) ($it['konfirm'] ?? false),
                'tim' => $menu[$k]['jenis'] === 'drink' ? 'Bar' : 'Kitchen'];
        }

        $bid = self::batchId($eventId);
        $nama = StockSupport::fit('orders', 'batch_name', mb_substr('Event · '.trim($namaEvent), 0, 120));
        $pic = StockSupport::fit('orders', 'pic', $pic);
        $db = StockSupport::db();
        $hasil = ['dibuat' => 0, 'diubah' => 0, 'terkunci' => []];

        $db->transaction(function () use ($db, $bid, $nama, $tgl, $pic, &$mau, &$hasil) {
            $maxRow = (int) $db->selectOne(StockSupport::q('SELECT COALESCE(MAX(`row_index`), 1) AS m FROM {orders} FOR UPDATE'))->m;
            $jml = (int) $db->selectOne(StockSupport::q('SELECT COUNT(*) AS c FROM {orders}'))->c;
            $ada = StockSupport::rows($db->select(StockSupport::q('SELECT {*orders} FROM {orders} WHERE `batch_id` = ? FOR UPDATE'), [$bid]));

            foreach ($ada as $r) {
                $o = StockOrders::fromRow($r);
                $k = StockSupport::lower((string) $o->item);
                if (! isset($mau[$k])) {
                    continue;
                }
                $m = $mau[$k];
                unset($mau[$k]);
                if (trim((string) $o->kedatangan) !== '' || (string) $o->status !== 'Aktif') {
                    $hasil['terkunci'][] = (string) $o->item;

                    continue;
                }
                $rec = StockSupport::obj($r['data']);
                $rec->qty = $m['qty'];
                $rec->unit = $m['unit'];
                $rec->tglDatang = $tgl;
                $rec->note = $m['note'] !== '' ? $m['note'] : '-';
                $rec->vendor = $m['vendor'];
                $rec->konfirmMkt = $m['konfirm'];
                $rec->batchName = $nama;
                $db->update(StockSupport::q('UPDATE {orders} SET `qty` = ?, `unit` = ?, `tgl_datang` = ?, `batch_name` = ?, `data` = ? WHERE `row_index` = ?'),
                    [$m['qty'], $m['unit'], $tgl, $nama, StockSupport::enc($rec), (int) $o->rowIndex]);
                $hasil['diubah']++;
            }

            foreach (array_values($mau) as $i => $m) {
                $row = $maxRow + $i + 1;
                $rec = (object) [
                    'rowIndex' => $row,
                    'nomorOrder' => StockOrders::nomorOrder($m['item'], $jml + $i + 1),
                    'timestamp' => StockSupport::now(),
                    'item' => StockSupport::fit('orders', 'item', $m['item']),
                    'qty' => $m['qty'],
                    'unit' => StockSupport::fit('orders', 'unit', $m['unit']),
                    'note' => $m['note'] !== '' ? $m['note'] : '-',
                    'tglDatang' => $tgl,
                    'pic' => $pic,
                    'status' => 'Aktif',
                    'kedatangan' => '',
                    'catatan' => '',
                    'batchId' => $bid,
                    'batchName' => $nama,
                    'tim' => $m['tim'],
                    'vendor' => $m['vendor'],
                    'konfirmMkt' => $m['konfirm'],
                ];
                $db->insert(StockSupport::q('INSERT INTO {orders}
                    (`nomor_order`,`row_index`,`waktu`,`item`,`qty`,`unit`,`tgl_datang`,`pic`,`status`,`kedatangan`,`batch_id`,`batch_name`,`tim`,`data`)
                    VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?)'),
                    [$rec->nomorOrder, $row, $rec->timestamp, $rec->item, $rec->qty, $rec->unit, $tgl, $pic, 'Aktif', '',
                        $bid, $nama, $rec->tim, StockSupport::enc($rec)]);
                $hasil['dibuat']++;
            }
        });

        if ($hasil['dibuat'] > 0) {
            try {
                StockNotif::orderBaru(['created' => $hasil['dibuat'], 'merged' => 0, 'batchId' => $bid, 'batchName' => $nama],
                    [(object) ['pic' => $pic, 'tglDatang' => $tgl]]);
            } catch (Throwable) {
                // a notification never breaks an order
            }
        }

        return ['batchId' => $bid] + $hasil + ['baris' => $this->baris($eventId)];
    }

    /** The fields the event page and Monitor Order › Event show. */
    private static function keluar(object $o): array
    {
        return [
            'nomorOrder' => (string) $o->nomorOrder,
            'item' => (string) $o->item,
            'qty' => (float) $o->qty,
            'unit' => (string) $o->unit,
            'tglDatang' => (string) $o->tglDatang,
            'note' => (string) ($o->note ?? ''),
            'vendor' => (string) ($o->vendor ?? ''),
            'konfirmMkt' => (bool) ($o->konfirmMkt ?? false),
            'kedatangan' => (string) $o->kedatangan,
            'status' => (string) $o->status,
            'tim' => (string) ($o->tim ?? ''),
            'pic' => (string) $o->pic,
            'waktu' => (string) $o->timestamp,
        ];
    }
}
