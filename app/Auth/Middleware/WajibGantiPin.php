<?php

declare(strict_types=1);

namespace App\Auth\Middleware;

use App\Auth\AccountUser;
use App\Auth\OfficeAccess;
use App\Modules\Account\Services\KunciPinLemah;
use App\Modules\Account\Services\PinWajibGanti;
use App\Support\Api\ApiResponse;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Global `api` middleware (LM-SEC-006, Des 2026). A staff login that must change
 * its PIN (PinWajibGanti: a weak PIN such as 1111, or a PIN set by someone else)
 * reaches only GET /me, PUT /me/pin and logout; every other /api/v1 route answers
 * 403 `pin_wajib_ganti`. Before this, `harusGantiPin` was only a hint the Vue
 * client followed, so a script holding the token could skip it.
 *
 * Off until services.pin_lemah.mulai (the release day the owner sets), so the
 * rollout is a config switch.
 *
 * Machine tokens (abilities other than `*`, e.g. the n8n automation token) are
 * never stopped: they do not log in with the PIN. Requests without a bearer
 * token, or for any other principal (Pekerja Harian), pass untouched.
 */
final class WajibGantiPin
{
    private const BOLEH = ['GET api/v1/me', 'PUT api/v1/me/pin', 'POST api/v1/auth/logout'];

    public function __construct(private readonly OfficeAccess $access, private readonly PinWajibGanti $pinWajib) {}

    public function handle(Request $request, Closure $next): Response
    {
        $mulai = KunciPinLemah::mulai();
        if ($request->bearerToken() === null || ! $mulai || now()->lt($mulai)) {
            return $next($request);
        }
        $user = $request->user('sanctum');
        if (! $user instanceof AccountUser || $user->currentAccessToken()?->abilities !== ['*']) {
            return $next($request);
        }
        $rute = $request->method().' '.$request->route()?->uri();
        if (in_array($rute, self::BOLEH, true)) {
            return $next($request);
        }
        $id = (string) $user->getKey();
        $row = $this->access->userById($id);
        if (! $row || ! $this->pinWajib->harus($id, (string) ($row['pin'] ?? ''))) {
            return $next($request);
        }

        return ApiResponse::error('pin_wajib_ganti', 'Ganti PIN dulu sebelum memakai Office.', 403);
    }
}
