<?php

declare(strict_types=1);

namespace App\Modules\Hris\Http\V1;

use App\Auth\OfficeAccess;
use App\Modules\Hris\Services\HrisAksesHalaman;
use App\Support\Api\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Kelola Akses per page. Superadmin only (the route gate), like account/users. */
final class HrisAksesHalamanController extends HrisBaseController
{
    public function __construct(OfficeAccess $access, private readonly HrisAksesHalaman $akses)
    {
        parent::__construct($access);
    }

    public function index(): JsonResponse
    {
        // An empty map must stay a JSON object, not [].
        return ApiResponse::ok((object) $this->akses->semua());
    }

    public function update(Request $r): JsonResponse
    {
        $d = $r->validate([
            'userId' => ['required', 'string', 'max:64'],
            'halaman' => ['required', 'string', 'max:80', 'regex:'.HrisAksesHalaman::POLA_HALAMAN],
            'boleh' => ['required', 'boolean'],
        ]);
        $userId = trim($d['userId']);
        if (! $this->access->userById($userId)) {
            return ApiResponse::error('not_found', 'Akun tidak ditemukan.', 404);
        }

        return ApiResponse::ok([
            'userId' => $userId,
            'halamanDitutup' => $this->akses->atur($userId, $d['halaman'], (bool) $d['boleh']),
        ]);
    }
}
