<?php

use App\Modules\Classroom\Controllers\ClassroomController;
use App\Modules\Classroom\Controllers\SubjectController;
use App\Modules\Student\Controllers\StudentController;
use App\Modules\Student\Controllers\StudentImportController;
use App\Modules\Tenant\Controllers\TenantSettingsController;
use App\Modules\User\Controllers\TenantUserController;
use Illuminate\Support\Facades\Route;

$ulid = '[0-7][0-9A-HJKMNP-TV-Za-hjkmnp-tv-z]{25}';

/*
 * Tenant administration (AIT-019, AIT-020), students (AIT-021) and
 * subjects, classes and enrollments (AIT-022).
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
    ->group(function () use ($ulid): void {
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
        /*
         * Students (AIT-021). Reads are scoped per actor by ClassroomAccess;
         * every mutation also requires academics.administer in the service.
         */
        Route::get('/students', [StudentController::class, 'index'])
            ->middleware('permission.tenant:students.view')
            ->name('students.index');

        Route::post('/students', [StudentController::class, 'store'])
            ->middleware(['permission.tenant:students.manage', 'throttle:tenant-user-create'])
            ->name('students.store');

        Route::get('/students/import/template', [StudentImportController::class, 'template'])
            ->middleware('permission.tenant:students.manage')
            ->name('students.import.template');

        Route::post('/students/import/preview', [StudentImportController::class, 'preview'])
            ->middleware(['permission.tenant:students.manage', 'throttle:student-import'])
            ->name('students.import.preview');

        Route::post('/students/import', [StudentImportController::class, 'store'])
            ->middleware(['permission.tenant:students.manage', 'throttle:student-import'])
            ->name('students.import.store');

        Route::prefix('students/{studentPublicId}')
            ->where(['studentPublicId' => $ulid])
            ->name('students.')
            ->group(function (): void {
                Route::get('/', [StudentController::class, 'show'])
                    ->middleware('permission.tenant:students.view')
                    ->name('show');

                Route::patch('/', [StudentController::class, 'update'])
                    ->middleware('permission.tenant:students.manage')
                    ->name('update');

                Route::post('/deactivate', [StudentController::class, 'deactivate'])
                    ->middleware('permission.tenant:students.manage')
                    ->name('deactivate');

                Route::post('/activate', [StudentController::class, 'activate'])
                    ->middleware('permission.tenant:students.manage')
                    ->name('activate');

                Route::post('/temporary-password', [StudentController::class, 'issueTemporaryPassword'])
                    ->middleware(['permission.tenant:students.manage', 'throttle:student-credentials'])
                    ->name('temporary-password');

                Route::get('/classes', [StudentController::class, 'classes'])
                    ->middleware('permission.tenant:students.view')
                    ->name('classes');
            });

        /*
         * Subjects and classes (AIT-022).
         */
        Route::get('/subjects', [SubjectController::class, 'index'])
            ->middleware('permission.tenant:classes.view')
            ->name('subjects.index');

        Route::post('/subjects', [SubjectController::class, 'store'])
            ->middleware('permission.tenant:classes.manage')
            ->name('subjects.store');

        Route::prefix('subjects/{subjectPublicId}')
            ->where(['subjectPublicId' => $ulid])
            ->name('subjects.')
            ->group(function (): void {
                Route::get('/', [SubjectController::class, 'show'])
                    ->middleware('permission.tenant:classes.view')
                    ->name('show');

                Route::patch('/', [SubjectController::class, 'update'])
                    ->middleware('permission.tenant:classes.manage')
                    ->name('update');

                Route::post('/activate', [SubjectController::class, 'activate'])
                    ->middleware('permission.tenant:classes.manage')
                    ->name('activate');

                Route::post('/deactivate', [SubjectController::class, 'deactivate'])
                    ->middleware('permission.tenant:classes.manage')
                    ->name('deactivate');
            });

        Route::get('/classes', [ClassroomController::class, 'index'])
            ->middleware('permission.tenant:classes.view')
            ->name('classes.index');

        Route::post('/classes', [ClassroomController::class, 'store'])
            ->middleware('permission.tenant:classes.manage')
            ->name('classes.store');

        Route::prefix('classes/{classPublicId}')
            ->where(['classPublicId' => $ulid])
            ->name('classes.')
            ->group(function () use ($ulid): void {
                Route::get('/', [ClassroomController::class, 'show'])
                    ->middleware('permission.tenant:classes.view')
                    ->name('show');

                Route::patch('/', [ClassroomController::class, 'update'])
                    ->middleware('permission.tenant:classes.manage')
                    ->name('update');

                Route::post('/activate', [ClassroomController::class, 'activate'])
                    ->middleware('permission.tenant:classes.manage')
                    ->name('activate');

                Route::post('/deactivate', [ClassroomController::class, 'deactivate'])
                    ->middleware('permission.tenant:classes.manage')
                    ->name('deactivate');

                Route::put('/tutor', [ClassroomController::class, 'assignTutor'])
                    ->middleware('permission.tenant:classes.manage')
                    ->name('tutor.assign');

                Route::delete('/tutor', [ClassroomController::class, 'removeTutor'])
                    ->middleware('permission.tenant:classes.manage')
                    ->name('tutor.remove');

                Route::get('/students', [ClassroomController::class, 'roster'])
                    ->middleware('permission.tenant:classes.view')
                    ->name('students.index');

                Route::post('/students', [ClassroomController::class, 'enroll'])
                    ->middleware('permission.tenant:classes.manage')
                    ->name('students.enroll');

                Route::post('/students/{studentPublicId}/end', [ClassroomController::class, 'unenroll'])
                    ->where('studentPublicId', $ulid)
                    ->middleware('permission.tenant:classes.manage')
                    ->name('students.end');
            });

        /*
         * Student self-service: own classes only.
         */
        Route::get('/my/classes', [ClassroomController::class, 'mine'])
            ->middleware('permission.tenant:student.classes.view')
            ->name('my.classes');
    });
