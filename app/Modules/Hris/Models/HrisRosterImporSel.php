<?php

declare(strict_types=1);

namespace App\Modules\Hris\Models;

use App\Core\Models\CoreRecord;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

final class HrisRosterImporSel extends CoreRecord
{
    protected $table = 'hris_roster_impor_sel';

    protected $guarded = [];

    protected function casts(): array
    {
        return parent::casts() + ['tanggal' => 'immutable_date', 'before_cell' => 'array', 'target_cell' => 'array'];
    }

    public function impor(): BelongsTo
    {
        return $this->belongsTo(HrisRosterImpor::class, 'impor_id');
    }
}
