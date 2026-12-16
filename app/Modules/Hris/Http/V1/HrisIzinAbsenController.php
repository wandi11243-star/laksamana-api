<?php

declare(strict_types=1);

namespace App\Modules\Hris\Http\V1;

use App\Auth\OfficeAccess;
use App\Modules\Hris\Services\HrisIzinAbsen;
use App\Support\Api\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Who may change attendance. Superadmin only (the route gate). */
final class HrisIzinAbsenController extends HrisBaseController
{
    public function __construct(OfficeAccess $access, private readonly HrisIzinAbsen $izin)
    {
        parent::__construct($access);
    }

    public function index(): JsonResponse
    {
        return ApiResponse::ok(['userIds' => $this->izin->semua()]);
    }

    public function update(Request $r): JsonResponse
    {
        $d = $r->validate([
            'userId' => ['required', 'string', 'max:64'],
            'boleh' => ['required', 'boolean'],
        ]);
        $userId = trim($d['userId']);
        if (! $this->access->userById($userId)) {
            return ApiResponse::error('not_found', 'Akun tidak ditemukan.', 404);
        }

        return ApiResponse::ok(['userIds' => $this->izin->atur($userId, (bool) $d['boleh'])]);
    }
}
