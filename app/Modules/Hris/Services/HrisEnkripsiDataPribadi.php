<?php

declare(strict_types=1);

namespace App\Modules\Hris\Services;

use App\Modules\Hris\Models\HrisGajiStruktur;
use App\Modules\Hris\Models\HrisKaryawan;
use App\Support\DataRahasia;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

/**
 * Encrypts personal data that is still plain text (rows written before the
 * columns were widened). Daily and idempotent: a column that is not wide
 * enough yet is skipped, an encrypted value is left alone. Writes the raw
 * column directly, so the row's version and updated_at do not change.
 */
final class HrisEnkripsiDataPribadi
{
    /** @return array<string,int> "tabel.kolom" => rows encrypted */
    public function jalankan(): array
    {
        $hasil = [];
        foreach ([[new HrisKaryawan, HrisKaryawan::RAHASIA], [new HrisGajiStruktur, HrisGajiStruktur::RAHASIA]] as [$model, $kolom]) {
            foreach ($kolom as $k) {
                $hasil[$model->getTable().'.'.$k] = $this->kolom($model, $k);
            }
        }
        $hasil['hris_karyawan.nik_hash'] = $this->sidik();

        return $hasil;
    }

    private function kolom(Model $model, string $kolom): int
    {
        if (! DataRahasia::adaKolom($model, $kolom) || ! DataRahasia::kolomSiap($model, $kolom)) {
            return 0;
        }
        $db = DB::connection($model->getConnectionName());
        $n = 0;
        $db->table($model->getTable())->select(['id', $kolom])->whereNotNull($kolom)->where($kolom, '<>', '')
            ->orderBy('id')->each(function (object $r) use ($db, $model, $kolom, &$n): void {
                $nilai = (string) $r->{$kolom};
                if (DataRahasia::terenkripsi($nilai)) {
                    return;
                }
                $db->table($model->getTable())->where('id', $r->id)->where($kolom, $nilai)
                    ->update([$kolom => DataRahasia::kunci($model, $kolom, $nilai)]);
                $n++;
            });

        return $n;
    }

    /** NIK rows without a hash (written before the hash column existed). */
    private function sidik(): int
    {
        $model = new HrisKaryawan;
        if (! DataRahasia::adaKolom($model, 'nik_hash')) {
            return 0;
        }
        $db = DB::connection($model->getConnectionName());
        $n = 0;
        $db->table($model->getTable())->select(['id', 'nik'])->whereNotNull('nik')->whereNull('nik_hash')
            ->orderBy('id')->each(function (object $r) use ($db, $model, &$n): void {
                $db->table($model->getTable())->where('id', $r->id)
                    ->update(['nik_hash' => DataRahasia::sidikNik(DataRahasia::buka((string) $r->nik))]);
                $n++;
            });

        return $n;
    }
}
