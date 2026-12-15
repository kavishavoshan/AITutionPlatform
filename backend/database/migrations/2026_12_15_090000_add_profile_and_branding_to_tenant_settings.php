<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * AIT-019: tenant-owned business profile and basic branding.
 *
 * Stored on tenant_settings (tenant-owned) rather than tenants (global,
 * platform-controlled lifecycle fields).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('tenant_settings', function (Blueprint $table) {
            $table->text('description')->nullable()->after('locale');
            $table->string('contact_email', 254)->nullable()->after('description');
            $table->string('contact_phone', 30)->nullable()->after('contact_email');
            $table->string('brand_primary_color', 7)
                ->charset('ascii')
                ->collation('ascii_bin')
                ->nullable()
                ->after('contact_phone');
            $table->string('brand_tagline', 150)->nullable()->after('brand_primary_color');
        });
    }

    public function down(): void
    {
        Schema::table('tenant_settings', function (Blueprint $table) {
            $table->dropColumn([
                'description',
                'contact_email',
                'contact_phone',
                'brand_primary_color',
                'brand_tagline',
            ]);
        });
    }
};
