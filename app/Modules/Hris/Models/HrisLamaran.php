<?php

declare(strict_types=1);

namespace App\Modules\Hris\Models;

use App\Core\Models\CoreRecord;

final class HrisLamaran extends CoreRecord
{
    protected $table = 'hris_lamaran';

    protected $guarded = [];

    protected function casts(): array
    {
        return parent::casts() + ['konversi_langkah' => 'array', 'formulir' => 'array', 'nomor_sama' => 'boolean'];
    }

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

    public function wawancara()
    {
        return $this->hasMany(HrisWawancara::class, 'lamaran_id');
    }

    public function penawaran()
    {
        return $this->hasMany(HrisPenawaran::class, 'lamaran_id');
    }
}
