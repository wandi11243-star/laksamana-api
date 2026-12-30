<?php

namespace App\Modules\Marketing\Services;

use App\Support\Modules;
use App\Support\NamedLock;
use App\Support\RowSync;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Single-record access for /api/v1/marketing — the granular counterpart of
 * the legacy whole-state saveAll, built on the SAME RowSync guards and the
 * SAME mkt_save lock, so a v1 client and an old laksamana-office tab can
 * never silently overwrite each other:
 *
 *   - every record carries `updatedAt` (ms) = its version
 *   - update/delete require the version the client last saw; a newer stored
 *     version => 409 conflict, UNLESS the content is identical (sidik) => no-op
 *   - a successful write stamps max(now, stored+1) into data.updatedAt,
 *     which is exactly what legacy clients read back as their next baseUpdatedAt
 *   - writes append an entry to `activities` (the module's audit timeline) that
 *     says what changed; the screen's own entry for the same action is merged
 *     into it (logFromClient), so one action is one row
 *
 * Collections (API name => app key): see RESOURCES.
 */
class MarketingRecords
{
    /** api resource => [app key, id prefix, human label] */
    public const RESOURCES = [
        'clients' => ['clients', 'c', 'Client'],
        'events' => ['events', 'e', 'Event'],
        'followups' => ['followups', 'f', 'Follow up'],
        'approvals' => ['approvals', 'ap', 'Approval'],
        'users' => ['users', 'u', 'User'],
        'staff' => ['staff', 's', 'Pegawai'],
        'task-templates' => ['taskTemplates', 'tt', 'Template task'],
        'task-categories' => ['taskCategories', 'tc', 'Kategori task'],
        'categories' => ['categories', 'cat', 'Kategori'],
        'notifications' => ['notifs', 'n', 'Notifikasi'],
        'vip' => ['vip', 'vip', 'Reservasi VIP'],
        'design-requests' => ['designreqs', 'dr', 'Request Design'],
    ];

    /** Settings documents editable through v1 (whole-object, hash-versioned). */
    public const DOCUMENTS = ['settings', 'baseline', 'rolePerms', 'roleNav', 'menuDb', 'katalog', 'fbFormats', 'fbSubs', 'roleAcc', 'kalkHistori'];

    private function db(): ConnectionInterface
    {
        return Modules::db('marketing');
    }

    public static function resource(string $name): array
    {
        if (! isset(self::RESOURCES[$name])) {
            throw new \InvalidArgumentException("unknown resource $name");
        }
        [$key, $prefix, $label] = self::RESOURCES[$name];
        $inSettings = in_array($key, MarketingSchema::settingsCollections(), true);

        return ['key' => $key, 'prefix' => $prefix, 'label' => $label, 'inSettings' => $inSettings,
            'def' => $inSettings ? null : MarketingSchema::defs()[$key]];
    }

    /** All rows of a settings-held collection (vip/design-requests): settings JSON or core table. */
    private function settingsList(string $key): array
    {
        $db = $this->db();
        if (MarketingSchema::onCore()) {
            $t = MarketingSchema::table($key);
            $out = [];
            foreach ($db->select("SELECT data FROM `$t` ORDER BY urutan") as $row) {
                $d = json_decode((string) $row->data, true);
                if (is_array($d)) {
                    $out[] = $d;
                }
            }

            return $out;
        }

        return RowSync::settingsRows($db, $key);
    }

    public static function nowMs(): int
    {
        return (int) floor(microtime(true) * 1000);
    }

    // ───────────────────────────── reads ──

    /**
     * @param  array{from?:string,to?:string,status?:string,pic?:string,clientId?:string,eventId?:string,updatedSince?:int,q?:string}  $f
     * @return array{rows:array,total:int}
     */
    public function list(string $resource, array $f, int $page, int $perPage): array
    {
        $r = self::resource($resource);
        if ($r['inSettings'] || ! empty($f['q'])) {
            // Settings blobs and free-text search stay in PHP.
            $rows = $r['inSettings'] ? $this->settingsList($r['key']) : $this->tableRows($r['def'], $f);
            $rows = array_values(array_filter($rows, fn ($x) => is_array($x) && $this->matches($x, $f)));
            $total = count($rows);

            return ['rows' => array_slice($rows, ($page - 1) * $perPage, $perPage), 'total' => $total];
        }
        // Indexed filters: COUNT(*) + LIMIT/OFFSET in SQL, decode only the
        // page. Same WHERE as tableRows(), same order, same matches() guard.
        [$table, $where, $args, $order] = $this->tableWhere($r['def'], $f);
        $from = $where ? " FROM `$table` WHERE $where" : " FROM `$table`";
        $total = (int) ($this->db()->selectOne("SELECT COUNT(*) AS c$from", $args)?->c ?? 0);
        $offset = ($page - 1) * $perPage;
        $out = [];
        foreach ($this->db()->select(
            "SELECT data$from ORDER BY $order LIMIT $perPage OFFSET $offset", $args) as $row) {
            $d = json_decode((string) $row->data, true);
            if (is_array($d) && $this->matches($d, $f)) {
                $out[] = $d;
            }
        }

        return ['rows' => $out, 'total' => $total];
    }

    /** @return array{0:string,1:string,2:list<mixed>,3:string} table, WHERE, args, ORDER BY */
    private function tableWhere(array $def, array $f): array
    {
        $cols = $def['cols'];
        $where = [];
        $args = [];
        $map = ['status' => 'status', 'pic' => 'mkt_pic', 'clientId' => 'client_id', 'eventId' => 'event_id'];
        foreach ($map as $key => $col) {
            if (! empty($f[$key]) && isset($cols[$col])) {
                $where[] = "`$col` = ?";
                $args[] = $f[$key];
            }
        }
        if (isset($cols['tanggal'])) {
            if (! empty($f['from'])) {
                $where[] = '`tanggal` >= ?';
                $args[] = $f['from'];
            }
            if (! empty($f['to'])) {
                $where[] = '`tanggal` <= ?';
                $args[] = $f['to'];
            }
        }
        if (! empty($f['updatedSince'])) {
            $where[] = '`updated_at` > ?';
            $args[] = (int) $f['updatedSince'];
        }
        $order = ! empty($def['created']) ? MarketingSchema::createdOrder() : MarketingSchema::idOrder();

        return [$def['table'], implode(' AND ', $where), $args, $order];
    }

    private function tableRows(array $def, array $f): array
    {
        [$table, $where, $args, $order] = $this->tableWhere($def, $f);
        $sql = "SELECT data FROM `$table`".($where ? ' WHERE '.$where : '')." ORDER BY $order";
        $out = [];
        foreach ($this->db()->select($sql, $args) as $row) {
            $d = json_decode((string) $row->data, true);
            if (is_array($d)) {
                $out[] = $d;
            }
        }

        return $out;
    }

    /** Filters that also apply to settings-stored rows (and a free-text q on any row). */
    private function matches(array $row, array $f): bool
    {
        if (! empty($f['status']) && isset($row['status']) && (string) $row['status'] !== $f['status']) {
            return false;
        }
        if (! empty($f['from']) && isset($row['tanggal']) && (string) $row['tanggal'] < $f['from']) {
            return false;
        }
        if (! empty($f['to']) && isset($row['tanggal']) && (string) $row['tanggal'] > $f['to']) {
            return false;
        }
        if (! empty($f['updatedSince']) && RowSync::ms($row['updatedAt'] ?? 0) <= (int) $f['updatedSince']) {
            return false;
        }
        if (! empty($f['q']) && stripos(json_encode($row, JSON_UNESCAPED_UNICODE), (string) $f['q']) === false) {
            return false;
        }

        return true;
    }

    public function find(string $resource, string $id): ?array
    {
        $r = self::resource($resource);
        if ($r['inSettings']) {
            foreach ($this->settingsList($r['key']) as $row) {
                if (is_array($row) && (string) ($row['id'] ?? '') === $id) {
                    return $row;
                }
            }

            return null;
        }
        $idCol = MarketingSchema::idCol();
        $row = $this->db()->selectOne("SELECT data FROM `{$r['def']['table']}` WHERE `$idCol` = ?", [$id]);
        $d = $row ? json_decode((string) $row->data, true) : null;

        return is_array($d) ? $d : null;
    }

    public static function versionOf(array $row): int
    {
        return RowSync::ms($row['updatedAt'] ?? 0);
    }

    // ───────────────────────────── writes (all under mkt_save) ──

    /** @return array{row:array} ; throws RecordConflict / RuntimeException('exists') */
    public function create(string $resource, array $data, string $by): array
    {
        return NamedLock::run('marketing', 'mkt_save', function () use ($resource, $data, $by) {
            $r = self::resource($resource);
            $id = trim((string) ($data['id'] ?? ''));
            if ($id === '') {
                $id = $r['prefix'].'_'.strtolower(Str::random(7));
            }
            if ($this->find($resource, $id)) {
                throw new RecordConflict('exists', null);
            }
            if ($resource === 'design-requests') {
                $data = DesignRefs::restore($data, null);
            }
            $now = self::nowMs();
            $data['id'] = $id;
            $data['createdAt'] = $data['createdAt'] ?? $now;
            $data['updatedAt'] = $now;
            unset($data['baseUpdatedAt']);
            $this->write($r, $data);
            $this->log($r, $id, $data, 'ditambah', $by);

            return ['row' => $this->find($resource, $id)];
        });
    }

    /** Replace the whole record (fields not sent are dropped) or merge ($merge=true). */
    public function update(string $resource, string $id, array $data, int $baseVersion, string $by, bool $merge): array
    {
        return NamedLock::run('marketing', 'mkt_save', function () use ($resource, $id, $data, $baseVersion, $by, $merge) {
            $r = self::resource($resource);
            $cur = $this->find($resource, $id);
            if (! $cur) {
                throw new RuntimeException('not_found');
            }
            $next = $merge ? array_replace($cur, $data) : $data;
            if ($resource === 'design-requests') {
                // Before the conflict check: a row taken from /state carries photo
                // stubs, and comparing them with the stored photos would call an
                // unchanged save a conflict.
                $next = DesignRefs::restore($next, $cur);
            }
            $next['id'] = $id;
            if (! isset($next['createdAt']) && isset($cur['createdAt'])) {
                $next['createdAt'] = $cur['createdAt'];
            }
            unset($next['baseUpdatedAt']);
            $stored = self::versionOf($cur);
            if ($stored !== $baseVersion) {
                if (RowSync::sidik($cur) === RowSync::sidik($next)) {
                    return ['row' => $cur, 'unchanged' => true];
                }
                throw new RecordConflict('conflict', $cur);
            }
            $next['updatedAt'] = max(self::nowMs(), $stored + 1);
            $this->write($r, $next);
            $changes = MarketingJejak::changes($cur, $next, fn (string $u) => (string) ($this->find('users', $u)['name'] ?? $u));
            if ($changes) {
                $this->log($r, $id, $next, 'diubah', $by, MarketingJejak::line($changes));
            }

            return ['row' => $this->find($resource, $id)];
        });
    }

    public function delete(string $resource, string $id, int $baseVersion, string $by): void
    {
        NamedLock::run('marketing', 'mkt_save', function () use ($resource, $id, $baseVersion, $by) {
            $r = self::resource($resource);
            $cur = $this->find($resource, $id);
            if (! $cur) {
                throw new RuntimeException('not_found');
            }
            if (self::versionOf($cur) !== $baseVersion) {
                throw new RecordConflict('conflict', $cur);
            }
            $db = $this->db();
            $db->transaction(function () use ($db, $r, $id) {
                if ($r['inSettings']) {
                    if (MarketingSchema::onCore()) {
                        $t = MarketingSchema::table($r['key']);
                        $db->delete("DELETE FROM `$t` WHERE `legacy_id` = ?", [$id]);
                    } else {
                        $rows = array_values(array_filter(RowSync::settingsRows($db, $r['key']),
                            fn ($x) => ! (is_array($x) && (string) ($x['id'] ?? '') === $id)));
                        RowSync::putSetting($db, 'extra:'.$r['key'], $rows);
                    }
                } else {
                    $idCol = MarketingSchema::idCol();
                    $db->delete("DELETE FROM `{$r['def']['table']}` WHERE `$idCol` = ?", [$id]);
                }
            });
            $this->log($r, $id, $cur, 'dihapus', $by);
        });
    }

    /** Stamp is already set on $row; write through RowSync (ordering guard kept). Caller holds the lock. */
    private function write(array $r, array $row): void
    {
        $db = $this->db();
        $bentrok = [];
        $versi = [];
        $db->transaction(function () use ($db, $r, $row, &$bentrok, &$versi) {
            if ($r['inSettings']) {
                if (MarketingSchema::onCore()) {
                    RowSync::upsertCollection($db, MarketingSchema::settingsDef($r['key']), [$row], $r['key'], MarketingSchema::SYNC, $bentrok, $versi);
                } else {
                    RowSync::upsertSettingsCollection($db, $r['key'], [$row], MarketingSchema::SYNC, $bentrok, $versi, 0);
                }
            } else {
                RowSync::upsertCollection($db, $r['def'], [$row], $r['key'], ['conflict' => false], $bentrok, $versi);
            }
        });
    }

    /** `auto` marks an entry the screen's own one may still be merged into. */
    private function log(array $r, string $id, array $row, string $verb, string $by, string $changes = ''): void
    {
        // A follow-up is always reported by the screen, on the event or client it is about.
        if ($r['key'] === 'followups' && $verb === 'ditambah') {
            return;
        }
        $name = $row['nama'] ?? $row['name'] ?? $row['judul'] ?? $id;
        $name = is_scalar($name) ? (string) $name : $id;
        app(MarketingState::class)->appendActivities($this->db(), [[
            'id' => 'act_'.strtolower(Str::random(10)),
            'refType' => rtrim($r['key'], 's'), 'refId' => $id,
            'action' => $r['label'].' '.$verb,
            'detail' => $changes === '' ? $name : "$name · $changes",
            'changes' => $changes,
            'auto' => true,
            'by' => $by,
            'at' => gmdate('Y-m-d\TH:i:s.v\Z'),
        ]]);
    }

    /** How long after a write the screen's entry about it still counts as the same action. */
    private const MERGE_SECONDS = 60;

    /**
     * An entry sent by the screen ("Pipeline dipindah"). When the same person just
     * wrote that record, the automatic entry takes the screen's words and keeps the
     * list of changes; otherwise the entry is added on its own.
     */
    public function logFromClient(array $entry): array
    {
        return NamedLock::run('marketing', 'mkt_save', function () use ($entry) {
            $db = $this->db();
            $table = MarketingSchema::table('activities');
            $idCol = MarketingSchema::idCol();
            $recent = $db->select("SELECT `$idCol` AS id, data FROM `$table` WHERE ref_type = ? AND ref_id = ? AND by_user = ?
                ORDER BY at_time DESC LIMIT 5", [$entry['refType'], $entry['refId'], $entry['by']]);
            foreach ($recent as $row) {
                $auto = json_decode((string) $row->data, true);
                if (empty($auto['auto']) || time() - strtotime((string) ($auto['at'] ?? '')) > self::MERGE_SECONDS) {
                    continue;
                }
                $detail = (string) ($entry['detail'] ?? '');
                // Leave out a change the screen's words already spell out.
                $extra = array_filter(explode(' · ', (string) ($auto['changes'] ?? '')),
                    fn (string $c) => $c !== '' && ! ($detail !== '' && str_contains($detail, Str::after($c, ': '))));
                $merged = array_merge($auto, [
                    'action' => $entry['action'],
                    'detail' => mb_substr(implode(' · ', array_filter([$detail, ...$extra])), 0, 2000),
                ]);
                unset($merged['auto'], $merged['changes']);
                $db->update("UPDATE `$table` SET action = ?, data = ? WHERE `$idCol` = ?",
                    [RowSync::fit($db, $table, 'action', $merged['action']), RowSync::enc($merged), $row->id]);

                return $merged;
            }
            app(MarketingState::class)->appendActivities($db, [$entry]);

            return $entry;
        });
    }

    // ───────────────────────────── documents (settings k/v) ──

    public static function documentKey(string $doc): string
    {
        if (! in_array($doc, self::DOCUMENTS, true)) {
            throw new \InvalidArgumentException("unknown document $doc");
        }

        return in_array($doc, MarketingSchema::scalarKeys(), true) ? $doc : 'extra:'.$doc;
    }

    /** @return array{value:mixed,version:string} version = sha1 of the stored JSON */
    public function document(string $doc): array
    {
        $t = MarketingSchema::table('settings');
        $row = $this->db()->selectOne("SELECT v FROM `$t` WHERE k = ?", [self::documentKey($doc)]);
        $raw = $row ? (string) $row->v : 'null';

        return ['value' => json_decode($raw, true), 'version' => sha1($raw)];
    }

    public function putDocument(string $doc, mixed $value, string $baseVersion): array
    {
        return NamedLock::run('marketing', 'mkt_save', function () use ($doc, $value, $baseVersion) {
            $cur = $this->document($doc);
            if ($cur['version'] !== $baseVersion) {
                throw new RecordConflict('conflict', ['value' => $cur['value'], 'version' => $cur['version']]);
            }
            RowSync::putSetting($this->db(), self::documentKey($doc), $value,
                MarketingSchema::table('settings'), MarketingSchema::onCore());

            return $this->document($doc);
        });
    }
}
