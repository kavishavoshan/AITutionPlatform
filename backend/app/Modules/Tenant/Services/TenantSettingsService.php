<?php

namespace App\Modules\Tenant\Services;

use App\Exceptions\ApiException;
use App\Models\Tenant;
use App\Models\TenantSetting;
use App\Modules\Tenant\Enums\PublicationMode;
use App\Modules\Tenant\Support\UploadLimits;
use App\Support\Audit\AuditLogger;
use Illuminate\Support\Facades\DB;

/**
 * AIT-019 tenant profile and settings management for the current tenant.
 *
 * The publication settings record preferences only. They never bypass the
 * AI verification and result publication gates enforced by the future
 * publication service (see TenantSetting::allowsAutomaticPublication()).
 */
final class TenantSettingsService
{
    private const PERSONAL_FIELDS = ['contact_email', 'contact_phone'];

    public function __construct(
        private readonly TenantContext $context,
        private readonly AuditLogger $audit,
        private readonly ActorAuthorization $actor,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function show(): array
    {
        [$tenant, $settings] = $this->load(lock: false);

        return $this->present($tenant, $settings);
    }

    /**
     * @param  array<string, mixed>  $input  validated UpdateTenantSettingsRequest data
     * @return array<string, mixed>
     */
    public function update(array $input): array
    {
        return DB::transaction(function () use ($input): array {
            [$tenant, $settings] = $this->load(lock: true);
            $this->actor->assertStillAllowed('tenant.settings.manage');

            $before = $this->flatten($tenant, $settings);

            if (isset($input['profile'])) {
                $profile = $input['profile'];

                if (array_key_exists('name', $profile)) {
                    $tenant->name = $profile['name'];
                }

                foreach (['description', 'contact_email', 'contact_phone'] as $field) {
                    if (array_key_exists($field, $profile)) {
                        $settings->{$field} = $profile[$field];
                    }
                }
            }

            if (isset($input['preferences'])) {
                if (array_key_exists('timezone', $input['preferences'])) {
                    // tenants.timezone and tenant_settings.timezone are kept in sync.
                    $settings->timezone = $input['preferences']['timezone'];
                    $tenant->timezone = $input['preferences']['timezone'];
                }

                if (array_key_exists('locale', $input['preferences'])) {
                    $settings->locale = $input['preferences']['locale'];
                }
            }

            if (isset($input['branding'])) {
                if (array_key_exists('primary_color', $input['branding'])) {
                    $settings->brand_primary_color = $input['branding']['primary_color'];
                }

                if (array_key_exists('tagline', $input['branding'])) {
                    $settings->brand_tagline = $input['branding']['tagline'];
                }
            }

            if (isset($input['publication'])) {
                if (array_key_exists('mode', $input['publication'])) {
                    $settings->publication_mode = PublicationMode::from($input['publication']['mode']);
                }

                $requestedAutomatic = array_key_exists('automatic_enabled', $input['publication'])
                    ? filter_var($input['publication']['automatic_enabled'], FILTER_VALIDATE_BOOLEAN)
                    : null;

                if ($requestedAutomatic !== null) {
                    $settings->publication_enabled = $requestedAutomatic;
                }

                // Automatic publication can only be enabled in automatic mode;
                // switching back to manual always disables it.
                if ($settings->publication_mode === PublicationMode::Manual) {
                    if ($requestedAutomatic === true) {
                        throw new ApiException(
                            'Validation failed.',
                            'VALIDATION_ERROR',
                            422,
                            ['publication.automatic_enabled' => [
                                'Automatic publication requires the automatic publication mode.',
                            ]]
                        );
                    }

                    $settings->publication_enabled = false;
                }
            }

            if (isset($input['upload_limits'])) {
                $limits = UploadLimits::normalize($settings->upload_limits);

                foreach (['max_file_size_mb', 'max_pages'] as $field) {
                    if (array_key_exists($field, $input['upload_limits'])) {
                        $limits[$field] = (int) $input['upload_limits'][$field];
                    }
                }

                if (array_key_exists('allowed_mime_types', $input['upload_limits'])) {
                    $limits['allowed_mime_types'] = array_values(array_intersect(
                        UploadLimits::SUPPORTED_MIME_TYPES,
                        $input['upload_limits']['allowed_mime_types']
                    ));
                }

                $settings->upload_limits = $limits;
            }

            $tenant->save();
            $settings->save();

            $changes = AuditLogger::changedFields(
                $before,
                $this->flatten($tenant, $settings),
                self::PERSONAL_FIELDS
            );

            if ($changes !== []) {
                $this->audit->record(
                    'tenant.settings.updated',
                    'tenant',
                    $tenant->public_id,
                    $changes
                );
            }

            return $this->present($tenant, $settings);
        });
    }

    /**
     * @return array{0: Tenant, 1: TenantSetting}
     */
    private function load(bool $lock): array
    {
        $tenantQuery = Tenant::query()->whereKey($this->context->tenantId());
        $settingsQuery = TenantSetting::query()->where('tenant_id', $this->context->tenantId());

        if ($lock) {
            $tenantQuery->lockForUpdate();
            $settingsQuery->lockForUpdate();
        }

        $tenant = $tenantQuery->firstOrFail();
        $settings = $settingsQuery->firstOrFail();

        return [$tenant, $settings];
    }

    /**
     * @return array<string, mixed>
     */
    private function flatten(Tenant $tenant, TenantSetting $settings): array
    {
        return [
            'name' => $tenant->name,
            'description' => $settings->description,
            'contact_email' => $settings->contact_email,
            'contact_phone' => $settings->contact_phone,
            'timezone' => $settings->timezone,
            'locale' => $settings->locale,
            'brand_primary_color' => $settings->brand_primary_color,
            'brand_tagline' => $settings->brand_tagline,
            'publication_mode' => $settings->publication_mode?->value,
            'publication_enabled' => (bool) $settings->publication_enabled,
            'upload_limits' => UploadLimits::normalize($settings->upload_limits),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function present(Tenant $tenant, TenantSetting $settings): array
    {
        return [
            'tenant' => [
                'public_id' => $tenant->public_id,
                'slug' => $tenant->slug,
                'status' => $tenant->status->value,
                'activated_at' => $tenant->activated_at?->toIso8601String(),
                'created_at' => $tenant->created_at?->toIso8601String(),
            ],
            'profile' => [
                'name' => $tenant->name,
                'description' => $settings->description,
                'contact_email' => $settings->contact_email,
                'contact_phone' => $settings->contact_phone,
            ],
            'preferences' => [
                'timezone' => $settings->timezone,
                'locale' => $settings->locale,
            ],
            'branding' => [
                'primary_color' => $settings->brand_primary_color,
                'tagline' => $settings->brand_tagline,
            ],
            'publication' => [
                'mode' => $settings->publication_mode?->value,
                'automatic_enabled' => (bool) $settings->publication_enabled,
            ],
            'upload_limits' => UploadLimits::normalize($settings->upload_limits),
            'platform_limits' => UploadLimits::platformMaximums(),
        ];
    }
}
