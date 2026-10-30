<?php

declare(strict_types=1);

namespace App\Modules\Hris\Models;

use App\Core\Models\CoreRecord;

/**
 * Yearly PPh-21 TER bracket rows (DJP): one row per tahun, the rate
 * table itself lives in baris.
 */
final class HrisPajakTer extends CoreRecord
{
    protected $table = 'hris_pajak_ter';

    protected $guarded = [];

    protected function casts(): array
    {
        return parent::casts() + ['tahun' => 'integer', 'baris' => 'array'];
    }
}
