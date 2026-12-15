<?php

namespace App\Modules\AI;

use App\Support\SecretValue;

/**
 * Provider-neutral request. $documents are sent as inline binary parts and
 * are untrusted data; $systemInstruction carries the only instructions.
 * $apiKey is the tenant credential resolved at execution time; it is a
 * SecretValue (redacted, not serializable) and is only placed in a header.
 */
final class AiRequest
{
    /**
     * @param  list<array{mime: string, bytes: string}>  $documents
     * @param  array<string, mixed>  $responseSchema
     */
    public function __construct(
        public readonly string $model,
        public readonly string $systemInstruction,
        public readonly string $text,
        public readonly array $documents,
        public readonly array $responseSchema,
        public readonly int $maxOutputTokens,
        public readonly ?SecretValue $apiKey = null,
    ) {}

    public function withApiKey(?SecretValue $apiKey): self
    {
        return new self($this->model, $this->systemInstruction, $this->text, $this->documents, $this->responseSchema, $this->maxOutputTokens, $apiKey);
    }
}
