<?php

namespace Tests\Feature\Draw;

use App\Models\{CategoryEvent, Draw, Event, Fixture, OrderOfPlay, Player, Registration, User, Venue};
use App\Services\Draw\FlexibleMonradService;
use App\Services\Scheduling\EventVenueScheduleService;
use Illuminate\Support\Facades\{Cache, DB};
use PHPUnit\Framework\Attributes\DataProvider;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/** Committed two-process contention; only the explicitly selected disposable MySQL instance. */
class DayBatchSlotReviewMySqlTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        if (getenv('CT_DAY_BATCH_MYSQL') !== '1') $this->markTestSkipped('Requires dedicated day-batch MySQL instance.');
        $this->assertSame('testing', app()->environment());
        $this->assertSame('mysql', DB::getDriverName());
        $this->assertSame('127.0.0.1', config('database.connections.mysql.host'));
        $this->assertSame('3307', (string) config('database.connections.mysql.port'));
        $this->assertSame('ct_testing', config('database.connections.mysql.database'));
        $this->assertSame('ct_testing', DB::selectOne('SELECT DATABASE() AS db')->db);
        DB::statement('SET SESSION TRANSACTION ISOLATION LEVEL REPEATABLE READ');
        $this->assertSame('REPEATABLE-READ', DB::selectOne('SELECT @@transaction_isolation AS level')->level);
        config(['database.connections.day_batch_observer' => config('database.connections.mysql')]);
        foreach (array_keys(config('mail.mailers', [])) as $mailer) config(["mail.mailers.$mailer" => ['transport' => 'array']]);
        config(['mail.default' => 'array', 'cache.default' => 'array']);
    }

    public static function currentStates(): array
    {
        return ['routine completed source' => [false], 'selected match now started' => [true]];
    }

    #[DataProvider('currentStates')]
    public function test_waiting_review_uses_committed_results_and_retains_exact_slots(bool $selectedStarted): void
    {
        [$event, $draw, $earlier, $selected, $options] = $this->context();
        $service = app(EventVenueScheduleService::class);
        $preview = $service->preview($event, $options);
        $this->assertCount(2, $preview['matches']);
        $this->assertSame([], $preview['unscheduled']);
        $cacheKey = 'day-batch-slot-review:'.$event->id.':'.auth()->id().':'.$preview['revision'];
        $review = Cache::get($cacheKey);
        $this->assertIsArray($review);
        $today = DB::table('order_of_plays')->where('draw_id', $draw->id)->orderBy('id')->get()->toJson();
        $published = DB::table('published_schedule_assignments')->orderBy('id')->get()->toJson();
        $process = null; $pipes = [];
        try {
            DB::beginTransaction();
            // Apply first locks the first venue, then event/draw/fixture rows.
            Venue::orderBy('id')->limit(1)->lockForUpdate()->get();
            Event::whereKey($event->id)->lockForUpdate()->firstOrFail();
            app(FlexibleMonradService::class)->score($draw, $earlier[0]->id, [[6, 2]], $draw->flexibleMonrad()->value('revision'), false);
            if ($selectedStarted) Fixture::whereKey($selected[0])->update(['match_status' => 2]);
            $results = DB::table('fixture_results')->whereIn('fixture_id', $draw->drawFixtures()->select('id'))->orderBy('id')->get()->toJson();
            $appliedAudits = DB::table('draw_audit_logs')->where('draw_id', $draw->id)->where('action', 'event_venue_schedule_applied')->count();
            $ipc = storage_path('framework/testing/day-batch-mysql-ipc');
            if (!is_dir($ipc)) mkdir($ipc, 0755, true);
            $name = bin2hex(random_bytes(8));
            $outputPath = $ipc.'/'.$name.'.out'; $errorPath = $ipc.'/'.$name.'.err';
            file_put_contents($outputPath, ''); file_put_contents($errorPath, '');
            $process = proc_open([PHP_BINARY, base_path('tests/Support/day-batch-slot-review-mysql-worker.php')],
                [['pipe', 'r'], ['file', $outputPath, 'a'], ['file', $errorPath, 'a']], $pipes, base_path());
            $this->assertIsResource($process);
            fwrite($pipes[0], json_encode(['event_id' => $event->id, 'actor_id' => auth()->id(), 'options' => $options,
                'revision' => $preview['revision'], 'cache_key' => $cacheKey, 'review' => base64_encode(serialize($review))], JSON_THROW_ON_ERROR));
            fclose($pipes[0]);
            $connectionId = null; $deadline = microtime(true) + 15;
            do {
                foreach (explode("\n", file_get_contents($outputPath)) as $line) $connectionId ??= json_decode($line, true)['connection_id'] ?? null;
                if ($connectionId || !proc_get_status($process)['running']) break;
                usleep(20000);
            } while (microtime(true) < $deadline);
            $this->assertNotNull($connectionId, 'Worker did not connect: '.file_get_contents($errorPath));
            $waiting = false; $deadline = microtime(true) + 10;
            do {
                $wait = DB::connection('day_batch_observer')->selectOne('SELECT COUNT(*) AS total FROM performance_schema.data_lock_waits w '
                    .'JOIN performance_schema.threads t ON t.THREAD_ID = w.REQUESTING_THREAD_ID WHERE t.PROCESSLIST_ID = ?', [$connectionId]);
                if ((int) $wait->total > 0) { $waiting = true; break; }
                if (!proc_get_status($process)['running']) break;
                usleep(20000);
            } while (microtime(true) < $deadline);
            $this->assertTrue($waiting, 'Expected actual InnoDB wait: '.file_get_contents($outputPath).file_get_contents($errorPath));
            DB::commit();
            $deadline = microtime(true) + 15;
            do {
                $status = proc_get_status($process);
                if (!$status['running']) break;
                usleep(20000);
            } while (microtime(true) < $deadline);
            $this->assertFalse($status['running'], 'Worker failed to finish after commit');
            $responses = array_values(array_filter(array_map(fn ($line) => json_decode($line, true), explode("\n", file_get_contents($outputPath)))));
            $response = end($responses);
            $this->assertSame($selectedStarted ? 422 : 200, $response['status'] ?? null, file_get_contents($outputPath).file_get_contents($errorPath));
            if ($selectedStarted) {
                $this->assertStringContainsString('started', $response['message']);
                $this->assertSame(0, OrderOfPlay::whereIn('fixture_id', $selected)->count());
            } else {
                $this->assertSame(2, $response['count']);
                $saved = OrderOfPlay::whereIn('fixture_id', $selected)->get()->map(fn ($slot) => [$slot->fixture_id, $slot->draw_id, $slot->time, (int) $slot->venue_id, (string) $slot->court, (int) $slot->duration_minutes, (int) $slot->gap_minutes])->sortBy(0)->values()->all();
                $expected = collect($preview['matches'])->map(fn ($row) => [$row['fixture_id'], $row['draw_id'], $row['scheduled_at'], (int) $row['venue_id'], (string) $row['court'], (int) $row['duration'], (int) $row['court_gap']])->sortBy(0)->values()->all();
                $this->assertSame($expected, $saved, 'Save must retain exactly the reviewed Sunday tuples');
            }
            $this->assertSame($today, DB::table('order_of_plays')->where('draw_id', $draw->id)->whereNotIn('fixture_id', $selected)->orderBy('id')->get()->toJson());
            $this->assertSame($published, DB::table('published_schedule_assignments')->orderBy('id')->get()->toJson());
            $this->assertSame($results, DB::table('fixture_results')->whereIn('fixture_id', $draw->drawFixtures()->select('id'))->orderBy('id')->get()->toJson());
            $this->assertSame($appliedAudits + ($selectedStarted ? 0 : 1), DB::table('draw_audit_logs')->where('draw_id', $draw->id)->where('action', 'event_venue_schedule_applied')->count());
        } finally {
            if (is_resource($process)) {
                if (proc_get_status($process)['running']) proc_terminate($process);
                foreach ($pipes as $pipe) if (is_resource($pipe)) fclose($pipe);
                proc_close($process);
            }
            while (DB::transactionLevel() > 0) DB::rollBack();
            DB::disconnect('day_batch_observer');
        }
    }

    private function context(): array
    {
        $event = Event::factory()->create(['start_date' => '2026-12-05', 'end_date' => '2026-12-06', 'result_notifications_enabled' => false]);
        $venue = Venue::forceCreate(['name' => 'Fictional reviewed courts']);
        $event->venues()->attach($venue->id, ['num_courts' => 6]);
        Role::findOrCreate('admin', 'web');
        $actor = User::factory()->create()->assignRole('admin');
        DB::table('event_admins')->insert(['event_id' => $event->id, 'user_id' => $actor->id]);
        $this->actingAs($actor);
        $category = CategoryEvent::factory()->create(['event_id' => $event->id]);
        $draw = Draw::factory()->create(['event_id' => $event->id, 'category_event_id' => $category->id]);
        $draw->settings()->create(['workflow' => 'custom_monrad', 'num_sets' => 1]);
        $draw->venues()->attach($venue->id, ['num_courts' => 6]);
        $slots = [];
        foreach (Registration::factory()->count(4)->create() as $index => $registration) {
            $registration->categoryEvents()->attach($category->id, ['status' => 'registered', 'payment_status_id' => 1]);
            $registration->players()->attach(Player::factory()->create()->id);
            $slots[strtr(str_pad(decbin($index), 2, '0', STR_PAD_LEFT), ['0' => 'a', '1' => 'b'])] = ['type' => 'player', 'id' => $registration->id];
        }
        $monrad = app(FlexibleMonradService::class);
        $monrad->save($draw, ['size' => 4, 'slots' => $slots], 0); $record = $monrad->generate($draw, 1);
        $fixtures = Fixture::whereIn('id', array_values($record->fixture_map))->orderBy('match_nr')->get();
        $selected = $fixtures->take(-2)->pluck('id')->all(); $earlier = $fixtures->take(2)->values();
        foreach ($earlier as $index => $fixture) OrderOfPlay::create(['fixture_id' => $fixture->id, 'draw_id' => $draw->id,
            'venue_id' => $venue->id, 'court' => (string) ($index + 1), 'time' => '2026-12-05 08:00:00', 'duration_minutes' => 60, 'gap_minutes' => 0]);
        $rounds = app(EventVenueScheduleService::class)->programmeFixtureRounds($draw);
        $options = ['day_batch' => true, 'full_day_scope' => '2026-12-06', 'start' => '2026-12-06 08:00', 'end' => '2026-12-06 22:00',
            'draw_ids' => [$draw->id], 'draw_order' => [$draw->id], 'draw_order_mode' => 'mixed',
            'draw_rounds' => [['draw_id' => $draw->id, 'rounds' => array_values(array_unique(array_intersect_key($rounds, array_flip($selected))))]],
            'selected_fixture_keys' => array_map(fn ($id) => 'individual:'.$id, $selected), 'venue_ids' => [$venue->id],
            'day_court_labels' => [$venue->id => ['1', '2', '3', '4', '5', '6']], 'duration' => 60, 'wave_minutes' => 90,
            'player_rest' => 30, 'court_gap' => 0, 'reschedule_existing' => false];
        return [$event, $draw, $earlier, $selected, $options];
    }
}
