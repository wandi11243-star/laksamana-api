<?php

namespace App\Modules\Bd\Services;

use App\Support\Modules;
use App\Support\NamedLock;
use App\Support\RowSync;
use Illuminate\Database\ConnectionInterface;
use InvalidArgumentException;

/**
 * Single-record access for /api/v1/bd — the granular counterpart of the
 * legacy whole-state saveAll, under the SAME bd_save lock.
 *
 *   - a record's version is its `updated_at` column (ms), the ordering guard
 *     legacy saveAll compares against
 *   - update/delete need the version the client last saw; newer => conflict
 *   - a write stamps max(now, stored+1) into the column and data.updatedAt, so
 *     an old laksamana-office tab never overwrites it with an older copy, and
 *     its sinceTs-bounded delete never removes a row created after it loaded
 *   - settings documents (focus, approverSets, promos, tagWarna) are hash-versioned
 */
class BdRecords
{
    /** api resource => [app collection key, id prefix of the app's uid()] */
    public const RESOURCES = [
        'people' => ['people', 'u'],
        'projects' => ['projects', 'p'],
        'tasks' => ['tasks', 't'],
        'routines' => ['routines', 'r'],
        'coord-requests' => ['coord', 'c'],
        'purchase-orders' => ['po', 'po'],
        'purchase-requests' => ['pr', 'pr'],
        'agenda' => ['agenda', 'a'],
    ];

    /** settings key => default (same as legacy getAll) */
    /** aksesHalaman: {officeUserId: [hidden screen keys]} — set by BD admins (Kelola Akses). */
    /** waGrup: {groupJid: false} — WhatsApp groups hidden from the agenda form (BD admins). */
    public const DOCUMENTS = ['focus' => 'object', 'approverSets' => 'list', 'promos' => 'list', 'tagWarna' => 'object', 'aksesHalaman' => 'object', 'waGrup' => 'object'];

    public function __construct(private readonly BdState $state) {}

    private function db(): ConnectionInterface
    {
        return Modules::db('bd');
    }

    public static function def(string $resource): array
    {
        if (! isset(self::RESOURCES[$resource])) {
            throw new InvalidArgumentException("unknown resource $resource");
        }

        return BdState::collections()[self::RESOURCES[$resource][0]];
    }

    // ───────────────────────────── reads ──

    /** @return list<array> rows in legacy order (created_at, id) */
    public function list(string $resource, int $updatedSince = 0): array
    {
        $t = BdState::table(self::def($resource)['table']);
        $key = BdState::idCol();
        $out = [];
        foreach ($this->db()->select("SELECT `data` FROM `$t` WHERE `updated_at` > ? ORDER BY `created_at` ASC, `$key` ASC", [$updatedSince]) as $r) {
            $d = json_decode((string) $r->data, true);
            if (is_array($d)) {
                $out[] = $d;
            }
        }

        return $out;
    }

    /** @return array{row:array,version:int}|null */
    public function find(string $resource, string $id, bool $lock = false): ?array
    {
        $t = BdState::table(self::def($resource)['table']);
        $r = $this->db()->selectOne("SELECT `data`, `updated_at` FROM `$t` WHERE `".BdState::idCol().'` = ?'.($lock ? ' FOR UPDATE' : ''), [$id]);
        if (! $r) {
            return null;
        }
        $d = json_decode((string) $r->data, true);

        return ['row' => is_array($d) ? $d : ['id' => $id], 'version' => (int) $r->updated_at];
    }

    // ───────────────────────────── writes ──

