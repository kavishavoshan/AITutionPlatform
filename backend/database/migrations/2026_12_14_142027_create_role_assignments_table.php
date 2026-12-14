<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('role_assignments', function (Blueprint $table) {
            $table->engine = 'InnoDB';
            $table->charset = 'utf8mb4';
            $table->collation = 'utf8mb4_0900_ai_ci';

            $table->id();

            $table->foreignId('tenant_id')
                ->constrained('tenants')
                ->restrictOnDelete();

            $table->unsignedBigInteger('membership_id');

            $table->foreignId('role_id')
                ->constrained('roles')
                ->restrictOnDelete();

            $table->dateTime('created_at', 6);
            $table->dateTime('updated_at', 6);

            $table->foreign(
                ['tenant_id', 'membership_id'],
                'fk_role_assignments_membership'
            )->references(['tenant_id', 'id'])
                ->on('tenant_memberships')
                ->restrictOnDelete();

            $table->unique(
                ['tenant_id', 'membership_id', 'role_id'],
                'uq_role_assignments_membership_role'
            );

            $table->unique(
                ['tenant_id', 'id'],
                'uq_role_assignments_tenant_id'
            );
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('role_assignments');
    }
};
