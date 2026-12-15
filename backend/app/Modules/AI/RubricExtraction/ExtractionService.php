<?php

namespace App\Modules\AI\RubricExtraction;

use App\Exceptions\ApiException;
use App\Models\ExamFile;
use App\Models\ExamQuestion;
use App\Models\ExamVersion;
use App\Models\MarkingSchemeVersion;
use App\Models\RubricExtraction;
use App\Models\StoredFile;
use App\Modules\AI\AiProviderResolver;
use App\Modules\AI\Jobs\ExtractMarkingSchemeJob;
use App\Modules\Examination\Services\ExamAccess;
use App\Modules\Examination\Services\ExamService;
use App\Modules\MarkingScheme\Services\MarkingSchemeService;
use App\Modules\Tenant\Services\TenantContext;
use App\Support\Audit\AuditLogger;
use App\Support\Decimal;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

/**
 * Accepts AI marking scheme extraction requests (AIT-025).
 *
 * The tenant's AI configuration is resolved first (AiProviderResolver: fail
 * closed when the provider, model, credential or budget is missing; the job
 * resolves it again before calling the provider).
 *
 * Under the tenant and examination locks: the actor needs
 * marking_schemes.manage and classroom access; the version must be a draft
 * with questions and ready (inspected and scanned) model answer files, none
 * still pending, and no existing draft scheme; input size and page limits
 * and the tenant's daily and monthly request limits apply. A request
 * that matches one already in flight for the version returns that request
 * (duplicate protection; the in_flight unique key also stops concurrent
 * inserts). The job is dispatched after commit and carries only identifiers.
 */
