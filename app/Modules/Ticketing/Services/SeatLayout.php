<?php

namespace App\Modules\Ticketing\Services;

use App\Modules\Event\Services\EventRecords;
use App\Modules\Event\Services\EventSchema;
use App\Modules\Event\Services\EventState;
use App\Support\Modules;
use App\Support\RowSync;

/**
 * The floor plan of a ticketed event: laying one from a template, editing it,
 * and keeping it as a template for the next event.
 *
 * A template is a copy. Applying it writes new seat rows for one event, so
 * editing an event never changes a template or another event. Saved templates
 * live in one EMS settings row (no new table); the house plan ships as a file.
 *
 * Writes run under the box office's `tix` lock, so a seat cannot be sold while
 * it is being removed.
 */
class SeatLayout
{
    public const HOUSE = 'house';

    private const SETTING = 'ticketTemplates';

    private const MAX_TEMPLATES = 20;

    private const GEOMETRY = ['x', 'y', 'w', 'h'];

    /** A table's furniture in the 3D view, picked by the crew; '' = the screen decides from the name. */
    private const FURNITURE = ['jenis_meja', 'jenis_kursi'];

    /**
     * A table taken out of use for a while: '1' on the table. Its seats stay in
     * the plan with their numbers, so no new seat takes one of them, but they are
     * locked and marked, and nobody sees or sells them until the table is
     * switched on again. The mark says how to give a seat back: '1' was locked
     * by the switch and comes back free, 'kunci' was already locked by the crew
     * and stays locked.
     */
    public const OFF = 'nonaktif';

    public const OFF_SEAT = 'nonaktif_meja';

    public const OFF_REASON = 'Meja nonaktif';

    /** The Lantai 2 tables of the screen's "Pasang meja Reguler", which take the place of the chairs only drawn there. */
    private const REGULAR_TABLE = '/^(5[1-5]|6[1-9]|7[1-5]|8[1-7])$/';

    /** Chairs older house plans had at the two glass tables of Lantai 1, which have two each now: number => table. */
    private const RETIRED = ['209' => 'KC 1', '210' => 'KC 1', '257' => 'KC 2', '258' => 'KC 2'];

    /** A chair further than this from its table's edge has lost it. */
    private const NEAR = 60;

    /** Is this seat row hidden because its table is switched off? */
    public static function off(array $seat): bool
    {
        return in_array($seat[self::OFF_SEAT] ?? '', ['1', 'kunci'], true);
    }

    /** A table sent with `nonaktif` takes it; one sent without (an older screen) keeps what it had. */
    private static function switchedOff(array $o, ?array $was): bool
    {
        return array_key_exists(self::OFF, $o) ? (bool) $o[self::OFF] : ($was[self::OFF] ?? '') === '1';
    }

    public function __construct(
        private readonly EventState $ems,
        private readonly EventRecords $records,
        private readonly BoxOffice $box,
    ) {}

    /** Changes whenever the drawing changes; a booking or a lock leaves it alone. */
    public static function version(array $seats): string
    {
        $rows = array_map(fn ($s) => [
            $s['id'], $s['kind'] ?? 'seat', $s['shape'] ?? '', (string) ($s['table_no'] ?? $s['seat_no'] ?? ''), $s['meja'] ?? '',
            $s['zone'] ?? '', (string) ($s['floor'] ?? '1'), $s['ticket_class_id'] ?? '',
            (float) ($s['x'] ?? 0), (float) ($s['y'] ?? 0), (float) ($s['w'] ?? 44), (float) ($s['h'] ?? 44),
        ], $seats);
        // added only when picked, so the version of a plan without furniture does not change
        foreach (array_values($seats) as $i => $s) {
            foreach ([...self::FURNITURE, self::OFF] as $k) {
                if (($s[$k] ?? '') !== '') {
                    $rows[$i][] = "$k:{$s[$k]}";
                }
            }
        }
        sort($rows);

        return substr(sha1((string) json_encode($rows)), 0, 16);
    }

    // ───────────────────────────── editing one event ──

