<?php

declare(strict_types=1);

namespace App\Modules\Hris\Models;

use App\Core\Models\CoreRecord;

final class HrisLamaran extends CoreRecord
{
    protected $table = 'hris_lamaran';

    protected $guarded = [];

    public function kandidat()
    {
        return $this->belongsTo(HrisKandidat::class, 'kandidat_id');
    }

    public function lowongan()
    {
        return $this->belongsTo(HrisLowongan::class, 'lowongan_id');
    }

    public function riwayat()
    {
        return $this->hasMany(HrisLamaranRiwayat::class, 'lamaran_id')->orderBy('waktu');
    }
}
