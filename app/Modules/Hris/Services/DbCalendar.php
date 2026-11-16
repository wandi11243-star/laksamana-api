<?php

declare(strict_types=1);

namespace App\Modules\Hris\Services;

use App\Modules\Hris\Models\HrisKalender;

/**
 * isHoliday() is the crew-facing "tanggal merah" (PH earn, holiday lembur), so
 * CUTI_BERSAMA rows are excluded: shift crew work them as normal days. Office
 * staff still get them as days off via HrisCalendarService::list().
 *
 * The real holiday calendar (B2): hris_kalender rows, memoised per request.
 * Replaces NullCalendar in HrisServiceProvider. Flush after every write.
 */
final class DbCalendar implements HrisCalendar
{
    /** @var array<string,true>|null */
    private ?array $map = null;

    public function isHoliday(string $ymd): bool
    {
        if (PunchRules::tglValid($ymd) === '') {
            return false;
        }
        if ($this->map === null) {
            $this->map = [];
            foreach (HrisKalender::query()->where('jenis', '!=', HrisKalender::CUTI_BERSAMA)->get(['tanggal']) as $r) {
                $this->map[$r->tanggal->format('Y-m-d')] = true;
            }
        }

        return isset($this->map[$ymd]);
    }

    public function flush(): void
    {
        $this->map = null;
    }
}
