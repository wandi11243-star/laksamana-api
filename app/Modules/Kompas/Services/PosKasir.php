<?php

namespace App\Modules\Kompas\Services;

use App\Support\Modules;
use Illuminate\Database\ConnectionInterface;

/**
 * POS Laksamana Muda — shared order storage across cashier devices.
 *
 * Port of kompas-mysql/lib_pos.php (27 Okt 2026): until then POS kept orders
 * in each browser's localStorage, so an order entered on one cashier computer
 * was invisible on another. Two tables of its own (pos_order + pos_setting);
 * nothing else in the kompas database is touched, so moving servers means
 * moving just these two tables (posEkspor on the old server, posImpor on the
 * new one). NO DELETE: a cancelled order stays stored with status 'batal'.
 *
 * Guards kept from legacy:
 *  - pos_simpan refuses a write whose client-held version (base) differs from
 *    the stored updated_at, and returns the server row (`konflik`): otherwise
 *    a computer that was offline would flip a paid order back to "open".
 *  - pos_setting_simpan only keeps known keys (users, menu, menuBaru, sc,
 *    pb1) and always keeps at least one active admin; printer settings stay
 *    on each cashier computer and are never sent.
 *  - pos_impor only ADDS: an id already present is skipped, the setting is
 *    installed only when the target has none.
 */
class PosKasir
{
    public const ORDER_MAX = 20000;

    public const IMPOR_MAX = 2000;

    public function db(): ConnectionInterface
    {
        return Modules::db('kompas');
    }

    private static function tOrder(): string
    {
        return KompasState::t('pos_order');
    }

    private static function tSetting(): string
    {
        return KompasState::t('pos_setting');
    }

    private static function idCol(): string
    {
        return KompasState::idCol();
    }

    public function pastikan(): void
    {
        $db = $this->db();
        $o = self::tOrder();
        $s = self::tSetting();
        $id = self::idCol();
        $db->statement('CREATE TABLE IF NOT EXISTS `'.$o.'` ('
            .'`'.$id.'` VARCHAR(40) NOT NULL PRIMARY KEY, '
            .'`tgl` DATE NULL, `status` VARCHAR(12) NOT NULL DEFAULT \'\', '
            .'`data` LONGTEXT NOT NULL, `updated_at` BIGINT NOT NULL DEFAULT 0, '
            .'`oleh` VARCHAR(120) NOT NULL DEFAULT \'\', '
            .'KEY `idx_pos_tgl` (`tgl`), KEY `idx_pos_status` (`status`), KEY `idx_pos_upd` (`updated_at`)) '
            .'ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci');
        $db->statement('CREATE TABLE IF NOT EXISTS `'.$s.'` ('
            .'`id` TINYINT UNSIGNED NOT NULL PRIMARY KEY, `data` LONGTEXT NOT NULL, '
            .'`updated_at` BIGINT NOT NULL DEFAULT 0, `oleh` VARCHAR(120) NOT NULL DEFAULT \'\') '
            .'ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci');
    }

    public static function tglSah(mixed $t): ?string
    {
        $t = (string) $t;
        if (! preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $t, $m)) {
            return null;
        }

