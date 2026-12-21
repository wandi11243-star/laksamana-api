<?php

declare(strict_types=1);

namespace App\Modules\Hris\Services;

use App\Modules\Hris\Models\HrisLamaran;
use App\Modules\Hris\Models\HrisLowongan;
use App\Modules\Hris\Models\HrisPermintaanTenaga;

/**
 * Numbers for the recruitment dashboard (Dec 2026): what is being hired for,
 * how long HR takes, and what needs attention now. Reads only; HR and
 * superadmin see it, and it carries no cost figures.
 */
final class HrisRekrutmenDasborService
{
    /** Longest list shown; the full lists stay on their own pages. */
    private const MAKS_BARIS = 12;

    private const MAKS_BERJALAN = 50;

    private const BULAN_RATA = 6;

    public function __construct(
        private readonly HrisRekrutmenService $rekrutmen,
        private readonly HrisLamaranService $lamaran,
        private readonly HrisRekrutmenBufferService $buffer,
    ) {}

    /** @return array<string,mixed> */
    public function dasbor(): array
    {
        $now = PunchRules::ms();
        $setuju = HrisPermintaanTenaga::query()->where('status', 'DISETUJUI')->orderByDesc('created_at')->limit(500)->get();
        $lowongan = $setuju->isEmpty() ? collect() : HrisLowongan::query()->whereIn('permintaan_id', $setuju->pluck('id'))->get()->keyBy('permintaan_id');
        $hitung = $this->hitungPerTahap($lowongan->pluck('id')->all());

        $berjalan = [];
        $selesai = [];
        foreach ($setuju as $p) {
            $low = $lowongan->get($p->id);
            if (! $low) {
                continue;
            }
            $jumlah = (int) $low->jumlah;
            $terisi = $hitung[$low->id]['DITERIMA'] ?? 0;
            if ($jumlah > 0 && $terisi >= $jumlah) {
                $selesai[] = [$p, $low];
            } elseif ($low->status !== 'TUTUP') {
                $berjalan[] = [$p, $low, $terisi, $jumlah];
            }
        }

        $kartuBerjalan = [];
        $tindak = [];
        $orangDibutuhkan = 0;
        foreach (array_slice($berjalan, 0, self::MAKS_BERJALAN) as [$p, $low, $terisi, $jumlah]) {
            $bentuk = $this->rekrutmen->bentukPermintaan($p);
            $lama = $bentuk['lama'];
            $orangDibutuhkan += max(0, $jumlah - $terisi);
            $kartuBerjalan[] = [
                'id' => $p->id, 'posisi' => $p->posisi, 'divisi_nama' => $bentuk['divisi_nama'],
                'level' => $bentuk['level'], 'mendesak' => $bentuk['mendesak'], 'ditunda' => $bentuk['ditunda'],
                'jumlah' => $jumlah, 'terisi' => $terisi, 'lowongan_status' => $low->status,
                'tahap' => [
                    'BARU' => $hitung[$low->id]['BARU'] ?? 0, 'DISARING' => $hitung[$low->id]['DISARING'] ?? 0,
                    'INTERVIEW' => $hitung[$low->id]['INTERVIEW'] ?? 0, 'DITAWARI' => $hitung[$low->id]['DITAWARI'] ?? 0,
                    'DITERIMA' => $terisi,
                ],
                'proses_hr' => $lama['proses_hr'] ?? 0, 'target' => $lama['target'] ?? null, 'lewat' => (bool) ($lama['lewat'] ?? false),
            ];
            if ($low->status === 'DRAF') {
                $tindak[] = ['jenis' => 'DRAF_BELUM_TERBIT', 'ref' => $p->id, 'prioritas' => $bentuk['mendesak'] ? 0 : 1,
                    'teks' => 'Lowongan '.$p->posisi.' masih draf, belum diterbitkan.'];
            }
            if (($lama['lewat'] ?? false) && ! $bentuk['ditunda']) {
                $tindak[] = ['jenis' => 'PROSES_LEWAT_TARGET', 'ref' => $p->id, 'prioritas' => $bentuk['mendesak'] ? 0 : 1,
                    'teks' => 'Mencari '.$p->posisi.' sudah lewat '.max(0, -(int) $lama['sisa']).' hari dari target '.$lama['target'].' hari.'];
            }
        }
        // Mendesak first, then the longest running.
        usort($kartuBerjalan, fn (array $a, array $b) => [$b['mendesak'], $b['proses_hr']] <=> [$a['mendesak'], $a['proses_hr']]);

        foreach (HrisPermintaanTenaga::query()->where('status', 'MENUNGGU_HR')->orderBy('created_at')->limit(self::MAKS_BARIS)->get() as $p) {
            $hari = HrisRekrutmenWaktu::hari($p->created_at?->getTimestampMs() ?? $now, $now);
            $tindak[] = ['jenis' => 'PERMINTAAN_BARU', 'ref' => $p->id, 'prioritas' => 1,
                'teks' => 'Permintaan '.$p->posisi.' menunggu pemeriksaan HR'.($hari > 0 ? ' sejak '.$hari.' hari lalu.' : '.')];
        }
        $lewat = $this->lamaran->lamaranLewat(self::MAKS_BARIS);
        foreach ($lewat['baris'] as $l) {
            $tindak[] = ['jenis' => 'LAMARAN_LEWAT_BATAS', 'ref' => $l['id'], 'prioritas' => 2,
                'teks' => $l['nama'].' ('.$l['posisi'].') lewat '.$l['hari_lewat'].' hari di tahap '.self::tahap((string) $l['tahap']).'.'];
        }
        usort($tindak, fn (array $a, array $b) => $a['prioritas'] <=> $b['prioritas']);

        $rata = $this->rataProses($selesai, $now);
        $perluTotal = count($tindak) + max(0, $lewat['total'] - count($lewat['baris']));

        return [
            'kartu' => [
                'orang_dibutuhkan' => $orangDibutuhkan,
                'kandidat_proses' => HrisLamaran::query()->whereIn('tahap', HrisLamaranService::AKTIF)->count(),
                'buffer_siap' => $this->buffer->buffer(0)['total'],
                'rata_proses_hr' => $rata['rata'], 'rata_contoh' => $rata['contoh'], 'rata_bulan' => self::BULAN_RATA,
                'perlu_ditindak' => $perluTotal,
            ],
            'berjalan' => $kartuBerjalan,
            'perlu_ditindak' => array_map(fn (array $t) => array_diff_key($t, ['prioritas' => 1]), array_slice($tindak, 0, self::MAKS_BARIS * 2)),
        ];
    }

