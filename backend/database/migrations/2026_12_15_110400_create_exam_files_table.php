<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * AIT-024: files attached to an examination version (question paper, model
 * answer, reference). A new exam version reuses immutable stored files.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('exam_files', function (Blueprint $table) {
            $table->engine = 'InnoDB';
            $table->charset = 'utf8mb4';
            $table->collation = 'utf8mb4_0900_ai_ci';

            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->restrictOnDelete();
            $table->unsignedBigInteger('exam_version_id');
            $table->unsignedBigInteger('file_id');
            $table->string('purpose', 30);
            $table->unsignedInteger('display_order');

            $table->dateTime('created_at', 6);
            $table->dateTime('updated_at', 6);

            $table->foreign(['tenant_id', 'exam_version_id'], 'fk_exam_files_version')
                ->references(['tenant_id', 'id'])->on('exam_versions')->restrictOnDelete();
            $table->foreign(['tenant_id', 'file_id'], 'fk_exam_files_file')
                ->references(['tenant_id', 'id'])->on('stored_files')->restrictOnDelete();

            $table->unique(['tenant_id', 'id'], 'uq_exam_files_tenant_id');
            $table->unique(['tenant_id', 'exam_version_id', 'purpose', 'display_order'], 'uq_exam_files_order');
            $table->unique(['tenant_id', 'exam_version_id', 'file_id'], 'uq_exam_files_file');
            $table->index(['tenant_id', 'file_id'], 'idx_exam_files_file');
        });

        DB::statement("ALTER TABLE exam_files ADD CONSTRAINT chk_exam_files_purpose CHECK (purpose IN ('question_paper', 'model_answer', 'reference'))");
    }

    public function down(): void
    {
        Schema::dropIfExists('exam_files');
    }
};
