<?php

declare(strict_types=1);

namespace App\Modules\Hris\Services;

use App\Modules\Hris\Models\HrisIzinJenis;
use App\Modules\Hris\Models\HrisIzinPolicy;
use App\Modules\Hris\Models\HrisIzinTahap;
use App\Modules\Hris\Models\HrisPengajuan;
use App\Modules\Hris\Models\HrisPengajuanTahap;
use Illuminate\Support\Collection;

/**
 * Leave policy lookup + snapshot. resolve() picks the most specific aktif
 * policy and keeps only the steps whose min_hari covers the request length
 * (inclusive: hari >= min_hari). snapshot() freezes the winning chain on
 * the request so later policy edits never move a running request.
 */
final class HrisPolicyResolver
{
    /**
     * @return Collection<int,HrisIzinTahap> winning chain, possibly empty
     *                                       when no policy covers the request (caller keeps the legacy 2-step).
     */
    public function resolve(string $divisiId, string $jenis, int $hari): Collection
    {
        $policy = HrisIzinPolicy::aktifUntuk($divisiId, $jenis);
        if (! $policy) {
            return collect();
        }
        $tahapan = $policy->tahapan()->get();

        return $tahapan
            ->filter(fn (HrisIzinTahap $t) => $t->min_hari === null || $hari >= (int) $t->min_hari)
            ->values();
    }

    /** Freeze the winning chain on the request; no-op without a policy (unless tanpa_kepala). */
    public function snapshot(HrisPengajuan $pengajuan, string $divisiId): void
    {
        $chain = $this->resolve($divisiId, (string) $pengajuan->jenis, (int) $pengajuan->hari);
        $isTanpaKepala = false;
        if ($pengajuan->jenis === 'IZIN' && $pengajuan->izin_jenis_id !== null) {
            $isTanpaKepala = (bool) HrisIzinJenis::query()->whereKey($pengajuan->izin_jenis_id)->value('tanpa_kepala');
        }

        if ($isTanpaKepala) {
            $chain = $chain->filter(fn (HrisIzinTahap $t) => ! in_array($t->peran, ['KEPALA_DIVISI', 'ATASAN_LANGSUNG'], true))->values();
            if ($chain->isEmpty()) {
                HrisPengajuanTahap::query()->create([
                    'pengajuan_id' => $pengajuan->id,
                    'urutan' => 1,
                    'peran' => 'HR',
                    'aturan' => 'SATU_CUKUP',
                    'status' => HrisPengajuanTahap::MENUNGGU,
                ]);

                return;
            }
        }

        if ($chain->isEmpty()) {
            return;
        }
        $no = 0;
        foreach ($chain as $t) {
            $no++;
            HrisPengajuanTahap::query()->create([
                'pengajuan_id' => $pengajuan->id, 'urutan' => $no,
                'peran' => (string) $t->peran, 'aturan' => (string) ($t->aturan ?: 'SATU_CUKUP'),
                'status' => HrisPengajuanTahap::MENUNGGU,
                'orang_user_id' => $t->orang_user_id,
            ]);
        }
    }

    /** Describe the chain without persisting, for the preview endpoint. */
    public function preview(string $divisiId, string $jenis, int $hari): array
    {
        $out = [];
        foreach ($this->resolve($divisiId, $jenis, $hari) as $t) {
            $out[] = ['urutan' => (int) $t->urutan, 'peran' => (string) $t->peran,
                'aturan' => (string) $t->aturan, 'min_hari' => $t->min_hari === null ? null : (int) $t->min_hari];
        }

        return $out;
    }
}
