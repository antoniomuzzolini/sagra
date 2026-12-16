<?php

namespace App\Providers;

use App\Models\Area;
use App\Models\ManualNotice;
use App\Models\Person;
use App\Models\Shift;
use App\Models\ShiftSignup;
use App\Policies\AreaPolicy;
use App\Policies\ManualNoticePolicy;
use App\Policies\ShiftPolicy;
use App\Policies\ShiftSignupPolicy;
use App\Support\Access;
use App\Support\PreviousKeysSessionGuard;
use App\Support\TenantContext;
use Illuminate\Auth\AuthManager;
use Illuminate\Auth\Events\Authenticated;
use Illuminate\Auth\Events\CurrentDeviceLogout;
use Illuminate\Auth\Events\Login;
use Illuminate\Auth\Events\Logout;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        // Controllers take the request's Access as a parameter (step 9.1).
        $this->app->bind(Access::class, fn ($app) => Access::of($app->make('request')));

        // The association of the request or the job (ADR-003, step 10.1):
        // scoped, so each starts with none.
        $this->app->scoped(TenantContext::class);

        Auth::resolved(fn (AuthManager $auth) => $auth->extend('session', $this->sessionGuard(...)));
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // Who may act on the core's records (ADR-005, step 9.3). The
        // modules register theirs in their own providers.
        Gate::policy(Area::class, AreaPolicy::class);
        Gate::policy(Shift::class, ShiftPolicy::class);
        Gate::policy(ShiftSignup::class, ShiftSignupPolicy::class);
        Gate::policy(ManualNotice::class, ManualNoticePolicy::class);

        $this->bootTenantContext();

        // The set-password token alone identifies the person (see
        // NewPasswordController): keep the email out of the link.
        ResetPassword::createUrlUsing(
            fn ($notifiable, string $token) => route('password.reset', ['token' => $token])
        );
    }

    /**
     * The 'session' driver: Laravel's guard, built as
     * AuthManager::createSessionDriver builds it, plus APP_PREVIOUS_KEYS for
     * the remember cookie (see PreviousKeysSessionGuard).
     *
     * @param  array<string, mixed>  $config
     */
    private function sessionGuard(Application $app, string $name, array $config): PreviousKeysSessionGuard
    {
        $guard = new PreviousKeysSessionGuard(
            $name,
            $app['auth']->createUserProvider($config['provider'] ?? null),
            $app['session.store'],
            rehashOnLogin: $app['config']->get('hashing.rehash_on_login', true),
            timeboxDuration: $app['config']->get('auth.timebox_duration', 200000),
            hashKey: $app['config']->get('app.key'),
        );
        $guard->setPreviousHashKeys($app['config']->get('app.previous_keys', []));
        $guard->setCookieJar($app['cookie']);
        $guard->setDispatcher($app['events']);
        $guard->setRequest($app->refresh('request', $guard, 'setRequest'));

        if (isset($config['remember'])) {
            $guard->setRememberDuration($config['remember']);
        }

        return $guard;
    }

    /**
     * Sets the association of the request from the person the guard
     * resolves (ADR-003, step 10.1). It is set from the session
     * (Authenticated) or from the remember cookie alone, which fires only
     * Login. The auth middleware runs before the route binds its records.
     * A queued job carries the context it was queued in, and the worker sets
     * it again before unserializing the job's models.
     */
    private function bootTenantContext(): void
    {
        Event::listen([Authenticated::class, Login::class], function (Authenticated|Login $event) {
            if ($event->user instanceof Person) {
                app(TenantContext::class)->enter($event->user->tenant_id);
            }
        });
        Event::listen([Logout::class, CurrentDeviceLogout::class], fn () => app(TenantContext::class)->leave());

        Queue::createPayloadUsing(fn () => [TenantContext::PAYLOAD_KEY => app(TenantContext::class)->toPayload()]);
        Event::listen(JobProcessing::class, fn (JobProcessing $event) => app(TenantContext::class)
            ->fromPayload($event->job->payload()[TenantContext::PAYLOAD_KEY] ?? null));
    }
}
