<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * AIT-027: submission revisions (attempts) of a slot (section 8).
 *
 * A row starts as "draft" (editable by its student) and becomes "submitted"
 * once finalized; finalized rows are immutable (model guard) apart from the
 * future marking workflow status (queued, processing, needs_review,
 * completed, failed), which AIT-028/029 will drive. Composite keys force
 * the slot, examination, examination version and approved marking scheme to
 * agree, so a submission can never reference another exam's version or
 * rubric. draft_key allows at most one draft per slot. manifest_hash covers
 * the ordered file hashes and pages; rubric_hash copies the approved
 * scheme's content hash at finalization.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('submissions', function (Blueprint $table) {
            $table->engine = 'InnoDB';
            $table->charset = 'utf8mb4';
            $table->collation = 'utf8mb4_0900_ai_ci';

            $table->id();
            $table->ulid('public_id')->charset('ascii')->collation('ascii_bin')->unique();
            $table->foreignId('tenant_id')->constrained('tenants')->restrictOnDelete();
            $table->unsignedBigInteger('slot_id');
            $table->unsignedBigInteger('exam_id');
            $table->unsignedBigInteger('exam_version_id');
            $table->unsignedBigInteger('marking_scheme_version_id');
            $table->unsignedBigInteger('student_id');
            $table->unsignedBigInteger('class_id');
            $table->unsignedSmallInteger('attempt_no');
            $table->string('status', 30);
            $table->char('manifest_hash', 64)->charset('ascii')->collation('ascii_bin')->nullable();
            $table->char('rubric_hash', 64)->charset('ascii')->collation('ascii_bin')->nullable();
            $table->unsignedSmallInteger('file_count')->default(0);
            $table->unsignedSmallInteger('page_count')->nullable();
            $table->unsignedBigInteger('total_bytes')->default(0);
            $table->dateTime('submitted_at', 6)->nullable();
            $table->boolean('submitted_in_grace')->default(false);
            $table->unsignedBigInteger('finalized_by_membership_id')->nullable();
            $table->string('failure_code', 80)->nullable();
            $table->unsignedInteger('lock_version')->default(1);
            $table->unsignedBigInteger('draft_key')->nullable()
                ->storedAs("CASE WHEN status = 'draft' THEN slot_id ELSE NULL END");
            $table->dateTime('created_at', 6);
            $table->dateTime('updated_at', 6);

            $table->foreign(['tenant_id', 'slot_id', 'exam_id', 'student_id'], 'fk_submissions_slot')
                ->references(['tenant_id', 'id', 'exam_id', 'student_id'])->on('submission_slots')->restrictOnDelete();
            $table->foreign(['tenant_id', 'exam_id', 'exam_version_id'], 'fk_submissions_exam_version')
                ->references(['tenant_id', 'exam_id', 'id'])->on('exam_versions')->restrictOnDelete();
            $table->foreign(['tenant_id', 'exam_version_id', 'marking_scheme_version_id'], 'fk_submissions_scheme')
                ->references(['tenant_id', 'exam_version_id', 'id'])->on('marking_scheme_versions')->restrictOnDelete();
            $table->foreign(['tenant_id', 'class_id'], 'fk_submissions_class')
                ->references(['tenant_id', 'id'])->on('classes')->restrictOnDelete();
            $table->foreign(['tenant_id', 'finalized_by_membership_id'], 'fk_submissions_finalizer')
                ->references(['tenant_id', 'id'])->on('tenant_memberships')->restrictOnDelete();

            $table->unique(['tenant_id', 'id'], 'uq_submissions_tenant_id');
            $table->unique(['tenant_id', 'slot_id', 'attempt_no'], 'uq_submissions_attempt');
            $table->unique(['tenant_id', 'slot_id', 'id'], 'uq_submissions_slot_id');
            $table->unique(['tenant_id', 'id', 'exam_version_id'], 'uq_submissions_version');
            $table->unique(['tenant_id', 'draft_key'], 'uq_submissions_one_draft');
            $table->index(['tenant_id', 'status', 'created_at'], 'idx_submissions_status');
            $table->index(['tenant_id', 'student_id', 'submitted_at'], 'idx_submissions_student');
            $table->index(['tenant_id', 'exam_id', 'status'], 'idx_submissions_exam');
        });

        DB::statement("ALTER TABLE submissions ADD CONSTRAINT chk_submissions_status CHECK (status IN ('draft', 'submitted', 'queued', 'processing', 'needs_review', 'completed', 'failed'))");
        // A finalized revision always has its time, manifest, rubric hash and pages.
        DB::statement("ALTER TABLE submissions ADD CONSTRAINT chk_submissions_finalized CHECK (status = 'draft' OR (submitted_at IS NOT NULL AND manifest_hash IS NOT NULL AND rubric_hash IS NOT NULL AND page_count IS NOT NULL AND file_count > 0))");
        DB::statement('ALTER TABLE submissions ADD CONSTRAINT chk_submissions_attempt CHECK (attempt_no >= 1)');

        Schema::table('submission_slots', function (Blueprint $table) {
            $table->foreign(['tenant_id', 'id', 'current_submission_id'], 'fk_submission_slots_current')
                ->references(['tenant_id', 'slot_id', 'id'])->on('submissions')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('submission_slots', function (Blueprint $table) {
            $table->dropForeign('fk_submission_slots_current');
        });

        Schema::dropIfExists('submissions');
    }
};
