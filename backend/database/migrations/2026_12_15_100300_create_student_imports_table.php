<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * AIT-021: record of completed bulk student imports.
 *
 * The idempotency key makes a repeated submission of the same import return
 * the first result instead of creating students twice. No file contents,
 * personal data or credentials are stored; only a SHA-256 of the file and
 * the created students' row numbers and public identifiers, so a retry after
 * a lost response can return the original result.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('student_imports', function (Blueprint $table) {
            $table->engine = 'InnoDB';
            $table->charset = 'utf8mb4';
            $table->collation = 'utf8mb4_0900_ai_ci';

            $table->id();

            $table->ulid('public_id')
                ->charset('ascii')
                ->collation('ascii_bin')
                ->unique();

            $table->foreignId('tenant_id')
                ->constrained('tenants')
                ->restrictOnDelete();

            $table->unsignedBigInteger('membership_id');

            $table->string('idempotency_key', 64)
                ->charset('ascii')
                ->collation('ascii_bin');

            $table->char('file_sha256', 64)
                ->charset('ascii')
                ->collation('ascii_bin');

            $table->unsignedInteger('total_rows');
            $table->unsignedInteger('created_count');
            $table->string('status', 20);
            $table->json('created_students');

            $table->dateTime('completed_at', 6);
            $table->dateTime('created_at', 6);
            $table->dateTime('updated_at', 6);

            $table->foreign(['tenant_id', 'membership_id'], 'fk_student_imports_membership')
                ->references(['tenant_id', 'id'])
                ->on('tenant_memberships')
                ->restrictOnDelete();

            $table->unique(['tenant_id', 'id'], 'uq_student_imports_tenant_id');
            $table->unique(['tenant_id', 'idempotency_key'], 'uq_student_imports_key');
        });

        DB::statement("
            ALTER TABLE student_imports
            ADD CONSTRAINT chk_student_imports_status
            CHECK (status IN ('completed'))
        ");
    }

    public function down(): void
    {
        Schema::dropIfExists('student_imports');
    }
};
