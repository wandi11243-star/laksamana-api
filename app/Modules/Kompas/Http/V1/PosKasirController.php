<?php

namespace App\Modules\Kompas\Http\V1;

use App\Auth\OfficeAccess;
use App\Modules\Kompas\Services\PosKasir;
use App\Support\Api\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * /api/v1/kompas/pos — POS (cashier app) shared storage (see docs/api/kompas.md "POS").
 *
 * The old POS kept orders in each browser's localStorage; the server is the
 * shared copy every cashier device polls (15s). localStorage stays as the
 * offline queue on the client. Version rule: saving one order sends the
 * version the client loaded (If-Match / ?version=); a mismatched stored
 * version returns 409 with the server row. NO DELETE anywhere.
 */
class PosKasirController
{
    public function __construct(
        private readonly PosKasir $pos,
        private readonly OfficeAccess $access,
    ) {}

    private function gate(Request $r): ?JsonResponse
    {
        $uid = (string) $r->user()->getKey();

        return $this->access->hasModule($uid, 'pos') ? null
            : ApiResponse::error('module_not_granted', 'Needs module pos.', 403);
    }

    private function actor(Request $r): string
    {
        $id = (string) $r->user()->getKey();

        return (string) ($this->access->userById($id)['name'] ?? $id);
    }

    private static function version(Request $r): int
    {
        $h = $r->header('If-Match');
        $v = is_string($h) && $h !== '' ? trim($h, ' "W/') : $r->query('version', $r->json('base'));

        return is_numeric($v) ? (int) $v : 0;
    }

    /** GET /pos/orders?dari=YYYY-MM-DD — orders since `dari` + all open ones + shared setting. */
    public function orders(Request $r): JsonResponse
    {
        if ($denied = $this->gate($r)) {
            return $denied;
        }
        $out = $this->pos->list((string) $r->query('dari', ''));

        return ApiResponse::ok($out, ['version' => $out['ver']]);
    }

    /** POST /pos/orders {order, base?} — save one order; stale base → 409 with the server row. */
    public function saveOrder(Request $r): JsonResponse
    {
        if ($denied = $this->gate($r)) {
            return $denied;
        }
        $out = $this->pos->simpan($r->json('order'), self::version($r), $this->actor($r));
        if (empty($out['ok'])) {
            if (! empty($out['konflik'])) {
                return ApiResponse::error('version_conflict', (string) ($out['error'] ?? 'Order ini sudah diubah di perangkat lain.'),
                    409, ['server' => $out['server'] ?? null]);
            }

            return ApiResponse::error('invalid_request', (string) ($out['error'] ?? 'ditolak'), 422);
        }
        unset($out['ok']);

        return ApiResponse::ok($out, [], 201);
    }

    /** POST /pos/orders/{id}/void — POS module admin, with a required version. */
    public function voidOrder(Request $r, string $id): JsonResponse
    {
        if ($denied = $this->gate($r)) {
            return $denied;
        }
        $uid = (string) $r->user()->getKey();
        if (! $this->access->isModuleAdmin($uid, 'pos')) {
            return ApiResponse::error('forbidden', 'Hanya admin modul POS yang boleh melakukan void.', 403);
        }
        $version = self::version($r);
        if ($version <= 0) {
            return ApiResponse::error('precondition_required', 'Versi order wajib diisi.', 428);
        }
        $out = $this->pos->voidOrder($id, $version, $r->json('alasan'), $this->actor($r), $uid);
        if (empty($out['ok'])) {
            if (! empty($out['konflik'])) {
                return ApiResponse::error('version_conflict', $out['error'], 409, ['server' => $out['server']]);
            }

            return ApiResponse::error(! empty($out['missing']) ? 'not_found' : 'invalid_request', $out['error'], ! empty($out['missing']) ? 404 : 422);
        }
        unset($out['ok']);

        return ApiResponse::ok($out);
    }

    /** PUT /pos/setting {users, menu?, menuBaru?, sc?, pb1?} — shared setting; module admin of pos only. */
    public function putSetting(Request $r): JsonResponse
    {
        if ($denied = $this->gate($r)) {
            return $denied;
        }
        $uid = (string) $r->user()->getKey();
        if (! $this->access->isModuleAdmin($uid, 'pos')) {
            return ApiResponse::error('forbidden', 'Hanya admin modul POS yang boleh mengubah setelan bersama.', 403);
        }
        $out = $this->pos->settingSimpan($r->json()->all(), $this->actor($r));
        if (empty($out['ok'])) {
            return ApiResponse::error('invalid_request', (string) ($out['error'] ?? 'ditolak'), 422);
        }
        unset($out['ok']);

        return ApiResponse::ok($out);
    }

    /** GET /pos/backup — whole POS state as a backup file. */
    public function backup(Request $r): JsonResponse
    {
        if ($denied = $this->gate($r)) {
            return $denied;
        }

        return ApiResponse::ok($this->pos->ekspor());
    }

    /** POST /pos/restore {orders?, setting?} — ADD-ONLY restore; existing ids are skipped. */
    public function restore(Request $r): JsonResponse
    {
        if ($denied = $this->gate($r)) {
            return $denied;
        }
        $uid = (string) $r->user()->getKey();
        if (! $this->access->isModuleAdmin($uid, 'pos')) {
            return ApiResponse::error('forbidden', 'Hanya admin modul POS yang boleh memulihkan cadangan.', 403);
        }
        $out = $this->pos->impor($r->json('orders'), $r->json('setting'), $this->actor($r));
        if (empty($out['ok'])) {
            return ApiResponse::error('invalid_request', (string) ($out['error'] ?? 'ditolak'), 422,
                array_intersect_key($out, ['baru' => 1, 'ada' => 1, 'tolak' => 1]));
        }
        unset($out['ok']);

        return ApiResponse::ok($out, [], 201);
    }
}
