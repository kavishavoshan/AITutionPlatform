<?php

namespace App\Modules\Submission\Events;

use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Foundation\Events\Dispatchable;

/**
 * Raised after a submission revision is finalized and committed: the
 * handoff point for asynchronous AI marking (AIT-028/029). Carries only
 * identifiers; listeners must load the immutable manifest with
 * SubmissionManifest::forSubmission() and key their work on
 * (submission, manifest_hash) so duplicate deliveries are idempotent.
 * No listener is registered in AIT-027: nothing is queued or marked.
 */
final class SubmissionFinalized implements ShouldDispatchAfterCommit
{
    use Dispatchable;

    public function __construct(
        public readonly int $submissionId,
        public readonly int $tenantId,
        public readonly string $manifestHash,
    ) {}
}
