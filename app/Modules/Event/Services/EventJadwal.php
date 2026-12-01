<?php

namespace App\Modules\Event\Services;

use App\Support\Modules;
use App\Support\RowSync;

/**
 * Talent schedule helpers for the roster screen (v1 only):
 *
 *   - the `jamTalent` settings document (default talent hours per category and
 *     per talent): canonical shape + validation
 *   - POST /event/schedules/batch: many create/update/delete operations on
 *     schedules in ONE ems_save lock and ONE transaction (all or nothing), with
 *     per-row version checks and a server-side double-booking check.
 *
 * The per-row writes are EventRecords' unlocked helpers, so a batch stamps,
 * merges and versions rows exactly like the single-record endpoints.
 */
class EventJadwal
{
    public const MAX_OPS = 300;

    private const RESOURCE = 'schedules';

    /** Keys whose change can create a double booking. */
    private const CLASH_KEYS = ['talent_id', 'date', 'start_time', 'end_time', 'status'];

    private const TIME_RE = '/^([01]\d|2[0-3]):[0-5]\d$/';

    public function __construct(private readonly EventRecords $records) {}

    // ───────────────────────────── jamTalent document ──

    /**
     * The document with both maps as JSON OBJECTS. json_decode(assoc) turns `{}`
     * into `[]` and a map with keys "0","1" into a list, so the maps are cast
     * to objects here; the stored JSON and the version hash always agree.
     */
    public static function canonJamTalent(mixed $v): array
    {
        $v = self::asMap($v);

        return [
            'kategori' => (object) self::asMap($v['kategori'] ?? null),
            'talent' => (object) self::asMap($v['talent'] ?? null),
        ];
    }

    private static function asMap(mixed $x): array
    {
        return is_object($x) ? (array) $x : (is_array($x) ? $x : []);
    }

    /**
     * Validate a PUT value and return it in canonical form.
     *
     * @return array{value: array, errors: list<string>}
     */
    public static function validateJamTalent(mixed $value): array
    {
        $errors = [];
        if (! is_array($value) || ($value !== [] && array_is_list($value))) {
            return ['value' => self::canonJamTalent(null), 'errors' => ['value: must be an object {kategori, talent}']];
        }
        $kategori = [];
        $talent = [];

        $kat = $value['kategori'] ?? [];
        if (! is_array($kat) || ($kat !== [] && array_is_list($kat))) {
            $errors[] = 'kategori: must be an object (category => list of slots)';
        } else {
            foreach ($kat as $name => $slots) {
                $name = (string) $name;
                if ($name === '' || mb_strlen($name) > 100) {
                    $errors[] = 'kategori: category names must be 1-100 characters';

                    continue;
                }
                if (! is_array($slots) || ! array_is_list($slots)) {
                    $errors[] = "kategori.$name: must be a list of slots";

                    continue;
                }
                $out = [];
                $ids = [];
                foreach ($slots as $i => $slot) {
                    $p = "kategori.$name[$i]";
                    $n = count($errors);
                    $norm = self::validateSlot($slot, $p, $errors);
                    if (count($errors) === $n && $norm !== null) {
                        if (isset($ids[$norm['id']])) {
                            $errors[] = "$p.id: duplicate slot id in this category";

                            continue;
                        }
                        $ids[$norm['id']] = true;
                        $out[] = $norm;
                    }
                }
                $kategori[$name] = $out;
            }
        }

        $tal = $value['talent'] ?? [];
        if (! is_array($tal) || ($tal !== [] && array_is_list($tal))) {
            $errors[] = 'talent: must be an object (talent_id => {mulai, selesai})';
        } else {
            foreach ($tal as $tid => $hours) {
                $tid = (string) $tid;
                $p = "talent.$tid";
                if ($tid === '' || mb_strlen($tid) > 64) {
                    $errors[] = 'talent: talent ids must be 1-64 characters';

                    continue;
                }
                if (! is_array($hours) || ($hours !== [] && array_is_list($hours))) {
                    $errors[] = "$p: must be an object {mulai, selesai}";

                    continue;
                }
                $n = count($errors);
                $range = self::validateRange($hours, $p, $errors);
                if (count($errors) === $n && $range !== null) {
                    $talent[$tid] = $range;
                }
            }
        }

        return ['value' => ['kategori' => (object) $kategori, 'talent' => (object) $talent], 'errors' => $errors];
    }

