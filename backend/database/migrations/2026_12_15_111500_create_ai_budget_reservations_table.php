<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * One reservation per paid provider attempt (section 11). attempt_key
 * identifies the attempt (for example "rubric_extraction:<ulid>:2") until
 * the submission-based ai_attempts table exists (AIT-028); it is unique per
 * tenant, so a duplicate delivery cannot reserve twice.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ai_budget_reservations', function (Blueprint $table) {
            $table->engine = 'InnoDB';
            $table->charset = 'utf8mb4';
            $table->collation = 'utf8mb4_0900_ai_ci';

            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->restrictOnDelete();
            $table->unsignedBigInteger('budget_id');
            $table->string('attempt_key', 100)->charset('ascii')->collation('ascii_bin');
            $table->decimal('reserved_amount', 18, 6);
            $table->decimal('settled_amount', 18, 6)->nullable();
            $table->string('status', 20);
            $table->dateTime('expires_at', 6);
            $table->dateTime('settled_at', 6)->nullable();
            $table->dateTime('created_at', 6);
            $table->dateTime('updated_at', 6);

            $table->foreign(['tenant_id', 'budget_id'], 'fk_ai_budget_reservations_budget')
                ->references(['tenant_id', 'id'])->on('ai_budget_limits')->restrictOnDelete();

            $table->unique(['tenant_id', 'attempt_key'], 'uq_ai_budget_reservations_attempt');
            $table->index(['status', 'expires_at'], 'idx_ai_budget_reservations_expiry');
        });

        DB::statement('ALTER TABLE ai_budget_reservations ADD CONSTRAINT chk_ai_budget_reservations_amount CHECK (reserved_amount >= 0 AND (settled_amount IS NULL OR settled_amount >= 0))');
        DB::statement("ALTER TABLE ai_budget_reservations ADD CONSTRAINT chk_ai_budget_reservations_status CHECK (status IN ('reserved', 'settled', 'released', 'uncertain'))");
    }

    public function down(): void
    {
        Schema::dropIfExists('ai_budget_reservations');
    }
};
