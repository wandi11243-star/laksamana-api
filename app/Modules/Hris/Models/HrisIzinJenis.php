<?php

declare(strict_types=1);

namespace App\Modules\Hris\Models;

use App\Core\Models\CoreRecord;

/** One izin kind HR configures: whether it is paid and whether it needs proof. */
final class HrisIzinJenis extends CoreRecord
{
    protected $table = 'hris_izin_jenis';

    protected $fillable = ['nama', 'dibayar', 'wajib_bukti', 'aktif', 'urutan'];

    protected function casts(): array
    {
        return parent::casts() + [
            'dibayar' => 'boolean',
            'wajib_bukti' => 'boolean',
            'aktif' => 'boolean',
            'urutan' => 'integer',
        ];
    }
}
