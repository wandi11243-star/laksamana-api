<?php

declare(strict_types=1);

namespace App\Modules\Hris\Models;

use App\Core\Models\CoreRecord;

/**
 * Reimbursement claim with its receipt file name. Nominal is whole
 * rupiah. Retried posts replay on (user_id, idempotency_key).
 */
final class HrisKlaim extends CoreRecord
{
    protected $table = 'hris_klaim';

    protected $guarded = [];

    protected function casts(): array
    {
        return parent::casts() + ['nominal' => 'integer', 'tanggal' => 'immutable_date'];
    }
}
