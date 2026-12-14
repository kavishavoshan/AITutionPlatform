<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * AIT-020: tenant-scoped tutor profile (database architecture section 5).
 *
 * display_name is the approved column; contact_phone and bio are minimal
 * Phase 1 extensions. No credentials are stored here.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('tutor_profiles', function (Blueprint $table) {
            $table->engine = 'InnoDB';
            $table->charset = 'utf8mb4';
            $table->collation = 'utf8mb4_0900_ai_ci';

            $table->id();

            $table->foreignId('tenant_id')
                ->constrained('tenants')
                ->restrictOnDelete();

            $table->unsignedBigInteger('membership_id');

            $table->string('display_name', 150);
            $table->string('contact_phone', 30)->nullable();
            $table->text('bio')->nullable();

            $table->dateTime('created_at', 6);
            $table->dateTime('updated_at', 6);

            $table->foreign(
                ['tenant_id', 'membership_id'],
                'fk_tutor_profiles_membership'
            )->references(['tenant_id', 'id'])
                ->on('tenant_memberships')
                ->restrictOnDelete();

            $table->unique(
                ['tenant_id', 'membership_id'],
                'uq_tutor_profiles_membership'
            );

            $table->unique(
                ['tenant_id', 'id'],
                'uq_tutor_profiles_tenant_id'
            );
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('tutor_profiles');
    }
};
