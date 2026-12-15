<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * AIT-022: canonical class enrollment (database architecture section 5).
 *
 * Deviation: each row is one enrollment period instead of one row per
 * class/student pair, so ending and re-enrolling preserves history.
 * active_marker is 1 for an active period and NULL otherwise; the unique
 * index over it allows any number of ended periods but at most one active
 * enrollment per class and student, even under concurrent requests.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('class_students', function (Blueprint $table) {
            $table->engine = 'InnoDB';
            $table->charset = 'utf8mb4';
            $table->collation = 'utf8mb4_0900_ai_ci';

            $table->id();

            $table->foreignId('tenant_id')
                ->constrained('tenants')
                ->restrictOnDelete();

            $table->unsignedBigInteger('class_id');
            $table->unsignedBigInteger('student_id');

            $table->string('status', 20);
            $table->dateTime('enrolled_at', 6);
            $table->dateTime('ended_at', 6)->nullable();

            $table->unsignedTinyInteger('active_marker')
                ->nullable()
                ->storedAs("CASE WHEN status = 'active' THEN 1 ELSE NULL END");

            $table->dateTime('created_at', 6);
            $table->dateTime('updated_at', 6);

            $table->foreign(['tenant_id', 'class_id'], 'fk_class_students_class')
                ->references(['tenant_id', 'id'])
                ->on('classes')
                ->restrictOnDelete();

            $table->foreign(['tenant_id', 'student_id'], 'fk_class_students_student')
                ->references(['tenant_id', 'id'])
                ->on('students')
                ->restrictOnDelete();

            $table->unique(['tenant_id', 'id'], 'uq_class_students_tenant_id');
            $table->unique(
                ['tenant_id', 'class_id', 'student_id', 'active_marker'],
                'uq_class_students_active'
            );
            $table->index(['tenant_id', 'student_id', 'status'], 'idx_class_students_student');
            $table->index(['tenant_id', 'class_id', 'status'], 'idx_class_students_class');
        });

        DB::statement("
            ALTER TABLE class_students
            ADD CONSTRAINT chk_class_students_status
            CHECK (
                (status = 'active' AND ended_at IS NULL)
                OR (status = 'ended' AND ended_at IS NOT NULL)
            )
        ");
    }

    public function down(): void
    {
        Schema::dropIfExists('class_students');
    }
};
