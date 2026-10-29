<?php

declare(strict_types=1);

namespace App\Modules\Hris\Models;

use App\Core\Models\CoreRecord;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One ordered approval step of a leave policy. */
final class HrisIzinTahap extends CoreRecord
{
    protected $table = 'hris_izin_tahap';

    protected $fillable = [
        'policy_id', 'urutan', 'peran', 'aturan', 'min_hari', 'orang_user_id',
    ];

    protected function casts(): array
    {
        return parent::casts() + [
            'urutan' => 'integer',
            'min_hari' => 'integer',
        ];
    }

    /** @return BelongsTo<HrisIzinPolicy, $this> */
    public function policy(): BelongsTo
    {
        return $this->belongsTo(HrisIzinPolicy::class, 'policy_id');
    }
}
