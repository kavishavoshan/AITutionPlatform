<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::statement("
            ALTER TABLE tenants
            DROP CHECK chk_tenants_status,
            ADD CONSTRAINT chk_tenants_status
            CHECK (
                CAST(status AS BINARY)
                IN ('active', 'suspended', 'closed')
            )
        ");

        DB::statement("
            ALTER TABLE tenant_memberships
            DROP CHECK chk_memberships_status,
            ADD CONSTRAINT chk_memberships_status
            CHECK (
                CAST(status AS BINARY)
                IN ('active', 'disabled')
            )
        ");

        DB::statement("
            ALTER TABLE tenant_settings
            DROP CHECK chk_tenant_publication_mode,
            ADD CONSTRAINT chk_tenant_publication_mode
            CHECK (
                CAST(publication_mode AS BINARY)
                IN ('manual', 'automatic')
            )
        ");
    }

    public function down(): void
    {
        DB::statement("
            ALTER TABLE tenant_settings
            DROP CHECK chk_tenant_publication_mode,
            ADD CONSTRAINT chk_tenant_publication_mode
            CHECK (publication_mode IN ('manual', 'automatic'))
        ");

        DB::statement("
            ALTER TABLE tenant_memberships
            DROP CHECK chk_memberships_status,
            ADD CONSTRAINT chk_memberships_status
            CHECK (status IN ('active', 'disabled'))
        ");

        DB::statement("
            ALTER TABLE tenants
            DROP CHECK chk_tenants_status,
            ADD CONSTRAINT chk_tenants_status
            CHECK (status IN ('active', 'suspended', 'closed'))
        ");
    }
};
