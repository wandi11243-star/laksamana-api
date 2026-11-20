<?php

declare(strict_types=1);

namespace App\Modules\Hris\Http\V1;

use App\Auth\OfficeAccess;
use App\Modules\Hris\Services\HrisError;
use App\Modules\Hris\Services\HrisLingkup;
use App\Modules\Hris\Services\HrisTalentaImporService;
use App\Support\Api\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

final class HrisTalentaImporController extends HrisBaseController
{
    public function __construct(OfficeAccess $access, private readonly HrisLingkup $scope, private readonly HrisTalentaImporService $impor)
    {
        parent::__construct($access);
    }

    private function authorizeImport(array $me): void
    {
        $id = (string) ($me['id'] ?? '');
        if (! $this->access->isModuleAdmin($id, 'hris') && ! $this->access->isSuperadmin($id) && $this->scope->headDivisi($me) === []) {
            throw new HrisError('forbidden', 'Impor Talenta hanya untuk Admin Modul HRIS dan Kepala Divisi.', 403);
        }
    }

    public function preview(Request $request): JsonResponse
    {
        $me = $this->me($request);
        $this->authorizeImport($me);
        $data = $request->validate(['berkas' => ['required', 'file', 'max:12288', 'mimes:xlsx']]);

        return $this->run(fn () => $this->impor->preview($data['berkas']->getRealPath(), $me, $this->scope));
    }

    public function pemetaan(Request $request, string $id): JsonResponse
    {
        $me = $this->me($request);
        $this->authorizeImport($me);
        $data = $request->validate([
            'karyawan' => ['sometimes', 'array'], 'karyawan.*' => ['string', 'max:64'],
            'shift' => ['sometimes', 'array'], 'shift.*' => ['string', 'max:32'],
            'pilihan' => ['sometimes', 'array'], 'pilihan.*' => ['string', 'in:KEEP,REPLACE,EXCLUDE'],
            'kecualikan' => ['sometimes', 'array'], 'kecualikan.*' => ['string', 'max:64'],
            'versi_pemetaan' => ['sometimes', 'array'], 'versi_pemetaan.*' => ['integer', 'min:0'],
        ]);

        return $this->run(fn () => $this->impor->pemetaan($id, $me, $data, $this->scope));
    }

    public function commit(Request $request, string $id): JsonResponse
    {
        $me = $this->me($request);
        $this->authorizeImport($me);
        $data = $request->validate(['token' => ['required', 'string', 'size:64'], 'operation_id' => ['required', 'string', 'max:64']]);

        return $this->run(fn () => $this->impor->commit($id, $data['token'], $data['operation_id'], $me, $this->scope));
    }

    public function batal(Request $request, string $id): JsonResponse
    {
        $me = $this->me($request);
        $this->authorizeImport($me);

        return $this->run(fn () => $this->impor->undo($id, $me, $this->scope));
    }

    public function index(Request $request): JsonResponse
    {
        $me = $this->me($request);
        $this->authorizeImport($me);
        $isAdmin = $this->access->isModuleAdmin((string) $me['id'], 'hris') || $this->access->isSuperadmin((string) $me['id']);
        $page = max(1, (int) $request->query('page', 1));
        $perPage = min(100, max(1, (int) $request->query('per_page', 20)));
        $query = DB::connection('core')->table('hris_roster_impor');
        if (! $isAdmin) {
            $query->where(function ($q) use ($me) {
                $q->where('actor_id', $me['id'])->orWhereIn('id', DB::connection('core')->table('hris_roster_impor_sel')
                    ->select('impor_id')->whereIn('divisi', $this->scope->headDivisi($me)));
            });
        }
        $total = (clone $query)->count();
        $rows = $query->orderByDesc('created_at')->offset(($page - 1) * $perPage)->limit($perPage)
            ->get(['id', 'tanggal_dari', 'tanggal_sampai', 'status', 'actor_name', 'created_at', 'needs_review_reason', 'simpan_id', 'undo_simpan_id']);

        return ApiResponse::ok($rows, ['page' => $page, 'per_page' => $perPage, 'total' => $total]);
    }

    public function show(Request $request, string $id): JsonResponse
    {
        $me = $this->me($request);
        $this->authorizeImport($me);
        $isAdmin = $this->access->isModuleAdmin((string) $me['id'], 'hris') || $this->access->isSuperadmin((string) $me['id']);
        $query = DB::connection('core')->table('hris_roster_impor')->where('id', $id);
        if (! $isAdmin) {
            $query->where(function ($q) use ($id, $me) {
                $q->where('actor_id', $me['id'])->orWhereIn('id', DB::connection('core')->table('hris_roster_impor_sel')
                    ->select('impor_id')->where('impor_id', $id)->whereIn('divisi', $this->scope->headDivisi($me)));
            });
        }
        $row = $query->first();
        if (! $row) {
            return ApiResponse::error('not_found', 'Impor tidak ditemukan.', 404);
        }
        if ($row->status === 'PREVIEW' && $row->actor_id === (string) $me['id']) {
            return $this->run(fn () => $this->impor->resume($id, $me, $this->scope));
        }

        $cells = DB::connection('core')->table('hris_roster_impor_sel')->where('impor_id', $id);
        if (! $isAdmin) {
            $cells->whereIn('divisi', $this->scope->headDivisi($me));
        }
        $cellRows = $cells->orderBy('tanggal')->orderBy('user_id')->get(['user_id', 'tanggal', 'divisi', 'before_cell', 'target_cell'])
            ->map(fn ($cell) => ['user_id' => $cell->user_id, 'tanggal' => $cell->tanggal, 'divisi' => $cell->divisi,
                'sebelum' => $cell->before_cell === null ? null : json_decode($cell->before_cell, true), 'target' => json_decode($cell->target_cell, true)]);

        return ApiResponse::ok(['id' => $row->id, 'status' => $row->status, 'tanggal_dari' => $row->tanggal_dari,
            'tanggal_sampai' => $row->tanggal_sampai, 'issues' => $isAdmin || $row->actor_id === $me['id'] ? json_decode($row->issues ?? '[]', true) : [],
            'jumlah_sel' => $cellRows->count(), 'sel' => $cellRows,
            'needs_review_reason' => $row->needs_review_reason, 'simpan_id' => $row->simpan_id, 'undo_simpan_id' => $row->undo_simpan_id,
            'can_recover' => $row->status === 'APPLYING' && $row->actor_id === (string) $me['id'],
            'recovery' => $row->status === 'APPLYING' && $row->actor_id === (string) $me['id']
                ? ['token' => $row->preview_token, 'operation_id' => $row->operation_id] : null]);
    }
}