    /** @return array{mulai:string, selesai:string}|null */
    private static function validateRange(array $o, string $p, array &$errors): ?array
    {
        $ok = true;
        foreach (['mulai', 'selesai'] as $k) {
            if (! is_string($o[$k] ?? null) || ! preg_match(self::TIME_RE, $o[$k])) {
                $errors[] = "$p.$k: must be HH:MM (24h)";
                $ok = false;
            }
        }
        if ($ok && $o['mulai'] >= $o['selesai']) {
            $errors[] = "$p: mulai must be earlier than selesai";
            $ok = false;
        }

        return $ok ? ['mulai' => $o['mulai'], 'selesai' => $o['selesai']] : null;
    }

    private static function validateSlot(mixed $slot, string $p, array &$errors): ?array
    {
        if (! is_array($slot) || ($slot !== [] && array_is_list($slot))) {
            $errors[] = "$p: must be an object";

            return null;
        }
        $ok = true;
        if (! is_string($slot['id'] ?? null) || trim($slot['id']) === '' || strlen($slot['id']) > 64) {
            $errors[] = "$p.id: must be a non-empty string of at most 64 characters";
            $ok = false;
        }
        if (! is_string($slot['nama'] ?? null) || trim($slot['nama']) === '' || mb_strlen($slot['nama']) > 100) {
            $errors[] = "$p.nama: must be a non-empty string of at most 100 characters";
            $ok = false;
        }
        if (! is_bool($slot['bawaan'] ?? null)) {
            $errors[] = "$p.bawaan: must be true or false";
            $ok = false;
        }
        $hari = $slot['hari'] ?? null;
        if (! is_array($hari) || ! array_is_list($hari)) {
            $errors[] = "$p.hari: must be a list of integers 0-6 (0 = Monday, [] = every day)";
            $ok = false;
        } else {
            foreach ($hari as $h) {
                if (! is_int($h) || $h < 0 || $h > 6) {
                    $errors[] = "$p.hari: must be a list of integers 0-6 (0 = Monday, [] = every day)";
                    $ok = false;
                    break;
                }
            }
        }
        $range = self::validateRange($slot, $p, $errors);
        if (! $ok || $range === null) {
            return null;
        }
        $hari = array_values(array_unique($hari));
        sort($hari);

        return ['id' => $slot['id'], 'nama' => $slot['nama'], 'mulai' => $range['mulai'], 'selesai' => $range['selesai'],
            'hari' => $hari, 'bawaan' => $slot['bawaan']];
    }

    // ───────────────────────────── jadwalOff document ──

    /** Most entries a single day may carry (categories × slots). */
    private const OFF_MAX_PER_DAY = 100;

    /** The days-off map as a JSON OBJECT, also when empty (see canonJamTalent). */
    public static function canonJadwalOff(mixed $v): object
    {
        return (object) self::asMap($v);
    }

