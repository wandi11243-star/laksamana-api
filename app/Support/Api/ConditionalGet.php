<?php

namespace App\Support\Api;

use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Conditional GET for /api/v1 reads (api#397).
 *
 * A 200 JSON answer that carries no ETag of its own gets a weak ETag hashed
 * from its body, `Cache-Control: private, no-cache` and `Vary: Authorization`.
 * The browser stores it and revalidates with `If-None-Match`; an unchanged
 * answer comes back as an empty 304 and the browser hands the stored body to
 * `fetch()`, so clients need no change. The server still builds the answer,
 * but the (often large) state documents are not sent again.
 *
 * Responses that already carry an ETag are left alone: there it is the row
 * version clients send back as `If-Match`, and it may not cover every field.
 */
final class ConditionalGet
{
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);
        // Public career answers are never cached (KarirHeaders sets no-store).
        if (! $request->isMethod('GET') || ! $request->is('api/v1/*') || $request->is('api/v1/karir', 'api/v1/karir/*')
            || $response->getStatusCode() !== 200 || ! $response instanceof JsonResponse
            || $response->headers->has('ETag')) {
            return $response;
        }
        $response->setEtag(hash('xxh128', (string) $response->getContent()), true);
        $response->headers->set('Cache-Control', 'private, no-cache');
        $response->setVary('Authorization', false);
        $response->isNotModified($request);

        return $response;
    }
}
