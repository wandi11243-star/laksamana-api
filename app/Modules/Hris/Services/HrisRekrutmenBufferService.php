<?php

declare(strict_types=1);

namespace App\Modules\Hris\Services;

use App\Modules\Hris\Models\HrisKandidat;
use App\Modules\Hris\Models\HrisLowongan;
use App\Modules\Hris\Models\HrisWawancara;

/**
 * Buffer Karyawan (Dec 2026): candidates worth calling again. Nothing is
 * stored for it; the list is read from what already happened.
 *
 * A candidate is in the buffer when they have no application running and none
 * accepted, their latest application ended because the vacancy was full
 * ("Kuota sudah penuh") or because they withdrew, and no interview of theirs
 * ended in "TIDAK". HR can also put someone here by hand ("Disimpan ke buffer");
 * that choice stands whatever the interview said. Anyone turned down for fit is not in the buffer.
 *
 * The groups are by the position of that latest application. Within a group,
 * those an interviewer wanted to continue with come first.
 */
final class HrisRekrutmenBufferService
{
    private const MAKS = 300;

    /** Interview verdict order; no interview sits between the two. */
    private const URUTAN = ['LANJUT' => 0, 'PERTIMBANGKAN' => 1, '' => 2];

    /**
     * @param  array<string,int>  $target  stock target per position name, from settings
     * @return array{kelompok:array<int,array<string,mixed>>,stok:array<int,array<string,mixed>>,total:int,retensi_bulan:int,di_bawah_target:int}
     */
    public function buffer(int $retensiBulan, array $target = []): array
    {
        $rows = HrisKandidat::query()
            ->join('hris_lamaran as l', 'l.kandidat_id', '=', 'hris_kandidat.id')
            ->join('hris_lowongan as w', 'w.id', '=', 'l.lowongan_id')
            ->whereRaw('l.created_at = (select max(x.created_at) from hris_lamaran x where x.kandidat_id = hris_kandidat.id)')
            ->where(function ($q): void {
                $q->where('l.tahap', 'MUNDUR')
                    ->orWhere(fn ($k) => $k->where('l.tahap', 'DITOLAK')->whereIn('l.alasan_tolak', [HrisLamaranService::ALASAN_KUOTA, HrisLamaranService::ALASAN_BUFFER]));
            })
            ->whereNotExists(function ($q): void {
                $q->selectRaw('1')->from('hris_lamaran as y')->whereColumn('y.kandidat_id', 'hris_kandidat.id')
                    ->whereIn('y.tahap', [...HrisLamaranService::BELUM_SELESAI, 'DITERIMA']);
            })
            ->select('hris_kandidat.*', 'l.id as lamaran_id', 'l.tahap as lamaran_tahap', 'l.alasan_tolak as lamaran_alasan', 'w.posisi as low_posisi', 'w.jenis_kerja as low_jenis')
            ->orderByDesc('hris_kandidat.terakhir_aktif_at')
            ->limit(self::MAKS)
            ->get()
            ->unique('id')
            ->values();

        $vonis = $this->vonisTerakhir($rows->pluck('id')->all());
        $kelompok = [];
        $total = 0;
        foreach ($rows as $k) {
            $kesimpulan = $vonis[$k->id] ?? '';
            $disimpan = $k->lamaran_tahap === 'DITOLAK' && $k->lamaran_alasan === HrisLamaranService::ALASAN_BUFFER;
            if ($kesimpulan === 'TIDAK') {
                if (! $disimpan) {
                    continue;
                }
                $kesimpulan = '';
            }
            $posisi = trim((string) $k->low_posisi);
            $kunci = mb_strtolower($posisi);
            $kelompok[$kunci] ??= ['posisi' => $posisi, 'jenis_kerja' => $k->low_jenis, 'kandidat' => []];
            $kelompok[$kunci]['kandidat'][] = [
                'id' => $k->id, 'nama' => $k->nama, 'hp_samar' => $this->samar($k), 'domisili' => $k->domisili,
                'tag' => array_values($k->tag ?? []),
                'alasan' => $k->lamaran_tahap === 'MUNDUR' ? 'MUNDUR' : ($disimpan ? 'DISIMPAN' : 'KUOTA'),
                'kesimpulan' => $kesimpulan === '' ? null : $kesimpulan,
                'lamaran_id' => $k->lamaran_id, 'terakhir_aktif_at' => (int) $k->terakhir_aktif_at,
                'hapus_setelah' => $k->hapus_setelah?->format('Y-m-d'),
            ];
            $total++;
        }
        foreach ($kelompok as &$g) {
            // Stable within equal verdicts: the query already put the newest first.
            usort($g['kandidat'], fn (array $a, array $b) => [self::URUTAN[$a['kesimpulan'] ?? ''], $a['alasan'] === 'MUNDUR' ? 1 : 0]
                <=> [self::URUTAN[$b['kesimpulan'] ?? ''], $b['alasan'] === 'MUNDUR' ? 1 : 0] ?: $b['terakhir_aktif_at'] <=> $a['terakhir_aktif_at']);
            $g['jumlah'] = count($g['kandidat']);
        }
        unset($g);
        $daftar = array_values($kelompok);
        usort($daftar, fn (array $a, array $b) => $b['jumlah'] <=> $a['jumlah'] ?: strcmp($a['posisi'], $b['posisi']));

        $dibutuhkan = $target === [] && $daftar === []
            ? []
            : HrisLowongan::query()->where('status', 'BUKA')->pluck('posisi')->map(fn ($p) => trim((string) $p))->all();
        $stok = self::susunStok($daftar, $target, $dibutuhkan);

        return [
            'kelompok' => $daftar, 'stok' => $stok, 'total' => $total, 'retensi_bulan' => $retensiBulan,
            'di_bawah_target' => count(array_filter($stok, fn (array $s) => $s['target'] > 0 && $s['siap'] < $s['target'])),
        ];
    }

