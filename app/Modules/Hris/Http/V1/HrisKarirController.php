<?php

declare(strict_types=1);

namespace App\Modules\Hris\Http\V1;

use App\Modules\Hris\Services\HrisError;
use App\Modules\Hris\Services\HrisKarirService;
use App\Modules\Hris\Services\KarirKlien;
use App\Support\Api\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;

/**
 * /api/v1/karir — the public career website. No login, no module grant.
 * Rate limits, headers and CORS are set on the routes (see routes/v1.php),
 * every rule lives in HrisKarirService. Errors use the v1 envelope; an
 * unexpected failure is logged and answered without detail.
 */
final class HrisKarirController
{
    public function __construct(private readonly HrisKarirService $karir) {}

    private function run(callable $fn, int $status = 200): JsonResponse
    {
        try {
            return ApiResponse::ok($fn(), [], $status);
        } catch (HrisError $e) {
            return ApiResponse::error($e->errorCode, $e->getMessage(), $e->status, $e->details);
        } catch (\Throwable $e) {
            report($e);

            return ApiResponse::error('server_error', 'Terjadi gangguan. Coba lagi sebentar lagi.', 500);
        }
    }

    /** POST answers carry their own status (201 new, 200 repeated). */
    private function kirim(callable $fn): JsonResponse
    {
        try {
            $hasil = $fn();

            return ApiResponse::ok($hasil['data'], [], $hasil['status']);
        } catch (HrisError $e) {
            return ApiResponse::error($e->errorCode, $e->getMessage(), $e->status, $e->details);
        } catch (\Throwable $e) {
            report($e);

            return ApiResponse::error('server_error', 'Terjadi gangguan. Coba lagi sebentar lagi.', 500);
        }
    }

    private static function cv(Request $r): ?UploadedFile
    {
        $f = $r->file('cv');

        return $f instanceof UploadedFile ? $f : null;
    }

    public function daftar(Request $r): JsonResponse
    {
        return $this->run(fn () => $this->karir->daftar($r->only(['q', 'divisi', 'jenis', 'waktu'])));
    }

    public function detail(string $slug): JsonResponse
    {
        return $this->run(fn () => $this->karir->detail($slug));
    }

    public function persetujuan(): JsonResponse
    {
        return $this->run(fn () => $this->karir->persetujuan());
    }

    public function lamaran(Request $r): JsonResponse
    {
        return $this->kirim(fn () => $this->karir->kirimLamaran($r->except('cv'), self::cv($r), KarirKlien::ipHash($r)));
    }

    public function status(Request $r): JsonResponse
    {
        return $this->run(fn () => $this->karir->status($r->only(['nomor_bukti', 'hp']), KarirKlien::ipHash($r)));
    }

    public function infoUndangan(string $token): JsonResponse
    {
        return $this->run(fn () => $this->karir->infoUndangan($token));
    }

    public function kirimUndangan(Request $r, string $token): JsonResponse
    {
        return $this->kirim(fn () => $this->karir->kirimUndangan($token, $r->except('cv'), self::cv($r), KarirKlien::ipHash($r)));
    }
}
