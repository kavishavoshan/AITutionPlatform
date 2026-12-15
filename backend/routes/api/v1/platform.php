<?php

use App\Modules\Tenant\Controllers\PlatformTenantController;
use Illuminate\Support\Facades\Route;

/*
 * Platform administration: read-only tenant overview (SRS ADM-001).
 * No tenant context is established and no tenant business data is exposed.
 */
Route::prefix('platform')
    ->name('platform.')
    ->middleware([
        'auth.stateful',
        'auth:sanctum',
        'auth.session-only',
        'auth.active',
        'auth.password-current',
        'permission.platform:platform.tenants.view',
        'throttle:api',
    ])
    ->group(function (): void {
        Route::get('/tenants', [PlatformTenantController::class, 'index'])
            ->name('tenants.index');

        Route::get('/tenants/{tenantPublicId}', [PlatformTenantController::class, 'show'])
            ->where('tenantPublicId', '[0-7][0-9A-HJKMNP-TV-Za-hjkmnp-tv-z]{25}')
            ->name('tenants.show');
    });
