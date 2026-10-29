<?php

declare(strict_types=1);

namespace App\Modules\Hris\Models;

use App\Core\Models\CoreRecord;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Leave policy per (divisi × jenis). A null divisi_id is the default for
 * every division; a division row wins over the default. Only one aktif
 * policy applies per lookup; higher prioritas breaks ties.
 */
final class HrisIzinPolicy extends CoreRecord
{
    public const PERAN = ['ATASAN_LANGSUNG', 'KEPALA_DIVISI', 'HR', 'FINANCE', 'ORANG_TERTENTU'];

    public const ATURAN = ['SATU_CUKUP', 'SEMUA_HARUS_SETUJU'];

    protected $table = 'hris_izin_policy';

    protected $fillable = [
        'divisi_id', 'jenis', 'nama', 'aktif', 'prioritas',
    ];

    protected function casts(): array
    {
        return parent::casts() + [
            'aktif' => 'boolean',
            'prioritas' => 'integer',
        ];
    }

    /** @return HasMany<HrisIzinTahap, $this> */
    public function tahapan(): HasMany
    {
        return $this->hasMany(HrisIzinTahap::class, 'policy_id')->orderBy('urutan');
    }

    /** Most specific aktif policy for the division and jenis, if any. */
    public static function aktifUntuk(string $divisiId, string $jenis): ?self
    {
        return self::query()
            ->where('jenis', $jenis)
            ->where('aktif', true)
            ->where(function ($q) use ($divisiId): void {
                $q->where('divisi_id', $divisiId)->orWhereNull('divisi_id');
            })
            // Division rows first, then higher prioritas, then newest.
            ->orderByRaw('CASE WHEN divisi_id IS NULL THEN 1 ELSE 0 END')
            ->orderByDesc('prioritas')
            ->orderByDesc('created_at')
            ->first();
    }
}
