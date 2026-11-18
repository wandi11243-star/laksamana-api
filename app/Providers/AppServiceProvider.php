<?php

namespace App\Providers;

use App\Auth\AccountRepository;
use App\Auth\AccountUser;
use App\Auth\CoreAccountRepository;
use App\Auth\CorePersonalAccessToken;
use App\Modules\Hris\Models\HrisDwAkun;
use App\Modules\Hris\Services\HrisDwAkunService;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\ServiceProvider;
use Laravel\Sanctum\Sanctum;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // Identity cutover (#44): same repository contract, core tables behind it.
        // Resolved per call, so switching DB_ACCOUNT_CONNECTION back rolls back.
        $this->app->bind(AccountRepository::class,
            fn () => AccountRepository::onCore() ? new CoreAccountRepository : new AccountRepository);
    }

    public function boot(): void
    {
        // Tokens live in `core`; their owners in the legacy account DB.
        Sanctum::usePersonalAccessTokenModel(CorePersonalAccessToken::class);
        Relation::morphMap(['office_user' => AccountUser::class, 'dw_akun' => HrisDwAkun::class]);

        // A deactivated Office account loses API access immediately, like legacy sessions.
        Sanctum::authenticateAccessTokensUsing(
            fn ($token, bool $isValid) => $isValid && match (true) {
                $token->tokenable instanceof AccountUser => $token->tokenable->isActive(),
                // #427: a DW login is valid only while its row is on AND the DW is still AKTIF in the DW module
                // (checked on every DW request, so a change in the old Office bites at once).
                $token->tokenable instanceof HrisDwAkun => $token->tokenable->aktif
                    && app(HrisDwAkunService::class)->dwMasihAktif((string) $token->tokenable->dw_id),
                default => false,
            }
        );
    }
}
