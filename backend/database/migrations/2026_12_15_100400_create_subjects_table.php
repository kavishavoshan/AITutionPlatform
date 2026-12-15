<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * AIT-022: tenant subjects (database architecture section 5).
 * Subjects are deactivated, never deleted, once classes reference them.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('subjects', function (Blueprint $table) {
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

            $table->string('code', 30);
            $table->string('name', 150);
            $table->text('description')->nullable();
            $table->string('status', 20);

            $table->dateTime('created_at', 6);
            $table->dateTime('updated_at', 6);

            $table->unique(['tenant_id', 'id'], 'uq_subjects_tenant_id');
            $table->unique(['tenant_id', 'code'], 'uq_subjects_code');
            $table->index(['tenant_id', 'status', 'name'], 'idx_subjects_status_name');
        });

        DB::statement("
            ALTER TABLE subjects
            ADD CONSTRAINT chk_subjects_status
            CHECK (status IN ('active', 'inactive'))
        ");
    }

    public function down(): void
    {
        Schema::dropIfExists('subjects');
    }
};
