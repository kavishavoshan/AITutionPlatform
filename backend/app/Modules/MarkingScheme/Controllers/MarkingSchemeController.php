<?php

namespace App\Modules\MarkingScheme\Controllers;

use App\Modules\AI\RubricExtraction\ExtractionService;
use App\Modules\MarkingScheme\Requests\CreateMarkingSchemeRequest;
use App\Modules\MarkingScheme\Requests\LockVersionRequest;
use App\Modules\MarkingScheme\Requests\SaveMarkingSchemeRequest;
use App\Modules\MarkingScheme\Services\MarkingSchemeService;
use App\Support\Api\ApiResponse;
use Illuminate\Http\JsonResponse;

final class MarkingSchemeController
{
    public function __construct(
        private readonly MarkingSchemeService $schemes,
        private readonly ExtractionService $extractions,
    ) {}

    public function index(string $tenantSlug, string $examPublicId): JsonResponse
    {
        return $this->respond($this->schemes->list($examPublicId));
    }

    public function store(CreateMarkingSchemeRequest $request, string $tenantSlug, string $examPublicId): JsonResponse
    {
        return ApiResponse::created($this->schemes->create($examPublicId, $request->validated('based_on')), 'Draft marking scheme created.')
            ->header('Cache-Control', 'no-store');
    }

    public function show(string $tenantSlug, string $examPublicId, string $schemePublicId): JsonResponse
    {
        return $this->respond($this->schemes->show($examPublicId, $schemePublicId));
    }

    public function update(SaveMarkingSchemeRequest $request, string $tenantSlug, string $examPublicId, string $schemePublicId): JsonResponse
    {
        return $this->respond(
            $this->schemes->save($examPublicId, $schemePublicId, (int) $request->validated('lock_version'), $request->validated('answers')),
            'Marking scheme saved.'
        );
    }

    public function approve(LockVersionRequest $request, string $tenantSlug, string $examPublicId, string $schemePublicId): JsonResponse
    {
        return $this->respond(
            $this->schemes->approve($examPublicId, $schemePublicId, (int) $request->validated('lock_version')),
            'Marking scheme approved.'
        );
    }

    public function destroy(string $tenantSlug, string $examPublicId, string $schemePublicId): JsonResponse
    {
        $this->schemes->discard($examPublicId, $schemePublicId);

        return ApiResponse::success(message: 'Draft marking scheme discarded.')->header('Cache-Control', 'no-store');
    }

    public function extractions(string $tenantSlug, string $examPublicId): JsonResponse
    {
        return $this->respond($this->extractions->list($examPublicId));
    }

    public function requestExtraction(string $tenantSlug, string $examPublicId): JsonResponse
    {
        $result = $this->extractions->request($examPublicId);

        // 202 for a new request; 200 when an in-flight request is returned.
        return ApiResponse::success(
            data: $result['extraction'],
            message: $result['created'] ? 'Extraction requested.' : 'An extraction is already in progress.',
            status: $result['created'] ? 202 : 200
        )->header('Cache-Control', 'no-store');
    }

    public function extraction(string $tenantSlug, string $examPublicId, string $extractionPublicId): JsonResponse
    {
        return $this->respond($this->extractions->show($examPublicId, $extractionPublicId));
    }

    /**
     * @param  array<mixed>  $data
     */
    private function respond(array $data, string $message = 'Request completed successfully.'): JsonResponse
    {
        return ApiResponse::success(data: $data, message: $message)->header('Cache-Control', 'no-store');
    }
}