    /**
     * Validate a PUT value of jadwalOff (owner request, Dec 2026): a category —
     * or one of its jamTalent slots — needs no talent that day, so the
     * dashboard's "jadwal belum diisi" warning skips it. Days with no entry
     * are dropped; duplicates (same category + slot) keep the last reason.
     *
     * @return array{value: object, errors: list<string>}
     */
    /**
     * Partner database: a list of at most 1000 {id, nama, …} rows. Every field
     * is a string (max 2000 chars); id and nama are required, ids unique.
     *
     * @return array{value: list<array<string,string>>, errors: list<string>}
     */
    public static function validateMitra(mixed $value): array
    {
        if (! is_array($value) || ! array_is_list($value)) {
            return ['value' => [], 'errors' => ['value: must be a list of partners']];
        }
        if (count($value) > 1000) {
            return ['value' => [], 'errors' => ['value: at most 1000 partners']];
        }
        $errors = [];
        $out = [];
        $ids = [];
        $keys = ['id', 'nama', 'pic', 'wa', 'email', 'bidang', 'alamat', 'catatan'];
        foreach ($value as $i => $row) {
            if (! is_array($row) || array_is_list($row) && $row !== []) {
                $errors[] = "value[$i]: must be an object";

                continue;
            }
            $clean = [];
            foreach ($keys as $k) {
                $v = $row[$k] ?? '';
                if (! is_string($v) && ! is_int($v) && ! is_float($v)) {
                    $errors[] = "value[$i].$k: must be a string";
                    $v = '';
                }
                $v = trim((string) $v);
                if (mb_strlen($v) > 2000) {
                    $errors[] = "value[$i].$k: at most 2000 characters";
                }
                $clean[$k] = $v;
            }
            if ($clean['id'] === '' || $clean['nama'] === '') {
                $errors[] = "value[$i]: id and nama are required";
            } elseif (isset($ids[$clean['id']])) {
                $errors[] = "value[$i].id: duplicate";
            }
            $ids[$clean['id']] = true;
            $out[] = $clean;
        }

        return ['value' => $out, 'errors' => $errors];
    }

    public static function validateJadwalOff(mixed $value): array
    {
        $errors = [];
        if (! is_array($value) || ($value !== [] && array_is_list($value))) {
            return ['value' => self::canonJadwalOff(null), 'errors' => ['value: must be an object (date => list of {kategori, slot, alasan})']];
        }
        $out = [];
        foreach ($value as $tgl => $daftar) {
            $tgl = (string) $tgl;
            if (! preg_match('/^\d{4}-\d{2}-\d{2}$/', $tgl) || ! checkdate((int) substr($tgl, 5, 2), (int) substr($tgl, 8, 2), (int) substr($tgl, 0, 4))) {
                $errors[] = "$tgl: keys must be dates YYYY-MM-DD";

                continue;
            }
            if (! is_array($daftar) || ! array_is_list($daftar) || count($daftar) > self::OFF_MAX_PER_DAY) {
                $errors[] = "$tgl: must be a list of at most ".self::OFF_MAX_PER_DAY.' entries';

                continue;
            }
            $hari = [];
            foreach ($daftar as $i => $o) {
                $p = "{$tgl}[$i]";
                if (! is_array($o) || ($o !== [] && array_is_list($o))) {
                    $errors[] = "$p: must be an object {kategori, slot, alasan}";

                    continue;
                }
                $kat = $o['kategori'] ?? null;
                $slot = $o['slot'] ?? '';
                $alasan = $o['alasan'] ?? '';
                if (! is_string($kat) || trim($kat) === '' || mb_strlen($kat) > 100) {
                    $errors[] = "$p.kategori: must be a non-empty string of at most 100 characters";

                    continue;
                }
                if (! is_string($slot) || strlen($slot) > 64) {
                    $errors[] = "$p.slot: must be a slot id (at most 64 characters) or '' for the whole day";

                    continue;
                }
                if (! is_string($alasan) || mb_strlen($alasan) > 200) {
                    $errors[] = "$p.alasan: must be a string of at most 200 characters";

                    continue;
                }
                $hari[trim($kat).'|'.$slot] = ['kategori' => trim($kat), 'slot' => $slot, 'alasan' => trim($alasan)];
            }
            if ($hari) {
                $out[$tgl] = array_values($hari);
            }
        }
        ksort($out);

        return ['value' => (object) $out, 'errors' => $errors];
    }

    // ───────────────────────────── schedule batch ──

