<?php

declare(strict_types=1);

namespace App\Modules\Hris\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Headers for every public /api/v1/karir route. Nothing here may be cached by
 * a shared cache; the invitation routes carry a token in the path, so they
 * also stop the browser from leaking it through the Referer header.
 */
final class KarirHeaders
{
    public function handle(Request $request, Closure $next, string $profil = ''): Response
    {
        $response = $next($request);
        $response->headers->set('Cache-Control', 'no-store');
        if ($profil === 'undangan') {
            $response->headers->set('Referrer-Policy', 'no-referrer');
        }

        return $response;
    }
}
