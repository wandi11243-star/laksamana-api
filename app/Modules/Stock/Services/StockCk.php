<?php

namespace App\Modules\Stock\Services;

use stdClass;

/**
 * Central Kitchen (lib_stock_ck.php): the CK product master (products with
 * sumber 'ck'/'both'), the ledger behind ck.php (balance, movements, manual
 * save/delete, outlet deliveries) and the order-arrival sync used by orders.
 *
 * Two rules that keep the balance right: the balance is never stored (always
 * SUM(masuk) - SUM(keluar) of ck_stock), and every qty is stored in the base
 * unit, converted once at the door (keDasar).
 *
 * Two warehouses, one engine (legacy 10 Oct 2026, "DUA GUDANG, SATU MESIN"):
 * every call takes a `gudang` — 'ck' (Central Kitchen, the default and the
 * old behaviour) or 'bar' (Gudang Bar). One table, told apart by the
 * `gudang` column (DEFAULT 'ck'). Gudang Bar goods are products with
 * sumber 'bar' ("Vendor & Gudang Bar"); their requests are batches named
 * "Gudang Bar". Legacy adds the column itself at runtime (pur_ck_pastikan);
 * this port never runs that DDL: it checks information_schema read-only.
 * Without the column Central Kitchen works as before and Gudang Bar is refused.
 */
class StockCk
{
    public const GUDANG_NAMA = ['ck' => 'Central Kitchen', 'bar' => 'Gudang Bar'];

    /** @var array<string, bool> connection|database => has the `gudang` column */
    private static array $kolomGudang = [];

    /** pur_ck_gudang(): 'bar', or 'ck' for anything else. */
    public static function gudang(mixed $g): string
    {
        return strtolower(trim(StockSupport::str($g ?? ''))) === 'bar' ? 'bar' : 'ck';
    }

    public static function namaGudang(mixed $g): string
    {
        return self::GUDANG_NAMA[self::gudang($g)];
    }

    /** Batch name of a warehouse request ("Central Kitchen" / "Gudang Bar") => gudang; '' for any other batch. */
    public static function gudangDariBatch(mixed $batchName): string
    {
        return match (strtolower(trim(StockSupport::str($batchName ?? '')))) {
            'central kitchen' => 'ck',
            'gudang bar' => 'bar',
            default => '',
        };
    }

    /** Does this connection's ck_stock carry the `gudang` column? Read-only check, cached per connection. */
    public static function adaKolomGudang(): bool
    {
        $db = StockSupport::db();
        $key = $db->getName().'|'.$db->getDatabaseName();
        if (! array_key_exists($key, self::$kolomGudang)) {
            self::$kolomGudang[$key] = (int) $db->selectOne(
                'SELECT COUNT(*) AS c FROM information_schema.COLUMNS
                  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?',
                [StockSupport::table('ck_stock'), 'gudang'])->c > 0;
        }

        return self::$kolomGudang[$key];
    }

    /** Forget the cached column check (tests). */
    public static function lupakanKolomGudang(): void
    {
        self::$kolomGudang = [];
    }

    /** ' AND `gudang` = ?' for the warehouse; nothing when the column does not exist (every row is then CK). */
    private static function saringGudang(string $gudang, array &$par): string
    {
        if (! self::adaKolomGudang()) {
            return '';
        }
        $par[] = $gudang;

        return ' AND `gudang` = ?';
    }

    /** The error for Gudang Bar on a database that cannot hold it yet; null when fine. */
    public static function gudangTakSiap(string $gudang): ?array
    {
        return $gudang === 'bar' && ! self::adaKolomGudang()
            ? ['status' => 'error', 'message' => 'Gudang Bar belum aktif di database ini']
            : null;
    }

    /** The warehouse a stored row belongs to. */
    private static function gudangBaris(object $row): string
    {
        return self::gudang($row->gudang ?? 'ck');
    }

    /** pur_ck_produk(): name => {sumber, packIsi, packSatuan, kategori, satuan, diOutlet, satuanDasar, isi, satuanTampil}. */
    public function products(string $gudang = 'ck'): array
    {
        $gudang = self::gudang($gudang);
        $out = [];
        foreach (StockSupport::db()->select(StockSupport::q('SELECT `nama`,`data` FROM {products} ORDER BY `nama`')) as $r) {
            $d = json_decode((string) $r->data);
            if (! is_object($d)) {
                continue;
            }
            $sumber = isset($d->sumber) ? StockSupport::str($d->sumber) : '';
            if ($gudang === 'bar' ? $sumber !== 'bar' : ($sumber !== 'ck' && $sumber !== 'both')) {
                continue;
            }
            $out[$r->nama] = (object) [
                'sumber' => $sumber,
                'packIsi' => isset($d->packIsi) ? (float) $d->packIsi : 0,
                'packSatuan' => isset($d->packSatuan) ? StockSupport::str($d->packSatuan) : '',
                'kategori' => isset($d->kategori) ? StockSupport::str($d->kategori) : '',
                'satuan' => isset($d->satuan) && is_array($d->satuan) ? $d->satuan : [],
                // 'both' and 'bar' goods are bought from a vendor, so they always pass the outlet.
                'diOutlet' => ($sumber === 'both' || $sumber === 'bar') || ! empty($d->diOutlet),
                'satuanDasar' => isset($d->satuanDasar) ? StockSupport::str($d->satuanDasar) : '',
                'isi' => StockCatalog::isi($d->isi ?? null),
                'satuanTampil' => isset($d->satuanTampil) ? StockSupport::str($d->satuanTampil) : '',
            ];
        }

        return $out;
    }

