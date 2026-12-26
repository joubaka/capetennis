<?php

namespace Tests\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Tests\Support\TestingDatabaseSafety;
use Illuminate\Config\Repository;
use Illuminate\Container\Container;
use Illuminate\Database\Connectors\ConnectionFactory;
use Illuminate\Database\DatabaseManager;
use Illuminate\Events\Dispatcher;
use Illuminate\Foundation\Application;
use PDO;

/** Pure configuration tests: no application bootstrap or database connection. */
class TestingDatabaseSafetyTest extends TestCase
{
    #[DataProvider('unsafeConfigurations')]
    public function test_unsafe_effective_targets_are_rejected_without_exposing_credentials(array $configuration, string $environment = 'testing', bool $allowMysql = false, ?string $isolatedMysqlDatabase = null): void
    {
        try {
            TestingDatabaseSafety::assertConfiguration($configuration, $environment, dirname(__DIR__, 2), $allowMysql, $isolatedMysqlDatabase);
            $this->fail('An unsafe database target must be rejected before database work.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('Unsafe test database configuration:', $exception->getMessage());
            $this->assertStringNotContainsString('fixture-secret', $exception->getMessage());
            $this->assertStringNotContainsString('fixture-user', $exception->getMessage());
        }
    }

    public static function unsafeConfigurations(): array
    {
        $mysql = ['driver' => 'mysql', 'database' => 'ct_testing', 'host' => '127.0.0.1'];
        return [
            'local environment even with memory' => [['driver' => 'sqlite', 'database' => ':memory:'], 'local'],
            'production environment' => [$mysql, 'production', true],
            'missing target' => [[]],
            'mysql requires explicit opt-in' => [$mysql],
            'local application database never allowed' => [array_replace($mysql, ['database' => 'ct']), 'testing', true],
            'testing-looking suffix insufficient' => [array_replace($mysql, ['database' => 'ct_testing_backup']), 'testing', true],
            'dedicated target requires exact declaration' => [array_replace($mysql, ['database' => 'ct_testing_stale_save_fixture']), 'testing', true],
            'dedicated declaration cannot authorise application database' => [array_replace($mysql, ['database' => 'ct']), 'testing', true, 'ct'],
            'dedicated target must match declaration' => [array_replace($mysql, ['database' => 'ct_testing_stale_save_other']), 'testing', true, 'ct_testing_stale_save_fixture'],
            'dedicated declaration requires strict prefix' => [array_replace($mysql, ['database' => 'ct_testing_backup']), 'testing', true, 'ct_testing_backup'],
            'dedicated target still requires MySQL opt-in' => [array_replace($mysql, ['database' => 'ct_testing_stale_save_fixture']), 'testing', false, 'ct_testing_stale_save_fixture'],
            'dedicated target cannot use remote host' => [array_replace($mysql, ['database' => 'ct_testing_stale_save_fixture', 'host' => 'remote.example.test']), 'testing', true, 'ct_testing_stale_save_fixture'],
            'dedicated URL cannot escape to application database' => [array_replace($mysql, ['url' => 'mysql://127.0.0.1/ct']), 'testing', true, 'ct_testing_stale_save_fixture'],
            'dedicated read target must also match' => [array_replace($mysql, ['database' => 'ct_testing_stale_save_fixture', 'read' => ['database' => 'ct_testing_stale_save_other']]), 'testing', true, 'ct_testing_stale_save_fixture'],
            'remote MySQL forbidden' => [array_replace($mysql, ['host' => 'database.example.test']), 'testing', true],
            'mixed hosts forbidden' => [array_replace($mysql, ['host' => ['127.0.0.1', 'database.example.test']]), 'testing', true],
            'socket forbidden' => [array_replace($mysql, ['unix_socket' => '/var/run/mysql.sock']), 'testing', true],
            'URL overrides nominal memory target' => [['driver' => 'sqlite', 'database' => ':memory:', 'url' => 'mysql://fixture-user:fixture-secret@127.0.0.1/ct'], 'testing', true],
            'URL query overrides safe database' => [array_replace($mysql, ['url' => 'mysql://127.0.0.1/ct_testing?database=ct']), 'testing', true],
            'read target cannot escape' => [array_replace($mysql, ['read' => ['database' => 'ct']]), 'testing', true],
            'write target cannot escape' => [array_replace($mysql, ['write' => ['host' => 'remote.example.test']]), 'testing', true],
            'read connection list cannot escape' => [array_replace($mysql, ['read' => [['host' => '127.0.0.1'], ['host' => 'remote.example.test']]]), 'testing', true],
            'unsupported database driver' => [['driver' => 'pgsql', 'database' => 'ct_testing', 'host' => '127.0.0.1'], 'testing', true],
            'sqlite blank file' => [['driver' => 'sqlite', 'database' => '']],
            'sqlite application storage forbidden' => [['driver' => 'sqlite', 'database' => 'storage/app.sqlite']],
            'sqlite sibling directory forbidden' => [['driver' => 'sqlite', 'database' => 'storage/framework/testing-other/test.sqlite']],
            'sqlite traversal forbidden' => [['driver' => 'sqlite', 'database' => 'storage/framework/testing/../app.sqlite']],
            'testing directory itself is not a database' => [['driver' => 'sqlite', 'database' => 'storage/framework/testing']],
        ];
    }

    public function test_explicit_disposable_stale_save_database_remains_compatible_with_existing_contention_workflow(): void
    {
        $database = 'ct_testing_stale_save_fixture';
        $effective = TestingDatabaseSafety::assertConfiguration([
            'driver' => 'mysql', 'database' => $database, 'host' => '127.0.0.1',
        ], 'testing', dirname(__DIR__, 2), true, $database);
        $this->assertSame($database, $effective['database']);
    }

    public function test_memory_and_explicit_testing_directory_paths_are_allowed(): void
    {
        $base = dirname(__DIR__, 2);
        foreach ([':memory:', 'storage/framework/testing/guard-fixture.sqlite', $base.'/storage/framework/testing/subdirectory/guard-fixture.sqlite'] as $database) {
            $effective = TestingDatabaseSafety::assertConfiguration(['driver' => 'sqlite', 'database' => $database], 'testing', $base);
            $this->assertSame($database, $effective['database']);
        }
    }

    public function test_mysql_requires_exact_allowlisted_database_and_loopback_even_for_aliases(): void
    {
        $configuration = ['driver' => 'mysql', 'database' => 'ct_testing', 'host' => '127.0.0.1', 'port' => 3307,
            'read' => ['host' => 'localhost'], 'write' => ['host' => '::1']];
        $effective = TestingDatabaseSafety::assertConfiguration($configuration, 'testing', dirname(__DIR__, 2), true);
        $this->assertSame('ct_testing', $effective['database']);
        $this->assertSame('mysql', $effective['driver']);
    }

    public function test_a_safe_mysql_url_is_evaluated_as_mysql_and_still_requires_opt_in(): void
    {
        $effective = TestingDatabaseSafety::assertConfiguration([
            'driver' => 'sqlite', 'database' => ':memory:', 'url' => 'mysql://127.0.0.1/ct_testing',
        ], 'testing', dirname(__DIR__, 2), true);
        $this->assertSame('mysql', $effective['driver']);
        $this->assertSame('ct_testing', $effective['database']);
    }

    public function test_standalone_guard_allows_only_the_approved_memory_pdo_to_write_and_transact(): void
    {
        $this->withGuardedDatabase(function ($app, DatabaseManager $database): void {
            $connection = $database->connection();
            $connection->statement('CREATE TABLE guard_fixture (id INTEGER)');
            $connection->beginTransaction();
            $connection->insert('INSERT INTO guard_fixture (id) VALUES (?)', [1]);
            $connection->commit();
            $this->assertSame(1, (int) $connection->selectOne('SELECT COUNT(*) AS count FROM guard_fixture')->count);
            $this->assertSame('sqlite', $connection->getPdo()->getAttribute(PDO::ATTR_DRIVER_NAME));
        });
    }

    public function test_unsafe_alias_is_rejected_before_its_sqlite_file_is_created(): void
    {
        $path = sys_get_temp_dir().DIRECTORY_SEPARATOR.'ct-unsafe-alias-'.bin2hex(random_bytes(8)).'.sqlite';
        $this->withGuardedDatabase(function ($app, DatabaseManager $database) use ($path): void {
            $app['config']->set('database.connections.unsafe_alias', ['driver' => 'sqlite', 'database' => $path, 'prefix' => '']);
            for ($attempt = 0; $attempt < 2; $attempt++) {
                try {
                    $database->connection('unsafe_alias')->statement('CREATE TABLE forbidden_write (id INTEGER)');
                    $this->fail('A later alias must not bypass the guard, even after catching an earlier rejection.');
                } catch (RuntimeException $exception) {
                    $this->assertStringContainsString('Unsafe test database configuration:', $exception->getMessage());
                }
                $this->assertFileDoesNotExist($path);
            }
        });
    }

    public function test_disconnected_safe_alias_reconnects_before_its_pdo_is_checked(): void
    {
        $this->withGuardedDatabase(function ($app, DatabaseManager $database): void {
            $connection = $database->connection();
            $oldPdo = $connection->getPdo();
            $database->disconnect();
            $this->assertNull($connection->getRawPdo());
            $this->assertSame(1, (int) $connection->selectOne('SELECT 1 AS value')->value);
            $this->assertNotSame($oldPdo, $connection->getPdo());
        });
    }

    public function test_disconnected_alias_rejects_a_reconfigured_unsafe_target_before_reconnect(): void
    {
        $path = sys_get_temp_dir().DIRECTORY_SEPARATOR.'ct-unsafe-reconnect-'.bin2hex(random_bytes(8)).'.sqlite';
        $this->withGuardedDatabase(function ($app, DatabaseManager $database) use ($path): void {
            $connection = $database->connection();
            $connection->getPdo();
            $database->disconnect();
            $app['config']->set('database.connections.sqlite.database', $path);
            try {
                $connection->selectOne('SELECT 1');
                $this->fail('An unsafe replacement target must not reconnect.');
            } catch (RuntimeException $exception) {
                $this->assertStringContainsString('Unsafe test database configuration:', $exception->getMessage());
            }
            $this->assertNull($connection->getRawPdo());
            $this->assertFileDoesNotExist($path);
        });
    }

    public function test_unsafe_cached_pdo_is_rejected_before_write_or_transaction_even_when_configuration_says_memory(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'ct-unsafe-pdo-');
        $this->assertNotFalse($path);
        try {
            $this->withGuardedDatabase(function ($app, DatabaseManager $database) use ($path): void {
                $connection = $database->connection();
                $unsafe = new PDO('sqlite:'.$path);
                $connection->setPdo($unsafe)->setReadPdo($unsafe);
                try {
                    $connection->statement('CREATE TABLE forbidden_write (id INTEGER)');
                    $this->fail('A cached PDO must be inspected before SQL.');
                } catch (RuntimeException $exception) {
                    $this->assertStringContainsString('actual SQLite file is outside', $exception->getMessage());
                }
                $this->assertSame(0, (int) $unsafe->query("SELECT COUNT(*) FROM sqlite_master WHERE name = 'forbidden_write'")->fetchColumn());
                try {
                    $connection->beginTransaction();
                    $this->fail('A cached unsafe PDO must not begin a transaction.');
                } catch (RuntimeException $exception) {
                    $this->assertStringContainsString('actual SQLite file is outside', $exception->getMessage());
                }
                $this->assertFalse($unsafe->inTransaction());
                $connection->setPdo(null)->setReadPdo(null);
            });
        } finally {
            if (is_file($path)) unlink($path);
        }
    }