    /** @return array{row:array,version:int} ; throws BdConflict('exists') */
    public function create(string $resource, array $row, ?string $by = null): array
    {
        $prefix = self::RESOURCES[$resource][1] ?? 'x';

        return $this->locked(function () use ($resource, $row, $prefix, $by) {
            $id = isset($row['id']) && $row['id'] !== '' ? (string) $row['id'] : $prefix.self::rand7();
            if ($this->find($resource, $id, true)) {
                throw new BdConflict('exists');
            }
            // Older Office tabs still post the successor after saving Done.
            if ($resource === 'tasks' && is_string($row['ulangDari'] ?? null) && $row['ulangDari'] !== '') {
                foreach ($this->list('tasks') as $task) {
                    if (($task['ulangDari'] ?? null) === $row['ulangDari']) {
                        return $this->find('tasks', $task['id']);
                    }
                }
            }
            $now = BdState::nowMs();
            $row = ['id' => $id] + $row;
            $row['createdAt'] = $row['createdAt'] ?? $now;
            $row['updatedAt'] = $now;
            if ($resource === 'tasks') {
                $this->prepareRecurringTask($row);
                $row['log'] = self::tambahLog([], $now, $by, 'buat');
            }
            $this->state->writeRow(self::def($resource), $row, $now, RowSync::ms($row['createdAt']), false);
            if ($resource === 'tasks' && ($row['status'] ?? null) === 'Done') {
                $this->createNextOccurrence($row, $now);
            }

            return $this->find($resource, $id);
        });
    }

    /**
     * PUT ($merge=false) replaces the record; PATCH ($merge=true) merges top-level fields.
     *
     * @return array{row:array,version:int}|null null = not found ; throws BdConflict('stale')
     */
    public function update(string $resource, string $id, array $fields, int $base, bool $merge, ?string $by = null): ?array
    {
        return $this->locked(function () use ($resource, $id, $fields, $base, $merge, $by) {
            $cur = $this->find($resource, $id, true);
            if (! $cur) {
                return null;
            }
            if ($cur['version'] !== $base) {
                throw new BdConflict('stale', $cur);
            }
            $row = $merge ? array_replace($cur['row'], $fields) : $fields;
            $row['id'] = $id;
            $row['createdAt'] = $cur['row']['createdAt'] ?? ($row['createdAt'] ?? 0);
            $stamp = max(BdState::nowMs(), $cur['version'] + 1);
            $row['updatedAt'] = $stamp;
            if ($resource === 'tasks') {
                $this->prepareRecurringTask($row, $cur['row']);
                $lama = is_array($cur['row']['log'] ?? null) ? $cur['row']['log'] : [];
                $row['log'] = self::tambahLog($lama, $stamp, $by, 'ubah', self::kolomBerubah($cur['row'], $row));
            }
            $this->state->writeRow(self::def($resource), $row, $stamp, RowSync::ms($row['createdAt']), false);
            if ($resource === 'tasks' && ($row['status'] ?? null) === 'Done' && ($cur['row']['status'] ?? null) !== 'Done') {
                $this->createNextOccurrence($row, $stamp);
            }

            return $this->find($resource, $id);
        });
    }

    /** Fields never listed in a task log entry: stamps and the log itself. */
    private const TANPA_LOG = ['id', 'createdAt', 'updatedAt', 'log', 'pindahKe', 'reviewAt'];

    /** Most entries kept per task; the oldest go first. */
    private const LOG_MAKS = 50;

    /**
     * The task log is server-owned (`log [{at, by, aksi, f?}]`): the body's copy
     * is ignored. `aksi` is buat|ubah|ulang; `f` lists the changed top-level
     * fields. The same person editing again within two minutes merges into the
     * last entry, so a drag or a quick fix-up does not flood the list.
     */
    private static function tambahLog(array $log, int $at, ?string $by, string $aksi, array $f = []): array
    {
        $log = array_values(array_filter($log, 'is_array'));
        if ($aksi === 'ubah' && ! $f) {
            return $log;
        }
        $by = $by !== null && $by !== '' ? mb_substr($by, 0, 80) : null;
        $akhir = end($log);
        if ($aksi === 'ubah' && is_array($akhir) && ($akhir['aksi'] ?? '') === 'ubah'
            && ($akhir['by'] ?? null) === $by && $at - (int) ($akhir['at'] ?? 0) <= 120000) {
            $akhir['at'] = $at;
            $akhir['f'] = array_values(array_unique([...(is_array($akhir['f'] ?? null) ? $akhir['f'] : []), ...$f]));
            $log[count($log) - 1] = $akhir;

            return $log;
        }
        $baru = ['at' => $at, 'by' => $by, 'aksi' => $aksi];
        if ($f) {
            $baru['f'] = $f;
        }
        $log[] = $baru;

        return array_slice($log, -self::LOG_MAKS);
    }

