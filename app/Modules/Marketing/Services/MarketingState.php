<?php

namespace App\Modules\Marketing\Services;

use App\Support\Modules;
use App\Support\NamedLock;
use App\Support\RowSync;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Str;
use RuntimeException;
use stdClass;

/**
 * The whole marketing state S — port of baca_state() and save_all().
 *
 * saveAll keeps every guard documented in laksamana-office CLAUDE.md
 * ("Data Marketing hilang sendiri", babak 1–7):
 *  - per-row conflict via baseUpdatedAt, but identical content (sidik) is NOT a conflict
 *  - client-clock stamps, bumped to server+1 only when needed, reported in `versi`
 *  - deletes bounded by `_sejak`; `_sejak` missing/0 deletes nothing; empty list never deletes
 *  - designreqs & vip merged per row inside settings, BEFORE the generic `extra:` branch
 *  - activities append-only (insert only unknown ids), trimmed to 5000
 *  - one GET_LOCK('<db>:mkt_save') + one transaction; receipt GC after commit (~1 in 20)
 */
class MarketingState
{
    public function __construct(private readonly MarketingFiles $files) {}

    private function db(): ConnectionInterface
    {
        return Modules::db('marketing');
    }

    /** Exactly the object S the app uses. */
    public function read(): array
    {
        $db = $this->db();
        $defs = MarketingSchema::defs();
        $out = [];
        foreach ($defs as $name => $c) {
            $order = ! empty($c['created']) ? MarketingSchema::createdOrder() : MarketingSchema::idOrder();
            $rows = [];
            foreach ($db->select("SELECT data FROM `{$c['table']}` ORDER BY $order") as $row) {
                $r = json_decode((string) $row->data, true);
                if (is_array($r)) {
                    $rows[] = $r;
                }
            }
            $out[$name] = $rows;
        }

        // vip/designreqs live in settings on legacy, in child tables on core (same list order).
        foreach (MarketingSchema::settingsCollections() as $name) {
            if (MarketingSchema::onCore()) {
                $rows = [];
                $t = MarketingSchema::table($name);
                foreach ($db->select("SELECT data FROM `$t` ORDER BY urutan") as $row) {
                    $r = json_decode((string) $row->data, true);
                    if (is_array($r)) {
                        $rows[] = $r;
                    }
                }
                $out[$name] = $rows;
            }
        }

        $act = [];
        $actTable = MarketingSchema::table('activities');
        $actId = MarketingSchema::idCol();
        foreach ($db->select("SELECT data FROM `$actTable` ORDER BY at_time DESC, `$actId` DESC LIMIT 1000") as $row) {
            $r = json_decode((string) $row->data, true);
            if (is_array($r)) {
                $act[] = $r;
            }
        }
        $out['activities'] = $act;

        $setTable = MarketingSchema::table('settings');
        foreach ($db->select("SELECT k, v FROM `$setTable`") as $row) {
            $v = json_decode((string) $row->v, true);
            if (str_starts_with((string) $row->k, 'extra:')) {
                $k = substr((string) $row->k, 6);
                // On core these two keys never sit in pengaturan; the tables above own them.
                if (MarketingSchema::onCore() && in_array($k, MarketingSchema::settingsCollections(), true)) {
                    continue;
                }
                $out[$k] = $v;
            } else {
                $out[(string) $row->k] = $v;
            }
        }
        if (! isset($out['settings']) || ! is_array($out['settings'])) {
            $out['settings'] = new stdClass;
        }
        if (! isset($out['baseline'])) {
            $out['baseline'] = 0;
        }

        $max = 0;
        foreach ($defs as $c) {
            try {
                $max = max($max, (int) ($db->selectOne("SELECT COALESCE(MAX(updated_at),0) m FROM `{$c['table']}`")->m ?? 0));
            } catch (\Throwable) {
            }
        }
        if (MarketingSchema::onCore()) {
            foreach (MarketingSchema::settingsCollections() as $name) {
                try {
                    $t = MarketingSchema::table($name);
                    $max = max($max, (int) ($db->selectOne("SELECT COALESCE(MAX(updated_at),0) m FROM `$t`")->m ?? 0));
                } catch (\Throwable) {
                }
            }
        } else {
            foreach (MarketingSchema::settingsCollections() as $name) {
                $max = max($max, RowSync::versiBaris(isset($out[$name]) && is_array($out[$name]) ? $out[$name] : []));
            }
        }
        $out['_versi'] = $max;

        return $out;
    }

