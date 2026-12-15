<?php

namespace App\Modules\MarkingScheme\Services;

use App\Models\ExamVersion;
use App\Models\MarkingCriterion;
use App\Models\MarkingSchemeVersion;
use App\Models\ModelAnswer;
use App\Modules\Tenant\Services\TenantContext;

/**
 * Creates draft marking schemes from existing ones and removes draft content
 * of deleted questions. Approved schemes are only ever read here.
 */
final class MarkingSchemeCopier
{
    public function __construct(
        private readonly TenantContext $context,
    ) {}

    public function nextVersionNo(ExamVersion $version): int
    {
        return (int) MarkingSchemeVersion::query()->where('exam_version_id', $version->id)->max('version_no') + 1;
    }

    public function newDraft(ExamVersion $version, string $source): MarkingSchemeVersion
    {
        $scheme = new MarkingSchemeVersion;
        $scheme->forceFill([
            'exam_version_id' => $version->id,
            'version_no' => $this->nextVersionNo($version),
            'status' => MarkingSchemeVersion::DRAFT,
            'source' => $source,
            'lock_version' => 1,
            'created_by_membership_id' => $this->context->membership()->getKey(),
        ])->save();

        return $scheme;
    }

    /**
     * Copies a scheme into another examination version as a new draft.
     * $questionMap maps source question ids to target question ids;
     * questions without a mapping are skipped.
     *
     * @param  array<int, int>  $questionMap
     */
    public function copyToVersion(MarkingSchemeVersion $source, ExamVersion $target, array $questionMap): MarkingSchemeVersion
    {
        $draft = $this->newDraft($target, 'copy');
        $this->copyContent($source, $draft, $questionMap);

        return $draft;
    }

    /**
     * @param  array<int, int>|null  $questionMap  null keeps the same questions
     */
    public function copyContent(MarkingSchemeVersion $source, MarkingSchemeVersion $draft, ?array $questionMap = null): void
    {
        foreach (ModelAnswer::query()->where('marking_scheme_version_id', $source->id)->get() as $answer) {
            $questionId = $questionMap === null ? $answer->exam_question_id : ($questionMap[$answer->exam_question_id] ?? null);

            if ($questionId === null) {
                continue;
            }

            $copy = new ModelAnswer;
            $copy->forceFill([
                ...$answer->only([
                    'canonical_answer', 'accepted_alternatives', 'allowed_marks', 'required_concepts',
                    'semantic_instructions', 'incorrect_guidance', 'explanation', 'tutor_notes',
                ]),
                'marking_scheme_version_id' => $draft->id,
                'exam_version_id' => $draft->exam_version_id,
                'exam_question_id' => $questionId,
                'ai_suggested' => false,
                'ai_flags' => null,
            ])->save();

            foreach (MarkingCriterion::query()->where('model_answer_id', $answer->id)->get() as $criterion) {
                $criterionCopy = new MarkingCriterion;
                $criterionCopy->forceFill([
                    ...$criterion->only(['criterion_code', 'display_order', 'description', 'maximum_marks', 'required_concepts']),
                    'model_answer_id' => $copy->id,
                ])->save();
            }
        }
    }

    /**
     * Removes content for deleted questions from draft schemes of a version.
     *
     * @param  list<int>  $questionIds
     */
    public function forgetQuestions(ExamVersion $version, array $questionIds): void
    {
        $answers = ModelAnswer::query()
            ->where('exam_version_id', $version->id)
            ->whereIn('exam_question_id', $questionIds)
            ->whereIn('marking_scheme_version_id', MarkingSchemeVersion::query()
                ->where('exam_version_id', $version->id)
                ->where('status', MarkingSchemeVersion::DRAFT)
                ->select('id'))
            ->get();

        foreach ($answers as $answer) {
            MarkingCriterion::query()->where('model_answer_id', $answer->id)->get()->each->delete();
            $answer->delete();
        }
    }
}
