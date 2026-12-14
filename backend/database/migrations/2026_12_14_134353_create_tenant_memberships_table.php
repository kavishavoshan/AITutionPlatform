<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('tenant_memberships', function (Blueprint $table) {
            $table->engine = 'InnoDB';
            $table->charset = 'utf8mb4';
            $table->collation = 'utf8mb4_0900_ai_ci';

            $table->id();

            $table->ulid('public_id')
                ->charset('ascii')
                ->collation('ascii_bin')
                ->unique();

            $table->foreignId('tenant_id')
                ->constrained('tenants')
                ->restrictOnDelete();

            $table->foreignId('user_id')
                ->constrained('users')
                ->restrictOnDelete();

            $table->string('status', 20);

            $table->dateTime('joined_at', 6);
            $table->dateTime('disabled_at', 6)->nullable();

            $table->dateTime('created_at', 6);
            $table->dateTime('updated_at', 6);

            $table->unique(
                ['tenant_id', 'id'],
                'uq_memberships_tenant_id'
            );

            $table->unique(
                ['tenant_id', 'user_id'],
                'uq_memberships_tenant_user'
            );

            $table->index(
                ['user_id', 'status'],
                'idx_memberships_user_status'
            );
        });

        DB::statement("
            ALTER TABLE tenant_memberships
            ADD CONSTRAINT chk_memberships_status
            CHECK (status IN ('active', 'disabled'))
        ");
    }

    public function down(): void
    {
        Schema::dropIfExists('tenant_memberships');
    }
};
