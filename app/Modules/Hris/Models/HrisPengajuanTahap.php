<?php

declare(strict_types=1);

namespace App\Modules\Hris\Models;

use App\Core\Models\CoreRecord;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Frozen snapshot of one approval step on a request. The request keeps
 * walking this chain even when the policy changes afterwards.
 */
final class HrisPengajuanTahap extends CoreRecord
{
    public const MENUNGGU = 'MENUNGGU';

    public const DISETUJUI = 'DISETUJUI';

    public const DITOLAK = 'DITOLAK';

    protected $table = 'hris_pengajuan_tahap';

    protected $fillable = [
        'pengajuan_id', 'urutan', 'peran', 'aturan', 'status', 'oleh_id', 'nota', 'orang_user_id', 'diputus_at',
        'mewakili_id', 'mewakili',
    ];

    protected function casts(): array
    {
        return parent::casts() + [
            'urutan' => 'integer',
            'diputus_at' => 'integer',
        ];
    }

    /** @return BelongsTo<HrisPengajuan, $this> */
    public function pengajuan(): BelongsTo
    {
        return $this->belongsTo(HrisPengajuan::class, 'pengajuan_id');
    }
}
