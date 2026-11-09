<?php

declare(strict_types=1);

namespace App\Modules\Hris\Http\V1;

use App\Auth\OfficeAccess;
use App\Modules\Hris\Models\HrisLamaran;
use App\Modules\Hris\Models\HrisWawancara;
use App\Modules\Hris\Services\HrisError;
use App\Modules\Hris\Services\HrisLingkup;
use App\Modules\Hris\Services\HrisWawancaraService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class HrisWawancaraController extends HrisBaseController
{
    public function __construct(OfficeAccess $access, private readonly HrisLingkup $lingkup, private readonly HrisWawancaraService $wawancara)
    {
        parent::__construct($access);
    }

    private function hr(Request $r, string $action): array
    {
        $me = $this->me($r);
        if (! $this->lingkup->isHr($me) && ! $this->access->isSuperadmin(self::s($me['id'] ?? ''))) {
            throw new HrisError('forbidden', $action.' hanya bisa dilakukan HR atau superadmin.', 403);
        }

        return $me;
    }

    private function findLamaran(string $id): HrisLamaran
    {
        return HrisLamaran::query()->find($id) ?? throw new HrisError('not_found', 'Lamaran tidak ada.', 404);
    }

    private function findWawancara(string $id): HrisWawancara
    {
        return HrisWawancara::query()->find($id) ?? throw new HrisError('not_found', 'Jadwal wawancara tidak ada.', 404);
    }

    public function jadwal(Request $r): JsonResponse
    {
        try {
            $this->hr($r, 'Melihat jadwal');
        } catch (\Throwable $e) {
            return $this->failure($e);
        } $d = $r->validate(['rentang' => ['sometimes', 'in:hari_ini,minggu_ini']]);

        return $this->run(fn () => $this->wawancara->jadwal($d['rentang'] ?? 'hari_ini'));
    }

    public function store(Request $r, string $id): JsonResponse
    {
        try {
            $me = $this->hr($r, 'Menjadwalkan wawancara');
        } catch (\Throwable $e) {
            return $this->failure($e);
        }
        $d = $r->validate(['jenis' => ['required', 'in:WAWANCARA,COBA_KERJA'], 'tanggal' => ['required', 'date_format:Y-m-d'], 'jam' => ['required', 'date_format:H:i'], 'lokasi' => ['required', 'string', 'max:190'], 'yang_dibawa' => ['nullable', 'string', 'max:190'], 'pesan' => ['sometimes', 'nullable', 'string', 'max:1000'], 'buka_wa' => ['sometimes', 'boolean'], 'berubah' => ['required', 'integer', 'min:1']]);

        return $this->run(fn () => $this->wawancara->jadwalkan($me, $this->findLamaran($id), $d), 201);
    }

    public function pratinjau(Request $r, string $id): JsonResponse
    {
        try {
            $this->hr($r, 'Melihat pratinjau wawancara');
        } catch (\Throwable $e) {
            return $this->failure($e);
        }
        $d = $r->validate(['jenis' => ['required', 'in:WAWANCARA,COBA_KERJA'], 'tanggal' => ['required', 'date_format:Y-m-d'], 'jam' => ['required', 'date_format:H:i'], 'lokasi' => ['required', 'string', 'max:190'], 'yang_dibawa' => ['nullable', 'string', 'max:190'], 'pesan' => ['sometimes', 'nullable', 'string', 'max:1000']]);

        return $this->run(fn () => $this->wawancara->pratinjau($this->findLamaran($id), $d));
    }

    public function update(Request $r, string $id): JsonResponse
    {
        try {
            $me = $this->hr($r, 'Mengubah jadwal');
        } catch (\Throwable $e) {
            return $this->failure($e);
        }
        $d = $r->validate(['tanggal' => ['required', 'date_format:Y-m-d'], 'jam' => ['required', 'date_format:H:i'], 'lokasi' => ['required', 'string', 'max:190'], 'yang_dibawa' => ['nullable', 'string', 'max:190'], 'berubah' => ['required', 'integer', 'min:1']]);

        return $this->run(fn () => $this->wawancara->ubah($me, $this->findWawancara($id), $d));
    }

    public function hasil(Request $r, string $id): JsonResponse
    {
        try {
            $me = $this->hr($r, 'Mencatat hasil wawancara');
        } catch (\Throwable $e) {
            return $this->failure($e);
        }
        $d = $r->validate(['datang' => ['required', 'boolean'], 'kriteria' => ['sometimes', 'array'], 'kriteria.*.label' => ['required', 'string', 'max:120'], 'kriteria.*.skor' => ['required', 'integer', 'min:1', 'max:5'], 'catatan' => ['nullable', 'string', 'max:1000'], 'kesimpulan' => ['nullable', 'in:LANJUT,PERTIMBANGKAN,TIDAK'], 'berubah' => ['required', 'integer', 'min:1']]);

        return $this->run(fn () => $this->wawancara->catatHasil($me, $this->findWawancara($id), $d));
    }

    public function batal(Request $r, string $id): JsonResponse
    {
        try {
            $me = $this->hr($r, 'Membatalkan jadwal');
        } catch (\Throwable $e) {
            return $this->failure($e);
        }
        $d = $r->validate(['catatan' => ['nullable', 'string', 'max:500'], 'berubah' => ['required', 'integer', 'min:1']]);

        return $this->run(fn () => $this->wawancara->batal($me, $this->findWawancara($id), $d));
    }
}
