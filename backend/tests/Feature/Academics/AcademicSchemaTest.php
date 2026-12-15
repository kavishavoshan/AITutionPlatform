<?php

namespace Tests\Feature\Academics;

use Database\Seeders\AuthorizationSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Support\AcademicFixtures;
use Tests\Support\TenantFixtures;
use Tests\TestCase;

class AcademicSchemaTest extends TestCase
{
    use AcademicFixtures;
    use RefreshDatabase;
    use TenantFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootTenantFixtures();
    }

    public function test_tables_have_expected_columns_and_no_credentials(): void
    {
        $this->assertTrue(Schema::hasColumns('students', ['public_id', 'tenant_id', 'membership_id', 'student_code', 'status', 'academic_level', 'admitted_on', 'credentials_issued_at', 'deactivated_at']));
        $this->assertTrue(Schema::hasColumns('student_profiles', ['tenant_id', 'student_id', 'display_name', 'contact_phone', 'guardian_contact']));
        $this->assertTrue(Schema::hasColumns('subjects', ['public_id', 'tenant_id', 'code', 'name', 'description', 'status']));
        $this->assertTrue(Schema::hasColumns('classes', ['public_id', 'tenant_id', 'subject_id', 'tutor_membership_id', 'code', 'name', 'academic_year', 'grade_level', 'status']));
        $this->assertTrue(Schema::hasColumns('class_students', ['tenant_id', 'class_id', 'student_id', 'status', 'enrolled_at', 'ended_at', 'active_marker']));
        $this->assertTrue(Schema::hasColumns('student_imports', ['public_id', 'tenant_id', 'membership_id', 'idempotency_key', 'file_sha256', 'total_rows', 'created_count']));
        $this->assertTrue(Schema::hasColumns('tenant_sequences', ['tenant_id', 'sequence', 'next_value']));

        foreach (['students', 'student_profiles', 'student_imports'] as $table) {
            foreach (['password', 'email', 'remember_token'] as $column) {
                $this->assertFalse(Schema::hasColumn($table, $column), "{$table}.{$column} must not exist");
            }
        }
    }

    public function test_status_check_constraints(): void
    {
        [, $owner] = $this->tenantWithOwner();
        $student = $this->registerStudent($owner);
        $subject = $this->createSubject($owner);
        $class = $this->createClass($owner, $subject);
        $this->enroll($owner, $class, [$student['public_id']]);

        $attempts = [
            fn () => DB::table('students')->where('public_id', $student['public_id'])->update(['status' => 'deleted']),
            fn () => DB::table('subjects')->where('public_id', $subject)->update(['status' => 'archived']),
            fn () => DB::table('classes')->where('public_id', $class)->update(['status' => 'unknown']),
            fn () => DB::table('classes')->where('public_id', $class)->update(['academic_year' => 1999]),
            // Ended enrollments need ended_at; active ones must not have it.
            fn () => DB::table('class_students')->update(['status' => 'ended']),
            fn () => DB::table('class_students')->update(['ended_at' => now()]),
        ];

        foreach ($attempts as $index => $attempt) {
            try {
                DB::transaction(fn () => $attempt());
                $this->fail("Constraint {$index} was not enforced.");
            } catch (QueryException $exception) {
                $this->assertStringContainsString('3819', $exception->getMessage());
            }
        }
    }

    public function test_students_with_enrollments_cannot_be_deleted(): void
    {
        [, $owner] = $this->tenantWithOwner();
        $student = $this->registerStudent($owner);
        $class = $this->createClass($owner, $this->createSubject($owner));
        $this->enroll($owner, $class, [$student['public_id']]);

        $this->expectException(QueryException::class);
        DB::table('students')->where('public_id', $student['public_id'])->delete();
    }

    public function test_student_profile_cannot_reference_another_tenants_student(): void
    {
        [$alpha] = $this->tenantWithOwner();
        [, $betaOwner] = $this->tenantWithOwner('beta-tuition', 'Beta Tuition');
        $betaStudent = $this->registerStudent($betaOwner, [], 'beta-tuition');

        $this->expectException(QueryException::class);
        DB::table('student_profiles')->insert([
            'tenant_id' => $alpha->id,
            'student_id' => DB::table('students')->where('public_id', $betaStudent['public_id'])->value('id'),
            'display_name' => 'Cross tenant',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    public function test_authorization_seeder_is_idempotent_and_preserves_assignments(): void
    {
        [$tenant, $owner] = $this->tenantWithOwner();
        $this->addTutor($tenant);
        $assignments = DB::table('role_assignments')->orderBy('id')->get(['id', 'membership_id', 'role_id'])->toArray();
        $permissions = DB::table('permissions')->count();
        $mappings = DB::table('role_permissions')->count();

        $this->seed(AuthorizationSeeder::class);
        $this->seed(AuthorizationSeeder::class);

        $this->assertEquals($assignments, DB::table('role_assignments')->orderBy('id')->get(['id', 'membership_id', 'role_id'])->toArray());
        $this->assertSame($permissions, DB::table('permissions')->count());
        $this->assertSame($mappings, DB::table('role_permissions')->count());

        $owners = DB::table('role_permissions')
            ->join('roles', 'roles.id', '=', 'role_permissions.role_id')
            ->join('permissions', 'permissions.id', '=', 'role_permissions.permission_id')
            ->where('permissions.code', 'academics.administer')
            ->pluck('roles.code')->all();
        $this->assertSame(['tenant_owner'], $owners);

        // The owner keeps working after re-seeding.
        $this->actAs($owner)->getJson($this->api().'/students')->assertOk();
    }
}
