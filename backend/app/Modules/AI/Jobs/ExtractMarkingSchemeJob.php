<?php

namespace App\Modules\AI\Jobs;

use App\Exceptions\ApiException;
use App\Models\Classroom;
use App\Models\Exam;
use App\Models\ExamFile;
use App\Models\ExamQuestion;
use App\Models\ExamVersion;
use App\Models\MarkingSchemeVersion;
use App\Models\ModelAnswer;
use App\Models\RubricExtraction;
use App\Models\StoredFile;
use App\Models\TenantMembership;
use App\Modules\AI\AiProviderResolver;
use App\Modules\AI\AiRequest;
use App\Modules\AI\AiResult;
use App\Modules\AI\Exceptions\AiException;
use App\Modules\AI\Exceptions\AiResponseException;
use App\Modules\AI\RubricExtraction\ExtractionPrompt;
use App\Modules\AI\RubricExtraction\ExtractionResponseValidator;
use App\Modules\AI\RubricExtraction\ExtractionService;
use App\Modules\AI\Usage\AiBudget;
use App\Modules\Auth\Services\PermissionService;
use App\Modules\Classroom\Services\ClassroomAccess;
use App\Modules\MarkingScheme\Services\MarkingSchemeCopier;
use App\Modules\Tenant\Services\JobTenantContext;
use App\Modules\Tenant\Services\TenantContext;
use App\Support\Audit\AuditLogger;
use App\Support\Decimal;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\Query\Builder;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Throwable;

/**
 * Runs one marking scheme extraction (AIT-025).
 *
 * Identity and isolation: the payload is only the extraction id and tenant
 * id (no credentials, no content). Every query is bound to the tenant; the
 * work runs in that tenant's context with the requester's membership
 * (JobTenantContext), which is always cleared afterwards.
 *
 * Exactly-once processing: a worker claims the pending row with one guarded
 * UPDATE (status running, claim_token, lease_until). Duplicate deliveries
 * and concurrent workers claim nothing. Every later write requires the
 * token, so a job whose lease expired cannot overwrite a newer outcome.
 * Queue-level retries are disabled ($tries = 1); a running row past its
 * lease is failed as STALE and never re-run automatically (it may have
 * been billed).
 *
 * Before any paid call: the requester's membership, account, permission and
 * classroom access are re-checked; the inputs must be unchanged (input
 * hash); the provider, model, credential and budget are resolved again for
 * this tenant; only ready (inspected and scanned) model answer files are
 * sent. Each attempt reserves budget first and is settled afterwards, with
 * a usage log. At most max_attempts (capped at 3) attempts, only for
 * retryable failures, with backoff.
 *
 * Result: a new draft scheme with AI suggestions (ai_suggested, flags) when
 * the version is still the current editable draft without a draft scheme;
 * otherwise the suggestions are kept on the extraction only. Nothing is
 * ever approved automatically.
 */
final class ExtractMarkingSchemeJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;

    public int $tries = 1;

    public int $timeout;

    /** Backoff between provider attempts, in milliseconds. */
    public static int $backoffMs = 2000;

    public function __construct(
        public readonly int $extractionId,
        public readonly int $tenantId,
    ) {
        $this->timeout = (int) config('ai.rubric_extraction.job_timeout');
    }

    public function handle(JobTenantContext $tenantContext): void
    {
        $token = (string) Str::uuid();

        $claimed = $this->rows()->where('status', RubricExtraction::PENDING)->update([
            'status' => RubricExtraction::RUNNING,
            'claim_token' => $token,
            'lease_until' => now()->addSeconds($this->timeout + 60),
            'started_at' => now(),
            'updated_at' => now(),
        ]);

        if ($claimed !== 1) {
            return; // Duplicate delivery or already processed.
        }

        $requester = (int) $this->rows()->value('requested_by_membership_id');
        $started = false;

        try {
            $tenantContext->run($this->tenantId, $requester, function () use ($token, &$started): void {
                $started = true;

                try {
                    $this->process($token);
                } catch (Throwable) {
                    // Unexpected failure while processing (for example a deadlock).
                    $this->fail($token, 'PROCESSING_FAILED');
                }
            });
        } catch (Throwable) {
            if (! $started) {
                // Context could not be established (tenant or requester inactive).
                $this->fail($token, 'REQUESTER_INACTIVE');
            }
        }
    }

    /**
     * Called by the queue when the job fails outside handle(). Only a row
     * that was never claimed is failed here; a claimed row belongs to its
     * worker or, after its lease, to the stale sweep.
     */
    public function failed(?Throwable $exception = null): void
    {
        $this->rows()->where('status', RubricExtraction::PENDING)->update([
            'status' => RubricExtraction::FAILED,
            'failure_code' => 'JOB_FAILED',
            'finished_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function process(string $token): void
    {
        $extraction = RubricExtraction::query()->whereKey($this->extractionId)->firstOrFail();
        $version = ExamVersion::query()->findOrFail($extraction->exam_version_id);
        $exam = Exam::query()->findOrFail($version->exam_id);
        $questions = ExamQuestion::query()->where('exam_version_id', $version->id)->orderBy('display_order')->get();
        $maximumByCode = $questions->mapWithKeys(fn ($q) => [$q->question_code => Decimal::canonical($q->maximum_marks)])->all();

        if (! $this->requesterAuthorized($exam)) {
            $this->fail($token, 'REQUESTER_NOT_AUTHORIZED');

            return;
        }

        try {
            $ai = app(AiProviderResolver::class)->resolve($this->tenantId);
        } catch (ApiException $exception) {
            $this->fail($token, $exception->errorCode);

            return;
        }

        if ($ai->providerName() !== $extraction->provider || $ai->modelCode !== $extraction->model) {
            $this->fail($token, 'AI_CONFIGURATION_CHANGED');

            return;
        }

        if (! hash_equals($extraction->input_hash, ExtractionService::inputHash($version, $extraction->model))) {
            $this->fail($token, 'VERSION_CHANGED');

            return;
        }

        try {
            [$documents, $pages] = $this->documents($version);
        } catch (Throwable) {
            $this->fail($token, 'FILE_UNAVAILABLE');

            return;
        }

        $text = ExtractionPrompt::userText($questions->map(fn ($q) => [
            'code' => $q->question_code,
            'maximum_marks' => Decimal::canonical($q->maximum_marks),
            'question_text' => $q->question_text === null ? null : mb_substr($q->question_text, 0, 1000),
        ])->all());

        $request = new AiRequest(
            model: $extraction->model,
            systemInstruction: ExtractionPrompt::systemInstruction(),
            text: $text,
            documents: $documents,
            responseSchema: ExtractionPrompt::responseSchema(),
            maxOutputTokens: (int) config('ai.rubric_extraction.max_output_tokens'),
            apiKey: $ai->apiKey(),
        );

        $estimatedInput = $pages * (int) config('ai.estimation.tokens_per_page')
            + (int) config('ai.estimation.prompt_overhead_tokens')
            + (int) ceil(strlen($text) / 2);

        $validator = app(ExtractionResponseValidator::class);
        $budget = app(AiBudget::class);
        $tokens = ['input' => 0, 'output' => 0, 'total' => 0, 'duration' => 0];
        $lastCode = 'AI_FAILED';

        for ($attempt = 1; $attempt <= $extraction->max_attempts; $attempt++) {
            // Extend the lease for this attempt; fails if the lease was lost or expired.
            $leased = $this->guarded($token)->update([
                'attempt_count' => $attempt,
                'lease_until' => now()->addSeconds((int) config('ai.gemini.timeout') + (int) config('ai.gemini.connect_timeout') + 120),
                'updated_at' => now(),
            ]);

            if ($leased !== 1) {
                return; // Lease lost or expired: another outcome has been or will be recorded.
            }

            if ($attempt > 1) {
                // A removed key, disabled AI or changed model takes effect before a retry.
                try {
                    $current = app(AiProviderResolver::class)->resolve($this->tenantId);
                } catch (ApiException $exception) {
                    $lastCode = $exception->errorCode;

                    break;
                }

                if ($current->providerName() !== $ai->providerName() || $current->modelCode !== $ai->modelCode
                    || $current->credentialId !== $ai->credentialId || $current->credentialSource !== $ai->credentialSource) {
                    $lastCode = 'AI_CONFIGURATION_CHANGED';

                    break;
                }

                $ai = $current;
                $request = $request->withApiKey($ai->apiKey());
            }

            $record = [
                'purpose' => 'rubric_extraction',
                'subject_public_id' => $extraction->public_id,
                'attempt_key' => 'rubric_extraction:'.$extraction->public_id.':'.$attempt,
                'attempt_no' => $attempt,
                'prompt_version' => ExtractionPrompt::VERSION,
                'billing' => AiBudget::BILLED,
                'error_code' => null,
                'duration_ms' => null,
            ];

            try {
                $reservation = $budget->reserve($this->tenantId, $ai, $record['attempt_key'], $estimatedInput, $request->maxOutputTokens);
            } catch (ApiException $exception) {
                $lastCode = $exception->errorCode;

                break;
            }

            try {
                $result = $ai->provider->generateJson($request);
            } catch (AiException $exception) {
                $budget->settle($this->tenantId, $ai, $reservation, [...$record, 'billing' => $exception->billing, 'error_code' => $exception->failureCode], null);
                $lastCode = $exception->failureCode;

                if (! $exception->retryable || $attempt === $extraction->max_attempts) {
                    break;
                }

                usleep(self::$backoffMs * 1000 * (2 ** ($attempt - 1)));

                continue;
            } catch (Throwable $exception) {
                $budget->settle($this->tenantId, $ai, $reservation, [...$record, 'billing' => AiBudget::UNKNOWN, 'error_code' => 'PROCESSING_FAILED'], null);

                throw $exception;
            }

            $this->addUsage($tokens, $result);

            try {
                $normalized = $validator->normalize($result->text, $maximumByCode);
            } catch (AiResponseException $exception) {
                // The provider answered (and billed) but the output is unusable.
                $budget->settle($this->tenantId, $ai, $reservation, [...$record, 'error_code' => $exception->failureCode], $result);
                $lastCode = $exception->failureCode;

                if ($attempt === $extraction->max_attempts) {
                    break;
                }

                usleep(self::$backoffMs * 1000 * (2 ** ($attempt - 1)));

                continue;
            }

            $budget->settle($this->tenantId, $ai, $reservation, $record, $result);
            $this->complete($token, $normalized, $result, $tokens);

            return;
        }

        $this->fail($token, $lastCode, $tokens);
    }

    /**
     * Only ready (inspected, scanned) model answer files, checksum verified.
     *
     * @return array{0: list<array{mime: string, bytes: string}>, 1: int}
     */
    private function documents(ExamVersion $version): array
    {
        $files = StoredFile::query()
            ->whereIn('id', ExamFile::query()->where('exam_version_id', $version->id)->where('purpose', 'model_answer')->select('file_id'))
            ->usable()
            ->orderBy('id')
            ->get();

        if ($files->isEmpty()) {
            throw new \RuntimeException('No usable model answer file.');
        }

        $documents = $files->map(function (StoredFile $file): array {
            $bytes = Storage::disk($file->disk)->get($file->object_key);

            if (! is_string($bytes) || ! hash_equals($file->sha256, hash('sha256', $bytes))) {
                throw new \RuntimeException('Stored file is missing or does not match its checksum.');
            }

            return ['mime' => $file->mime, 'bytes' => $bytes];
        })->values()->all();

        return [$documents, (int) $files->sum(fn (StoredFile $file) => max(1, (int) $file->page_count))];
    }

    private function requesterAuthorized(Exam $exam): bool
    {
        $context = app(TenantContext::class);
        $requester = TenantMembership::query()->with('user')->whereKey($context->membership()->getKey())->first();

        return $requester !== null
            && $requester->isActive()
            && $requester->user->isActive()
            && ! $requester->user->must_change_password
            && app(PermissionService::class)->hasTenantPermission($requester->user, 'marking_schemes.manage')
            && app(ClassroomAccess::class)->canViewClass(Classroom::query()->findOrFail($exam->class_id));
    }

    /**
     * @param  array{suggestions: array<string, array<string, mixed>>, flags: list<array<string, mixed>>}  $normalized
     * @param  array<string, int>  $tokens
     */
    private function complete(string $token, array $normalized, AiResult $result, array $tokens): void
    {
        DB::transaction(function () use ($token, $normalized, $result, $tokens): void {
            $versionId = (int) RubricExtraction::query()->whereKey($this->extractionId)->value('exam_version_id');
            $examId = (int) ExamVersion::query()->whereKey($versionId)->value('exam_id');

            // Same lock order as request handling: exam -> version -> extraction.
            $exam = Exam::query()->whereKey($examId)->lockForUpdate()->firstOrFail();
            $version = ExamVersion::query()->whereKey($versionId)->lockForUpdate()->firstOrFail();
            $extraction = RubricExtraction::query()->whereKey($this->extractionId)->lockForUpdate()->firstOrFail();

            if ($extraction->status !== RubricExtraction::RUNNING || $extraction->claim_token !== $token
                || $extraction->lease_until === null || $extraction->lease_until->isPast()) {
                return; // Expired lease: a newer outcome (for example STALE) exists or will be recorded.
            }

            $flags = $normalized['flags'];
            $draft = null;

            // Questions or model answer files changed while the job ran.
            $inputUnchanged = hash_equals($extraction->input_hash, ExtractionService::inputHash($version, $extraction->model));

            $stillApplicable = $inputUnchanged
                && $exam->current_version_id === $version->id
                && $exam->status === Exam::DRAFT
                && ! $version->isFrozen()
                && ! MarkingSchemeVersion::query()->where('exam_version_id', $version->id)->where('status', MarkingSchemeVersion::DRAFT)->exists();

            if (! $this->requesterAuthorized($exam)) {
                $flags[] = ['question_code' => null, 'code' => 'REQUESTER_NOT_AUTHORIZED', 'message' => 'The requester can no longer manage this examination; no draft was created.'];
            } elseif (! $stillApplicable) {
                $flags[] = ['question_code' => null, 'code' => 'VERSION_CHANGED', 'message' => 'The examination changed while the extraction ran; no draft was created.'];
            } else {
                $draft = app(MarkingSchemeCopier::class)->newDraft($version, 'ai_extraction');
                $questions = ExamQuestion::query()->where('exam_version_id', $version->id)->get()->keyBy('question_code');

                foreach ($normalized['suggestions'] as $code => $suggestion) {
                    $question = $questions->get((string) $code);

                    if ($question === null) {
                        continue;
                    }

                    // Suggestions only: maximum marks stay on the question; nothing is approved.
                    $answer = new ModelAnswer;
                    $answer->forceFill([
                        'marking_scheme_version_id' => $draft->id,
                        'exam_version_id' => $version->id,
                        'exam_question_id' => $question->id,
                        'canonical_answer' => $suggestion['canonical_answer'],
                        'accepted_alternatives' => $suggestion['accepted_alternatives'],
                        'allowed_marks' => $suggestion['allowed_marks'],
                        'required_concepts' => $suggestion['required_concepts'],
                        'semantic_instructions' => $suggestion['semantic_instructions'],
                        'ai_suggested' => true,
                        'ai_flags' => array_column($suggestion['flags'], 'message'),
                    ])->save();
                }
            }

            $extraction->forceFill([
                'status' => RubricExtraction::SUCCEEDED,
                'marking_scheme_version_id' => $draft?->id,
                'model_version' => $result->modelVersion,
                'input_tokens' => $tokens['input'],
                'output_tokens' => $tokens['output'],
                'total_tokens' => $tokens['total'],
                'duration_ms' => $tokens['duration'],
                'result' => ['suggestions' => $normalized['suggestions'], 'flags' => $flags],
                'claim_token' => null,
                'lease_until' => null,
                'finished_at' => now(),
            ])->save();

            app(AuditLogger::class)->record('marking_scheme.extraction_completed', 'rubric_extraction', $extraction->public_id, [
                'suggested_questions' => count($normalized['suggestions']),
                'flags' => count($flags),
                'draft' => $draft?->public_id,
                'provider' => $extraction->provider,
                'total_tokens' => $tokens['total'],
                'model_version' => $result->modelVersion,
            ]);
        });
    }

    /**
     * @param  array<string, int>  $tokens
     */
    private function fail(string $token, string $code, array $tokens = []): void
    {
        $updated = $this->guarded($token)->update([
            'status' => RubricExtraction::FAILED,
            'failure_code' => mb_substr($code, 0, 80),
            'input_tokens' => $tokens['input'] ?? null,
            'output_tokens' => $tokens['output'] ?? null,
            'total_tokens' => $tokens['total'] ?? null,
            'duration_ms' => $tokens['duration'] ?? null,
            'claim_token' => null,
            'lease_until' => null,
            'finished_at' => now(),
            'updated_at' => now(),
        ]);

        // Audited when the tenant context exists (not when it could not be established).
        if ($updated === 1 && app(TenantContext::class)->hasTenant()) {
            app(AuditLogger::class)->record('marking_scheme.extraction_failed', 'rubric_extraction', (string) $this->rows()->value('public_id'), [
                'failure_code' => $code,
                'total_tokens' => $tokens['total'] ?? null,
            ]);
        }
    }

    /**
     * @param  array<string, int>  $tokens
     */
    private function addUsage(array &$tokens, AiResult $result): void
    {
        $tokens['input'] += (int) $result->inputTokens;
        $tokens['output'] += (int) $result->outputTokens + (int) $result->thinkingTokens;
        $tokens['total'] += (int) $result->totalTokens;
        $tokens['duration'] += $result->durationMs;
    }

    private function rows(): Builder
    {
        return DB::table('rubric_extractions')->where('id', $this->extractionId)->where('tenant_id', $this->tenantId);
    }

    private function guarded(string $token): Builder
    {
        return $this->rows()->where('status', RubricExtraction::RUNNING)->where('claim_token', $token)
            ->where('lease_until', '>', now()->format('Y-m-d H:i:s.u'));
    }
}