    /**
     * @param  array  $body  decoded JSON object: {create?, update?, delete?}
     * @param  array{id:string,name:string}  $by  the acting user
     * @return array{data: array, versions: array<string,int>}
     *
     * @throws JadwalError
     */
    public function batch(array $body, array $by): array
    {
        $baris = [];
        $create = $this->list($body, 'create');
        $update = $this->list($body, 'update');
        $delete = $this->list($body, 'delete');
        $total = count($create) + count($update) + count($delete);
        if ($total < 1 || $total > self::MAX_OPS) {
            throw new JadwalError('validation_failed', 'Send between 1 and '.self::MAX_OPS.' operations in total.', 422);
        }

        // Shape checks (no database yet): every problem is collected.
        $seen = [];
        $mark = function (string $op, int $i, mixed $id) use (&$seen, &$baris): void {
            if (! is_string($id) || $id === '') {
                return;
            }
            if (isset($seen[$id])) {
                $baris[] = self::bar($i, $op, "duplicate id in this request (also used by {$seen[$id]})");
            } else {
                $seen[$id] = $op;
            }
        };
        foreach ($create as $i => $rec) {
            if (! self::isObject($rec)) {
                $baris[] = self::bar($i, 'create', 'must be an object');

                continue;
            }
            if (array_key_exists('id', $rec) && (! is_string($rec['id']) || trim($rec['id']) === '' || strlen($rec['id']) > 64)) {
                $baris[] = self::bar($i, 'create', 'id must be a non-empty string of at most 64 characters');

                continue;
            }
            foreach (self::rowErrors($rec, true) as $why) {
                $baris[] = self::bar($i, 'create', $why);
            }
            $mark('create', $i, $rec['id'] ?? null);
        }
        foreach ($update as $i => $item) {
            if (! self::isObject($item) || ! is_string($item['id'] ?? null) || trim($item['id']) === '') {
                $baris[] = self::bar($i, 'update', 'must be {id, version, fields}');

                continue;
            }
            if (self::version($item['version'] ?? null) === null) {
                $baris[] = self::bar($i, 'update', 'version must be the integer version the client last saw');
            }
            $fields = $item['fields'] ?? null;
            if (! is_array($fields) || ($fields !== [] && array_is_list($fields))) {
                $baris[] = self::bar($i, 'update', 'fields must be an object');
            } else {
                if (isset($fields['id']) && (string) $fields['id'] !== $item['id']) {
                    $baris[] = self::bar($i, 'update', 'fields.id cannot change the id');
                }
                foreach (self::rowErrors($fields, false) as $why) {
                    $baris[] = self::bar($i, 'update', $why);
                }
            }
            $mark('update', $i, $item['id']);
        }
        foreach ($delete as $i => $item) {
            if (! self::isObject($item) || ! is_string($item['id'] ?? null) || trim($item['id']) === '') {
                $baris[] = self::bar($i, 'delete', 'must be {id, version}');

                continue;
            }
            if (self::version($item['version'] ?? null) === null) {
                $baris[] = self::bar($i, 'delete', 'version must be the integer version the client last saw');
            }
            $mark('delete', $i, $item['id']);
        }
        if ($baris) {
            throw self::invalid($baris);
        }

        return $this->records->write(fn () => $this->apply($create, $update, $delete, $by));
    }