    /** Top-level fields whose value differs between two versions of a task. */
    private static function kolomBerubah(array $lama, array $baru): array
    {
        $out = [];
        foreach (array_unique([...array_keys($lama), ...array_keys($baru)]) as $k) {
            if (in_array($k, self::TANPA_LOG, true)) {
                continue;
            }
            if (json_encode($lama[$k] ?? null) !== json_encode($baru[$k] ?? null)) {
                $out[] = (string) $k;
            }
        }

        return array_slice($out, 0, 20);
    }

    public function startScheduledTasks(): void
    {
        $today = now('Asia/Jakarta')->toDateString();
        $this->locked(function () use ($today) {
            $def = self::def('tasks');
            $table = BdState::table($def['table']);
            $rows = $this->db()->table($table)
                ->where(fn ($query) => $query
                    ->whereIn('status', ['To Do', 'Backlog'])
                    ->where(fn ($dates) => $dates->where('deadline', '<=', $today)->orWhereNull('deadline'))
                    ->orWhere(fn ($open) => $open->where('status', 'Doing')->whereNull('deadline')))
                ->whereRaw("JSON_EXTRACT(data, '$.ulang') IS NOT NULL")
                ->get(['data', 'updated_at']);

            foreach ($rows as $record) {
                $row = json_decode((string) $record->data, true);
                if (! is_array($row) || ! BdUlang::sah($row['ulang'] ?? null)) {
                    continue;
                }
                $this->prepareRecurringTask($row, [], $today);
                $stamp = max(BdState::nowMs(), (int) $record->updated_at + 1);
                $row['updatedAt'] = $stamp;
                $this->state->writeRow($def, $row, $stamp, RowSync::ms($row['createdAt'] ?? 0), false);
            }
        });
    }

    private function prepareRecurringTask(array &$row, array $previous = [], ?string $today = null): void
    {
        if (! BdUlang::sah($row['ulang'] ?? null)) {
            return;
        }

        $today ??= now('Asia/Jakarta')->toDateString();
        if (! self::validDate($row['deadline'] ?? null)) {
            $row['deadline'] = collect([$previous['deadline'] ?? null, $row['start'] ?? null, $today])
                ->first(self::validDate(...));
        }
        if (($row['deadline'] <= $today) && in_array($row['status'] ?? 'To Do', ['To Do', 'Backlog'], true)) {
            $row['status'] = 'Doing';
            unset($row['pindahKe']);
        }
    }

    private static function validDate(mixed $date): bool
    {
        return BdUlang::tglSah($date)
            && checkdate((int) substr($date, 5, 2), (int) substr($date, 8, 2), (int) substr($date, 0, 4));
    }

