<?php

declare(strict_types=1);

namespace App\Modules\Hris\Models;

use App\Core\Models\CoreRecord;

/**
 * A salary change starting in one month: base pay plus allowance rows, in the
 * same shape as HrisGajiStruktur. Money is whole rupiah.
 */
final class HrisGajiPerubahan extends CoreRecord
{
    protected $table = 'hris_gaji_perubahan';

    protected $guarded = [];

    protected function casts(): array
    {
        return parent::casts() + ['pokok' => 'integer', 'tunjangan' => 'array'];
    }
}