    /** Current stored version of the whole state (the `_versi` a client would receive). */
    public function version(): int
    {
        return (int) $this->read()['_versi'];
    }

    // ------------------------------------------------- narrow reads (Radar)

    /** Decode one `data` column value to a row array, or null. */
    private static function baris(mixed $data): ?array
    {
        $r = json_decode((string) $data, true);

        return is_array($r) ? $r : null;
    }

    /**
     * Decoded rows of a collection table with `tanggal` in [from, to], in the
     * same order read() uses. Works on legacy and core (both index `tanggal`).
     *
     * @return list<array<string,mixed>>
     */
    private function koleksiRentang(string $name, string $from, string $to, string $order): array
    {
        $table = MarketingSchema::table($name);
        $rows = [];
        foreach ($this->db()->select(
            "SELECT `data` FROM `$table` WHERE `tanggal` >= ? AND `tanggal` <= ? ORDER BY $order",
            [$from, $to]) as $row) {
            if (($r = self::baris($row->data)) !== null) {
                $rows[] = $r;
            }
        }

        return $rows;
    }

    /** Events with tanggal in [from, to] (the board's agenda input). @return list<array<string,mixed>> */
    public function eventsForRange(string $from, string $to): array
    {
        $c = MarketingSchema::defs()['events'];
        $order = ! empty($c['created']) ? MarketingSchema::createdOrder() : MarketingSchema::idOrder();

        return $this->koleksiRentang('events', $from, $to, $order);
    }

    /** VIP rows with tanggal in [from, to] (legacy: the settings blob, filtered in PHP). @return list<array<string,mixed>> */
    public function vipForRange(string $from, string $to): array
    {
        if (! MarketingSchema::onCore()) {
            $out = [];
            foreach ($this->settingRows('vip') as $r) {
                $t = (string) ($r['tanggal'] ?? '');
                if ($t >= $from && $t <= $to) {
                    $out[] = $r;
                }
            }

            return $out;
        }

        return $this->koleksiRentang('vip', $from, $to, 'urutan');
    }

    /** Events that can still happen, for the Radar file gate (status-filtered in SQL). @return list<array<string,mixed>> */
    public function eventsWithStatus(array $statuses): array
    {
        if ($statuses === []) {
            return [];
        }
        $c = MarketingSchema::defs()['events'];
        $order = ! empty($c['created']) ? MarketingSchema::createdOrder() : MarketingSchema::idOrder();
        $table = $c['table'];
        $tanya = implode(',', array_fill(0, count($statuses), '?'));
        $rows = [];
        foreach ($this->db()->select(
            "SELECT `data` FROM `$table` WHERE `status` IN ($tanya) ORDER BY $order", $statuses) as $row) {
            if (($r = self::baris($row->data)) !== null) {
                $rows[] = $r;
            }
        }

        return $rows;
    }

    /** COUNT of events (the board's `n`, which must stay whole-table). */
    public function countEvents(): int
    {
        $table = MarketingSchema::defs()['events']['table'];

        return (int) ($this->db()->selectOne("SELECT COUNT(*) AS c FROM `$table`")?->c ?? 0);
    }

    /** One settings value without reading the whole settings table. */
    public function setting(string $k): mixed
    {
        $table = MarketingSchema::table('settings');
        foreach (['extra:'.$k, $k] as $key) {
            $row = $this->db()->selectOne("SELECT `v` FROM `$table` WHERE `k` = ? LIMIT 1", [$key]);
            if ($row) {
                return json_decode((string) $row->v, true);
            }
        }

        return null;
    }

    /** Decoded rows of a settings-held collection (legacy `extra:<name>` blob). @return list<array<string,mixed>> */
    private function settingRows(string $name): array
    {
        $v = $this->setting($name);
        if (! is_array($v)) {
            return [];
        }

        return array_values(array_filter($v, 'is_array'));
    }

