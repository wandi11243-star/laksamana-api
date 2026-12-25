<?php

namespace App\Modules\Ticketing\Http\Middleware;

use App\Auth\OfficeAccess;
use App\Modules\Ticketing\Services\ReservasiSeller;
use App\Support\Api\ApiResponse;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * On writes, after `module:`. Someone let in by the Event module (or another
 * module named here) passes; someone let in by Reservasi alone must also hold
 * that panel's right to edit, so a view-only role cannot write by hand.
 */
class RequireTicketSeller
{
    public function __construct(private readonly OfficeAccess $access, private readonly ReservasiSeller $seller) {}

    public function handle(Request $request, Closure $next, string ...$also): Response
    {
        $id = (string) $request->user()->getKey();
        foreach (['event', ...$also] as $module) {
            if ($this->access->hasModule($id, $module)) {
                return $next($request);
            }
        }

        return $this->seller->may($id) ? $next($request)
            : ApiResponse::error('role_not_allowed', 'Peran Anda di Reservasi hanya boleh melihat tiket event.', 403);
    }
}
