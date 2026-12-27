<?php

declare(strict_types=1);

namespace Tests\Support;

/**
 * The test-environment safety checks (production DB wipe incident, T-036), shared by
 * Tests\TestCase and by every child process the concurrency lane spawns
 * (tests/Support/redis_lock_child.php), so a child can never reach a non-test service.
 */
final class TestEnvironmentGuard
{
    /** Before the app boots: cached config and env values (RefreshDatabase would migrate:fresh inside parent::setUp). */
    public static function assertEnvironment(): void
    {
        if (file_exists(__DIR__.'/../../bootstrap/cache/config.php')) {
            throw new \RuntimeException(
                'bootstrap/cache/config.php exists: cached config ignores test env overrides. Run "php artisan config:clear" before testing.'
            );
        }
        foreach (['DB_DATABASE', 'DB_CDR_ARCHIVE_DATABASE'] as $name) {
            foreach (self::envValues($name) as $db) {
                if ($db !== null && $db !== '' && $db !== 'opbx_test') {
                    throw new \RuntimeException("Refusing to run tests against non-test database [{$db}].");
                }
            }
        }

        $urls = [];
        foreach (['DB_URL', 'REDIS_URL'] as $name) {
            foreach (self::envValues($name) as $source => $value) {
                $urls["{$name} ({$source})"] = $value;
            }
        }
        self::refuseUrlOverrides($urls);
    }

    /** After the app boots (config resolved incl. .env): Redis must stay on the dedicated test databases. */
    public static function assertRedis(): void
    {
        $redis = config('database.redis');
        if ((string) $redis['default']['database'] !== '15'
            || (string) $redis['cache']['database'] !== '14'
            || (string) $redis['dialer']['database'] !== '15'
            || ! str_starts_with((string) $redis['options']['prefix'], 'opbx-test-')) {
            throw new \RuntimeException('Refusing to run tests against non-test Redis databases; see phpunit.xml.dist REDIS_* overrides.');
        }
    }

    /** After the app boots: both DB connections must be the opbx_test database on the mysql test service. */
    public static function assertConnections(): void
    {
        foreach (['mysql', 'cdr_archive'] as $connection) {
            $db = config("database.connections.{$connection}.database");
            if ($db !== 'opbx_test') {
                throw new \RuntimeException("Refusing to run tests: connection [{$connection}] points at [{$db}], not opbx_test.");
            }
        }

        // Pin the test service: a real host or unix socket must never be reachable from a test.
        foreach (['mysql', 'cdr_archive'] as $connection) {
            $host = config("database.connections.{$connection}.host");
            $socket = config("database.connections.{$connection}.unix_socket");
            if ($host !== 'mysql' || ($socket !== null && $socket !== '')) {
                throw new \RuntimeException("Refusing to run tests: connection [{$connection}] uses host [{$host}] / socket [{$socket}], not the mysql test service.");
            }
        }

        // A connection URL is merged over host/database at connect time and would bypass the checks above.
        $urls = [];
        foreach (['mysql', 'cdr_archive'] as $connection) {
            $urls["database.connections.{$connection}.url"] = config("database.connections.{$connection}.url");
        }
        foreach (array_keys(config('database.redis', [])) as $connection) {
            if (is_array(config("database.redis.{$connection}"))) {
                $urls["database.redis.{$connection}.url"] = config("database.redis.{$connection}.url");
            }
        }
        self::refuseUrlOverrides($urls);
    }

    /** @param  array<string, mixed>  $urls  label => value; any non-empty value is refused. */
    public static function refuseUrlOverrides(array $urls): void
    {
        foreach ($urls as $label => $url) {
            if ($url !== null && $url !== '') {
                throw new \RuntimeException("Refusing to run tests: connection URL set via [{$label}]; it would override the test connection settings.");
            }
        }
    }

    /** @return array<string, ?string> the value of an env var per place it can come from */
    private static function envValues(string $name): array
    {
        return [
            '$_SERVER' => $_SERVER[$name] ?? null,
            '$_ENV' => $_ENV[$name] ?? null,
            'getenv' => getenv($name) ?: null,
        ];
    }
}