    private function createNextOccurrence(array $task, int $stamp): void
    {
        $today = now('Asia/Jakarta')->toDateString();
        $tomorrow = (new \DateTimeImmutable($today))->modify('+1 day')->format('Y-m-d');
        $next = BdUlang::deadlineBerikut($task, $tomorrow);
        if ($next === null) {
            return;
        }

        $rows = array_column($this->list('tasks'), null, 'id');
        foreach ($rows as $row) {
            if (($row['ulangDari'] ?? null) === $task['id']) {
                return;
            }
        }

        $count = 0;
        $seen = [];
        for ($row = $task; $row && ! isset($seen[$row['id']]); $row = $rows[$row['ulangDari'] ?? ''] ?? null) {
            $seen[$row['id']] = true;
            $count += 1 + (is_array($row['terlewat'] ?? null) ? count($row['terlewat']) : 0);
        }
        if (BdUlang::seriBerakhir($task, $next, $count)) {
            return;
        }

        $offset = (new \DateTimeImmutable($task['deadline']))->diff(new \DateTimeImmutable($next))->days;
        $shift = static fn (string $date): string => (new \DateTimeImmutable($date))->modify("+$offset days")->format('Y-m-d');
        $successor = array_intersect_key($task, array_flip([
            'name', 'desc', 'div', 'priority', 'important', 'urgent', 'type', 'project',
            'ulang', 'daily', 'tags', 'pic', 'pics', 'jam', 'reviewers',
        ]));
        $successor += [
            'id' => 't'.self::rand7(),
            'status' => 'To Do',
            'deadline' => $next,
            'ulangDari' => $task['id'],
            'progress' => 0,
            'dependsOn' => [],
            'createdAt' => $stamp,
            'updatedAt' => $stamp,
            'log' => self::tambahLog([], $stamp, null, 'ulang'),
        ];
        if (self::validDate($task['start'] ?? null)) {
            $successor['start'] = $shift($task['start']);
        }
        $successor['subtasks'] = [];
        foreach (is_array($task['subtasks'] ?? null) ? $task['subtasks'] : [] as $subtask) {
            if (! is_array($subtask)) {
                continue;
            }
            $step = ['id' => 's'.self::rand7(), 't' => $subtask['t'] ?? '', 'done' => false];
            if (self::validDate($subtask['d'] ?? null)) {
                $step['d'] = $shift($subtask['d']);
            }
            if (! empty($subtask['note'])) {
                $step['note'] = $subtask['note'];
            }
            $successor['subtasks'][] = $step;
        }
        while ($this->find('tasks', $successor['id'])) {
            $successor['id'] = 't'.self::rand7();
        }
        $this->state->writeRow(self::def('tasks'), $successor, $stamp, $stamp, false);
    }

    /** @return bool false = not found ; throws BdConflict('stale') */
    public function delete(string $resource, string $id, int $base): bool
    {
        return $this->locked(function () use ($resource, $id, $base) {
            $cur = $this->find($resource, $id, true);
            if (! $cur) {
                return false;
            }
            if ($cur['version'] !== $base) {
                throw new BdConflict('stale', $cur);
            }
            $this->db()->delete('DELETE FROM `'.BdState::table(self::def($resource)['table']).'` WHERE `'.BdState::idCol().'` = ?', [$id]);

            return true;
        });
    }

    // ───────────────────────────── settings documents ──

    /** @return array{value:mixed,version:string} */
    public function document(string $key): array
    {
        $raw = $this->db()->selectOne('SELECT `v` FROM `'.BdState::table('settings').'` WHERE `k` = ?', [$key])?->v;
        $value = $raw === null ? null : json_decode((string) $raw, true);
        if ($value === null) {
            $value = self::DOCUMENTS[$key] === 'object' ? new \stdClass : [];
        }

        return ['value' => $value, 'version' => substr(sha1((string) $raw), 0, 16)];
    }

    /** @return array{value:mixed,version:string} ; throws BdConflict('stale') */
    public function putDocument(string $key, mixed $value, string $base): array
    {
        return $this->locked(function () use ($key, $value, $base) {
            $cur = $this->document($key);
            if (! hash_equals($cur['version'], $base)) {
                throw new BdConflict('stale', ['value' => $cur['value'], 'version' => $cur['version']]);
            }
            $this->state->putSetting($key, $value);

            return $this->document($key);
        });
    }

    // ───────────────────────────── helpers ──

    private function locked(\Closure $fn): mixed
    {
        return NamedLock::run('bd', 'bd_save', fn () => $this->db()->transaction($fn), 10, BdState::BUSY);
    }

    /** Math.random().toString(36).slice(2,9) — 7 chars of [0-9a-z]. */
    private static function rand7(): string
    {
        $s = '';
        for ($i = 0; $i < 7; $i++) {
            $s .= '0123456789abcdefghijklmnopqrstuvwxyz'[random_int(0, 35)];
        }

        return $s;
    }
}