    /**
     * The whole plan as the editor left it: a row with an id is updated, one
     * without is new, a seat that is gone is deleted. A seat that is booked,
     * sold or locked keeps its number, class and floor, and cannot be deleted;
     * it may move.
     *
     * @param  list<array<string,mixed>>  $objects
     * @return array{added:int,changed:int,removed:int,version:string}
     */
    public function save(string $eventId, string $version, array $objects, array $by): array
    {
        $this->box->requirePlanner($by);

        return $this->box->atomic(fn () => $this->records->write(function () use ($eventId, $version, $objects, $by) {
            $this->box->event($eventId);
            $old = array_column($this->ems->emsRows('seats', ['event_id' => $eventId]), null, 'id');
            if ($old === []) {
                throw new BoxOfficeError('Event ini belum punya denah.', 'no_layout', 409);
            }
            if (! hash_equals(self::version(array_values($old)), $version)) {
                throw new BoxOfficeError('Denah sudah diubah orang lain. Muat ulang lalu ulangi perubahannya.', 'stale_layout', 409);
            }
            $classes = array_column($this->ems->emsRows('ticketClasses', ['event_id' => $eventId]), null, 'id');
            $taken = $this->taken($eventId, $old);

            $kept = [];
            foreach ($objects as $o) {
                $id = (string) ($o['id'] ?? '');
                if ($id !== '' && (! isset($old[$id]) || isset($kept[$id]))) {
                    throw new BoxOfficeError('Denah berisi benda yang tidak dikenal. Muat ulang lalu coba lagi.', 'unknown_object');
                }
                if ($id !== '') {
                    $kept[$id] = true;
                }
            }
            $removed = array_diff_key($old, $kept);
            // a seat locked only because its table is switched off holds nobody
            $blocked = array_values(array_filter(array_intersect_key($removed, $taken), fn ($s) => ($s[self::OFF_SEAT] ?? '') !== '1'));
            if ($blocked) {
                $names = implode(', ', array_map(fn ($s) => (string) ($s['table_no'] ?? $s['seat_no'] ?? ''), array_slice($blocked, 0, 8)));
                throw new BoxOfficeError("Kursi $names sudah dipesan atau dikunci, tidak bisa dihapus.", 'seat_in_use', 409);
            }
            $tables = array_flip(array_map(fn ($o) => $o['floor'].'|'.trim($o['meja'] ?? ''), $objects));
            foreach (array_diff_key($this->box->extraTables($eventId, array_values($old)), $tables) as $e) {
                throw new BoxOfficeError($e['table'].' masih punya kursi ekstra atas nama '.$e['name'].'. Ganti meja kursi ekstranya dulu di pesanannya.', 'seat_in_use', 409);
            }
            $this->checkNumbers($objects, $old);

            // tables switched off in this plan, by floor and name; one with a guest on it stays on
            $off = [];
            foreach ($objects as $o) {
                if ($o['kind'] === 'table' && self::switchedOff($o, $old[(string) ($o['id'] ?? '')] ?? null)) {
                    $off[$o['floor'].'|'.trim($o['label'])] = trim($o['label']);
                }
            }
            $busy = [];
            foreach ($objects as $o) {
                $id = (string) ($o['id'] ?? '');
                $table = $o['floor'].'|'.trim($o['meja'] ?? '');
                // a seat the crew locked by hand is not an order: it may be switched off with its table
                if ($o['kind'] === 'seat' && isset($off[$table], $taken[$id]) && ! self::off($old[$id]) && ($old[$id]['status'] ?? '') !== 'Locked') {
                    $busy[$off[$table]] = true;
                }
            }
            foreach (array_intersect_key($this->box->extraTables($eventId, array_values($old)), $off) as $k => $e) {
                $busy[$off[$k]] = true;
            }
            if ($busy) {
                $names = implode(', ', array_slice(array_keys($busy), 0, 5));
                throw new BoxOfficeError("Meja $names masih ada pesanan, tidak bisa dinonaktifkan.", 'seat_in_use', 409);
            }

            $writes = [];
            foreach ($objects as $o) {
                $id = (string) ($o['id'] ?? '');
                $was = $id === '' ? null : $old[$id];
                $isSeat = $o['kind'] === 'seat';
                $classId = (string) ($o['class_id'] ?? '');
                // a table or an area carries no class on the screen: it keeps the one it has
                if (! $isSeat && $classId === '') {
                    $classId = (string) ($was['ticket_class_id'] ?? '');
                }
                $class = $classes[$classId] ?? null;
                // the old office's plans carry other kinds and no class: only what is new or changed is judged
                if ($isSeat && ($was === null || $classId !== (string) ($was['ticket_class_id'] ?? '')) && (! $class || empty($class['is_seated']))) {
                    throw new BoxOfficeError('Setiap kursi harus punya kelas tiket berkursi.', 'no_class');
                }
                if ($was && ($was['kind'] ?? 'seat') !== $o['kind']) {
                    throw new BoxOfficeError('Jenis benda di denah tidak bisa ditukar.', 'unknown_object');
                }
                $label = trim($o['label']);
                if ($was && isset($taken[$id])
                    && ($label !== (string) ($was['table_no'] ?? $was['seat_no'] ?? '')
                        || $classId !== (string) ($was['ticket_class_id'] ?? '')
                        || (string) $o['floor'] !== (string) ($was['floor'] ?? '1'))) {
                    throw new BoxOfficeError('Kursi '.($was['table_no'] ?? '').' sudah dipesan atau dikunci: nomor, kelas, dan lantainya tidak bisa diubah.', 'seat_in_use', 409);
                }
                $next = [
                    'event_id' => $eventId, 'kind' => $o['kind'], 'shape' => $o['shape'] ?? 'rect',
                    'table_no' => $label, 'seat_no' => $label, 'meja' => trim($o['meja'] ?? ''), 'zone' => trim($o['area'] ?? ''),
                    'floor' => (string) $o['floor'], 'ticket_class_id' => $classId,
                    'x' => round($o['x']), 'y' => round($o['y']), 'w' => round($o['w']), 'h' => round($o['h']),
                    'capacity' => (int) ($o['capacity'] ?? $was['capacity'] ?? ($isSeat ? 1 : 0)),
                ];
                if ($class) {
                    $next['tier'] = $class['name'];
                }
                // sent empty it is cleared (and arrives as null); not sent at all it is kept
                foreach ($o['kind'] === 'table' ? self::FURNITURE : [] as $k) {
                    $next[$k] = (string) (array_key_exists($k, $o) ? $o[$k] : ($was[$k] ?? ''));
                }
                if ($o['kind'] === 'table') {
                    $next[self::OFF] = isset($off[$o['floor'].'|'.$label]) ? '1' : '';
                }
                if ($isSeat) {
                    $tableOff = isset($off[$o['floor'].'|'.$next['meja']]);
                    if ($tableOff && ! ($was && self::off($was))) {
                        $next += ($was && ($was['status'] ?? '') === 'Locked')
                            ? [self::OFF_SEAT => 'kunci']
                            : ['status' => 'Locked', 'lock_reason' => self::OFF_REASON, self::OFF_SEAT => '1'];
                    } elseif (! $tableOff && $was && self::off($was)) {
                        $next += $was[self::OFF_SEAT] === '1'
                            ? ['status' => 'Available', 'lock_reason' => '', self::OFF_SEAT => '']
                            : [self::OFF_SEAT => ''];
                    }
                }
                if ($was === null) {
                    $writes[] = [null, $next + ['status' => 'Available', 'tier' => '']];
                } elseif (self::differs($was, $next)) {
                    $writes[] = [$id, $next];
                }
            }

            foreach (array_keys($removed) as $id) {
                $this->records->deleteUnlocked('seats', (string) $id, $this->records->find('seats', (string) $id)['version']);
            }
            $added = $changed = 0;
            foreach ($writes as [$id, $data]) {
                if ($id === null) {
                    $this->records->createUnlocked('seats', $data, $by);
                    $added++;
                } else {
                    $this->records->updateUnlocked('seats', $id, $data, $this->records->find('seats', $id)['version'], true);
                    $changed++;
                }
            }
            $this->syncQuota($eventId, array_keys($classes), $by);

            return [
                'added' => $added, 'changed' => $changed, 'removed' => count($removed),
                'version' => self::version($this->ems->emsRows('seats', ['event_id' => $eventId])),
            ];
        }));
    }

