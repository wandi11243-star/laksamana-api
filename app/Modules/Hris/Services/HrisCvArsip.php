<?php

declare(strict_types=1);

namespace App\Modules\Hris\Services;

use App\Modules\Hris\Models\HrisLamaran;

/**
 * Archives applicants whose CV fails a must-have requirement of the vacancy
 * they applied to. HR picks them and presses the button; the server checks
 * each one again. The reason and the CV quote are kept, and "Batalkan
 * keputusan" brings the person back.
 */
final class HrisCvArsip
{
    public function __construct(
        private readonly HrisCvAnalisa $analisa,
        private readonly HrisLamaranService $lamaran,
    ) {}

    /**
     * @param  array{id:string,name:string}  $me
     * @param  array<int,string>  $ids
     * @return array{diarsipkan:array<int,string>,dilewati:int} dilewati: moved on, or outdated since the page was opened
     */
    public function arsipkan(array $me, array $ids): array
    {
        $ids = array_values(array_unique($ids));
        $rows = HrisLamaran::query()->whereIn('id', $ids)->whereIn('tahap', HrisCvAnalisaDaftar::TAHAP_SARING)->get();
        $hasil = $this->analisa->untuk($rows);
        $selesai = [];
        foreach ($rows as $l) {
            $catatan = self::sebab($hasil[$l->id] ?? null, (string) $l->lowongan_id);
            if ($catatan === null) {
                continue;
            }
            try {
                $this->lamaran->pindahTahap($me, $l, ['tahap' => 'DITOLAK', 'alasan' => HrisLamaranService::ALASAN_SYARAT,
                    'catatan' => $catatan, 'berubah' => (int) $l->version]);
                $selesai[] = (string) $l->id;
            } catch (HrisError) {
                // Someone else moved this one a moment ago; their decision stands.
            }
        }

        return ['diarsipkan' => $selesai, 'dilewati' => count($ids) - count($selesai)];
    }

    /** Why this person fails, or null when the current reading does not say so. */
    private static function sebab(?array $analisa, string $lowonganId): ?string
    {
        if ($analisa === null || $analisa['usang']) {
            return null;
        }
        foreach ($analisa['cocok'] as $c) {
            if ($c['lowongan_id'] === $lowonganId && $c['kelompok'] === HrisCvAnalisa::TIDAK_SYARAT && ! $c['usang']) {
                $gagal = array_filter($c['kriteria'], HrisCvAnalisa::gagalWajib(...));

                return 'Syarat wajib tidak terpenuhi: '.implode('; ', array_map(fn (array $k) => "{$k['teks']} (di CV: {$k['kutipan']})", $gagal));
            }
        }

        return null;
    }
}
