<?php

declare(strict_types=1);

namespace App\Modules\Hris\Http\V1;

use App\Auth\OfficeAccess;
use App\Modules\Hris\Models\HrisKlaim;
use App\Modules\Hris\Services\HrisError;
use App\Modules\Hris\Services\HrisKlaimService;
use App\Support\Api\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * /api/v1/hris/klaim — crew file reimbursement claims (receipt photo
 * mandatory, exact category), the Kepala Divisi decides first, HR settles.
 * Controllers validate shapes only; the plafon, categories, run month and
 * run lock live in the service. Kasbon/bonus are NOT here (404).
 */
final class HrisKlaimController extends HrisBaseController
{
    public function __construct(
        OfficeAccess $access,
        private readonly HrisKlaimService $klaim,
    ) {
        parent::__construct($access);
    }

    public function index(Request $r): JsonResponse
    {
        $me = $this->me($r);
        $bulan = (string) $r->query('bulan', '');

        return $this->run(fn () => $this->klaim->daftar($me, $bulan));
    }

    public function saya(Request $r): JsonResponse
    {
        $me = $this->me($r);
        $bulan = (string) $r->query('bulan', '');

        return $this->run(fn () => $this->klaim->saya($me, $bulan));
    }

    public function store(Request $r): JsonResponse
    {
        $d = $r->validate([
            'tanggal' => ['required', 'date_format:Y-m-d'],
            'kategori' => ['nullable', 'string', 'max:64'],
            'nominal' => ['nullable', 'numeric'],
            'struk' => ['nullable', 'string', 'max:14000000'],
            'struk_nama' => ['nullable', 'string', 'max:255'],
            'idempotency_key' => ['nullable', 'string', 'max:64'],
        ]);
        $me = $this->me($r);

        try {
            $row = $this->klaim->create($me, $d);
            $dibuat = $this->klaim->dibuat;

            return ApiResponse::ok($this->klaim->shape($row), [], $dibuat ? 201 : 200);
        } catch (\Throwable $e) {
            return $this->failure($e);
        }
    }

    public function struk(Request $r, string $id)
    {
        $me = $this->me($r);
        try {
            $f = $this->klaim->strukBerkas($me, $this->find($id));
        } catch (\Throwable $e) {
            return $this->failure($e);
        }

        return response()->download($f['file'], $f['nama'], [
            'Content-Type' => $f['mime'], 'Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff',
        ]);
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

            return $this->klaim->shape(
                $this->klaim->putuskanKepala($me, $row, $d['status'], $d['nota'] ?? ''));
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

            return $this->klaim->shape(
                $this->klaim->putuskanHr($me, $row, $d['status'], $d['nota'] ?? ''));
        });
    }

    private function find(string $id): HrisKlaim
    {
        $row = HrisKlaim::query()->find($id);
        if (! $row) {
            throw new HrisError('not_found', 'Klaim tidak ada.', 404);
        }

        return $row;
    }
}
