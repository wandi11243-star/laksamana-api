<?php

declare(strict_types=1);

namespace App\Modules\Hris\Models;

use App\Core\Models\CoreRecord;
use Illuminate\Database\Eloquent\Builder;

/**
 * One approval delegation (F12): `wakil_user_id` may decide the Kepala step
 * of `divisi` for the crew of that Divisi from `mulai` to `sampai` (WIB,
 * inclusive), representing `kepala_user_id`. Never hard-deleted: cancelling
 * sets dibatalkan_at.
 */
final class HrisDelegasi extends CoreRecord
{
    public const MAKS_HARI = 60;

    /** Bumped on every save so per-request caches keyed on it never serve a stale window. */
    public static int $rev = 0;

    protected $table = 'hris_delegasi';

    protected static function booted(): void
    {
        parent::booted();
        self::saved(function (): void {
            self::$rev++;
        });
    }

    protected $guarded = [];

    protected function casts(): array
    {
        return parent::casts() + [
            'mulai' => 'immutable_date',
            'sampai' => 'immutable_date',
            'dibatalkan_at' => 'immutable_datetime',
        ];
    }

    /** Rows that still count (not cancelled). */
    public static function berlaku(): Builder
    {
        return self::query()->whereNull('dibatalkan_at');
    }

    /** Non-cancelled rows whose window covers $today (WIB date). */
    public static function aktif(string $today): Builder
    {
        return self::berlaku()->where('mulai', '<=', $today)->where('sampai', '>=', $today);
    }
}
