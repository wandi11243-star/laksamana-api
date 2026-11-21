<?php

declare(strict_types=1);

namespace App\Modules\Hris\Models;

use App\Core\Models\CoreRecord;

/**
 * One consent answer given on the career website: the exact text shown, its
 * version, the choice, the server time and the hash of the CV it covered.
 * Append-only: a new CV or a new answer is a new row.
 */
final class HrisKarirPersetujuan extends CoreRecord
{
    protected $table = 'hris_karir_persetujuan';

    protected $guarded = [];

    protected function casts(): array
    {
        return parent::casts() + ['setuju' => 'boolean', 'versi' => 'integer', 'waktu' => 'integer'];
    }
}
