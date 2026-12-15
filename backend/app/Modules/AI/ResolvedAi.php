<?php

namespace App\Modules\AI;

use App\Modules\AI\Contracts\AiProvider;
use App\Support\SecretValue;

/**
 * The provider, model, credential and budget allowed for one tenant at
 * one moment. Never serialized or queued: jobs resolve it again at
 * execution time from the tenant id.
 */
final class ResolvedAi
{
    public function __construct(
        public readonly AiProvider $provider,
        public readonly string $modelCode,
        public readonly ?int $modelId,
        /** tenant | platform_research | none */
        public readonly string $credentialSource,
        public readonly ?int $credentialId,
        private readonly ?SecretValue $apiKey,
        /** ISO currency code, TOKENS, or null when no budget applies (test provider). */
        public readonly ?string $budgetUnit,
        public readonly ?string $monthlyBudgetLimit,
    ) {}

    public function apiKey(): ?SecretValue
    {
        return $this->apiKey;
    }

    public function providerName(): string
    {
        return $this->provider->name();
    }

    /**
     * @return array<string, mixed>
     */
    public function __serialize(): array
    {
        throw new \LogicException('Resolved AI configuration cannot be serialized.');
    }
}
