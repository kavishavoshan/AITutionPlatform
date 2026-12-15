<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * AIT-025: the approved marking scheme selected for an examination version.
 * Future marking jobs reference this exact version.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('exam_rubric_selections', function (Blueprint $table) {
            $table->engine = 'InnoDB';
            $table->charset = 'utf8mb4';
            $table->collation = 'utf8mb4_0900_ai_ci';

            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->restrictOnDelete();
            $table->unsignedBigInteger('exam_version_id');
            $table->unsignedBigInteger('marking_scheme_version_id');

            $table->dateTime('created_at', 6);
            $table->dateTime('updated_at', 6);

            $table->foreign(['tenant_id', 'exam_version_id', 'marking_scheme_version_id'], 'fk_rubric_selection_scheme')
                ->references(['tenant_id', 'exam_version_id', 'id'])->on('marking_scheme_versions')->restrictOnDelete();

            $table->unique(['tenant_id', 'id'], 'uq_rubric_selections_tenant_id');
            $table->unique(['tenant_id', 'exam_version_id'], 'uq_rubric_selections_version');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('exam_rubric_selections');
    }
};
