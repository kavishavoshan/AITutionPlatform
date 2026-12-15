<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * AIT-027: the frozen page manifest written at finalization: page_number is
 * the position across the ordered files, source_page_number the page within
 * its file (1 for images). Page counts come from the isolated inspector, not
 * from any AI service. The composite FK keeps each page's file inside the
 * same submission. rendered_file_id/page_hash are reserved for page images
 * produced by AI marking (AIT-028).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('submission_pages', function (Blueprint $table) {
            $table->engine = 'InnoDB';
            $table->charset = 'utf8mb4';
            $table->collation = 'utf8mb4_0900_ai_ci';

            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->restrictOnDelete();
            $table->unsignedBigInteger('submission_id');
            $table->unsignedBigInteger('submission_file_id');
            $table->unsignedSmallInteger('page_number');
            $table->unsignedSmallInteger('source_page_number');
            $table->unsignedBigInteger('rendered_file_id')->nullable();
            $table->char('page_hash', 64)->charset('ascii')->collation('ascii_bin')->nullable();
            $table->dateTime('created_at', 6);
            $table->dateTime('updated_at', 6);

            $table->foreign(['tenant_id', 'submission_id', 'submission_file_id'], 'fk_submission_pages_file')
                ->references(['tenant_id', 'submission_id', 'id'])->on('submission_files')->restrictOnDelete();
            $table->foreign(['tenant_id', 'rendered_file_id'], 'fk_submission_pages_rendered')
                ->references(['tenant_id', 'id'])->on('stored_files')->restrictOnDelete();

            $table->unique(['tenant_id', 'id'], 'uq_submission_pages_tenant_id');
            $table->unique(['tenant_id', 'submission_id', 'page_number'], 'uq_submission_pages_number');
            $table->unique(['tenant_id', 'submission_file_id', 'source_page_number'], 'uq_submission_pages_source');
        });

        DB::statement('ALTER TABLE submission_pages ADD CONSTRAINT chk_submission_pages_numbers CHECK (page_number >= 1 AND source_page_number >= 1)');
    }

    public function down(): void
    {
        Schema::dropIfExists('submission_pages');
    }
};
