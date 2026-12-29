<?php

declare(strict_types=1);

namespace App\Modules\Hris\Http\V1;

use App\Auth\OfficeAccess;
use App\Modules\Hris\Models\HrisDivisi;
use App\Modules\Hris\Services\HrisError;
use App\Modules\Hris\Services\HrisHalaman;
use App\Modules\Hris\Services\HrisLingkup;
use App\Modules\Hris\Services\HrisMealService;
use App\Modules\Hris\Services\HrisRekapAbsensiService;
use App\Support\Api\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class HrisRekapAbsensiController extends HrisBaseController
{
    private const KOLOM = ['hadir', 'telat', 'tidak_lengkap', 'alfa', 'cuti', 'ph', 'izin', 'belum_dijadwalkan'];

    public function __construct(OfficeAccess $access, private readonly HrisLingkup $lingkup,
        private readonly HrisRekapAbsensiService $rekap, private readonly HrisMealService $meal)
    {
        parent::__construct($access);
    }

    public function index(Request $r): JsonResponse
    {
        $me = $this->me($r);
        $d = $r->validate(['bulan' => ['required', 'date_format:Y-m'], 'divisi_id' => ['nullable', 'string', 'max:26'],
            'q' => ['nullable', 'string', 'max:120'],
            'urut' => ['nullable', 'in:nama,'.implode(',', self::KOLOM)],
            'arah' => ['nullable', 'in:asc,desc']] + HrisHalaman::ATURAN);

        try {
            $rekap = $this->rekapUntuk($me, $d);
            if (! HrisHalaman::diminta($d) && ! array_intersect_key($d, array_flip(['q', 'urut']))) {
                return ApiResponse::ok($rekap);
            }
            $rekap['baris'] = $this->saringBaris($rekap['baris'], $d);
            if (! HrisHalaman::diminta($d)) {
                return ApiResponse::ok($rekap);
            }
            $ringkasan = array_fill_keys([...self::KOLOM, 'telat_menit'], 0);
            foreach ($rekap['baris'] as $b) {
                foreach ($ringkasan as $kolom => $n) {
                    $ringkasan[$kolom] = $n + (int) ($b['total'][$kolom] ?? 0);
                }
            }
            $hasil = HrisHalaman::potong($rekap['baris'], $d);
            $rekap['baris'] = $hasil['data'];

            return ApiResponse::ok($rekap, $hasil['meta'] + ['ringkasan' => $ringkasan]);
        } catch (\Throwable $e) {
            return $this->failure($e);
        }
    }

    /** @return array<string,mixed> the whole month within what `$me` may see */
    private function rekapUntuk(array $me, array $d): array
    {
        if ($this->lingkup->isHr($me)) {
            return $this->rekap->rekap($d['bulan'], null, $d['divisi_id'] ?? null);
        }
        if (! $this->lingkup->isHead($me)) {
            throw new HrisError('forbidden', 'Rekap absensi hanya untuk HR dan Kepala Divisi.', 403);
        }
        $codes = $this->lingkup->headDivisi($me);
        $divisions = HrisDivisi::query()->whereIn('kode', $codes)->get(['id', 'kode']);
        $ids = $divisions->pluck('id')->map(fn ($id) => (string) $id)->all();
        if (($d['divisi_id'] ?? '') !== '' && ! in_array($d['divisi_id'], $ids, true)) {
            throw new HrisError('forbidden', 'Tidak berhak melihat Divisi ini.', 403);
        }

        return $this->rekap->rekap($d['bulan'], $ids, $d['divisi_id'] ?? null);
    }

    /**
     * @param  array<int,array<string,mixed>>  $baris
     * @param  array<string,mixed>  $d
     * @return array<int,array<string,mixed>>
     */
    private function saringBaris(array $baris, array $d): array
    {
        $cari = mb_strtolower(self::s($d['q'] ?? ''));
        if ($cari !== '') {
            $baris = array_values(array_filter($baris, fn (array $b) => str_contains(
                mb_strtolower($b['nama'].' '.($b['divisi'] ?? '').' '.($b['jabatan'] ?? '')), $cari)));
        }
        $urut = self::s($d['urut'] ?? 'nama');
        $arah = self::s($d['arah'] ?? 'asc') === 'desc' ? -1 : 1;
        usort($baris, fn (array $a, array $b) => ($urut === 'nama' ? 0 : ($a['total'][$urut] <=> $b['total'][$urut]) * $arah)
            ?: (mb_strtolower($a['nama']) <=> mb_strtolower($b['nama'])) * ($urut === 'nama' ? $arah : 1)
            ?: ((string) $a['user_id'] <=> (string) $b['user_id']));

        return $baris;
    }

    public function lock(Request $r, string $bulan): JsonResponse
    {
        $me = $this->me($r);

        return $this->run(function () use ($me, $bulan) {
            $this->lingkup->assertHr($me, 'Mengunci periode');

            return $this->meal->kunci($bulan, self::s($me['name']));
        });
    }
}
