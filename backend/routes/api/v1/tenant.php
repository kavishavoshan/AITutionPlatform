<?php

use App\Modules\AI\Settings\AiSettingsController;
use App\Modules\Classroom\Controllers\ClassroomController;
use App\Modules\Classroom\Controllers\SubjectController;
use App\Modules\Examination\Controllers\ExamController;
use App\Modules\Files\Controllers\ExamFileController;
use App\Modules\MarkingScheme\Controllers\MarkingSchemeController;
use App\Modules\Student\Controllers\StudentController;
use App\Modules\Student\Controllers\StudentImportController;
use App\Modules\Submission\Controllers\StaffSubmissionController;
use App\Modules\Submission\Controllers\StudentExamController;
use App\Modules\Submission\Controllers\StudentSubmissionController;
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

        /*
         * Tenant AI configuration and credentials (owner only). Key values
         * are write-only: responses never include them.
         */
        Route::get('/ai-settings', [AiSettingsController::class, 'show'])
            ->middleware('permission.tenant:ai_credentials.manage')
            ->name('ai-settings.show');
        Route::patch('/ai-settings', [AiSettingsController::class, 'update'])
            ->middleware('permission.tenant:ai_credentials.manage')
            ->name('ai-settings.update');
        Route::put('/ai-settings/credential', [AiSettingsController::class, 'replaceCredential'])
            ->middleware(['permission.tenant:ai_credentials.manage', 'throttle:ai-credentials'])
            ->name('ai-settings.credential.replace');
        Route::delete('/ai-settings/credential', [AiSettingsController::class, 'removeCredential'])
            ->middleware(['permission.tenant:ai_credentials.manage', 'throttle:ai-credentials'])
            ->name('ai-settings.credential.remove');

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

        /*
         * Student examination portal (AIT-026) and answer submissions
         * (AIT-027): own record, own enrollments and own submissions only
         * (StudentExamAccess). Staff have no student permissions here.
         */
        Route::get('/my/exams', [StudentExamController::class, 'index'])
            ->middleware('permission.tenant:student.examinations.view')->name('my.exams.index');
        Route::get('/my/exams/{examPublicId}', [StudentExamController::class, 'show'])
            ->where('examPublicId', $ulid)
            ->middleware('permission.tenant:student.examinations.view')->name('my.exams.show');
        Route::get('/my/exams/{examPublicId}/files/{filePublicId}', [StudentExamController::class, 'questionPaper'])
            ->where(['examPublicId' => $ulid, 'filePublicId' => $ulid])
            ->middleware(['permission.tenant:student.examinations.view', 'throttle:submission-download'])->name('my.exams.files.download');
        Route::post('/my/exams/{examPublicId}/submissions', [StudentSubmissionController::class, 'start'])
            ->where('examPublicId', $ulid)
            ->middleware(['permission.tenant:student.submissions.create', 'throttle:submission-actions'])->name('my.exams.submissions.start');

        Route::get('/my/submissions', [StudentSubmissionController::class, 'index'])
            ->middleware('permission.tenant:student.submissions.view')->name('my.submissions.index');
        Route::prefix('my/submissions/{submissionPublicId}')
            ->where(['submissionPublicId' => $ulid])
            ->name('my.submissions.')
            ->group(function () use ($ulid): void {
                Route::get('/', [StudentSubmissionController::class, 'show'])
                    ->middleware('permission.tenant:student.submissions.view')->name('show');
                Route::delete('/', [StudentSubmissionController::class, 'discard'])
                    ->middleware(['permission.tenant:student.submissions.create', 'throttle:submission-actions'])->name('discard');
                Route::post('/files', [StudentSubmissionController::class, 'upload'])
                    ->middleware(['permission.tenant:student.submissions.create', 'throttle:answer-upload'])->name('files.store');
                Route::put('/files/order', [StudentSubmissionController::class, 'reorder'])
                    ->middleware(['permission.tenant:student.submissions.create', 'throttle:submission-actions'])->name('files.order');
                Route::get('/files/{filePublicId}', [StudentSubmissionController::class, 'download'])
                    ->where('filePublicId', $ulid)
                    ->middleware(['permission.tenant:student.submissions.view', 'throttle:submission-download'])->name('files.download');
                Route::delete('/files/{filePublicId}', [StudentSubmissionController::class, 'removeFile'])
                    ->where('filePublicId', $ulid)
                    ->middleware(['permission.tenant:student.submissions.create', 'throttle:submission-actions'])->name('files.destroy');
                Route::post('/finalize', [StudentSubmissionController::class, 'finalize'])
                    ->middleware(['permission.tenant:student.submissions.create', 'throttle:submission-actions'])->name('finalize');
            });
        /*
         * Examinations (AIT-023), examination files (AIT-024) and marking
         * schemes with AI-assisted extraction (AIT-025). Access is limited to
         * examinations of classes the actor may see (ExamAccess); students
         * have none of these permissions.
         */
        Route::get('/exams', [ExamController::class, 'index'])
            ->middleware('permission.tenant:examinations.view')
            ->name('exams.index');

        Route::post('/exams', [ExamController::class, 'store'])
            ->middleware('permission.tenant:examinations.manage')
            ->name('exams.store');

        Route::prefix('exams/{examPublicId}')
            ->where(['examPublicId' => $ulid])
            ->name('exams.')
            ->group(function () use ($ulid): void {
                Route::get('/', [ExamController::class, 'show'])
                    ->middleware('permission.tenant:examinations.view')->name('show');
                Route::patch('/', [ExamController::class, 'update'])
                    ->middleware('permission.tenant:examinations.manage')->name('update');
                Route::patch('/version', [ExamController::class, 'updateVersion'])
                    ->middleware('permission.tenant:examinations.manage')->name('version.update');
                Route::put('/questions', [ExamController::class, 'replaceQuestions'])
                    ->middleware('permission.tenant:examinations.manage')->name('questions.replace');

                foreach (['mark-ready' => 'markReady', 'publish' => 'publish', 'close' => 'close', 'archive' => 'archive', 'revise' => 'revise'] as $path => $method) {
                    Route::post('/'.$path, [ExamController::class, $method])
                        ->middleware('permission.tenant:examinations.manage')->name($path);
                }

                Route::post('/files', [ExamFileController::class, 'store'])
                    ->middleware(['permission.tenant:examinations.manage', 'throttle:exam-file-upload'])->name('files.store');
                Route::get('/files/{filePublicId}', [ExamFileController::class, 'download'])
                    ->where('filePublicId', $ulid)
                    ->middleware('permission.tenant:examinations.view')->name('files.download');
                Route::delete('/files/{filePublicId}', [ExamFileController::class, 'destroy'])
                    ->where('filePublicId', $ulid)
                    ->middleware('permission.tenant:examinations.manage')->name('files.destroy');

                Route::get('/marking-schemes', [MarkingSchemeController::class, 'index'])
                    ->middleware('permission.tenant:marking_schemes.view')->name('marking-schemes.index');
                Route::post('/marking-schemes', [MarkingSchemeController::class, 'store'])
                    ->middleware('permission.tenant:marking_schemes.manage')->name('marking-schemes.store');
                Route::get('/rubric-extractions', [MarkingSchemeController::class, 'extractions'])
                    ->middleware('permission.tenant:marking_schemes.view')->name('rubric-extractions.index');
                Route::post('/rubric-extractions', [MarkingSchemeController::class, 'requestExtraction'])
                    ->middleware(['permission.tenant:marking_schemes.manage', 'throttle:ai-extraction'])->name('rubric-extractions.store');
                Route::get('/rubric-extractions/{extractionPublicId}', [MarkingSchemeController::class, 'extraction'])
                    ->where('extractionPublicId', $ulid)
                    ->middleware('permission.tenant:marking_schemes.view')->name('rubric-extractions.show');

                // Submission monitoring (AIT-027): finalized submissions of visible examinations.
                Route::get('/submissions', [StaffSubmissionController::class, 'index'])
                    ->middleware('permission.tenant:submissions.view')->name('submissions.index');
                Route::get('/submissions/{submissionPublicId}', [StaffSubmissionController::class, 'show'])
                    ->where('submissionPublicId', $ulid)
                    ->middleware('permission.tenant:submissions.view')->name('submissions.show');
                Route::get('/submissions/{submissionPublicId}/files/{filePublicId}', [StaffSubmissionController::class, 'download'])
                    ->where(['submissionPublicId' => $ulid, 'filePublicId' => $ulid])
                    ->middleware(['permission.tenant:submissions.view', 'throttle:submission-download'])->name('submissions.files.download');
                Route::post('/students/{studentPublicId}/resubmission', [StaffSubmissionController::class, 'allowResubmission'])
                    ->where('studentPublicId', $ulid)
                    ->middleware('permission.tenant:examinations.manage')->name('students.resubmission');

                Route::prefix('marking-schemes/{schemePublicId}')
                    ->where(['schemePublicId' => $ulid])
                    ->name('marking-schemes.')
                    ->group(function (): void {
                        Route::get('/', [MarkingSchemeController::class, 'show'])
                            ->middleware('permission.tenant:marking_schemes.view')->name('show');
                        Route::put('/', [MarkingSchemeController::class, 'update'])
                            ->middleware('permission.tenant:marking_schemes.manage')->name('update');
                        Route::delete('/', [MarkingSchemeController::class, 'destroy'])
                            ->middleware('permission.tenant:marking_schemes.manage')->name('destroy');
                        Route::post('/approve', [MarkingSchemeController::class, 'approve'])
                            ->middleware('permission.tenant:marking_schemes.approve')->name('approve');
                    });
            });
    });
