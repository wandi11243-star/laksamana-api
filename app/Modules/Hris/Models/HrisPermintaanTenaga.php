<?php

declare(strict_types=1);

namespace App\Modules\Hris\Models;

use App\Core\Models\CoreRecord;

/**
 * Manpower request from a division head or HR; approval creates a draft vacancy.
 */
final class HrisPermintaanTenaga extends CoreRecord
{
    protected $table = 'hris_permintaan_tenaga';

    protected $guarded = [];

    protected function casts(): array
    {
        return parent::casts() + ['dibutuhkan_tgl' => 'immutable_date'];
    }
}