    /** One collection row by legacy id, decoded, or null. */
    public function rowById(string $name, string $id): ?array
    {
        if ($id === '') {
            return null;
        }
        // designreqs / vip have a table of their own only on core.
        $known = isset(MarketingSchema::defs()[$name])
            || (MarketingSchema::onCore() && in_array($name, MarketingSchema::settingsCollections(), true));
        if (! $known) {
            return null;
        }
        $table = MarketingSchema::table($name);
        $idCol = MarketingSchema::idCol();
        $row = $this->db()->selectOne("SELECT `data` FROM `$table` WHERE `$idCol` = ? LIMIT 1", [$id]);
        if (! $row) {
            return null;
        }

        return self::baris($row->data);
    }

    /** One VIP row by id (legacy: the settings blob). */
    public function vipById(string $id): ?array
    {
        if ($id === '') {
            return null;
        }
        if (! MarketingSchema::onCore()) {
            foreach ($this->settingRows('vip') as $r) {
                if ((string) ($r['id'] ?? '') === $id) {
                    return $r;
                }
            }

            return null;
        }

        return $this->rowById('vip', $id);
    }

    /** VIP rows whose stored data mentions a file key, for the Radar file gate. @return list<array<string,mixed>> */
    public function vipMentioning(string $key): array
    {
        if ($key === '') {
            return [];
        }
        if (! MarketingSchema::onCore()) {
            return array_values(array_filter($this->settingRows('vip'), 'is_array'));
        }
        $table = MarketingSchema::table('vip');
        $rows = [];
        foreach ($this->db()->select("SELECT `data` FROM `$table` WHERE LOCATE(?, `data`) > 0", [$key]) as $row) {
            if (($r = self::baris($row->data)) !== null) {
                $rows[] = $r;
            }
        }

        return $rows;
    }

    public function saveAll(mixed $state, ?array $dikenal = null): array
    {
        return NamedLock::run('marketing', 'mkt_save', fn () => $this->saveAllLocked($state, $dikenal));
    }

    /** The ids the client has seen for one collection, or null (old client: _sejak rule). */
    private static function known(?array $dikenal, string $name): ?array
    {
        return isset($dikenal[$name]) && is_array($dikenal[$name]) ? $dikenal[$name] : null;
    }

    /** saveAll body; caller must hold the mkt_save lock. */
    public function saveAllLocked(mixed $state, ?array $dikenal = null): array
    {
        if (! is_array($state)) {
            throw new RuntimeException('Payload data kosong/invalid');
        }
        $db = $this->db();
        $hitung = [];
        $bentrok = [];
        $versi = [];

        $db->transaction(function () use ($db, $state, $dikenal, &$hitung, &$bentrok, &$versi) {
            $sejak = isset($state['_sejak']) ? RowSync::ms($state['_sejak']) : 0;
            $known = ['activities', '_rev', '_sejak', '_versi', '_fitur'];
            $defs = MarketingSchema::defs();
            $idCol = MarketingSchema::idCol();

            foreach ($defs as $name => $c) {
                $known[] = $name;
                if (! array_key_exists($name, $state)) {
                    continue;
                }
                $rows = is_array($state[$name]) ? $state[$name] : [];
                $ids = RowSync::upsertCollection($db, $c, $rows, $name, MarketingSchema::SYNC, $bentrok, $versi);
                // `dikenal` (95e4c20): delete only rows this tab has seen; old clients keep _sejak
                $kenal = self::known($dikenal, $name);
                if ($kenal !== null) {
                    RowSync::deleteKnown($db, $c['table'], $idCol, $ids, $kenal);
                } else {
                    RowSync::deleteMissing($db, $c['table'], $idCol, $ids, 'sejak', $sejak);
                }
                $hitung[$name] = count($ids);
            }

            // MUST run before the generic extra: branch (and be listed in $known).
            foreach (MarketingSchema::settingsCollections() as $name) {
                $known[] = $name;
                if (! array_key_exists($name, $state)) {
                    continue;
                }
                $rows = is_array($state[$name]) ? $state[$name] : [];
                $kenal = self::known($dikenal, $name);
                if (MarketingSchema::onCore()) {
                    $def = MarketingSchema::settingsDef($name);
                    $ids = RowSync::upsertCollection($db, $def, $rows, $name, MarketingSchema::SYNC, $bentrok, $versi);
                    if ($kenal !== null) {
                        RowSync::deleteKnown($db, $def['table'], $idCol, $ids, $kenal);
                    } else {
                        RowSync::deleteMissing($db, $def['table'], $idCol, $ids, 'sejak', $sejak);
                    }
                    // Like the legacy settings merge: the stored row count, not the sent one.
                    $hitung[$name] = (int) ($db->selectOne("SELECT COUNT(*) c FROM `{$def['table']}`")->c ?? 0);
                } else {
                    $hitung[$name] = RowSync::upsertSettingsCollection($db, $name, $rows, MarketingSchema::SYNC, $bentrok, $versi, $sejak, $kenal);
                }
            }

            if (isset($state['activities']) && is_array($state['activities'])) {
                $hitung['activities'] = $this->appendActivities($db, $state['activities']);
            }

            foreach (MarketingSchema::scalarKeys() as $k) {
                $known[] = $k;
                if (array_key_exists($k, $state)) {
                    self::putSetting($db, $k, $state[$k]);
                }
            }
            foreach ($state as $k => $v) {
                if (! in_array($k, $known, true)) {
                    self::putSetting($db, 'extra:'.$k, $v);
                }
            }
        });

        // File GC after commit (deleting files cannot be rolled back); not on every save.
        $buang = 0;
        if (mt_rand(1, 20) === 1) {
            try {
                $buang = $this->files->gc();
            } catch (\Throwable) {
            }
        }

        return [
            'saved' => true,
            'jumlah' => $hitung,
            'berkasDibuang' => $buang,
            'bentrok' => $bentrok,
            'versi' => $versi,
            'backend' => 'laravel',
            'ts' => gmdate('c'),
        ];
    }

