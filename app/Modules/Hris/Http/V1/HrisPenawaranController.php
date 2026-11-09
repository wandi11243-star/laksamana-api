<?php

declare(strict_types=1);

namespace App\Modules\Hris\Http\V1;

use App\Auth\OfficeAccess;
use App\Modules\Hris\Models\HrisLamaran;
use App\Modules\Hris\Models\HrisLowongan;
use App\Modules\Hris\Models\HrisPenawaran;
use App\Modules\Hris\Services\HrisError;
use App\Modules\Hris\Services\HrisLingkup;
use App\Modules\Hris\Services\HrisPenawaranService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final class HrisPenawaranController extends HrisBaseController
{
    public function __construct(OfficeAccess $access, private readonly HrisLingkup $lingkup, private readonly HrisPenawaranService $penawaran)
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

    private function findPenawaran(string $id): HrisPenawaran
    {
        return HrisPenawaran::query()->find($id) ?? throw new HrisError('not_found', 'Penawaran tidak ada.', 404);
    }

    public function store(Request $r, string $id): JsonResponse
    {
        try {
            $me = $this->hr($r, 'Membuat penawaran');
        } catch (\Throwable $e) {
            return $this->failure($e);
        }
        $l = $this->findLamaran($id);
        $low = HrisLowongan::query()->findOrFail($l->lowongan_id);
        $minimumNominal = $low->jenis_kerja === 'KARYAWAN' ? 0 : 1;
        $d = $r->validate(['posisi' => ['sometimes', 'string', 'max:120'], 'nominal' => [$low->jenis_kerja === 'KARYAWAN' ? 'nullable' : 'required', 'integer', 'min:'.$minimumNominal],
            'rincian' => ['nullable', 'array'],
            'satuan' => ['required', 'in:BULAN,HARI,SHIFT'], 'tanggal_mulai' => ['required', 'date_format:Y-m-d'],
            'catatan' => ['nullable', 'string', 'max:1000'], 'pesan' => ['nullable', 'string', 'max:1000'],
            'buka_wa' => ['sometimes', 'boolean'], 'berubah' => ['required', 'integer', 'min:1']]);

        return $this->run(fn () => $this->penawaran->buat($me, $l, $d), 201);
    }

    public function pratinjau(Request $r, string $id): JsonResponse
    {
        try {
            $this->hr($r, 'Melihat pratinjau penawaran');
        } catch (\Throwable $e) {
            return $this->failure($e);
        }
        $l = $this->findLamaran($id);
        $low = HrisLowongan::query()->findOrFail($l->lowongan_id);
        $minimumNominal = $low->jenis_kerja === 'KARYAWAN' ? 0 : 1;
        $d = $r->validate(['posisi' => ['sometimes', 'string', 'max:120'], 'nominal' => [$low->jenis_kerja === 'KARYAWAN' ? 'nullable' : 'required', 'integer', 'min:'.$minimumNominal],
            'rincian' => ['nullable', 'array'],
            'satuan' => ['required', 'in:BULAN,HARI,SHIFT'], 'tanggal_mulai' => ['required', 'date_format:Y-m-d'],
            'catatan' => ['nullable', 'string', 'max:1000'], 'pesan' => ['nullable', 'string', 'max:1000']]);

        return $this->run(fn () => $this->penawaran->pratinjau($l, $d));
    }

    public function jawab(Request $r, string $id): JsonResponse
    {
        try {
            $me = $this->hr($r, 'Mencatat jawaban penawaran');
        } catch (\Throwable $e) {
            return $this->failure($e);
        }
        $d = $r->validate(['jawaban' => ['required', 'in:TERIMA,TOLAK,UBAH'], 'catatan' => ['nullable', 'string', 'max:500'],
            'lewat_kuota' => ['sometimes', 'boolean'], 'berubah' => ['required', 'integer', 'min:1']]);

        return $this->run(fn () => $this->penawaran->jawab($me, $this->findPenawaran($id), $d));
    }

    public function surat(Request $r, string $id): Response|JsonResponse
    {
        try {
            $this->hr($r, 'Mengunduh surat penawaran');
        } catch (\Throwable $e) {
            return $this->failure($e);
        }
        try {
            return $this->penawaran->suratPdf($this->findPenawaran($id));
        } catch (\Throwable $e) {
            return $this->failure($e);
        }
    }
}
