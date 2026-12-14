<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('tenants', function (Blueprint $table) {
            $table->engine = 'InnoDB';
            $table->charset = 'utf8mb4';
            $table->collation = 'utf8mb4_0900_ai_ci';

            $table->id();

            $table->ulid('public_id')
                ->charset('ascii')
                ->collation('ascii_bin')
                ->unique();

            $table->string('name', 150);
            $table->string('slug', 80)->unique();
            $table->string('status', 20);
            $table->string('timezone', 64)
                ->default('Asia/Colombo');

            $table->dateTime('activated_at', 6)->nullable();

            $table->dateTime('created_at', 6);
            $table->dateTime('updated_at', 6);

            $table->index('status');
        });

        DB::statement("
            ALTER TABLE tenants
            ADD CONSTRAINT chk_tenants_status
            CHECK (status IN ('active', 'suspended', 'closed'))
        ");
    }

    public function down(): void
    {
        Schema::dropIfExists('tenants');
    }
};
