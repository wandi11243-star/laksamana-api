<?php

declare(strict_types=1);

namespace App\Modules\Hris\Models;

use App\Core\Models\CoreRecord;
use Illuminate\Database\Eloquent\Relations\HasMany;

final class HrisRosterImpor extends CoreRecord
{
    protected $table = 'hris_roster_impor';

    protected $guarded = [];

    protected function casts(): array
    {
        return parent::casts() + ['source_rows' => 'array', 'mappings' => 'array', 'issues' => 'array', 'receipt' => 'array', 'tanggal_dari' => 'immutable_date', 'tanggal_sampai' => 'immutable_date'];
    }

    public function sel(): HasMany
    {
        return $this->hasMany(HrisRosterImporSel::class, 'impor_id');
    }
}
