<?php

declare(strict_types=1);

namespace App\Modules\Hris\Models;

use App\Core\Models\CoreRecord;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** The latest AI reading of one Lamaran's CV; see HrisCvAnalisa. */
final class HrisLamaranAnalisa extends CoreRecord
{
    protected $table = 'hris_lamaran_analisa';

    protected $guarded = [];

    /** One row per vacancy the CV was compared with. */
    public function cocok(): HasMany
    {
        return $this->hasMany(HrisLamaranAnalisaCocok::class, 'analisa_id');
    }

    protected function casts(): array
    {
        return parent::casts() + ['hasil' => 'array', 'waktu' => 'integer'];
    }
}
