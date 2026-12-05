<?php

namespace Tests\Feature\Draw;

use App\Models\{CategoryEvent, Draw, Event, Fixture, FixtureResult, FlexibleMonradDraw, OrderOfPlay, Player, Registration, User, Venue};
use App\Services\Scheduling\EventVenueScheduleService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class FeedInReadyFirstScheduleTest extends TestCase
{
    use RefreshDatabase;

    public function test_http_preview_and_private_apply_put_known_pairs_before_waiting_pairs_across_all_six_draws(): void
    {
        [$event, $venue] = $this->event();
        $draws = [];
        foreach (['U11 boys', 'U11 girls', 'U12 boys', 'U12 girls', 'U13 boys', 'U13 girls'] as $index => $name) {
            $draws[] = $this->draw($event, $venue, $name, $index % 2 === 1);
        }
        $options = $this->planningOptions($draws, $venue);
        $before = $this->snapshot();
        $preview = $this->postJson(route('backend.event-venue-schedule.preview', $event), $options)->assertOk()->json();
        $this->assertCount(6, $preview['matches']);
        $this->assertSame([], $preview['unscheduled']);
        $this->assertSame($before, $this->snapshot(), 'Preview must not alter fixtures, scores or schedules.');
        $times = collect($preview['matches'])->keyBy('draw_id');
        foreach ([1, 3, 5] as $index) $this->assertLessThan($times[$draws[0][0]->id]['scheduled_at'], $times[$draws[$index][0]->id]['scheduled_at']);
        $this->assertSame('2026-12-06 08:00:00', $times[$draws[1][0]->id]['scheduled_at']);
        $saturday = DB::table('order_of_plays')->whereDate('time', '2026-12-05')->orderBy('id')->get()->toJson();
        $scores = DB::table('fixture_results')->orderBy('id')->get()->toJson();
        $applied = $this->postJson(route('backend.event-venue-schedule.apply', $event), $options + ['revision' => $preview['revision']]);
        $this->assertSame(200, $applied->status(), $applied->getContent());
        $applied->assertJsonPath('count', 6);
        $this->assertSame($saturday, DB::table('order_of_plays')->whereDate('time', '2026-12-05')->orderBy('id')->get()->toJson());
        $this->assertSame($scores, DB::table('fixture_results')->orderBy('id')->get()->toJson());
        $this->assertDatabaseCount('published_schedule_assignments', 0);
        foreach ($preview['matches'] as $row) $this->assertDatabaseHas('order_of_plays', ['fixture_id' => $row['fixture_id'], 'time' => $row['scheduled_at'], 'court' => $row['court']]);
    }

    public function test_explicit_eight_am_ready_pair_ignores_only_unrelated_base_matches(): void
    {
        [$event, $venue] = $this->event();
        $draw = $this->draw($event, $venue, 'Ready girls', true);
        $options = $this->planningOptions([$draw], $venue);
        $options['preview_moves'] = [['fixture_key' => 'individual:'.$draw[1]->id,
            'scheduled_at' => '2026-12-06 08:00:00', 'venue_id' => $venue->id, 'court' => '1']];
        $preview = app(EventVenueScheduleService::class)->preview($event, $options);
        $this->assertSame('2026-12-06 08:00:00', $preview['matches'][0]['scheduled_at']);
        $nodes = app(EventVenueScheduleService::class)->rainDelayNodes($event);
        $this->assertEqualsCanonicalizing(array_map(fn ($fixture) => 'individual:'.$fixture->id, array_slice($draw[2], 0, 2)), $nodes['individual:'.$draw[1]->id]['dependencies']);
        $this->assertNotContains('individual:'.$draw[2][2]->id, $nodes['individual:'.$draw[1]->id]['dependencies']);
    }

    public function test_existing_sunday_slots_replan_known_pairs_first_without_changing_saturday_or_published_times(): void
    {
        [$event, $venue] = $this->event();
        $draws = [];
        foreach (['U11 boys', 'U11 girls', 'U12 boys', 'U12 girls', 'U13 boys', 'U13 girls'] as $index => $name) {
            $draw = $this->draw($event, $venue, $name, $index % 2 === 1);
            $time = '2026-12-06 '.str_pad((string) (8 + $index), 2, '0', STR_PAD_LEFT).':00:00';
            OrderOfPlay::create(['fixture_id' => $draw[1]->id, 'draw_id' => $draw[0]->id,
                'venue_id' => $venue->id, 'court' => '1', 'time' => $time, 'duration_minutes' => 60]);
            DB::table('published_schedule_assignments')->insert(['event_id' => $event->id, 'draw_id' => $draw[0]->id,
                'fixture_kind' => 'individual', 'fixture_id' => $draw[1]->id, 'scheduled_at' => $time,
                'venue_id' => $venue->id, 'court' => '1', 'duration' => 60, 'published_at' => now()]);
            $draws[] = $draw;
        }
        $options = $this->planningOptions($draws, $venue);
        $options['reschedule_existing'] = true;
        $this->assertFalse(app(\App\Services\Scheduling\DayBatchSlotReview::class)->supports($event, $options));
        $before = $this->snapshot();
        $saturday = DB::table('order_of_plays')->whereDate('time', '2026-12-05')->orderBy('id')->get()->toJson();
        $public = DB::table('published_schedule_assignments')->orderBy('id')->get()->toJson();
        $scores = DB::table('fixture_results')->orderBy('id')->get()->toJson();
        $preview = $this->postJson(route('backend.event-venue-schedule.preview', $event), $options)->assertOk()->json();
        $this->assertSame($before, $this->snapshot());
        $this->assertCount(6, $preview['matches']);
        $rows = collect($preview['matches'])->keyBy('draw_id');
        $this->assertSame('2026-12-06 08:00:00', $rows[$draws[1][0]->id]['scheduled_at']);
        foreach ([1, 3, 5] as $index) $this->assertLessThan($rows[$draws[0][0]->id]['scheduled_at'], $rows[$draws[$index][0]->id]['scheduled_at']);
        $applied = $this->postJson(route('backend.event-venue-schedule.apply', $event), $options + ['revision' => $preview['revision']]);
        $this->assertSame(200, $applied->status(), $applied->getContent());
        $applied->assertJsonPath('count', 6);
        $this->assertSame($saturday, DB::table('order_of_plays')->whereDate('time', '2026-12-05')->orderBy('id')->get()->toJson());
        $this->assertSame($public, DB::table('published_schedule_assignments')->orderBy('id')->get()->toJson());
        $this->assertSame($scores, DB::table('fixture_results')->orderBy('id')->get()->toJson());
        $this->assertSame($before['flexible_monrad_draws'], $this->snapshot()['flexible_monrad_draws']);
        foreach ($preview['matches'] as $row) $this->assertDatabaseHas('order_of_plays', ['fixture_id' => $row['fixture_id'], 'time' => $row['scheduled_at'], 'court' => $row['court']]);
    }

    public function test_unresolved_pair_still_waits_for_its_own_feeder_and_player_rest(): void
    {
        [$event, $venue] = $this->event();
        $draw = $this->draw($event, $venue, 'Waiting boys', false);
        $draw[2][0]->orderOfPlay()->update(['time' => '2026-12-06 09:00:00']);
        $options = $this->planningOptions([$draw], $venue);
        $preview = app(EventVenueScheduleService::class)->preview($event, $options);
        $this->assertGreaterThanOrEqual('2026-12-06 10:30:00', $preview['matches'][0]['scheduled_at']);
        $options['preview_moves'] = [['fixture_key' => 'individual:'.$draw[1]->id,
            'scheduled_at' => '2026-12-06 08:00:00', 'venue_id' => $venue->id, 'court' => '1']];
        $this->expectException(\InvalidArgumentException::class);
        app(EventVenueScheduleService::class)->preview($event, $options);
    }

    public function test_rolling_and_legacy_fixed_draws_retain_their_existing_prerequisites(): void
    {
        foreach (['rolling', 'legacy'] as $mode) {
            [$event, $venue] = $this->event();
            $draw = $this->draw($event, $venue, $mode, true);
            $record = $draw[0]->flexibleMonrad;
            if ($mode === 'rolling') {
                $graph = $record->graph;
                $graph['rolling_challenges'] = true;
                $record->update(['graph' => $graph]);
            } else {
                $draft = $record->draft;
                $draft['mode'] = 'custom_monrad';
                $record->update(['draft' => $draft]);
            }
            $nodes = app(EventVenueScheduleService::class)->rainDelayNodes($event);
            $node = $nodes['individual:'.$draw[1]->id];
            $this->assertContains('individual:'.$draw[2][2]->id, $node['dependencies']);
            $this->assertArrayNotHasKey('day_unknown_pair_priority', $node);
        }
    }

    public function test_locked_review_rejects_conflicting_nonempty_assignment_or_changed_feeder_booking_atomically(): void
    {
        foreach (['assignment', 'booking'] as $change) {
            [$event, $venue] = $this->event();
            $draw = $this->draw($event, $venue, 'Protected girls', true);
            $options = $this->planningOptions([$draw], $venue);
            $service = app(EventVenueScheduleService::class);
            $preview = $service->preview($event, $options);
            if ($change === 'assignment') $draw[1]->update(['registration1_id' => $draw[2][0]->registration2_id]);
            else $draw[2][0]->orderOfPlay()->update(['time' => '2026-12-06 09:00:00']);
            $before = $this->snapshot();
            try {
                $service->apply($event, $options, $preview['revision']);
                $this->fail('Changed assignment or booking must reject.');
            } catch (\InvalidArgumentException $error) {
                $this->assertStringContainsString($change === 'assignment' ? 'conflicting participant' : 'changed', $error->getMessage());
            }
            $this->assertSame($before, $this->snapshot());
        }
    }

    public function test_partial_feeder_never_counts_as_a_known_pair(): void
    {
        [$event, $venue] = $this->event();
        $draw = $this->draw($event, $venue, 'Partial boys', true);
        $draw[2][0]->update(['match_status' => 2]);
        $nodes = app(EventVenueScheduleService::class)->rainDelayNodes($event);
        $this->assertSame(1, $nodes['individual:'.$draw[1]->id]['day_unknown_pair_priority']);
        $this->assertContains('individual:'.$draw[2][0]->id, $nodes['individual:'.$draw[1]->id]['dependencies']);
    }

    private function event(): array
    {
        $event = Event::factory()->create(['start_date' => '2026-12-05', 'end_date' => '2026-12-06']);
        $venue = Venue::forceCreate(['name' => 'Fictional shared court']);
        $event->venues()->attach($venue->id, ['num_courts' => 1]);
        \Spatie\Permission\Models\Role::findOrCreate('admin', 'web');
        $actor = User::factory()->create()->assignRole('admin');
        DB::table('event_admins')->insert(['event_id' => $event->id, 'user_id' => $actor->id]);
        $this->actingAs($actor);
        return [$event, $venue];
    }

    private function draw(Event $event, Venue $venue, string $name, bool $ready): array
    {
        $category = CategoryEvent::factory()->create(['event_id' => $event->id]);
        $draw = Draw::factory()->create(['event_id' => $event->id, 'category_event_id' => $category->id, 'drawName' => $name]);
        $draw->settings()->create(['workflow' => 'feed_in_monrad', 'num_sets' => 1]);
        $draw->venues()->attach($venue->id, ['num_courts' => 1]);
        $registrations = Registration::factory()->count(6)->create();
        foreach ($registrations as $registration) {
            $registration->players()->attach(Player::factory()->create()->id);
            $registration->categoryEvents()->attach($category->id, ['status' => 'registered', 'payment_status_id' => 1]);
        }
        $nodes = []; $map = []; $fixtures = []; $positions = [];
        foreach (['a', 'b', 'c'] as $index => $key) {
            $pair = $registrations->slice($index * 2, 2)->pluck('id')->values()->all();
            $fixture = Fixture::factory()->create(['draw_id' => $draw->id, 'stage' => 'FM', 'match_nr' => $index + 1,
                'registration1_id' => $pair[0], 'registration2_id' => $pair[1], 'match_status' => $ready && $index < 2 ? 1 : 0,
                'winner_registration' => $ready && $index < 2 ? $pair[0] : null]);
            if ($ready && $index < 2) FixtureResult::factory()->create(['fixture_id' => $fixture->id,
                'registration1_score' => 6, 'registration2_score' => 2, 'winner_registration' => $pair[0], 'loser_registration' => $pair[1]]);
            $nodes[$key] = ['sources' => array_map(fn ($id) => ['type' => 'player', 'id' => $id], $pair),
                'section' => 'Main draw', 'round' => 1, 'label' => 'Base match', 'path' => null];
            $map[$key] = $fixture->id; $fixtures[] = $fixture;
            $positions[$index * 2 + 1] = ['type' => 'winner', 'match' => $key];
            $positions[$index * 2 + 2] = ['type' => 'loser', 'match' => $key];
            if ($index < 2) OrderOfPlay::create(['fixture_id' => $fixture->id, 'draw_id' => $draw->id,
                'venue_id' => $venue->id, 'court' => '1', 'time' => '2026-12-05 '.($index === 0 ? '08' : '10').':00:00', 'duration_minutes' => 60]);
        }
        $challenge = Fixture::factory()->create(['draw_id' => $draw->id, 'stage' => 'FM', 'match_nr' => 100]);
        $nodes['challenge_2'] = ['sources' => [['type' => 'winner', 'match' => 'a', 'base_position' => 1], ['type' => 'winner', 'match' => 'b', 'base_position' => 3]],
            'prerequisites' => ['a', 'b', 'c'], 'challenge_positions' => [2, 3], 'section' => 'Challenge play-offs', 'round' => 1, 'label' => 'Challenge', 'path' => null];
        $map['challenge_2'] = $challenge->id;
        FlexibleMonradDraw::create(['draw_id' => $draw->id, 'revision' => 1,
            'draft' => ['mode' => 'feed_in_monrad', 'size' => 8, 'slots' => []],
            'graph' => ['players' => $registrations->pluck('id')->all(), 'positions' => $positions, 'base_positions' => $positions,
                'nodes' => $nodes, 'challenge_playoffs' => true, 'challenge_pairs' => [2]], 'fixture_map' => $map]);
        return [$draw->fresh(), $challenge, $fixtures];
    }

    private function planningOptions(array $draws, Venue $venue): array
    {
        $service = app(EventVenueScheduleService::class);
        return ['day_batch' => true, 'full_day_scope' => '2026-12-06', 'start' => '2026-12-06 08:00', 'end' => '2026-12-06 22:00',
            'draw_ids' => array_map(fn ($row) => $row[0]->id, $draws), 'draw_order' => array_map(fn ($row) => $row[0]->id, $draws), 'draw_order_mode' => 'mixed',
            'draw_rounds' => array_map(fn ($row) => ['draw_id' => $row[0]->id, 'rounds' => [$service->programmeFixtureRounds($row[0])[$row[1]->id]]], $draws),
            'selected_fixture_keys' => array_map(fn ($row) => 'individual:'.$row[1]->id, $draws), 'venue_ids' => [$venue->id], 'day_court_labels' => [$venue->id => ['1']],
            'duration' => 60, 'wave_minutes' => 90, 'player_rest' => 30, 'court_gap' => 0, 'reschedule_existing' => false];
    }

    private function snapshot(): array
    {
        return collect(['fixtures', 'fixture_results', 'order_of_plays', 'flexible_monrad_draws', 'published_schedule_assignments'])
            ->mapWithKeys(fn ($table) => [$table => DB::table($table)->orderBy('id')->get()->toJson()])->all();
    }
}

