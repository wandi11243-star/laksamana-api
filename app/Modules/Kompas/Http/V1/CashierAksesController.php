<?php

namespace App\Modules\Kompas\Http\V1;

use App\Auth\OfficeAccess;
use App\Modules\Kompas\Services\CashierAkses;
use App\Modules\Kompas\Services\CashierAksesConflict;
use App\Support\Api\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * /api/v1/kompas/cashier/access — Cashier › Kelola Akses: {officeUserId: [closed screen keys]}.
 * Every holder of the module `cashier` reads it (the menu needs it); only a
 * Cashier module admin writes it. The version is the document hash (If-Match or ?version=).
 * It hides screens in the app; the data endpoints stay open to every cashier holder.
 */
class CashierAksesController
{
    public function __construct(
        private readonly CashierAkses $akses,
        private readonly OfficeAccess $access,
    ) {}

    public function show(Request $r): JsonResponse
    {
        if (! $this->access->hasModule((string) $r->user()->getKey(), 'cashier')) {
            return ApiResponse::error('module_not_granted', 'Needs module cashier.', 403);
        }

        return self::out($this->akses->document());
    }

    /** Body: {"value": {officeUserId: [screen keys]}} — the COMPLETE document. */
    public function put(Request $r): JsonResponse
    {
        if (! $this->access->isModuleAdmin((string) $r->user()->getKey(), 'cashier')) {
            return ApiResponse::error('forbidden', 'Hanya admin modul Cashier yang boleh mengatur akses halaman.', 403);
        }
        $body = json_decode((string) $r->getContent(), true);
        if (! is_array($body) || ! array_key_exists('value', $body) || ! is_array($body['value'])) {
            return ApiResponse::error('validation_failed', 'Send {"value": {...}}.', 422);
        }
        $h = $r->header('If-Match');
        $v = is_string($h) && $h !== '' ? trim($h, ' "W/') : $r->query('version');
        if (! is_string($v) || $v === '') {
            return ApiResponse::error('version_required', 'Send the version you edited as If-Match (or ?version=).', 428);
        }
        try {
            return self::out($this->akses->put($body['value'], $v));
        } catch (CashierAksesConflict $e) {
            return ApiResponse::error('version_conflict', 'Changed by someone else. Reload and apply your change again.', 409, ['current' => $e->current]);
        }
    }

    /** @param array{value:object,version:string} $d */
    private static function out(array $d): JsonResponse
    {
        return ApiResponse::ok($d['value'], ['version' => $d['version']], 200, ['ETag' => '"'.$d['version'].'"']);
    }
}
