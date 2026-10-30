<?php

declare(strict_types=1);

namespace App\Modules\Hris\Models;

use App\Core\Models\CoreRecord;

/**
 * One salary structure per user: base pay plus allowance rows, each
 * carrying its own tax/BPJS flags. Money is whole rupiah.
 */
final class HrisGajiStruktur extends CoreRecord
{
    protected $table = 'hris_gaji_struktur';

    protected $guarded = [];

    protected function casts(): array
    {
        return parent::casts() + [
            'pokok' => 'integer', 'tunjangan' => 'array', 'probation' => 'boolean',
        ];
    }
}
