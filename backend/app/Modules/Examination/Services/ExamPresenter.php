<?php

namespace App\Modules\Examination\Services;

use App\Models\Exam;
use App\Models\ExamFile;
use App\Models\ExamQuestion;
use App\Models\ExamRubricSelection;
use App\Models\ExamVersion;
use App\Models\MarkingSchemeVersion;
use App\Models\StoredFile;
use App\Modules\Classroom\Services\ClassroomPresenter;
use App\Modules\Tenant\Services\TenantContext;
use App\Support\Decimal;
use Illuminate\Support\Carbon;

/**
 * Response shapes for examinations. Storage disks, object keys and internal
 * numeric identifiers are never exposed.
 */
final class ExamPresenter
{
    public function __construct(
        private readonly TenantContext $context,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function summary(Exam $exam): array
    {
        $version = $exam->currentVersion;

        return [
            'public_id' => $exam->public_id,
            'title' => $exam->title,
            'status' => $exam->status,
            'class' => ClassroomPresenter::classSummary($exam->classroom),
            'version_no' => $version?->version_no,
            'maximum_marks' => $version === null ? null : Decimal::canonical($version->maximum_marks),
            ...$this->schedule($exam),
            'created_at' => $exam->created_at?->toIso8601String(),
        ];
    }

    /**
     * @param  list<array{code: string, passed: bool, message: string}>  $readiness
     * @return array<string, mixed>
     */
    public function detail(Exam $exam, array $readiness): array
    {
        $exam->loadMissing(['classroom.subject', 'classroom.tutorMembership.tutorProfile', 'classroom.tutorMembership.user']);
        $version = ExamVersion::query()->findOrFail($exam->current_version_id);
        $questions = ExamQuestion::query()->where('exam_version_id', $version->id)->orderBy('display_order')->get();
        $selection = ExamRubricSelection::query()->where('exam_version_id', $version->id)->first();
        $schemesForVersion = MarkingSchemeVersion::query()->where('exam_version_id', $version->id)->get();
        $approved = $schemesForVersion->contains(fn ($s) => $s->status !== MarkingSchemeVersion::DRAFT);

        return [
            ...$this->summary($exam->setRelation('currentVersion', $version)),
            'description' => $exam->description,
            'ready_at' => $exam->ready_at?->toIso8601String(),
            'published_at' => $exam->published_at?->toIso8601String(),
            'closed_at' => $exam->closed_at?->toIso8601String(),
            'archived_at' => $exam->archived_at?->toIso8601String(),
            'current_version' => [
                'public_id' => $version->public_id,
                'version_no' => $version->version_no,
                'instructions' => $version->instructions,
                'maximum_marks' => Decimal::canonical($version->maximum_marks),
                'question_total' => Decimal::sum($questions->map(fn ($q) => Decimal::canonical($q->maximum_marks))),
                'frozen_at' => $version->frozen_at?->toIso8601String(),
                'editable' => $exam->status === Exam::DRAFT && ! $version->isFrozen() && ! $approved,
                'questions' => $questions->map(fn (ExamQuestion $q) => self::question($q))->values()->all(),
                'files' => $this->files($version),
                'selected_marking_scheme' => $selection === null ? null
                    : $schemesForVersion->firstWhere('id', $selection->marking_scheme_version_id)?->public_id,
            ],
            'versions' => ExamVersion::query()->where('exam_id', $exam->id)->orderBy('version_no')->get()
                ->map(fn (ExamVersion $v) => [
                    'public_id' => $v->public_id,
                    'version_no' => $v->version_no,
                    'frozen_at' => $v->frozen_at?->toIso8601String(),
                    'current' => $v->id === $version->id,
                ])->all(),
            'readiness' => $readiness,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public static function question(ExamQuestion $question): array
    {
        return [
            'public_id' => $question->public_id,
            'question_code' => $question->question_code,
            'display_order' => $question->display_order,
            'question_text' => $question->question_text,
            'instructions' => $question->instructions,
            'maximum_marks' => Decimal::canonical($question->maximum_marks),
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function files(ExamVersion $version): array
    {
        return ExamFile::query()
            ->with('file')
            ->where('exam_version_id', $version->id)
            ->orderBy('purpose')
            ->orderBy('display_order')
            ->get()
            ->map(fn (ExamFile $file) => self::file($file->file, $file->purpose))
            ->values()
            ->all();
    }

    /**
     * @return array<string, mixed>
     */
    public static function file(StoredFile $file, string $purpose): array
    {
        return [
            'public_id' => $file->public_id,
            'purpose' => $purpose,
            'original_name' => $file->original_name,
            'mime' => $file->mime,
            'size_bytes' => $file->size_bytes,
            'page_count' => $file->page_count,
            'sha256' => $file->sha256,
            // ready | pending (being inspected and scanned) | rejected.
            'status' => $file->status,
            'validation_status' => $file->validation_status,
            // clean | infected | failed | pending | not_scanned (development bypass, never "clean").
            'scan_status' => $file->scan_status,
            'scanner' => $file->scanner,
            'rejection_code' => $file->status === StoredFile::STATUS_READY ? null : $file->rejection_code,
            // False for unscanned files outside local/testing (treated as unavailable).
            'usable' => $file->isUsable(),
            'inspected_at' => $file->inspected_at?->toIso8601String(),
            'uploaded_at' => $file->created_at?->toIso8601String(),
        ];
    }

    /**
     * UTC instants plus tenant-local wall-clock values for forms.
     *
     * @return array<string, mixed>
     */
    private function schedule(Exam $exam): array
    {
        $timezone = $this->context->tenant()->timezone ?: 'UTC';
        $local = fn ($value) => $value === null ? null : Carbon::instance($value)->setTimezone($timezone)->format('Y-m-d\TH:i');

        return [
            'timezone' => $timezone,
            'opens_at' => $exam->opens_at?->toIso8601String(),
            'closes_at' => $exam->closes_at?->toIso8601String(),
            'opens_at_local' => $local($exam->opens_at),
            'closes_at_local' => $local($exam->closes_at),
        ];
    }
}
