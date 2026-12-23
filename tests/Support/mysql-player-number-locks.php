<?php

// Standalone integration regression. Run only against an empty disposable MySQL schema
// after migrating it with the feature-test database setup. Requires performance_schema
// access, proc_open, and permission to create fixtures in that schema.

require dirname(__DIR__, 2).'/vendor/autoload.php';
set_exception_handler(static function (Throwable $error): never {
    fwrite(STDERR, $error->getMessage().PHP_EOL);
    exit(1);
});

if (preg_match('/^ct_testing_stale_save_[a-z0-9_]+$/D', (string) getenv('CT_STALE_SAVE_MYSQL_DATABASE')) !== 1) {
    throw new RuntimeException('Set CT_STALE_SAVE_MYSQL_DATABASE to the dedicated disposable schema.');
}
$app = require dirname(__DIR__, 2).'/bootstrap/app.php';
$app->afterBootstrapping(\Illuminate\Foundation\Bootstrap\LoadConfiguration::class, static function ($app): void {
    $default = $app['config']->get('database.default');
    $connection = (new \Illuminate\Database\ConfigurationUrlParser)->parseConfiguration(
        $app['config']->get("database.connections.{$default}", [])
    );
    if (($connection['database'] ?? null) !== getenv('CT_STALE_SAVE_MYSQL_DATABASE')) {
        throw new RuntimeException('The configured database must match the dedicated contention schema.');
    }
    \Tests\Support\TestingDatabaseSafety::install($app);
});
$app->make(\Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Models\{Player, User};
use App\Services\{PlayerDuplicateService, PlayerNumberService};
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Spatie\Permission\Models\Role;

$database = (string) DB::connection()->getDatabaseName();
if (! app()->environment('testing') || getenv('CT_TEST_ALLOW_MYSQL') !== '1'
    || ! str_starts_with($database, 'ct_testing_') || getenv('CT_STALE_SAVE_MYSQL_DATABASE') !== $database
    || DB::connection()->getDriverName() !== 'mysql') {
    throw new RuntimeException('Use a dedicated migrated ct_testing_stale_save_* MySQL schema in the testing environment.');
}

$version = DB::selectOne('SELECT VERSION() AS server_version, @@transaction_isolation AS session_isolation');
if (! str_starts_with($version->server_version, '8.4.') || $version->session_isolation !== 'REPEATABLE-READ') {
    throw new RuntimeException('This regression requires a clean MySQL 8.4 REPEATABLE READ session.');
}
$numbers = app(PlayerNumberService::class);
if (($argv[1] ?? '') === 'replace') {
    $target = Player::findOrFail($argv[2]);
    $staff = User::findOrFail($argv[3]);
    $token = $numbers->replacementSnapshot($target, $numbers->activeNumber($target));
    try {
        $numbers->replaceAfterBirthYearCorrection($target, $staff, $token, 'Fictional staff correction');
        throw new RuntimeException('Replacement incorrectly succeeded.');
    } catch (ValidationException $error) {
        if (! str_contains($error->errors()['number'][0] ?? '', 'possible duplicates')) {
            throw $error;
        }
        echo 'Current read found the committed duplicate', PHP_EOL;
        exit;
    }
}

$independentConfig = DB::connection()->getConfig();
$independentConfig['name'] = 'ct_number_lock_concurrent_writer';
$independent = DB::build($independentConfig);
$independent->selectOne('SELECT DATABASE()');
$pdo = $independent->getPdo();
$pdo->exec('SET SESSION innodb_lock_wait_timeout = 1');
$staff = User::factory()->create()->assignRole(Role::findOrCreate('super-user', 'web'));
$suffix = bin2hex(random_bytes(4));
$target = Player::factory()->create(['name' => 'Rowlock', 'surname' => 'Target '.$suffix, 'dateOfBirth' => '1979-06-01', 'email' => 'locking-target-'.$suffix.'@example.test']);
$candidate = Player::factory()->create(['name' => 'Independent', 'surname' => 'Candidate '.$suffix, 'dateOfBirth' => '1980-06-01', 'email' => 'locking-other-'.$suffix.'@example.test']);
$oldNumber = $numbers->submit($target, $staff, $numbers->snapshot($target), staffReason: 'Fictional verification');
$target->update(['dateOfBirth' => '1980-06-01']);

DB::transaction(function () use ($target, $candidate, $pdo) {
    $locked = Player::whereKey($target->id)->lockForUpdate()->firstOrFail();
    if (app(PlayerDuplicateService::class)->hasUnresolvedForNumberIssuance($locked)) {
        throw new RuntimeException('Unexpected duplicate.');
    }
    // Independent writes bypass the issuance service and must still wait on the matching indexes.
    $writes = [
        'contact+DOB update' => [
            'UPDATE players SET email = ?, identity_email_dob_hash = ? WHERE id = ?',
            [$locked->email, $locked->identity_email_dob_hash, $candidate->id],
        ],
        'name insert' => [
            'INSERT INTO players (name, surname, dateOfBirth, identity_name_hash) VALUES (?, ?, ?, ?)',
            [$locked->name, $locked->surname, $locked->dateOfBirth, $locked->identity_name_hash],
        ],
    ];
    foreach ($writes as $label => [$sql, $bindings]) {
        try {
            $pdo->prepare($sql)->execute($bindings);
            throw new RuntimeException("Matching {$label} did not wait.");
        } catch (PDOException $error) {
            if (($error->errorInfo[1] ?? null) !== 1205) {
                throw $error;
            }
            echo "Concurrent {$label} waited for the locked candidate range", PHP_EOL;
        }
    }
});

DB::beginTransaction();
$process = null;
try {
    $candidate->update(['email' => $target->email]);
    $process = proc_open([PHP_BINARY, __FILE__, 'replace', (string) $target->id, (string) $staff->id],
        [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, base_path());
    if (! is_resource($process)) {
        throw new RuntimeException('Unable to launch second test writer.');
    }
    $waiting = false;
    for ($attempt = 0; $attempt < 150; $attempt++) {
        $waits = $pdo->prepare('SELECT COUNT(*) FROM performance_schema.data_lock_waits AS waits
            JOIN performance_schema.data_locks AS locks ON locks.ENGINE_LOCK_ID = waits.REQUESTING_ENGINE_LOCK_ID
            WHERE locks.OBJECT_SCHEMA = ? AND locks.OBJECT_NAME = ?');
        $waits->execute([$database, 'players']);
        if ((int) $waits->fetchColumn() > 0) {
            $waiting = true;
            break;
        }
        usleep(100000);
    }
    if (! $waiting) {
        throw new RuntimeException('Replacement did not enter a verified database lock wait.');
    }
    echo 'Replacement waited for the in-flight contact edit', PHP_EOL;
    DB::commit();
    echo stream_get_contents($pipes[1]);
    echo stream_get_contents($pipes[2]);
    foreach ($pipes as $pipe) fclose($pipe);
    $exit = proc_close($process);
    if ($exit !== 0 || $numbers->activeNumber($target) !== $oldNumber) {
        throw new RuntimeException('Replacement should leave the old number active.');
    }
} finally {
    if (DB::transactionLevel() > 0) DB::rollBack();
    if (is_resource($process)) proc_terminate($process);
}

DB::statement('SET SESSION TRANSACTION ISOLATION LEVEL READ COMMITTED');
try {
    $token = $numbers->replacementSnapshot($target->fresh(), $oldNumber);
    $numbers->replaceAfterBirthYearCorrection($target, $staff, $token, 'Fictional staff correction');
    throw new RuntimeException('READ COMMITTED replacement did not fail closed.');
} catch (ValidationException $error) {
    if (! str_contains($error->errors()['number'][0] ?? '', 'lock the player identity indexes')) {
        throw $error;
    }
    if ($numbers->activeNumber($target) !== $oldNumber) {
        throw new RuntimeException('The old number changed despite unsafe isolation.');
    }
    echo 'READ COMMITTED failed closed and kept the active number', PHP_EOL;
}
