<?php

declare(strict_types=1);

namespace App\Modules\Hris\Http\V1;

use App\Auth\OfficeAccess;
use App\Modules\Hris\Models\HrisLembur;
use App\Modules\Hris\Services\HrisError;
use App\Modules\Hris\Services\HrisLemburService;
use App\Support\Api\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * /api/v1/hris/lembur — crew file overtime (pra-setuju mandatory), the
 * Kepala Divisi decides first, HR settles. Controllers validate shapes
 * only; the caps, rates, eligibility and run month live in the service.
 */
final class HrisLemburController extends HrisBaseController
{
    public function __construct(
        OfficeAccess $access,
        private readonly HrisLemburService $lembur,
    ) {
        parent::__construct($access);
    }

    public function index(Request $r): JsonResponse
    {
        $me = $this->me($r);
        $bulan = (string) $r->query('bulan', '');

        return $this->run(fn () => $this->lembur->daftar($me, $bulan));
    }

    public function saya(Request $r): JsonResponse
    {
        $me = $this->me($r);
        $bulan = (string) $r->query('bulan', '');

        return $this->run(fn () => $this->lembur->saya($me, $bulan));
    }

    public function store(Request $r): JsonResponse
    {
        $d = $r->validate([
            'tanggal' => ['required', 'date_format:Y-m-d'],
            'mulai' => ['required', 'string', 'max:5'],
            'selesai' => ['required', 'string', 'max:5'],
            'alasan' => ['required', 'string', 'max:255'],
            'pra_setuju' => ['nullable', 'boolean'],
            'dispensasi' => ['nullable', 'boolean'],
            'idempotency_key' => ['nullable', 'string', 'max:64'],
        ]);
        $me = $this->me($r);

        try {
            $row = $this->lembur->create($me, $d);
            $dibuat = $this->lembur->dibuat;

            return ApiResponse::ok($this->lembur->shape($row), [], $dibuat ? 201 : 200);
        } catch (\Throwable $e) {
            return $this->failure($e);
        }
    }

    public function kepala(Request $r, string $id): JsonResponse
    {
        $d = $r->validate([
            'status' => ['required', 'string', 'max:24'],
            'nota' => ['nullable', 'string', 'max:255'],
        ]);
        $me = $this->me($r);

        return $this->run(function () use ($me, $id, $d) {
            $row = $this->find($id);

            return $this->lembur->shape(
                $this->lembur->putuskanKepala($me, $row, $d['status'], $d['nota'] ?? ''));
        });
    }

    public function hr(Request $r, string $id): JsonResponse
    {
        $d = $r->validate([
            'status' => ['required', 'string', 'max:24'],
            'nota' => ['nullable', 'string', 'max:255'],
        ]);
        $me = $this->me($r);

        return $this->run(function () use ($me, $id, $d) {
            $row = $this->find($id);

            return $this->lembur->shape(
                $this->lembur->putuskanHr($me, $row, $d['status'], $d['nota'] ?? ''));
        });
    }

    private function find(string $id): HrisLembur
    {
        $row = HrisLembur::query()->find($id);
        if (! $row) {
            throw new HrisError('not_found', 'Lembur tidak ada.', 404);
        }

        return $row;
    }
}
