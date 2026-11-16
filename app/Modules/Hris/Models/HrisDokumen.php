<?php

declare(strict_types=1);

namespace App\Modules\Hris\Models;

use App\Core\Models\CoreRecord;

/**
 * A personal document of a Karyawan (KTP, KK, ...). Soft-deleted through
 * dihapus_at (the file stays on the private disk).
 */
final class HrisDokumen extends CoreRecord
{
    public const KATEGORI = ['KTP', 'KK', 'NPWP', 'BPJS', 'IJAZAH', 'SERTIFIKAT', 'LAINNYA'];

    protected $table = 'hris_dokumen';

    protected $guarded = [];

    protected function casts(): array
    {
        return parent::casts() + [
            'berlaku_sampai' => 'immutable_date',
            'dihapus_at' => 'immutable_datetime',
            'berkas_ukuran' => 'integer',
        ];
    }
}
