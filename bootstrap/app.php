<?php

use App\Auth\Middleware\BatasiAgenRekrutmen;
use App\Auth\Middleware\BatasiAkunDw;
use App\Auth\Middleware\RequireModule;
use App\Auth\Middleware\WajibGantiPin;
use App\Modules\Automation\Http\Middleware\RequireAutomationToken;
use App\Modules\Hris\Http\Middleware\KarirCors;
use App\Modules\Hris\Http\Middleware\KarirHeaders;
use App\Modules\Hris\Services\HrisError;
use App\Support\Api\ApiResponse;
use App\Support\Api\ConditionalGet;
use App\Support\Legacy\LegacyCors;
use App\Support\Maintenance\RejectModuleWrites;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Middleware\HandleCors;
use Illuminate\Http\Request;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        // Module routes (v1 + legacy) are registered by App\Providers\ModuleServiceProvider.
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->alias([
            'module' => RequireModule::class,
            'maintenance' => RejectModuleWrites::class,
            'automation.token' => RequireAutomationToken::class,
            'karir.header' => KarirHeaders::class,
        ]);
        // Public career paths get their own CORS origins (config laksamana.karir); the rest is unchanged.
        $middleware->replace(HandleCors::class, KarirCors::class);
        // No `login` route exists: API guests never redirect there (they get a
        // JSON 401 via shouldRenderJsonWhen below); web guests fall back to `/`.
        $middleware->redirectGuestsTo(fn (Request $request) => '/');
        // v1 reads answer 304 when the body is unchanged (api#397).
        $middleware->appendToGroup('api', ConditionalGet::class);
        // Pekerja Harian logins (#427) reach only their own HRIS screens.
        $middleware->appendToGroup('api', BatasiAkunDw::class);
        // A recruitment agent's token reaches only the screening routes.
        $middleware->appendToGroup('api', BatasiAgenRekrutmen::class);
        // A login still on a weak or someone else's PIN reaches only /me, PUT /me/pin and logout (LM-SEC-006).
        $middleware->appendToGroup('api', WajibGantiPin::class);
        // Old `<modul>-api-mysql/api.php` URLs: open CORS, no session, no CSRF.
        $middleware->group('legacy', [
            LegacyCors::class,
            SubstituteBindings::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        // Every /api/* request always renders JSON, even without an
        // `Accept: application/json` header, so an unauthenticated API call
        // can never fall into a `Route [login] not defined` redirect.
        $exceptions->shouldRenderJsonWhen(fn (Request $request) => $request->is('api/*'));

        // Every /api/v1 error uses the single v1 envelope {error:{code,message,details}}.
        $isV1 = fn (Request $r) => $r->is('api/v1/*') || $r->is('api/v1');

        $exceptions->render(function (ValidationException $e, Request $r) use ($isV1) {
            return $isV1($r) ? ApiResponse::error('validation_failed', $e->getMessage(), 422, $e->errors()) : null;
        });
        // HRIS service errors thrown before the controller's run() wrapper
        // (auth checks run before validation, so 403 precedes 422) still use
        // the v1 envelope with their own code and status.
        $exceptions->render(function (HrisError $e, Request $r) use ($isV1) {
            return $isV1($r) ? ApiResponse::error($e->errorCode, $e->getMessage(), $e->status, $e->details) : null;
        });
        $exceptions->render(function (AuthenticationException $e, Request $r) use ($isV1) {
            return $isV1($r) ? ApiResponse::error('unauthenticated', 'Login required.', 401) : null;
        });
        $exceptions->render(function (HttpExceptionInterface $e, Request $r) use ($isV1) {
            if (! $isV1($r)) {
                return null;
            }
            $code = match ($e->getStatusCode()) {
                404 => 'not_found', 403 => 'forbidden', 405 => 'method_not_allowed', 429 => 'too_many_requests',
                default => 'http_error',
            };

            return ApiResponse::error($code, $e->getMessage() ?: $code, $e->getStatusCode());
        });
        $exceptions->render(function (Throwable $e, Request $r) use ($isV1) {
            if (! $isV1($r) || config('app.debug')) {
                return null;
            }

            return ApiResponse::error('server_error', 'Internal server error.', 500);
        });
    })->create();
