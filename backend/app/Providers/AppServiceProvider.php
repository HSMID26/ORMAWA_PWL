<?php

namespace App\Providers;

use App\Models\User;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\ServiceProvider;
use Illuminate\Validation\Rules\Password;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        //
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // 1. Generate URL https saat production / FORCE_HTTPS. Redirect HTTP->HTTPS ditangani
        //    SecurityHeadersMiddleware (tidak lagi memalsukan server HTTPS=on — AUD-H09).
        if (app()->environment('production') || config('app.force_https')) {
            URL::forceScheme('https');
        }

        // 2. Set Strong Global Password Policy (min 8 chars, letters, numbers)
        Password::defaults(function () {
            return Password::min(8)
                ->letters()
                ->numbers();
        });

        // 3. Implicitly grant "Super Admin" role all permissions
        Gate::before(function ($user, $ability) {
            return $user->hasRole('Super Admin') ? true : null;
        });

        // 4. Password Reset URL Configuration
        ResetPassword::createUrlUsing(function (User $user, string $token) {
            $frontendUrl = rtrim((string) config('app.frontend_url'), '/');
            return "{$frontendUrl}/reset-password?token={$token}&email=" . urlencode($user->email);
        });
    }
}