    /** Append-only: insert only ids not yet stored; trim to the newest 5000 when something was added. */
    public function appendActivities(ConnectionInterface $db, array $activities): int
    {
        $send = [];
        foreach ($activities as $a) {
            if (is_array($a) && ! empty($a['id'])) {
                $send[(string) $a['id']] = $a;
            }
        }
        $table = MarketingSchema::table('activities');
        $idCol = MarketingSchema::idCol();
        $exists = [];
        foreach (array_chunk(array_keys($send), 500) as $batch) {
            $ph = implode(',', array_fill(0, count($batch), '?'));
            foreach ($db->select("SELECT `$idCol` AS id FROM `$table` WHERE `$idCol` IN ($ph)", array_map('strval', $batch)) as $row) {
                $exists[(string) $row->id] = true;
            }
        }
        $new = 0;
        $onCore = MarketingSchema::onCore();
        foreach ($send as $id => $a) {
            if (isset($exists[$id])) {
                continue;
            }
            if ($onCore) {
                $db->insert("INSERT IGNORE INTO `$table` (id, legacy_id, ref_type, ref_id, action, by_user, at_time, data, version) VALUES (?,?,?,?,?,?,?,?,1)", [
                    strtolower((string) Str::ulid()),
                    (string) $id,
                    RowSync::fit($db, $table, 'ref_type', RowSync::ambil($a, 'refType', 'str')),
                    RowSync::fit($db, $table, 'ref_id', RowSync::ambil($a, 'refId', 'str')),
                    RowSync::fit($db, $table, 'action', RowSync::ambil($a, 'action', 'str')),
                    RowSync::fit($db, $table, 'by_user', RowSync::ambil($a, 'by', 'str')),
                    RowSync::ambil($a, 'at', 'datetime'), RowSync::enc($a),
                ]);
            } else {
                $db->insert("INSERT IGNORE INTO `$table` (id, ref_type, ref_id, action, by_user, at_time, data) VALUES (?,?,?,?,?,?,?)", [
                    (string) $id,
                    RowSync::ambil($a, 'refType', 'str'), RowSync::ambil($a, 'refId', 'str'),
                    RowSync::ambil($a, 'action', 'str'), RowSync::ambil($a, 'by', 'str'),
                    RowSync::ambil($a, 'at', 'datetime'), RowSync::enc($a),
                ]);
            }
            $new++;
        }
        if ($new > 0) {
            $db->statement("DELETE FROM `$table` WHERE `$idCol` NOT IN
                (SELECT `$idCol` FROM (SELECT `$idCol` FROM `$table` ORDER BY at_time DESC, `$idCol` DESC LIMIT 5000) t)");
        }

        return $new;
    }

    private static function putSetting(ConnectionInterface $db, string $k, mixed $v): void
    {
        RowSync::putSetting($db, $k, $v, MarketingSchema::table('settings'), MarketingSchema::onCore());
    }
}
