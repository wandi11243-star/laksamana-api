<?php

declare(strict_types=1);

namespace App\Auth\Middleware;

use App\Support\Api\ApiResponse;
use Closure;
use Illuminate\Http\Request;
use Laravel\Sanctum\PersonalAccessToken;
use Symfony\Component\HttpFoundation\Response;

/**
 * Global `api` middleware. The login of a recruitment agent (a bot account
 * listed in the HRIS setting `agenRekrutmen`) gets a token with only the
 * ability below. That token screens applicants and puts them into the
 * Pipeline; every other /api/v1 route answers 403 `agen_tidak_berhak`, so no
 * salary, attendance or employee data is ever within its reach.
 *
 * HrisLingkup treats this token as HR, which is safe only because of this
 * list: a route added here is open to the agent with HR's rights.
 */
final class BatasiAgenRekrutmen
{
    public const ABILITY = 'hris:agen-rekrutmen';

    private const BOLEH = [
        'GET api/v1/me',
        'POST api/v1/auth/logout',
        'GET api/v1/hris/me/today',
        'GET api/v1/hris/settings',
        'GET api/v1/hris/lowongan',
        'GET api/v1/hris/rekrutmen/analisa-cv',
        'GET api/v1/hris/lamaran',
        'GET api/v1/hris/lamaran/{id}',
        'GET api/v1/hris/lamaran/{id}/cv',
        'POST api/v1/hris/lamaran/{id}/analisa',
        'POST api/v1/hris/lamaran/{id}/tahap',
    ];

    public static function adalahAgen(Request $request): bool
    {
        $token = $request->user('sanctum')?->currentAccessToken();

        return $token instanceof PersonalAccessToken && in_array(self::ABILITY, (array) $token->abilities, true);
    }

    public function handle(Request $request, Closure $next): Response
    {
        if ($request->bearerToken() === null || ! self::adalahAgen($request)) {
            return $next($request);
        }
        $cara = $request->isMethod('HEAD') ? 'GET' : $request->method();
        if (! in_array($cara.' '.$request->route()?->uri(), self::BOLEH, true)) {
            return ApiResponse::error('agen_tidak_berhak', 'Akun agen hanya bisa menyaring calon dan memasukkannya ke Pipeline.', 403);
        }

        return $next($request);
    }
}
