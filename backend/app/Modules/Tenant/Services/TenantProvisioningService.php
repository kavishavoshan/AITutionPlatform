<?php

namespace App\Modules\Tenant\Services;

use App\Models\Tenant;
use App\Models\TenantMembership;
use App\Models\User;
use App\Modules\Auth\Enums\RoleCode;
use App\Modules\Auth\Services\RoleAssignmentService;
use App\Modules\Tenant\Enums\MembershipStatus;
use App\Modules\Tenant\Enums\PublicationMode;
use App\Modules\Tenant\Enums\TenantStatus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

final class TenantProvisioningService
{
    public function provision(
        User $initialUser,
        string $name,
        string $slug
    ): Tenant {
        $validated = Validator::make([
            'name' => trim($name),
            'slug' => $slug,
        ], [
            'name' => ['required', 'string', 'max:150'],
            'slug' => [
                'required',
                'string',
                'max:80',
                'regex:/\A[a-z0-9]+(?:-[a-z0-9]+)*\z/',
                'unique:tenants,slug',
            ],
        ])->validate();

        return DB::transaction(function () use (
            $initialUser,
            $validated
        ): Tenant {
            $user = User::query()
                ->whereKey($initialUser->getKey())
                ->lockForUpdate()
                ->first();

            if (
                ! $initialUser->exists
                || $user === null
                || ! $user->isActive()
            ) {
                throw ValidationException::withMessages([
                    'user' => ['An active user is required.'],
                ]);
            }

            $tenant = Tenant::create([
                'name' => $validated['name'],
                'slug' => $validated['slug'],
                'status' => TenantStatus::Active,
                'timezone' => 'Asia/Colombo',
                'activated_at' => now(),
            ]);

            $tenant->settings()->create([
                'timezone' => 'Asia/Colombo',
                'locale' => 'en',
                'publication_mode' => PublicationMode::Manual,
                'publication_enabled' => false,
                'upload_limits' => [
                    'max_file_size_mb' => 10,
                    'max_pages' => 10,
                    'allowed_mime_types' => [
                        'application/pdf',
                        'image/jpeg',
                        'image/png',
                        'image/webp',
                    ],
                ],
                'retention_policy' => null,
            ]);

            $membership = new TenantMembership([
                'status' => MembershipStatus::Active,
                'joined_at' => now(),
            ]);

            $membership->tenant()->associate($tenant);
            $membership->user()->associate($user);
            $membership->save();

            app(RoleAssignmentService::class)
                ->assignTenantRole(
                    $membership,
                    RoleCode::TenantOwner
                );

            return $tenant->load([
                'settings',
                'memberships',
            ]);
        });
    }
}