final class ExtractionService
{
    public function __construct(
        private readonly TenantContext $context,
        private readonly ExamAccess $access,
        private readonly ExamService $exams,
        private readonly MarkingSchemeService $schemes,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * @return array{extraction: array<string, mixed>, created: bool}
     */
    public function request(string $examPublicId): array
    {
        // Resolved per request so configuration changes apply immediately.
        $ai = app(AiProviderResolver::class)->resolve($this->context->tenantId());

        try {
            [$extraction, $created] = DB::transaction(function () use ($examPublicId, $ai): array {
                $exam = $this->exams->lockExam($examPublicId, 'marking_schemes.manage');
                $version = $this->schemes->draftableVersion($exam);

                // Stuck requests are failed so they cannot block the version
                // forever: pending ones never picked up by a worker, and
                // running ones past their lease (crashed or killed worker).
                // They are NOT re-run automatically; a running one may have
                // been billed (its budget reservation becomes uncertain).
                RubricExtraction::query()
                    ->where('exam_version_id', $version->id)
                    ->where(fn ($query) => $query
                        ->where(fn ($pending) => $pending->where('status', RubricExtraction::PENDING)
                            ->where('created_at', '<', now()->subMinutes((int) config('ai.rubric_extraction.stale_minutes'))))
                        ->orWhere(fn ($running) => $running->where('status', RubricExtraction::RUNNING)
                            ->where('lease_until', '<', now())))
                    ->update(['status' => RubricExtraction::FAILED, 'failure_code' => 'STALE', 'claim_token' => null, 'lease_until' => null, 'finished_at' => now(), 'updated_at' => now()]);

                $inFlight = RubricExtraction::query()
                    ->where('exam_version_id', $version->id)
                    ->whereIn('status', [RubricExtraction::PENDING, RubricExtraction::RUNNING])
                    ->first();

                if ($inFlight !== null) {
                    return [$inFlight, false];
                }

                $this->schemes->assertNoDraft($version);

                $questions = ExamQuestion::query()->where('exam_version_id', $version->id)->orderBy('display_order')->get();

                if ($questions->isEmpty()) {
                    throw new ApiException('Add the questions before extracting a marking scheme.', 'NO_QUESTIONS', 409);
                }

                $linked = StoredFile::query()
                    ->whereIn('id', ExamFile::query()->where('exam_version_id', $version->id)->where('purpose', 'model_answer')->select('file_id'))
                    ->orderBy('id')
                    ->get();

                if ($linked->contains(fn (StoredFile $file) => $file->status === StoredFile::STATUS_PENDING)) {
                    throw new ApiException('The model answer documents are still being checked. Try again when they are ready.', 'FILES_PENDING', 409);
                }

                // Only inspected and scanned files are ever sent to the provider.
                $files = $linked->filter(fn (StoredFile $file) => $file->isUsable())->values();

                if ($files->isEmpty()) {
                    throw new ApiException('Upload the model answer document first.', 'NO_MODEL_ANSWER_FILE', 409);
                }

                if ($files->sum('size_bytes') > (int) config('ai.rubric_extraction.max_input_bytes')
                    || $files->sum(fn (StoredFile $file) => max(1, (int) $file->page_count)) > (int) config('ai.rubric_extraction.max_input_pages')) {
                    throw new ApiException('The model answer documents are too large to process together.', 'AI_INPUT_TOO_LARGE', 422);
                }

                $this->assertWithinLimits();

                $extraction = new RubricExtraction;
                $extraction->forceFill([
                    'exam_version_id' => $version->id,
                    'requested_by_membership_id' => $this->context->membership()->getKey(),
                    'status' => RubricExtraction::PENDING,
                    'input_hash' => self::inputHash($version, $ai->modelCode),
                    'provider' => $ai->providerName(),
                    'model' => $ai->modelCode,
                    'credential_source' => $ai->credentialSource,
                    'prompt_version' => ExtractionPrompt::VERSION,
                    'prompt_hash' => ExtractionPrompt::hash(),
                    'max_attempts' => max(1, min(3, (int) config('ai.rubric_extraction.max_attempts'))),
                ])->save();

                $this->audit->record('marking_scheme.extraction_requested', 'rubric_extraction', $extraction->public_id, [
                    'exam' => $exam->public_id,
                    'exam_version' => $version->version_no,
                    'provider' => $extraction->provider,
                    'model' => $extraction->model,
                    'credential_source' => $extraction->credential_source,
                    'files' => $files->count(),
                ]);

                $tenantId = $this->context->tenantId();
                DB::afterCommit(fn () => ExtractMarkingSchemeJob::dispatch($extraction->id, $tenantId)
                    ->onQueue((string) config('ai.rubric_extraction.queue')));

                return [$extraction, true];
            });
        } catch (UniqueConstraintViolationException) {
            // A concurrent request created the in-flight extraction first.
            return $this->request($examPublicId);
        } catch (ApiException $exception) {
            // Recorded outside the rolled-back transaction.
            if ($exception->errorCode === 'AI_LIMIT_REACHED') {
                $this->audit->record('marking_scheme.extraction_limit_reached', 'tenant', $this->context->publicId(), $exception->fields ?? []);
            }

            throw $exception;
        }

        return ['extraction' => $this->present($extraction->fresh()), 'created' => $created];
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function list(string $examPublicId): array
    {
        $exam = $this->access->findVisible($examPublicId);

        return RubricExtraction::query()
            ->whereIn('exam_version_id', $exam->versions()->select('id'))
            ->orderByDesc('id')
            ->limit(20)
            ->get()
            ->map(fn (RubricExtraction $extraction) => $this->present($extraction))
            ->all();
    }

    /**
     * @return array<string, mixed>
     */
    public function show(string $examPublicId, string $extractionPublicId): array
    {
        $exam = $this->access->findVisible($examPublicId);

        $extraction = RubricExtraction::query()
            ->whereIn('exam_version_id', $exam->versions()->select('id'))
            ->where('public_id', $extractionPublicId)
            ->first() ?? throw new ModelNotFoundException;

        return $this->present($extraction);
    }

    /**
     * Identity of an extraction's input: version, question ids, codes and
     * maximum marks, model answer file hashes, model and prompt version.
     */
    public static function inputHash(ExamVersion $version, string $model): string
    {
        $questions = ExamQuestion::query()->where('exam_version_id', $version->id)->orderBy('display_order')->get();
        $files = StoredFile::query()
            ->whereIn('id', ExamFile::query()->where('exam_version_id', $version->id)->where('purpose', 'model_answer')->select('file_id'))
            ->usable()
            ->orderBy('id')
            ->pluck('sha256');

        return hash('sha256', json_encode([
            $version->public_id,
            $questions->map(fn ($q) => [$q->public_id, $q->question_code, Decimal::canonical($q->maximum_marks)])->all(),
            $files->all(),
            $model,
            ExtractionPrompt::VERSION,
        ], JSON_THROW_ON_ERROR));
    }

    private function assertWithinLimits(): void
    {
        $base = RubricExtraction::query()->where('tenant_id', $this->context->tenantId());
        $today = (clone $base)->where('created_at', '>=', now()->startOfDay())->count();
        $month = (clone $base)->where('created_at', '>=', now()->startOfMonth())->count();

        if ($today >= (int) config('ai.rubric_extraction.daily_limit_per_tenant')
            || $month >= (int) config('ai.rubric_extraction.monthly_limit_per_tenant')) {
            throw new ApiException(
                'The AI extraction limit for this tuition business has been reached. Try again later.',
                'AI_LIMIT_REACHED',
                429,
                ['today' => [(string) $today], 'month' => [(string) $month]]
            );
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function present(RubricExtraction $extraction): array
    {
        $versionPublicId = ExamVersion::query()->whereKey($extraction->exam_version_id)->value('public_id');
        $schemePublicId = $extraction->marking_scheme_version_id === null ? null
            : MarkingSchemeVersion::query()->whereKey($extraction->marking_scheme_version_id)->value('public_id');

        return [
            'public_id' => $extraction->public_id,
            'status' => $extraction->status,
            'exam_version' => $versionPublicId,
            'marking_scheme' => $schemePublicId,
            'provider' => $extraction->provider,
            // Results of the non-paid test provider are never real AI output.
            'is_test_provider' => $extraction->provider === 'fake',
            'model' => $extraction->model,
            'model_version' => $extraction->model_version,
            'prompt_version' => $extraction->prompt_version,
            'credential_source' => $extraction->credential_source,
            'attempt_count' => $extraction->attempt_count,
            'max_attempts' => $extraction->max_attempts,
            'failure_code' => $extraction->failure_code,
            'flags' => array_values($extraction->result['flags'] ?? []),
            'suggested_questions' => count($extraction->result['suggestions'] ?? []),
            'usage' => [
                'input_tokens' => $extraction->input_tokens,
                'output_tokens' => $extraction->output_tokens,
                'total_tokens' => $extraction->total_tokens,
                'duration_ms' => $extraction->duration_ms,
            ],
            'requested_at' => $extraction->created_at?->toIso8601String(),
            'finished_at' => $extraction->finished_at?->toIso8601String(),
        ];
    }
}
