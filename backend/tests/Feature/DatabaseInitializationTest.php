<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\Support\TestDatabaseGuard;
use Tests\TestCase;

class DatabaseInitializationTest extends TestCase
{
    use RefreshDatabase;

    public function test_testing_database_is_isolated(): void
    {
        $identity = DB::selectOne(
            'SELECT DATABASE() AS db, CURRENT_USER() AS db_user'
        );

        $this->assertSame('ai_tuition_test', $identity->db);

        $this->assertSame(
            TestDatabaseGuard::expectedDatabaseUser(),
            $identity->db_user
        );
    }

    public function test_required_framework_tables_exist(): void
    {
        $tables = [
            'users',
            'password_reset_tokens',
            'sessions',
            'cache',
            'cache_locks',
            'jobs',
            'job_batches',
            'failed_jobs',
            'migrations',
        ];

        foreach ($tables as $table) {
            $this->assertTrue(
                Schema::hasTable($table),
                "Missing database table: {$table}"
            );
        }
    }

    public function test_users_have_required_identity_columns(): void
    {
        $this->assertTrue(Schema::hasColumns('users', [
            'id',
            'public_id',
            'name',
            'email',
            'password',
            'status',
            'email_verified_at',
            'last_login_at',
            'created_at',
            'updated_at',
        ]));
    }

    public function test_user_can_be_created_with_public_ulid(): void
    {
        $user = User::factory()->create();

        $this->assertNotNull($user->id);
        $this->assertTrue(Str::isUlid($user->public_id));

        $this->assertDatabaseHas('users', [
            'id' => $user->id,
            'public_id' => $user->public_id,
            'status' => 'active',
        ]);
    }

    public function test_user_password_is_stored_as_hash(): void
    {
        $user = User::factory()->create([
            'password' => Hash::make('test-password'),
        ]);

        $this->assertNotSame(
            'test-password',
            $user->password
        );

        $this->assertTrue(
            Hash::check('test-password', $user->password)
        );
    }
}
