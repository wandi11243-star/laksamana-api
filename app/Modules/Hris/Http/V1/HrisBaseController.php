<?php

declare(strict_types=1);

namespace App\Modules\Hris\Http\V1;

use App\Auth\OfficeAccess;
use App\Modules\Hris\Services\HrisError;
use App\Support\Api\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Shared v1 plumbing for the HRIS controllers: the token holder as a
 * whoami-shaped identity, and the single error mapping (HrisError carries
 * its own code + status; anything else is a 422 rejection).
 */
abstract class HrisBaseController
{
    /**
     * Plain-RuntimeException texts that may reach the client as-is: static
     * rule/validation wording with no identifiers or internals. Everything
     * else becomes PESAN_GAGAL, so user ids, request ids and backend
     * names can never be probed through this boundary.
     */
    private const PESAN_AMAN = [
        'shiftHari butuh dari & sampai (YYYY-MM-DD)',
        'Sel jadwal tidak valid.',
        'Payload setting kosong/invalid',
        'Pengajuan butuh kru dan tanggal',
        'Persetujuan akhir hanya oleh HRD. Yang bisa dilakukan head: meneruskan pengajuan ini ke HRD.',
        'Pengajuan ini belum disetujui head divisinya, jadi belum bisa disahkan HRD.',
        'Hanya pengajuan yang masih menunggu head yang bisa diteruskan ke HRD.',
        'Langkah pertama milik head divisi kru itu. HRD baru bisa mengesahkan sesudah head meneruskannya.',
        'Pengajuan ini sudah diputus. Muat ulang dulu.',
    ];

    /** Generic answer when a RuntimeException carries anything but PESAN_AMAN. */
    public const PESAN_GAGAL = 'Permintaan tidak dapat diproses. Muat ulang lalu coba lagi.';

    public function __construct(protected readonly OfficeAccess $access) {}

    /** @return array<string,mixed> */
    protected function me(Request $r): array
    {
        return $this->access->profile($this->access->userById((string) $r->user()->getKey()));
    }

    protected static function s(mixed $v): string
    {
        return is_array($v) || is_object($v) ? '' : trim((string) $v);
    }

    protected function run(callable $fn, int $okStatus = 200): JsonResponse
    {
        try {
            return ApiResponse::ok($fn(), [], $okStatus);
        } catch (\Throwable $e) {
            return $this->failure($e);
        }
    }

    /** Whether this exact RuntimeException text may reach the client. */
    public static function bolehTampil(string $pesan): bool
    {
        return in_array($pesan, self::PESAN_AMAN, true);
    }

    protected function failure(\Throwable $e): JsonResponse
    {
        if ($e instanceof HrisError) {
            return ApiResponse::error($e->errorCode, $e->getMessage(), $e->status, $e->details);
        }
        // Database errors are RuntimeExceptions too, but their message names
        // hosts, databases and SQL: log it, never send it to the client.
        if ($e instanceof \RuntimeException && ! $e instanceof \PDOException) {
            report($e);

            return ApiResponse::error('rejected',
                self::bolehTampil($e->getMessage()) ? $e->getMessage() : self::PESAN_GAGAL, 422);
        }
        report($e);

        return ApiResponse::error('server_error', 'Internal server error.', 500);
    }
}
