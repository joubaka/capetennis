<?php

namespace Tests\Support;

use Illuminate\Database\ConfigurationUrlParser;
use Illuminate\Database\Connection;
use Illuminate\Database\Events\ConnectionEstablished;
use Illuminate\Foundation\Application;
use PDO;
use RuntimeException;

/** Test-only fail-closed boundary, installed before application providers run. */
final class TestingDatabaseSafety
{
    public static function install(Application $app): void
    {
        $assertConfiguration = static function (array $configuration) use ($app): array {
            return self::assertConfiguration(
                $configuration,
                (string) $app['config']->get('app.env'),
                $app->basePath(),
                getenv('CT_TEST_ALLOW_MYSQL') === '1',
                getenv('CT_STALE_SAVE_MYSQL_DATABASE') ?: null,
            );
        };
        $default = $app['config']->get('database.default');
        $configuration = $app['config']->get("database.connections.{$default}");
        if (!is_array($configuration)) self::reject('the default connection is missing');
        $assertConfiguration($configuration);

        $guarded = new \WeakMap();
        $guardConnection = static function (Connection $connection) use ($assertConfiguration, $app, $guarded): void {
            if (isset($guarded[$connection])) {
                $assertConfiguration($connection->getConfig());
                return;
            }
            $guarded[$connection] = true;
            $beforeSql = static function (string $sql = '') use ($connection, $assertConfiguration, $app): void {
                $effective = $assertConfiguration($connection->getConfig());
                if (preg_match('/^\s*(?:attach|detach|use|(?:create|drop)\s+database)\b/i', $sql)) {
                    self::reject('changing database targets through test SQL is forbidden');
                }
                // Laravel invokes this hook before its lazy reconnect. Validate
                // the current configured alias before letting it restore PDOs.
                $configured = $app['config']->get('database.connections.'.$connection->getName());
                if (is_array($configured)) $assertConfiguration($configured);
                $connection->reconnectIfMissingConnection();
                // Inspect the actual PDO as well as configuration: a cached or
                // restored PDO must not silently point at another database.
                $write = $connection->getPdo();
                self::assertPdo($write, $effective, $app->basePath());
                $read = $connection->getReadPdo();
                if ($read !== $write) self::assertPdo($read, $effective, $app->basePath());
            };
            $connection->beforeExecuting($beforeSql);
            $connection->beforeStartingTransaction(static fn () => $beforeSql());
            // DatabaseManager caches the connection before dispatching its event.
            // Install callbacks first so catching an initial rejection cannot
            // expose an unguarded cached connection on a second attempt.
            $assertConfiguration($connection->getConfig());
        };

        $app['events']->listen(ConnectionEstablished::class, static fn (ConnectionEstablished $event) => $guardConnection($event->connection));
        if ($app->resolved('db')) {
            foreach ($app['db']->getConnections() as $connection) $guardConnection($connection);
        }
    }

    /** Validates effective configuration without connecting to a database. */
    public static function assertConfiguration(array $configuration, string $environment, string $basePath, bool $allowMysql = false, ?string $isolatedMysqlDatabase = null): array
    {
        if ($environment !== 'testing') self::reject('APP_ENV must be testing');
        try {
            $effective = (new ConfigurationUrlParser)->parseConfiguration($configuration);
        } catch (\Throwable) {
            self::reject('the database URL could not be safely parsed');
        }
        $driver = $effective['driver'] ?? null;
        $database = $effective['database'] ?? null;
        if ($driver === 'sqlite') {
            if ($database !== ':memory:' && (!is_string($database) || !self::isTestingSqlitePath($database, $basePath))) {
                self::reject('SQLite must be in memory or inside storage/framework/testing');
            }
        } elseif ($driver === 'mysql') {
            if (!$allowMysql) self::reject('MySQL tests require CT_TEST_ALLOW_MYSQL=1');
            $dedicatedContentionDatabase = is_string($isolatedMysqlDatabase)
                && preg_match('/^ct_testing_stale_save_[a-z0-9_]+$/D', $isolatedMysqlDatabase) === 1
                && $database === $isolatedMysqlDatabase;
            if ($database !== 'ct_testing' && !$dedicatedContentionDatabase) {
                self::reject('MySQL tests require ct_testing or the explicitly named isolated stale-save test database');
            }
            $hosts = (array) ($effective['host'] ?? []);
            if ($hosts === [] || array_diff($hosts, ['127.0.0.1', 'localhost', '::1']) !== []) {
                self::reject('MySQL tests require a loopback host');
            }
            if (!empty($effective['unix_socket'])) self::reject('unreviewed MySQL sockets are forbidden');
        } else {
            self::reject('this database driver is not permitted in tests');
        }

        foreach (['read', 'write'] as $mode) {
            if (isset($effective[$mode])) {
                if (!is_array($effective[$mode])) self::reject('invalid read/write database configuration');
                $variants = array_is_list($effective[$mode]) ? $effective[$mode] : [$effective[$mode]];
                foreach ($variants as $settings) {
                    if (!is_array($settings)) self::reject('invalid read/write database target');
                    $variant = array_merge($effective, $settings);
                    unset($variant['read'], $variant['write']);
                    self::assertConfiguration($variant, $environment, $basePath, $allowMysql, $isolatedMysqlDatabase);
                }
            }
        }

        return $effective;
    }

