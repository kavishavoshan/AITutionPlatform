<?php

use App\Modules\Tenant\Controllers\TenantSettingsController;
use App\Modules\User\Controllers\TenantUserController;
use Illuminate\Support\Facades\Route;

/*
 * Tenant administration (AIT-019, AIT-020).
 *
 * Tenant identity comes only from {tenantSlug} plus the authenticated
 * user's active membership (tenant middleware). Every route also checks a
 * tenant permission; services re-validate target ownership.
 */
Route::prefix('tenants/{tenantSlug}')
    ->name('tenants.')
    ->middleware([
        'auth.stateful',
        'auth:sanctum',
        'auth.session-only',
        'auth.active',
        'auth.password-current',
        'tenant',
        'throttle:api',
    ])
    ->group(function (): void {
        Route::get('/settings', [TenantSettingsController::class, 'show'])
            ->middleware('permission.tenant:tenant.settings.view')
            ->name('settings.show');

        Route::patch('/settings', [TenantSettingsController::class, 'update'])
            ->middleware('permission.tenant:tenant.settings.manage')
            ->name('settings.update');

        Route::get('/users', [TenantUserController::class, 'index'])
            ->middleware('permission.tenant:tenant.users.view')
            ->name('users.index');

        Route::post('/users', [TenantUserController::class, 'store'])
            ->middleware(['permission.tenant:tenant.users.manage', 'throttle:tenant-user-create'])
            ->name('users.store');

        Route::prefix('users/{membershipPublicId}')
            ->where(['membershipPublicId' => '[0-7][0-9A-HJKMNP-TV-Za-hjkmnp-tv-z]{25}'])
            ->name('users.')
            ->group(function (): void {
                Route::get('/', [TenantUserController::class, 'show'])
                    ->middleware('permission.tenant:tenant.users.view')
                    ->name('show');

                Route::patch('/profile', [TenantUserController::class, 'updateProfile'])
                    ->middleware('permission.tenant:tenant.users.manage')
                    ->name('profile.update');

                Route::put('/roles/{role}', [TenantUserController::class, 'assignRole'])
                    ->where('role', '[a-z_]{1,50}')
                    ->middleware('permission.tenant:tenant.users.manage')
                    ->name('roles.assign');

                Route::delete('/roles/{role}', [TenantUserController::class, 'removeRole'])
                    ->where('role', '[a-z_]{1,50}')
                    ->middleware('permission.tenant:tenant.users.manage')
                    ->name('roles.remove');

                Route::post('/disable', [TenantUserController::class, 'disable'])
                    ->middleware('permission.tenant:tenant.users.manage')
                    ->name('disable');

                Route::post('/enable', [TenantUserController::class, 'enable'])
                    ->middleware('permission.tenant:tenant.users.manage')
                    ->name('enable');
            });
    });
