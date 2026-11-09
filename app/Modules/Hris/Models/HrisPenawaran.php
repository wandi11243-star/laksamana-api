<?php

declare(strict_types=1);

namespace App\Modules\Hris\Models;

use App\Core\Models\CoreRecord;

final class HrisPenawaran extends CoreRecord
{
    protected $table = 'hris_penawaran';

    protected $guarded = [];

    protected function casts(): array
    {
        return parent::casts() + ['tanggal_mulai' => 'immutable_date'];
    }
}