    /**
     * Ready stock against target, per position. A position appears when it has
     * ready candidates, a target, or an open vacancy. Positions furthest below
     * their target come first.
     *
     * @param  array<int,array<string,mixed>>  $kelompok
     * @param  array<string,int>  $target
     * @param  array<int,string>  $dibutuhkan  positions with an open vacancy
     * @return array<int,array{posisi:string,siap:int,target:int,dibutuhkan:bool}>
     */
    public static function susunStok(array $kelompok, array $target, array $dibutuhkan): array
    {
        $baris = [];
        $catat = function (string $posisi) use (&$baris): string {
            $kunci = mb_strtolower(trim($posisi));
            $baris[$kunci] ??= ['posisi' => trim($posisi), 'siap' => 0, 'target' => 0, 'dibutuhkan' => false];

            return $kunci;
        };
        foreach ($kelompok as $g) {
            $baris[$catat((string) $g['posisi'])]['siap'] = (int) $g['jumlah'];
        }
        foreach ($target as $posisi => $n) {
            if ((int) $n > 0) {
                $baris[$catat((string) $posisi)]['target'] = (int) $n;
            }
        }
        foreach ($dibutuhkan as $posisi) {
            if (trim((string) $posisi) !== '') {
                $baris[$catat((string) $posisi)]['dibutuhkan'] = true;
            }
        }
        $daftar = array_values($baris);
        // Below target first (lowest fill ratio), then those without a target, by name.
        usort($daftar, function (array $a, array $b): int {
            $rasio = fn (array $x) => $x['target'] > 0 ? $x['siap'] / $x['target'] : 2;

            return $rasio($a) <=> $rasio($b) ?: strcmp(mb_strtolower($a['posisi']), mb_strtolower($b['posisi']));
        });

        return $daftar;
    }

    /**
     * The verdict of each candidate's most recent interview they attended.
     *
     * @param  array<int,string>  $kandidatIds
     * @return array<string,string> kandidat id => LANJUT, PERTIMBANGKAN or TIDAK
     */
    private function vonisTerakhir(array $kandidatIds): array
    {
        if ($kandidatIds === []) {
            return [];
        }
        $out = [];
        foreach (HrisWawancara::query()
            ->join('hris_lamaran as l', 'l.id', '=', 'hris_wawancara.lamaran_id')
            ->whereIn('l.kandidat_id', $kandidatIds)
            ->where('hris_wawancara.status', 'HADIR')->whereNotNull('hris_wawancara.kesimpulan')
            ->orderByDesc('hris_wawancara.dinilai_at')
            ->get(['l.kandidat_id as kid', 'hris_wawancara.kesimpulan as kes']) as $w) {
            $out[(string) $w->kid] ??= (string) $w->kes;
        }

        return $out;
    }

    private function samar(HrisKandidat $k): string
    {
        try {
            return NomorHp::samar((string) $k->hp);
        } catch (\Throwable) {
            return '';
        }
    }
}
