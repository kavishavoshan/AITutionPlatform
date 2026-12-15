<?php

namespace App\Modules\AI;

/**
 * Provider answer plus reported usage. Token counts are null when the
 * provider did not report them (unknown, not zero). outputTokens excludes
 * thinking tokens, which are reported separately.
 */
final class AiResult
{
    public function __construct(
        public readonly string $text,
        public readonly ?string $modelVersion,
        public readonly ?int $inputTokens,
        public readonly ?int $outputTokens,
        public readonly ?int $totalTokens,
        public readonly int $durationMs,
        public readonly ?string $finishReason,
        public readonly ?int $thinkingTokens = null,
    ) {}
}
