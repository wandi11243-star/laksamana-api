<?php

namespace App\Modules\Stock\Services;

use App\Support\Legacy\Sesi;
use Carbon\Carbon;
use Throwable;

/**
 * Approval Order — ACC Head of the shopping form (legacy lib_stock_acc.php,
 * 3 Nov 2026). A shopping order made by a MEMBER of a division that has a
 * head (Kitchen / Bar / Floor) waits in `order_acc` until that head approves
 * it; only then is it born in `orders`, through the same batchOrder as any
 * submission. Orders made by the head, by an Ordering admin, or by a crew
 * member without a division go straight in.
 *
 * Why a table of its own: every screen reads `orders` with "status !==
 * Arsip"; a waiting row there would look like a valid order everywhere.
 *
 * Who is head: the Jadwal head list (HeadDirectory, via the whoami profile's
 * `headDivisi`). The member's division: the Office account's keterangan
 * (StockTeamScope::teams), lower-cased.
 *
 * FAIL OPEN, like legacy: no identity, no head list, or no `order_acc` table
 * (legacy creates it at runtime; this port never runs DDL — core has none)
 * means the order goes in as before the feature existed.
 */
class StockAcc
{
    public const DIVISI = ['kitchen', 'bar', 'floor'];

    private static array $adaTabel = [];

    public function __construct(private readonly StockOrders $orders) {}

    /** Does this connection hold `order_acc`? Read-only check, cached per connection. */
    public static function tersedia(): bool
    {
        if (StockSupport::onCore()) {
            return false;
        }
        $db = StockSupport::db();
        $key = $db->getName().'|'.$db->getDatabaseName();
        if (! array_key_exists($key, self::$adaTabel)) {
            self::$adaTabel[$key] = (int) $db->selectOne(
                'SELECT COUNT(*) AS c FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?',
                ['order_acc'])->c > 0;
        }

        return self::$adaTabel[$key];
    }

    /** Forget the cached table check (tests). */
    public static function lupakan(): void
    {
        self::$adaTabel = [];
    }

    /** pur_acc_divisi_akun(): kitchen/bar/floor named in the account's keterangan. */
    public static function divisiAkun(array $u): array
    {
        return array_values(array_intersect(array_map('strtolower', StockTeamScope::teams($u)), self::DIVISI));
    }

    /** pur_acc_head_akun(): divisions this account heads. */
    public static function headAkun(array $u): array
    {
        $h = isset($u['headDivisi']) && is_array($u['headDivisi']) ? $u['headDivisi'] : [];

        return array_values(array_intersect(array_map(fn ($x) => strtolower((string) $x), $h), self::DIVISI));
    }

    public static function admin(array $u): bool
    {
        return Sesi::isModuleAdmin($u, 'ordering');
    }

    /**
     * pur_acc_perlu(): the divisions whose head must approve, or [] when the
     * order may go straight in. $peta = HeadDirectory map (userId => [divisi]).
     */
    public static function perlu(?array $u, array $peta): array
    {
        if (! $u || ! self::tersedia() || self::admin($u)) {
            return [];
        }
        $div = self::divisiAkun($u);
        if (! $div || array_intersect($div, self::headAkun($u))) {
            return []; // no division, or the head's own order
        }
        $adaHead = [];
        foreach ($peta as $ds) {
            foreach ((array) $ds as $d) {
                $d = strtolower((string) $d);
                if (in_array($d, $div, true)) {
                    $adaHead[$d] = true;
                }
            }
        }

        // A division without a head never holds an order forever.
        return array_keys($adaHead);
    }

