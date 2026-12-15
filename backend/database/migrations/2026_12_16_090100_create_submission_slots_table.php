<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * AIT-027: one logical submission slot per student and examination
 * (database architecture section 8). The slot row is locked (SELECT ... FOR
 * UPDATE) to serialize draft creation, attempt numbering and finalization.
 * attempts_allowed starts at 1 (one submission, BR-007); a tutor-authorized
 * resubmission raises it. current_submission_id points to the latest
 * finalized revision and must belong to this slot (FK added with
 * submissions).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('submission_slots', function (Blueprint $table) {
            $table->engine = 'InnoDB';
            $table->charset = 'utf8mb4';
            $table->collation = 'utf8mb4_0900_ai_ci';

            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->restrictOnDelete();
            $table->unsignedBigInteger('exam_id');
            $table->unsignedBigInteger('student_id');
            $table->unsignedBigInteger('current_submission_id')->nullable();
            $table->unsignedSmallInteger('attempts_allowed')->default(1);
            $table->dateTime('created_at', 6);
            $table->dateTime('updated_at', 6);

            $table->foreign(['tenant_id', 'exam_id'], 'fk_submission_slots_exam')
                ->references(['tenant_id', 'id'])->on('exams')->restrictOnDelete();
            $table->foreign(['tenant_id', 'student_id'], 'fk_submission_slots_student')
                ->references(['tenant_id', 'id'])->on('students')->restrictOnDelete();

            $table->unique(['tenant_id', 'id'], 'uq_submission_slots_tenant_id');
            $table->unique(['tenant_id', 'exam_id', 'student_id'], 'uq_submission_slots_student');
            $table->unique(['tenant_id', 'id', 'exam_id', 'student_id'], 'uq_submission_slots_identity');
        });

        DB::statement('ALTER TABLE submission_slots ADD CONSTRAINT chk_submission_slots_attempts CHECK (attempts_allowed BETWEEN 1 AND 10)');
    }

    public function down(): void
    {
        Schema::dropIfExists('submission_slots');
    }
};
