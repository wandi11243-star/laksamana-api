<?php

declare(strict_types=1);

namespace App\Modules\Hris\Http\V1;

use App\Auth\OfficeAccess;
use App\Modules\Hris\Models\HrisPengajuan;
use App\Modules\Hris\Services\HrisError;
use App\Modules\Hris\Services\HrisLingkup;
use App\Modules\Hris\Services\HrisRequestService;
use App\Support\Api\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * /api/v1/hris — CUTI/PH/IZIN requests (L1). Crew file their own; Kepala
 * Divisi decides first; HRD decides second and writes the Jadwal cells.
 * Reads and cancels are scoped by Lingkup.
 */
final class HrisRequestController extends HrisBaseController
{
    public function __construct(
        OfficeAccess $access,
        private readonly HrisRequestService $pengajuan,
        private readonly HrisLingkup $lingkup,
    ) {
        parent::__construct($access);
    }

    public function index(Request $r): JsonResponse
    {
        $d = $r->validate([
            'user' => ['nullable', 'string', 'max:64'],
            'status' => ['nullable', 'string', 'max:16'],
            'jenis' => ['nullable', 'string', 'max:8'],
            'q' => ['nullable', 'string', 'max:120'],
            'page' => ['nullable', 'integer', 'min:1'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:500'],
        ]);
        $me = $this->me($r);

        try {
            $req = self::s($d['user'] ?? '');
            $scope = $this->lingkup->scopeUsers($me, $req === '' ? null : $req);
            if (! isset($d['page']) && ! isset($d['per_page'])) {
                return ApiResponse::ok($this->pengajuan->list($scope, $d['status'] ?? null, $d['jenis'] ?? null, null, null, $me, $d['q'] ?? null));
            }
            $hasil = $this->pengajuan->list($scope, $d['status'] ?? null, $d['jenis'] ?? null,
                (int) ($d['page'] ?? 1), (int) ($d['per_page'] ?? 500), $me, $d['q'] ?? null);

            return ApiResponse::ok($hasil['data'], $hasil['meta']);
        } catch (\Throwable $e) {
            return $this->failure($e);
        }
    }

    public function preview(Request $r): JsonResponse
    {
        $d = $r->validate([
            'jenis' => ['required', 'string', 'max:8'],
            'dari' => ['required', 'date_format:Y-m-d'],
            'sampai' => ['nullable', 'date_format:Y-m-d'],
        ]);
        $me = $this->me($r);

        try {
            return ApiResponse::ok($this->pengajuan->preview($me, $d));
        } catch (\Throwable $e) {
            return $this->failure($e);
        }
    }

    public function store(Request $r): JsonResponse
    {
        $d = $r->validate([
            'jenis' => ['required', 'string', 'max:8'],
            'izin_jenis_id' => ['nullable', 'string', 'max:64'],
            'dari' => ['required', 'date_format:Y-m-d'],
            'sampai' => ['nullable', 'date_format:Y-m-d'],
            'alasan' => ['required', 'string', 'max:500'],
            'lampiran' => ['nullable', 'string', 'max:14000000'],
            'lampiran_nama' => ['nullable', 'string', 'max:180'],
            'idempotency_key' => ['nullable', 'string', 'max:64'],
        ]);
        $me = $this->me($r);

        try {
            $row = $this->pengajuan->create($me, $d);
            $dibuat = $this->pengajuan->dibuat;

            return ApiResponse::ok($this->pengajuan->shape($row, $me), [], $dibuat ? 201 : 200);
        } catch (\Throwable $e) {
            return $this->failure($e);
        }
    }

    public function show(Request $r, string $id): JsonResponse
    {
        $me = $this->me($r);

        return $this->run(function () use ($me, $id) {
            $row = $this->find($id);
            $this->lingkup->assertCanSee($me, $row->user_id);

            return $this->pengajuan->shape($row, $me);
        });
    }

    public function lampiran(Request $r, string $id)
    {
        $me = $this->me($r);
        $row = HrisPengajuan::query()->find($id);
        if (! $row) {
            return ApiResponse::error('not_found', 'Pengajuan tidak ada.', 404);
        }
        try {
            $this->lingkup->assertCanSee($me, $row->user_id);
        } catch (\Throwable $e) {
            return $this->failure($e);
        }
        if ($row->jenis === 'IZIN' && $this->pengajuan->isBuktiRahasia($row->izin_jenis_id)) {
            $meId = trim((string) ($me['id'] ?? ''));
            $isOwner = $meId !== '' && $meId === (string) $row->user_id;
            $isHr = $this->lingkup->isHr($me);
            if (! $isOwner && ! $isHr) {
                return ApiResponse::error('forbidden', 'Bukti pengajuan ini bersifat rahasia dan hanya dapat diakses oleh HR dan pemohon.', 403);
            }
        }
        $f = $this->pengajuan->lampiranPath($id);
        if ($f === null) {
            return ApiResponse::error('not_found', 'Lampiran tidak ada.', 404);
        }

        return response()->download($f['file'], $f['nama'], [
            'Content-Type' => $f['mime'], 'Cache-Control' => 'private, max-age=3600',
        ]);
    }

    /** Cancel (requester while waiting; HR also after approval, with refund). */
    public function destroy(Request $r, string $id): JsonResponse
    {
        $d = $r->validate([
            'berubah' => ['nullable', 'integer'],
            'version' => ['nullable', 'integer'],
        ]);
        $me = $this->me($r);
        $berubah = isset($d['berubah']) ? (int) $d['berubah']
            : (isset($d['version']) ? (int) $d['version'] : null);

        return $this->run(function () use ($me, $id, $berubah) {
            $row = $this->find($id);
            $this->lingkup->assertCanSee($me, $row->user_id);

            return $this->pengajuan->shape($this->pengajuan->cancel($me, $row, $berubah)->loadMissing('tahapan'), $me);
        });
    }

    /** Decide (head step, then HRD step; or the policy snapshot step). */
    public function decide(Request $r, string $id): JsonResponse
    {
        $d = $r->validate([
            'status' => ['required', 'string', 'max:16'],
            'nota' => ['nullable', 'string', 'max:255'],
            'tahap_id' => ['nullable', 'string', 'max:26'],
            'berubah' => ['nullable', 'integer'],
            'version' => ['nullable', 'integer'],
        ]);
        $me = $this->me($r);
        $berubah = isset($d['berubah']) ? (int) $d['berubah']
            : (isset($d['version']) ? (int) $d['version'] : null);
        $tahapId = isset($d['tahap_id']) && $d['tahap_id'] !== '' ? (string) $d['tahap_id'] : null;

        return $this->run(function () use ($me, $id, $d, $berubah, $tahapId) {
            $row = $this->find($id);
            $hasil = $this->pengajuan->shape(
                $this->pengajuan->decide($me, $row, $d['status'], $d['nota'] ?? '', $berubah, $tahapId)->loadMissing('tahapan'),
                $me
            );

            return $hasil;
        });
    }

    private function find(string $id): HrisPengajuan
    {
        $row = HrisPengajuan::query()->with('tahapan')->find($id);
        if (! $row) {
            throw new HrisError('not_found', 'Pengajuan tidak ada.', 404);
        }

        return $row;
    }
}