    /** pur_acc_simpan(): keep the submission as a request waiting for approval. */
    public function simpan(array $u, array $divisi, object $b): array
    {
        $orders = [];
        foreach ((array) ($b->orders ?? []) as $o) {
            if (! is_object($o) || trim(StockSupport::str($o->item ?? '')) === '') {
                continue;
            }
            $orders[] = ['item' => StockSupport::str($o->item), 'qty' => (float) ($o->qty ?? 0), 'unit' => StockSupport::str($o->unit ?? ''),
                'note' => StockSupport::str($o->note ?? '-'), 'tglDatang' => StockSupport::str($o->tglDatang ?? ''),
                'pic' => StockSupport::str($o->pic ?? '')];
        }
        if (! $orders) {
            return ['status' => 'error', 'message' => 'orders kosong'];
        }
        $id = 'ACC-'.StockSupport::now('ymd-His').'-'.strtoupper(bin2hex(random_bytes(2)));
        $data = ['orders' => $orders,
            'batchId' => trim(StockSupport::str($b->batchId ?? '')),
            'batchName' => trim(StockSupport::str($b->batchName ?? ''))];
        StockSupport::db()->insert('INSERT INTO `order_acc`
            (`id`,`waktu`,`pemohon_id`,`pemohon`,`divisi`,`tim`,`tgl_datang`,`status`,`data`)
            VALUES (?,?,?,?,?,?,?,\'menunggu\',?)', [
            $id, StockSupport::now(), (string) ($u['id'] ?? ''), (string) ($u['name'] ?? ''),
            implode(',', $divisi), trim(StockSupport::str($b->tim ?? '')), $orders[0]['tglDatang'],
            json_encode($data, JSON_UNESCAPED_UNICODE),
        ]);
        StockNotif::accMenunggu($u, $divisi, $id, $orders);

        return ['status' => 'success', 'menungguAcc' => true, 'accId' => $id, 'divisi' => $divisi,
            'created' => 0, 'merged' => 0, 'jumlah' => count($orders)];
    }

    /** pur_acc_baris(). */
    public static function baris(object $r): array
    {
        $d = json_decode((string) $r->data, true);
        if (! is_array($d)) {
            $d = [];
        }

        return ['id' => $r->id, 'waktu' => (string) $r->waktu, 'pemohonId' => (string) $r->pemohon_id, 'pemohon' => (string) $r->pemohon,
            'divisi' => (string) $r->divisi === '' ? [] : explode(',', (string) $r->divisi), 'tim' => (string) $r->tim,
            'tglDatang' => (string) $r->tgl_datang, 'status' => (string) $r->status, 'putusOleh' => (string) $r->putus_oleh,
            'putusAt' => $r->putus_at === null ? null : (string) $r->putus_at, 'alasan' => (string) ($r->alasan ?? ''),
            'orders' => $d['orders'] ?? [], 'batchId' => $d['batchId'] ?? '', 'batchName' => $d['batchName'] ?? '',
            'hasil' => $d['hasil'] ?? null,
            // what was actually approved (the head may change quantities): "5 → 3"
            'ordersAcc' => $d['ordersAcc'] ?? null];
    }

    /**
     * pur_acc_daftar(): what waits for the caller's approval, the decided
     * history of the divisions it heads (Ordering admin: every division,
     * newest decision first), and the caller's own requests.
     */
    public function daftar(array $u): array
    {
        $head = self::headAkun($u);
        $admin = self::admin($u);
        $kosong = ['head' => $head, 'admin' => $admin, 'tersedia' => self::tersedia(), 'menunggu' => [], 'riwayat' => [], 'milik' => []];
        if (! self::tersedia()) {
            return $kosong;
        }
        $batas = Carbon::now(StockSupport::TZ)->subDays(60)->format('Y-m-d H:i:s');
        $rows = StockSupport::db()->select("SELECT * FROM `order_acc`
             WHERE `status` IN ('menunggu','diproses') OR `waktu` >= ?
             ORDER BY `waktu` DESC LIMIT 600", [$batas]);
        $tunggu = [];
        $milik = [];
        $riwayat = [];
        foreach ($rows as $r) {
            $x = self::baris($r);
            $diDivisiku = $admin || array_intersect($x['divisi'], $head);
            if ($x['status'] === 'menunggu' && $diDivisiku) {
                $tunggu[] = $x;
            }
            if ($x['status'] !== 'menunggu' && $x['status'] !== 'diproses' && $diDivisiku) {
                $riwayat[] = $x;
            }
            if ($x['pemohonId'] !== '' && $x['pemohonId'] === (string) ($u['id'] ?? '')) {
                $milik[] = $x;
            }
        }
        usort($riwayat, fn ($a, $b) => strcmp((string) $b['putusAt'], (string) $a['putusAt']));

        return ['menunggu' => $tunggu, 'riwayat' => array_slice($riwayat, 0, 200), 'milik' => array_slice($milik, 0, 50)] + $kosong;
    }

    /**
     * pur_acc_putus(): approve or reject. Guard on the server: the head of the
     * request's division, or an Ordering admin. `orders` (optional) = the
     * quantities and units changed by the head, by row position; 0 drops the row.
     * Errors carry `code`: not_found, forbidden, decided, invalid.
     */
    public function putus(array $u, string $id, object $b): array
    {
        if (! self::tersedia()) {
            return ['status' => 'error', 'code' => 'not_found', 'message' => 'Pengajuan tidak ditemukan.'];
        }
        $db = StockSupport::db();
        $r = $db->selectOne('SELECT * FROM `order_acc` WHERE `id` = ?', [trim($id)]);
        if (! $r) {
            return ['status' => 'error', 'code' => 'not_found', 'message' => 'Pengajuan tidak ditemukan.'];
        }
        $x = self::baris($r);
        if (! self::admin($u) && ! array_intersect($x['divisi'], self::headAkun($u))) {
            return ['status' => 'error', 'code' => 'forbidden', 'message' => 'Hanya head divisi '.implode('/', $x['divisi']).' yang bisa menyetujui pengajuan ini.'];
        }
        if ($x['status'] !== 'menunggu') {
            return ['status' => 'error', 'code' => 'decided', 'message' => 'Pengajuan ini sudah diputuskan ('.$x['status'].').'];
        }
        $nama = (string) ($u['name'] ?? '');

        if (($b->keputusan ?? '') !== 'setuju') {
            $alasan = trim(StockSupport::str($b->alasan ?? ''));
            if ($alasan === '') {
                return ['status' => 'error', 'code' => 'invalid', 'message' => 'Alasan penolakan wajib diisi.'];
            }
            $n = $db->update("UPDATE `order_acc` SET `status`='ditolak', `putus_oleh`=?, `putus_at`=?, `alasan`=?
                               WHERE `id`=? AND `status`='menunggu'", [$nama, StockSupport::now(), $alasan, $x['id']]);
            if ($n !== 1) {
                return ['status' => 'error', 'code' => 'decided', 'message' => 'Pengajuan sudah diputuskan orang lain.'];
            }

            return ['status' => 'success', 'keputusan' => 'ditolak'];
        }

        // Claim first (atomic) so two heads pressing at once never create the orders twice.
        if ($db->update("UPDATE `order_acc` SET `status`='diproses' WHERE `id`=? AND `status`='menunggu'", [$x['id']]) !== 1) {
            return ['status' => 'error', 'code' => 'decided', 'message' => 'Pengajuan sudah diputuskan orang lain.'];
        }
        $kembali = fn () => $db->update("UPDATE `order_acc` SET `status`='menunggu' WHERE `id`=? AND `status`='diproses'", [$x['id']]);

        $ubah = isset($b->orders) && is_array($b->orders) ? $b->orders : null;
        $kirim = [];
        foreach ($x['orders'] as $i => $o) {
            if ($ubah !== null && isset($ubah[$i]) && is_object($ubah[$i])) {
                $q = isset($ubah[$i]->qty) ? max(0, round((float) $ubah[$i]->qty, 3)) : (float) $o['qty'];
                // An empty unit is ignored, never stored: the line keeps the one it was requested in.
                $unit = trim(StockSupport::str($ubah[$i]->unit ?? ''));
                $unit = $unit === '' ? (string) $o['unit'] : mb_substr($unit, 0, 40);
                $beda = $unit !== (string) $o['unit'];
                if ($beda || (float) $o['qty'] !== $q) {
                    $dari = self::angka($o['qty']).($beda ? rtrim(' '.$o['unit']) : '');
                    $ke = self::angka($q).($beda ? ' '.$unit : '');
                    $o['note'] = trim(((string) $o['note'] === '-' ? '' : (string) $o['note'])." | diubah head {$dari}→{$ke}", ' |');
                }
                $o['qty'] = $q;
                $o['unit'] = $unit;
            }
            if ((float) $o['qty'] <= 0) {
                continue;
            }
            $kirim[] = (object) $o;
        }
        if (! $kirim) {
            $kembali();

            return ['status' => 'error', 'code' => 'invalid', 'message' => 'Tidak ada barang tersisa — tolak saja pengajuannya.'];
        }

        $meta = (object) ['batchId' => $x['batchId'], 'batchName' => $x['batchName'], 'tim' => $x['tim']];
        try {
            $hasil = $this->orders->batchOrder($kirim, $meta);
            // The batch to join is gone: a new batch instead, never a failure.
            if (($hasil['status'] ?? '') !== 'success' && $x['batchId'] !== '') {
                $meta->batchId = '';
                $hasil = $this->orders->batchOrder($kirim, $meta);
            }
        } catch (Throwable $e) {
            $kembali();
            throw $e;
        }
        if (($hasil['status'] ?? '') !== 'success') {
            $kembali();

            return ['status' => 'error', 'code' => 'invalid', 'message' => (string) ($hasil['message'] ?? 'Gagal membuat order.')];
        }

        $d = json_decode((string) $r->data, true);
        if (! is_array($d)) {
            $d = [];
        }
        $d['hasil'] = ['batchId' => $hasil['batchId'] ?? '', 'created' => $hasil['created'] ?? 0, 'merged' => $hasil['merged'] ?? 0];
        $d['ordersAcc'] = array_map(fn ($o) => (array) $o, $kirim);
        $db->update("UPDATE `order_acc` SET `status`='disetujui', `putus_oleh`=?, `putus_at`=?, `data`=? WHERE `id`=?",
            [$nama, StockSupport::now(), json_encode($d, JSON_UNESCAPED_UNICODE), $x['id']]);

        return ['status' => 'success', 'keputusan' => 'disetujui', 'created' => $hasil['created'] ?? 0,
            'merged' => $hasil['merged'] ?? 0, 'batchId' => $hasil['batchId'] ?? ''];
    }

    /** pur_acc_batal(): the requester withdraws their own request while it waits. */
    public function batal(array $u, string $id): array
    {
        $n = self::tersedia() ? StockSupport::db()->update("UPDATE `order_acc` SET `status`='dibatalkan', `putus_oleh`=?, `putus_at`=?
                WHERE `id`=? AND `status`='menunggu' AND `pemohon_id`=?",
            [(string) ($u['name'] ?? ''), StockSupport::now(), trim($id), (string) ($u['id'] ?? '')]) : 0;
        if ($n !== 1) {
            return ['status' => 'error', 'code' => 'decided', 'message' => 'Pengajuan tidak bisa dibatalkan (sudah diputuskan, atau bukan milikmu).'];
        }

        return ['status' => 'success'];
    }

    /** PHP's own float-to-string of legacy ("5" not "5.0"). */
    private static function angka(mixed $n): string
    {
        $f = (float) $n;

        return floor($f) == $f ? (string) (int) $f : (string) $f;
    }
}
