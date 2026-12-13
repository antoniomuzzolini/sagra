<?php

namespace App\Providers;

use App\Models\Area;
use App\Models\Shift;
use App\Models\ShiftSignup;
use App\Policies\AreaPolicy;
use App\Policies\ShiftPolicy;
use App\Policies\ShiftSignupPolicy;
use App\Support\Access;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Support\Facades\Gate;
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

        // The set-password token alone identifies the person (see
        // NewPasswordController): keep the email out of the link.
        ResetPassword::createUrlUsing(
            fn ($notifiable, string $token) => route('password.reset', ['token' => $token])
        );
    }
}