    /**
     * Bring a plan laid from the house plan up to date. Seats and tables are
     * found by floor and number: they take its position, table and area, and the
     * missing ones are added. Signs and loose chairs become the house plan's.
     * A numbered seat is never removed or renumbered, so no order is touched.
     * Without $version nothing is written: the answer is only the summary.
     *
     * @return array{moved:int,added:int,removed:int,removed_tables:list<string>,version:string,applied:bool}
     */
    public function refresh(string $eventId, ?string $version, array $by): array
    {
        $this->box->requirePlanner($by);

        return $this->box->atomic(fn () => $this->records->write(function () use ($eventId, $version, $by) {
            $this->box->event($eventId);
            $seats = $this->ems->emsRows('seats', ['event_id' => $eventId]);
            if (! $seats) {
                throw new BoxOfficeError('Event ini belum punya denah.', 'no_layout', 409);
            }
            $current = self::version($seats);
            if ($version !== null && ! hash_equals($current, $version)) {
                throw new BoxOfficeError('Denah sudah diubah orang lain. Muat ulang lalu ulangi.', 'stale_layout', 409);
            }

            // a seat or a table is its number; a sign is exactly what and where it is
            $key = fn (string $floor, string $kind, array $o, string $label) => $kind === 'area'
                ? implode('|', [$floor, $kind, $o['shape'] ?? 'rect', $label, (int) ($o['x'] ?? 0), (int) ($o['y'] ?? 0), (int) ($o['w'] ?? 0), (int) ($o['h'] ?? 0)])
                : $floor.'|'.$kind.'|'.mb_strtolower(trim($label));
            // real Regular tables on Lantai 2: the chairs and strips drawn for them do not come back
            $regular = false;
            $off = [];
            foreach ($seats as $s) {
                if (($s['kind'] ?? '') === 'table') {
                    $regular = $regular || self::isRegular((string) ($s['floor'] ?? '1'), (string) ($s['table_no'] ?? ''));
                    if (($s[self::OFF] ?? '') === '1') {
                        $off[($s['floor'] ?? '1').'|'.($s['table_no'] ?? '')] = true;
                    }
                }
            }
            $house = [];
            foreach ($this->house()['objects'] as $o) {
                if ($regular && $o['floor'] === '2' && self::drawnOnly($o)) {
                    continue;
                }
                $house[$key((string) $o['floor'], $o['kind'], $o, (string) $o['label'])][] = $o;
            }

            $moves = $drops = $tables = $seated = $loose = $classes = $own = [];
            $taken = $this->taken($eventId, array_column($seats, null, 'id'));
            $numbered = $found = 0;
            foreach ($seats as $s) {
                $kind = (string) ($s['kind'] ?? 'seat');
                $floor = (string) ($s['floor'] ?? '1');
                $label = (string) ($s['table_no'] ?? $s['seat_no'] ?? '');
                $k = $key($floor, $kind, $s, $label);
                $o = empty($house[$k]) ? null : array_shift($house[$k]);
                $meja = (string) ($s['meja'] ?? '');
                if ($kind === 'seat' && $o === null && self::isRegular($floor, $meja)) {
                    // not of the house plan, so it says nothing about where this plan came from
                    $seated[$floor.'|'.$meja] = true;

                    continue;
                }
                if ($kind === 'seat') {
                    $numbered++;
                    if ($o === null && $floor === '1' && (self::RETIRED[$label] ?? null) === $meja && ! isset($taken[$s['id']])) {
                        $drops[] = (string) $s['id'];

                        continue;
                    }
                    if ($o === null && $meja !== '') {
                        $own[] = $s;
                    }
                    $classes[$floor][] = (string) ($s['ticket_class_id'] ?? '');
                    $found += $o === null ? 0 : 1;
                    $meja = $o === null ? $meja : (string) $o['meja'];
                    $seated[$floor.'|'.$meja] = true;
                }
                if ($o === null) {
                    if ($kind !== 'seat') {
                        $loose[] = [(string) $s['id'], $kind, $floor, $label];
                    }
                } elseif ($kind !== 'area') {
                    $next = ['x' => $o['x'], 'y' => $o['y'], 'w' => $o['w'], 'h' => $o['h'], 'zone' => $o['area']];
                    if ($kind === 'seat') {
                        $next['meja'] = $o['meja'];
                    }
                    if (self::differs($s, $next)) {
                        $moves[(string) $s['id']] = $next;
                    }
                }
            }
            // a plan of another making shares a few numbers by chance: moving those would scramble it
            if ($numbered === 0 || $found < $numbered * 0.8) {
                throw new BoxOfficeError('Denah event ini bukan dari denah bawaan, jadi tidak bisa diperbarui otomatis.', 'not_house', 409);
            }
            $moves += self::follow($own, $seats, $moves);
            // a table the house plan no longer draws stays only while a seat still belongs to it
            foreach ($loose as [$id, $kind, $floor, $label]) {
                // the Regular tables stay without one too: Regular is sold by quota, they only stand there
                if ($kind === 'table' && (isset($seated[$floor.'|'.$label]) || self::isRegular($floor, $label))) {
                    continue;
                }
                $drops[] = $id;
                if ($kind === 'table') {
                    $tables[] = $label;
                }
            }
            // a new seat joins the class most seats of its floor have; a floor without seats is left alone
            $classOf = [];
            foreach ($classes as $floor => $ids) {
                $count = array_count_values($ids);
                arsort($count);
                $classOf[$floor] = (string) array_key_first($count);
            }
            $adds = array_values(array_filter(array_merge(...array_values($house)), fn ($o) => isset($classOf[$o['floor']])));

            $apply = $version !== null && ($moves || $drops || $adds);
            if ($apply) {
                foreach ($moves as $id => $next) {
                    $this->records->updateUnlocked('seats', (string) $id, $next, $this->records->find('seats', (string) $id)['version'], true);
                }
                foreach ($drops as $id) {
                    $this->records->deleteUnlocked('seats', $id, $this->records->find('seats', $id)['version']);
                }
                $byId = array_column($this->ems->emsRows('ticketClasses', ['event_id' => $eventId]), null, 'id');
                $off += self::offTables($adds);
                foreach ($adds as $o) {
                    $classId = $o['kind'] === 'area' ? '' : $classOf[$o['floor']];
                    $this->records->createUnlocked('seats', self::row($eventId, $o, $classId, (string) ($byId[$classId]['name'] ?? ''), $off), $by);
                }
                $this->syncQuota($eventId, array_keys($byId), $by);
                $current = self::version($this->ems->emsRows('seats', ['event_id' => $eventId]));
            }
            sort($tables, SORT_NATURAL);

            return ['moved' => count($moves), 'added' => count($adds), 'removed' => count($drops),
                'removed_tables' => $tables, 'version' => $current, 'applied' => $apply];
        }));
    }

