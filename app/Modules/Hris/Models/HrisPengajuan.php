<?php

declare(strict_types=1);

namespace App\Modules\Hris\Models;

use App\Core\Models\CoreRecord;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * One CUTI/PH/IZIN request: MENUNGGU → MENUNGGU_HRD → DISETUJUI/DITOLAK,
 * DIBATALKAN ends it at any point before (requester) or after (HR, with
 * refund + cell cleanup) approval. head_oleh_id/hrd_oleh_id are legacy
 * User ids for the audit trail and the Jadwal cell write.
 */
final class HrisPengajuan extends CoreRecord
{
    public const MENUNGGU = 'MENUNGGU';

    public const MENUNGGU_HRD = 'MENUNGGU_HRD';

    public const DISETUJUI = 'DISETUJUI';

    public const DITOLAK = 'DITOLAK';

    public const DIBATALKAN = 'DIBATALKAN';

    protected $table = 'hris_pengajuan';

    protected $fillable = [
        'user_id',
        'user_ulid',
        'jenis',
        'izin_jenis_id',
        'izin_jenis_nama',
        'izin_dibayar',
        'izin_batas_dibayar_hari',
        'tgl_mulai',
        'tgl_selesai',
        'hari',
        'hari_saldo',
        'alasan',
        'lampiran_path',
        'lampiran_nama',
        'lampiran_mime',
        'status',
        'head_oleh_id',
        'head_oleh',
        'head_at',
        'head_nota',
        'hrd_oleh_id',
        'hrd_oleh',
        'hrd_at',
        'hrd_nota',
        'idempotency_key',
    ];

    protected function casts(): array
    {
        return parent::casts() + [
            'izin_dibayar' => 'boolean',
            'izin_batas_dibayar_hari' => 'integer',
            'hari' => 'integer',
            'hari_saldo' => 'integer',
            'tgl_mulai' => 'immutable_date',
            'tgl_selesai' => 'immutable_date',
            'head_at' => 'integer',
            'hrd_at' => 'integer',
        ];
    }

    /** Frozen policy chain; empty for requests filed before policies. */
    public function tahapan(): HasMany
    {
        return $this->hasMany(HrisPengajuanTahap::class, 'pengajuan_id')->orderBy('urutan');
    }
}
