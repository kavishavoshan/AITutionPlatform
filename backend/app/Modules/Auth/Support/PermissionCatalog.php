<?php

namespace App\Modules\Auth\Support;

use App\Modules\Auth\Enums\RoleCode;

final class PermissionCatalog
{
    public static function definitions(): array
    {
        return [
            'platform.tenants.view' => 'View platform tenants',
            'platform.tenants.manage' => 'Manage platform tenants',
            'platform.usage.view' => 'View platform usage metadata',

            'tenant.settings.view' => 'View tenant settings',
            'tenant.settings.manage' => 'Manage tenant settings',

            'tenant.users.view' => 'View tenant users',
            'tenant.users.manage' => 'Manage tenant users',

            'students.view' => 'View authorized students',
            'students.manage' => 'Manage authorized students',

            'classes.view' => 'View authorized classes',
            'classes.manage' => 'Manage authorized classes',

            // Tenant-wide academic administration: registering students,
            // managing subjects and classes, assigning tutors and enrolling
            // students. Tutors hold students.* and classes.* only for the
            // classes assigned to them (see ClassroomAccess).
            'academics.administer' => 'Administer students, subjects, classes, tutor assignments and enrollments across the tenant',

            'examinations.view' => 'View authorized examinations',
            'examinations.manage' => 'Manage examinations',

            'marking_schemes.view' => 'View marking schemes',
            'marking_schemes.manage' => 'Manage marking schemes',
            'marking_schemes.approve' => 'Approve marking schemes',

            'submissions.view' => 'View authorized submissions',

            'ai_marking.review' => 'Review AI marking',
            'ai_marking.correct' => 'Correct AI marking',

            'results.view' => 'View authorized results',
            'results.publish' => 'Publish examination results',

            'reports.view' => 'View authorized reports',
            'reports.export' => 'Export authorized reports',

            'ai_usage.view' => 'View tenant AI usage',
            'ai_credentials.manage' => 'Manage tenant AI credentials',

            'student.classes.view' => 'View own enrolled classes',
            'student.examinations.view' => 'View assigned examinations',
            'student.submissions.create' => 'Create own submissions',
            'student.submissions.view' => 'View own submissions',
            'student.results.view' => 'View own results',
            'student.reports.download' => 'Download own reports',
        ];
    }

    public static function forRole(RoleCode $role): array
    {
        $tutorPermissions = [
            'students.view',
            'students.manage',
            'classes.view',
            'classes.manage',
            'examinations.view',
            'examinations.manage',
            'marking_schemes.view',
            'marking_schemes.manage',
            'marking_schemes.approve',
            'submissions.view',
            'ai_marking.review',
            'ai_marking.correct',
            'results.view',
            'results.publish',
            'reports.view',
            'reports.export',
        ];

        return match ($role) {
            RoleCode::PlatformAdmin => [
                'platform.tenants.view',
                'platform.tenants.manage',
                'platform.usage.view',
            ],

            RoleCode::TenantOwner => [
                ...$tutorPermissions,
                'tenant.settings.view',
                'tenant.settings.manage',
                'tenant.users.view',
                'tenant.users.manage',
                'academics.administer',
                'ai_usage.view',
                'ai_credentials.manage',
            ],

            RoleCode::Tutor => $tutorPermissions,

            RoleCode::Student => [
                'student.classes.view',
                'student.examinations.view',
                'student.submissions.create',
                'student.submissions.view',
                'student.results.view',
                'student.reports.download',
            ],
        };
    }
}