    // ───────────────────────────── templates ──

    /** @return list<array<string,mixed>> */
    public function templates(): array
    {
        return array_map(fn ($t) => [
            'id' => $t['id'], 'name' => $t['name'], 'created' => $t['created'] ?? null, 'by' => $t['by'] ?? '',
            'seats' => count(array_filter($t['objects'], fn ($o) => $o['kind'] === 'seat')),
            'tables' => count(array_filter($t['objects'], fn ($o) => $o['kind'] === 'table')),
            'floors' => array_values(array_unique(array_column($t['objects'], 'floor'))),
            'builtin' => $t['id'] === self::HOUSE,
        ], [$this->house(), ...$this->saved()]);
    }

    /** Keep this event's plan (no prices, no bookings, no locks) for later events. */
    public function saveTemplate(string $eventId, string $name, array $by): array
    {
        $this->box->requirePlanner($by);

        return $this->records->write(function () use ($eventId, $name, $by) {
            $this->box->event($eventId);
            $seats = $this->ems->emsRows('seats', ['event_id' => $eventId]);
            if (! $seats) {
                throw new BoxOfficeError('Event ini belum punya denah.', 'no_layout', 409);
            }
            $saved = $this->saved();
            foreach ($saved as $t) {
                if (mb_strtolower($t['name']) === mb_strtolower($name)) {
                    throw new BoxOfficeError('Nama template itu sudah dipakai.', 'name_taken', 409);
                }
            }
            if (count($saved) >= self::MAX_TEMPLATES) {
                throw new BoxOfficeError('Template sudah '.self::MAX_TEMPLATES.'. Hapus yang tidak dipakai dulu.', 'too_many', 409);
            }
            $classes = array_column($this->ems->emsRows('ticketClasses', ['event_id' => $eventId]), null, 'id');
            $template = [
                'id' => TicketShop::uid('tpl'), 'name' => $name, 'created' => gmdate('Y-m-d\TH:i:s\Z'), 'by' => $by['name'],
                'objects' => array_map(fn ($s) => [
                    'kind' => $s['kind'] ?? 'seat', 'shape' => $s['shape'] ?? 'rect',
                    'label' => (string) ($s['table_no'] ?? $s['seat_no'] ?? ''), 'meja' => $s['meja'] ?? '',
                    'area' => $s['zone'] ?? '', 'floor' => (string) ($s['floor'] ?? '1'),
                    'x' => $s['x'] ?? 0, 'y' => $s['y'] ?? 0, 'w' => $s['w'] ?? 44, 'h' => $s['h'] ?? 44,
                    'capacity' => $s['capacity'] ?? 0,
                    ...array_filter(array_intersect_key($s, array_flip([...self::FURNITURE, self::OFF]))),
                    'kelas' => $classes[$s['ticket_class_id'] ?? '']['name'] ?? (string) ($s['tier'] ?? ''),
                ], $seats),
                'standing' => array_values(array_map(
                    fn ($c) => ['name' => $c['name'], 'quota' => (int) $c['quota']],
                    array_filter($classes, fn ($c) => empty($c['is_seated'])),
                )),
            ];
            $this->store([...$saved, $template]);

            return ['id' => $template['id'], 'name' => $name];
        });
    }

