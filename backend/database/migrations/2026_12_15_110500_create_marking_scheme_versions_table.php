<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * AIT-025: marking scheme versions (database architecture section 7).
 *
 * Approved versions are immutable (enforced by the services and models;
 * content_hash records the approved canonical content). lock_version supports
 * optimistic concurrency for draft edits.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('marking_scheme_versions', function (Blueprint $table) {
            $table->engine = 'InnoDB';
            $table->charset = 'utf8mb4';
            $table->collation = 'utf8mb4_0900_ai_ci';

            $table->id();
            $table->ulid('public_id')->charset('ascii')->collation('ascii_bin')->unique();
            $table->foreignId('tenant_id')->constrained('tenants')->restrictOnDelete();
            $table->unsignedBigInteger('exam_version_id');
            $table->unsignedInteger('version_no');
            $table->string('status', 20);
            $table->string('source', 20);
            $table->unsignedInteger('lock_version')->default(1);
            $table->unsignedBigInteger('created_by_membership_id');
            $table->unsignedBigInteger('approved_by_membership_id')->nullable();
            $table->dateTime('approved_at', 6)->nullable();
            $table->char('content_hash', 64)->charset('ascii')->collation('ascii_bin')->nullable();
            $table->dateTime('retired_at', 6)->nullable();

            $table->dateTime('created_at', 6);
            $table->dateTime('updated_at', 6);

            $table->foreign(['tenant_id', 'exam_version_id'], 'fk_msv_exam_version')
                ->references(['tenant_id', 'id'])->on('exam_versions')->restrictOnDelete();
            $table->foreign(['tenant_id', 'created_by_membership_id'], 'fk_msv_creator')
                ->references(['tenant_id', 'id'])->on('tenant_memberships')->restrictOnDelete();
            $table->foreign(['tenant_id', 'approved_by_membership_id'], 'fk_msv_approver')
                ->references(['tenant_id', 'id'])->on('tenant_memberships')->restrictOnDelete();

            $table->unique(['tenant_id', 'id'], 'uq_msv_tenant_id');
            $table->unique(['tenant_id', 'exam_version_id', 'id'], 'uq_msv_version_id');
            $table->unique(['tenant_id', 'exam_version_id', 'version_no'], 'uq_msv_number');
        });

        DB::statement("ALTER TABLE marking_scheme_versions ADD CONSTRAINT chk_msv_status CHECK (status IN ('draft', 'approved', 'retired'))");
        DB::statement("ALTER TABLE marking_scheme_versions ADD CONSTRAINT chk_msv_source CHECK (source IN ('manual', 'ai_extraction', 'copy'))");
        DB::statement("ALTER TABLE marking_scheme_versions ADD CONSTRAINT chk_msv_approval CHECK (status = 'draft' OR (approved_at IS NOT NULL AND approved_by_membership_id IS NOT NULL AND content_hash IS NOT NULL))");
    }

    public function down(): void
    {
        Schema::dropIfExists('marking_scheme_versions');
    }
};
