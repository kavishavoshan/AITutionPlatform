<?php

namespace App\Modules\MarkingScheme\Services;

use App\Exceptions\ApiException;
use App\Models\Exam;
use App\Models\ExamFile;
use App\Models\ExamQuestion;
use App\Models\ExamRubricSelection;
use App\Models\ExamVersion;
use App\Models\MarkingCriterion;
use App\Models\MarkingSchemeVersion;
use App\Models\ModelAnswer;
use App\Models\RubricExtraction;
use App\Models\StoredFile;
use App\Modules\Examination\Services\ExamAccess;
use App\Modules\Examination\Services\ExamPresenter;
use App\Modules\Examination\Services\ExamService;
use App\Modules\Tenant\Services\TenantContext;
use App\Support\Audit\AuditLogger;
use App\Support\Decimal;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;

/**
 * AIT-025 marking scheme management.
 *
 * - Schemes belong to an examination version; at most one draft per version.
 * - Drafts are edited as a whole with optimistic concurrency (lock_version):
 *   a stale editor receives 409 STALE_SCHEME instead of overwriting.
 * - Approval runs under the tenant, examination and scheme locks, requires a
 *   complete scheme (MarkingSchemeValidator), records the approver, time and
 *   content hash, retires the previously approved scheme of the version and
 *   selects the new one. Approved content is immutable.
 * - AI suggestions are marked ai_suggested until a tutor edits them.
 */