    /** @param  array<int,string>  $lowonganIds  @return array<string,array<string,int>> lowongan => tahap => count */
    private function hitungPerTahap(array $lowonganIds): array
    {
        $out = [];
        if ($lowonganIds === []) {
            return $out;
        }
        foreach (HrisLamaran::query()->whereIn('lowongan_id', $lowonganIds)
            ->selectRaw('lowongan_id, tahap, count(*) as n')->groupBy('lowongan_id', 'tahap')->get() as $r) {
            $out[(string) $r->lowongan_id][(string) $r->tahap] = (int) $r->n;
        }

        return $out;
    }

    /**
     * Average HR days of requests whose last needed offer was accepted in the
     * last months, paused days left out.
     *
     * @param  array<int,array{0:HrisPermintaanTenaga,1:HrisLowongan}>  $selesai
     * @return array{rata:?float,contoh:int}
     */
    private function rataProses(array $selesai, int $now): array
    {
        $dari = $now - self::BULAN_RATA * 30 * 86_400_000;
        $hari = [];
        foreach (array_slice($selesai, 0, 100) as [$p, $low]) {
            $hrSelesai = $this->lamaran->waktuPemenuhan($low)['hr_selesai'];
            if ($hrSelesai === null || $hrSelesai < $dari) {
                continue;
            }
            $setuju = (int) $p->owner_at > 0 ? (int) $p->owner_at : (int) $p->hr_at;
            if ($setuju <= 0) {
                continue;
            }
            $jeda = (int) ($p->getAttributes()['jeda_hari'] ?? 0);
            $hari[] = max(0, HrisRekrutmenWaktu::hari($setuju, $hrSelesai) - $jeda);
        }

        return ['rata' => $hari === [] ? null : round(array_sum($hari) / count($hari), 1), 'contoh' => count($hari)];
    }

    private static function tahap(string $kode): string
    {
        return match ($kode) {
            'BARU' => 'Baru', 'DISARING' => 'Disaring', 'INTERVIEW' => 'Wawancara', 'DITAWARI' => 'Ditawari',
            default => $kode,
        };
    }
}
