<?php

namespace App\Modules\AI;

use App\Exceptions\ApiException;
use App\Models\AiModel;
use App\Models\AiPriceVersion;
use App\Models\TenantAiCredential;
use App\Models\TenantAiSetting;
use App\Modules\AI\Providers\FakeAiProvider;
use App\Modules\AI\Providers\GeminiProvider;
use App\Support\SecretValue;
use Illuminate\Contracts\Encryption\DecryptException;

/**
 * Decides, for one tenant, whether an AI call may be made and with what
 * (AIT-025). Called when a request is accepted AND again inside the job
 * immediately before the provider call, so configuration, credential and
 * budget changes take effect at once. Every query is bound to the tenant id.
 *
 * Fail closed, never silently substitute:
 * - "fake" only in local/testing with AI_FAKE_PROVIDER_ALLOWED=true;
 * - Gemini needs the tenant's enabled settings, an approved model (catalog
 *   AND allow-list), the tenant's own active credential, and a monthly
 *   budget; a monetary budget also needs a configured price version;
 * - the platform GEMINI_API_KEY replaces a missing tenant credential only
 *   when AI_ALLOW_PLATFORM_KEY=true outside production (local research).
 */
final class AiProviderResolver
{
    public function resolve(int $tenantId): ResolvedAi
    {
        return match ((string) config('ai.provider')) {
            'fake' => $this->fake(),
            'gemini' => $this->gemini($tenantId),
            default => throw $this->unavailable('AI assistance is not available in this environment.', 'AI_PROVIDER_NOT_PERMITTED', 503),
        };
    }

    private function fake(): ResolvedAi
    {
        if (! app()->environment(['local', 'testing']) || ! config('ai.fake.allowed')) {
            throw $this->unavailable('AI assistance is not available in this environment.', 'AI_PROVIDER_NOT_PERMITTED', 503);
        }

        return new ResolvedAi(app(FakeAiProvider::class), 'fake-model', null, 'none', null, null, null, null);
    }

    private function gemini(int $tenantId): ResolvedAi
    {
        $settings = TenantAiSetting::query()->withoutGlobalScopes()
            ->where('tenant_id', $tenantId)
            ->where('provider', 'gemini')
            ->first();

        if ($settings === null) {
            throw $this->unavailable('AI assistance has not been set up for this tuition business. Ask the owner to configure it.', 'AI_NOT_CONFIGURED');
        }

        if (! $settings->enabled) {
            throw $this->unavailable('AI assistance is turned off for this tuition business.', 'AI_DISABLED');
        }

        $model = $settings->primary_model_id === null ? null : AiModel::query()->find($settings->primary_model_id);

        if ($model === null || $model->provider !== 'gemini' || ! $model->isApproved()) {
            throw $this->unavailable('The selected AI model is not available. Ask the owner to choose another.', 'AI_MODEL_NOT_ALLOWED');
        }

        [$source, $credentialId, $key] = $this->credential($tenantId, $settings);

        if ($settings->monthly_budget_limit === null || $settings->budget_unit === null) {
            throw $this->unavailable('Set a monthly AI budget before using AI assistance.', 'AI_BUDGET_NOT_CONFIGURED');
        }

        if ($settings->budget_unit !== TenantAiSetting::BUDGET_TOKENS
            && AiPriceVersion::current($model->id, $settings->budget_unit) === null) {
            throw $this->unavailable('No price is configured for this model and currency. Use a token budget or ask the platform operator to add a price.', 'AI_PRICING_MISSING');
        }

        return new ResolvedAi(
            app(GeminiProvider::class),
            $model->model_code,
            $model->id,
            $source,
            $credentialId,
            $key,
            $settings->budget_unit,
            (string) $settings->monthly_budget_limit,
        );
    }

    /**
     * @return array{0: string, 1: ?int, 2: SecretValue}
     */
    private function credential(int $tenantId, TenantAiSetting $settings): array
    {
        if ($settings->active_credential_id !== null) {
            $credential = TenantAiCredential::query()->withoutGlobalScopes()
                ->where('tenant_id', $tenantId)
                ->whereKey($settings->active_credential_id)
                ->where('provider', 'gemini')
                ->where('status', TenantAiCredential::ACTIVE)
                ->first();

            if ($credential !== null) {
                try {
                    $secret = $credential->secret();
                } catch (DecryptException) {
                    // Encrypted with a key no longer configured: treat as missing, never guess.
                    throw $this->unavailable('The saved AI key cannot be used. Ask the owner to enter it again.', 'AI_CREDENTIAL_INVALID');
                }

                if (! $secret->isEmpty()) {
                    return ['tenant', $credential->id, $secret];
                }
            }
        }

        $platformKey = config('ai.gemini.api_key');

        if (config('ai.gemini.allow_platform_key') && ! app()->environment('production')
            && is_string($platformKey) && $platformKey !== '') {
            return ['platform_research', null, new SecretValue($platformKey)];
        }

        throw $this->unavailable('No AI key is saved for this tuition business. Ask the owner to add one.', 'AI_CREDENTIAL_MISSING');
    }

    private function unavailable(string $message, string $code, int $status = 409): ApiException
    {
        return new ApiException($message, $code, $status);
    }
}
