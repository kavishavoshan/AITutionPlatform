<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * AIT-024: private stored files (database architecture section 6).
 *
 * File bytes live on a private disk under a generated object key; the
 * original filename is display metadata only and is never used as a path.
 * Rows are immutable once ready: replacing a file creates a new row.
 *
 * Lifecycle: pending (stored privately, awaiting isolated inspection and
 * scanning) -> ready, or -> rejected (bytes deleted, reason kept); any ->
 * deleted. Only ready files can be downloaded or used by academic
 * workflows. inspection_token/inspection_lease_until let exactly one worker
 * inspect a file at a time; detached_at starts the orphan grace period.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('stored_files', function (Blueprint $table) {
            $table->engine = 'InnoDB';
            $table->charset = 'utf8mb4';
            $table->collation = 'utf8mb4_0900_ai_ci';

            $table->id();
            $table->ulid('public_id')->charset('ascii')->collation('ascii_bin')->unique();
            $table->foreignId('tenant_id')->constrained('tenants')->restrictOnDelete();
            $table->unsignedBigInteger('uploader_membership_id')->nullable();

            $table->string('disk', 40)->charset('ascii')->collation('ascii_bin');
            $table->string('object_key', 500)->charset('ascii')->collation('ascii_bin');
            $table->string('original_name', 255);
            $table->string('mime', 100)->charset('ascii')->collation('ascii_bin');
            $table->unsignedBigInteger('size_bytes');
            $table->char('sha256', 64)->charset('ascii')->collation('ascii_bin');
            $table->unsignedInteger('page_count')->nullable();
            $table->unsignedInteger('image_width')->nullable();
            $table->unsignedInteger('image_height')->nullable();
            $table->string('purpose', 30);
            $table->string('status', 20);
            $table->string('validation_status', 20);
            $table->string('scan_status', 20);
            $table->string('scanner', 40)->nullable();
            $table->string('rejection_code', 80)->nullable();
            $table->unsignedTinyInteger('inspection_attempts')->default(0);
            $table->char('inspection_token', 36)->charset('ascii')->collation('ascii_bin')->nullable();
            $table->dateTime('inspection_lease_until', 6)->nullable();
            $table->dateTime('inspected_at', 6)->nullable();
            $table->dateTime('detached_at', 6)->nullable();
            $table->dateTime('deleted_at', 6)->nullable();

            $table->dateTime('created_at', 6);
            $table->dateTime('updated_at', 6);

            $table->foreign(['tenant_id', 'uploader_membership_id'], 'fk_stored_files_uploader')
                ->references(['tenant_id', 'id'])->on('tenant_memberships')->restrictOnDelete();

            $table->unique(['tenant_id', 'id'], 'uq_stored_files_tenant_id');
            $table->unique(['disk', 'object_key'], 'uq_stored_files_object');
            $table->index(['tenant_id', 'sha256'], 'idx_stored_files_sha');
            $table->index(['status', 'created_at'], 'idx_stored_files_status');
            $table->index(['tenant_id', 'status'], 'idx_stored_files_tenant_status');
        });

        DB::statement("ALTER TABLE stored_files ADD CONSTRAINT chk_stored_files_status CHECK (status IN ('pending', 'ready', 'rejected', 'deleted'))");
        DB::statement("ALTER TABLE stored_files ADD CONSTRAINT chk_stored_files_validation CHECK (validation_status IN ('pending', 'passed', 'rejected', 'failed'))");
        DB::statement("ALTER TABLE stored_files ADD CONSTRAINT chk_stored_files_scan CHECK (scan_status IN ('pending', 'clean', 'infected', 'failed', 'not_scanned'))");
        // A ready file has passed inspection and either a clean scan or an explicit development bypass.
        DB::statement("ALTER TABLE stored_files ADD CONSTRAINT chk_stored_files_ready CHECK (status <> 'ready' OR (validation_status = 'passed' AND scan_status IN ('clean', 'not_scanned')))");
        DB::statement("ALTER TABLE stored_files ADD CONSTRAINT chk_stored_files_purpose CHECK (purpose IN ('question_paper', 'model_answer', 'reference'))");
        DB::statement('ALTER TABLE stored_files ADD CONSTRAINT chk_stored_files_size CHECK (size_bytes > 0)');
    }

    public function down(): void
    {
        Schema::dropIfExists('stored_files');
    }
};
