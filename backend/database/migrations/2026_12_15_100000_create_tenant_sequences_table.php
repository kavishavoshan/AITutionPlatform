<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * AIT-021: per-tenant counters for generated identifiers (student codes).
 *
 * Rows are read and incremented under SELECT ... FOR UPDATE, so concurrent
 * registrations and imports cannot receive the same number. Uniqueness of
 * the resulting codes is still enforced by students.uq_students_code.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('tenant_sequences', function (Blueprint $table) {
            $table->engine = 'InnoDB';
            $table->charset = 'utf8mb4';
            $table->collation = 'utf8mb4_0900_ai_ci';

            $table->id();

            $table->foreignId('tenant_id')
                ->constrained('tenants')
                ->restrictOnDelete();

            $table->string('sequence', 50)
                ->charset('ascii')
                ->collation('ascii_bin');

            $table->unsignedInteger('next_value');

            $table->dateTime('created_at', 6);
            $table->dateTime('updated_at', 6);

            $table->unique(['tenant_id', 'sequence'], 'uq_tenant_sequences_name');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('tenant_sequences');
    }
};
