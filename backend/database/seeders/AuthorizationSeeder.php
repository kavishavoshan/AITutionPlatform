<?php

namespace Database\Seeders;

use App\Models\Permission;
use App\Models\Role;
use App\Modules\Auth\Enums\RoleCode;
use App\Modules\Auth\Support\PermissionCatalog;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use LogicException;

class AuthorizationSeeder extends Seeder
{
    public function run(): void
    {
        DB::transaction(function (): void {
            foreach (
                PermissionCatalog::definitions() as $code => $description
            ) {
                Permission::updateOrCreate(
                    ['code' => $code],
                    ['description' => $description]
                );
            }

            foreach (RoleCode::cases() as $roleCode) {
                $role = Role::query()
                    ->where('code', $roleCode->value)
                    ->first();

                if (
                    $role !== null
                    && $role->scope !== $roleCode->scope()
                ) {
                    throw new LogicException(
                        'Existing role has an unexpected scope.'
                    );
                }

                $role ??= new Role([
                    'code' => $roleCode->value,
                    'scope' => $roleCode->scope(),
                ]);

                $role->label = $roleCode->label();
                $role->save();

                $codes = PermissionCatalog::forRole($roleCode);

                $permissionIds = Permission::query()
                    ->whereIn('code', $codes)
                    ->pluck('id');

                if ($permissionIds->count() !== count($codes)) {
                    throw new LogicException(
                        'Permission catalog is inconsistent.'
                    );
                }

                $role->permissions()->sync($permissionIds);
            }
        });
    }
}
