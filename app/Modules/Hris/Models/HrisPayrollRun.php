<?php

declare(strict_types=1);

namespace App\Modules\Hris\Models;

use App\Core\Models\CoreRecord;

/**
 * One payroll run per month: DRAF → REVIEW → TERKUNCI. The draft
 * fingerprint (sidik_draf) tells a re-draft from unchanged inputs.
 */
final class HrisPayrollRun extends CoreRecord
{
    protected $table = 'hris_payroll_run';

    protected $guarded = [];

    protected function casts(): array
    {
        return parent::casts() + ['setuju_finance' => 'boolean', 'masukan' => 'array'];
    }
}
