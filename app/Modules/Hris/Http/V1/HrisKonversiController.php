<?php

declare(strict_types=1);

namespace App\Modules\Hris\Http\V1;

use App\Auth\OfficeAccess;
use App\Modules\Hris\Models\HrisLamaran;
use App\Modules\Hris\Models\HrisLowongan;
use App\Modules\Hris\Services\HrisError;
use App\Modules\Hris\Services\HrisKonversiService;
use App\Modules\Hris\Services\HrisLingkup;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class HrisKonversiController extends HrisBaseController
{
    public function __construct(
        OfficeAccess $access,
        private readonly HrisLingkup $lingkup,
        private readonly HrisKonversiService $konversi,
    ) {
        parent::__construct($access);
    }

    private function hr(Request $r): array
    {
        $me = $this->me($r);
        if (! $this->lingkup->isHr($me) && ! $this->access->isSuperadmin(self::s($me['id'] ?? ''))) {
            throw new HrisError('forbidden', 'Konversi hanya bisa dilakukan HR atau superadmin.', 403);
        }

        return $me;
    }

    private function lamaran(string $id): HrisLamaran
    {
        return HrisLamaran::query()->find($id) ?? throw new HrisError('not_found', 'Lamaran tidak ada.', 404);
    }

    public function pratinjau(Request $r, string $id): JsonResponse
    {
        try {
            $this->hr($r);
        } catch (\Throwable $e) {
            return $this->failure($e);
        }

        return $this->run(fn () => $this->konversi->pratinjau($this->lamaran($id)));
    }

    public function jalankan(Request $r, string $id): JsonResponse
    {
        try {
            $me = $this->hr($r);
        } catch (\Throwable $e) {
            return $this->failure($e);
        }
        $lamaranAwal = $this->lamaran($id);
        $lowonganAwal = HrisLowongan::query()->find($lamaranAwal->lowongan_id);
        if ($lowonganAwal?->jenis_kerja === 'PEKERJA_HARIAN') {
            $d = $r->validate(['pakai_dw_id' => ['nullable', 'string', 'max:32'], 'berubah' => ['required', 'integer', 'min:1']]);

            return $this->run(fn () => $this->konversi->jalankanPekerjaHarian($me, $lamaranAwal, $d));
        }
        $d = $r->validate([
            'jabatan_id' => ['required', 'string', 'max:26'],
            'status_kerja' => ['required', 'in:PROBATION,KONTRAK,TETAP,MAGANG'],
            'tanggal_mulai' => ['required', 'date_format:Y-m-d'],
            'pin' => ['nullable', 'regex:/^$|^\d{4,6}$/'],
            'pakai_user_id' => ['nullable', 'string', 'max:64'],
            'gaji_pokok' => ['nullable', 'integer', 'min:0'],
            'berubah' => ['required', 'integer', 'min:1'],
        ]);
        $d['berubah'] = $d['berubah'];

        return $this->run(function () use ($me, $id, $d) {
            $lamaran = $this->lamaran($id);

            return $this->konversi->jalankanKaryawan($me, $lamaran, $d);
        });
    }
}
