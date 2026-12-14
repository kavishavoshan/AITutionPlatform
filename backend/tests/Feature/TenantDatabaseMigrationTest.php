<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class TenantDatabaseMigrationTest extends TestCase
{
    use RefreshDatabase;

    public function test_tenant_tables_exist(): void
    {
        $this->assertTrue(Schema::hasTable('tenants'));
        $this->assertTrue(Schema::hasTable('tenant_settings'));
        $this->assertTrue(Schema::hasTable('tenant_memberships'));
    }

    public function test_tenants_have_required_columns(): void
    {
        $this->assertTrue(Schema::hasColumns('tenants', [
            'id',
            'public_id',
            'name',
            'slug',
            'status',
            'timezone',
            'activated_at',
            'created_at',
            'updated_at',
        ]));
    }

    public function test_tenant_settings_have_required_columns(): void
    {
        $this->assertTrue(Schema::hasColumns('tenant_settings', [
            'id',
            'tenant_id',
            'timezone',
            'locale',
            'publication_mode',
            'publication_enabled',
            'upload_limits',
            'retention_policy',
            'created_at',
            'updated_at',
        ]));
    }

    public function test_memberships_have_required_columns(): void
    {
        $this->assertTrue(Schema::hasColumns('tenant_memberships', [
            'id',
            'public_id',
            'tenant_id',
            'user_id',
            'status',
            'joined_at',
            'disabled_at',
            'created_at',
            'updated_at',
        ]));
    }
}
