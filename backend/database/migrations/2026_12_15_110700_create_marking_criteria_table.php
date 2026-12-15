<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * AIT-025: partial-marking criteria of a model answer.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('marking_criteria', function (Blueprint $table) {
            $table->engine = 'InnoDB';
            $table->charset = 'utf8mb4';
            $table->collation = 'utf8mb4_0900_ai_ci';

            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->restrictOnDelete();
            $table->unsignedBigInteger('model_answer_id');
            $table->string('criterion_code', 50);
            $table->unsignedInteger('display_order');
            $table->text('description');
            $table->decimal('maximum_marks', 9, 3);
            $table->json('required_concepts');

            $table->dateTime('created_at', 6);
            $table->dateTime('updated_at', 6);

            $table->foreign(['tenant_id', 'model_answer_id'], 'fk_marking_criteria_answer')
                ->references(['tenant_id', 'id'])->on('model_answers')->restrictOnDelete();

            $table->unique(['tenant_id', 'id'], 'uq_marking_criteria_tenant_id');
            $table->unique(['tenant_id', 'model_answer_id', 'criterion_code'], 'uq_marking_criteria_code');
        });

        DB::statement('ALTER TABLE marking_criteria ADD CONSTRAINT chk_marking_criteria_marks CHECK (maximum_marks >= 0)');
    }

    public function down(): void
    {
        Schema::dropIfExists('marking_criteria');
    }
};