    public function test_mutating_environment_after_connection_creation_still_blocks_before_any_write(): void
    {
        $this->withGuardedDatabase(function ($app, DatabaseManager $database): void {
            $connection = $database->connection();
            $pdo = $connection->getPdo();
            $app['config']->set('app.env', 'local');
            try {
                $connection->statement('CREATE TABLE forbidden_write (id INTEGER)');
                $this->fail('Changing environment must not bypass an existing connection guard.');
            } catch (RuntimeException $exception) {
                $this->assertStringContainsString('APP_ENV must be testing', $exception->getMessage());
            }
            $this->assertSame(0, (int) $pdo->query("SELECT COUNT(*) FROM sqlite_master WHERE name = 'forbidden_write'")->fetchColumn());
        });
    }

    /** Isolated Illuminate container only: no Laravel bootstrappers, providers, MySQL or RefreshDatabase. */
    private function withGuardedDatabase(callable $assertions): void
    {
        $originalContainer = Container::getInstance();
        $app = new Application(dirname(__DIR__, 2));
        $app->instance('config', new Repository([
            'app' => ['env' => 'testing'],
            'database' => ['default' => 'sqlite', 'connections' => [
                'sqlite' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => ''],
            ]],
        ]));
        $app->instance('events', new Dispatcher($app));
        $database = new DatabaseManager($app, new ConnectionFactory($app));
        $app->instance('db', $database);
        try {
            TestingDatabaseSafety::install($app);
            $assertions($app, $database);
        } finally {
            foreach (array_keys($database->getConnections()) as $name) $database->purge($name);
            Container::setInstance($originalContainer);
        }
    }
}
