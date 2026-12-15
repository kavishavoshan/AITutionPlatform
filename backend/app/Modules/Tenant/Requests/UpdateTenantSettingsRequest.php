<?php

namespace App\Modules\Tenant\Requests;

use App\Http\Requests\ApiFormRequest;
use App\Modules\Tenant\Enums\PublicationMode;
use App\Modules\Tenant\Support\UploadLimits;
use Illuminate\Validation\Rule;

/**
 * Only the sections and fields listed here can change. Platform-controlled
 * fields (slug, status, activation, retention policy) are not accepted.
 */
final class UpdateTenantSettingsRequest extends ApiFormRequest
{
    private const SECTIONS = ['profile', 'preferences', 'branding', 'publication', 'upload_limits'];

    public function authorize(): bool
    {
        // Authorization is enforced by the tenant and permission.tenant middleware.
        return true;
    }

    protected function prepareForValidation(): void
    {
        $profile = $this->input('profile');

        if (is_array($profile)) {
            foreach (['name', 'description', 'contact_email', 'contact_phone'] as $field) {
                if (isset($profile[$field]) && is_string($profile[$field])) {
                    $value = trim($profile[$field]);
                    $profile[$field] = $field === 'contact_email' ? mb_strtolower($value) : $value;

                    if ($field !== 'name' && $profile[$field] === '') {
                        $profile[$field] = null;
                    }
                }
            }

            $this->merge(['profile' => $profile]);
        }

        $branding = $this->input('branding');

        if (is_array($branding)) {
            foreach (['primary_color', 'tagline'] as $field) {
                if (isset($branding[$field]) && is_string($branding[$field])) {
                    $value = trim($branding[$field]);
                    $branding[$field] = $value === '' ? null : ($field === 'primary_color' ? mb_strtolower($value) : $value);
                }
            }

            $this->merge(['branding' => $branding]);
        }
    }

    public function rules(): array
    {
        return [
            'profile' => ['sometimes', 'array:name,description,contact_email,contact_phone'],
            'profile.name' => ['sometimes', 'required', 'string', 'max:150'],
            'profile.description' => ['sometimes', 'nullable', 'string', 'max:1000'],
            'profile.contact_email' => ['sometimes', 'nullable', 'string', 'email', 'max:254'],
            'profile.contact_phone' => ['sometimes', 'nullable', 'string', 'max:30', 'regex:/^\+?[0-9][0-9 ()\-]{5,29}$/'],

            'preferences' => ['sometimes', 'array:timezone,locale'],
            'preferences.timezone' => ['sometimes', 'required', 'string', 'max:64', 'timezone:all'],
            'preferences.locale' => ['sometimes', 'required', Rule::in(['en', 'si'])],

            'branding' => ['sometimes', 'array:primary_color,tagline'],
            'branding.primary_color' => ['sometimes', 'nullable', 'string', 'regex:/^#[0-9a-f]{6}$/'],
            'branding.tagline' => ['sometimes', 'nullable', 'string', 'max:150'],

            'publication' => ['sometimes', 'array:mode,automatic_enabled'],
            'publication.mode' => ['sometimes', 'required', Rule::enum(PublicationMode::class)],
            'publication.automatic_enabled' => ['sometimes', 'required', 'boolean'],

            'upload_limits' => ['sometimes', 'array:max_file_size_mb,max_pages,allowed_mime_types'],
            'upload_limits.max_file_size_mb' => ['sometimes', 'required', 'integer', 'min:1', 'max:'.UploadLimits::MAX_FILE_SIZE_MB],
            'upload_limits.max_pages' => ['sometimes', 'required', 'integer', 'min:1', 'max:'.UploadLimits::MAX_PAGES],
            'upload_limits.allowed_mime_types' => ['sometimes', 'required', 'array', 'min:1'],
            'upload_limits.allowed_mime_types.*' => ['required', 'string', 'distinct', Rule::in(UploadLimits::SUPPORTED_MIME_TYPES)],

            // Platform-controlled fields can never be changed by tenants.
            'slug' => ['prohibited'],
            'status' => ['prohibited'],
            'tenant_id' => ['prohibited'],
            'activated_at' => ['prohibited'],
            'retention_policy' => ['prohibited'],
        ];
    }

    public function after(): array
    {
        return [
            function ($validator): void {
                foreach (self::SECTIONS as $section) {
                    if ($this->has($section)) {
                        return;
                    }
                }

                $validator->errors()->add(
                    'settings',
                    'At least one settings section must be provided.'
                );
            },
        ];
    }
}