    private static function assertPdo(mixed $pdo, array $configuration, string $basePath): void
    {
        if (!$pdo instanceof PDO) self::reject('the actual PDO is unavailable');
        $driver = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
        if ($driver !== ($configuration['driver'] ?? null)) self::reject('the actual PDO driver differs from the approved configuration');
        if ($driver === 'mysql') {
            $status = $pdo->getAttribute(PDO::ATTR_CONNECTION_STATUS);
            if (!is_string($status) || !preg_match('/^(?:127\.0\.0\.1|localhost|\[?::1\]?)(?:\s|$)/i', $status)) {
                self::reject('the actual MySQL connection is not verifiably loopback');
            }
            if ($pdo->query('SELECT DATABASE()')->fetchColumn() !== ($configuration['database'] ?? null)) {
                self::reject('the actual MySQL database differs from the approved test database');
            }
            return;
        }
        if ($driver !== 'sqlite') self::reject('the actual PDO driver is not permitted');
        foreach ($pdo->query('PRAGMA database_list')->fetchAll(PDO::FETCH_ASSOC) as $database) {
            $file = $database['file'] ?? '';
            if ($file !== '' && !self::isTestingSqlitePath($file, $basePath)) self::reject('the actual SQLite file is outside the testing directory');
            if (($database['name'] ?? '') === 'main' && ($configuration['database'] ?? null) === ':memory:' && $file !== '') {
                self::reject('an in-memory configuration contains a file-backed PDO');
            }
        }
    }

    private static function isTestingSqlitePath(string $path, string $basePath): bool
    {
        $path = str_replace('\\', '/', $path);
        if ($path === '' || str_contains($path, "\0") || in_array('..', explode('/', $path), true)) return false;
        if (!preg_match('/^(?:[a-z]:\/|\/)/i', $path)) $path = rtrim(str_replace('\\', '/', $basePath), '/').'/'.$path;
        $candidate = self::resolveExistingAncestors($path);
        $root = self::resolveExistingAncestors(rtrim(str_replace('\\', '/', $basePath), '/').'/storage/framework/testing');
        $expectedRoot = rtrim(str_replace('\\', '/', (string) realpath($basePath)), '/').'/storage/framework/testing';
        if (PHP_OS_FAMILY === 'Windows') {
            $candidate = strtolower($candidate);
            $root = strtolower($root);
            $expectedRoot = strtolower($expectedRoot);
        }
        return $root === $expectedRoot && str_starts_with($candidate, rtrim($root, '/').'/');
    }

    private static function resolveExistingAncestors(string $path): string
    {
        $remaining = [];
        while (!file_exists($path) && dirname($path) !== $path) {
            array_unshift($remaining, basename($path));
            $path = dirname($path);
        }
        $resolved = realpath($path);
        if ($resolved === false) self::reject('the testing path could not be resolved');
        return rtrim(str_replace('\\', '/', $resolved), '/').($remaining === [] ? '' : '/'.implode('/', $remaining));
    }

    private static function reject(string $reason): never
    {
        throw new RuntimeException('Unsafe test database configuration: '.$reason.'. No test SQL is permitted.');
    }
}
