<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Tenant-owned AI provider credentials (section 9; phase 1: the tuition
 * client's own Gemini key and billing account).
 *
 * encrypted_secret holds Laravel encrypted ciphertext (AES-256 with MAC,
 * APP_KEY; rotation through APP_PREVIOUS_KEYS). The plaintext is never
 * stored, returned, logged, audited or queued. secret_hint keeps the last
 * four characters for display. At most one active credential per tenant and
 * provider (generated active_key). Replaced and removed credentials are kept
 * as revoked rows without usable plaintext exposure.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('tenant_ai_credentials', function (Blueprint $table) {
            $table->engine = 'InnoDB';
            $table->charset = 'utf8mb4';
            $table->collation = 'utf8mb4_0900_ai_ci';

            $table->id();
            $table->ulid('public_id')->charset('ascii')->collation('ascii_bin')->unique();
            $table->foreignId('tenant_id')->constrained('tenants')->restrictOnDelete();
            $table->string('provider', 30)->charset('ascii')->collation('ascii_bin');
            $table->text('encrypted_secret');
            $table->string('key_version', 50);
            $table->char('secret_hint', 4)->charset('ascii')->collation('ascii_bin');
            $table->string('status', 20);
            $table->unsignedBigInteger('created_by_membership_id');
            $table->unsignedBigInteger('revoked_by_membership_id')->nullable();
            $table->dateTime('revoked_at', 6)->nullable();
            $table->string('active_key', 30)->charset('ascii')->collation('ascii_bin')->nullable()
                ->storedAs("CASE WHEN status = 'active' THEN provider ELSE NULL END");
            $table->dateTime('created_at', 6);
            $table->dateTime('updated_at', 6);

            $table->foreign(['tenant_id', 'created_by_membership_id'], 'fk_tenant_ai_credentials_creator')
                ->references(['tenant_id', 'id'])->on('tenant_memberships')->restrictOnDelete();
            $table->foreign(['tenant_id', 'revoked_by_membership_id'], 'fk_tenant_ai_credentials_revoker')
                ->references(['tenant_id', 'id'])->on('tenant_memberships')->restrictOnDelete();

            $table->unique(['tenant_id', 'id'], 'uq_tenant_ai_credentials_tenant_id');
            $table->unique(['tenant_id', 'active_key'], 'uq_tenant_ai_credentials_active');
            $table->index(['tenant_id', 'provider', 'status'], 'idx_tenant_ai_credentials_status');
        });

        DB::statement("ALTER TABLE tenant_ai_credentials ADD CONSTRAINT chk_tenant_ai_credentials_status CHECK (status IN ('active', 'revoked'))");
    }

    public function down(): void
    {
        Schema::dropIfExists('tenant_ai_credentials');
    }
};
