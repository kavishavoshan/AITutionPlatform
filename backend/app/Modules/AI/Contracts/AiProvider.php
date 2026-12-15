<?php

namespace App\Modules\AI\Contracts;

use App\Modules\AI\AiRequest;
use App\Modules\AI\AiResult;

/**
 * A generative AI provider returning structured JSON text.
 *
 * Providers are chosen per tenant by AiProviderResolver, which also decides
 * whether a call is allowed at all (credential, model, budget, environment).
 * Implementations must enforce timeouts, never log credentials or document
 * content, and throw App\Modules\AI\Exceptions\AiException subclasses.
 */
interface AiProvider
{
    public function name(): string;

    /** Whether calls cost money (budget reservation required). */
    public function paid(): bool;

    public function generateJson(AiRequest $request): AiResult;
}
