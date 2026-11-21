<?php

declare(strict_types=1);

namespace App\Modules\Hris\Http\Middleware;

use Closure;
use Illuminate\Http\Middleware\HandleCors;

/**
 * Replaces the framework's global HandleCors. Everything outside
 * /api/v1/karir keeps the stock behaviour (config/cors.php). On the public
 * career paths only the origins in `laksamana.karir.origins` are allowed, and
 * the origins in CORS_ALLOWED_ORIGINS are not.
 */
final class KarirCors extends HandleCors
{
    public function handle($request, Closure $next)
    {
        if (! $request->is('api/v1/karir', 'api/v1/karir/*')) {
            return parent::handle($request, $next);
        }

        $asli = (array) config('cors', []);
        config(['cors' => array_replace($asli, [
            'paths' => ['api/v1/karir', 'api/v1/karir/*'],
            'allowed_origins' => (array) config('laksamana.karir.origins', []),
            'allowed_methods' => ['GET', 'POST', 'OPTIONS'],
            'allowed_headers' => ['Content-Type', 'Accept', 'X-Requested-With'],
            'exposed_headers' => [],
            'max_age' => 600,
            'supports_credentials' => false,
        ])]);

        try {
            return parent::handle($request, $next);
        } finally {
            config(['cors' => $asli]);
        }
    }
}
