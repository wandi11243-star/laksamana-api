<?php

declare(strict_types=1);

namespace App\Modules\Hris\Models;

use App\Core\Models\CoreRecord;
use Illuminate\Database\Eloquent\Builder;

/**
 * Vacancy with AI screening criteria (R1).
 */
final class HrisLowongan extends CoreRecord
{
    protected $table = 'hris_lowongan';

    protected $guarded = [];

    /**
     * Vacancies that candidates are sought for: published, or the draft of an
     * approved Permintaan Tenaga (such a draft only exists once approved). A
     * duplicated draft has no permintaan and stays out until published.
     */
    public function scopeDicari(Builder $q): void
    {
        $q->where(fn (Builder $w) => $w->where('hris_lowongan.status', 'BUKA')
            ->orWhere(fn (Builder $d) => $d->where('hris_lowongan.status', 'DRAF')->whereNotNull('hris_lowongan.permintaan_id')));
    }

    public function sedangDicari(): bool
    {
        return $this->status === 'BUKA' || ($this->status === 'DRAF' && $this->permintaan_id !== null);
    }

    /**
     * A folder for CVs that came in without a position ("El Oasis - Kumpulan CV"),
     * kept as a vacancy. Nobody is hired into it: its people are compared with
     * the real vacancies, as if they had applied for none.
     */
    public function kumpulan(): bool
    {
        return preg_match('/\b(kumpulan|bank)\s+cv\b/i', (string) $this->posisi) === 1;
    }

    protected function casts(): array
    {
        return parent::casts() + ['tutup_tgl' => 'immutable_date', 'terbit_at' => 'immutable_datetime',
            'waktu_kerja' => 'array', 'saring' => 'array', 'usia_min' => 'integer'];
    }
}