    public function deleteTemplate(string $id, array $by): array
    {
        $this->box->requirePlanner($by);

        return $this->records->write(function () use ($id) {
            $saved = $this->saved();
            $left = array_values(array_filter($saved, fn ($t) => $t['id'] !== $id));
            if (count($left) === count($saved)) {
                throw new BoxOfficeError('Template tidak ditemukan.', 'not_found', 404);
            }
            $this->store($left);

            return ['id' => $id];
        });
    }

    /**
     * Lay a template on an event. `replace` swaps a plan that is already there,
     * only while not one of its seats is booked, sold or locked.
     */
    public function apply(string $eventId, string $templateId, bool $replace, array $by): array
    {
        $this->box->requirePlanner($by);
        $template = collect([$this->house(), ...$this->saved()])->firstWhere('id', $templateId);
        if (! $template) {
            throw new BoxOfficeError('Template tidak ditemukan.', 'not_found', 404);
        }

        return $this->box->atomic(fn () => $this->records->write(function () use ($eventId, $template, $replace, $by) {
            $this->box->event($eventId);
            $old = array_column($this->ems->emsRows('seats', ['event_id' => $eventId]), null, 'id');
            if ($old && ! $replace) {
                throw new BoxOfficeError('Event ini sudah punya denah.', 'layout_exists', 409);
            }
            // a seat locked only because its table is switched off holds nobody
            $free = array_map(fn ($s) => ($s[self::OFF_SEAT] ?? '') === '1' ? ['status' => 'Available'] + $s : $s, $old);
            if ($this->taken($eventId, $free)) {
                throw new BoxOfficeError('Sudah ada kursi yang dipesan atau dikunci. Denah tidak bisa diganti, ubah saja yang perlu.', 'seat_in_use', 409);
            }
            foreach (array_keys($old) as $id) {
                $this->records->deleteUnlocked('seats', (string) $id, $this->records->find('seats', (string) $id)['version']);
            }

            $rows = $this->ems->emsRows('ticketClasses', ['event_id' => $eventId]);
            $have = array_column($rows, 'id', 'name');
            $count = array_count_values(array_column(array_filter($template['objects'], fn ($o) => $o['kind'] === 'seat'), 'kelas'));
            // prices stay 0 until the crew sets them; standing classes are sold by quota
            $wanted = [
                ...array_map(fn ($name, $n) => [(string) $name, $n, true], array_keys($count), $count),
                ...array_map(fn ($s) => [$s['name'], $s['quota'], false], $template['standing'] ?? []),
            ];
            foreach ($wanted as [$name, $quota, $seated]) {
                if ($name === '') {
                    continue;
                }
                // "Reguler+" of an older setup is the same class as "Regular+": keep it and its price
                foreach (isset($have[$name]) ? [] : $rows as $c) {
                    if (BoxOffice::category((string) $c['name']) === BoxOffice::category($name) && ! empty($c['is_seated']) === $seated) {
                        $have[$name] = $c['id'];
                        break;
                    }
                }
                $have[$name] ??= $this->records->createUnlocked('ticket-classes', [
                    'event_id' => $eventId, 'name' => $name, 'price' => 0, 'quota' => $quota, 'sold' => 0,
                    'is_seated' => $seated, 'benefit' => $name, 'description' => '',
                ], $by)['record']['id'];
            }

            $n = 0;
            $off = self::offTables($template['objects']);
            foreach ($template['objects'] as $o) {
                $this->records->createUnlocked('seats', self::row($eventId, $o, $have[$o['kelas']] ?? '', $o['kelas'], $off), $by);
                $n += $o['kind'] === 'seat' ? 1 : 0;
            }
            $used = array_values(array_intersect_key($have, array_flip(array_column($wanted, 0))));
            if ($replace) {
                $this->dropEmptyClasses($eventId, $rows, $used);
            }
            $this->syncQuota($eventId, $used, $by);

            return ['event_id' => $eventId, 'seats' => $n];
        }));
    }

