<?php

declare(strict_types=1);

namespace App\Modules\Hris\Models;

use App\Core\Models\CoreRecord;

/**
 * A signed payroll correction targeting a future run month. Multiple rows
 * per (bulan, user_id) sum up; the target draft folds them into rapel.
 */
final class HrisPayrollRapel extends CoreRecord
{
    protected $table = 'hris_payroll_rapel';

    protected $guarded = [];

    protected function casts(): array
    {
        return parent::casts() + ['selisih' => 'integer'];
    }
}
