<?php

namespace App\Providers;

use App\Modules\Tenant\Services\TenantContext;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->scoped(TenantContext::class);
        //
    }

    public function boot(): void
    {
        RateLimiter::for('api', function (Request $request) {
            $user = $request->user();

            if ($user !== null) {
                return Limit::perMinute(
                    (int) config('api.rate_limits.authenticated')
                )->by('user:'.$user->getAuthIdentifier());
            }

            return Limit::perMinute(
                (int) config('api.rate_limits.guest')
            )->by('ip:'.$request->ip());
        });

        RateLimiter::for('login', function (Request $request) {
            $email = $request->input('email');

            $normalized = is_string($email)
                ? mb_strtolower(trim($email))
                : '';

            $identity = hash(
                'sha256',
                $normalized.'|'.$request->ip()
            );

            return [
                Limit::perMinute(30)
                    ->by('login-ip:'.$request->ip()),

                Limit::perMinute(5)
                    ->by('login-identity:'.$identity),
            ];
        });

        RateLimiter::for('health', function (Request $request) {
            return Limit::perMinute(
                (int) config('api.rate_limits.health')
            )->by('health:'.$request->ip());
        });
    }
}
