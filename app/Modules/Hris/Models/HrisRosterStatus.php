<?php

declare(strict_types=1);

namespace App\Modules\Hris\Models;

use App\Core\Models\CoreRecord;

final class HrisRosterStatus extends CoreRecord
{
    protected $table = 'hris_roster_status';

    protected $guarded = [];

    protected function casts(): array
    {
        return parent::casts() + ['selesai_at' => 'integer'];
    }
}
