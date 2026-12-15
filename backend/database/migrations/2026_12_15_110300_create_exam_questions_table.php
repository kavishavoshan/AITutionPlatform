<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * AIT-023: questions of an examination version. question_code is the stable
 * identifier tutors see (1, 2, 1(a)); public_id addresses the row in the API.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('exam_questions', function (Blueprint $table) {
            $table->engine = 'InnoDB';
            $table->charset = 'utf8mb4';
            $table->collation = 'utf8mb4_0900_ai_ci';

            $table->id();
            $table->ulid('public_id')->charset('ascii')->collation('ascii_bin')->unique();
            $table->foreignId('tenant_id')->constrained('tenants')->restrictOnDelete();
            $table->unsignedBigInteger('exam_version_id');
            $table->string('question_code', 50);
            $table->unsignedInteger('display_order');
            $table->text('question_text')->nullable();
            $table->text('instructions')->nullable();
            $table->decimal('maximum_marks', 9, 3);

            $table->dateTime('created_at', 6);
            $table->dateTime('updated_at', 6);

            $table->foreign(['tenant_id', 'exam_version_id'], 'fk_exam_questions_version')
                ->references(['tenant_id', 'id'])->on('exam_versions')->restrictOnDelete();

            $table->unique(['tenant_id', 'id'], 'uq_exam_questions_tenant_id');
            $table->unique(['tenant_id', 'exam_version_id', 'id'], 'uq_exam_questions_version_id');
            $table->unique(['tenant_id', 'exam_version_id', 'question_code'], 'uq_exam_questions_code');
            $table->unique(['tenant_id', 'exam_version_id', 'display_order'], 'uq_exam_questions_order');
        });

        DB::statement('ALTER TABLE exam_questions ADD CONSTRAINT chk_exam_questions_marks CHECK (maximum_marks > 0)');
    }

    public function down(): void
    {
        Schema::dropIfExists('exam_questions');
    }
};
