<?php

namespace App\Modules\AI\Settings;

use App\Exceptions\ApiException;
use App\Models\AiModel;
use App\Models\TenantAiCredential;
use App\Models\TenantAiSetting;
use App\Modules\AI\AiProviderResolver;
use App\Modules\AI\Usage\AiBudget;
use App\Modules\Tenant\Services\ActorAuthorization;
use App\Modules\Tenant\Services\TenantContext;
use App\Support\Audit\AuditLogger;
use App\Support\SecretValue;
use Illuminate\Support\Facades\DB;

/**
 * Tenant AI configuration and credentials (owner only: ai_credentials.manage).
 *
 * - Credentials are encrypted at rest (TenantAiCredential, encrypted cast)
 *   and never returned: responses carry only "configured", the last four
 *   characters, status and dates. Replacing a key revokes the previous one;
 *   removing a key revokes it and disables use at once (the job resolves the
 *   configuration again before its first and every retried provider call,
 *   and budget reservations read the current limit under a lock).
 * - The model is chosen from approved catalog entries only.
 * - Audit records contain credential identifiers, never values.
 * - Mutations take the tenant lock and re-check the actor (lock order:
 *   tenant -> actor -> settings), and use lock_version for settings edits.
 */
final class AiSettingsService
{
    public function __construct(
        private readonly TenantContext $context,
        private readonly ActorAuthorization $actor,
        private readonly AuditLogger $audit,
        private readonly AiBudget $budget,
        private readonly AiProviderResolver $resolver,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function show(): array
    {
        return $this->present($this->settings(lock: false));
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function update(array $input): array
    {
        $settings = DB::transaction(function () use ($input): TenantAiSetting {
            $this->actor->lockTenantAndAssert('ai_credentials.manage');
            $settings = $this->settings(lock: true);

            if ((int) $input['lock_version'] !== (int) $settings->lock_version) {
                throw new ApiException('These settings were changed by someone else. Reload and try again.', 'STALE_SETTINGS', 409);
            }

            $before = $this->auditable($settings);

            if (array_key_exists('enabled', $input)) {
                $settings->enabled = (bool) $input['enabled'];
            }

            if (array_key_exists('model_code', $input)) {
                $settings->primary_model_id = $input['model_code'] === null ? null : $this->approvedModel((string) $input['model_code'])->id;
            }

            if (array_key_exists('budget_unit', $input) || array_key_exists('monthly_budget_limit', $input)) {
                $unit = array_key_exists('budget_unit', $input) ? $input['budget_unit'] : $settings->budget_unit;
                $limit = array_key_exists('monthly_budget_limit', $input) ? $input['monthly_budget_limit'] : $settings->monthly_budget_limit;

                if (($unit === null) !== ($limit === null)) {
                    throw new ApiException('Set both the budget unit and the monthly limit, or neither.', 'VALIDATION_ERROR', 422, ['monthly_budget_limit' => ['Set both the budget unit and the monthly limit, or neither.']]);
                }

                $settings->budget_unit = $unit;
                $settings->monthly_budget_limit = $limit;
            }

            $settings->lock_version = (int) $settings->lock_version + 1;
            $settings->save();

            $this->audit->record('ai.settings_updated', 'tenant', $this->context->publicId(),
                AuditLogger::changedFields($before, $this->auditable($settings)));

            return $settings;
        });

        return $this->present($settings);
    }

    /**
     * @return array<string, mixed>
     */
    public function replaceCredential(#[\SensitiveParameter] string $apiKey): array
    {
        $secret = new SecretValue($apiKey);
        unset($apiKey);

        $settings = DB::transaction(function () use ($secret): TenantAiSetting {
            $this->actor->lockTenantAndAssert('ai_credentials.manage');
            $settings = $this->settings(lock: true);
            $previous = $this->revokeActive($settings);

            $credential = new TenantAiCredential;
            $credential->forceFill([
                'provider' => 'gemini',
                'encrypted_secret' => $secret->reveal(),
                'key_version' => (string) config('ai.credential_key_version'),
                'secret_hint' => substr($secret->reveal(), -4),
                'status' => TenantAiCredential::ACTIVE,
                'created_by_membership_id' => $this->context->membership()->getKey(),
            ])->save();

            $settings->active_credential_id = $credential->id;
            $settings->lock_version = (int) $settings->lock_version + 1;
            $settings->save();

            $this->audit->record($previous === null ? 'ai.credential_added' : 'ai.credential_replaced', 'tenant_ai_credential', $credential->public_id, [
                'provider' => 'gemini',
                'replaced' => $previous?->public_id,
            ]);

            return $settings;
        });

        return $this->present($settings);
    }

    /**
     * @return array<string, mixed>
     */
    public function removeCredential(): array
    {
        $settings = DB::transaction(function (): TenantAiSetting {
            $this->actor->lockTenantAndAssert('ai_credentials.manage');
            $settings = $this->settings(lock: true);
            $previous = $this->revokeActive($settings);

            if ($previous === null) {
                throw new ApiException('No AI key is saved.', 'AI_CREDENTIAL_MISSING', 404);
            }

            $settings->lock_version = (int) $settings->lock_version + 1;
            $settings->save();

            $this->audit->record('ai.credential_removed', 'tenant_ai_credential', $previous->public_id, ['provider' => 'gemini']);

            return $settings;
        });

        return $this->present($settings);
    }

    private function revokeActive(TenantAiSetting $settings): ?TenantAiCredential
    {
        $active = TenantAiCredential::query()
            ->where('provider', 'gemini')
            ->where('status', TenantAiCredential::ACTIVE)
            ->lockForUpdate()
            ->first();

        $settings->active_credential_id = null;
        $settings->save();

        if ($active === null) {
            return null;
        }

        $active->forceFill([
            'status' => TenantAiCredential::REVOKED,
            'revoked_at' => now(),
            'revoked_by_membership_id' => $this->context->membership()->getKey(),
        ])->save();

        return $active;
    }

    private function approvedModel(string $code): AiModel
    {
        $model = AiModel::query()->where('provider', 'gemini')->where('model_code', $code)->first();

        if ($model === null || ! $model->isApproved()) {
            throw new ApiException('This AI model is not available.', 'AI_MODEL_NOT_ALLOWED', 422, ['model_code' => ['This AI model is not available.']]);
        }

        return $model;
    }

    private function settings(bool $lock): TenantAiSetting
    {
        $query = TenantAiSetting::query()->where('provider', 'gemini');

        if ($lock) {
            $query->lockForUpdate();
        }

        $settings = $query->first();

        if ($settings !== null) {
            return $settings;
        }

        $settings = new TenantAiSetting;
        $settings->forceFill(['provider' => 'gemini', 'billing_mode' => 'tenant_key', 'enabled' => false, 'lock_version' => 1]);

        if ($lock) {
            $settings->save();
        }

        return $settings;
    }

    /**
     * @return array<string, mixed>
     */
    private function auditable(TenantAiSetting $settings): array
    {
        return [
            'enabled' => (bool) $settings->enabled,
            'primary_model_id' => $settings->primary_model_id,
            'budget_unit' => $settings->budget_unit,
            'monthly_budget_limit' => $settings->monthly_budget_limit === null ? null : (string) $settings->monthly_budget_limit,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function present(TenantAiSetting $settings): array
    {
        $credential = $settings->active_credential_id === null ? null
            : TenantAiCredential::query()->whereKey($settings->active_credential_id)->where('status', TenantAiCredential::ACTIVE)->first();
        $model = $settings->primary_model_id === null ? null : AiModel::query()->find($settings->primary_model_id);

        try {
            $this->resolver->resolve($this->context->tenantId());
            $availability = ['available' => true, 'code' => null];
        } catch (ApiException $exception) {
            $availability = ['available' => false, 'code' => $exception->errorCode];
        }

        return [
            'provider' => 'gemini',
            'billing_mode' => 'tenant_key',
            'enabled' => (bool) $settings->enabled,
            'model_code' => $model?->model_code,
            'models' => AiModel::query()->where('provider', 'gemini')->where('enabled', true)->orderBy('id')->get()
                ->filter(fn (AiModel $candidate) => $candidate->isApproved())
                ->map(fn (AiModel $candidate) => ['code' => $candidate->model_code, 'name' => $candidate->display_name])
                ->values()->all(),
            // Never the key itself: only whether one is saved and its last four characters.
            'credential' => [
                'configured' => $credential !== null,
                'hint' => $credential?->secret_hint,
                'added_at' => $credential?->created_at?->toIso8601String(),
            ],
            'budget' => [
                'unit' => $settings->budget_unit,
                'monthly_limit' => $settings->monthly_budget_limit === null ? null : rtrim(rtrim((string) $settings->monthly_budget_limit, '0'), '.'),
                'current_period' => $this->budget->summary($this->context->tenantId(), $settings->budget_unit),
            ],
            // Server-side provider mode: "fake" is labelled as a test provider in the interface.
            'environment_provider' => (string) config('ai.provider'),
            'availability' => $availability,
            'lock_version' => (int) $settings->lock_version,
        ];
    }
}