    /**
     * Unit family table: unit (lowercase) => [family, factor in the family's
     * smallest unit]. Weight (Kg<->Gram) and volume (Liter<->ML) have fixed
     * ratios, so they convert without per-product data; anything else needs
     * the product's own Ukuran Satuan. Families must match: Kg and Liter both
     * have factor 1, so comparing factors alone would wrongly allow Kg->Liter.
     */
    private const FAMILY = [
        'kg' => ['berat', 1000], 'gram' => ['berat', 1], 'gr' => ['berat', 1], 'g' => ['berat', 1],
        'liter' => ['volume', 1000], 'l' => ['volume', 1000], 'ltr' => ['volume', 1000], 'ml' => ['volume', 1],
    ];

    /**
     * pur_ck_ke_dasar(), extended: a Pack becomes packIsi base units; a unit
     * the product measures (satuanDasar itself or an isi-sized unit) converts
     * through the master; Kg<->Gram and Liter<->ML convert both ways when both
     * sides sit in one family. Returns null when the unit cannot be converted —
     * callers refuse instead of writing a wrong stock number. Without a
     * satuanDasar there is nothing to convert against, so (as legacy did)
     * anything but Pack passes through untouched.
     */
    public static function keDasar(mixed $qty, mixed $unit, mixed $packIsi, mixed $packSatuan, mixed $satuanDasar = null, mixed $isi = null): ?float
    {
        $qty = (float) $qty;
        $u = StockSupport::lower(trim(StockSupport::str($unit)));
        if ($u === 'pack' && (float) $packIsi > 0) {
            return $qty * (float) $packIsi;
        }
        $dasar = StockSupport::lower(trim(StockSupport::str($satuanDasar ?? '')));
        if ($dasar === '') {
            return $qty;
        }
        if ($u === $dasar) {
            return $qty;
        }
        $ukuran = [];
        foreach ((array) (is_object($isi) ? (array) $isi : (is_array($isi) ? $isi : [])) as $k => $v) {
            $k = StockSupport::lower(trim((string) $k));
            if ($k !== '') {
                $ukuran[$k] = (float) $v;
            }
        }
        if (($ukuran[$u] ?? 0) > 0) {
            return $qty * $ukuran[$u];
        }
        $a = self::FAMILY[$u] ?? null;
        $b = self::FAMILY[$dasar] ?? null;
        if ($a && $b && $a[0] === $b[0]) {
            return $qty * $a[1] / $b[1];
        }

        return null;
    }

    /**
     * A ledger row written BEFORE its product got a satuanDasar: keDasar() then
     * had nothing to convert against and stored the typed quantity as is
     * (7 Botol stored as 7). Once the master says "satuan dasar ML, 1 Botol =
     * 946 ML", that 7 reads as 7 ML (Apple Juice Diamond, Nov 2026). Returns
     * the qty the row SHOULD hold in today's base unit, or null when the row
     * is already right / cannot be judged.
     *
     * A row counts as unconverted only when all hold: the product has a
     * satuanDasar; the row's unit (unit_input, else the pack-unit snapshot,
     * else today's packSatuan) is not Pack and not the base itself; qty equals
     * what was typed (qty_input, or qty for legacy rows without it); and
     * converting that typed amount today gives a different number. A row
     * written after the base was set already holds the converted qty, so it
     * fails the "qty equals typed" test and is left alone.
     */
    public static function qtyBelumDikonversi(float $qty, float $qtyInput, string $unitInput, string $packSatuanSnapshot, object $p): ?float
    {
        $dasar = StockSupport::lower(trim(StockSupport::str($p->satuanDasar ?? '')));
        if ($dasar === '') {
            return null;
        }
        $unit = trim($unitInput);
        if ($unit === '') {
            $unit = trim($packSatuanSnapshot);
        }
        if ($unit === '') {
            $unit = trim(StockSupport::str($p->packSatuan ?? ''));
        }
        $u = StockSupport::lower($unit);
        if ($u === '' || $u === 'pack' || $u === $dasar) {
            return null;
        }
        $diketik = $qtyInput > 0 ? $qtyInput : $qty;
        if (abs($qty - $diketik) > 1e-9) {
            return null;
        }
        $benar = self::keDasar($diketik, $unit, $p->packIsi ?? 0, $p->packSatuan ?? '', $p->satuanDasar ?? '', $p->isi ?? null);
        if ($benar === null || abs($benar - $qty) <= 1e-9) {
            return null;
        }

        return $benar;
    }

