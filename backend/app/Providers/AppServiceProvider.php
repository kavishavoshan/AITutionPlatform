<?php

namespace App\Providers;

use App\Modules\Tenant\Services\TenantContext;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Illuminate\Validation\Rules\Password;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->scoped(TenantContext::class);
        //
    }

    public function boot(): void
    {
        // Password policy for administrator-created and self-changed passwords.
        Password::defaults(fn () => Password::min(12)
            ->max(1024)
            ->mixedCase()
            ->numbers());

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

        // Account creation also reveals whether an email address is in use
        // (409 ACCOUNT_EXISTS), so it is limited per user and per tenant.
        RateLimiter::for('tenant-user-create', function (Request $request) {
            $userKey = $request->user()?->getAuthIdentifier() ?? $request->ip();
            $tenantKey = (string) $request->route('tenantSlug');

            return [
                Limit::perMinute(10)->by('user-create-user:'.$userKey),
                Limit::perHour(60)->by('user-create-tenant:'.$tenantKey),
            ];
        });

        // Bulk import is administrator-only; limits bound account-existence
        // checks made through previews (residual enumeration risk).
        RateLimiter::for('student-import', function (Request $request) {
            $userKey = $request->user()?->getAuthIdentifier() ?? $request->ip();

            return [
                Limit::perMinute(10)->by('student-import-user:'.$userKey),
                Limit::perHour(30)->by('student-import-tenant:'.$request->route('tenantSlug')),
            ];
        });

        // Issuing credentials one by one after an import of ~170 students.
        RateLimiter::for('student-credentials', function (Request $request) {
            $userKey = $request->user()?->getAuthIdentifier() ?? $request->ip();

            return [
                Limit::perMinute(30)->by('student-credentials-user:'.$userKey),
                Limit::perHour(400)->by('student-credentials-tenant:'.$request->route('tenantSlug')),
            ];
        });

        RateLimiter::for('password-change', function (Request $request) {
            return Limit::perMinute(6)->by(
                'password-change:'.($request->user()?->getAuthIdentifier() ?? $request->ip())
            );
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
