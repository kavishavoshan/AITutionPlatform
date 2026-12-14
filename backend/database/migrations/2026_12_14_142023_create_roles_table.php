<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('roles', function (Blueprint $table) {
            $table->engine = 'InnoDB';
            $table->charset = 'utf8mb4';
            $table->collation = 'utf8mb4_0900_ai_ci';

            $table->id();
            $table->string('code', 50)
                ->collation('utf8mb4_0900_bin')
                ->unique();

            $table->string('scope', 20)
                ->collation('utf8mb4_0900_bin');

            $table->string('label', 100);
            $table->dateTime('created_at', 6);
            $table->dateTime('updated_at', 6);

            $table->index('scope');
        });

        DB::statement("
            ALTER TABLE roles
            ADD CONSTRAINT chk_roles_scope
            CHECK (BINARY scope IN ('tenant', 'platform'))
        ");
    }

    public function down(): void
    {
        Schema::dropIfExists('roles');
    }
};
