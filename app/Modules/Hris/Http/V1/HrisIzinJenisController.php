<?php

declare(strict_types=1);

namespace App\Modules\Hris\Http\V1;

use App\Auth\OfficeAccess;
use App\Modules\Hris\Services\HrisIzinJenisService;
use App\Modules\Hris\Services\HrisLingkup;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** /api/v1/hris/izin-jenis: crew read active kinds, HR manages them. */
final class HrisIzinJenisController extends HrisBaseController
{
    public function __construct(
        OfficeAccess $access,
        private readonly HrisIzinJenisService $jenis,
        private readonly HrisLingkup $lingkup,
    ) {
        parent::__construct($access);
    }

    public function index(Request $r): JsonResponse
    {
        $me = $this->me($r);
        $semua = $r->boolean('semua') && $this->lingkup->isHr($me);

        return $this->run(fn () => $this->jenis->daftar($semua));
    }

    public function store(Request $r): JsonResponse
    {
        $me = $this->me($r);
        $d = $this->aturan($r);

        return $this->run(fn () => $this->jenis->shape($this->jenis->simpan($me, $d)));
    }

    public function update(Request $r, string $id): JsonResponse
    {
        $me = $this->me($r);
        $d = $this->aturan($r);

        return $this->run(fn () => $this->jenis->shape($this->jenis->simpan($me, $d, $id)));
    }

    /** @return array<string,mixed> */
    private function aturan(Request $r): array
    {
        return $r->validate([
            'nama' => ['nullable', 'string', 'max:120'],
            'dibayar' => ['nullable', 'boolean'],
            'batas_dibayar_hari' => ['nullable', 'integer', 'min:0'],
            'tanpa_kepala' => ['nullable', 'boolean'],
            'bukti_rahasia' => ['nullable', 'boolean'],
            'bukti_galeri' => ['nullable', 'boolean'],
            'mundur_koreksi' => ['nullable', 'boolean'],
            'wajib_bukti' => ['nullable', 'boolean'],
            'aktif' => ['nullable', 'boolean'],
            'urutan' => ['nullable', 'integer'],
        ]);
    }
}
