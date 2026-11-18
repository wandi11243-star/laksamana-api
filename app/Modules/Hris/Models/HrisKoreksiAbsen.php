<?php

declare(strict_types=1);

namespace App\Modules\Hris\Models;

use App\Core\Models\CoreRecord;
use Illuminate\Database\Eloquent\Builder;

/**
 * One crew member's attendance correction for a past work date: a missing
 * MASUK or PULANG with the requested clock time and reason.
 * MENUNGGU -> DISETUJUI / DITOLAK / DIBATALKAN. The punch row is written
 * only when the head (or fallback HR) approves.
 */
final class HrisKoreksiAbsen extends CoreRecord
{
    public const MENUNGGU = 'MENUNGGU';

    public const DISETUJUI = 'DISETUJUI';

    public const DITOLAK = 'DITOLAK';

    public const DIBATALKAN = 'DIBATALKAN';

    protected $table = 'hris_koreksi_absen';

    protected $fillable = [
        'user_id',
        'user_ulid',
        'tanggal_kerja',
        'arah',
        'blok',
        'jam',
        'alasan',
        'status',
        'diajukan_oleh',
        'diajukan_at',
        'diputus_oleh_id',
        'diputus_oleh',
        'diputus_at',
        'catatan',
        'idempotency_key',
    ];

    /** Staff rows only: Pekerja Harian corrections (`user_id` dw:<id>) live in the DW queue. */
    public function scopeStaf(Builder $q): void
    {
        $q->where('user_id', 'not like', 'dw:%');
    }

    protected function casts(): array
    {
        return parent::casts() + [
            'tanggal_kerja' => 'immutable_date',
            'diajukan_at' => 'integer',
            'diputus_at' => 'integer',
        ];
    }
}
