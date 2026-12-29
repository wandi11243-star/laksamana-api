<?php

namespace App\Modules\Reservasi\Http\V1;

use App\Modules\Reservasi\Services\ReservasiMembers;
use App\Support\Api\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class ReservasiMemberController
{
    public function __construct(private readonly ReservasiMembers $members) {}

    public function index(): JsonResponse
    {
        return ApiResponse::ok($this->members->all());
    }

    public function codes(): JsonResponse
    {
        return ApiResponse::ok((object) $this->members->codes());
    }

    public function store(Request $r): JsonResponse
    {
        $phone = $r->input('phone');
        $nama = $r->input('nama');
        if (! is_string($phone) || ! is_string($nama) || trim($nama) === '') {
            return ApiResponse::error('validation_failed', 'Nama dan nomor HP wajib diisi.', 422);
        }
        [$anggota, $baru] = $this->members->register($phone, $nama, (string) $r->user()->name);
        if ($anggota === []) {
            return ApiResponse::error('validation_failed', 'Nomor HP tidak lengkap.', 422);
        }

        return $baru ? ApiResponse::created($anggota) : ApiResponse::ok($anggota);
    }

    public function destroy(string $phone): JsonResponse
    {
        return $this->members->remove($phone)
            ? ApiResponse::ok(['removed' => true])
            : ApiResponse::error('not_found', 'Nomor ini bukan member.', 404);
    }
}
