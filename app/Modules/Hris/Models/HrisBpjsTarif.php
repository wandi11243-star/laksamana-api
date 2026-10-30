<?php

declare(strict_types=1);

namespace App\Modules\Hris\Models;

use App\Core\Models\CoreRecord;

/**
 * Yearly BPJS contribution rate rows: one row per tahun, the rate
 * table itself lives in baris.
 */
final class HrisBpjsTarif extends CoreRecord
{
    protected $table = 'hris_bpjs_tarif';

    protected $guarded = [];

    protected function casts(): array
    {
        return parent::casts() + ['tahun' => 'integer', 'baris' => 'array'];
    }
}
