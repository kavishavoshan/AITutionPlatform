<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * AIT-023: examination versions. Questions, marks, instructions and files
 * belong to a version. A version is frozen when the exam is marked ready;
 * later changes create a new version, so historical content is preserved.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('exam_versions', function (Blueprint $table) {
            $table->engine = 'InnoDB';
            $table->charset = 'utf8mb4';
            $table->collation = 'utf8mb4_0900_ai_ci';

            $table->id();
            $table->ulid('public_id')->charset('ascii')->collation('ascii_bin')->unique();
            $table->foreignId('tenant_id')->constrained('tenants')->restrictOnDelete();
            $table->unsignedBigInteger('exam_id');
            $table->unsignedInteger('version_no');
            $table->text('instructions')->nullable();
            $table->decimal('maximum_marks', 9, 3);
            $table->unsignedBigInteger('created_by_membership_id');
            $table->dateTime('frozen_at', 6)->nullable();

            $table->dateTime('created_at', 6);
            $table->dateTime('updated_at', 6);

            $table->foreign(['tenant_id', 'exam_id'], 'fk_exam_versions_exam')
                ->references(['tenant_id', 'id'])->on('exams')->restrictOnDelete();
            $table->foreign(['tenant_id', 'created_by_membership_id'], 'fk_exam_versions_creator')
                ->references(['tenant_id', 'id'])->on('tenant_memberships')->restrictOnDelete();

            $table->unique(['tenant_id', 'id'], 'uq_exam_versions_tenant_id');
            $table->unique(['tenant_id', 'exam_id', 'id'], 'uq_exam_versions_exam_id');
            $table->unique(['tenant_id', 'exam_id', 'version_no'], 'uq_exam_versions_number');
        });

        DB::statement('ALTER TABLE exam_versions ADD CONSTRAINT chk_exam_versions_marks CHECK (maximum_marks > 0)');

        // The current version must belong to the same exam (and tenant).
        Schema::table('exams', function (Blueprint $table) {
            $table->foreign(['tenant_id', 'id', 'current_version_id'], 'fk_exams_current_version')
                ->references(['tenant_id', 'exam_id', 'id'])->on('exam_versions')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('exams', function (Blueprint $table) {
            $table->dropForeign('fk_exams_current_version');
        });

        Schema::dropIfExists('exam_versions');
    }
};
