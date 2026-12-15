<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Versioned model prices used for cost ESTIMATES (section 9). Prices are
 * entered explicitly by an operator (`php artisan ai:price-version`), never
 * assumed in code; estimates are not provider invoices. A new version
 * closes the previous one for the same model, tier and currency.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ai_price_versions', function (Blueprint $table) {
            $table->engine = 'InnoDB';
            $table->charset = 'utf8mb4';
            $table->collation = 'utf8mb4_0900_ai_ci';

            $table->id();
            $table->foreignId('model_id')->constrained('ai_models')->restrictOnDelete();
            $table->string('service_tier', 30)->default('standard');
            $table->char('currency', 3)->charset('ascii')->collation('ascii_bin');
            $table->decimal('input_per_million', 14, 6);
            $table->decimal('output_per_million', 14, 6);
            $table->decimal('thinking_per_million', 14, 6)->nullable();
            $table->dateTime('effective_from', 6);
            $table->dateTime('effective_to', 6)->nullable();
            $table->string('source_url', 500);
            $table->dateTime('created_at', 6);
            $table->dateTime('updated_at', 6);

            $table->unique(['model_id', 'service_tier', 'currency', 'effective_from'], 'uq_ai_price_versions_period');
        });

        DB::statement('ALTER TABLE ai_price_versions ADD CONSTRAINT chk_ai_price_versions_rates CHECK (input_per_million >= 0 AND output_per_million >= 0 AND (thinking_per_million IS NULL OR thinking_per_million >= 0))');
        DB::statement('ALTER TABLE ai_price_versions ADD CONSTRAINT chk_ai_price_versions_period CHECK (effective_to IS NULL OR effective_to > effective_from)');
    }

    public function down(): void
    {
        Schema::dropIfExists('ai_price_versions');
    }
};
