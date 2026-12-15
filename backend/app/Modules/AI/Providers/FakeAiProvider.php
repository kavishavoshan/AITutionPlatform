<?php

namespace App\Modules\AI\Providers;

use App\Modules\AI\AiRequest;
use App\Modules\AI\AiResult;
use App\Modules\AI\Contracts\AiProvider;
use Closure;
use Throwable;

/**
 * Provider that never calls an external service (tests and authorized
 * local development only).
 *
 * AiProviderResolver refuses it unless the environment is local or testing
 * and AI_FAKE_PROVIDER_ALLOWED=true. Extractions it serves are recorded with
 * provider "fake" and model "fake-model" and are labelled as test results in
 * the interface. Tests queue responses (JSON text) or exceptions; with
 * nothing queued it returns an empty extraction, so it never fabricates
 * suggestions on its own: every question is reported as not extracted.
 */
final class FakeAiProvider implements AiProvider
{
    /** @var list<string|Throwable|Closure> */
    private array $queue = [];

    /** @var list<AiRequest> */
    public array $requests = [];

    public function name(): string
    {
        return 'fake';
    }

    public function paid(): bool
    {
        return false;
    }

    /** A Closure runs during the call (simulating concurrent changes) and returns the response text. */
    public function queue(string|Throwable|Closure ...$responses): self
    {
        array_push($this->queue, ...$responses);

        return $this;
    }

    public function generateJson(AiRequest $request): AiResult
    {
        $this->requests[] = $request;
        $next = array_shift($this->queue) ?? '{"questions":[],"unmatched_content":[]}';

        if ($next instanceof Closure) {
            $next = $next($request);
        }

        if ($next instanceof Throwable) {
            throw $next;
        }

        return new AiResult($next, 'fake-model', 100, 50, 150, 1, 'STOP', 0);
    }
}
