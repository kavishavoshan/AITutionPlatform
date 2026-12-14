<?php

namespace Tests;

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use RuntimeException;

abstract class TestCase extends BaseTestCase
{
    public function createApplication()
    {
        $app = parent::createApplication();

        if (! $app->environment('testing')) {
            throw new RuntimeException(
                'Tests must run in the testing environment.'
            );
        }

        $connection = $app['config']->get('database.default');

        $config = $app['config']->get(
            "database.connections.{$connection}"
        );

        if (
            $connection !== 'mysql'
            || ($config['database'] ?? null) !== 'ai_tuition_test'
            || ($config['username'] ?? null) !== 'ai_tuition_test_user'
        ) {
            throw new RuntimeException(sprintf(
                'Unsafe testing database configuration detected. '
                .'Connection: %s, Database: %s, Username: %s',
                $connection,
                $config['database'] ?? 'undefined',
                $config['username'] ?? 'undefined'
            ));
        }

        $identity = $app['db']->connection()->selectOne(
            'SELECT DATABASE() AS db, CURRENT_USER() AS db_user'
        );

        if (
            $identity->db !== 'ai_tuition_test'
            || $identity->db_user !== 'ai_tuition_test_user@localhost'
        ) {
            throw new RuntimeException(
                'Unsafe testing database connection detected.'
            );
        }

        return $app;
    }
}
