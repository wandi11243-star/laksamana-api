<?php

namespace App\Modules\Stock\Http\V1;

use App\Modules\Stock\Services\StockAcc;
use App\Support\Api\ApiResponse;
use App\Support\Legacy\Sesi;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use stdClass;

/**
 * /api/v1/stock/approvals — Approval Order (ACC Head) of the shopping form,
 * see StockAcc and docs/api/stock.md. The caller is the Bearer user, read
 * through Sesi (whoami shape: keterangan, adminModules, headDivisi).
 */
class StockAccController
{
    public function __construct(private readonly StockAcc $acc, private readonly Sesi $sesi) {}

    /** {head, admin, tersedia, menunggu, riwayat, milik}. */
    public function index(): JsonResponse
    {
        $u = $this->sesi->user();
        if (! $u) {
            return ApiResponse::error('unauthenticated', 'Sesi tidak dikenali.', 401);
        }

        return ApiResponse::ok($this->acc->daftar($u));
    }

    /** Body {keputusan: setuju|tolak, alasan? (required to reject), orders?: [{qty, unit?}] by row position}. */
    public function decide(Request $r, string $id): JsonResponse
    {
        $b = json_decode((string) $r->getContent());
        if (! $b instanceof stdClass) {
            return ApiResponse::error('validation_failed', 'The body must be a JSON object.', 422);
        }
        $u = $this->sesi->user();
        if (! $u) {
            return ApiResponse::error('unauthenticated', 'Sesi tidak dikenali.', 401);
        }

        return self::jawab($this->acc->putus($u, $id, $b));
    }

    /** The requester withdraws their own waiting request. */
    public function cancel(string $id): JsonResponse
    {
        $u = $this->sesi->user();
        if (! $u) {
            return ApiResponse::error('unauthenticated', 'Sesi tidak dikenali.', 401);
        }

        return self::jawab($this->acc->batal($u, $id));
    }

    private static function jawab(array $res): JsonResponse
    {
        if ($res['status'] === 'success') {
            return ApiResponse::ok(array_diff_key($res, ['status' => 1]));
        }

        return match ($res['code'] ?? 'invalid') {
            'not_found' => ApiResponse::error('not_found', $res['message'], 404),
            'forbidden' => ApiResponse::error('forbidden', $res['message'], 403),
            'decided' => ApiResponse::error('already_decided', $res['message'], 409),
            default => ApiResponse::error('validation_failed', $res['message'], 422),
        };
    }
}