    // ───────────────────────────── internals ──

    private static function isRegular(string $floor, string $table): bool
    {
        return $floor === '2' && preg_match(self::REGULAR_TABLE, trim($table)) === 1;
    }

    /**
     * Seats the house plan does not know go along with their table; one that
     * lost its table in an earlier update gets the clearest spot around it.
     *
     * @param  list<array<string,mixed>>  $own
     * @param  list<array<string,mixed>>  $seats
     * @param  array<string,array<string,mixed>>  $moves
     * @return array<string,array{x:float,y:float}>
     */
    private static function follow(array $own, array $seats, array $moves): array
    {
        $box = fn (array $s) => array_map(floatval(...), [$s['x'] ?? 0, $s['y'] ?? 0, $s['w'] ?? 44, $s['h'] ?? 44]);
        $tables = $others = [];
        $ids = array_flip(array_column($own, 'id'));
        foreach ($seats as $s) {
            $now = ($moves[(string) $s['id']] ?? []) + $s;
            if (($s['kind'] ?? 'seat') === 'table') {
                $tables[($s['floor'] ?? '1').'|'.trim((string) ($s['table_no'] ?? ''))] = [$box($s), $box($now)];
            } elseif (($s['kind'] ?? 'seat') === 'seat' && ! isset($ids[$s['id']])) {
                $others[$s['floor'] ?? '1'][] = $box($now);
            }
        }
        $out = [];
        foreach ($own as $s) {
            $floor = (string) ($s['floor'] ?? '1');
            [$from, $to] = $tables[$floor.'|'.trim((string) $s['meja'])] ?? [null, null];
            [$x, $y, $w, $h] = $box($s);
            if ($to !== null) {
                $x += $to[0] + $to[2] / 2 - $from[0] - $from[2] / 2;
                $y += $to[1] + $to[3] / 2 - $from[1] - $from[3] / 2;
                $gap = hypot(max($to[0] - $x - $w, 0, $x - $to[0] - $to[2]), max($to[1] - $y - $h, 0, $y - $to[1] - $to[3]));
                if ($gap > self::NEAR) {
                    [$left, $midX, $right] = [$to[0] - $w - 10, $to[0] + ($to[2] - $w) / 2, $to[0] + $to[2] + 10];
                    [$top, $midY, $foot] = [$to[1] - $h - 10, $to[1] + ($to[3] - $h) / 2, $to[1] + $to[3] + 10];
                    $best = -1.0;
                    foreach ([[$right, $midY], [$left, $midY], [$midX, $top], [$midX, $foot], [$right, $top], [$left, $top], [$right, $foot], [$left, $foot]] as [$a, $b]) {
                        $clear = min([1e6, ...array_map(fn ($k) => hypot($k[0] - $a, $k[1] - $b), $others[$floor] ?? [])]);
                        if ($clear > $best) {
                            [$best, $x, $y] = [$clear, $a, $b];
                        }
                    }
                }
            }
            $others[$floor][] = [$x, $y, $w, $h];
            $next = ['x' => max(0, round($x)), 'y' => max(0, round($y))];
            if (self::differs($s, $next)) {
                $out[(string) $s['id']] = $next;
            }
        }

        return $out;
    }

