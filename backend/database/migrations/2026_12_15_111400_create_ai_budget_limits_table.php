<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Monthly AI budget ledger per tenant and unit (section 11). The row is
 * locked (SELECT ... FOR UPDATE) for every reservation and settlement, so
 * concurrent requests cannot exceed the limit. unit is an ISO currency code
 * or TOKENS. uncertain_amount holds reservations whose billing outcome is
 * unknown (timeouts, crashes); it is never released automatically.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ai_budget_limits', function (Blueprint $table) {
            $table->engine = 'InnoDB';
            $table->charset = 'utf8mb4';
            $table->collation = 'utf8mb4_0900_ai_ci';

            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->restrictOnDelete();
            $table->date('period_start');
            $table->date('period_end');
            $table->string('unit', 6)->charset('ascii')->collation('ascii_bin');
            $table->decimal('limit_amount', 18, 6);
            $table->decimal('reserved_amount', 18, 6)->default(0);
            $table->decimal('consumed_amount', 18, 6)->default(0);
            $table->decimal('uncertain_amount', 18, 6)->default(0);
            $table->string('status', 20);
            $table->dateTime('created_at', 6);
            $table->dateTime('updated_at', 6);

            $table->unique(['tenant_id', 'id'], 'uq_ai_budget_limits_tenant_id');
            $table->unique(['tenant_id', 'period_start', 'unit'], 'uq_ai_budget_limits_period');
            $table->index(['tenant_id', 'status'], 'idx_ai_budget_limits_status');
        });

        DB::statement('ALTER TABLE ai_budget_limits ADD CONSTRAINT chk_ai_budget_limits_amounts CHECK (limit_amount >= 0 AND reserved_amount >= 0 AND consumed_amount >= 0 AND uncertain_amount >= 0)');
        DB::statement("ALTER TABLE ai_budget_limits ADD CONSTRAINT chk_ai_budget_limits_status CHECK (status IN ('active', 'closed'))");
    }

    public function down(): void
    {
        Schema::dropIfExists('ai_budget_limits');
    }
};
