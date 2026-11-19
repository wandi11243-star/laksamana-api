<?php

declare(strict_types=1);

namespace App\Modules\Hris\Models;

use App\Core\Models\CoreRecord;

/** One izin kind HR configures: whether it is paid and whether it needs proof. */
final class HrisIzinJenis extends CoreRecord
{
    protected $table = 'hris_izin_jenis';

    protected $fillable = [
        'nama',
        'dibayar',
        'batas_dibayar_hari',
        'tanpa_kepala',
        'bukti_rahasia',
        'bukti_galeri',
        'mundur_koreksi',
        'wajib_bukti',
        'aktif',
        'urutan',
    ];

    protected function casts(): array
    {
        return parent::casts() + [
            'dibayar' => 'boolean',
            'batas_dibayar_hari' => 'integer',
            'tanpa_kepala' => 'boolean',
            'bukti_rahasia' => 'boolean',
            'bukti_galeri' => 'boolean',
            'mundur_koreksi' => 'boolean',
            'wajib_bukti' => 'boolean',
            'aktif' => 'boolean',
            'urutan' => 'integer',
        ];
    }
}
