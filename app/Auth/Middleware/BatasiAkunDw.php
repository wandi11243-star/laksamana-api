<?php

declare(strict_types=1);

namespace App\Auth\Middleware;

use App\Modules\Hris\Models\HrisDwAkun;
use App\Support\Api\ApiResponse;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Global `api` middleware (#427). A Pekerja Harian principal (HrisDwAkun) is
 * not a User and holds no module, so on every /api/v1 route but the DW crew
 * screens it answers 403 `dw_tidak_berhak`: no module, account, menu, news or
 * other HRIS endpoint ever runs for it, whatever middleware that route has.
 *
 * Allowed: HRIS me/today, me/dw-jadwal, me/dw-riwayat, me/dw-upah, me/dw-koreksi(+batal), faces/me(+cek, +tambah), POST punches
 * (the service refuses it: "Absen DW belum aktif") and auth/logout, PUT me/pin.
 * Requests without a bearer token, or for any other principal, pass untouched.
 */
final class BatasiAkunDw
{
    private const BOLEH = ['api/v1/hris/me/today', 'api/v1/hris/me/dw-jadwal', 'api/v1/hris/me/dw-riwayat', 'api/v1/hris/me/dw-upah',
        'api/v1/hris/me/dw-koreksi', 'api/v1/hris/me/dw-koreksi/{id}/batal', 'api/v1/hris/faces/me',
        'api/v1/hris/koreksi-absen/{id}/foto',
        'api/v1/hris/faces/me/cek', 'api/v1/hris/faces/me/tambah', 'api/v1/auth/logout',
        'api/v1/me/pin'];

    public function handle(Request $request, Closure $next): Response
    {
        if ($request->bearerToken() === null || ! ($request->user('sanctum') instanceof HrisDwAkun)) {
            return $next($request);
        }
        $uri = (string) $request->route()?->uri();
        $punch = $uri === 'api/v1/hris/punches' && $request->isMethod('POST');
        if ($punch || in_array($uri, self::BOLEH, true)) {
            return $next($request);
        }

        return ApiResponse::error('dw_tidak_berhak', 'Fitur ini belum tersedia untuk akun pekerja harian.', 403);
    }
}