    /** Runs inside ems_save + a transaction: any throw rolls everything back. */
    private function apply(array $create, array $update, array $delete, array $by): array
    {
        $def = EventRecords::def(self::RESOURCE);
        $baris = [];
        $versions = [];
        $updated = [];
        $created = [];
        $deleted = [];
        $touched = []; // id => true: rows whose booking must be re-checked

        foreach ($update as $i => $item) {
            $id = $item['id'];
            $fields = $item['fields'];
            unset($fields['id'], $fields['createdAt'], $fields['created'], $fields['createdBy'], $fields['createdById'], $fields['updatedAt']);
            $cur = $this->records->find(self::RESOURCE, $id);
            if (! $cur) {
                throw new JadwalError('not_found', "Schedule $id was not found.", 404, ['id' => $id, 'index' => $i, 'operation' => 'update']);
            }
            $base = self::version($item['version']);
            if ($cur['version'] !== $base) {
                throw self::stale($id, $cur['record']);
            }
            $next = array_replace($cur['record'], $fields);
            // Only keys the request sets are checked, so an old odd row can still be
            // edited in other fields. A time key makes start < end a requirement.
            if (array_key_exists('start_time', $fields) || array_key_exists('end_time', $fields)) {
                foreach (self::orderErrors($next) as $why) {
                    $baris[] = self::bar($i, 'update', $why);
                }
            }
            if ($baris) {
                continue;
            }
            $changed = false;
            foreach (self::CLASH_KEYS as $k) {
                if ((string) ($cur['record'][$k] ?? '') !== (string) ($next[$k] ?? '')) {
                    $changed = true;
                }
            }
            $row = $this->guard(fn () => $this->records->updateUnlocked(self::RESOURCE, $id, $fields, $base, true), $id);
            $updated[] = $row['record'];
            $versions[$id] = $row['version'];
            if ($changed) {
                $touched[$id] = $row['record'];
            }
        }
        if ($baris) {
            throw self::invalid($baris);
        }

        foreach ($delete as $i => $item) {
            $id = $item['id'];
            $ok = $this->guard(fn () => $this->records->deleteUnlocked(self::RESOURCE, $id, self::version($item['version'])), $id);
            if (! $ok) {
                throw new JadwalError('not_found', "Schedule $id was not found.", 404, ['id' => $id, 'index' => $i, 'operation' => 'delete']);
            }
            $deleted[] = $id;
        }

        foreach ($create as $rec) {
            $row = $this->guard(fn () => $this->records->createUnlocked(self::RESOURCE, $rec, $by), (string) ($rec['id'] ?? ''));
            $created[] = $row['record'];
            $versions[(string) $row['record']['id']] = $row['version'];
            $touched[(string) $row['record']['id']] = $row['record'];
        }

        $bentrok = $this->bentrok($def, $touched);
        if ($bentrok) {
            throw new JadwalError('jadwal_bentrok', 'Some schedules overlap another schedule of the same talent on the same date.', 409, ['bentrok' => $bentrok]);
        }

        return ['data' => ['created' => $created, 'updated' => $updated, 'deleted' => $deleted], 'versions' => $versions];
    }

    /**
     * Double booking among the rows this request created or changed. Every
     * operation is already applied inside the transaction, so one query per
     * touched row sees both stored rows and the rest of the request.
     *
     * @param  array<string,array>  $touched  id => final record
     * @return list<array>
     */
    private function bentrok(array $def, array $touched): array
    {
        $db = Modules::db('event');
        $idCol = $def['id'];
        $out = [];
        $pairs = [];
        foreach ($touched as $id => $rec) {
            $talent = (string) ($rec['talent_id'] ?? '');
            $date = (string) ($rec['date'] ?? '');
            $a0 = substr((string) ($rec['start_time'] ?? ''), 0, 5);
            $a1 = substr((string) ($rec['end_time'] ?? ''), 0, 5);
            if (strcasecmp((string) ($rec['status'] ?? ''), 'Cancelled') === 0 || ! self::isHm($a0) || ! self::isHm($a1)) {
                continue;
            }
            $rows = $db->select(
                "SELECT `$idCol` AS rid, start_time, end_time FROM `{$def['table']}` WHERE talent_id = ? AND tanggal = ? AND `$idCol` <> ? AND (status IS NULL OR status <> 'Cancelled') ORDER BY start_time, `$idCol`",
                [$talent, $date, (string) $id]
            );
            foreach ($rows as $o) {
                $b0 = substr((string) $o->start_time, 0, 5);
                $b1 = substr((string) $o->end_time, 0, 5);
                if (! self::isHm($b0) || ! self::isHm($b1) || ! ($a0 < $b1 && $b0 < $a1)) {
                    continue;
                }
                $rid = (string) $o->rid;
                $key = $id < $rid ? "$id|$rid" : "$rid|$id";
                if (isset($touched[$rid]) && isset($pairs[$key])) {
                    continue; // both rows are in the request: report the pair once
                }
                $pairs[$key] = true;
                $out[] = ['id' => (string) $id, 'talent_id' => $talent, 'date' => $date, 'start_time' => $a0, 'end_time' => $a1,
                    'dengan' => ['id' => $rid, 'start_time' => $b0, 'end_time' => $b1]];
            }
        }

        return $out;
    }

