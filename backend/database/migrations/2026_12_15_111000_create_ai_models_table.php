<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Global catalog of approved AI models (database architecture section 9).
 *
 * Tenants choose only from enabled rows whose model code is also on the
 * configured allow-list (config ai.gemini.allowed_models); user input never
 * supplies a free-form model identifier. Seeded by AiCatalogSeeder.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ai_models', function (Blueprint $table) {
            $table->engine = 'InnoDB';
            $table->charset = 'utf8mb4';
            $table->collation = 'utf8mb4_0900_ai_ci';

            $table->id();
            $table->string('provider', 30)->charset('ascii')->collation('ascii_bin');
            $table->string('model_code', 120)->charset('ascii')->collation('ascii_bin');
            $table->string('display_name', 120);
            $table->boolean('enabled')->default(false);
            $table->json('capabilities')->nullable();
            $table->dateTime('created_at', 6);
            $table->dateTime('updated_at', 6);

            $table->unique(['provider', 'model_code'], 'uq_ai_models_code');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ai_models');
    }
};
