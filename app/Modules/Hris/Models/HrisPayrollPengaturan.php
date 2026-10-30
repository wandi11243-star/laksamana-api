<?php

declare(strict_types=1);

namespace App\Modules\Hris\Models;

use App\Core\Models\CoreRecord;

/**
 * Versioned payroll settings document (UMP, payroll calendar, …).
 * Only one row per versi; the service reads the latest.
 */
final class HrisPayrollPengaturan extends CoreRecord
{
    protected $table = 'hris_payroll_pengaturan';

    protected $guarded = [];

    protected function casts(): array
    {
        return parent::casts() + ['versi' => 'integer', 'isi' => 'array'];
    }
}
