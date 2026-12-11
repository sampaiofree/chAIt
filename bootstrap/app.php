<?php

use App\Http\Middleware\EnsureAccountActive;
use App\Http\Middleware\EnsurePasswordChanged;
use App\Http\Middleware\HandleAppearance;
use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\ResolveTenant;
use App\Http\Middleware\TrackWorkspaceActivity;
use App\Services\Uazapi\UazapiDeferredException;
use Illuminate\Auth\Middleware\Authorize;
use Illuminate\Contracts\Auth\Middleware\AuthenticatesRequests;
use Illuminate\Contracts\Session\Middleware\AuthenticatesSessions;
use Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Foundation\Http\Middleware\HandlePrecognitiveRequests;
use Illuminate\Http\Middleware\AddLinkHeadersForPreloadedAssets;
use Illuminate\Http\Request;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Routing\Middleware\ThrottleRequestsWithRedis;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\View\Middleware\ShareErrorsFromSession;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
        channels: __DIR__.'/../routes/channels.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->encryptCookies(except: ['appearance', 'sidebar_state']);

        $middleware->validateCsrfTokens(except: ['webhooks/uazapi/*']);

        // JSON property names and equality values must survive exactly as selected.
        $webhookConfiguration = fn (Request $request): bool => $request->is('workspaces/*/webhooks', 'workspaces/*/webhooks/*', 'workspaces/*/flows', 'workspaces/*/flows/*', 'agencia/cadastros-automaticos*', 'agencia/cadastros-automaticos/*', 'webhooks/agencia-cadastros/*');
        $middleware->trimStrings(except: [$webhookConfiguration]);
        $middleware->convertEmptyStringsToNull(except: [$webhookConfiguration]);

        // Inertia 3 inserts itself immediately after the session unless already
        // present. Tenant selection must precede its shared props and bindings.
        $middleware->priority([
            HandlePrecognitiveRequests::class,
            EncryptCookies::class,
            AddQueuedCookiesToResponse::class,
            StartSession::class,
            ResolveTenant::class,
            EnsurePasswordChanged::class,
            Inertia\Middleware::class,
            ShareErrorsFromSession::class,
            AuthenticatesRequests::class,
            ThrottleRequests::class,
            ThrottleRequestsWithRedis::class,
            AuthenticatesSessions::class,
            SubstituteBindings::class,
            Authorize::class,
        ]);

        $middleware->web(append: [
            ResolveTenant::class,
            EnsurePasswordChanged::class,
            EnsureAccountActive::class,
            TrackWorkspaceActivity::class,
            HandleAppearance::class,
            HandleInertiaRequests::class,
            // Bound response headers on full page loads; HTML keeps all preloads.
            AddLinkHeadersForPreloadedAssets::using(10),
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->render(function (UazapiDeferredException $error, Request $request) {
            if ($request->expectsJson()) {
                return response()->json([
                    'message' => 'O provedor está ocupado. Aguarde e tente novamente.',
                    'data' => ['status' => 'deferred', 'retry_after' => max(1, $error->delay)],
                ], $error->reason === 'read_error' ? 503 : 429)->header('Retry-After', max(1, $error->delay));
            }
        });
    })->create();