    /** A chair, or the strip for its tables, that the house plan only draws. */
    private static function drawnOnly(array $o): bool
    {
        return $o['kind'] === 'area' && (($o['shape'] ?? '') === 'chair' || mb_strtoupper(trim((string) $o['label'])) === 'REGULER');
    }

    /** @return array<string,true> the tables of a template that start switched off, by floor and name */
    private static function offTables(array $objects): array
    {
        $off = [];
        foreach ($objects as $o) {
            if ($o['kind'] === 'table' && ! empty($o[self::OFF])) {
                $off[$o['floor'].'|'.$o['label']] = true;
            }
        }

        return $off;
    }

    /**
     * A template object as a new seat row of one event; $off = the tables switched off.
     *
     * @param  array<string,true>  $off
     */
    private static function row(string $eventId, array $o, string $classId, string $tier, array $off = []): array
    {
        $seatOff = $o['kind'] === 'seat' && isset($off[$o['floor'].'|'.$o['meja']]);

        return [
            'event_id' => $eventId, 'ticket_class_id' => $classId, 'tier' => $tier,
            'floor' => $o['floor'], 'zone' => $o['area'], 'kind' => $o['kind'], 'shape' => $o['shape'],
            'x' => $o['x'], 'y' => $o['y'], 'w' => $o['w'], 'h' => $o['h'], 'capacity' => $o['capacity'],
            // the old office and the shop label an object by table_no
            'table_no' => $o['label'], 'seat_no' => $o['label'], 'meja' => $o['meja'], 'status' => 'Available',
            ...array_filter(array_intersect_key($o, array_flip(self::FURNITURE))),
            ...($o['kind'] === 'table' && ! empty($o[self::OFF]) ? [self::OFF => '1'] : []),
            ...($seatOff ? ['status' => 'Locked', 'lock_reason' => self::OFF_REASON, self::OFF_SEAT => '1'] : []),
        ];
    }

    /** Classes of the replaced plan that nothing was ever sold or ordered in. */
    private function dropEmptyClasses(string $eventId, array $rows, array $used): void
    {
        $ordered = [];
        foreach ($this->ems->emsRows('orders', ['event_id' => $eventId]) as $o) {
            foreach ($o['items'] ?? [] as $it) {
                $ordered[(string) ($it['class_id'] ?? '')] = true;
            }
        }
        foreach ($rows as $c) {
            if (! in_array($c['id'], $used, true) && (int) ($c['sold'] ?? 0) === 0 && ! isset($ordered[$c['id']])) {
                $this->records->deleteUnlocked('ticket-classes', (string) $c['id'], $this->records->find('ticket-classes', (string) $c['id'])['version']);
            }
        }
    }

