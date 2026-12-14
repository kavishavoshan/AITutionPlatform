<?php

namespace Tests\Support;

use Illuminate\Contracts\Foundation\Application;
use RuntimeException;

final class TestDatabaseGuard
{
    public const DATABASE = 'ai_tuition_test';

    public const USERNAME = 'ai_tuition_test_user';

    public const HOST = '127.0.0.1';

    public static function isGitHubActions(): bool
    {
        return getenv('GITHUB_ACTIONS') === 'true';
    }

    public static function expectedPort(): int
    {
        return self::isGitHubActions() ? 3306 : 3307;
    }

    public static function expectedDatabaseUser(): string
    {
        return self::USERNAME.'@'.(
            self::isGitHubActions() ? '%' : 'localhost'
        );
    }

    public static function validateConfiguration(
        string $environment,
        string $connection,
        array $config
    ): void {
        if ($environment !== 'testing') {
            throw new RuntimeException(
                'Tests must run in the testing environment.'
            );
        }

        if (
            $connection !== 'mysql'
            || ($config['driver'] ?? null) !== 'mysql'
            || ($config['database'] ?? null) !== self::DATABASE
            || ($config['username'] ?? null) !== self::USERNAME
            || ($config['host'] ?? null) !== self::HOST
            || (string) ($config['port'] ?? '') !== (string) self::expectedPort()
            || ! empty($config['url'])
            || ! empty($config['unix_socket'])
            || isset($config['read'])
            || isset($config['write'])
        ) {
            throw new RuntimeException(
                'Unsafe testing database configuration detected.'
            );
        }
    }

    public static function validateIdentity(
        string $database,
        string $databaseUser
    ): void {
        if (
            $database !== self::DATABASE
            || $databaseUser !== self::expectedDatabaseUser()
        ) {
            throw new RuntimeException(
                'Unsafe testing database connection detected.'
            );
        }
    }

    public static function assertSafe(Application $app): void
    {
        $connection = $app['config']->get('database.default');

        $config = $app['config']->get(
            "database.connections.{$connection}",
            []
        );

        self::validateConfiguration(
            $app->environment(),
            $connection,
            $config
        );

        $identity = $app['db']->connection()->selectOne(
            'SELECT DATABASE() AS db, CURRENT_USER() AS db_user'
        );

        self::validateIdentity(
            $identity->db,
            $identity->db_user
        );
    }
}
