<?php

namespace Tests\Feature\TenantManagement;

use App\Modules\Auth\Enums\RoleCode;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Support\TenantFixtures;
use Tests\TestCase;

class TenantManagementSchemaTest extends TestCase
{
    use RefreshDatabase;
    use TenantFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootTenantFixtures();
    }

    public function test_tables_and_columns_exist(): void
    {
        $this->assertTrue(Schema::hasColumns('tutor_profiles', ['tenant_id', 'membership_id', 'display_name', 'contact_phone', 'bio']));
        $this->assertTrue(Schema::hasColumns('audit_logs', ['tenant_id', 'actor_user_id', 'actor_membership_id', 'action', 'resource_type', 'resource_public_id', 'correlation_id', 'safe_changes', 'reason', 'occurred_at']));
        $this->assertFalse(Schema::hasColumn('audit_logs', 'updated_at'));
        $this->assertTrue(Schema::hasColumns('users', ['must_change_password', 'password_changed_at']));
        $this->assertTrue(Schema::hasColumns('tenant_settings', ['description', 'contact_email', 'contact_phone', 'brand_primary_color', 'brand_tagline']));
        $this->assertFalse(Schema::hasColumn('tutor_profiles', 'password'));
    }

    public function test_tutor_profile_cannot_reference_another_tenants_membership(): void
    {
        [$alpha] = $this->tenantWithOwner();
        [$beta] = $this->tenantWithOwner('beta-academy', 'Beta Academy');
        $betaMember = $this->addMember($beta, [RoleCode::Tutor]);

        $this->expectException(QueryException::class);

        DB::table('tutor_profiles')->insert([
            'tenant_id' => $alpha->id,
            'membership_id' => $betaMember->id,
            'display_name' => 'Cross tenant',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    public function test_one_tutor_profile_per_membership(): void
    {
        [$alpha] = $this->tenantWithOwner();
        $member = $this->addMember($alpha, [RoleCode::Tutor]);
        $row = ['tenant_id' => $alpha->id, 'membership_id' => $member->id, 'display_name' => 'A', 'created_at' => now(), 'updated_at' => now()];

        DB::table('tutor_profiles')->insert($row);

        $this->expectException(QueryException::class);
        DB::table('tutor_profiles')->insert($row);
    }

    public function test_audit_actor_membership_must_belong_to_the_same_tenant(): void
    {
        [$alpha] = $this->tenantWithOwner();
        [$beta] = $this->tenantWithOwner('beta-academy', 'Beta Academy');
        $betaMember = $this->addMember($beta, [RoleCode::Tutor]);

        $this->expectException(QueryException::class);

        DB::table('audit_logs')->insert([
            'tenant_id' => $alpha->id,
            'actor_membership_id' => $betaMember->id,
            'action' => 'x',
            'resource_type' => 'tenant',
            'correlation_id' => '01KCAAAAAAAAAAAAAAAAAAAAAA',
            'occurred_at' => now(),
            'created_at' => now(),
        ]);
    }

    public function test_provisioned_owner_without_profile_can_still_be_listed(): void
    {
        [, $owner] = $this->tenantWithOwner();

        $this->actAs($owner)->getJson('/api/v1/tenants/alpha-tuition/users')
            ->assertOk()
            ->assertJsonPath('data.0.tutor_profile', null)
            ->assertJsonPath('data.0.is_current_user', true)
            ->assertJsonPath('data.0.roles', ['tenant_owner']);
    }
}
