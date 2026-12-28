<?php

declare(strict_types=1);

namespace App\Modules\Hris\Models;

use App\Core\Models\CoreRecord;
use Illuminate\Database\QueryException;

/**
 * Name and last position of a deleted employee, keyed by the user id their
 * slips, attendance and requests still carry. Written once by the delete.
 */
final class HrisKaryawanArsip extends CoreRecord
{
    protected $table = 'hris_karyawan_arsip';

    protected $guarded = [];

    protected function casts(): array
    {
        return parent::casts() + ['tanggal_keluar' => 'immutable_date'];
    }

    /**
     * True when the id belonged to a deleted employee. Their slips still carry
     * it, so it must never be given to another person. Unlike namaUntuk, only
     * a missing table reads as "no"; any other failure stops the caller.
     */
    public static function pernah(string $id): bool
    {
        try {
            return self::query()->where('user_id', trim($id))->exists();
        } catch (QueryException $e) {
            if ((string) $e->getCode() === '42S02') {
                return false;
            }
            throw $e;
        }
    }

    /**
     * Archived names for ids that have no Office User any more.
     *
     * @param  array<int,string>  $ids
     * @return array<string,string> user id => name
     */
    public static function namaUntuk(array $ids): array
    {
        $ids = array_values(array_unique(array_filter(array_map('strval', $ids), fn ($v) => $v !== '')));
        if ($ids === []) {
            return [];
        }
        try {
            return self::query()->whereIn('user_id', $ids)->pluck('nama', 'user_id')
                ->map(fn ($n) => (string) $n)->all();
        } catch (\Throwable) {
            // Table not migrated yet on this database: no archive to read.
            return [];
        }
    }
}
