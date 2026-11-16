<?php

declare(strict_types=1);

namespace App\Modules\Hris\Models;

use App\Core\Models\CoreRecord;
use Illuminate\Database\Eloquent\Builder;

/**
 * One contract period of a Karyawan (F13). Never hard-deleted: a wrong row
 * is cancelled (dibatalkan_at) and stays in the history.
 */
final class HrisKontrak extends CoreRecord
{
    public const JENIS = ['PROBATION', 'PKWT', 'PKWTT', 'MAGANG'];

    public const KEPUTUSAN = ['DIPERPANJANG', 'DIANGKAT', 'DIAKHIRI'];

    protected $table = 'hris_kontrak';

    protected $guarded = [];

    protected function casts(): array
    {
        return parent::casts() + [
            'mulai' => 'immutable_date',
            'akhir' => 'immutable_date',
            'diputus_at' => 'immutable_datetime',
            'dibatalkan_at' => 'immutable_datetime',
            'berkas_ukuran' => 'integer',
        ];
    }

    /** Rows that still count (not cancelled). */
    public static function berlaku(string $userId): Builder
    {
        return self::query()->where('user_id', $userId)->whereNull('dibatalkan_at');
    }

    /** True when the person has at least one non-cancelled row. */
    public static function adaUntuk(string $userId): bool
    {
        return self::berlaku($userId)->exists();
    }

    /** The current contract: latest non-cancelled row with mulai <= $today (WIB date). */
    public static function aktifUntuk(string $userId, string $today): ?self
    {
        return self::berlaku($userId)->where('mulai', '<=', $today)
            ->orderByDesc('mulai')->orderByDesc('created_at')->orderByDesc('id')->first();
    }
}
