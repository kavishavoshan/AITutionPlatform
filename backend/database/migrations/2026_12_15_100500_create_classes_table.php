<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * AIT-022: classes (database architecture section 5).
 *
 * One tutor per class, as designed. tutor_membership_id is nullable so a
 * class can exist before a tutor is assigned and a tutor can be unassigned
 * without deleting the class. The composite foreign keys keep subject and
 * tutor inside the class's tenant; the tutor role is checked by the service
 * because MySQL cannot express it.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('classes', function (Blueprint $table) {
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

            $table->unsignedBigInteger('subject_id');
            $table->unsignedBigInteger('tutor_membership_id')->nullable();

            $table->string('code', 30);
            $table->string('name', 150);
            $table->unsignedSmallInteger('academic_year');
            $table->string('grade_level', 50)->nullable();
            $table->text('description')->nullable();
            $table->string('status', 20);

            $table->dateTime('created_at', 6);
            $table->dateTime('updated_at', 6);

            $table->foreign(['tenant_id', 'subject_id'], 'fk_classes_subject')
                ->references(['tenant_id', 'id'])
                ->on('subjects')
                ->restrictOnDelete();

            $table->foreign(['tenant_id', 'tutor_membership_id'], 'fk_classes_tutor')
                ->references(['tenant_id', 'id'])
                ->on('tenant_memberships')
                ->restrictOnDelete();

            $table->unique(['tenant_id', 'id'], 'uq_classes_tenant_id');
            $table->unique(['tenant_id', 'code'], 'uq_classes_code');
            $table->index(['tenant_id', 'subject_id', 'status'], 'idx_classes_subject_status');
            $table->index(['tenant_id', 'tutor_membership_id'], 'idx_classes_tutor');
            $table->index(['tenant_id', 'academic_year'], 'idx_classes_year');
        });

        DB::statement("
            ALTER TABLE classes
            ADD CONSTRAINT chk_classes_status
            CHECK (status IN ('active', 'inactive'))
        ");

        DB::statement('
            ALTER TABLE classes
            ADD CONSTRAINT chk_classes_academic_year
            CHECK (academic_year BETWEEN 2000 AND 2100)
        ');
    }

    public function down(): void
    {
        Schema::dropIfExists('classes');
    }
};
