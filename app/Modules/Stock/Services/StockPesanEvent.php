<?php

namespace App\Modules\Stock\Services;

use RuntimeException;
use Throwable;

/**
 * Bought Prasmanan menus of a Marketing event -> Monitor Order (owner, Dec 2026).
 *
 * Some Prasmanan menus (Bolu, Kue Sus, Nona Manis, ...) are bought from a vendor
 * instead of cooked; HPP marks them in settings (`StockHpp::DIBELI`). The event
 * page lists the ones its Menu Final uses and sends them here as ONE batch per
 * event, `EVT-<event id>`, so sending again updates that batch instead of
 * adding a second order:
 *  - a line still untouched by Purchasing (no arrival status, still Aktif) gets
 *    the new qty / unit / date / note, or is deleted when it left the list;
 *  - a line Purchasing already handled is never changed (reported as `terkunci`);
 *  - only names on the bought list are accepted, so this is not an open order form.
 * The batch is hidden from the crew's "join a batch" list (StockOrders::batches).
 */
class StockPesanEvent
{
    public const AWALAN = 'EVT-';

    public function __construct(private readonly StockHpp $hpp) {}

    public static function batchId(string $eventId): string
    {
        return self::AWALAN.substr((string) preg_replace('/[^A-Za-z0-9_-]/', '', $eventId), 0, 40);
    }

    /** @return list<array{id:string, nama:string, satuan:string, jenis:string}> active bought Prasmanan menus */
    public function menuDibeli(): array
    {
        $ids = $this->hpp->settings()[StockHpp::DIBELI] ?? [];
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
                'satuan' => trim((string) $r->yield_unit) ?: 'Porsi', 'jenis' => (string) $r->jenis === 'drink' ? 'drink' : 'food'];
        }

        return $out;
    }

    /** @return list<array<string,mixed>> the event's order lines as Monitor Order holds them */
    public function baris(string $eventId): array
    {
        $rows = StockSupport::rows(StockSupport::db()->select(
            StockSupport::q('SELECT {*orders} FROM {orders} WHERE `batch_id` = ? ORDER BY `row_index`'), [self::batchId($eventId)]));

        return array_map(fn (array $r) => self::keluar(StockOrders::fromRow($r)), $rows);
    }

    /**
     * @param  list<array{item:string, qty:float, unit?:string, note?:string}>  $items
     * @return array{batchId:string, dibuat:int, diubah:int, dihapus:int, terkunci:list<string>, baris:list<array<string,mixed>>}
     */
    public function kirim(string $eventId, string $namaEvent, string $tgl, array $items, string $pic): array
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
            $unit = trim((string) ($it['unit'] ?? '')) ?: $menu[$k]['satuan'];
            $note = trim((string) ($it['note'] ?? ''));
            if (isset($mau[$k]) && $mau[$k]['unit'] === $unit) {
                // one menu in two groups (e.g. welcome & afternoon snack): one line
                $mau[$k]['qty'] += $it['qty'];
                $mau[$k]['note'] = trim($mau[$k]['note'].' | '.$note, ' |');

                continue;
            }
            $mau[$k] = ['item' => $menu[$k]['nama'], 'qty' => (float) $it['qty'], 'unit' => $unit, 'note' => $note,
                'tim' => $menu[$k]['jenis'] === 'drink' ? 'Bar' : 'Kitchen'];
        }

        $bid = self::batchId($eventId);
        $nama = StockSupport::fit('orders', 'batch_name', mb_substr('Event · '.trim($namaEvent), 0, 120));
        $pic = StockSupport::fit('orders', 'pic', $pic);
        $db = StockSupport::db();
        $hasil = ['dibuat' => 0, 'diubah' => 0, 'dihapus' => 0, 'terkunci' => []];
        $baru = [];

        $db->transaction(function () use ($db, $bid, $nama, $tgl, $pic, &$mau, &$hasil, &$baru) {
            $maxRow = (int) $db->selectOne(StockSupport::q('SELECT COALESCE(MAX(`row_index`), 1) AS m FROM {orders} FOR UPDATE'))->m;
            $jml = (int) $db->selectOne(StockSupport::q('SELECT COUNT(*) AS c FROM {orders}'))->c;
            $ada = StockSupport::rows($db->select(StockSupport::q('SELECT {*orders} FROM {orders} WHERE `batch_id` = ? FOR UPDATE'), [$bid]));

            foreach ($ada as $r) {
                $o = StockOrders::fromRow($r);
                $k = StockSupport::lower((string) $o->item);
                $terkunci = trim((string) $o->kedatangan) !== '' || (string) $o->status !== 'Aktif';
                if ($terkunci) {
                    if (isset($mau[$k])) {
                        $hasil['terkunci'][] = (string) $o->item;
                        unset($mau[$k]);
                    }

                    continue;
                }
                if (! isset($mau[$k])) {
                    $db->delete(StockSupport::q('DELETE FROM {orders} WHERE `row_index` = ?'), [(int) $o->rowIndex]);
                    $hasil['dihapus']++;

                    continue;
                }
                $m = $mau[$k];
                unset($mau[$k]);
                $sama = (float) $o->qty === $m['qty'] && (string) $o->unit === $m['unit'] && (string) $o->tglDatang === $tgl
                    && (string) ($o->note ?? '-') === ($m['note'] !== '' ? $m['note'] : '-') && (string) $o->batchName === $nama;
                if ($sama) {
                    continue;
                }
                $rec = StockSupport::obj($r['data']);
                $rec->qty = $m['qty'];
                $rec->unit = $m['unit'];
                $rec->tglDatang = $tgl;
                $rec->note = $m['note'] !== '' ? $m['note'] : '-';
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
                ];
                $db->insert(StockSupport::q('INSERT INTO {orders}
                    (`nomor_order`,`row_index`,`waktu`,`item`,`qty`,`unit`,`tgl_datang`,`pic`,`status`,`kedatangan`,`batch_id`,`batch_name`,`tim`,`data`)
                    VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?)'),
                    [$rec->nomorOrder, $row, $rec->timestamp, $rec->item, $rec->qty, $rec->unit, $tgl, $pic, 'Aktif', '',
                        $bid, $nama, $rec->tim, StockSupport::enc($rec)]);
                $baru[] = $rec;
                $hasil['dibuat']++;
            }
        });

        try {
            StockNotif::orderBaru(['created' => $hasil['dibuat'], 'merged' => $hasil['diubah'], 'batchId' => $bid, 'batchName' => $nama],
                [(object) ['pic' => $pic, 'tglDatang' => $tgl]]);
        } catch (Throwable) {
            // a notification never breaks an order
        }

        return ['batchId' => $bid] + $hasil + ['baris' => $this->baris($eventId)];
    }

    /** The fields the event page shows. */
    private static function keluar(object $o): array
    {
        return [
            'nomorOrder' => (string) $o->nomorOrder,
            'item' => (string) $o->item,
            'qty' => (float) $o->qty,
            'unit' => (string) $o->unit,
            'tglDatang' => (string) $o->tglDatang,
            'note' => (string) ($o->note ?? ''),
            'kedatangan' => (string) $o->kedatangan,
            'status' => (string) $o->status,
            'tim' => (string) ($o->tim ?? ''),
            'pic' => (string) $o->pic,
            'waktu' => (string) $o->timestamp,
        ];
    }
}
