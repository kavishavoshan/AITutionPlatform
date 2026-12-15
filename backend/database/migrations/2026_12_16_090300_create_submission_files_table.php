<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * AIT-027: ordered answer files of a submission. Files are uploaded into
 * the submission (never attached by identifier), so another student's or
 * tenant's file cannot be referenced; the composite FK keeps the stored file
 * in the same tenant. A stored file belongs to at most one submission.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('submission_files', function (Blueprint $table) {
            $table->engine = 'InnoDB';
            $table->charset = 'utf8mb4';
            $table->collation = 'utf8mb4_0900_ai_ci';

            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->restrictOnDelete();
            $table->unsignedBigInteger('submission_id');
            $table->unsignedBigInteger('file_id');
            $table->unsignedSmallInteger('display_order');
            $table->dateTime('created_at', 6);
            $table->dateTime('updated_at', 6);

            $table->foreign(['tenant_id', 'submission_id'], 'fk_submission_files_submission')
                ->references(['tenant_id', 'id'])->on('submissions')->restrictOnDelete();
            $table->foreign(['tenant_id', 'file_id'], 'fk_submission_files_file')
                ->references(['tenant_id', 'id'])->on('stored_files')->restrictOnDelete();

            $table->unique(['tenant_id', 'id'], 'uq_submission_files_tenant_id');
            $table->unique(['tenant_id', 'submission_id', 'id'], 'uq_submission_files_submission_id');
            $table->unique(['tenant_id', 'submission_id', 'display_order'], 'uq_submission_files_order');
            $table->unique(['tenant_id', 'file_id'], 'uq_submission_files_file');
        });

        DB::statement('ALTER TABLE submission_files ADD CONSTRAINT chk_submission_files_order CHECK (display_order >= 1)');
    }

    public function down(): void
    {
        Schema::dropIfExists('submission_files');
    }
};
