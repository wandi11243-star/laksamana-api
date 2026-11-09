<?php

declare(strict_types=1);

namespace App\Modules\Hris\Models;

use App\Core\Models\CoreRecord;

final class HrisPenawaran extends CoreRecord
{
    protected $table = 'hris_penawaran';

    protected $guarded = [];

    protected function casts(): array
    {
        return parent::casts() + ['tanggal_mulai' => 'immutable_date', 'rincian' => 'array'];
    }

    public static function bentuk(self $p): array
    {
        return ['id' => $p->id, 'lamaran_id' => $p->lamaran_id, 'versi' => (int) $p->versi,
            'posisi' => $p->posisi, 'nomor_surat' => $p->nomor_surat, 'rincian' => $p->rincian,
            'nominal' => (int) $p->nominal, 'satuan' => $p->satuan,
            'tanggal_mulai' => $p->tanggal_mulai?->format('Y-m-d'), 'catatan' => $p->catatan,
            'jawaban' => $p->jawaban, 'jawaban_catatan' => $p->jawaban_catatan,
            'jawaban_at' => $p->jawaban_at === null ? null : (int) $p->jawaban_at,
            'berubah' => (int) $p->version];
    }
}
