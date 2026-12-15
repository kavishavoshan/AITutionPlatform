<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Append-only AI usage records, one per provider attempt (section 11).
 *
 * Token counts are NULL when the provider did not report them (unknown),
 * which is distinct from zero. estimated_cost is an estimate from the
 * applicable price version, not an invoice amount; accounting_status says
 * how it was derived: estimated, unpriced (no price configured), uncertain
 * (billing outcome unknown) or not_billable (request rejected before
 * processing, or the test provider). No prompt, document or response
 * content and no credential is stored.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ai_usage_logs', function (Blueprint $table) {
            $table->engine = 'InnoDB';
            $table->charset = 'utf8mb4';
            $table->collation = 'utf8mb4_0900_ai_ci';

            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->restrictOnDelete();
            $table->string('purpose', 40);
            $table->char('subject_public_id', 26)->charset('ascii')->collation('ascii_bin');
            $table->string('attempt_key', 100)->charset('ascii')->collation('ascii_bin');
            $table->unsignedSmallInteger('attempt_no');
            $table->string('provider', 30);
            $table->string('model_code', 120);
            $table->string('model_version', 150)->nullable();
            $table->string('prompt_version', 40);
            $table->string('credential_source', 20);
            $table->unsignedBigInteger('credential_id')->nullable();
            $table->unsignedBigInteger('price_version_id')->nullable();
            $table->unsignedBigInteger('input_tokens')->nullable();
            $table->unsignedBigInteger('output_tokens')->nullable();
            $table->unsignedBigInteger('thinking_tokens')->nullable();
            $table->unsignedBigInteger('total_tokens')->nullable();
            $table->unsignedInteger('duration_ms')->nullable();
            $table->string('outcome', 20);
            $table->string('error_code', 80)->nullable();
            $table->decimal('estimated_cost', 18, 6)->nullable();
            $table->string('cost_unit', 6)->charset('ascii')->collation('ascii_bin')->nullable();
            $table->string('accounting_status', 20);
            $table->dateTime('recorded_at', 6);
            $table->dateTime('created_at', 6);

            $table->foreign(['tenant_id', 'credential_id'], 'fk_ai_usage_logs_credential')
                ->references(['tenant_id', 'id'])->on('tenant_ai_credentials')->restrictOnDelete();
            $table->foreign('price_version_id', 'fk_ai_usage_logs_price')
                ->references('id')->on('ai_price_versions')->restrictOnDelete();

            $table->unique(['tenant_id', 'attempt_key'], 'uq_ai_usage_logs_attempt');
            $table->index(['tenant_id', 'recorded_at'], 'idx_ai_usage_logs_tenant_time');
        });

        DB::statement("ALTER TABLE ai_usage_logs ADD CONSTRAINT chk_ai_usage_logs_outcome CHECK (outcome IN ('succeeded', 'failed', 'unknown'))");
        DB::statement("ALTER TABLE ai_usage_logs ADD CONSTRAINT chk_ai_usage_logs_accounting CHECK (accounting_status IN ('estimated', 'unpriced', 'uncertain', 'not_billable'))");
        DB::statement("ALTER TABLE ai_usage_logs ADD CONSTRAINT chk_ai_usage_logs_credential CHECK (credential_source IN ('tenant', 'platform_research', 'none'))");
    }

    public function down(): void
    {
        Schema::dropIfExists('ai_usage_logs');
    }
};
