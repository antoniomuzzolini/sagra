<?php

use App\Exceptions\DomainRuleException;
use App\Http\Controllers\HealthController;
use App\Http\Middleware\EnsureManager;
use App\Http\Middleware\EnsureModuleEnabled;
use App\Http\Middleware\EnsureOrganizer;
use App\Http\Middleware\EnsureRegistrationOpen;
use App\Http\Middleware\EnsureStaff;
use App\Http\Middleware\EnsureTermsAccepted;
use App\Http\Middleware\HandleInertiaRequests;
use App\Support\ExceptionAlerts;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Middleware\AddLinkHeadersForPreloadedAssets;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Illuminate\Validation\ValidationException;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
        // For an external monitor (step 3.1): outside the web middleware,
        // so its checks make no session.
        then: function () {
            Route::get('/health', HealthController::class)->name('health');
        },
    )
    ->withMiddleware(function (Middleware $middleware) {
        // Behind a TLS-terminating proxy (e.g. a Cloudflare Tunnel for home
        // self-hosting), trust it so HTTPS and secure cookies are detected
        // correctly. Off unless TRUSTED_PROXIES is set (a VPS with FrankenPHP
        // terminates TLS itself and needs nothing here).
        if ($proxies = env('TRUSTED_PROXIES')) {
            $middleware->trustProxies(at: $proxies === '*' ? '*' : explode(',', $proxies));
        }

        $middleware->web(append: [
            HandleInertiaRequests::class,
            AddLinkHeadersForPreloadedAssets::class,
            // Fieste SaaS: an organizer accepts the terms first (step 8).
            EnsureTermsAccepted::class,
        ]);

        $middleware->alias([
            'organizer' => EnsureOrganizer::class,
            'manager' => EnsureManager::class,
            'staff' => EnsureStaff::class,
            'module' => EnsureModuleEnabled::class,
            'registration' => EnsureRegistrationOpen::class,
        ]);

        // Simple volunteers have no login page: without a valid session the
        // only way in is a fresh magic link (D6/D17). Account holders
        // (organizers, area managers) land on the login page instead.
        $middleware->redirectGuestsTo(function (Request $request) {
            return $request->routeIs('volunteer.*')
                ? route('magic-link.invalid')
                : route('login');
        });

        // Already-signed-in people who hit a guest-only page (login, register,
        // an invite link) go to their own home — role-aware, so a volunteer
        // isn't bounced onto the organizer dashboard they can't open (D19).
        $middleware->redirectUsersTo(function (Request $request) {
            return $request->user()?->isOrganizer()
                ? route('dashboard')
                : route('volunteer.home');
        });
    })
    ->withExceptions(function (Exceptions $exceptions) {
        // A domain rule the request broke is an error on the form, in
        // Italian: a redirect back, never a 500 nor a bare 422 (D35).
        $exceptions->map(
            DomainRuleException::class,
            fn (DomainRuleException $e) => ValidationException::withMessages(['domain' => $e->getMessage()]),
        );
        $exceptions->dontReport(DomainRuleException::class);

        // Every reported error is also mailed to ALERT_EMAIL, throttled
        // (step 3.1). The log keeps it as before.
        $exceptions->report(fn (Throwable $e) => app(ExceptionAlerts::class)->report($e));
    })->create();
