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
 * ability below. That token does everything in recruitment (owner, 31 Des
 * 2026); every other /api/v1 route answers 403 `agen_tidak_berhak`.
 *
 * HrisLingkup treats this token as HR, which is safe only because of this
 * list: a route opened here is open to the agent with HR's rights. Konversi
 * stays closed: it creates an employee account and a salary structure.
 */
final class BatasiAgenRekrutmen
{
    public const ABILITY = 'hris:agen-rekrutmen';

    private const REKRUTMEN = '#^api/v1/hris/(permintaan|lowongan|rekrutmen|lamaran|wawancara|penawaran|kandidat|karir)(/|$)#';

    private const TERTUTUP = [
        'GET api/v1/hris/lamaran/{id}/konversi',
        'POST api/v1/hris/lamaran/{id}/konversi',
        // Our paid AI; the agent reads with its own and sends it to analisa/hasil.
        'POST api/v1/hris/lamaran/{id}/analisa',
        'POST api/v1/hris/rekrutmen/analisa-cv',
    ];

    /** Read or needed by the recruitment screens themselves. */
    private const PENDUKUNG = [
        'GET api/v1/me',
        'POST api/v1/auth/logout',
        'GET api/v1/hris/me/today',
        'GET api/v1/hris/settings',
        // Names and positions only, for "Posisi di struktur organisasi".
        'GET api/v1/hris/kelola/struktur',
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
        $uri = (string) $request->route()?->uri();
        $cara = $request->isMethod('HEAD') ? 'GET' : $request->method();
        $rekrutmen = ! in_array($cara.' '.$uri, self::TERTUTUP, true) && preg_match(self::REKRUTMEN, $uri) === 1;
        if (! $rekrutmen && ! in_array($cara.' '.$uri, self::PENDUKUNG, true)) {
            return ApiResponse::error('agen_tidak_berhak', 'Akun agen tidak boleh memakai bagian ini.', 403);
        }

        return $next($request);
    }
}
