<?php

declare(strict_types=1);

namespace App\Modules\Hris\Http\V1;

use App\Auth\OfficeAccess;
use App\Modules\Hris\Services\HrisDwAkunService;
use App\Support\Api\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * /api/v1/hris/dw/{dwId}/akun — HRD manages the HRIS login of one Pekerja
 * Harian (#427), plus the DW's own "Jadwal shift saya". The HRD rule is the
 * DW module's own (DwService::isHrd); the DW's own screens need only a token.
 */
final class HrisDwAkunController extends HrisBaseController
{
    public function __construct(OfficeAccess $access, private readonly HrisDwAkunService $akun)
    {
        parent::__construct($access);
    }

    /** Account state for one DW (never the PIN). */
    public function show(Request $r, string $dwId): JsonResponse
    {
        $me = $this->me($r);

        try {
            $this->akun->assertHrd($me, 'Melihat akun HRIS pekerja harian');

            return ApiResponse::ok($this->akun->status($dwId));
        } catch (\Throwable $e) {
            return $this->tolak($e);
        }
    }

    /** Create the login, or reset its PIN when it already exists. The PIN is in this answer only. */
    public function siapkan(Request $r, string $dwId): JsonResponse
    {
        $me = $this->me($r);
        try {
            $this->akun->assertHrd($me, 'Membuat atau mereset akun HRIS pekerja harian');
            $out = $this->akun->siapkan($dwId, self::s($me['name'] ?? ''));
        } catch (\Throwable $e) {
            return $this->tolak($e);
        }

        return ApiResponse::ok($out + ['status' => $this->akun->status($dwId)], [], $out['baru'] ? 201 : 200);
    }

    /** "Jadwal shift saya": the caller's approved DW assignments, 7 days back to 30 ahead. */
    public function jadwalSaya(Request $r): JsonResponse
    {
        $me = $this->me($r);

        return $this->run(fn () => $this->akun->jadwalSaya(self::s($me['id'] ?? '')));
    }

    private function tolak(\Throwable $e): JsonResponse
    {
        // DwService::assertHrd throws the legacy `tidak_berhak:` RuntimeException.
        if ($e instanceof \RuntimeException && str_starts_with($e->getMessage(), 'tidak_berhak:')) {
            return ApiResponse::error('forbidden', trim(substr($e->getMessage(), 13)), 403);
        }

        return $this->failure($e);
    }
}
