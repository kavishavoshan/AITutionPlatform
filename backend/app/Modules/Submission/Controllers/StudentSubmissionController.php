<?php

namespace App\Modules\Submission\Controllers;

use App\Modules\Submission\Requests\FinalizeSubmissionRequest;
use App\Modules\Submission\Requests\ReorderAnswerFilesRequest;
use App\Modules\Submission\Requests\UploadAnswerFileRequest;
use App\Modules\Submission\Services\SubmissionService;
use App\Support\Api\ApiResponse;
use App\Support\Api\Pagination;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\StreamedResponse;

final class StudentSubmissionController
{
    public function __construct(private readonly SubmissionService $submissions) {}

    public function index(Request $request): JsonResponse
    {
        $validated = $request->validate(Pagination::rules());
        $paginator = $this->submissions->history(Pagination::page($validated), Pagination::perPage($validated));

        return ApiResponse::paginated($paginator, $paginator->items(), 'Submissions retrieved successfully.')->header('Cache-Control', 'no-store');
    }

    public function start(string $tenantSlug, string $examPublicId): JsonResponse
    {
        $result = $this->submissions->start($examPublicId);
        $response = $result['created']
            ? ApiResponse::created($result['submission'], 'Draft submission created.')
            : ApiResponse::success(data: $result['submission'], message: 'Existing draft returned.');

        return $response->header('Cache-Control', 'no-store');
    }

    public function show(string $tenantSlug, string $submissionPublicId): JsonResponse
    {
        return ApiResponse::success(data: $this->submissions->show($submissionPublicId))->header('Cache-Control', 'no-store');
    }

    public function upload(UploadAnswerFileRequest $request, string $tenantSlug, string $submissionPublicId): JsonResponse
    {
        return ApiResponse::created($this->submissions->upload($submissionPublicId, $request->file('file')), 'File uploaded; it is being checked.')
            ->header('Cache-Control', 'no-store');
    }

    public function removeFile(string $tenantSlug, string $submissionPublicId, string $filePublicId): JsonResponse
    {
        return ApiResponse::success(data: $this->submissions->removeFile($submissionPublicId, $filePublicId), message: 'File removed.')
            ->header('Cache-Control', 'no-store');
    }

    public function reorder(ReorderAnswerFilesRequest $request, string $tenantSlug, string $submissionPublicId): JsonResponse
    {
        return ApiResponse::success(
            data: $this->submissions->reorder($submissionPublicId, $request->validated('files'), (int) $request->validated('lock_version')),
            message: 'Page order saved.'
        )->header('Cache-Control', 'no-store');
    }

    public function finalize(FinalizeSubmissionRequest $request, string $tenantSlug, string $submissionPublicId): JsonResponse
    {
        $result = $this->submissions->finalize($submissionPublicId, (int) $request->validated('lock_version'));

        return ApiResponse::success(
            data: [...$result['submission'], 'already_submitted' => $result['already_submitted']],
            message: $result['already_submitted'] ? 'This submission was already submitted.' : 'Submission received.'
        )->header('Cache-Control', 'no-store');
    }

    public function discard(string $tenantSlug, string $submissionPublicId): JsonResponse
    {
        $this->submissions->discard($submissionPublicId);

        return ApiResponse::success(message: 'Draft discarded.')->header('Cache-Control', 'no-store');
    }

    public function download(Request $request, string $tenantSlug, string $submissionPublicId, string $filePublicId): StreamedResponse
    {
        return $this->submissions->download($submissionPublicId, $filePublicId, $request->query('disposition') === 'inline');
    }
}
