<?php

namespace Tests\Feature\TenantManagement;

use App\Models\AuditLog;
use App\Models\TenantSetting;
use App\Models\User;
use App\Modules\Auth\Enums\RoleCode;
use App\Modules\Auth\Services\RoleAssignmentService;
use App\Modules\Tenant\Services\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\TenantFixtures;
use Tests\TestCase;

class TenantSettingsApiTest extends TestCase
{
    use RefreshDatabase;
    use TenantFixtures;

    private const URL = '/api/v1/tenants/alpha-tuition/settings';

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootTenantFixtures();
    }

    public function test_owner_can_view_settings(): void
    {
        [$tenant, $owner] = $this->tenantWithOwner();

        $this->actAs($owner)->getJson(self::URL)
            ->assertOk()
            ->assertHeader('Cache-Control', 'no-store, private')
            ->assertJsonPath('data.tenant.public_id', $tenant->public_id)
            ->assertJsonPath('data.tenant.slug', 'alpha-tuition')
            ->assertJsonPath('data.tenant.status', 'active')
            ->assertJsonPath('data.profile.name', 'Alpha Tuition')
            ->assertJsonPath('data.preferences.timezone', 'Asia/Colombo')
            ->assertJsonPath('data.preferences.locale', 'en')
            ->assertJsonPath('data.publication.mode', 'manual')
            ->assertJsonPath('data.publication.automatic_enabled', false)
            ->assertJsonPath('data.upload_limits.max_file_size_mb', 10)
            ->assertJsonPath('data.platform_limits.max_pages', 10)
            ->assertJsonMissingPath('data.tenant.id')
            ->assertJsonMissingPath('data.retention_policy');
    }

    public function test_owner_can_update_each_section_and_changes_are_audited(): void
    {
        [$tenant, $owner] = $this->tenantWithOwner();

        $this->actAs($owner)->patchJson(self::URL, [
            'profile' => [
                'name' => '  Alpha Tuition Centre ',
                'description' => 'A-level science classes',
                'contact_email' => 'Office@Example.TEST',
                'contact_phone' => '+94 71 234 5678',
            ],
            'preferences' => ['timezone' => 'Asia/Kolkata', 'locale' => 'si'],
            'branding' => ['primary_color' => '#1D4ED8', 'tagline' => 'Learn with confidence'],
            'publication' => ['mode' => 'automatic', 'automatic_enabled' => true],
            'upload_limits' => [
                'max_file_size_mb' => 5,
                'max_pages' => 4,
                'allowed_mime_types' => ['application/pdf', 'image/png'],
            ],
        ])->assertOk()
            ->assertJsonPath('data.profile.name', 'Alpha Tuition Centre')
            ->assertJsonPath('data.profile.contact_email', 'office@example.test')
            ->assertJsonPath('data.preferences.locale', 'si')
            ->assertJsonPath('data.branding.primary_color', '#1d4ed8')
            ->assertJsonPath('data.publication.automatic_enabled', true)
            ->assertJsonPath('data.upload_limits.max_pages', 4)
            ->assertJsonPath('data.upload_limits.allowed_mime_types', ['application/pdf', 'image/png']);

        $tenant->refresh();
        $this->assertSame('Alpha Tuition Centre', $tenant->name);
        $this->assertSame('Asia/Kolkata', $tenant->timezone, 'tenants.timezone stays in sync');
        $this->assertSame('alpha-tuition', $tenant->slug);

        $log = DB::table('audit_logs')->where('tenant_id', $tenant->id)->sole();
        $this->assertSame('tenant.settings.updated', $log->action);
        $this->assertSame($tenant->public_id, $log->resource_public_id);
        $changes = json_decode($log->safe_changes, true);
        $this->assertSame(['changed' => true], $changes['contact_email'], 'personal values are not logged');
        $this->assertSame(['changed' => true], $changes['contact_phone']);
        $this->assertStringNotContainsString('office@example.test', $log->safe_changes);
        $this->assertSame('Asia/Kolkata', $changes['timezone']['to']);
    }

    public function test_partial_update_leaves_other_fields_unchanged(): void
    {
        [, $owner] = $this->tenantWithOwner();

        $this->actAs($owner)
            ->patchJson(self::URL, ['branding' => ['tagline' => 'New tagline']])
            ->assertOk()
            ->assertJsonPath('data.branding.tagline', 'New tagline')
            ->assertJsonPath('data.profile.name', 'Alpha Tuition')
            ->assertJsonPath('data.upload_limits.max_file_size_mb', 10);
    }

    public function test_platform_controlled_fields_are_rejected(): void
    {
        [$tenant, $owner] = $this->tenantWithOwner();

        foreach (['slug' => 'hijack', 'status' => 'closed', 'tenant_id' => 999, 'retention_policy' => ['days' => 1]] as $field => $value) {
            $this->actAs($owner)
                ->patchJson(self::URL, [$field => $value, 'branding' => ['tagline' => 'x']])
                ->assertUnprocessable()
                ->assertJsonPath('errors.code', 'VALIDATION_ERROR')
                ->assertJsonStructure(['errors' => ['fields' => [$field]]]);
        }

        $this->assertSame('alpha-tuition', $tenant->fresh()->slug);
        $this->assertSame('active', $tenant->fresh()->status->value);
    }

    public function test_unknown_section_fields_are_rejected(): void
    {
        [, $owner] = $this->tenantWithOwner();

        $this->actAs($owner)
            ->patchJson(self::URL, ['profile' => ['name' => 'X', 'slug' => 'other']])
            ->assertUnprocessable();
    }

    public function test_invalid_settings_are_rejected(): void
    {
        [, $owner] = $this->tenantWithOwner();

        $cases = [
            ['preferences' => ['timezone' => 'Mars/Olympus']],
            ['preferences' => ['locale' => 'fr']],
            ['branding' => ['primary_color' => 'blue']],
            ['branding' => ['primary_color' => '#12345']],
            ['profile' => ['contact_email' => 'not-an-email']],
            ['profile' => ['contact_phone' => 'call me']],
            ['profile' => ['name' => '']],
            ['profile' => ['name' => str_repeat('a', 151)]],
            ['publication' => ['mode' => 'instant']],
            ['upload_limits' => ['max_file_size_mb' => 11]],
            ['upload_limits' => ['max_pages' => 0]],
            ['upload_limits' => ['allowed_mime_types' => []]],
            ['upload_limits' => ['allowed_mime_types' => ['application/x-msdownload']]],
            [],
        ];

        foreach ($cases as $payload) {
            $this->actAs($owner)
                ->patchJson(self::URL, $payload)
                ->assertUnprocessable();
        }
    }

    public function test_automatic_publication_requires_automatic_mode(): void
    {
        [$tenant, $owner] = $this->tenantWithOwner();

        $this->actAs($owner)
            ->patchJson(self::URL, ['publication' => ['mode' => 'manual', 'automatic_enabled' => true]])
            ->assertUnprocessable()
            ->assertJsonStructure(['errors' => ['fields' => ['publication.automatic_enabled']]]);

        $this->actAs($owner)
            ->patchJson(self::URL, ['publication' => ['mode' => 'automatic', 'automatic_enabled' => true]])
            ->assertOk();

        // Switching back to manual always disables automatic publication.
        $this->actAs($owner)
            ->patchJson(self::URL, ['publication' => ['mode' => 'manual']])
            ->assertOk()
            ->assertJsonPath('data.publication.automatic_enabled', false);

        $this->assertFalse(
            TenantSetting::query()->where('tenant_id', $tenant->id)->sole()->allowsAutomaticPublication()
        );
    }

    public function test_truthy_automatic_flag_in_manual_mode_is_rejected(): void
    {
        [, $owner] = $this->tenantWithOwner();

        foreach ([1, '1', 'true'] as $truthy) {
            $response = $this->actAs($owner)
                ->patchJson(self::URL, ['publication' => ['mode' => 'manual', 'automatic_enabled' => $truthy]]);

            $this->assertSame(422, $response->status(), 'value: '.var_export($truthy, true));
        }
    }

    public function test_failed_validation_does_not_change_anything(): void
    {
        [$tenant, $owner] = $this->tenantWithOwner();

        $this->actAs($owner)->patchJson(self::URL, [
            'profile' => ['name' => 'Changed'],
            'publication' => ['mode' => 'manual', 'automatic_enabled' => true],
        ])->assertUnprocessable();

        $this->assertSame('Alpha Tuition', $tenant->fresh()->name, 'transaction rolled back');
        $this->assertSame(0, DB::table('audit_logs')->count());
    }

    public function test_tutor_and_student_cannot_view_or_update_settings(): void
    {
        [$tenant] = $this->tenantWithOwner();

        foreach ([RoleCode::Tutor, RoleCode::Student] as $role) {
            $member = $this->addMember($tenant, [$role]);

            $this->actAs($member->user)->getJson(self::URL)->assertForbidden();
            $this->actAs($member->user)
                ->patchJson(self::URL, ['profile' => ['name' => 'Hijacked']])
                ->assertForbidden();
        }

        $this->assertSame('Alpha Tuition', $tenant->fresh()->name);
    }

    public function test_cross_tenant_access_is_denied(): void
    {
        [, $alphaOwner] = $this->tenantWithOwner();
        [$beta] = $this->tenantWithOwner('beta-academy', 'Beta Academy');

        $this->actAs($alphaOwner)
            ->getJson('/api/v1/tenants/beta-academy/settings')
            ->assertNotFound();

        $this->actAs($alphaOwner)
            ->patchJson('/api/v1/tenants/beta-academy/settings', ['profile' => ['name' => 'Hijacked']])
            ->assertNotFound();

        $this->assertSame('Beta Academy', $beta->fresh()->name);
    }

    public function test_platform_admin_without_membership_cannot_access_tenant_settings(): void
    {
        $this->tenantWithOwner();
        $admin = User::factory()->create();
        app(RoleAssignmentService::class)
            ->assignPlatformRole($admin, RoleCode::PlatformAdmin);

        $this->actAs($admin)->getJson(self::URL)->assertNotFound();
    }

    public function test_guests_are_rejected(): void
    {
        $this->tenantWithOwner();

        $this->getJson(self::URL)->assertUnauthorized();
        $this->patchJson(self::URL, ['profile' => ['name' => 'x']])->assertUnauthorized();
    }

    public function test_audit_logs_are_append_only(): void
    {
        [$tenant, $owner] = $this->tenantWithOwner();

        $this->actAs($owner)
            ->patchJson(self::URL, ['branding' => ['tagline' => 'Audited']])
            ->assertOk();

        app(TenantContext::class)
            ->initialize($tenant, $this->membershipOf($tenant, $owner));

        $log = AuditLog::query()->sole();

        try {
            $log->forceFill(['action' => 'tampered'])->save();
            $this->fail('Audit log update was not refused.');
        } catch (\LogicException) {
        }

        try {
            $log->delete();
            $this->fail('Audit log delete was not refused.');
        } catch (\LogicException) {
        }

        $this->assertSame('tenant.settings.updated', DB::table('audit_logs')->value('action'));
    }
}
