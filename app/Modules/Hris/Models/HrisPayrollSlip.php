<?php

declare(strict_types=1);

namespace App\Modules\Hris\Models;

use App\Core\Models\CoreRecord;

/**
 * Frozen per-user payslip snapshot of a run. Written once at lock and
 * never updated — one row per (run_id, user_id).
 */
final class HrisPayrollSlip extends CoreRecord
{
    protected $table = 'hris_payroll_slip';

    protected $guarded = [];

    protected function casts(): array
    {
        return parent::casts() + ['isi' => 'array'];
    }
}
