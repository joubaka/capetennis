<?php

namespace Tests\Feature\Draw;

use App\Models\{Draw, Event, Fixture, OrderOfPlay, Registration, User, Venue};
use App\Services\Scheduling\EventVenueScheduleService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class TimedMatchSchedulingTest extends TestCase
{
    use RefreshDatabase;

    public function test_day_batch_honors_entered_timing_in_preview_move_and_apply_without_changing_draw_defaults(): void
    {
        [$event, $venue, $draw] = $this->setupDraw();
        $event->update(['start_date' => '2026-09-10', 'end_date' => '2026-09-10']);
        $fixtures = collect([$this->fixture($draw), $this->fixture($draw, 2)]);
        $options = array_replace($this->schedulingOptions(), [
            'day_batch' => true, 'full_day_scope' => '2026-09-10',
            'draw_ids' => [$draw->id], 'draw_order' => [$draw->id], 'draw_order_mode' => 'mixed',
            'draw_rounds' => [['draw_id' => $draw->id, 'rounds' => [1]]],
            'selected_fixture_keys' => $fixtures->map(fn ($fixture) => 'individual:'.$fixture->id)->all(),
            'venue_ids' => [$venue->id], 'day_court_labels' => [$venue->id => ['1']],
            'duration' => 15, 'court_gap' => 0, 'player_rest' => 0,
        ]);
        $service = app(EventVenueScheduleService::class);
        $preview = $service->preview($event, $options);
        $this->assertSame([], $preview['unscheduled']);
        $this->assertSame(['2026-09-10 08:00:00', '2026-09-10 08:15:00'], array_column($preview['matches'], 'scheduled_at'));
        $this->assertSame([15, 15], array_column($preview['matches'], 'duration'));
        $this->assertSame([0, 0], array_column($preview['matches'], 'court_gap'));
        $first = $preview['matches'][0];
        $report = app(\App\Services\Scheduling\ScheduleMoveConflictService::class)->report($event, $options, $preview,
            ['fixture_key' => $first['fixture_key'], 'scheduled_at' => $first['scheduled_at'], 'venue_id' => $venue->id, 'court' => '1'],
            'Synthetic move explanation', false);
        $this->assertNotContains('court', array_column($report['issues'], 'type'));
        $last = $preview['matches'][1];
        $move = ['fixture_key' => $last['fixture_key'], 'scheduled_at' => '2026-09-10 08:30:00', 'venue_id' => $venue->id, 'court' => '1'];
        $movedOptions = $service->preservePreviewOptions($options, $preview, $move);
        $moved = $service->preview($event, $movedOptions);
        $this->assertSame([15, 15], array_column($moved['matches'], 'duration'));
        $this->assertSame(2, $service->apply($event, $movedOptions, $moved['revision'])['count']);
        $this->assertSame([15, 15], OrderOfPlay::where('draw_id', $draw->id)->pluck('duration_minutes')->map(fn ($value) => (int) $value)->all());
        $this->assertSame([0, 0], OrderOfPlay::where('draw_id', $draw->id)->pluck('gap_minutes')->map(fn ($value) => (int) $value)->all());
        $this->assertSame(20, $draw->settings()->first()->match_duration_minutes);
        $this->assertSame(5, $draw->settings()->first()->changeover_minutes);
    }

    public function test_scoring_workspace_uses_booked_timing_for_draw_and_venue_views(): void
    {
        [$event, $venue, $draw] = $this->setupDraw();
        $fixture = $this->fixture($draw);
        OrderOfPlay::create(['fixture_id' => $fixture->id, 'draw_id' => $draw->id, 'venue_id' => $venue->id,
            'court' => '1', 'time' => '2026-09-10 08:00:00', 'duration_minutes' => 15, 'gap_minutes' => 0]);
        Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);
        $admin = User::factory()->create()->assignRole('admin');
        DB::table('event_admins')->insert(['event_id' => $event->id, 'user_id' => $admin->id]);
        $this->actingAs($admin);
        foreach ([['draw' => $draw->id], ['venue' => $venue->id, 'schedule_source' => 'working']] as $scope) {
            $this->get(route('frontend.scoring.workspace', ['event' => $event] + $scope))->assertOk()
                ->assertSee('15 minutes of play')->assertSee('0 minutes changeover')
                ->assertSee('data-match-minutes="15"', false)->assertSee('data-changeover-minutes="0"', false)->assertDontSee('20 minutes of play');
        }
    }

    public function test_timing_projection_never_reloads_private_booking_over_published_or_hidden_relation(): void
    {
        [$event, $venue, $draw] = $this->setupDraw();
        $fixture = $this->fixture($draw);
        OrderOfPlay::create(['fixture_id' => $fixture->id, 'draw_id' => $draw->id, 'venue_id' => $venue->id,
            'court' => '1', 'time' => '2026-09-10 08:00:00', 'duration_minutes' => 15, 'gap_minutes' => 0]);
        $fixture->setRelation('orderOfPlay', new OrderOfPlay(['duration_minutes' => 20]));
        $timing = app(\App\Services\Scheduling\MatchTimingService::class);
        $this->assertSame(['duration_minutes' => 20, 'court_gap_minutes' => null], $timing->forBookedFixture($fixture));
        $fixture->setRelation('orderOfPlay', null);
        $this->assertSame(['duration_minutes' => 20, 'court_gap_minutes' => 5], $timing->forBookedFixture($fixture));
        $this->assertDatabaseHas('order_of_plays', ['fixture_id' => $fixture->id, 'duration_minutes' => 15]);
    }

    private function setupDraw(bool $timed = true, ?Event $event = null, ?Venue $venue = null): array
    {
        $event ??= Event::factory()->create(['eventType' => 6]);
        if (! $venue) {
            $venue = new Venue();
            $venue->forceFill(['name' => 'Timed court'])->save();
            $event->venues()->attach($venue->id, ['num_courts' => 1]);
        }
        $draw = Draw::factory()->create(['event_id' => $event->id, 'published' => false, 'locked' => false]);
        $draw->venues()->attach($venue->id, ['num_courts' => 1]);
        $draw->settings()->create(['workflow' => 'round_robin', 'score_format' => $timed ? 'timed' : 'short_set_4',
            'match_duration_minutes' => $timed ? 20 : null, 'changeover_minutes' => $timed ? 5 : null]);
        return [$event, $venue, $draw];
    }

    public function test_manual_options_and_assignment_use_the_playoff_format_for_short_matches(): void
    {
        [$event, $venue, $draw] = $this->setupDraw(false);
        $draw->settings->update(['workflow' => 'round_robin_playoffs', 'playoff_score_format' => 'timed',
            'match_duration_minutes' => 10, 'changeover_minutes' => 5]);
        $fixture = $this->fixture($draw);
        $fixture->update(['stage' => 'MAIN']);
        Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);
        $admin = User::factory()->create()->assignRole('admin');
        DB::table('event_admins')->insert(['event_id' => $event->id, 'user_id' => $admin->id]);
        $this->actingAs($admin);
        $data = ['scheduled_at' => '2026-09-10 09:00:00', 'venue_id' => $venue->id, 'court' => '1',
            'duration' => 10, 'court_gap' => 5, 'player_rest' => 0];
        $this->postJson(route('backend.event-venue-schedule.manual-options', $event), $data + ['fixture_ids' => [$fixture->id]])
            ->assertOk()->assertJsonPath('eligible_fixture_ids', [$fixture->id]);
        $this->postJson(route('backend.event-venue-schedule.manual-assignment', $event), $data + ['fixture_id' => $fixture->id])->assertOk();
        $this->assertDatabaseHas('order_of_plays', ['fixture_id' => $fixture->id, 'duration_minutes' => 10, 'gap_minutes' => 5]);
        $saved = app(\App\Services\ScheduleEngine::class)->saveFixture($draw, $fixture->id, '2026-09-10 09:00:00',
            $venue->id, '1', 60, true, true, 0, 15);
        $this->assertSame(10, (int) $saved->duration_minutes);
        $this->assertSame(5, (int) $saved->gap_minutes);

        $draw->settings->update(['score_format' => 'timed', 'playoff_score_format' => 'one_set_to_6']);
        $data['scheduled_at'] = '2026-09-10 10:00:00';
        $this->postJson(route('backend.event-venue-schedule.manual-options', $event), $data + ['fixture_ids' => [$fixture->id]])
            ->assertOk()->assertJsonPath('eligible_fixture_ids', [])->assertJsonPath('blocked.'.$fixture->id, 'Match duration must be at least 15 minutes.');
        $this->postJson(route('backend.event-venue-schedule.manual-assignment', $event), $data + ['fixture_id' => $fixture->id])->assertUnprocessable();
        $this->assertDatabaseHas('order_of_plays', ['fixture_id' => $fixture->id, 'time' => '2026-09-10 09:00:00', 'duration_minutes' => 10]);
        $data['duration'] = 60;
        $this->postJson(route('backend.event-venue-schedule.manual-assignment', $event), $data + ['fixture_id' => $fixture->id])->assertOk();
        $this->assertDatabaseHas('order_of_plays', ['fixture_id' => $fixture->id, 'time' => '2026-09-10 10:00:00', 'duration_minutes' => 60]);
        $this->assertDatabaseCount('order_of_plays', 1);
        $this->assertFalse((bool) $draw->fresh()->oop_published);
    }

    public function test_move_explanations_use_the_stage_duration_for_dependent_release_and_court_conflicts(): void
    {
        [$event, $venue, $draw] = $this->setupDraw(false);
        $draw->settings->update(['workflow' => 'round_robin_playoffs', 'playoff_score_format' => 'timed',
            'match_duration_minutes' => 10, 'changeover_minutes' => 5]);
        $moving = ['fixture_key' => 'individual:11', 'draw_id' => $draw->id, 'draw_name' => 'Stage timing',
            'stage' => 'MAIN', 'match' => 1, 'scheduled_at' => '2026-09-10 08:00:00', 'venue_id' => $venue->id,
            'court' => '1', 'duration' => 10, 'dependencies' => [], 'participant_ids' => []];
        $later = array_replace($moving, ['fixture_key' => 'individual:12', 'match' => 2,
            'scheduled_at' => '2026-09-10 09:20:00', 'dependencies' => ['individual:11']]);
        $preview = ['matches' => [$moving, $later], 'existing_matches' => [], 'unscheduled' => [],
            'venues' => [['id' => $venue->id, 'name' => $venue->name]]];
        $move = ['fixture_key' => 'individual:11', 'scheduled_at' => '2026-09-10 09:00:00', 'venue_id' => $venue->id, 'court' => '1'];
        $options = ['duration' => 60, 'court_gap' => 5, 'player_rest' => 30];
        $report = app(\App\Services\Scheduling\ScheduleMoveConflictService::class)->report($event, $options, $preview, $move, 'Synthetic conflict', false);
        $this->assertSame('2026-09-10 09:40:00', collect($report['issues'])->firstWhere('type', 'dependent')['required_at']);
        $this->assertNotContains('court', array_column($report['issues'], 'type'));
        $draw->settings->update(['score_format' => 'timed', 'playoff_score_format' => 'one_set_to_6']);
        $report = app(\App\Services\Scheduling\ScheduleMoveConflictService::class)->report($event, $options, $preview, $move, 'Synthetic conflict', false);
        $this->assertSame('2026-09-10 10:30:00', collect($report['issues'])->firstWhere('type', 'dependent')['required_at']);
        $this->assertContains('court', array_column($report['issues'], 'type'));
        $this->assertDatabaseCount('order_of_plays', 0);
    }

    private function fixture(Draw $draw, int $number = 1): Fixture
    {
        return Fixture::factory()->create(['draw_id' => $draw->id, 'stage' => 'RR', 'round' => 1,
            'match_nr' => $number, 'registration1_id' => Registration::factory()->create()->id,
            'registration2_id' => Registration::factory()->create()->id]);
    }

    private function schedulingOptions(string $end = '18:00:00'): array
    {
        return ['start' => '2026-09-10 08:00:00', 'end' => '2026-09-10 '.$end,
            'duration' => 60, 'court_gap' => 10, 'player_rest' => 0, 'wave_minutes' => 0];
    }

    public function test_timed_matches_fit_their_actual_window_and_persist_playing_time_and_changeover(): void
    {
        [$event, , $draw] = $this->setupDraw();
        $this->fixture($draw);
        $this->fixture($draw, 2);
        $scheduler = app(EventVenueScheduleService::class);
        $preview = $scheduler->preview($event, $this->schedulingOptions('08:45:00'));
        $this->assertSame([], $preview['unscheduled']);
        $this->assertSame(['2026-09-10 08:00:00', '2026-09-10 08:25:00'], array_column($preview['matches'], 'scheduled_at'));
        $this->assertSame([20, 20], array_column($preview['matches'], 'duration'));
        $this->assertSame([5, 5], array_column($preview['matches'], 'court_gap'));
        $this->assertSame(2, $scheduler->apply($event, $this->schedulingOptions('08:45:00'), $preview['revision'])['count']);
        $this->assertSame([20, 20], OrderOfPlay::orderBy('time')->pluck('duration_minutes')->map(fn ($value) => (int) $value)->all());
        $this->assertSame([5, 5], OrderOfPlay::orderBy('time')->pluck('gap_minutes')->map(fn ($value) => (int) $value)->all());
    }

    public function test_mixed_draws_reserve_each_matches_own_duration_and_gap_and_timing_changes_invalidate_preview(): void
    {
        [$event, $venue, $timed] = $this->setupDraw();
        [, , $standard] = $this->setupDraw(false, $event, $venue);
        $this->fixture($timed);
        $this->fixture($standard);
        $scheduler = app(EventVenueScheduleService::class);
        $preview = $scheduler->preview($event, $this->schedulingOptions());
        $rows = collect($preview['matches']);
        $this->assertSame([20, 5], [$rows->firstWhere('draw_id', $timed->id)['duration'], $rows->firstWhere('draw_id', $timed->id)['court_gap']]);
        $this->assertSame([60, 10], [$rows->firstWhere('draw_id', $standard->id)['duration'], $rows->firstWhere('draw_id', $standard->id)['court_gap']]);
        $first = $rows->first();
        $this->assertSame(Carbon::parse($first['scheduled_at'])->addMinutes($first['duration'] + $first['court_gap'])->toDateTimeString(), $rows->last()['scheduled_at']);
        $timed->settings->update(['match_duration_minutes' => 25]);
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('fresh preview');
        $scheduler->apply($event, $this->schedulingOptions(), $preview['revision']);
    }

    public function test_existing_bookings_keep_saved_timing_until_explicitly_moved_and_manual_moves_use_canonical_timing(): void
    {
        [$event, $venue, $draw] = $this->setupDraw();
        $first = $this->fixture($draw);
        $second = $this->fixture($draw, 2);
        OrderOfPlay::create(['fixture_id' => $first->id, 'draw_id' => $draw->id, 'venue_id' => $venue->id,
            'court' => '1', 'time' => '2026-09-10 08:00:00', 'duration_minutes' => 30, 'gap_minutes' => 7]);
        $preview = app(EventVenueScheduleService::class)->preview($event, $this->schedulingOptions());
        $this->assertSame([30, 7], [$preview['existing_matches'][0]['duration'], $preview['existing_matches'][0]['court_gap']]);
        $this->assertSame('2026-09-10 08:37:00', $preview['matches'][0]['scheduled_at']);

        Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);
        $admin = User::factory()->create()->assignRole('admin');
        DB::table('event_admins')->insert(['event_id' => $event->id, 'user_id' => $admin->id]);
        $data = ['fixture_id' => $second->id, 'venue_id' => $venue->id, 'court' => '1',
            'scheduled_at' => '2026-09-10 08:30:00', 'duration' => 75, 'court_gap' => 0, 'player_rest' => 0];
        $this->actingAs($admin)->postJson(route('backend.event-venue-schedule.manual-assignment', $event), $data)->assertUnprocessable();
        $this->assertDatabaseMissing('order_of_plays', ['fixture_id' => $second->id]);
        $data['scheduled_at'] = '2026-09-10 08:37:00';
        $this->postJson(route('backend.event-venue-schedule.manual-assignment', $event), $data)->assertOk();
        $this->assertDatabaseHas('order_of_plays', ['fixture_id' => $second->id, 'duration_minutes' => 20, 'gap_minutes' => 5]);
        $this->assertDatabaseHas('order_of_plays', ['fixture_id' => $first->id, 'duration_minutes' => 30, 'gap_minutes' => 7]);

        $draw->settings->update(['match_duration_minutes' => 5]);
        $data = array_replace($data, ['scheduled_at' => '2026-09-10 09:00:00', 'duration' => 5, 'court_gap' => 60]);
        $this->postJson(route('backend.event-venue-schedule.manual-assignment', $event), $data)->assertOk();
        $this->assertDatabaseHas('order_of_plays', ['fixture_id' => $second->id, 'duration_minutes' => 5, 'gap_minutes' => 5]);
        [, , $standard] = $this->setupDraw(false, $event, $venue);
        $standardFixture = $this->fixture($standard);
        $this->postJson(route('backend.event-venue-schedule.manual-assignment', $event),
            array_replace($data, ['fixture_id' => $standardFixture->id]))->assertUnprocessable();
        $this->assertDatabaseMissing('order_of_plays', ['fixture_id' => $standardFixture->id]);
    }

    public function test_legacy_auto_scheduler_uses_saved_timed_rules_instead_of_submitted_estimates(): void
    {
        [, $venue, $draw] = $this->setupDraw();
        $this->fixture($draw);
        $this->fixture($draw, 2);
        app(\App\Services\ScheduleEngine::class)->autoSchedule($draw->id, 75,
            [$venue->id => ['courts' => ['1']]], '2026-09-10 08:00:00', null, 10);
        $slots = OrderOfPlay::where('draw_id', $draw->id)->orderBy('time')->get();
        $this->assertSame(['2026-09-10 08:00:00', '2026-09-10 08:25:00'], $slots->pluck('time')->all());
        $this->assertSame([20, 20], $slots->pluck('duration_minutes')->map(fn ($value) => (int) $value)->all());
        $this->assertSame([5, 5], $slots->pluck('gap_minutes')->map(fn ($value) => (int) $value)->all());
    }
}
