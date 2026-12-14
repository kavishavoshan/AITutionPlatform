<?php

namespace App\Modules\Tenant\Services;

use App\Modules\Tenant\Enums\MembershipStatus;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\Query\Builder;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Read-only platform overview of tenants (SRS ADM-001).
 *
 * Returns tenant lifecycle metadata and aggregate counts only: no member
 * names, emails or tenant business data. Tenant lifecycle changes
 * (suspension, closure, deletion) are intentionally not implemented.
 */
final class PlatformTenantService
{
    /**
     * @param  array{search?: ?string, status?: ?string}  $filters
     */
    public function paginate(array $filters, int $page, int $perPage): LengthAwarePaginator
    {
        $query = $this->baseQuery();

        $search = trim((string) ($filters['search'] ?? ''));

        if ($search !== '') {
            $like = '%'.addcslashes($search, '\\%_').'%';
            $query->where(fn (Builder $where) => $where
                ->where('tenants.name', 'like', $like)
                ->orWhere('tenants.slug', 'like', $like));
        }

        if (! empty($filters['status'])) {
            $query->where('tenants.status', $filters['status']);
        }

        $paginator = $query->orderBy('tenants.name')->orderBy('tenants.id')
            ->paginate(perPage: $perPage, page: $page);

        $paginator->setCollection(collect($paginator->items())->map(fn (object $row) => $this->present($row)));

        return $paginator;
    }

    /**
     * @return array<string, mixed>
     */
    public function show(string $publicId): array
    {
        $row = $this->baseQuery()->where('tenants.public_id', $publicId)->first()
            ?? throw new ModelNotFoundException;

        $roleCounts = DB::table('role_assignments')
            ->join('roles', 'roles.id', '=', 'role_assignments.role_id')
            ->join('tenant_memberships', function ($join): void {
                $join->on('tenant_memberships.id', '=', 'role_assignments.membership_id')
                    ->on('tenant_memberships.tenant_id', '=', 'role_assignments.tenant_id');
            })
            ->where('role_assignments.tenant_id', $row->id)
            ->where('tenant_memberships.status', MembershipStatus::Active->value)
            ->whereNull('tenant_memberships.disabled_at')
            ->groupBy('roles.code')
            ->selectRaw('roles.code as code, COUNT(DISTINCT role_assignments.membership_id) as total')
            ->get()
            ->mapWithKeys(fn (object $row) => [$row->code => (int) $row->total]);

        return $this->present($row) + [
            'settings' => [
                'locale' => $row->locale,
                'publication_mode' => $row->publication_mode,
                'automatic_publication_enabled' => (bool) $row->publication_enabled,
            ],
            'active_role_counts' => [
                'tenant_owner' => (int) ($roleCounts['tenant_owner'] ?? 0),
                'tutor' => (int) ($roleCounts['tutor'] ?? 0),
                'student' => (int) ($roleCounts['student'] ?? 0),
            ],
        ];
    }

    private function baseQuery(): Builder
    {
        $activeMembers = DB::table('tenant_memberships')
            ->selectRaw('COUNT(*)')
            ->whereColumn('tenant_memberships.tenant_id', 'tenants.id')
            ->where('tenant_memberships.status', MembershipStatus::Active->value)
            ->whereNull('tenant_memberships.disabled_at');

        return DB::table('tenants')
            ->leftJoin('tenant_settings', 'tenant_settings.tenant_id', '=', 'tenants.id')
            ->select([
                'tenants.id',
                'tenants.public_id',
                'tenants.name',
                'tenants.slug',
                'tenants.status',
                'tenants.timezone',
                'tenants.activated_at',
                'tenants.created_at',
                'tenant_settings.locale',
                'tenant_settings.publication_mode',
                'tenant_settings.publication_enabled',
            ])
            ->selectSub($activeMembers, 'active_member_count');
    }

    /**
     * @return array<string, mixed>
     */
    private function present(object $row): array
    {
        return [
            'public_id' => $row->public_id,
            'name' => $row->name,
            'slug' => $row->slug,
            'status' => $row->status,
            'timezone' => $row->timezone,
            'activated_at' => $row->activated_at === null ? null : Carbon::parse($row->activated_at, 'UTC')->toIso8601String(),
            'created_at' => Carbon::parse($row->created_at, 'UTC')->toIso8601String(),
            'active_member_count' => (int) $row->active_member_count,
        ];
    }
}
