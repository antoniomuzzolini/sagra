<?php

namespace App\Providers;

use App\Support\Access;
use Illuminate\Auth\Notifications\ResetPassword;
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
        // The set-password token alone identifies the person (see
        // NewPasswordController): keep the email out of the link.
        ResetPassword::createUrlUsing(
            fn ($notifiable, string $token) => route('password.reset', ['token' => $token])
        );
    }
}
