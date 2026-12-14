<?php

namespace Tests\Feature\TenantManagement;

use App\Exceptions\ApiException;
use App\Models\Tenant;
use App\Models\TenantMembership;
use App\Models\User;
use App\Modules\Auth\Enums\RoleCode;
use App\Modules\Auth\Services\RoleAssignmentService;
use App\Modules\Auth\Support\TemporaryPassword;
use App\Modules\Tenant\Enums\MembershipStatus;
use App\Modules\Tenant\Services\TenantContext;
use App\Modules\Tenant\Services\TenantSettingsService;
use App\Modules\User\Services\TenantUserService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Tests\Support\TenantFixtures;
use Tests\TestCase;

class TenantUserManagementApiTest extends TestCase
{
    use RefreshDatabase;
    use TenantFixtures;

    private const BASE = '/api/v1/tenants/alpha-tuition/users';

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootTenantFixtures();
    }

    private function rolesOf(TenantMembership $membership): array
    {
        return DB::table('role_assignments')
            ->join('roles', 'roles.id', '=', 'role_assignments.role_id')
            ->where('role_assignments.membership_id', $membership->id)
            ->orderBy('roles.code')
            ->pluck('roles.code')
            ->all();
    }

    // ---------------------------------------------------------------- listing

    public function test_owner_lists_tenant_users_with_roles_and_pagination(): void
    {
        [$tenant, $owner] = $this->tenantWithOwner();
        $this->addMember($tenant, [RoleCode::Tutor], User::factory()->create(['name' => 'Bimal Tutor']));
        $this->addMember($tenant, [RoleCode::Student], User::factory()->create(['name' => 'Chamari Student']));

        $response = $this->actAs($owner)->getJson(self::BASE.'?per_page=2')
            ->assertOk()
            ->assertJsonPath('meta.pagination.total', 3)
            ->assertJsonPath('meta.pagination.per_page', 2)
            ->assertJsonPath('meta.pagination.last_page', 2)
            ->assertJsonCount(2, 'data');

        $first = $response->json('data.0');
        $this->assertArrayHasKey('membership_public_id', $first);
        $this->assertArrayNotHasKey('id', $first);
        $this->assertArrayNotHasKey('password', $first);
        $this->assertArrayNotHasKey('membership_id', $first);
    }

    public function test_search_and_filters(): void
    {
        [$tenant, $owner] = $this->tenantWithOwner();
        $tutor = $this->addMember($tenant, [RoleCode::Tutor], User::factory()->create(['name' => 'Bimal Perera', 'email' => 'bimal@example.test']));
        $this->addMember($tenant, [RoleCode::Student], User::factory()->create(['name' => 'Chamari Silva']));
        $disabled = $this->addMember($tenant, [RoleCode::Tutor], User::factory()->create(['name' => 'Dinesh Disabled']));
        $disabled->forceFill(['status' => MembershipStatus::Disabled, 'disabled_at' => now()])->save();

        $this->actAs($owner)->getJson(self::BASE.'?search=bimal')
            ->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.membership_public_id', $tutor->public_id);

        $this->actAs($owner)->getJson(self::BASE.'?search=example.test')
            ->assertOk()->assertJsonPath('data.0.email', 'bimal@example.test');

        $this->actAs($owner)->getJson(self::BASE.'?role=tutor')
            ->assertOk()->assertJsonPath('meta.pagination.total', 2);

        $this->actAs($owner)->getJson(self::BASE.'?role=tutor&status=active')
            ->assertOk()->assertJsonPath('meta.pagination.total', 1);

        $this->actAs($owner)->getJson(self::BASE.'?status=disabled')
            ->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.membership_status', 'disabled');

        // LIKE wildcards are escaped.
        $this->actAs($owner)->getJson(self::BASE.'?search=%25')
            ->assertOk()->assertJsonCount(0, 'data');

        $this->actAs($owner)->getJson(self::BASE.'?role=platform_admin')->assertUnprocessable();
        $this->actAs($owner)->getJson(self::BASE.'?per_page=101')->assertUnprocessable();
    }

    public function test_listing_never_includes_other_tenants_members(): void
    {
        [$alpha, $owner] = $this->tenantWithOwner();
        [$beta] = $this->tenantWithOwner('beta-academy', 'Beta Academy');
        $this->addMember($beta, [RoleCode::Tutor], User::factory()->create(['name' => 'Beta Only']));

        $this->actAs($owner)->getJson(self::BASE.'?search=Beta')
            ->assertOk()->assertJsonCount(0, 'data');

        $betaMember = TenantMembership::query()->where('tenant_id', $beta->id)->first();

        $this->actAs($owner)->getJson(self::BASE.'/'.$betaMember->public_id)
            ->assertNotFound();
    }

    public function test_tutors_and_students_cannot_access_user_management(): void
    {
        [$tenant] = $this->tenantWithOwner();

        foreach ([RoleCode::Tutor, RoleCode::Student] as $role) {
            $member = $this->addMember($tenant, [$role]);

            $this->actAs($member->user)->getJson(self::BASE)->assertForbidden();
            $this->actAs($member->user)->postJson(self::BASE, [
                'name' => 'Escalated', 'email' => 'x@example.test', 'role' => 'tenant_owner',
            ])->assertForbidden();
            $this->actAs($member->user)
                ->putJson(self::BASE.'/'.$member->public_id.'/roles/tenant_owner')
                ->assertForbidden();
        }

        $this->assertSame(0, User::query()->where('email', 'x@example.test')->count());
    }

    // --------------------------------------------------------------- creation

    public function test_owner_creates_a_tutor_account_with_a_one_time_temporary_password(): void
    {
        Log::spy();
        [$tenant, $owner] = $this->tenantWithOwner();

        $response = $this->actAs($owner)->postJson(self::BASE, [
            'name' => 'Nimal Perera',
            'email' => ' Nimal@Example.TEST ',
            'role' => 'tutor',
            'contact_phone' => '+94 71 000 0000',
            'bio' => 'Physics tutor',
        ])->assertCreated()
            ->assertHeader('Cache-Control', 'no-store, private')
            ->assertJsonPath('data.user.email', 'nimal@example.test')
            ->assertJsonPath('data.user.roles', ['tutor'])
            ->assertJsonPath('data.user.membership_status', 'active')
            ->assertJsonPath('data.user.password_change_pending', true)
            ->assertJsonPath('data.user.tutor_profile.display_name', 'Nimal Perera')
            ->assertJsonPath('data.user.tutor_profile.contact_phone', '+94 71 000 0000');

        $temporary = $response->json('data.temporary_password');
        $this->assertIsString($temporary);
        $this->assertGreaterThanOrEqual(12, strlen($temporary));

        $user = User::query()->where('email', 'nimal@example.test')->sole();
        $this->assertTrue($user->must_change_password);
        $this->assertTrue(Hash::check($temporary, $user->password), 'password is hashed');
        $this->assertNotSame($temporary, $user->password);
        $this->assertNull($user->email_verified_at);

        $audit = DB::table('audit_logs')->where('action', 'tenant.user.created')->sole();
        $this->assertStringNotContainsString($temporary, (string) $audit->safe_changes);

        Log::shouldNotHaveReceived('info', [\Mockery::on(fn ($m) => str_contains((string) $m, $temporary))]);
    }

    public function test_created_user_must_change_password_before_using_the_tenant(): void
    {
        [, $owner] = $this->tenantWithOwner();

        $temporary = $this->actAs($owner)->postJson(self::BASE, [
            'name' => 'New Tutor', 'email' => 'new@example.test', 'role' => 'tutor',
        ])->assertCreated()->json('data.temporary_password');

        $tutor = User::query()->where('email', 'new@example.test')->sole();

        $this->actAs($tutor)->getJson('/api/v1/auth/me')
            ->assertOk()->assertJsonPath('data.must_change_password', true);

        $this->actAs($tutor)->getJson('/api/v1/tenants/alpha-tuition/auth/context')
            ->assertForbidden()->assertJsonPath('errors.code', 'PASSWORD_CHANGE_REQUIRED');

        $this->actAs($tutor)->getJson('/api/v1/auth/tenants')
            ->assertForbidden()->assertJsonPath('errors.code', 'PASSWORD_CHANGE_REQUIRED');

        $this->actAs($tutor)->putJson('/api/v1/auth/password', [
            'current_password' => $temporary,
            'password' => 'BrandNewPassw0rd',
            'password_confirmation' => 'BrandNewPassw0rd',
        ])->assertOk();

        $this->assertFalse($tutor->fresh()->must_change_password);

        $this->actAs($tutor->fresh())->getJson('/api/v1/tenants/alpha-tuition/auth/context')
            ->assertOk()->assertJsonPath('data.roles', ['tutor']);
    }

    public function test_owner_can_create_a_co_owner_but_never_a_student_or_platform_admin(): void
    {
        [, $owner] = $this->tenantWithOwner();

        $this->actAs($owner)->postJson(self::BASE, [
            'name' => 'Co Owner', 'email' => 'co@example.test', 'role' => 'tenant_owner',
        ])->assertCreated()->assertJsonPath('data.user.roles', ['tenant_owner']);

        foreach (['student', 'platform_admin', 'superuser'] as $role) {
            $this->actAs($owner)->postJson(self::BASE, [
                'name' => 'Bad', 'email' => "{$role}@example.test", 'role' => $role,
            ])->assertUnprocessable();
        }

        $this->assertSame(0, DB::table('platform_role_assignments')->count());
    }

    public function test_existing_accounts_are_never_claimed_or_modified(): void
    {
        [$alpha, $owner] = $this->tenantWithOwner();
        [$beta] = $this->tenantWithOwner('beta-academy', 'Beta Academy');
        $existing = User::factory()->create(['name' => 'Beta Person', 'email' => 'person@example.test']);
        $this->addMember($beta, [RoleCode::Tutor], $existing);
        $passwordHash = $existing->password;

        $this->actAs($owner)->postJson(self::BASE, [
            'name' => 'Renamed', 'email' => 'PERSON@example.test', 'role' => 'tutor',
        ])->assertConflict()
            ->assertJsonPath('errors.code', 'ACCOUNT_EXISTS')
            ->assertJsonMissingPath('data.temporary_password');

        $existing->refresh();
        $this->assertSame('Beta Person', $existing->name);
        $this->assertSame($passwordHash, $existing->password);
        $this->assertFalse($existing->must_change_password);
        $this->assertFalse(
            TenantMembership::query()->where('tenant_id', $alpha->id)->where('user_id', $existing->id)->exists()
        );
    }

    public function test_duplicate_member_email_is_reported_as_member_exists(): void
    {
        [$tenant, $owner] = $this->tenantWithOwner();
        $this->addMember($tenant, [RoleCode::Tutor], User::factory()->create(['email' => 'dup@example.test']));

        $this->actAs($owner)->postJson(self::BASE, [
            'name' => 'Dup', 'email' => 'dup@example.test', 'role' => 'tutor',
        ])->assertConflict()->assertJsonPath('errors.code', 'MEMBER_EXISTS');
    }

    public function test_account_creation_rolls_back_when_role_assignment_fails(): void
    {
        [, $owner] = $this->tenantWithOwner();
        DB::table('role_permissions')->whereIn('role_id', DB::table('roles')->where('code', 'tutor')->pluck('id'))->delete();
        DB::table('roles')->where('code', 'tutor')->delete();

        $this->actAs($owner)->postJson(self::BASE, [
            'name' => 'Rollback', 'email' => 'rollback@example.test', 'role' => 'tutor',
        ])->assertServerError();

        $this->assertSame(0, User::query()->where('email', 'rollback@example.test')->count());
        $this->assertSame(1, TenantMembership::query()->count());
        $this->assertSame(0, DB::table('tutor_profiles')->count());
    }

    public function test_creation_validation(): void
    {
        [, $owner] = $this->tenantWithOwner();

        foreach ([
            ['email' => 'a@example.test', 'role' => 'tutor'],
            ['name' => 'A', 'email' => 'not-email', 'role' => 'tutor'],
            ['name' => 'A', 'email' => 'a@example.test'],
            ['name' => 'A', 'email' => 'a@example.test', 'role' => 'tutor', 'contact_phone' => 'abc'],
            ['name' => 'A', 'email' => 'a@example.test', 'role' => 'tutor', 'password' => 'Chosen123456'],
            ['name' => 'A', 'email' => 'a@example.test', 'role' => 'tutor', 'tenant_id' => 2],
        ] as $payload) {
            $this->actAs($owner)->postJson(self::BASE, $payload)->assertUnprocessable();
        }
    }

    // ---------------------------------------------------------------- profile

    public function test_owner_updates_tutor_profile_without_touching_global_account(): void
    {
        [$tenant, $owner] = $this->tenantWithOwner();
        $tutor = $this->addMember($tenant, [RoleCode::Tutor], User::factory()->create(['name' => 'Global Name']));

        $this->actAs($owner)->patchJson(self::BASE.'/'.$tutor->public_id.'/profile', [
            'display_name' => 'Mr. Perera',
            'contact_phone' => '0711234567',
            'bio' => 'Combined maths',
        ])->assertOk()
            ->assertJsonPath('data.name', 'Mr. Perera')
            ->assertJsonPath('data.tutor_profile.bio', 'Combined maths');

        $this->assertSame('Global Name', $tutor->user->fresh()->name);

        $this->actAs($owner)->patchJson(self::BASE.'/'.$tutor->public_id.'/profile', [
            'display_name' => 'X', 'email' => 'changed@example.test',
        ])->assertUnprocessable();

        $log = DB::table('audit_logs')->where('action', 'tenant.tutor_profile.updated')->sole();
        $this->assertStringNotContainsString('0711234567', $log->safe_changes);
    }

    public function test_profile_is_not_applicable_to_students(): void
    {
        [$tenant, $owner] = $this->tenantWithOwner();
        $student = $this->addMember($tenant, [RoleCode::Student]);

        $this->actAs($owner)->patchJson(self::BASE.'/'.$student->public_id.'/profile', [
            'display_name' => 'Student',
        ])->assertConflict()->assertJsonPath('errors.code', 'PROFILE_NOT_APPLICABLE');
    }

    // ------------------------------------------------------------------ roles

    public function test_owner_assigns_and_removes_permitted_roles(): void
    {
        [$tenant, $owner] = $this->tenantWithOwner();
        $tutor = $this->addMember($tenant, [RoleCode::Tutor]);

        $this->actAs($owner)->putJson(self::BASE.'/'.$tutor->public_id.'/roles/tenant_owner')
            ->assertOk()->assertJsonPath('data.roles', ['tenant_owner', 'tutor']);

        // Idempotent.
        $this->actAs($owner)->putJson(self::BASE.'/'.$tutor->public_id.'/roles/tenant_owner')->assertOk();

        $this->actAs($owner)->deleteJson(self::BASE.'/'.$tutor->public_id.'/roles/tenant_owner')
            ->assertOk()->assertJsonPath('data.roles', ['tutor']);

        $this->assertSame(2, DB::table('audit_logs')->whereIn('action', ['tenant.role.assigned', 'tenant.role.removed'])->count());
    }

    public function test_platform_and_student_roles_cannot_be_assigned(): void
    {
        [$tenant, $owner] = $this->tenantWithOwner();
        $tutor = $this->addMember($tenant, [RoleCode::Tutor]);

        foreach (['platform_admin', 'student', 'unknown_role'] as $role) {
            $this->actAs($owner)->putJson(self::BASE.'/'.$tutor->public_id.'/roles/'.$role)
                ->assertUnprocessable()->assertJsonPath('errors.code', 'ROLE_NOT_ASSIGNABLE');
        }

        $this->assertSame(0, DB::table('platform_role_assignments')->count());
        $this->assertSame(['tutor'], $this->rolesOf($tutor));
    }

    public function test_tenant_owner_cannot_change_platform_role_assignments(): void
    {
        [$tenant, $owner] = $this->tenantWithOwner();
        $admin = User::factory()->create();
        app(RoleAssignmentService::class)->assignPlatformRole($admin, RoleCode::PlatformAdmin);
        $adminMembership = $this->addMember($tenant, [RoleCode::Tutor], $admin);

        $this->actAs($owner)->deleteJson(self::BASE.'/'.$adminMembership->public_id.'/roles/platform_admin')
            ->assertUnprocessable();

        $this->actAs($owner)->postJson(self::BASE.'/'.$adminMembership->public_id.'/disable')->assertOk();

        $this->assertSame(1, DB::table('platform_role_assignments')->where('user_id', $admin->id)->count());
        $this->assertSame('active', $admin->fresh()->status, 'global account untouched');
    }

    public function test_owner_cannot_remove_own_owner_role(): void
    {
        [$tenant, $owner] = $this->tenantWithOwner();
        $this->addMember($tenant, [RoleCode::TenantOwner]);
        $self = $this->membershipOf($tenant, $owner);

        $this->actAs($owner)->deleteJson(self::BASE.'/'.$self->public_id.'/roles/tenant_owner')
            ->assertConflict()->assertJsonPath('errors.code', 'SELF_DEMOTION_NOT_ALLOWED');
    }

    /**
     * Simulates a request that passed middleware before a concurrent change
     * committed: its TenantContext still holds the actor as it was.
     */
    private function staleContext(Tenant $tenant, TenantMembership $actor): void
    {
        $context = app(TenantContext::class);
        $context->clear();
        $stale = $actor->fresh(['user']);
        $stale->forceFill(['status' => MembershipStatus::Active, 'disabled_at' => null]);
        $reflection = new \ReflectionClass($context);

        foreach ([
            'tenant' => $tenant->fresh(),
            'resolvedTenantId' => $tenant->id,
            'resolvedPublicId' => $tenant->public_id,
            'resolvedSlug' => $tenant->slug,
            'membership' => $stale,
        ] as $property => $value) {
            $reflection->getProperty($property)->setValue($context, $value);
        }
    }

    private function assertRefused(callable $operation, string $code): void
    {
        try {
            $operation();
            $this->fail("Operation was not refused ({$code} expected).");
        } catch (ApiException $exception) {
            $this->assertSame($code, $exception->errorCode);
        }
    }

    public function test_concurrent_owner_disabling_cannot_remove_the_last_owner(): void
    {
        // Two owners disable each other at the same time. The first request
        // commits; the second (authorized before that commit) is re-checked
        // under the tenant lock and refused.
        [$tenant, $owner] = $this->tenantWithOwner();
        $coOwner = $this->addMember($tenant, [RoleCode::TenantOwner]);
        $self = $this->membershipOf($tenant, $owner);

        $this->actAs($owner)->postJson(self::BASE.'/'.$coOwner->public_id.'/disable')->assertOk();

        $this->staleContext($tenant, $coOwner);
        $service = app(TenantUserService::class);

        $this->assertRefused(fn () => $service->disable($self->public_id, null), 'FORBIDDEN');
        $this->assertRefused(fn () => $service->removeRole($self->public_id, 'tenant_owner'), 'FORBIDDEN');

        $this->assertTrue($self->fresh()->isActive());
        $this->assertContains('tenant_owner', $this->rolesOf($self));
    }

    public function test_demoted_owner_in_flight_request_cannot_create_or_promote(): void
    {
        [$tenant, $owner] = $this->tenantWithOwner();
        $coOwner = $this->addMember($tenant, [RoleCode::TenantOwner, RoleCode::Tutor]);
        $tutor = $this->addMember($tenant, [RoleCode::Tutor]);

        // Owner A removes B's owner role; B's request was already authorized.
        $this->actAs($owner)->deleteJson(self::BASE.'/'.$coOwner->public_id.'/roles/tenant_owner')->assertOk();

        $this->staleContext($tenant, $coOwner);
        $service = app(TenantUserService::class);

        $this->assertRefused(fn () => $service->create([
            'name' => 'Sneaky', 'email' => 'sneaky@example.test', 'role' => 'tenant_owner',
        ]), 'FORBIDDEN');
        $this->assertRefused(fn () => $service->assignRole($tutor->public_id, 'tenant_owner'), 'FORBIDDEN');

        $this->assertSame(0, User::query()->where('email', 'sneaky@example.test')->count());
        $this->assertSame(['tutor'], $this->rolesOf($tutor));
    }

    public function test_demoted_owner_in_flight_request_cannot_change_settings_or_profiles(): void
    {
        [$tenant, $owner] = $this->tenantWithOwner();
        $coOwner = $this->addMember($tenant, [RoleCode::TenantOwner, RoleCode::Tutor]);
        $tutor = $this->addMember($tenant, [RoleCode::Tutor]);

        $this->actAs($owner)->deleteJson(self::BASE.'/'.$coOwner->public_id.'/roles/tenant_owner')->assertOk();

        $this->staleContext($tenant, $coOwner);

        $this->assertRefused(
            fn () => app(TenantSettingsService::class)->update(['profile' => ['name' => 'Hijacked']]),
            'FORBIDDEN'
        );
        $this->assertRefused(
            fn () => app(TenantUserService::class)->updateProfile($tutor->public_id, ['display_name' => 'Hijacked']),
            'FORBIDDEN'
        );

        $this->assertSame('Alpha Tuition', $tenant->fresh()->name);
        $this->assertSame(0, DB::table('tutor_profiles')->where('display_name', 'Hijacked')->count());
    }

    public function test_student_memberships_cannot_receive_staff_roles(): void
    {
        [$tenant, $owner] = $this->tenantWithOwner();
        $student = $this->addMember($tenant, [RoleCode::Student]);

        $this->actAs($owner)->putJson(self::BASE.'/'.$student->public_id.'/roles/tenant_owner')
            ->assertConflict()->assertJsonPath('errors.code', 'STUDENT_MEMBERSHIP');

        $this->assertSame(['student'], $this->rolesOf($student));
    }

    public function test_refused_account_creation_is_audited_without_the_email(): void
    {
        [$tenant, $owner] = $this->tenantWithOwner();
        $this->addMember($tenant, [RoleCode::Tutor], User::factory()->create(['email' => 'taken@example.test']));

        $this->actAs($owner)->postJson(self::BASE, [
            'name' => 'Taken', 'email' => 'taken@example.test', 'role' => 'tutor',
        ])->assertConflict();

        $log = DB::table('audit_logs')->where('action', 'tenant.user.create_refused')->sole();
        $this->assertStringContainsString('MEMBER_EXISTS', $log->safe_changes);
        $this->assertStringNotContainsString('taken@example.test', $log->safe_changes);
    }

    public function test_account_creation_is_rate_limited(): void
    {
        [, $owner] = $this->tenantWithOwner();

        for ($i = 0; $i < 10; $i++) {
            $this->actAs($owner)->postJson(self::BASE, [
                'name' => "User {$i}", 'email' => "user{$i}@example.test", 'role' => 'tutor',
            ])->assertCreated();
        }

        $this->actAs($owner)->postJson(self::BASE, [
            'name' => 'One too many', 'email' => 'extra@example.test', 'role' => 'tutor',
        ])->assertTooManyRequests();
    }

    public function test_member_must_keep_at_least_one_role(): void
    {
        [$tenant, $owner] = $this->tenantWithOwner();
        $tutor = $this->addMember($tenant, [RoleCode::Tutor]);

        $this->actAs($owner)->deleteJson(self::BASE.'/'.$tutor->public_id.'/roles/tutor')
            ->assertConflict()->assertJsonPath('errors.code', 'LAST_ROLE');
    }

    public function test_roles_cannot_be_assigned_to_disabled_members(): void
    {
        [$tenant, $owner] = $this->tenantWithOwner();
        $tutor = $this->addMember($tenant, [RoleCode::Tutor]);
        $tutor->forceFill(['status' => MembershipStatus::Disabled, 'disabled_at' => now()])->save();

        $this->actAs($owner)->putJson(self::BASE.'/'.$tutor->public_id.'/roles/tenant_owner')
            ->assertConflict()->assertJsonPath('errors.code', 'MEMBERSHIP_INACTIVE');
    }

    // ------------------------------------------------------------- membership

    public function test_disable_and_enable_membership_without_touching_global_account(): void
    {
        [$alpha, $owner] = $this->tenantWithOwner();
        [$beta] = $this->tenantWithOwner('beta-academy', 'Beta Academy');
        $person = User::factory()->create();
        $alphaMembership = $this->addMember($alpha, [RoleCode::Tutor], $person);
        $betaMembership = $this->addMember($beta, [RoleCode::Tutor], $person);

        $this->actAs($owner)->postJson(self::BASE.'/'.$alphaMembership->public_id.'/disable', [
            'reason' => 'Left the institute',
        ])->assertOk()->assertJsonPath('data.membership_status', 'disabled');

        $this->assertSame('active', $person->fresh()->status);
        $this->assertTrue($betaMembership->fresh()->isActive(), 'other tenant memberships unaffected');

        // The disabled member loses access to this tenant only.
        $this->actAs($person->fresh())->getJson('/api/v1/tenants/alpha-tuition/auth/context')->assertNotFound();
        $this->actAs($person->fresh())->getJson('/api/v1/tenants/beta-academy/auth/context')->assertOk();

        $this->actAs($owner)->postJson(self::BASE.'/'.$alphaMembership->public_id.'/enable')
            ->assertOk()->assertJsonPath('data.membership_status', 'active');

        $this->assertSame(
            'Left the institute',
            DB::table('audit_logs')->where('action', 'tenant.membership.disabled')->value('reason')
        );
    }

    public function test_owner_cannot_disable_self(): void
    {
        [$tenant, $owner] = $this->tenantWithOwner();
        $this->addMember($tenant, [RoleCode::TenantOwner]);

        $this->actAs($owner)
            ->postJson(self::BASE.'/'.$this->membershipOf($tenant, $owner)->public_id.'/disable')
            ->assertConflict()->assertJsonPath('errors.code', 'SELF_DISABLE_NOT_ALLOWED');
    }

    public function test_operations_on_other_tenants_members_are_not_found(): void
    {
        [, $owner] = $this->tenantWithOwner();
        [$beta] = $this->tenantWithOwner('beta-academy', 'Beta Academy');
        $betaTutor = $this->addMember($beta, [RoleCode::Tutor]);

        $id = $betaTutor->public_id;
        $this->actAs($owner)->postJson(self::BASE."/{$id}/disable")->assertNotFound();
        $this->actAs($owner)->postJson(self::BASE."/{$id}/enable")->assertNotFound();
        $this->actAs($owner)->putJson(self::BASE."/{$id}/roles/tenant_owner")->assertNotFound();
        $this->actAs($owner)->deleteJson(self::BASE."/{$id}/roles/tutor")->assertNotFound();
        $this->actAs($owner)->patchJson(self::BASE."/{$id}/profile", ['display_name' => 'X'])->assertNotFound();

        $this->assertTrue($betaTutor->fresh()->isActive());
        $this->assertSame(['tutor'], $this->rolesOf($betaTutor));
    }

    public function test_malformed_identifiers_are_not_found(): void
    {
        [, $owner] = $this->tenantWithOwner();

        $this->actAs($owner)->getJson(self::BASE.'/1')->assertNotFound();
        $this->actAs($owner)->getJson(self::BASE.'/'.str_repeat('Z', 26))->assertNotFound();
    }

    public function test_temporary_passwords_satisfy_the_password_policy(): void
    {
        for ($i = 0; $i < 25; $i++) {
            $password = TemporaryPassword::generate();
            $this->assertMatchesRegularExpression('/[a-z]/', $password);
            $this->assertMatchesRegularExpression('/[A-Z]/', $password);
            $this->assertMatchesRegularExpression('/[0-9]/', $password);
            $this->assertGreaterThanOrEqual(12, strlen($password));
        }
    }
}