    /** The house plan of resources/ticketing/denah.json in template form. VIP 1–3 in the glass room start switched off (owner, 30 Dec 2026). */
    private function house(): array
    {
        $floors = json_decode((string) file_get_contents(resource_path('ticketing/denah.json')), true);
        $objects = [];
        foreach ($floors as $f) {
            foreach ($f['objek'] as $o) {
                $objects[] = $o + ['meja' => '', 'area' => '', 'capacity' => 0, 'floor' => $f['floor'], 'kelas' => $f['kelas']];
            }
        }

        return ['id' => self::HOUSE, 'name' => 'Denah bawaan', 'objects' => $objects, 'standing' => [['name' => 'Regular', 'quota' => 200]]];
    }

    /** @return list<array<string,mixed>> */
    private function saved(): array
    {
        return array_values((array) $this->ems->setting(self::SETTING, []));
    }

    private function store(array $templates): void
    {
        RowSync::putSetting(Modules::db('event'), self::SETTING, $templates, EventSchema::table('settings'), EventSchema::onCore());
    }

    /** @return array<string,true> seat ids that are booked, sold or locked */
    private function taken(string $eventId, array $seats): array
    {
        $taken = [];
        foreach ($seats as $id => $s) {
            if (in_array($s['status'] ?? '', ['Sold', 'Locked'], true)) {
                $taken[$id] = true;
            }
        }
        foreach ($this->ems->emsColumns('tickets', ['seat_id', 'status'], ['seat_id' => ['notNull' => true]]) as $t) {
            if ($t->status !== 'Cancelled' && isset($seats[$t->seat_id])) {
                $taken[$t->seat_id] = true;
            }
        }
        foreach (Modules::db('ticketing')->select('SELECT seat_id FROM `'.TicketSchema::table('seat_holds').'` WHERE event_id = ?', [$eventId]) as $h) {
            $taken[$h->seat_id] = true;
        }

        return $taken;
    }

    /** A number names one seat on a floor, and a table name one table; only what is new or renamed is judged. */
    private function checkNumbers(array $objects, array $old): void
    {
        $count = [];
        $key = fn ($o) => $o['kind'].'|'.$o['floor'].'|'.mb_strtolower(trim($o['label']));
        foreach ($objects as $o) {
            $count[$key($o)] = ($count[$key($o)] ?? 0) + 1;
        }
        foreach ($objects as $o) {
            if (! in_array($o['kind'], ['seat', 'table'], true) || $count[$key($o)] < 2) {
                continue;
            }
            $was = $old[$o['id'] ?? ''] ?? null;
            if (! $was || trim($o['label']) !== (string) ($was['table_no'] ?? $was['seat_no'] ?? '') || (string) $o['floor'] !== (string) ($was['floor'] ?? '1')) {
                $what = $o['kind'] === 'seat' ? 'Kursi' : 'Meja';
                throw new BoxOfficeError("$what {$o['label']} di Lantai {$o['floor']} dipakai dua kali.", 'duplicate_number');
            }
        }
    }

    private static function differs(array $was, array $next): bool
    {
        foreach ($next as $k => $v) {
            $a = $was[$k] ?? match ($k) {
                // the same defaults the plan is read with, so an untouched object stays untouched
                'kind' => 'seat', 'floor' => '1', 'shape' => 'rect', 'w', 'h' => 44, 'x', 'y' => 0, 'meja', 'zone', 'ticket_class_id', 'tier', 'jenis_meja', 'jenis_kursi', self::OFF, self::OFF_SEAT, 'lock_reason' => '', default => null,
            };
            if (in_array($k, self::GEOMETRY, true) ? (float) ($a ?? 0) !== (float) $v : (string) $a !== (string) $v) {
                // a capacity or a seat_no the old office never wrote is not a change
                if (! (in_array($k, ['capacity', 'seat_no'], true) && $a === null)) {
                    return true;
                }
            }
        }

        return false;
    }

    /** A seated class sells exactly the seats drawn for it. */
    private function syncQuota(string $eventId, array $classIds, array $by): void
    {
        $count = [];
        foreach ($this->ems->emsRows('seats', ['event_id' => $eventId]) as $s) {
            // the seats of a table switched off are not for sale
            if (($s['kind'] ?? 'seat') === 'seat' && ! self::off($s)) {
                $count[$s['ticket_class_id'] ?? ''] = ($count[$s['ticket_class_id'] ?? ''] ?? 0) + 1;
            }
        }
        foreach ($classIds as $cid) {
            $found = $this->records->find('ticket-classes', (string) $cid);
            if (! $found || empty($found['record']['is_seated'])) {
                continue;
            }
            $quota = max($count[$cid] ?? 0, (int) ($found['record']['sold'] ?? 0) - (int) ($found['record']['left'] ?? 0));
            if ((int) ($found['record']['quota'] ?? 0) !== $quota) {
                $this->records->updateUnlocked('ticket-classes', (string) $cid, ['quota' => $quota], $found['version'], true);
            }
        }
    }
}
