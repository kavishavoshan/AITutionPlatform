<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Minimal tenant audit log (database architecture section 13).
 * Append-only: no updated_at; resource reference is logical.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('audit_logs', function (Blueprint $table) {
            $table->engine = 'InnoDB';
            $table->charset = 'utf8mb4';
            $table->collation = 'utf8mb4_0900_ai_ci';

            $table->id();

            $table->foreignId('tenant_id')
                ->constrained('tenants')
                ->restrictOnDelete();

            $table->foreignId('actor_user_id')
                ->nullable()
                ->constrained('users')
                ->restrictOnDelete();

            $table->unsignedBigInteger('actor_membership_id')->nullable();

            $table->string('action', 80);
            $table->string('resource_type', 60);

            $table->char('resource_public_id', 26)
                ->charset('ascii')
                ->collation('ascii_bin')
                ->nullable();

            $table->string('correlation_id', 36)
                ->charset('ascii')
                ->collation('ascii_bin');

            $table->json('safe_changes')->nullable();
            $table->text('reason')->nullable();

            $table->dateTime('occurred_at', 6);
            $table->dateTime('created_at', 6);

            $table->foreign(
                ['tenant_id', 'actor_membership_id'],
                'fk_audit_logs_actor_membership'
            )->references(['tenant_id', 'id'])
                ->on('tenant_memberships')
                ->restrictOnDelete();

            $table->unique(['tenant_id', 'id'], 'uq_audit_logs_tenant_id');

            $table->index(['tenant_id', 'occurred_at'], 'idx_audit_logs_tenant_time');

            $table->index(
                ['tenant_id', 'resource_type', 'resource_public_id'],
                'idx_audit_logs_resource'
            );
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('audit_logs');
    }
};
