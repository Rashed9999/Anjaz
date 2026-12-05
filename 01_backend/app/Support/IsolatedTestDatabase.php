<?php

namespace App\Support;

use RuntimeException;

/**
 * Safety interlock for destructive development probes, not an authorization
 * boundary. Never use a production credential or a tunnel to production.
 */
final class IsolatedTestDatabase
{
    public static function assertCurrent(): void
    {
        $connection = config('database.default');
        self::assertAllowed(
            app()->environment(),
            config('app.env'),
            $connection,
            config('database.connections.'.$connection, []),
            getenv('AMIAL_ALLOW_DESTRUCTIVE_TESTS')
        );
    }

    public static function assertAllowed(
        mixed $environment,
        mixed $configuredEnvironment,
        mixed $connection,
        mixed $database,
        mixed $consent
    ): void {
        // Check effective Laravel configuration (including cached config),
        // not only DB_DATABASE or APP_ENV from the calling shell.
        if ($consent !== '1'
            || ! in_array($environment, ['local', 'testing'], true)
            || $configuredEnvironment !== $environment
            || $connection !== 'mysql'
            || ! is_array($database)
            || ($database['driver'] ?? null) !== 'mysql'
            || ! in_array($database['database'] ?? null, ['amial_conc', 'amial_test', 'amial_testing'], true)
            || ! in_array($database['host'] ?? null, ['127.0.0.1', 'localhost', '::1'], true)
            || ! empty($database['url'])
            || array_key_exists('read', $database)
            || array_key_exists('write', $database)
        ) {
            throw new RuntimeException(
                'Destructive test refused. Use a disposable local MySQL database '
                .'(amial_conc, amial_test or amial_testing), APP_ENV=local/testing '
                .'and AMIAL_ALLOW_DESTRUCTIVE_TESTS=1. No database URLs or read/write overrides. '
                .'Never use production credentials or a production tunnel.'
            );
        }
    }
}
