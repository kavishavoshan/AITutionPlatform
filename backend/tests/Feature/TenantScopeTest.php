<?php

namespace Tests\Feature;

use App\Models\Tenant;
use App\Models\TenantMembership;
use App\Models\User;
use App\Modules\Tenant\Enums\MembershipStatus;
use App\Modules\Tenant\Enums\PublicationMode;
use App\Modules\Tenant\Enums\TenantStatus;
use App\Modules\Tenant\Exceptions\TenantContextException;
use App\Modules\Tenant\Services\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\Models\ScopedTenantSetting;
use Tests\TestCase;

class TenantScopeTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $first;

    private Tenant $second;

    private TenantContext $context;

    protected function setUp(): void
    {
        parent::setUp();

        $this->context = app(TenantContext::class);

        $this->first = $this->createTenant('tenant-one');
        $this->second = $this->createTenant('tenant-two');
    }

    protected function tearDown(): void
    {
        if (isset($this->context)) {
            $this->context->clear();
        }

        parent::tearDown();
    }

    private function createTenant(string $slug): Tenant
    {
        return Tenant::create([
            'name' => $slug,
            'slug' => $slug,
            'status' => TenantStatus::Active,
            'timezone' => 'Asia/Colombo',
            'activated_at' => now(),
        ]);
    }

    private function activate(Tenant $tenant): void
    {
        $this->context->clear();

        $user = User::factory()->create();

        $membership = new TenantMembership([
            'status' => MembershipStatus::Active,
            'joined_at' => now(),
        ]);

        $membership->tenant()->associate($tenant);
        $membership->user()->associate($user);
        $membership->save();

        $this->context->initialize($tenant, $membership);
    }

    private function settingsData(): array
    {
        return [
            'timezone' => 'Asia/Colombo',
            'locale' => 'en',
            'publication_mode' => PublicationMode::Manual,
            'publication_enabled' => false,
            'upload_limits' => ['max_pages' => 10],
        ];
    }

    public function test_queries_require_tenant_context(): void
    {
        $this->expectException(TenantContextException::class);

        ScopedTenantSetting::query()->get();
    }

    public function test_creation_requires_tenant_context(): void
    {
        $this->expectException(TenantContextException::class);

        ScopedTenantSetting::create($this->settingsData());
    }

    public function test_creation_assigns_current_tenant(): void
    {
        $this->activate($this->first);

        $settings = ScopedTenantSetting::create(
            $this->settingsData()
        );

        $this->assertSame(
            $this->first->id,
            $settings->tenant_id
        );
    }

    public function test_queries_only_return_current_tenant(): void
    {
        $this->first->settings()->create($this->settingsData());
        $this->second->settings()->create($this->settingsData());

        $this->activate($this->first);

        $settings = ScopedTenantSetting::query()->get();

        $this->assertCount(1, $settings);
        $this->assertSame(
            $this->first->id,
            $settings->first()->tenant_id
        );
    }

    public function test_cross_tenant_record_cannot_be_found(): void
    {
        $settings = $this->second->settings()->create(
            $this->settingsData()
        );

        $this->activate($this->first);

        $this->assertNull(
            ScopedTenantSetting::find($settings->id)
        );
    }

    public function test_cross_tenant_creation_is_rejected(): void
    {
        $this->activate($this->first);

        $settings = new ScopedTenantSetting(
            $this->settingsData()
        );

        $settings->tenant_id = $this->second->id;

        $this->expectException(TenantContextException::class);

        $settings->save();
    }

    public function test_tenant_ownership_cannot_be_changed(): void
    {
        $this->activate($this->first);

        $settings = ScopedTenantSetting::create(
            $this->settingsData()
        );

        $settings->tenant_id = $this->second->id;

        $this->expectException(TenantContextException::class);

        $settings->save();
    }

    public function test_cross_tenant_model_update_is_rejected(): void
    {
        $this->activate($this->first);

        $settings = ScopedTenantSetting::create(
            $this->settingsData()
        );

        $this->activate($this->second);

        $this->expectException(TenantContextException::class);

        $settings->update(['locale' => 'si']);
    }

    public function test_cross_tenant_model_delete_is_rejected(): void
    {
        $this->activate($this->first);

        $settings = ScopedTenantSetting::create(
            $this->settingsData()
        );

        $this->activate($this->second);

        $this->expectException(TenantContextException::class);

        $settings->delete();
    }

    public function test_current_tenant_model_can_be_updated(): void
    {
        $this->activate($this->first);

        $settings = ScopedTenantSetting::create(
            $this->settingsData()
        );

        $settings->update(['locale' => 'si']);

        $this->assertSame(
            'si',
            $settings->fresh()->locale
        );
    }

    public function test_current_tenant_model_can_be_deleted(): void
    {
        $this->activate($this->first);

        $settings = ScopedTenantSetting::create(
            $this->settingsData()
        );

        $settings->delete();

        $this->assertDatabaseMissing('tenant_settings', [
            'id' => $settings->id,
        ]);
    }

    public function test_scope_uses_current_context_after_switch(): void
    {
        $this->first->settings()->create($this->settingsData());
        $this->second->settings()->create($this->settingsData());

        $this->activate($this->first);

        $this->assertSame(
            $this->first->id,
            ScopedTenantSetting::query()->first()->tenant_id
        );

        $this->activate($this->second);

        $this->assertSame(
            $this->second->id,
            ScopedTenantSetting::query()->first()->tenant_id
        );
    }

    public function test_context_tenant_id_is_not_mutable(): void
    {
        $this->activate($this->first);

        $originalId = $this->first->id;

        $this->context->tenant()->id = $this->second->id;

        $this->assertSame(
            $originalId,
            $this->context->tenantId()
        );
    }

    public function test_scoped_bulk_update_filters_other_tenants(): void
    {
        $first = $this->first->settings()->create(
            $this->settingsData()
        );

        $second = $this->second->settings()->create(
            $this->settingsData()
        );

        $this->activate($this->first);

        $affected = ScopedTenantSetting::query()->update([
            'locale' => 'si',
        ]);

        $this->assertSame(1, $affected);
        $this->assertSame('si', $first->fresh()->locale);
        $this->assertSame('en', $second->fresh()->locale);
    }
}