    /**
     * pur_ck_sinkron_order(): an order from a warehouse form (batch_name
     * 'Central Kitchen' or 'Gudang Bar') marked Datang writes one 'keluar' row
     * in that warehouse (ref = nomor_order, idempotent through UNIQUE(ref,
     * arah)); a cancelled arrival deletes it. Master and name map are per
     * warehouse: a "Gudang Bar" request is matched against the bar goods only.
     */
    public function syncOrders(array $rowIndexes): array
    {
        $rows = array_values(array_filter(array_map('intval', $rowIndexes), fn ($n) => $n > 0));
        if (! $rows) {
            return ['disinkron' => 0];
        }
        $adaKolom = self::adaKolomGudang();
        $produkG = ['ck' => $this->products('ck'), 'bar' => $adaKolom ? $this->products('bar') : []];
        if (! $produkG['ck'] && ! $produkG['bar']) {
            return ['disinkron' => 0];
        }
        $petaG = [];
        foreach ($produkG as $g => $daftar) {
            $petaG[$g] = [];
            foreach ($daftar as $nama => $p) {
                $petaG[$g][StockSupport::lower((string) $nama)] = $nama;
            }
        }

        $db = StockSupport::db();
        $ph = implode(',', array_fill(0, count($rows), '?'));
        $n = 0;
        foreach ($db->select('SELECT `nomor_order`,`row_index`,`item`,`qty`,`unit`,`tgl_datang`,
                                     `kedatangan`,`tim`,`pic`,`batch_name`,`batch_id`
                                FROM `'.StockSupport::table('orders')."` WHERE `row_index` IN ($ph)", $rows) as $o) {
            // Only the warehouse forms touch warehouse stock: the way it was
            // requested (batch_name) decides, never the kind of goods.
            $gudang = self::gudangDariBatch($o->batch_name ?? '');
            if ($gudang === '' || ! $produkG[$gudang]) {
                continue;
            }
            $produk = $produkG[$gudang];
            $petaLower = $petaG[$gudang];
            $namaMaster = isset($produk[$o->item]) ? $o->item : ($petaLower[StockSupport::lower((string) $o->item)] ?? '');
            if ($namaMaster === '') {
                continue;
            }
            $p = $produk[$namaMaster];
            $ref = (string) $o->nomor_order;
            if ($ref === '') {
                continue;
            }
            if ((string) $o->kedatangan !== 'Datang') {
                $n += $db->delete(StockSupport::q("DELETE FROM {ck_stock} WHERE `ref` = ? AND `arah` = 'keluar'"), [$ref]);

                continue;
            }
            $qtyInput = (float) $o->qty;
            $unit = (string) $o->unit;
            $qty = self::keDasar($qtyInput, $unit, $p->packIsi, $p->packSatuan, $p->satuanDasar ?? '', $p->isi ?? null);
            if ($qty === null) {
                continue; // an unconvertible order unit writes no stock rather than a wrong number
            }
            // batchId lets the Gudang Bar history group the pick-ups per batch.
            $rec = (object) ['catatan' => 'Pengajuan '.$ref, 'packIsi' => $p->packIsi, 'packSatuan' => $p->packSatuan,
                'batchId' => (string) ($o->batch_id ?? '')];
            $par = [
                StockSupport::uid('CKO'),
                (string) $o->tgl_datang ?: StockSupport::now('Y-m-d'),
                $namaMaster, $qty, $qtyInput, $unit, $ref,
                (string) $o->tim, (string) $o->pic, StockSupport::now(),
                StockSupport::enc($rec),
            ];
            if ($adaKolom) {
                $par[] = $gudang;
            }
            $db->statement(
                StockSupport::q('INSERT INTO {ck_stock}
                   ({id},`tanggal`,`item`,`arah`,`qty`,`qty_input`,`unit_input`,`sebab`,`ref`,`tim`,`pic`,`waktu`,`data`'.($adaKolom ? ',`gudang`' : '').")
                 VALUES (?,?,?,'keluar',?,?,?,'pengajuan',?,?,?,?,?".($adaKolom ? ',?' : '').')
                 ON DUPLICATE KEY UPDATE
                   `tanggal`=VALUES(`tanggal`), `item`=VALUES(`item`), `qty`=VALUES(`qty`),
                   `qty_input`=VALUES(`qty_input`), `unit_input`=VALUES(`unit_input`),
                   `tim`=VALUES(`tim`), `pic`=VALUES(`pic`), `data`=VALUES(`data`)'.($adaKolom ? ', `gudang`=VALUES(`gudang`)' : '')), $par);
            $n++;
        }

        return ['disinkron' => $n];
    }

    // ─────────────────────────────── ledger (ck.php) ──

    /**
     * pur_ck_saldo(): one row per CK product (0 when it has no movement yet), plus
     * movements of items no longer CK products, flagged `hilang`. Every row counts,
     * whatever its `status` (the pending step was dropped 31 July 2026).
     */
    public function balance(string $gudang = 'ck'): array
    {
        $gudang = self::gudang($gudang);
        if (self::gudangTakSiap($gudang)) {
            return [];
        }
        $produk = $this->products($gudang);
        $agg = [];
        $par = [];
        $where = self::saringGudang($gudang, $par);
        foreach (StockSupport::db()->select(StockSupport::q("SELECT `item`,
                 SUM(CASE WHEN `arah`='masuk'  THEN `qty` ELSE 0 END) AS masuk,
                 SUM(CASE WHEN `arah`='keluar' THEN `qty` ELSE 0 END) AS keluar,
                 MAX(`tanggal`) AS terakhir
            FROM {ck_stock} WHERE 1=1".$where.' GROUP BY `item`'), $par) as $r) {
            $agg[$r->item] = $r;
        }

        $out = [];
        foreach ($produk as $nama => $p) {
            $a = $agg[$nama] ?? null;
            $masuk = $a ? (float) $a->masuk : 0;
            $keluar = $a ? (float) $a->keluar : 0;
            $out[$nama] = [
                'item' => $nama,
                'sumber' => $p->sumber,
                'packIsi' => $p->packIsi,
                'packSatuan' => $p->packSatuan,
                'kategori' => $p->kategori,
                'satuanTampil' => $p->satuanTampil ?? '',
                'masuk' => $masuk,
                'keluar' => $keluar,
                'saldo' => $masuk - $keluar,
                'terakhir' => $a ? (string) $a->terakhir : '',
            ];
        }
        foreach ($agg as $nama => $a) {
            if (isset($out[$nama])) {
                continue;
            }
            $masuk = (float) $a->masuk;
            $keluar = (float) $a->keluar;
            if ($masuk == 0 && $keluar == 0) {
                continue;
            }
            $out[$nama] = [
                'item' => $nama, 'packIsi' => 0, 'packSatuan' => '', 'kategori' => '',
                'masuk' => $masuk, 'keluar' => $keluar, 'saldo' => $masuk - $keluar,
                'terakhir' => (string) $a->terakhir, 'hilang' => true,
            ];
        }
        ksort($out);

        return array_values($out);
    }

    /**
     * pur_ck_mutasi_ambil(): newest first, optional ?dari=&ke= on tanggal.
     * $gudang null = every warehouse (the single-record read by id).
     */
    public function movements(string $dari = '', string $ke = '', ?string $id = null, ?string $gudang = 'ck'): array
    {
        if ($gudang !== null && self::gudangTakSiap(self::gudang($gudang))) {
            return [];
        }
        $adaKolom = self::adaKolomGudang();
        $sql = StockSupport::q('SELECT {id} AS `id`,`tanggal`,`item`,`arah`,`qty`,`qty_input`,`unit_input`,
                       `sebab`,`status`,`ref`,`tim`,`pic`,`waktu`,`data`'.($adaKolom ? ',`gudang`' : '').'
                  FROM {ck_stock} WHERE 1=1');
        $par = [];
        if ($id !== null) {
            $sql .= StockSupport::q(' AND {id} = ?');
            $par[] = $id;
        }
        if ($gudang !== null) {
            $sql .= self::saringGudang(self::gudang($gudang), $par);
        }
        StockSupport::dateFilter($sql, $par, $dari, $ke);
        $out = [];
        foreach (StockSupport::db()->select($sql.' ORDER BY `tanggal` DESC, `waktu` DESC', $par) as $r) {
            $d = StockSupport::obj($r->data);
            $diubah = isset($d->diubah) && is_array($d->diubah) ? array_values($d->diubah) : [];
            $akhir = $diubah ? $diubah[count($diubah) - 1] : null;
            $out[] = [
                'id' => $r->id,
                'gudang' => self::gudangBaris($r),
                'tanggal' => $r->tanggal,
                'item' => $r->item,
                'arah' => $r->arah,
                'qty' => (float) $r->qty,
                'qtyInput' => (float) $r->qty_input,
                'unitInput' => $r->unit_input,
                'sebab' => $r->sebab,
                'status' => $r->status,
                'ref' => $r->ref === null ? '' : $r->ref,
                'tim' => $r->tim,
                'pic' => $r->pic,
                'waktu' => $r->waktu,
                'catatan' => isset($d->catatan) ? StockSupport::str($d->catatan) : '',
                // pack size AT THE TIME of the movement, not today's master
                'packIsi' => isset($d->packIsi) ? (float) $d->packIsi : 0,
                'packSatuan' => isset($d->packSatuan) ? StockSupport::str($d->packSatuan) : '',
                // delivery-edit audit: who last changed it, when, how many times
                'diubahOleh' => $akhir ? StockSupport::str($akhir->oleh ?? '') : '',
                'diubahAt' => $akhir ? StockSupport::str($akhir->at ?? '') : '',
                'nUbah' => count($diubah),
                // one Minta / Kirim submission = one batch (the Gudang Bar history)
                'batchId' => isset($d->batchId) ? StockSupport::str($d->batchId) : '',
            ];
        }

        return $out;
    }

    /**
     * pur_ck_simpan(): a manual movement (produksi, penyesuaian, rusak). `ref` is
     * never set here (it belongs to the order sync). Pack size comes from the
     * master, never from the browser.
     *
     * With a non-empty `id` this is an edit under the same rules as the v1
     * PATCH: order-sync rows (with a `ref`) are refused, and an unknown id is a
     * clean legacy error. (#113 owner decision: fix it — legacy's pur_ada_baris()
     * table list was missing ck_stock, so this path answered a 500.)
     */
    public function save(stdClass $b, bool $verified = false): array
    {
        $gudang = self::gudang($b->gudang ?? 'ck');
        if ($tak = self::gudangTakSiap($gudang)) {
            return $tak;
        }
        $id = trim(StockSupport::str($b->id ?? ''));
        $item = StockSupport::fit('ck_stock', 'item', trim(StockSupport::str($b->item ?? '')));
        $arah = strtolower(trim(StockSupport::str($b->arah ?? '')));
        $sebab = strtolower(trim(StockSupport::str($b->sebab ?? '')));

        if ($item === '') {
            return ['status' => 'error', 'message' => 'barang kosong'];
        }
        if ($arah !== 'masuk' && $arah !== 'keluar') {
            return ['status' => 'error', 'message' => 'arah harus masuk/keluar'];
        }
        $qtyInput = (float) ($b->qtyInput ?? 0);
        if ($qtyInput <= 0) {
            return ['status' => 'error', 'message' => 'jumlah harus lebih dari 0'];
        }
        $p = $this->products($gudang)[$item] ?? null;
        if (! $p) {
            return ['status' => 'error', 'message' => 'barang bukan barang '.self::namaGudang($gudang).': '.$item];
        }
        $unitInput = StockSupport::fit('ck_stock', 'unit_input', trim(StockSupport::str($b->unitInput ?? '')));
        if ($unitInput === '') {
            $unitInput = $p->packSatuan !== '' ? $p->packSatuan : 'Pcs';
        }
        $qty = self::keDasar($qtyInput, $unitInput, $p->packIsi, $p->packSatuan, $p->satuanDasar ?? '', $p->isi ?? null);
        if ($qty === null) {
            return ['status' => 'error', 'message' => 'satuan '.$unitInput.' tidak bisa dikonversi ke '.($p->satuanDasar !== '' ? $p->satuanDasar : 'satuan dasar').' untuk '.$item];
        }
        // 'terima' = goods received from a purchase. Gudang Bar produces nothing,
        // so its manual "in" is a receipt; legacy allows it in both warehouses.
        if (! in_array($sebab, ['produksi', 'terima', 'penyesuaian', 'rusak', 'pengajuan'], true)) {
            $sebab = $arah === 'masuk' ? 'produksi' : 'penyesuaian';
        }
        $rec = (object) ['catatan' => trim(StockSupport::str($b->catatan ?? '')), 'packIsi' => $p->packIsi, 'packSatuan' => $p->packSatuan];
        $tanggal = StockSupport::fit('ck_stock', 'tanggal', trim(StockSupport::str($b->tanggal ?? '')) ?: StockSupport::now('Y-m-d'));
        $waktu = StockSupport::now();
        $tim = StockSupport::fit('ck_stock', 'tim', trim(StockSupport::str($b->tim ?? '')));
        $pic = StockSupport::fit('ck_stock', 'pic', trim(StockSupport::str($b->pic ?? '')));
        $dataJson = StockSupport::enc($rec);
        $db = StockSupport::db();

        if ($id !== '') {
            if (! $verified && ! StockSupport::exists('ck_stock', $id)) {
                return ['status' => 'error', 'message' => 'mutasi tidak ditemukan'];
            }
            $lama = $db->selectOne(StockSupport::q('SELECT * FROM {ck_stock} WHERE {id}=?'), [$id]);
            // A row of the other warehouse is never edited from this one: one
            // click would silently move stock between CK and Gudang Bar.
            if ($lama && self::gudangBaris($lama) !== $gudang) {
                return ['status' => 'error', 'message' => 'mutasi ini milik '.self::namaGudang(self::gudangBaris($lama))];
            }
            if ((string) ($lama?->ref ?? '') !== '') {
                return ['status' => 'error', 'message' => 'mutasi dari pengajuan hanya berubah lewat check-in'];
            }
            $db->update(StockSupport::q('UPDATE {ck_stock} SET `tanggal`=?,`item`=?,`arah`=?,`qty`=?,`qty_input`=?,
                             `unit_input`=?,`sebab`=?,`tim`=?,`pic`=?,`data`=? WHERE {id}=?'),
                [$tanggal, $item, $arah, $qty, $qtyInput, $unitInput, $sebab, $tim, $pic, $dataJson, $id]);

            return ['status' => 'success', 'id' => $id];
        }

        $id = StockSupport::uid($gudang === 'bar' ? 'GB' : 'CK');
        $par = [$id, $tanggal, $item, $arah, $qty, $qtyInput, $unitInput, $sebab, $tim, $pic, $waktu, $dataJson];
        $adaKolom = self::adaKolomGudang();
        if ($adaKolom) {
            $par[] = $gudang;
        }
        $db->insert(StockSupport::q('INSERT INTO {ck_stock}
                       ({id},`tanggal`,`item`,`arah`,`qty`,`qty_input`,`unit_input`,
                        `sebab`,`ref`,`tim`,`pic`,`waktu`,`data`'.($adaKolom ? ',`gudang`' : '').')
                     VALUES (?,?,?,?,?,?,?,?,NULL,?,?,?,?'.($adaKolom ? ',?' : '').')'), $par);

        return ['status' => 'success', 'id' => $id];
    }

    /**
     * pur_ck_hapus(): order-sync rows (with a ref) only go away when the check-in
     * is undone. $gudang null = no warehouse guard (v1 deletes by id + version).
     */
    public function delete(mixed $id, ?string $gudang = null): array
    {
        $id = trim(StockSupport::str($id));
        if ($id === '') {
            return ['status' => 'error', 'message' => 'id kosong'];
        }
        $row = StockSupport::db()->selectOne(StockSupport::q('SELECT * FROM {ck_stock} WHERE {id}=?'), [$id]);
        if (! $row) {
            return ['status' => 'error', 'message' => 'mutasi tidak ditemukan'];
        }
        if ($gudang !== null && self::gudangBaris($row) !== self::gudang($gudang)) {
            return ['status' => 'error', 'message' => 'mutasi ini milik '.self::namaGudang(self::gudangBaris($row))];
        }
        if ((string) $row->ref !== '') {
            return ['status' => 'error', 'message' => 'mutasi dari pengajuan hanya hilang bila check-in dibatalkan'];
        }

        return ['status' => 'success', 'deleted' => StockSupport::db()->delete(StockSupport::q('DELETE FROM {ck_stock} WHERE {id}=?'), [$id])];
    }

    /**
     * Delete a history row from Ordering: an outlet delivery (no ref) or a warehouse pick-up (the
     * 'keluar' row a Central Kitchen / Gudang Bar request writes). A pick-up mirrors an order, so that
     * order goes with it (otherwise the next sync would write the row back). Owner request, Dec 2026:
     * CK pick-ups are fixed here too, not only Gudang Bar ones.
     */
    public function deleteDelivery(string $id): array
    {
        $db = StockSupport::db();
        $row = $db->selectOne(StockSupport::q('SELECT * FROM {ck_stock} WHERE {id} = ?'), [trim($id)]);
        if (! $row) {
            return ['status' => 'error', 'message' => 'baris tidak ditemukan'];
        }
        $ambil = (string) $row->sebab === 'pengajuan' && (string) $row->arah === 'keluar'
            && (string) ($row->ref ?? '') !== '';
        if ((string) $row->sebab !== 'kiriman' && ! $ambil) {
            return ['status' => 'error', 'message' => 'hanya kiriman outlet dan pengambilan gudang yang bisa dihapus di sini'];
        }
        if (! $ambil && (string) ($row->ref ?? '') !== '') {
            return ['status' => 'error', 'message' => 'mutasi dari pengajuan hanya hilang bila check-in dibatalkan'];
        }
        $db->delete(StockSupport::q('DELETE FROM {ck_stock} WHERE {id} = ?'), [trim($id)]);
        if ($ambil) {
            $db->delete('DELETE FROM `'.StockSupport::table('orders').'` WHERE `nomor_order` = ?', [(string) $row->ref]);
        }

        return ['status' => 'success'];
    }

    /**
     * pur_ck_kiriman_ubah() (new: the old office has no delivery edit — a wrong
     * delivery could only be offset by another movement): change an outlet
     * delivery's date, qty or unit. The stock is recomputed from the new
     * numbers with today's master, never edited in place.
     *
     * Guards: only a `kiriman` row, never an order-sync row (a `ref` belongs
     * to the check-in), and the item is fixed — a wrong item is corrected
     * through a penyesuaian, not by rewriting this row into another product.
     * The warehouse is fixed too: the row's own `gudang` picks the master,
     * and a body naming the other warehouse is refused.
     *
     * Audit: the previous values join `data.diubah` (last 20: who + when), and
     * movements() exposes diubahOleh/diubahAt/nUbah for the history line
     * ("diubah <nama>").
     *
     * Stale-master rule: an edit that types back the identical numbers is
     * still saved — when the product's units changed after the delivery, the
     * recomputed qty legitimately differs from the stored one, so "no change"
     * is never a refusal.
     */
    public function updateDelivery(string $id, stdClass $b, string $actor): array
    {
        $id = trim(StockSupport::str($id));
        if ($id === '') {
            return ['status' => 'error', 'message' => 'id kosong'];
        }
        $db = StockSupport::db();
        $row = $db->selectOne(StockSupport::q('SELECT * FROM {ck_stock} WHERE {id} = ?'), [$id]);
        if (! $row) {
            return ['status' => 'error', 'message' => 'kiriman tidak ditemukan'];
        }
        // Warehouse pick-ups (Gudang Bar, and since Dec 2026 Central Kitchen too) are editable;
        // their row mirrors an order, so the order is kept in step below.
        $ambil = (string) $row->sebab === 'pengajuan' && (string) $row->arah === 'keluar'
            && (string) ($row->ref ?? '') !== '';
        if ((string) $row->sebab !== 'kiriman' && ! $ambil) {
            return ['status' => 'error', 'message' => 'hanya kiriman outlet dan pengambilan gudang yang bisa diubah di sini'];
        }
        if (! $ambil && (string) ($row->ref ?? '') !== '') {
            return ['status' => 'error', 'message' => 'mutasi dari pengajuan hanya berubah lewat check-in'];
        }
        $itemBaru = trim(StockSupport::str($b->item ?? $row->item));
        if ($itemBaru !== '' && $itemBaru !== (string) $row->item) {
            return ['status' => 'error', 'message' => 'barang kiriman tidak bisa diganti — salah barang dicatat lewat penyesuaian'];
        }
        $gudang = self::gudangBaris($row);
        if (isset($b->gudang) && trim(StockSupport::str($b->gudang)) !== '' && self::gudang($b->gudang) !== $gudang) {
            return ['status' => 'error', 'message' => 'kiriman ini milik '.self::namaGudang($gudang)];
        }
        $item = (string) $row->item;
        $p = $this->products($gudang)[$item] ?? null;
        if (! $p) {
            return ['status' => 'error', 'message' => 'barang bukan barang '.self::namaGudang($gudang).': '.$item];
        }
        $qtyInput = (float) ($b->qtyInput ?? $row->qty_input);
        if ($qtyInput <= 0) {
            return ['status' => 'error', 'message' => 'jumlah harus lebih dari 0'];
        }
        $unitInput = StockSupport::fit('ck_stock', 'unit_input', trim(StockSupport::str($b->unitInput ?? $row->unit_input)));
        if ($unitInput === '') {
            $unitInput = $p->packSatuan !== '' ? $p->packSatuan : 'Pcs';
        }
        $qty = self::keDasar($qtyInput, $unitInput, $p->packIsi, $p->packSatuan, $p->satuanDasar ?? '', $p->isi ?? null);
        if ($qty === null) {
            return ['status' => 'error', 'message' => 'satuan '.$unitInput.' tidak bisa dikonversi ke '.($p->satuanDasar !== '' ? $p->satuanDasar : 'satuan dasar').' untuk '.$item];
        }
        $lama = StockSupport::obj($row->data);
        $catatanLama = isset($lama->catatan) ? StockSupport::str($lama->catatan) : '';
        $diubah = isset($lama->diubah) && is_array($lama->diubah) ? array_values($lama->diubah) : [];
        $diubah[] = (object) [
            'oleh' => $actor,
            'at' => StockSupport::now(),
            'tanggal' => (string) $row->tanggal,
            'qtyInput' => (float) $row->qty_input,
            'unitInput' => (string) $row->unit_input,
            'qty' => (float) $row->qty,
            'catatan' => $catatanLama,
        ];
        $diubah = array_slice($diubah, -20);
        $rec = (object) [
            'catatan' => trim(StockSupport::str($b->catatan ?? $catatanLama)),
            'packIsi' => $p->packIsi,
            'packSatuan' => $p->packSatuan,
            'diubah' => $diubah,
        ];
        if (isset($lama->batchId) && StockSupport::str($lama->batchId) !== '') {
            $rec->batchId = StockSupport::str($lama->batchId); // an edit stays in its delivery batch
        }
        $db->update(StockSupport::q('UPDATE {ck_stock} SET `tanggal`=?,`qty`=?,`qty_input`=?,
                         `unit_input`=?,`tim`=?,`pic`=?,`data`=? WHERE {id}=?'),
            [
                StockSupport::fit('ck_stock', 'tanggal', trim(StockSupport::str($b->tanggal ?? $row->tanggal)) ?: (string) $row->tanggal),
                $qty, $qtyInput, $unitInput,
                StockSupport::fit('ck_stock', 'tim', trim(StockSupport::str($b->tim ?? $row->tim))),
                // A pick-up keeps the person who took the goods; the edit trail names the editor.
                StockSupport::fit('ck_stock', 'pic', $ambil ? (string) $row->pic : $actor),
                StockSupport::enc($rec), $id,
            ]);
        if ($ambil) {
            $tglBaru = trim(StockSupport::str($b->tanggal ?? $row->tanggal)) ?: (string) $row->tanggal;
            $db->update('UPDATE `'.StockSupport::table('orders').'` SET `qty` = ?, `unit` = ?, `tgl_datang` = ? WHERE `nomor_order` = ?',
                [$qtyInput, $unitInput, $tglBaru, (string) $row->ref]);
        }

        return ['status' => 'success', 'id' => $id];
    }

    /**
     * pur_ck_kiriman_simpan(): an outlet sends goods back to CK; the balance rises at
     * once (one step since 31 July 2026). Only for goods kept at the outlet (diOutlet).
     * `gudang` picks the warehouse; `batchId` (one "Catat Kiriman" = one batch,
     * made by the browser) groups the delivery history.
     */
    public function send(stdClass $b): array
    {
        $gudang = self::gudang($b->gudang ?? 'ck');
        if ($tak = self::gudangTakSiap($gudang)) {
            return $tak;
        }
        $item = trim(StockSupport::str($b->item ?? ''));
        if ($item === '') {
            return ['status' => 'error', 'message' => 'barang kosong'];
        }
        $qtyInput = (float) ($b->qtyInput ?? 0);
        if ($qtyInput <= 0) {
            return ['status' => 'error', 'message' => 'jumlah harus lebih dari 0'];
        }
        $p = $this->products($gudang)[$item] ?? null;
        if (! $p) {
            return ['status' => 'error', 'message' => 'barang bukan barang '.self::namaGudang($gudang).': '.$item];
        }
        if (! $p->diOutlet) {
            return ['status' => 'error', 'message' => 'barang ini tidak disimpan di outlet, jadi tidak bisa dikirim ke '.($gudang === 'bar' ? 'Gudang Bar' : 'CK')];
        }
        $unitInput = StockSupport::fit('ck_stock', 'unit_input', trim(StockSupport::str($b->unitInput ?? '')));
        if ($unitInput === '') {
            $unitInput = $p->packSatuan !== '' ? $p->packSatuan : 'Pcs';
        }
        $qty = self::keDasar($qtyInput, $unitInput, $p->packIsi, $p->packSatuan, $p->satuanDasar ?? '', $p->isi ?? null);
        if ($qty === null) {
            return ['status' => 'error', 'message' => 'satuan '.$unitInput.' tidak bisa dikonversi ke '.($p->satuanDasar !== '' ? $p->satuanDasar : 'satuan dasar').' untuk '.$item];
        }
        $rec = (object) ['catatan' => trim(StockSupport::str($b->catatan ?? '')), 'packIsi' => $p->packIsi, 'packSatuan' => $p->packSatuan];
        $bid = (string) preg_replace('/[^A-Za-z0-9_-]/', '', StockSupport::str($b->batchId ?? ''));
        if ($bid !== '') {
            $rec->batchId = substr($bid, 0, 40);
        }

        $id = StockSupport::uid($gudang === 'bar' ? 'GBK' : 'CKK');
        $adaKolom = self::adaKolomGudang();
        StockSupport::db()->insert(StockSupport::q('INSERT INTO {ck_stock}
                       ({id},`tanggal`,`item`,`arah`,`qty`,`qty_input`,`unit_input`,
                        `sebab`,`status`,`ref`,`tim`,`pic`,`waktu`,`data`'.($adaKolom ? ',`gudang`' : '').")
                     VALUES (?,?,?,'masuk',?,?,?,'kiriman','',NULL,?,?,?,?".($adaKolom ? ',?' : '').')'), [
            $id,
            StockSupport::fit('ck_stock', 'tanggal', trim(StockSupport::str($b->tanggal ?? '')) ?: StockSupport::now('Y-m-d')),
            $item, $qty, $qtyInput, $unitInput,
            StockSupport::fit('ck_stock', 'tim', trim(StockSupport::str($b->tim ?? ''))),
            StockSupport::fit('ck_stock', 'pic', trim(StockSupport::str($b->pic ?? ''))),
            StockSupport::now(),
            StockSupport::enc($rec),
            ...($adaKolom ? [$gudang] : []),
        ]);

        return ['status' => 'success', 'id' => $id];
    }
}
