<?php

namespace Database\Seeders;

use App\Models\Tenant;
use App\Models\User;
use App\Modules\Tenant\Services\TenantProvisioningService;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use RuntimeException;

class DevelopmentTenantSeeder extends Seeder
{
    public function run(): void
    {
        if (
            ! app()->environment('local')
            || config('database.default') !== 'mysql'
            || config('database.connections.mysql.database')
                !== 'ai_tuition_dev'
        ) {
            throw new RuntimeException(
                'Development seeder requires the local development database.'
            );
        }

        $identity = DB::selectOne(
            'SELECT DATABASE() AS db, CURRENT_USER() AS db_user'
        );

        if (
            $identity->db !== 'ai_tuition_dev'
            || $identity->db_user !== 'ai_tuition_dev_user@localhost'
        ) {
            throw new RuntimeException(
                'Unexpected development database identity.'
            );
        }

        $service = app(TenantProvisioningService::class);

        foreach ([
            [
                'name' => 'Demo Tuition A',
                'slug' => 'demo-tuition-a',
                'email' => 'demo-a@example.test',
            ],
            [
                'name' => 'Demo Tuition B',
                'slug' => 'demo-tuition-b',
                'email' => 'demo-b@example.test',
            ],
        ] as $data) {
            DB::transaction(function () use ($data, $service): void {
                if (
                    Tenant::query()
                        ->where('slug', $data['slug'])
                        ->exists()
                ) {
                    return;
                }

                $user = User::firstOrCreate(
                    ['email' => $data['email']],
                    [
                        'name' => $data['name'].' Tutor',
                        'password' => Hash::make(Str::random(64)),
                    ]
                );

                $service->provision(
                    $user,
                    $data['name'],
                    $data['slug']
                );
            });
        }
    }
}
