<?php

declare(strict_types=1);

namespace App\Modules\Hris\Models;

use App\Core\Models\CoreRecord;

/** How one analysed CV fits one vacancy; see HrisCvAnalisa. */
final class HrisLamaranAnalisaCocok extends CoreRecord
{
    protected $table = 'hris_lamaran_analisa_cocok';

    protected $guarded = [];

    protected function casts(): array
    {
        return parent::casts() + ['kriteria' => 'array', 'skor' => 'integer'];
    }
}
