<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Per-tenant AI configuration (section 9). Phase 1 billing mode is
 * "tenant_key". The primary model references the global catalog; the
 * active credential must belong to the same tenant (composite FK). The
 * monthly budget is a monetary amount in a currency with configured prices,
 * or a token allowance (budget_unit TOKENS) when no price is configured.
 * Verifier/advanced models are added with AI marking (AIT-028/029).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('tenant_ai_settings', function (Blueprint $table) {
            $table->engine = 'InnoDB';
            $table->charset = 'utf8mb4';
            $table->collation = 'utf8mb4_0900_ai_ci';

            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->restrictOnDelete();
            $table->string('provider', 30)->charset('ascii')->collation('ascii_bin');
            $table->string('billing_mode', 30);
            $table->boolean('enabled')->default(false);
            $table->foreignId('primary_model_id')->nullable()->constrained('ai_models')->restrictOnDelete();
            $table->unsignedBigInteger('active_credential_id')->nullable();
            $table->string('budget_unit', 6)->charset('ascii')->collation('ascii_bin')->nullable();
            $table->decimal('monthly_budget_limit', 18, 6)->nullable();
            $table->unsignedInteger('lock_version')->default(1);
            $table->dateTime('created_at', 6);
            $table->dateTime('updated_at', 6);

            $table->foreign(['tenant_id', 'active_credential_id'], 'fk_tenant_ai_settings_credential')
                ->references(['tenant_id', 'id'])->on('tenant_ai_credentials')->restrictOnDelete();

            $table->unique(['tenant_id', 'provider'], 'uq_tenant_ai_settings_provider');
        });

        DB::statement("ALTER TABLE tenant_ai_settings ADD CONSTRAINT chk_tenant_ai_settings_billing CHECK (billing_mode IN ('tenant_key'))");
        DB::statement('ALTER TABLE tenant_ai_settings ADD CONSTRAINT chk_tenant_ai_settings_budget CHECK (monthly_budget_limit IS NULL OR (monthly_budget_limit >= 0 AND budget_unit IS NOT NULL))');
    }

    public function down(): void
    {
        Schema::dropIfExists('tenant_ai_settings');
    }
};
