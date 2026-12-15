<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * AIT-023: examinations (database architecture section 6).
 *
 * Deviation: one class per examination (class_id) instead of the per-version
 * exam_classes table; Phase 1 assigns each paper to one class. Title, schedule
 * and lifecycle live here; questions and marks live in exam_versions.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('exams', function (Blueprint $table) {
            $table->engine = 'InnoDB';
            $table->charset = 'utf8mb4';
            $table->collation = 'utf8mb4_0900_ai_ci';

            $table->id();
            $table->ulid('public_id')->charset('ascii')->collation('ascii_bin')->unique();
            $table->foreignId('tenant_id')->constrained('tenants')->restrictOnDelete();
            $table->unsignedBigInteger('class_id');
            $table->unsignedBigInteger('created_by_membership_id');
            $table->unsignedBigInteger('current_version_id')->nullable();

            $table->string('title', 200);
            $table->text('description')->nullable();
            $table->string('status', 20);
            $table->dateTime('opens_at', 6)->nullable();
            $table->dateTime('closes_at', 6)->nullable();
            $table->dateTime('ready_at', 6)->nullable();
            $table->dateTime('published_at', 6)->nullable();
            $table->dateTime('closed_at', 6)->nullable();
            $table->dateTime('archived_at', 6)->nullable();

            $table->dateTime('created_at', 6);
            $table->dateTime('updated_at', 6);

            $table->foreign(['tenant_id', 'class_id'], 'fk_exams_class')
                ->references(['tenant_id', 'id'])->on('classes')->restrictOnDelete();
            $table->foreign(['tenant_id', 'created_by_membership_id'], 'fk_exams_creator')
                ->references(['tenant_id', 'id'])->on('tenant_memberships')->restrictOnDelete();

            $table->unique(['tenant_id', 'id'], 'uq_exams_tenant_id');
            $table->index(['tenant_id', 'status', 'opens_at'], 'idx_exams_status_opens');
            $table->index(['tenant_id', 'class_id', 'status'], 'idx_exams_class_status');
        });

        DB::statement("ALTER TABLE exams ADD CONSTRAINT chk_exams_status CHECK (status IN ('draft', 'ready', 'published', 'closed', 'archived'))");
        DB::statement('ALTER TABLE exams ADD CONSTRAINT chk_exams_schedule CHECK (opens_at IS NULL OR closes_at IS NULL OR closes_at > opens_at)');
    }

    public function down(): void
    {
        Schema::dropIfExists('exams');
    }
};
