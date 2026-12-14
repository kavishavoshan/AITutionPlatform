<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('tenant_settings', function (Blueprint $table) {
            $table->engine = 'InnoDB';
            $table->charset = 'utf8mb4';
            $table->collation = 'utf8mb4_0900_ai_ci';

            $table->id();

            $table->foreignId('tenant_id')
                ->unique()
                ->constrained('tenants')
                ->restrictOnDelete();

            $table->string('timezone', 64)
                ->default('Asia/Colombo');

            $table->string('locale', 10)
                ->default('en');

            $table->string('publication_mode', 20)
                ->default('manual');

            $table->boolean('publication_enabled')
                ->default(false);

            $table->json('upload_limits');

            $table->json('retention_policy')->nullable();

            $table->dateTime('created_at', 6);
            $table->dateTime('updated_at', 6);

            $table->unique(
                ['tenant_id', 'id'],
                'uq_tenant_settings_tenant_id'
            );
        });

        DB::statement("
            ALTER TABLE tenant_settings
            ADD CONSTRAINT chk_tenant_publication_mode
            CHECK (publication_mode IN ('manual', 'automatic'))
        ");
    }

    public function down(): void
    {
        Schema::dropIfExists('tenant_settings');
    }
};
