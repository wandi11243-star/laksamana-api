<?php

namespace App\Modules\Stock\Http;

use App\Modules\Stock\Services\StockPeran;
use App\Support\Api\ApiResponse;
use App\Support\Legacy\Sesi;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Route guard for Purchasing writes by screen role (StockPeran):
 * `PeranPurchasing::class.':database,hpp'` = the caller's Purchasing role must
 * "Boleh ubah" the `database` screen, unless it holds the `hpp` Modul.
 * Pages and passing Modul may list several with `|`. The old Panel guarded
 * this in the browser only; legacy routes stay that way.
 */
class PeranPurchasing
{
    public function __construct(private readonly StockPeran $peran, private readonly Sesi $sesi) {}

    public function handle(Request $request, Closure $next, string $pages, string $lolos = ''): Response
    {
        if (! $this->peran->bolehUbahPurchasing($this->sesi->user(), $pages, explode('|', $lolos))) {
            return ApiResponse::error('forbidden', 'Peran Purchasing kamu hanya boleh melihat halaman ini.', 403);
        }

        return $next($request);
    }
}