    /** Turn the record helpers' EventConflict into the batch's own error, naming the row. */
    private function guard(\Closure $fn, string $id): mixed
    {
        try {
            return $fn();
        } catch (EventConflict $e) {
            if ($e->getMessage() === 'stale') {
                throw self::stale($id, $e->current);
            }
            if ($e->getMessage() === 'exists') {
                throw new JadwalError('already_exists', 'A schedule with this id already exists.', 409, ['id' => $id]);
            }
            throw $e;
        }
    }

    // ───────────────────────────── helpers ──

    private function list(array $body, string $key): array
    {
        $v = $body[$key] ?? [];
        if ($v === null) {
            return [];
        }
        if (! is_array($v) || ! array_is_list($v)) {
            throw new JadwalError('validation_failed', "$key must be a list.", 422);
        }

        return $v;
    }

    private static function isObject(mixed $x): bool
    {
        return is_array($x) && ($x === [] || ! array_is_list($x));
    }

    private static function isHm(string $s): bool
    {
        return (bool) preg_match('/^\d\d:\d\d$/', $s);
    }

    /** int or digit string -> int, else null. */
    private static function version(mixed $v): ?int
    {
        if (is_int($v) && $v >= 0) {
            return $v;
        }

        return is_string($v) && ctype_digit($v) ? (int) $v : null;
    }

    private static function bar(int $index, string $operation, string $reason): array
    {
        return ['index' => $index, 'operation' => $operation, 'reason' => $reason];
    }

    private static function invalid(array $baris): JadwalError
    {
        return new JadwalError('validation_failed', 'Some operations are invalid. Nothing was saved.', 422, ['baris' => $baris]);
    }

    private static function stale(string $id, mixed $current): JadwalError
    {
        return new JadwalError('version_conflict', 'The record was changed elsewhere. Reload it and apply your change again.', 409,
            ['id' => $id, 'current' => $current]);
    }

    /**
     * Reasons a row (create: all four keys required; update: only the keys present) is wrong.
     * Start < end is checked here only when BOTH times are in the same array.
     *
     * @return list<string>
     */
    private static function rowErrors(array $r, bool $full): array
    {
        $e = [];
        if (($full || array_key_exists('talent_id', $r)) && (! is_string($r['talent_id'] ?? null) || trim($r['talent_id']) === '')) {
            $e[] = 'talent_id must be a non-empty string';
        }
        if ($full || array_key_exists('date', $r)) {
            $d = $r['date'] ?? null;
            if (! is_string($d) || RowSync::tanggal($d) !== $d || ! checkdate((int) substr($d, 5, 2), (int) substr($d, 8, 2), (int) substr($d, 0, 4))) {
                $e[] = 'date must be a real date YYYY-MM-DD';
            }
        }
        foreach (['start_time', 'end_time'] as $k) {
            if (($full || array_key_exists($k, $r)) && (! is_string($r[$k] ?? null) || ! preg_match(self::TIME_RE, $r[$k]))) {
                $e[] = "$k must be HH:MM (24h)";
            }
        }
        if (! $e && isset($r['start_time'], $r['end_time']) && $r['start_time'] >= $r['end_time']) {
            $e[] = 'start_time must be earlier than end_time';
        }

        return $e;
    }

    /** start < end on the merged row, comparing the first 5 characters (the DB may hold HH:MM:SS). */
    private static function orderErrors(array $next): array
    {
        $a = substr((string) ($next['start_time'] ?? ''), 0, 5);
        $b = substr((string) ($next['end_time'] ?? ''), 0, 5);
        if (! self::isHm($a) || ! self::isHm($b)) {
            return ['start_time and end_time must both be HH:MM'];
        }

        return $a >= $b ? ['start_time must be earlier than end_time'] : [];
    }
}
