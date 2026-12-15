<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * AIT-021: tenant-specific student identity (database architecture section 5).
 *
 * The global account (users) holds credentials; the membership holds tenant
 * access; this table holds the tenant's student identity. No credentials or
 * personal contact details are stored here.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('students', function (Blueprint $table) {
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

            // Case-insensitive collation: "stu-1" and "STU-1" collide.
            $table->string('student_code', 50);
            $table->string('status', 20);
            $table->string('academic_level', 50)->nullable();
            $table->date('admitted_on')->nullable();

            $table->dateTime('credentials_issued_at', 6)->nullable();
            $table->dateTime('deactivated_at', 6)->nullable();

            // True only when this tenant's deactivation disabled the global
            // account, so activation never re-enables an account disabled
            // for another reason.
            $table->boolean('account_disabled_by_tenant')->default(false);

            $table->dateTime('created_at', 6);
            $table->dateTime('updated_at', 6);

            $table->foreign(['tenant_id', 'membership_id'], 'fk_students_membership')
                ->references(['tenant_id', 'id'])
                ->on('tenant_memberships')
                ->restrictOnDelete();

            $table->unique(['tenant_id', 'id'], 'uq_students_tenant_id');
            $table->unique(['tenant_id', 'membership_id'], 'uq_students_membership');
            $table->unique(['tenant_id', 'student_code'], 'uq_students_code');
            $table->index(['tenant_id', 'status'], 'idx_students_status');
        });

        DB::statement("
            ALTER TABLE students
            ADD CONSTRAINT chk_students_status
            CHECK (status IN ('active', 'inactive'))
        ");
    }

    public function down(): void
    {
        Schema::dropIfExists('students');
    }
};
