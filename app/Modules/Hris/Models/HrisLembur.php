<?php

declare(strict_types=1);

namespace App\Modules\Hris\Models;

use App\Core\Models\CoreRecord;

/**
 * Overtime filing: DIAJUKAN → DISETUJUI_KEPALA → DISETUJUI_HR (or DITOLAK).
 * Retried posts replay on (user_id, idempotency_key).
 */
final class HrisLembur extends CoreRecord
{
    protected $table = 'hris_lembur';

    protected $guarded = [];

    protected function casts(): array
    {
        return parent::casts() + [
            'tanggal' => 'immutable_date', 'jam' => 'float', 'pra_setuju' => 'boolean', 'dispensasi' => 'boolean',
        ];
    }
}
