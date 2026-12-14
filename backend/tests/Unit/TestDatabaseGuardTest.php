<?php

namespace Tests\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Tests\Support\TestDatabaseGuard;

class TestDatabaseGuardTest extends TestCase
{
    private function validConfig(): array
    {
        return [
            'driver' => 'mysql',
            'host' => '127.0.0.1',
            'port' => TestDatabaseGuard::expectedPort(),
            'database' => 'ai_tuition_test',
            'username' => 'ai_tuition_test_user',
            'url' => null,
            'unix_socket' => '',
        ];
    }

    public function test_accepts_safe_testing_configuration(): void
    {
        TestDatabaseGuard::validateConfiguration(
            'testing',
            'mysql',
            $this->validConfig()
        );

        $this->addToAssertionCount(1);
    }

    public function test_rejects_production_environment(): void
    {
        $this->expectException(RuntimeException::class);

        TestDatabaseGuard::validateConfiguration(
            'production',
            'mysql',
            $this->validConfig()
        );
    }

    public function test_rejects_non_mysql_connection(): void
    {
        $this->expectException(RuntimeException::class);

        TestDatabaseGuard::validateConfiguration(
            'testing',
            'sqlite',
            $this->validConfig()
        );
    }

    #[DataProvider('unsafeConfigurations')]
    public function test_rejects_unsafe_configuration(
        array $overrides
    ): void {
        $this->expectException(RuntimeException::class);

        TestDatabaseGuard::validateConfiguration(
            'testing',
            'mysql',
            array_replace(
                $this->validConfig(),
                $overrides
            )
        );
    }

    public static function unsafeConfigurations(): array
    {
        return [
            'development database' => [
                ['database' => 'ai_tuition_dev'],
            ],
            'production database' => [
                ['database' => 'ai_tuition_production'],
            ],
            'root user' => [
                ['username' => 'root'],
            ],
            'development user' => [
                ['username' => 'ai_tuition_dev_user'],
            ],
            'remote host' => [
                ['host' => 'production.example.com'],
            ],
            'unexpected port' => [
                ['port' => 3308],
            ],
            'unexpected driver' => [
                ['driver' => 'sqlite'],
            ],
            'database URL override' => [
                ['url' => 'mysql://example.invalid/database'],
            ],
            'socket override' => [
                ['unix_socket' => '/tmp/mysql.sock'],
            ],
            'read connection override' => [
                ['read' => ['host' => 'example.invalid']],
            ],
            'write connection override' => [
                ['write' => ['host' => 'example.invalid']],
            ],
        ];
    }

    public function test_accepts_expected_database_identity(): void
    {
        TestDatabaseGuard::validateIdentity(
            'ai_tuition_test',
            TestDatabaseGuard::expectedDatabaseUser()
        );

        $this->addToAssertionCount(1);
    }

    public function test_rejects_actual_development_database(): void
    {
        $this->expectException(RuntimeException::class);

        TestDatabaseGuard::validateIdentity(
            'ai_tuition_dev',
            TestDatabaseGuard::expectedDatabaseUser()
        );
    }

    public function test_rejects_actual_root_database_user(): void
    {
        $this->expectException(RuntimeException::class);

        TestDatabaseGuard::validateIdentity(
            'ai_tuition_test',
            'root@localhost'
        );
    }

    public function test_rejects_unexpected_account_host(): void
    {
        $this->expectException(RuntimeException::class);

        TestDatabaseGuard::validateIdentity(
            'ai_tuition_test',
            'ai_tuition_test_user@unexpected-host'
        );
    }

    public function test_environment_specific_configuration(): void
    {
        if (getenv('GITHUB_ACTIONS') === 'true') {
            $this->assertSame(
                3306,
                TestDatabaseGuard::expectedPort()
            );

            $this->assertSame(
                'ai_tuition_test_user@%',
                TestDatabaseGuard::expectedDatabaseUser()
            );
        } else {
            $this->assertSame(
                3307,
                TestDatabaseGuard::expectedPort()
            );

            $this->assertSame(
                'ai_tuition_test_user@localhost',
                TestDatabaseGuard::expectedDatabaseUser()
            );
        }
    }
}
