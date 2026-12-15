<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * AIT-025: question-level model answers. Composite keys guarantee that the
 * scheme and the question belong to the same examination version.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('model_answers', function (Blueprint $table) {
            $table->engine = 'InnoDB';
            $table->charset = 'utf8mb4';
            $table->collation = 'utf8mb4_0900_ai_ci';

            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->restrictOnDelete();
            $table->unsignedBigInteger('marking_scheme_version_id');
            $table->unsignedBigInteger('exam_version_id');
            $table->unsignedBigInteger('exam_question_id');

            $table->text('canonical_answer');
            $table->json('accepted_alternatives');
            $table->json('allowed_marks');
            $table->json('required_concepts');
            $table->text('semantic_instructions')->nullable();
            $table->text('incorrect_guidance')->nullable();
            $table->text('explanation')->nullable();
            $table->text('tutor_notes')->nullable();
            $table->boolean('ai_suggested')->default(false);
            $table->json('ai_flags')->nullable();

            $table->dateTime('created_at', 6);
            $table->dateTime('updated_at', 6);

            $table->foreign(['tenant_id', 'exam_version_id', 'marking_scheme_version_id'], 'fk_model_answers_scheme')
                ->references(['tenant_id', 'exam_version_id', 'id'])->on('marking_scheme_versions')->restrictOnDelete();
            $table->foreign(['tenant_id', 'exam_version_id', 'exam_question_id'], 'fk_model_answers_question')
                ->references(['tenant_id', 'exam_version_id', 'id'])->on('exam_questions')->restrictOnDelete();

            $table->unique(['tenant_id', 'id'], 'uq_model_answers_tenant_id');
            $table->unique(['tenant_id', 'marking_scheme_version_id', 'exam_question_id'], 'uq_model_answers_question');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('model_answers');
    }
};
