<?php

declare(strict_types=1);

namespace App\Modules\Hris\Models;

use App\Core\Models\CoreRecord;
use App\Support\DataRahasiaCast;

/**
 * One salary structure per user: base pay plus allowance rows, each
 * carrying its own tax/BPJS flags. Money is whole rupiah. The bank account
 * number and NPWP are encrypted at rest (DataRahasia).
 */
final class HrisGajiStruktur extends CoreRecord
{
    /** Personal columns stored encrypted. */
    public const RAHASIA = ['bank_no', 'npwp'];

    protected $table = 'hris_gaji_struktur';

    protected $guarded = [];

    protected function casts(): array
    {
        return parent::casts() + [
            'pokok' => 'integer', 'tunjangan' => 'array', 'probation' => 'boolean',
            'bank_no' => DataRahasiaCast::class, 'npwp' => DataRahasiaCast::class,
        ];
    }
}
