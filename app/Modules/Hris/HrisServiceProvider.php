<?php

declare(strict_types=1);

namespace App\Modules\Hris;

use App\Modules\Hris\Services\CutiEntitlement;
use App\Modules\Hris\Services\CvScreener;
use App\Modules\Hris\Services\DbCalendar;
use App\Modules\Hris\Services\DefaultCutiEntitlement;
use App\Modules\Hris\Services\HrisCalendar;
use App\Modules\Hris\Services\HrisPush;
use App\Modules\Hris\Services\KarirKlien;
use App\Modules\Hris\Services\MetaMuseSparkScreener;
use App\Support\Api\ApiResponse;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

/**
 * The HRIS module (greenfield on `core`, ADR-0009): attendance, and later
 * leave/PH, meal allowance, People Score, the perhatian box, recruitment
 * and onboarding. There is no legacy route and no importer — other modules' data
 * is reached in-process through their own services.
 *
 * `ModuleServiceProvider` auto-loads `routes/v1.php`; this provider only
 * binds the swappable interfaces.
 */
class HrisServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // B2: the calendar reads hris_kalender (B1 bound the false stub).
        $this->app->scoped(HrisCalendar::class, DbCalendar::class);
        // B2: quota from settings until the contract rules land (TODO mentor).
        $this->app->scoped(CutiEntitlement::class, DefaultCutiEntitlement::class);
        // B5: AI screening behind an interface (provider: Meta Muse Spark).
        $this->app->scoped(CvScreener::class, MetaMuseSparkScreener::class);
    }

    public function boot(): void
    {
        // Push to the crew when their request is decided (owner request, Dec 2026).
        HrisPush::pasang();

        // Public career website (recruitment Phase 4). Keyed by the hashed caller address, see KarirKlien.
        $tolak = fn (string $pesan) => fn (Request $r, array $headers) => ApiResponse::error('terlalu_sering', $pesan, 429)
            ->withHeaders($headers);
        RateLimiter::for('karir-kirim', fn (Request $r) => Limit::perHour(10)->by(KarirKlien::ipHash($r))
            ->response($tolak('Terlalu banyak kiriman dari jaringan ini. Coba lagi dalam satu jam.')));
        RateLimiter::for('karir-baca', fn (Request $r) => Limit::perMinute(120)->by(KarirKlien::ipHash($r))
            ->response($tolak('Terlalu banyak permintaan. Coba lagi sebentar.')));
        RateLimiter::for('karir-undangan', fn (Request $r) => Limit::perMinute(30)->by(KarirKlien::ipHash($r))
            ->response($tolak('Terlalu banyak permintaan. Coba lagi sebentar.')));
    }
}
