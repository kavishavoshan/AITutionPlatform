<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * AIT-025: AI-assisted marking scheme extraction requests.
 *
 * Deviation from section 10: ai_jobs/ai_attempts are submission based, so
 * rubric extraction has its own minimal table. It records the provider,
 * model, prompt version, attempts, token usage, duration and failure code,
 * and the validated suggestions. in_flight_key allows at most one pending or
 * running extraction per examination version, even under concurrent requests.
 *
 * Execution: a worker claims a pending row by setting claim_token and
 * lease_until in one guarded UPDATE; all later writes require that token, so
 * duplicate deliveries and expired workers cannot write results. Running
 * rows past their lease are failed as STALE and never re-run automatically.
 * credential_source records whose key paid for the call (tenant, an
 * explicitly allowed local research key, or none for the test provider).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('rubric_extractions', function (Blueprint $table) {
            $table->engine = 'InnoDB';
            $table->charset = 'utf8mb4';
            $table->collation = 'utf8mb4_0900_ai_ci';

            $table->id();
            $table->ulid('public_id')->charset('ascii')->collation('ascii_bin')->unique();
            $table->foreignId('tenant_id')->constrained('tenants')->restrictOnDelete();
            $table->unsignedBigInteger('exam_version_id');
            $table->unsignedBigInteger('requested_by_membership_id');
            $table->unsignedBigInteger('marking_scheme_version_id')->nullable();

            $table->string('status', 20);
            $table->char('input_hash', 64)->charset('ascii')->collation('ascii_bin');
            $table->string('provider', 30);
            $table->string('model', 120);
            $table->string('model_version', 150)->nullable();
            $table->string('prompt_version', 40);
            $table->char('prompt_hash', 64)->charset('ascii')->collation('ascii_bin')->nullable();
            $table->string('credential_source', 20)->nullable();
            $table->char('claim_token', 36)->charset('ascii')->collation('ascii_bin')->nullable();
            $table->dateTime('lease_until', 6)->nullable();
            $table->unsignedSmallInteger('attempt_count')->default(0);
            $table->unsignedSmallInteger('max_attempts');
            $table->unsignedBigInteger('input_tokens')->nullable();
            $table->unsignedBigInteger('output_tokens')->nullable();
            $table->unsignedBigInteger('total_tokens')->nullable();
            $table->unsignedInteger('duration_ms')->nullable();
            $table->string('failure_code', 80)->nullable();
            $table->json('result')->nullable();
            $table->dateTime('started_at', 6)->nullable();
            $table->dateTime('finished_at', 6)->nullable();

            $table->unsignedBigInteger('in_flight_key')->nullable()
                ->storedAs("CASE WHEN status IN ('pending', 'running') THEN exam_version_id ELSE NULL END");

            $table->dateTime('created_at', 6);
            $table->dateTime('updated_at', 6);

            $table->foreign(['tenant_id', 'exam_version_id'], 'fk_rubric_extractions_version')
                ->references(['tenant_id', 'id'])->on('exam_versions')->restrictOnDelete();
            $table->foreign(['tenant_id', 'requested_by_membership_id'], 'fk_rubric_extractions_requester')
                ->references(['tenant_id', 'id'])->on('tenant_memberships')->restrictOnDelete();
            $table->foreign(['tenant_id', 'exam_version_id', 'marking_scheme_version_id'], 'fk_rubric_extractions_scheme')
                ->references(['tenant_id', 'exam_version_id', 'id'])->on('marking_scheme_versions')->restrictOnDelete();

            $table->unique(['tenant_id', 'id'], 'uq_rubric_extractions_tenant_id');
            $table->unique(['tenant_id', 'in_flight_key'], 'uq_rubric_extractions_in_flight');
            $table->index(['tenant_id', 'exam_version_id', 'created_at'], 'idx_rubric_extractions_version');
            $table->index(['tenant_id', 'created_at'], 'idx_rubric_extractions_tenant_time');
        });

        DB::statement("ALTER TABLE rubric_extractions ADD CONSTRAINT chk_rubric_extractions_status CHECK (status IN ('pending', 'running', 'succeeded', 'failed'))");
    }

    public function down(): void
    {
        Schema::dropIfExists('rubric_extractions');
    }
};