final class MarkingSchemeService
{
    public function __construct(
        private readonly ExamAccess $access,
        private readonly ExamService $exams,
        private readonly MarkingSchemeValidator $validator,
        private readonly MarkingSchemeHasher $hasher,
        private readonly MarkingSchemeCopier $copier,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * Schemes of every version of the examination (version history).
     *
     * @return list<array<string, mixed>>
     */
    public function list(string $examPublicId): array
    {
        $exam = $this->access->findVisible($examPublicId);
        $versions = ExamVersion::query()->where('exam_id', $exam->id)->get()->keyBy('id');
        $selected = ExamRubricSelection::query()->whereIn('exam_version_id', $versions->keys())->pluck('marking_scheme_version_id')->all();

        return MarkingSchemeVersion::query()
            ->whereIn('exam_version_id', $versions->keys())
            ->orderByDesc('exam_version_id')
            ->orderByDesc('version_no')
            ->get()
            ->map(fn (MarkingSchemeVersion $scheme) => $this->summary(
                $scheme,
                $versions->get($scheme->exam_version_id),
                in_array($scheme->id, $selected, true),
                $exam
            ))
            ->values()
            ->all();
    }

    /**
     * @return array<string, mixed>
     */
    public function show(string $examPublicId, string $schemePublicId): array
    {
        $exam = $this->access->findVisible($examPublicId);
        $scheme = $this->findScheme($exam, $schemePublicId);

        return $this->detail($exam, $scheme);
    }

    /**
     * Creates the draft for the current version, empty or based on another
     * scheme of the same version.
     *
     * @return array<string, mixed>
     */
    public function create(string $examPublicId, ?string $basedOnPublicId): array
    {
        $schemeId = DB::transaction(function () use ($examPublicId, $basedOnPublicId): string {
            $exam = $this->exams->lockExam($examPublicId, 'marking_schemes.manage');
            $version = $this->draftableVersion($exam);
            $this->assertNoDraft($version);

            $draft = $this->copier->newDraft($version, $basedOnPublicId === null ? 'manual' : 'copy');

            if ($basedOnPublicId !== null) {
                $source = MarkingSchemeVersion::query()
                    ->where('exam_version_id', $version->id)
                    ->where('public_id', $basedOnPublicId)
                    ->first() ?? throw new ModelNotFoundException;
                $this->copier->copyContent($source, $draft);
            }

            $this->audit->record('marking_scheme.created', 'marking_scheme', $draft->public_id, [
                'exam' => $exam->public_id,
                'exam_version' => $version->version_no,
                'version' => $draft->version_no,
                'based_on' => $basedOnPublicId,
            ]);

            return $draft->public_id;
        });

        return $this->show($examPublicId, $schemeId);
    }

    /**
     * Replaces the content of a draft.
     *
     * @param  list<array<string, mixed>>  $answers
     * @return array<string, mixed>
     */
    public function save(string $examPublicId, string $schemePublicId, int $lockVersion, array $answers): array
    {
        DB::transaction(function () use ($examPublicId, $schemePublicId, $lockVersion, $answers): void {
            $exam = $this->exams->lockExam($examPublicId, 'marking_schemes.manage');
            $scheme = $this->lockDraft($exam, $schemePublicId, $lockVersion);
            $questions = ExamQuestion::query()->where('exam_version_id', $scheme->exam_version_id)->get()->keyBy('public_id');
            $existing = ModelAnswer::query()->where('marking_scheme_version_id', $scheme->id)->get()->keyBy('exam_question_id');
            $seen = [];

            foreach ($answers as $index => $input) {
                $question = $questions->get($input['question_id']);

                if ($question === null) {
                    throw new ApiException('A question does not belong to this examination version.', 'QUESTION_NOT_FOUND', 422,
                        ["answers.$index.question_id" => ['Unknown question.']]);
                }

                if (isset($seen[$question->id])) {
                    throw new ApiException('Each question can appear only once.', 'DUPLICATE_QUESTION', 422,
                        ["answers.$index.question_id" => ['Duplicate question.']]);
                }

                $seen[$question->id] = true;
            }

            foreach ($existing as $answer) {
                MarkingCriterion::query()->where('model_answer_id', $answer->id)->get()->each->delete();
                $answer->delete();
            }

            foreach ($answers as $input) {
                $question = $questions->get($input['question_id']);
                $content = $this->normalizeContent($input);
                $previous = $existing->get($question->id);
                // An AI suggestion stays marked as such only while it is unchanged.
                $unchangedSuggestion = $previous !== null && $previous->ai_suggested && $this->sameContent($previous, $content);

                $answer = new ModelAnswer;
                $answer->forceFill([
                    'marking_scheme_version_id' => $scheme->id,
                    'exam_version_id' => $scheme->exam_version_id,
                    'exam_question_id' => $question->id,
                    'canonical_answer' => $content['canonical_answer'],
                    'accepted_alternatives' => $content['accepted_alternatives'],
                    'allowed_marks' => $content['allowed_marks'],
                    'required_concepts' => $content['required_concepts'],
                    'semantic_instructions' => $content['semantic_instructions'],
                    'incorrect_guidance' => $content['incorrect_guidance'],
                    'explanation' => $content['explanation'],
                    'tutor_notes' => $content['tutor_notes'],
                    'ai_suggested' => $unchangedSuggestion,
                    'ai_flags' => $unchangedSuggestion ? $previous->ai_flags : null,
                ])->save();

                foreach ($content['criteria'] as $order => $criterion) {
                    $row = new MarkingCriterion;
                    $row->forceFill([
                        'model_answer_id' => $answer->id,
                        'criterion_code' => $criterion['code'],
                        'display_order' => $order + 1,
                        'description' => $criterion['description'],
                        'maximum_marks' => $criterion['maximum_marks'],
                        'required_concepts' => $criterion['required_concepts'],
                    ])->save();
                }
            }

            $scheme->forceFill(['lock_version' => $scheme->lock_version + 1])->save();

            $this->audit->record('marking_scheme.updated', 'marking_scheme', $scheme->public_id, [
                'answers' => count($answers),
                'lock_version' => $scheme->lock_version,
            ]);
        });

        return $this->show($examPublicId, $schemePublicId);
    }

    /**
     * @return array<string, mixed>
     */
    public function approve(string $examPublicId, string $schemePublicId, int $lockVersion): array
    {
        DB::transaction(function () use ($examPublicId, $schemePublicId, $lockVersion): void {
            $exam = $this->exams->lockExam($examPublicId, 'marking_schemes.approve');
            $scheme = $this->lockDraft($exam, $schemePublicId, $lockVersion);
            $version = $this->draftableVersion($exam, $scheme->exam_version_id);

            $issues = $this->validator->validate($scheme);

            if ($issues !== []) {
                throw new ApiException(
                    'The marking scheme is incomplete or inconsistent and cannot be approved.',
                    'SCHEME_INVALID',
                    422,
                    ['issues' => array_column($issues, 'message')]
                );
            }

            // The hash covers the version's file checksums: every file must have
            // passed inspection and scanning, or a later rejection would leave an
            // approved scheme pointing at unusable evidence.
            $linked = ExamFile::query()->where('exam_version_id', $version->id)->select('file_id');
            $unvalidated = StoredFile::query()->whereIn('id', $linked)->count()
                !== StoredFile::query()->whereIn('id', $linked)->usable()->count();

            if ($unvalidated) {
                throw new ApiException('Wait for file checks to finish and remove rejected files before approving.', 'FILES_NOT_VALIDATED', 409);
            }

            $hash = $this->hasher->hash($scheme);

            MarkingSchemeVersion::query()
                ->where('exam_version_id', $version->id)
                ->where('status', MarkingSchemeVersion::APPROVED)
                ->lockForUpdate()
                ->get()
                ->each(fn (MarkingSchemeVersion $old) => $old->forceFill(['status' => MarkingSchemeVersion::RETIRED, 'retired_at' => now()])->save());

            $scheme->forceFill([
                'status' => MarkingSchemeVersion::APPROVED,
                'approved_by_membership_id' => app(TenantContext::class)->membership()->getKey(),
                'approved_at' => now(),
                'content_hash' => $hash,
            ])->save();

            $selection = ExamRubricSelection::query()->where('exam_version_id', $version->id)->lockForUpdate()->first()
                ?? (new ExamRubricSelection)->forceFill(['exam_version_id' => $version->id]);
            $selection->forceFill(['marking_scheme_version_id' => $scheme->id])->save();

            $this->audit->record('marking_scheme.approved', 'marking_scheme', $scheme->public_id, [
                'exam' => $exam->public_id,
                'exam_version' => $version->version_no,
                'version' => $scheme->version_no,
                'content_hash' => $hash,
            ]);
        });

        return $this->show($examPublicId, $schemePublicId);
    }

    public function discard(string $examPublicId, string $schemePublicId): void
    {
        DB::transaction(function () use ($examPublicId, $schemePublicId): void {
            $exam = $this->exams->lockExam($examPublicId, 'marking_schemes.manage');
            $scheme = $this->findScheme($exam, $schemePublicId, lock: true);

            if (! $scheme->isDraft()) {
                throw new ApiException('Approved marking schemes cannot be deleted.', 'SCHEME_APPROVED', 409);
            }

            foreach (ModelAnswer::query()->where('marking_scheme_version_id', $scheme->id)->get() as $answer) {
                MarkingCriterion::query()->where('model_answer_id', $answer->id)->get()->each->delete();
                $answer->delete();
            }

            RubricExtraction::query()->where('marking_scheme_version_id', $scheme->id)->update(['marking_scheme_version_id' => null]);
            $scheme->delete();

            $this->audit->record('marking_scheme.discarded', 'marking_scheme', $scheme->public_id, ['version' => $scheme->version_no]);
        });
    }

    /**
     * The current version when new drafts may be created or approved: the
     * exam is a draft and its current version is not frozen.
     */
    public function draftableVersion(Exam $exam, ?int $expectedVersionId = null): ExamVersion
    {
        $version = ExamVersion::query()->whereKey($exam->current_version_id)->lockForUpdate()->firstOrFail();

        if ($expectedVersionId !== null && $version->id !== $expectedVersionId) {
            throw new ApiException(
                'This marking scheme belongs to an earlier examination version and can no longer change.',
                'SCHEME_VERSION_OUTDATED',
                409
            );
        }

        if ($exam->status !== Exam::DRAFT || $version->isFrozen()) {
            throw new ApiException(
                'Marking schemes can only change while the examination is a draft. Revise the examination first.',
                'VERSION_LOCKED',
                409
            );
        }

        return $version;
    }

    public function assertNoDraft(ExamVersion $version): void
    {
        if (MarkingSchemeVersion::query()->where('exam_version_id', $version->id)->where('status', MarkingSchemeVersion::DRAFT)->exists()) {
            throw new ApiException(
                'A draft marking scheme already exists for this version. Edit, approve or discard it first.',
                'DRAFT_EXISTS',
                409
            );
        }
    }

    private function lockDraft(Exam $exam, string $schemePublicId, int $lockVersion): MarkingSchemeVersion
    {
        $scheme = $this->findScheme($exam, $schemePublicId, lock: true);

        if (! $scheme->isDraft()) {
            throw new ApiException('Approved marking schemes cannot be changed. Create a new draft instead.', 'SCHEME_APPROVED', 409);
        }

        if ($scheme->lock_version !== $lockVersion) {
            throw new ApiException(
                'This marking scheme was changed by someone else. Reload it before saving.',
                'STALE_SCHEME',
                409
            );
        }

        $this->draftableVersion($exam, $scheme->exam_version_id);

        return $scheme;
    }

    private function findScheme(Exam $exam, string $publicId, bool $lock = false): MarkingSchemeVersion
    {
        $query = MarkingSchemeVersion::query()
            ->where('public_id', $publicId)
            ->whereIn('exam_version_id', ExamVersion::query()->where('exam_id', $exam->id)->select('id'));

        if ($lock) {
            $query->lockForUpdate();
        }

        return $query->first() ?? throw new ModelNotFoundException;
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    private function normalizeContent(array $input): array
    {
        $list = fn ($values) => array_values(array_filter(array_map(
            fn ($v) => is_string($v) ? trim($v) : '',
            is_array($values) ? $values : []
        ), fn ($v) => $v !== ''));

        $text = fn ($value) => is_string($value) && trim($value) !== '' ? trim($value) : null;

        return [
            'canonical_answer' => trim((string) ($input['canonical_answer'] ?? '')),
            'accepted_alternatives' => $list($input['accepted_alternatives'] ?? []),
            'allowed_marks' => array_values(array_map(fn ($m) => Decimal::canonical((string) $m), $input['allowed_marks'] ?? [])),
            'required_concepts' => $list($input['required_concepts'] ?? []),
            'semantic_instructions' => $text($input['semantic_instructions'] ?? null),
            'incorrect_guidance' => $text($input['incorrect_guidance'] ?? null),
            'explanation' => $text($input['explanation'] ?? null),
            'tutor_notes' => $text($input['tutor_notes'] ?? null),
            'criteria' => array_values(array_map(fn ($c) => [
                'code' => trim((string) $c['code']),
                'description' => trim((string) ($c['description'] ?? '')),
                'maximum_marks' => Decimal::canonical((string) $c['maximum_marks']),
                'required_concepts' => $list($c['required_concepts'] ?? []),
            ], $input['criteria'] ?? [])),
        ];
    }

    /**
     * @param  array<string, mixed>  $content
     */
    private function sameContent(ModelAnswer $answer, array $content): bool
    {
        $criteria = MarkingCriterion::query()->where('model_answer_id', $answer->id)->count();

        return $answer->canonical_answer === $content['canonical_answer']
            && array_values($answer->accepted_alternatives ?? []) === $content['accepted_alternatives']
            && array_map(fn ($m) => Decimal::canonical((string) $m), $answer->allowed_marks ?? []) === $content['allowed_marks']
            && array_values($answer->required_concepts ?? []) === $content['required_concepts']
            && $answer->semantic_instructions === $content['semantic_instructions']
            && $answer->incorrect_guidance === $content['incorrect_guidance']
            && $answer->explanation === $content['explanation']
            && $answer->tutor_notes === $content['tutor_notes']
            && $criteria === 0 && $content['criteria'] === [];
    }

    /**
     * @return array<string, mixed>
     */
    private function summary(MarkingSchemeVersion $scheme, ExamVersion $version, bool $selected, Exam $exam): array
    {
        return [
            'public_id' => $scheme->public_id,
            'version_no' => $scheme->version_no,
            'exam_version_no' => $version->version_no,
            'exam_version_current' => $version->id === $exam->current_version_id,
            'status' => $scheme->status,
            'source' => $scheme->source,
            // For AI drafts: which provider produced the suggestions ("fake" = test provider, never real AI).
            'ai_provider' => $scheme->source === 'ai_extraction'
                ? RubricExtraction::query()->where('marking_scheme_version_id', $scheme->id)->value('provider')
                : null,
            'selected' => $selected,
            'lock_version' => $scheme->lock_version,
            'approved_at' => $scheme->approved_at?->toIso8601String(),
            'content_hash' => $scheme->content_hash,
            'created_at' => $scheme->created_at?->toIso8601String(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function detail(Exam $exam, MarkingSchemeVersion $scheme): array
    {
        $version = ExamVersion::query()->findOrFail($scheme->exam_version_id);
        $answers = ModelAnswer::query()->with('criteria')->where('marking_scheme_version_id', $scheme->id)->get()->keyBy('exam_question_id');
        $selected = ExamRubricSelection::query()->where('exam_version_id', $version->id)->value('marking_scheme_version_id') === $scheme->id;
        $editable = $scheme->isDraft() && $exam->status === Exam::DRAFT && ! $version->isFrozen() && $version->id === $exam->current_version_id;

        return [
            ...$this->summary($scheme, $version, $selected, $exam),
            'editable' => $editable,
            'exam_maximum_marks' => Decimal::canonical($version->maximum_marks),
            'questions' => ExamQuestion::query()->where('exam_version_id', $version->id)->orderBy('display_order')->get()
                ->map(function (ExamQuestion $question) use ($answers): array {
                    $answer = $answers->get($question->id);

                    return [
                        'question' => ExamPresenter::question($question),
                        'answer' => $answer === null ? null : [
                            'canonical_answer' => $answer->canonical_answer,
                            'accepted_alternatives' => array_values($answer->accepted_alternatives ?? []),
                            'allowed_marks' => array_map(fn ($m) => Decimal::canonical((string) $m), $answer->allowed_marks ?? []),
                            'required_concepts' => array_values($answer->required_concepts ?? []),
                            'semantic_instructions' => $answer->semantic_instructions,
                            'incorrect_guidance' => $answer->incorrect_guidance,
                            'explanation' => $answer->explanation,
                            'tutor_notes' => $answer->tutor_notes,
                            'ai_suggested' => (bool) $answer->ai_suggested,
                            'ai_flags' => array_values($answer->ai_flags ?? []),
                            'criteria' => $answer->criteria->map(fn (MarkingCriterion $c) => [
                                'code' => $c->criterion_code,
                                'description' => $c->description,
                                'maximum_marks' => Decimal::canonical($c->maximum_marks),
                                'required_concepts' => array_values($c->required_concepts ?? []),
                            ])->values()->all(),
                        ],
                    ];
                })->values()->all(),
            'issues' => $this->validator->validate($scheme),
        ];
    }
}
