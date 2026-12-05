<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli' || getenv('CT_DAY_BATCH_MYSQL') !== '1' || getenv('APP_ENV') !== 'testing'
    || getenv('DB_CONNECTION') !== 'mysql' || getenv('DB_HOST') !== '127.0.0.1'
    || getenv('DB_PORT') !== '3307' || getenv('DB_DATABASE') !== 'ct_testing'
    || getenv('DB_URL') || getenv('DATABASE_URL')) exit(1);

require dirname(__DIR__, 2).'/vendor/autoload.php';
$app = require dirname(__DIR__, 2).'/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
try {
    if (config('database.default') !== 'mysql' || config('database.connections.mysql.host') !== '127.0.0.1'
        || (string) config('database.connections.mysql.port') !== '3307'
        || Illuminate\Support\Facades\DB::selectOne('SELECT DATABASE() AS db')->db !== 'ct_testing') throw new RuntimeException('Invalid isolated database');
    foreach (array_keys(config('mail.mailers', [])) as $mailer) config(["mail.mailers.$mailer" => ['transport' => 'array']]);
    config(['mail.default' => 'array', 'cache.default' => 'array', 'session.driver' => 'array']);
    Illuminate\Support\Facades\DB::statement('SET SESSION innodb_lock_wait_timeout = 15');
    Illuminate\Support\Facades\DB::statement('SET SESSION TRANSACTION ISOLATION LEVEL REPEATABLE READ');
    $input = json_decode(stream_get_contents(STDIN), true, flags: JSON_THROW_ON_ERROR);
    Illuminate\Support\Facades\Auth::guard()->setUser(App\Models\User::findOrFail($input['actor_id']));
    Illuminate\Support\Facades\Cache::put($input['cache_key'], unserialize(base64_decode($input['review'], true), ['allowed_classes' => false]), 1800);
    $event = App\Models\Event::findOrFail($input['event_id']);
    echo json_encode(['connection_id' => (int) Illuminate\Support\Facades\DB::selectOne('SELECT CONNECTION_ID() AS id')->id])."\n";
    flush();
    try {
        $result = app(App\Services\Scheduling\EventVenueScheduleService::class)->apply($event, $input['options'], $input['revision']);
        echo json_encode(['status' => 200, 'count' => $result['count']])."\n";
    } catch (InvalidArgumentException $error) {
        echo json_encode(['status' => 422, 'message' => $error->getMessage()])."\n";
    }
} catch (Throwable $error) {
    fwrite(STDERR, get_class($error).': '.$error->getMessage()."\n");
    exit(1);
}
