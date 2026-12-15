<?php

namespace App\Modules\MarkingScheme\Services;

use App\Models\ExamFile;
use App\Models\ExamQuestion;
use App\Models\ExamVersion;
use App\Models\MarkingCriterion;
use App\Models\MarkingSchemeVersion;
use App\Models\ModelAnswer;
use App\Models\StoredFile;
use App\Support\Decimal;

/**
 * SHA-256 over a canonical serialization of everything a result depends on:
 * questions (code, text, instructions, order) and marks, the version's
 * total and instructions, model answers, alternatives, allowed marks,
 * concepts, criteria, guidance and the hashes of the source files. Recorded at
 * approval; future marking evidence stores it so results can be traced to
 * the exact rubric.
 */
final class MarkingSchemeHasher
{
    public function hash(MarkingSchemeVersion $scheme): string
    {
        $version = ExamVersion::query()->findOrFail($scheme->exam_version_id);
        $answers = ModelAnswer::query()->where('marking_scheme_version_id', $scheme->id)->get()->keyBy('exam_question_id');

        $questions = ExamQuestion::query()->where('exam_version_id', $version->id)->orderBy('display_order')->get()
            ->map(function (ExamQuestion $question) use ($answers): array {
                $answer = $answers->get($question->id);

                return [
                    'code' => $question->question_code,
                    'maximum_marks' => Decimal::canonical($question->maximum_marks),
                    'question_text' => $question->question_text,
                    'instructions' => $question->instructions,
                    'answer' => $answer === null ? null : [
                        'canonical_answer' => $answer->canonical_answer,
                        'accepted_alternatives' => array_values($answer->accepted_alternatives ?? []),
                        'allowed_marks' => array_map(fn ($m) => Decimal::canonical((string) $m), $answer->allowed_marks ?? []),
                        'required_concepts' => array_values($answer->required_concepts ?? []),
                        'semantic_instructions' => $answer->semantic_instructions,
                        'incorrect_guidance' => $answer->incorrect_guidance,
                        'explanation' => $answer->explanation,
                        'criteria' => MarkingCriterion::query()->where('model_answer_id', $answer->id)->orderBy('display_order')->get()
                            ->map(fn (MarkingCriterion $c) => [
                                'code' => $c->criterion_code,
                                'description' => $c->description,
                                'maximum_marks' => Decimal::canonical($c->maximum_marks),
                                'required_concepts' => array_values($c->required_concepts ?? []),
                            ])->all(),
                    ],
                ];
            })->all();

        $files = StoredFile::query()
            ->whereIn('id', ExamFile::query()->where('exam_version_id', $version->id)->pluck('file_id'))
            ->orderBy('sha256')
            ->pluck('sha256')
            ->all();

        $canonical = json_encode([
            'exam_version' => $version->public_id,
            'maximum_marks' => Decimal::canonical($version->maximum_marks),
            'instructions' => $version->instructions,
            'questions' => $questions,
            'files' => $files,
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);

        return hash('sha256', $canonical);
    }
}
