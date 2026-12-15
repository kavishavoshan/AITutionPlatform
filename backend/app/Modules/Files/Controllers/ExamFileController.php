<?php

namespace App\Modules\Files\Controllers;

use App\Modules\Examination\Requests\UploadExamFileRequest;
use App\Modules\Files\Services\ExamFileService;
use App\Support\Api\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\StreamedResponse;

final class ExamFileController
{
    public function __construct(private readonly ExamFileService $files) {}

    public function store(UploadExamFileRequest $request, string $tenantSlug, string $examPublicId): JsonResponse
    {
        return ApiResponse::created(
            $this->files->upload($examPublicId, $request->validated('purpose'), $request->file('file')),
            'File uploaded successfully.'
        )->header('Cache-Control', 'no-store');
    }

    public function destroy(string $tenantSlug, string $examPublicId, string $filePublicId): JsonResponse
    {
        $this->files->remove($examPublicId, $filePublicId);

        return ApiResponse::success(message: 'File removed successfully.')->header('Cache-Control', 'no-store');
    }

    public function download(Request $request, string $tenantSlug, string $examPublicId, string $filePublicId): StreamedResponse
    {
        return $this->files->download($examPublicId, $filePublicId, $request->query('disposition') === 'inline');
    }
}
