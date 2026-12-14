<?php

use App\Modules\Auth\Controllers\AuthController;
use App\Modules\Auth\Controllers\PasswordController;
use App\Modules\Auth\Controllers\TenantAuthController;
use Illuminate\Support\Facades\Route;

Route::prefix('auth')
    ->name('auth.')
    ->group(function (): void {
        Route::post('/login', [AuthController::class, 'login'])
            ->middleware([
                'auth.stateful',
                'throttle:login',
            ])
            ->name('login');

        Route::middleware([
            'auth.stateful',
            'auth:sanctum',
            'auth.session-only',
            'auth.active',
            'throttle:api',
        ])->group(function (): void {
            // Reachable while a password change is pending.
            Route::post('/logout', [
                AuthController::class,
                'logout',
            ])->name('logout');

            Route::get('/me', [
                AuthController::class,
                'me',
            ])->name('me');

            Route::put('/password', [
                PasswordController::class,
                'update',
            ])->middleware('throttle:password-change')
                ->name('password.update');

            Route::get('/tenants', [
                AuthController::class,
                'tenants',
            ])->middleware('auth.password-current')
                ->name('tenants');
        });
    });

Route::get(
    '/tenants/{tenantSlug}/auth/context',
    TenantAuthController::class
)->middleware([
    'auth.stateful',
    'auth:sanctum',
    'auth.session-only',
    'auth.active',
    'auth.password-current',
    'tenant',
    'throttle:api',
])->name('tenants.auth.context');
