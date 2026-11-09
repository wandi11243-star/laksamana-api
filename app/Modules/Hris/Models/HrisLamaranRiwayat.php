<?php

declare(strict_types=1);

namespace App\Modules\Hris\Models;

use App\Core\Models\CoreRecord;

final class HrisLamaranRiwayat extends CoreRecord
{
    protected $table = 'hris_lamaran_riwayat';

    protected $guarded = [];
}