        return checkdate((int) $m[2], (int) $m[3], (int) $m[1]) ? $t : null;
    }

    /**
     * Orders since `dari` (calendar year start when invalid) PLUS every still
     * open order of any date, plus the shared setting. `ver` is the newest
     * updated_at, so a client polling every 15s can skip re-rendering when
     * nothing changed.
     */
    public function list(string $dari): array
    {
        $this->pastikan();
        $db = $this->db();
        $d = self::tglSah($dari) ?? date('Y').'-01-01';
        $o = self::tOrder();
        $rows = $db->select('SELECT `data`, `updated_at` FROM `'.$o.'` '
            .'WHERE `tgl` >= ? OR `status` = \'open\' ORDER BY `updated_at` DESC LIMIT '.self::ORDER_MAX, [$d]);
        $orders = [];
        $ver = 0;
        foreach ($rows as $r) {
            $order = json_decode($r->data, true);
            if (! is_array($order)) {
                continue;
            }
            $order['updatedAt'] = (int) $r->updated_at;
            $orders[] = $order;
            if ((int) $r->updated_at > $ver) {
                $ver = (int) $r->updated_at;
            }
        }
        $set = null;
        $row = $db->selectOne('SELECT `data`, `updated_at` FROM `'.self::tSetting().'` WHERE `id` = 1');
        if ($row) {
            $s = json_decode($row->data, true);
            if (is_array($s)) {
                $s['ts'] = (int) $row->updated_at;
                $set = $s;
            }
        }

        return ['orders' => $orders, 'setting' => $set, 'ver' => $ver];
    }

    /** Save ONE order. Returns ['ok'=>..] + `konflik` + `server` on a stale base. */
    public function simpan(mixed $order, int $base, string $nama): array
    {
        if (! is_array($order)) {
            return ['ok' => false, 'error' => 'Data order tidak terbaca.'];
        }
        $id = isset($order['id']) ? trim((string) $order['id']) : '';
        if ($id === '' || strlen($id) > 40 || ! preg_match('/^[A-Za-z0-9_.-]+$/', $id)) {
            return ['ok' => false, 'error' => 'Id order tidak sah.'];
        }
        $status = isset($order['status']) ? (string) $order['status'] : '';
        if (! in_array($status, ['open', 'paid', 'batal'], true)) {
            return ['ok' => false, 'error' => 'Status order tidak sah: '.$status];
        }
        if (! isset($order['items']) || ! is_array($order['items'])) {
            return ['ok' => false, 'error' => 'Daftar item tidak terbaca.'];
        }
        $ua = isset($order['updatedAt']) ? (int) $order['updatedAt'] : 0;
        if ($ua <= 0) {
            $ua = (int) round(microtime(true) * 1000);
        }
        $tgl = self::tglSah($order['tgl'] ?? '');

        $this->pastikan();
        $db = $this->db();
        $o = self::tOrder();
        $idCol = self::idCol();
        $db->beginTransaction();
        try {
            $lama = $db->selectOne('SELECT `status`, `data`, `updated_at` FROM `'.$o.'` WHERE `'.$idCol.'` = ? FOR UPDATE', [$id]);
            // The CLIENT-HELD version (base) is compared, not the send stamp:
            // a cashier that opened an order and saves it AFTER another device
            // paid it has the newer stamp, and "newest wins" would flip a paid
            // order back to open.
            if ($lama && (int) $lama->updated_at !== $base) {
                $db->commit();
                $srv = json_decode($lama->data, true);
                if (is_array($srv)) {
                    $srv['updatedAt'] = (int) $lama->updated_at;
                }

                return ['ok' => false, 'konflik' => true, 'server' => $srv,
                    'error' => 'Order ini sudah diubah di perangkat lain.'];
            }
            // A paid order stays paid and a void never changes through this door.
            // Answered as a conflict WITH the stored row: both clients adopt
            // it and drop the order from their upload queue — a bare refusal
            // would be retried forever and hold every later order behind it.
            if ($lama && ($lama->status === 'void' || ($lama->status === 'paid' && $status !== 'paid'))) {
                $db->commit();
                $srv = json_decode($lama->data, true);
                if (is_array($srv)) {
                    $srv['updatedAt'] = (int) $lama->updated_at;
                }

                return ['ok' => false, 'konflik' => true, 'server' => $srv,
                    'error' => 'Order lunas atau void tidak dapat diubah melalui penyimpanan biasa.'];
            }
            unset($order['voidAt'], $order['voidOleh'], $order['voidOlehId'], $order['voidSetuju'], $order['voidAlasan']);
            $ua = max($ua, $lama ? (int) $lama->updated_at + 1 : 1);
            unset($order['_naik'], $order['_base']);
            $order['updatedAt'] = $ua;
            $json = json_encode($order, JSON_UNESCAPED_UNICODE);
            $db->statement('INSERT INTO `'.$o.'` (`'.$idCol.'`,`tgl`,`status`,`data`,`updated_at`,`oleh`) '
                .'VALUES (?,?,?,?,?,?) ON DUPLICATE KEY UPDATE `tgl`=VALUES(`tgl`), `status`=VALUES(`status`), '
                .'`data`=VALUES(`data`), `updated_at`=VALUES(`updated_at`), `oleh`=VALUES(`oleh`)',
                [$id, $tgl, $status, $json, $ua, self::potong($nama)]);
            $db->commit();
        } catch (\Throwable $e) {
            if ($db->transactionLevel() > 0) {
                $db->rollBack();
            }
            throw $e;
        }

        return ['ok' => true, 'id' => $id, 'updatedAt' => $ua];
    }

    /** Void a persisted paid order while retaining its original data. */
    public function voidOrder(string $id, int $base, mixed $reason, string $actor, string $actorId): array
    {
        if (! is_string($reason) || mb_strlen(trim($reason)) < 3 || mb_strlen(trim($reason)) > 160) {
            return ['ok' => false, 'error' => 'Alasan void wajib diisi (3–160 karakter).'];
        }
        $db = $this->db();
        $table = self::tOrder();
        $idCol = self::idCol();

        return $db->transaction(function () use ($db, $table, $idCol, $id, $base, $reason, $actor, $actorId) {
            $row = $db->selectOne('SELECT `status`, `data`, `updated_at` FROM `'.$table.'` WHERE `'.$idCol.'` = ? FOR UPDATE', [$id]);
            if (! $row) {
                return ['ok' => false, 'missing' => true, 'error' => 'Order tidak ditemukan.'];
            }
            $order = json_decode($row->data, true);
            if ((int) $row->updated_at !== $base) {
                if (is_array($order)) {
                    $order['updatedAt'] = (int) $row->updated_at;
                }

                return ['ok' => false, 'konflik' => true, 'server' => $order, 'error' => 'Order ini sudah diubah di perangkat lain.'];
            }
            if ($row->status !== 'paid' || ! is_array($order)) {
                return ['ok' => false, 'error' => 'Hanya order lunas yang dapat di-void.'];
            }
            $now = max((int) round(microtime(true) * 1000), (int) $row->updated_at + 1);
            $order['status'] = 'void';
            $order['voidAt'] = $now;
            $order['voidOleh'] = $actor;
            $order['voidOlehId'] = $actorId;
            $order['voidSetuju'] = $actor;
            $order['voidAlasan'] = trim($reason);
            $order['updatedAt'] = $now;
            $db->update('UPDATE `'.$table.'` SET `status`=?, `data`=?, `updated_at`=?, `oleh`=? WHERE `'.$idCol.'`=?',
                ['void', json_encode($order, JSON_UNESCAPED_UNICODE), $now, self::potong($actor), $id]);

            return ['ok' => true, 'order' => $order];
        });
    }

    /** Shared setting (users & PIN, menu, SC/PB1 percent). Printer settings are never stored. */
    public function settingSimpan(mixed $data, string $nama): array
    {
        if (! is_array($data)) {
            return ['ok' => false, 'error' => 'Setelan tidak terbaca.'];
        }
        $users = (isset($data['users']) && is_array($data['users'])) ? array_values($data['users']) : [];
        $adaAdmin = false;
        foreach ($users as $u) {
            if (is_array($u) && ($u['role'] ?? '') === 'admin' && ($u['aktif'] ?? true) !== false) {
                $adaAdmin = true;
            }
        }
        if (! $adaAdmin) {
            return ['ok' => false, 'error' => 'Harus tetap ada minimal satu Admin aktif.'];
        }
        $sc = isset($data['sc']) ? (float) $data['sc'] : 5;
        $pb = isset($data['pb1']) ? (float) $data['pb1'] : 10;
        if ($sc < 0 || $sc > 50 || $pb < 0 || $pb > 50) {
            return ['ok' => false, 'error' => 'Persen SC/PB1 harus 0–50.'];
        }
        $simpan = [
            'users' => $users,
            'menu' => (isset($data['menu']) && is_array($data['menu'])) ? $data['menu'] : new \stdClass,
            'menuBaru' => (isset($data['menuBaru']) && is_array($data['menuBaru'])) ? array_values($data['menuBaru']) : [],
            'sc' => $sc,
            'pb1' => $pb,
        ];
        $ts = (int) round(microtime(true) * 1000);
        $this->pastikan();
        $this->db()->statement('INSERT INTO `'.self::tSetting().'` (`id`,`data`,`updated_at`,`oleh`) VALUES (1,?,?,?) '
            .'ON DUPLICATE KEY UPDATE `data`=VALUES(`data`), `updated_at`=VALUES(`updated_at`), `oleh`=VALUES(`oleh`)',
            [json_encode($simpan, JSON_UNESCAPED_UNICODE), $ts, self::potong($nama)]);

        return ['ok' => true, 'ts' => $ts];
    }

    /** Whole POS state as a backup file: every order + the shared setting. */
    public function ekspor(): array
    {
        $this->pastikan();
        $db = $this->db();
        $orders = [];
        foreach ($db->select('SELECT `data`, `updated_at` FROM `'.self::tOrder().'` ORDER BY `updated_at`') as $r) {
            $o = json_decode($r->data, true);
            if (! is_array($o)) {
                continue;
            }
            $o['updatedAt'] = (int) $r->updated_at;
            $orders[] = $o;
        }
        $set = null;
        $row = $db->selectOne('SELECT `data`, `updated_at` FROM `'.self::tSetting().'` WHERE `id` = 1');
        if ($row) {
            $s = json_decode($row->data, true);
            if (is_array($s)) {
                $s['ts'] = (int) $row->updated_at;
                $set = $s;
            }
        }

        return ['format' => 'lm-pos-cadangan', 'versi' => 1, 'dibuat' => date('c'), 'orders' => $orders, 'setting' => $set];
    }

    /**
     * Restore a backup. ADD-ONLY: an id already present is skipped, the
     * setting is installed only when the target has none — a re-uploaded old
     * backup must never flip a paid order back to "open".
     */
    public function impor(mixed $orders, mixed $setting, string $nama): array
    {
        if (! is_array($orders)) {
            $orders = [];
        }
        if (count($orders) > self::IMPOR_MAX) {
            return ['ok' => false, 'error' => 'Kirim paling banyak '.self::IMPOR_MAX.' order per permintaan.'];
        }
        $this->pastikan();
        $db = $this->db();
        $o = self::tOrder();
        $idCol = self::idCol();
        $baru = 0;
        $ada = 0;
        $tolak = 0;
        $db->beginTransaction();
        try {
            foreach ($orders as $order) {
                if (! is_array($order)) {
                    $tolak++;

                    continue;
                }
                $id = isset($order['id']) ? trim((string) $order['id']) : '';
                $status = isset($order['status']) ? (string) $order['status'] : '';
                if ($id === '' || strlen($id) > 40 || ! preg_match('/^[A-Za-z0-9_.-]+$/', $id)
                    || ! in_array($status, ['open', 'paid', 'batal', 'void'], true)
                    || ! isset($order['items']) || ! is_array($order['items'])) {
                    $tolak++;

                    continue;
                }
                if ($db->selectOne('SELECT 1 AS `ada` FROM `'.$o.'` WHERE `'.$idCol.'` = ?', [$id])) {
                    $ada++;

                    continue;
                }
                unset($order['_naik'], $order['_base']);
                $ua = isset($order['updatedAt']) ? (int) $order['updatedAt'] : 0;
                if ($ua <= 0) {
                    $ua = (int) round(microtime(true) * 1000);
                }
                $order['updatedAt'] = $ua;
                $db->statement('INSERT INTO `'.$o.'` (`'.$idCol.'`,`tgl`,`status`,`data`,`updated_at`,`oleh`) VALUES (?,?,?,?,?,?)',
                    [$id, self::tglSah($order['tgl'] ?? ''), $status,
                        json_encode($order, JSON_UNESCAPED_UNICODE), $ua, self::potong($nama)]);
                $baru++;
            }
            $db->commit();
        } catch (\Throwable $e) {
            if ($db->transactionLevel() > 0) {
                $db->rollBack();
            }
            throw $e;
        }
        $setDipasang = false;
        if (is_array($setting)) {
            if (! $db->selectOne('SELECT 1 AS `ada` FROM `'.self::tSetting().'` WHERE `id` = 1')) {
                $r = $this->settingSimpan($setting, $nama);
                if (empty($r['ok'])) {
                    return ['ok' => false, 'error' => 'Order masuk ('.$baru.'), tapi setelan ditolak: '.$r['error'],
                        'baru' => $baru, 'ada' => $ada, 'tolak' => $tolak];
                }
                $setDipasang = true;
            }
        }

        return ['ok' => true, 'baru' => $baru, 'ada' => $ada, 'tolak' => $tolak, 'setting' => $setDipasang];
    }

    private static function potong(string $s): string
    {
        return substr($s, 0, 120);
    }
}
