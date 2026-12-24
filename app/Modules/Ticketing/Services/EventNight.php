<?php

namespace App\Modules\Ticketing\Services;

use App\Modules\Event\Services\EventRecords;
use App\Modules\Event\Services\EventState;
use App\Modules\Reservasi\Services\ReservasiBrowse;

/**
 * A ticketed night closes its floors to table reservations, so one table is
 * never sold twice. Closed: every floor the event's plan has seats on, from
 * three hours before the start (a booking made then would still be sitting at
 * the start) until the end of that day.
 */
class EventNight
{
    /** How long a reserved table is expected to stay, the reservation rules' default. */
    private const DINE_MIN = 180;

    public function __construct(
        private readonly EventState $ems,
    ) {}

    /** @return list<array{event_id:string,title:string,date:string,from:string,floors:list<int>}> */
    public function on(string $date): array
    {
        $out = [];
        foreach ($this->ems->emsRows('events', [], 'start_datetime ASC') as $e) {
            if ($night = $this->of($e, $date)) {
                $out[] = $night;
            }
        }

        return $out;
    }

    /** The closure one event makes; null when it closes nothing (on that date). */
    public function of(array $event, ?string $date = null): ?array
    {
        if (empty($event['is_ticketed']) || in_array($event['status'] ?? '', ['Planning', 'Cancelled'], true)) {
            return null;
        }
        $start = self::start((string) ($event['start_datetime'] ?? ''));
        if (! $start || ($date !== null && $start->format('Y-m-d') !== $date)) {
            return null;
        }
        $floors = [];
        foreach ($this->ems->emsRows('seats', ['event_id' => $event['id']]) as $s) {
            if (($s['kind'] ?? 'seat') === 'seat') {
                $floors[(int) ($s['floor'] ?? 1) ?: 1] = true;
            }
        }
        if (! $floors) {
            return null;
        }
        ksort($floors);
        $minutes = max(0, (int) $start->format('H') * 60 + (int) $start->format('i') - self::DINE_MIN);

        return [
            'event_id' => (string) $event['id'], 'title' => (string) ($event['title'] ?? ''), 'date' => $start->format('Y-m-d'),
            'from' => sprintf('%02d:%02d', intdiv($minutes, 60), $minutes % 60), 'floors' => array_keys($floors),
        ];
    }

    /**
     * Does this reservation sit where the night sells seats? A table whose floor
     * nobody knows (or no table at all) counts only when both floors are sold.
     *
     * @param  array<string,mixed>  $row  a reservation
     */
    public function clashes(array $night, array $row, mixed $layouts): bool
    {
        if (($row['date'] ?? '') !== $night['date'] || in_array($row['status'] ?? '', ['Cancelled', 'No-show', 'Completed'], true)) {
            return false;
        }
        $time = (string) ($row['time'] ?? '');
        if (preg_match('/^(\d{1,2}):(\d{2})/', $time, $m) && sprintf('%02d:%02d', $m[1], $m[2]) < $night['from']) {
            return false;
        }
        $map = ReservasiBrowse::tableFloors(['layouts' => is_array($layouts) ? $layouts : []]);
        foreach (json_decode((string) file_get_contents(resource_path('reservasi/meja-bawaan.json')), true) as $floor => $tables) {
            foreach ($tables as $t) {
                $map[$t] = (int) $floor;
            }
        }
        $all = count(array_intersect($night['floors'], [1, 2])) === 2;
        $tables = array_filter(array_map('trim', explode(',', (string) ($row['table'] ?? ''))), fn ($t) => $t !== '');
        if (! $tables) {
            return $all;
        }
        foreach ($tables as $t) {
            $floor = $map[$t] ?? 0;
            if ($floor ? in_array($floor, $night['floors'], true) : $all) {
                return true;
            }
        }

        return false;
    }

    /** An ISO value carries its own offset; a bare one is WIB. Read in WIB. */
    private static function start(string $value): ?\DateTimeImmutable
    {
        $wib = new \DateTimeZone('Asia/Jakarta');
        try {
            return $value === '' ? null : (new \DateTimeImmutable($value, $wib))->setTimezone($wib);
        } catch (\Exception) {
            return null;
        }
    }
}
