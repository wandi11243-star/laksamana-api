<?php

declare(strict_types=1);

namespace App\Modules\Hris\Models;

use App\Core\Models\CoreRecord;

final class HrisWawancara extends CoreRecord
{
    protected $table = 'hris_wawancara';

    protected $guarded = [];

    protected function casts(): array
    {
        return parent::casts() + ['kriteria' => 'array'];
    }

    public static function bentuk(self $w): array
    {
        return ['id' => $w->id, 'lamaran_id' => $w->lamaran_id, 'jenis' => $w->jenis, 'mulai_at' => (int) $w->mulai_at,
            'lokasi' => $w->lokasi, 'yang_dibawa' => $w->yang_dibawa, 'status' => $w->status, 'wa_dibuka_at' => $w->wa_dibuka_at === null ? null : (int) $w->wa_dibuka_at,
            'kriteria' => $w->kriteria, 'catatan' => $w->catatan, 'kesimpulan' => $w->kesimpulan, 'dinilai_oleh' => $w->dinilai_oleh,
            'dinilai_at' => $w->dinilai_at === null ? null : (int) $w->dinilai_at, 'batal_catatan' => $w->batal_catatan, 'berubah' => (int) $w->version];
    }
}
