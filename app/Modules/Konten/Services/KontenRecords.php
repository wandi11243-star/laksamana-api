<?php

namespace App\Modules\Konten\Services;

use App\Support\Modules;
use App\Support\NamedLock;
use App\Support\RowSync;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Single-record access for /api/v1/konten — the granular counterpart of
 * the legacy whole-state saveAll, built on the SAME guards and the SAME
 * konten_save lock, so a v1 client and an old laksamana-office tab can
 * never silently overwrite each other:
 *
 *   - every record carries `updatedAt` (ms) = its version
 *   - update/delete require the version the client last saw; a newer stored
 *     version => 409 conflict, UNLESS the content is identical (sidik) => no-op
 *   - a successful write stamps max(now, stored+1) into data.updatedAt,
 *     which is exactly what legacy clients read back as their next baseUpdatedAt
 *   - writes append an entry to `logs` (the module's audit trail)
 *
 * Collections (API name => app key): see RESOURCES.
 */
class KontenRecords
{
    /** api resource => [app key, id prefix, human label] */
    public const RESOURCES = [
        'users' => ['users', 'u', 'Kru'],
        'brands' => ['brands', 'b', 'Brand'],
        'campaigns' => ['campaigns', 'cam', 'Campaign'],
        'content' => ['content', 'ct', 'Konten'],
        'prod-tasks' => ['prodTasks', 'pt', 'Task produksi'],
        'shootings' => ['shootings', 'sh', 'Shooting'],
        'assets' => ['assets', 'as', 'Aset'],
        'bank' => ['bank', 'bk', 'Ide bank'],
        'kols' => ['kols', 'kol', 'KOL'],
        'visits' => ['visits', 'vs', 'Kunjungan'],
        'ads' => ['ads', 'ad', 'Iklan'],
        'ad-funds' => ['adFunds', 'fd', 'Dana iklan'],
        'notifications' => ['notifs', 'nt', 'Notifikasi'],
    ];

    /** Settings documents editable through v1 (whole-object, hash-versioned). */
    public const DOCUMENTS = ['settings', 'perms', 'seeded'];

    private function db(): ConnectionInterface
    {
        return Modules::db('konten');
    }

    public static function resource(string $name): array
    {
        if (! isset(self::RESOURCES[$name])) {
            throw new \InvalidArgumentException("unknown resource $name");
        }
        [$key, $prefix, $label] = self::RESOURCES[$name];

        return ['key' => $key, 'prefix' => $prefix, 'label' => $label,
            'def' => KontenSchema::defs()[$key]];
    }

    public static function nowMs(): int
    {
        return (int) floor(microtime(true) * 1000);
    }

    // ───────────────────────────── reads ──

    /**
     * @param  array{from?:string,to?:string,status?:string,brand?:string,pic?:string,platform?:string,campaign?:string,updatedSince?:int,q?:string}  $f
     * @return array{rows:array,total:int}
     */
    public function list(string $resource, array $f, int $page, int $perPage): array
    {
        $r = self::resource($resource);
        if ($this->sqlPageable($f, $resource)) {
            // Indexed filters: COUNT(*) + LIMIT/OFFSET in SQL, decode only the
            // page. Same WHERE as tableRows(), same order, same matches() guard.
            [$table, $where, $args, $order] = $this->tableWhere($r['def'], $f, $resource);
            $from = $where ? " FROM `$table` WHERE $where" : " FROM `$table`";
            $total = (int) ($this->db()->selectOne("SELECT COUNT(*) AS c$from", $args)?->c ?? 0);
            $offset = ($page - 1) * $perPage;
            $out = [];
            foreach ($this->db()->select(
                "SELECT data$from ORDER BY $order LIMIT $perPage OFFSET $offset", $args) as $row) {
                $d = json_decode((string) $row->data, true);
                if (is_array($d)) {
                    $d = self::perfObjek($d);
                    if ($this->matches($d, $f, $resource)) {
                        $out[] = $d;
                    }
                }
            }
            if ($resource === 'content' && ! empty($f['ringkas'])) {
                $out = array_map([self::class, 'projectContent'], $out);
            }

            return ['rows' => $out, 'total' => $total, 'facets' => null];
        }
        $rows = array_values(array_filter($this->tableRows($r['def'], $f, $resource), fn ($x) => is_array($x) && $this->matches($x, $f, $resource)));
        $total = count($rows);
        $facets = null;
        if ($resource === 'content' && ($f['facets'] ?? '') === 'pic') {
            $facets = $this->picFacets($f);
        }
        $rows = array_slice($rows, ($page - 1) * $perPage, $perPage);
        if ($resource === 'content' && ! empty($f['ringkas'])) {
            $rows = array_map([self::class, 'projectContent'], $rows);
        }

        return ['rows' => $rows, 'total' => $total, 'facets' => $facets];
    }

    /**
     * Totally expressible in SQL: no free text, no archive view, no
     * multi-platform or empty-pic matching (their mirrors lie or need PHP),
     * and no PIC-facet aggregation (it counts the whole filtered set).
     * The PHP path below stays for those, with identical results.
     */
    private function sqlPageable(array $f, string $resource): bool
    {
        if (! empty($f['q']) || ! empty($f['facets'])) {
            return false;
        }
        if ($resource === 'content' && (! empty($f['platform'])
            || ($f['pic'] ?? '') === '__none__' || ! empty($f['arsip']))) {
            return false;
        }

        return true;
    }

    /**
     * Slim content projection for list screens (#282): the dozen columns a
     * table shows, never the heavy blobs (refs photos, detailing, checklist,
     * discussion, performance). The full row stays on show()/find().
     */
    public static function projectContent(array $row): array
    {
        $keep = ['id', 'title', 'brand', 'platforms', 'platform', 'pillar',
            'contentTypes', 'contentType', 'printTypes', 'printType', 'pic',
            'priority', 'status', 'deadline', 'publishDate', 'publishRecord', 'updatedAt', 'createdAt'];

        return array_intersect_key($row, array_flip($keep));
    }

    /** PIC choice counts under every OTHER filter (F.13): pic id, or __none__. */
    private function picFacets(array $f): array
    {
        $g = $f;
        unset($g['pic']);
        $counts = ['__none__' => 0];
        $total = 0;
        foreach ($this->tableRows(self::resource('content')['def'], $g, 'content') as $x) {
            if (! is_array($x) || ! $this->matches($x, $g, 'content')) {
                continue;
            }
            $total++;
            $pic = (string) ($x['pic'] ?? '');
            $counts[$pic !== '' ? $pic : '__none__'] = ($counts[$pic !== '' ? $pic : '__none__'] ?? 0) + 1;
        }
        $counts[''] = $total;

        return $counts;
    }

    private static function normPlatform(mixed $p): string
    {
        // Mirror of normPlatform in laksamana-office-vue/app/utils/konten.ts.
        $s = trim((string) ($p ?? ''));
        $alias = ['Instagram' => 'IG', 'TikTok' => 'TT', 'YouTube' => 'YT',
            'Facebook' => 'FB', 'Google Business' => 'Google', 'Google Bisnis' => 'Google'];

        return $alias[$s] ?? $s;
    }

    /** @return string[] */
    private static function contentPlatforms(array $row): array
    {
        $list = [];
        if (! empty($row['platforms']) && is_array($row['platforms'])) {
            $list = $row['platforms'];
        } elseif (! empty($row['platform'])) {
            $list = [$row['platform']];
        }
        $out = [];
        foreach ($list as $p) {
            $n = self::normPlatform($p);
            if ($n !== '' && ! in_array($n, $out, true)) {
                $out[] = $n;
            }
        }

        return $out;
    }

    private static function sudahArsip(array $row): bool
    {
        return in_array($row['status'] ?? '', ['Posted', 'Cancelled'], true);
    }

    /** Detailing text, both shapes (F.28): `detail`, else the four old fields. */
    private static function contentDetail(array $row): string
    {
        if (! empty($row['detail'])) {
            return (string) $row['detail'];
        }
        $p = [];
        if (! empty($row['keyword'])) {
            $p[] = 'Keyword: '.$row['keyword'];
        }
        if (! empty($row['caption'])) {
            $p[] = "Caption:\n".$row['caption'];
        }
        if (! empty($row['hashtags']) && is_array($row['hashtags'])) {
            $p[] = 'Hashtag: '.implode(' ', $row['hashtags']);
        }
        if (! empty($row['script'])) {
            $p[] = "Script / Storyboard:\n".$row['script'];
        }

        return implode("\n\n", $p);
    }

    /** @return array{0:string,1:string,2:list<mixed>,3:string} table, WHERE, args, ORDER BY */
    private function tableWhere(array $def, array $f, string $resource = ''): array
    {
        $cols = $def['cols'];
        $where = [];
        $args = [];
        $skipPlatform = $resource === 'content' && ! empty($f['platform']);
        foreach (['status' => 'status', 'brand' => 'brand', 'pic' => 'pic', 'platform' => 'platform', 'campaign' => 'campaign', 'kolId' => 'kol_id', 'pillar' => 'pillar'] as $key => $col) {
            if ($key === 'platform' && $skipPlatform) {
                continue; // multi-platform match below; the mirror column alone lies
            }
            if ($key === 'pic' && $resource === 'content' && ($f['pic'] ?? '') === '__none__') {
                continue; // __none__ means empty pic, matched in PHP (F.13)
            }
            if (! empty($f[$key]) && isset($cols[$col])) {
                $where[] = "`$col` = ?";
                $args[] = $f[$key];
            }
        }
        // Date window: `tanggal` where it exists, else the start date.
        $dateCol = isset($cols['tanggal']) ? 'tanggal' : (isset($cols['start_date']) ? 'start_date' : null);
        if ($dateCol !== null) {
            if (! empty($f['from'])) {
                $where[] = "`$dateCol` >= ?";
                $args[] = $f['from'];
            }
            if (! empty($f['to'])) {
                $where[] = "`$dateCol` <= ?";
                $args[] = $f['to'];
            }
        }
        if (! empty($f['updatedSince'])) {
            $where[] = '`updated_at` > ?';
            $args[] = (int) $f['updatedSince'];
        }
        if ($resource === 'content' && ($f['sort'] ?? '') === 'deadline' && isset($cols['deadline'])) {
            $order = "COALESCE(NULLIF(`deadline`, ''), '2099-12-31') ASC";
        } else {
            $order = ! empty($def['created']) ? KontenSchema::createdOrder() : KontenSchema::idOrder();
        }

        return [$def['table'], implode(' AND ', $where), $args, $order];
    }

    private function tableRows(array $def, array $f, string $resource = ''): array
    {
        [$table, $where, $args, $order] = $this->tableWhere($def, $f, $resource);
        $sql = "SELECT data FROM `$table`".($where ? ' WHERE '.$where : '')." ORDER BY $order";
        $out = [];
        foreach ($this->db()->select($sql, $args) as $row) {
            $d = json_decode((string) $row->data, true);
            if (is_array($d)) {
                $out[] = self::perfObjek($d);
            }
        }

        return $out;
    }

    /** Free-text q on title + detailing (plus the same date/status guards for safety). */
    private function matches(array $row, array $f, string $resource = ''): bool
    {
        if (! empty($f['status']) && isset($row['status']) && (string) $row['status'] !== $f['status']) {
            return false;
        }
        if ($resource === 'content') {
            // Archive filter is skipped when the status itself is archived (F.2).
            if (! empty($f['arsip']) && ! (($f['status'] ?? '') !== '' && in_array($f['status'], ['Posted', 'Cancelled'], true))) {
                $isArsip = self::sudahArsip($row);
                if (($f['arsip'] === 'arsip') !== $isArsip) {
                    return false;
                }
            }
            if (! empty($f['pillar']) && (string) ($row['pillar'] ?? '') !== $f['pillar']) {
                return false;
            }
            if (! empty($f['platform']) && ! in_array($f['platform'], self::contentPlatforms($row), true)) {
                return false;
            }
            if (array_key_exists('pic', $f) && $f['pic'] !== '' && $f['pic'] !== null) {
                $pic = (string) ($row['pic'] ?? '');
                if ($f['pic'] === '__none__' ? $pic !== '' : $pic !== $f['pic']) {
                    return false;
                }
            }
        }
        if (! empty($f['updatedSince']) && RowSync::ms($row['updatedAt'] ?? 0) <= (int) $f['updatedSince']) {
            return false;
        }
        if (! empty($f['q'])) {
            $hay = $resource === 'content'
                ? ((string) ($row['title'] ?? '').' '.self::contentDetail($row))
                : json_encode($row, JSON_UNESCAPED_UNICODE);
            if (stripos($hay, (string) $f['q']) === false) {
                return false;
            }
        }

        return true;
    }

    public function find(string $resource, string $id): ?array
    {
        $r = self::resource($resource);
        $idCol = KontenSchema::idCol();
        $row = $this->db()->selectOne("SELECT data FROM `{$r['def']['table']}` WHERE `$idCol` = ?", [$id]);
        $d = $row ? json_decode((string) $row->data, true) : null;

        return is_array($d) ? self::perfObjek($d) : null;
    }

    /**
     * #261: an empty `perf` must leave as a JSON object, never `[]`. PHP decodes
     * `{}` to an empty array and json_encode writes it back as `[]`. The old Office
     * does `c.perf=c.perf||{}` (an array is truthy, so it stays an array) and then
     * `c.perf[p]=…`; JSON.stringify drops named keys on an array, so the next
     * figures typed there vanished on save. The old konten-mysql getAll had the
     * same decode, so the legacy read deliberately differs here (`{}` not `[]`).
     */
    public static function perfObjek(array $row): array
    {
        if (array_key_exists('perf', $row) && $row['perf'] === []) {
            $row['perf'] = new \stdClass;
        }

        return $row;
    }

    public static function versionOf(array $row): int
    {
        return RowSync::ms($row['updatedAt'] ?? 0);
    }

    // ───────────────────────────── writes (all under konten_save) ──

    /** @return array{row:array} ; throws RecordConflict / RuntimeException('exists') */
    public function create(string $resource, array $data, string $by): array
    {
        return NamedLock::run('konten', 'konten_save', function () use ($resource, $data, $by) {
            $r = self::resource($resource);
            $id = trim((string) ($data['id'] ?? ''));
            if ($id === '') {
                $id = $r['prefix'].'_'.strtolower(Str::random(10));
            }
            if ($this->find($resource, $id)) {
                throw new RecordConflict('exists', null);
            }
            if ($resource === 'content') {
                $data = KontenImages::restoreContent($data, null);
            } elseif ($resource === 'kols') {
                $data = KontenImages::restoreKol($data, null);
            }
            $now = self::nowMs();
            $data['id'] = $id;
            $data['createdAt'] = $data['createdAt'] ?? $now;
            $data['updatedAt'] = $now;
            unset($data['baseUpdatedAt']);
            $this->writeRow($r['def'], $data);
            $this->log($r, $id, $data, 'ditambah', $by);

            return ['row' => $this->find($resource, $id)];
        });
    }

    /** Replace the whole record (fields not sent are dropped) or merge ($merge=true). */
    public function update(string $resource, string $id, array $data, int $baseVersion, string $by, bool $merge): array
    {
        return NamedLock::run('konten', 'konten_save', function () use ($resource, $id, $data, $baseVersion, $by, $merge) {
            $r = self::resource($resource);
            $cur = $this->find($resource, $id);
            if (! $cur) {
                throw new RuntimeException('not_found');
            }
            $next = $merge ? array_replace($cur, $data) : $data;
            if ($resource === 'content') {
                $next = KontenImages::restoreContent($next, $cur);
            } elseif ($resource === 'kols') {
                $next = KontenImages::restoreKol($next, $cur);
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
            $this->writeRow($r['def'], $next);
            $this->log($r, $id, $next, 'diubah', $by);

            return ['row' => $this->find($resource, $id)];
        });
    }

    public function delete(string $resource, string $id, int $baseVersion, string $by): void
    {
        NamedLock::run('konten', 'konten_save', function () use ($resource, $id, $baseVersion, $by) {
            $r = self::resource($resource);
            $cur = $this->find($resource, $id);
            if (! $cur) {
                throw new RuntimeException('not_found');
            }
            if (self::versionOf($cur) !== $baseVersion) {
                throw new RecordConflict('conflict', $cur);
            }
            $idCol = KontenSchema::idCol();
            $this->db()->delete("DELETE FROM `{$r['def']['table']}` WHERE `$idCol` = ?", [$id]);
            $this->log($r, $id, $cur, 'dihapus', $by);
        });
    }

    /**
     * Date-driven ad statuses in one call (port of the old Office
     * autoUpdateStatuses and Vue perbaruiStatusIklanOtomatis, replacing its N
     * per-row PATCHes): past endDate → ended, started → active, not yet →
     * draft; a manual "paused" is never touched. Dates compare as local
     * wall-clock YYYY-MM-DD (WIB), never UTC. One konten_save lock for the
     * whole batch; only changed rows are rewritten (version bumped and logged
     * exactly like a PATCH, so old tabs see the same 409 guards as before).
     * No client version is needed: the server reads fresh under the lock.
     *
     * @return array{diubah:int}
     */
    public function autoStatusAds(string $by, ?string $today = null): array
    {
        return NamedLock::run('konten', 'konten_save', function () use ($by, $today) {
            $today ??= gmdate('Y-m-d', time() + 7 * 3600); // WIB wall clock, like the Vue hariIni()
            $r = self::resource('ads');
            $diubah = 0;
            foreach ($this->tableRows($r['def'], [], 'ads') as $cur) {
                $ns = self::statusOtomatis($cur, $today);
                if ($ns === null) {
                    continue;
                }
                $next = $cur;
                $next['status'] = $ns;
                unset($next['baseUpdatedAt']);
                $next['updatedAt'] = max(self::nowMs(), self::versionOf($cur) + 1);
                $this->writeRow($r['def'], $next);
                $this->log($r, (string) ($cur['id'] ?? ''), $next, 'diubah', $by);
                $diubah++;
            }

            return ['diubah' => $diubah];
        });
    }

    /**
     * The new date-driven status for one ad row, or null when nothing
     * changes. Mirrors Vue statusIklanOtomatis exactly: string comparison on
     * zero-padded YYYY-MM-DD, startDate/endDate only, paused never touched.
     */
    public static function statusOtomatis(array $row, string $today): ?string
    {
        if (($row['status'] ?? '') === 'paused') {
            return null;
        }
        $awal = (string) ($row['startDate'] ?? '');
        $akhir = (string) ($row['endDate'] ?? '');
        $ns = (string) ($row['status'] ?? '');
        if ($akhir !== '' && $today > $akhir) {
            $ns = 'ended';
        } elseif ($awal !== '' && $today >= $awal) {
            $ns = 'active';
        } elseif ($awal !== '' && $today < $awal) {
            $ns = 'draft';
        }

        return ($ns !== '' && $ns !== ($row['status'] ?? '')) ? $ns : null;
    }

    /**
     * Merge one platform's performance figures into a content row
     * (content.data.perf per platform), or remove that platform's entry
     * when $metrics is null (the old Input Performa screen deletes
     * perf[platform] once every box of that platform is emptied).
     * Other platforms are kept. Returns the stored row.
     */
    public function setPerformance(string $id, string $platform, ?array $metrics, string $by): array
    {
        return NamedLock::run('konten', 'konten_save', function () use ($id, $platform, $metrics, $by) {
            $r = self::resource('content');
            $cur = $this->find('content', $id);
            if (! $cur) {
                throw new RuntimeException('not_found');
            }
            $platform = trim($platform);
            if ($platform === '') {
                throw new RuntimeException('platform kosong');
            }
            $perf = isset($cur['perf']) && is_array($cur['perf']) ? $cur['perf'] : [];
            if ($metrics === null) {
                if (! array_key_exists($platform, $perf)) {
                    return ['row' => $cur, 'unchanged' => true];
                }
                unset($perf[$platform]);
                $cur['perf'] = $perf === [] ? new \stdClass : $perf;
                unset($cur['baseUpdatedAt']);
                $cur['updatedAt'] = max(self::nowMs(), self::versionOf($cur) + 1);
                $this->writeRow($r['def'], $cur);
                $this->log($r, $id, $cur, 'diubah', $by.' (performa '.$platform.' dihapus)');

                return ['row' => $this->find('content', $id)];
            }
            $perf[$platform] = array_merge($metrics, ['at' => self::nowMs(), 'by' => $by]);
            $cur['perf'] = $perf;
            unset($cur['baseUpdatedAt']);
            $cur['updatedAt'] = max(self::nowMs(), self::versionOf($cur) + 1);
            $this->writeRow($r['def'], $cur);
            $this->log($r, $id, $cur, 'diubah', $by.' (performa '.$platform.')');

            return ['row' => $this->find('content', $id)];
        });
    }

    /** Stamp is already set on $row; same INSERT...ON DUPLICATE shape as saveAll. Caller holds the lock. */
    private function writeRow(array $def, array $row): void
    {
        $db = $this->db();
        $idCol = $def['id'] ?? 'id';
        $useUlid = ! empty($def['ulid']);
        $versioned = ! empty($def['versioned']);
        $cols = $def['cols'];
        $hasCreated = ! empty($def['created']);
        $names = array_merge([$idCol], array_keys($cols), ['updated_at']);
        if ($hasCreated) {
            $names[] = 'created_at';
        }
        $names[] = 'data';
        if ($versioned) {
            $names[] = 'version';
        }
        if ($useUlid) {
            array_unshift($names, 'id');
        }
        $upd = [];
        foreach (array_merge(array_keys($cols), ['data']) as $n) {
            $upd[] = "`$n` = IF(VALUES(updated_at) >= updated_at, VALUES(`$n`), `$n`)";
        }
        $upd[] = '`updated_at` = IF(VALUES(updated_at) >= updated_at, VALUES(updated_at), updated_at)';
        if ($versioned) {
            $upd[] = '`version` = `version` + 1';
        }
        $core = KontenSchema::onCore();
        $args = [(string) $row['id']];
        foreach ($cols as $col => [$field, $type]) {
            $v = RowSync::ambil($row, $field, $type);
            $args[] = $core ? RowSync::fit($db, $def['table'], $col, $v) : $v;
        }
        $args[] = RowSync::ms($row['updatedAt'] ?? 0);
        if ($hasCreated) {
            $args[] = RowSync::ms($row['createdAt'] ?? 0);
        }
        $args[] = RowSync::enc($row);
        if ($versioned) {
            $args[] = 1;
        }
        if ($useUlid) {
            array_unshift($args, strtolower((string) Str::ulid()));
        }
        $db->transaction(fn () => $db->statement(
            "INSERT INTO `{$def['table']}` (`".implode('`,`', $names).'`) VALUES ('
            .implode(',', array_fill(0, count($names), '?')).') ON DUPLICATE KEY UPDATE '.implode(', ', $upd),
            $args,
        ));
    }

    private function log(array $r, string $id, array $row, string $verb, string $by): void
    {
        $name = $row['title'] ?? $row['nama'] ?? $row['name'] ?? $id;
        app(KontenState::class)->appendLogs($this->db(), [[
            'id' => 'lg_'.strtolower(Str::random(10)),
            'by' => $by,
            'action' => $r['label'].' '.$verb.' (API)',
            'target' => is_scalar($name) ? (string) $name : $id,
            'at' => self::nowMs(),
        ]]);
    }

    // ───────────────────────────── logs (audit trail) ──

    /** @return array{rows:array,total:int} */
    public function logs(?string $refId, int $limit): array
    {
        $args = [];
        $t = KontenSchema::table('logs');
        $idCol = KontenSchema::idCol();
        $sql = "SELECT data FROM `$t`";
        if ($refId !== null && $refId !== '') {
            $sql .= ' WHERE ref_id = ?';
            $args[] = $refId;
        }
        $sql .= " ORDER BY at_ms DESC, `$idCol` DESC LIMIT ".min(max($limit, 1), 5000);
        $rows = array_values(array_filter(array_map(fn ($x) => json_decode((string) $x->data, true),
            $this->db()->select($sql, $args)), 'is_array'));

        return ['rows' => $rows, 'total' => count($rows)];
    }

    public function logActivity(array $entry, string $by): array
    {
        return NamedLock::run('konten', 'konten_save', function () use ($entry, $by) {
            $now = self::nowMs();
            $row = $entry + ['id' => 'lg_'.strtolower(Str::random(10)), 'by' => $by, 'at' => $now];
            app(KontenState::class)->appendLogs($this->db(), [$row]);
            $t = KontenSchema::table('logs');
            $idCol = KontenSchema::idCol();
            $this->db()->statement("DELETE FROM `$t` WHERE `$idCol` NOT IN
                (SELECT `$idCol` FROM (SELECT `$idCol` FROM `$t` ORDER BY at_ms DESC, `$idCol` DESC LIMIT 5000) t)");

            return ['row' => $row];
        });
    }

    // ───────────────────────────── documents (settings k/v) ──

    public static function documentKey(string $doc): string
    {
        if (! in_array($doc, self::DOCUMENTS, true)) {
            throw new \InvalidArgumentException("unknown document $doc");
        }

        return $doc;
    }

    /** @return array{value:mixed,version:string} version = sha1 of the stored JSON */
    public function document(string $doc): array
    {
        $t = KontenSchema::table('settings');
        $row = $this->db()->selectOne("SELECT v FROM `$t` WHERE k = ?", [self::documentKey($doc)]);
        $raw = $row ? (string) $row->v : 'null';

        return ['value' => json_decode($raw, true), 'version' => sha1($raw)];
    }

    public function putDocument(string $doc, mixed $value, string $baseVersion): array
    {
        return NamedLock::run('konten', 'konten_save', function () use ($doc, $value, $baseVersion) {
            $cur = $this->document($doc);
            if ($cur['version'] !== $baseVersion) {
                throw new RecordConflict('conflict', ['value' => $cur['value'], 'version' => $cur['version']]);
            }
            RowSync::putSetting($this->db(), self::documentKey($doc), $value,
                KontenSchema::table('settings'), KontenSchema::onCore());

            return $this->document($doc);
        });
    }
}
