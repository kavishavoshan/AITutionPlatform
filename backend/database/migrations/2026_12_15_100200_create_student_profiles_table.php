<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * AIT-021: minimal student profile (database architecture section 5).
 *
 * Only display_name is required. Contact and guardian details are optional
 * because students may be minors; collect them only where justified.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('student_profiles', function (Blueprint $table) {
            $table->engine = 'InnoDB';
            $table->charset = 'utf8mb4';
            $table->collation = 'utf8mb4_0900_ai_ci';

            $table->id();

            $table->foreignId('tenant_id')
                ->constrained('tenants')
                ->restrictOnDelete();

            $table->unsignedBigInteger('student_id');

            $table->string('display_name', 150);
            $table->string('contact_phone', 30)->nullable();
            $table->string('guardian_contact', 100)->nullable();

            $table->dateTime('created_at', 6);
            $table->dateTime('updated_at', 6);

            $table->foreign(['tenant_id', 'student_id'], 'fk_student_profiles_student')
                ->references(['tenant_id', 'id'])
                ->on('students')
                ->restrictOnDelete();

            $table->unique(['tenant_id', 'id'], 'uq_student_profiles_tenant_id');
            $table->unique(['tenant_id', 'student_id'], 'uq_student_profiles_student');
            $table->index(['tenant_id', 'display_name'], 'idx_student_profiles_name');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('student_profiles');
    }
};
