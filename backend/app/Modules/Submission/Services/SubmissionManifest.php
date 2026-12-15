<?php

namespace App\Modules\Submission\Services;

use App\Models\ExamVersion;
use App\Models\MarkingSchemeVersion;
use App\Models\StoredFile;
use App\Models\Student;
use App\Models\Submission;
use App\Models\SubmissionFile;
use App\Models\SubmissionPage;
use App\Models\Tenant;
use App\Modules\MarkingScheme\Services\MarkingSchemeHasher;
use Illuminate\Support\Collection;

/**
 * Immutable marking input of a finalized submission revision: the contract
 * between AIT-027 and the AI marking pipeline (AIT-028/029).
 *
 * manifest_hash = SHA-256 over the canonical JSON of: tenant, submission,
 * attempt, student, examination version, approved marking scheme and its
 * content hash, and the ordered files (SHA-256, MIME, size, pages) and
 * pages. It is stored at finalization; a marking job must recompute it,
 * refuse to run on a mismatch, and use (submission public id, manifest hash,
 * stage) as its idempotency key.
 */
final class SubmissionManifest
{
    /**
     * @param  Collection<int, SubmissionFile>  $links  ordered, with file loaded
     * @param  list<array{page_number: int, file_public_id: string, source_page_number: int}>  $pages
     * @return array<string, mixed>
     */
    public static function canonical(Submission $submission, Collection $links, array $pages, string $rubricHash): array
    {
        return [
            'tenant' => Tenant::query()->whereKey($submission->tenant_id)->value('public_id'),
            'submission' => $submission->public_id,
            'attempt_no' => $submission->attempt_no,
            'student' => Student::query()->withoutGlobalScopes()->whereKey($submission->student_id)->value('public_id'),
            'exam_version' => ExamVersion::query()->withoutGlobalScopes()->whereKey($submission->exam_version_id)->value('public_id'),
            'marking_scheme' => MarkingSchemeVersion::query()->withoutGlobalScopes()->whereKey($submission->marking_scheme_version_id)->value('public_id'),
            'rubric_hash' => $rubricHash,
            'files' => $links->values()->map(fn (SubmissionFile $link, int $index) => [
                'order' => $index + 1,
                'file' => $link->file->public_id,
                'sha256' => $link->file->sha256,
                'mime' => $link->file->mime,
                'size_bytes' => (int) $link->file->size_bytes,
                'page_count' => (int) $link->file->page_count,
            ])->all(),
            'pages' => $pages,
        ];
    }

    /**
     * @param  array<string, mixed>  $canonical
     */
    public static function hash(array $canonical): string
    {
        return hash('sha256', json_encode($canonical, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
    }

    private function rubricValid(Submission $submission): bool
    {
        $scheme = MarkingSchemeVersion::query()->whereKey($submission->marking_scheme_version_id)->first();

        return $scheme !== null
            && $scheme->status !== MarkingSchemeVersion::DRAFT
            && is_string($scheme->content_hash)
            && hash_equals((string) $submission->rubric_hash, $scheme->content_hash)
            && hash_equals($scheme->content_hash, app(MarkingSchemeHasher::class)->hash($scheme));
    }

    /**
     * The handoff contract for a finalized submission (tenant context
     * required). Includes internal ids for the pipeline and verifies the
     * stored manifest hash.
     *
     * @return array<string, mixed>
     */
    public function forSubmission(Submission $submission): array
    {
        if ($submission->isDraft()) {
            throw new \LogicException('Only finalized submissions have a manifest.');
        }

        $links = SubmissionFile::query()->with('file')->where('submission_id', $submission->id)->orderBy('display_order')->get();
        $fileIds = $links->mapWithKeys(fn (SubmissionFile $link) => [$link->id => $link->file->public_id]);
        $pages = SubmissionPage::query()->where('submission_id', $submission->id)->orderBy('page_number')->get()
            ->map(fn (SubmissionPage $page) => [
                'page_number' => $page->page_number,
                'file_public_id' => $fileIds[$page->submission_file_id],
                'source_page_number' => $page->source_page_number,
            ])->all();

        $canonical = self::canonical($submission, $links, $pages, (string) $submission->rubric_hash);
        $hash = self::hash($canonical);

        return [
            ...$canonical,
            'manifest_hash' => $submission->manifest_hash,
            'manifest_valid' => hash_equals((string) $submission->manifest_hash, $hash),
            // The approved scheme must still hash to the value frozen at finalization.
            'rubric_valid' => $this->rubricValid($submission),
            'submitted_at' => $submission->submitted_at?->toIso8601String(),
            'internal' => [
                'tenant_id' => $submission->tenant_id,
                'submission_id' => $submission->id,
                'student_id' => $submission->student_id,
                'exam_version_id' => $submission->exam_version_id,
                'marking_scheme_version_id' => $submission->marking_scheme_version_id,
                'stored_file_ids' => $links->map(fn (SubmissionFile $link) => $link->file_id)->values()->all(),
            ],
            'all_files_usable' => $links->every(fn (SubmissionFile $link) => $link->file instanceof StoredFile && $link->file->isUsable()),
        ];
    }
}
