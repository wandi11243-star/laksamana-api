<?php

namespace App\Modules\Event\Services;

use Carbon\CarbonImmutable;
use Throwable;

/**
 * Upcoming events whose date has passed become "Event Done" on their own
 * (owner request, Dec 2026). An event is over at its end_datetime, or — when
 * it has none — at the end of its start day (WIB). Only `Upcoming` moves:
 * a plan (Planning / Prospect / Approval) that slipped past its date is a
 * decision for people, not for a clock.
 *
 * Runs every 5 minutes from routes/console.php; idempotent. Each change is a
 * normal versioned update inside the ems_save lock, marked `autoDone`.
 */
class EventSelesaiOtomatis
{
    public function __construct(private readonly EventRecords $records) {}

    /** @return int events moved to Event Done */
    public function jalankan(?CarbonImmutable $kini = null): int
    {
        $kini ??= CarbonImmutable::now('Asia/Jakarta');

        return $this->records->write(function () use ($kini) {
            $n = 0;
            foreach ($this->records->list('events', ['status' => 'Upcoming']) as $baris) {
                $e = $baris['record'];
                if (($e['status'] ?? '') !== 'Upcoming' || empty($e['id'])) {
                    continue;
                }
                $selesai = self::selesaiPada($e);
                if ($selesai === null || $kini->lt($selesai)) {
                    continue;
                }
                $this->records->updateUnlocked('events', (string) $e['id'], [
                    'status' => 'Event Done',
                    'statusAt' => EventRecords::nowMs(),
                    'autoDone' => true,
                ], $baris['version'], true);
                $n++;
            }

            return $n;
        });
    }

    /** When the event is over (WIB), or null when it has no usable date. */
    public static function selesaiPada(array $e): ?CarbonImmutable
    {
        try {
            if (! empty($e['end_datetime'])) {
                return CarbonImmutable::parse((string) $e['end_datetime'], 'Asia/Jakarta')->setTimezone('Asia/Jakarta');
            }
            if (! empty($e['start_datetime'])) {
                return CarbonImmutable::parse((string) $e['start_datetime'], 'Asia/Jakarta')->setTimezone('Asia/Jakarta')->endOfDay();
            }
        } catch (Throwable) {
            return null;
        }

        return null;
    }
}
