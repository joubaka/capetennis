<?php

namespace Tests\Feature\Draw;

use App\Models\{Draw, DrawAuditLog, Event, Fixture, FixtureResult, OrderOfPlay, Player, Registration, TeamFixture, TeamFixtureResult, User, Venue};
use App\Services\Scheduling\RainDelayService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class RainDelayTest extends TestCase
{
    use RefreshDatabase;

    private Event $event;
    private Draw $draw;
    private Venue $venue;
    private User $actor;

    protected function setUp(): void
    {
        parent::setUp();
        Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);
        $this->actor = User::factory()->create()->assignRole('admin');
        $this->event = Event::factory()->create();
        DB::table('event_admins')->insert(['event_id' => $this->event->id, 'user_id' => $this->actor->id]);
        $this->draw = Draw::factory()->create(['event_id' => $this->event->id, 'drawName' => 'Rain delay draw', 'locked' => false]);
        $this->venue = new Venue();
        $this->venue->forceFill(['name' => 'Rain delay venue'])->save();
        $this->event->venues()->attach($this->venue->id, ['num_courts' => 2]);
        $this->draw->venues()->attach($this->venue->id, ['num_courts' => 2]);
        $this->actingAs($this->actor);
    }

    public function test_exact_shift_overflow_future_clear_and_repeat_are_safe(): void
    {
        $first = $this->booking('2026-12-04 10:00:00');
        $overflow = $this->booking('2026-12-04 15:30:00');
        $future = $this->booking('2026-12-05 10:00:00');
        $otherDraw = Draw::factory()->create(['event_id' => $this->event->id]);
        $other = $this->booking('2026-12-05 11:00:00', $otherDraw);
        $originalCount = Fixture::count();
        DB::table('published_schedule_assignments')->insert(['event_id' => $this->event->id, 'draw_id' => $this->draw->id,
            'fixture_kind' => 'individual', 'fixture_id' => $first->id, 'scheduled_at' => '2026-12-04 10:00:00', 'venue_id' => $this->venue->id,
            'court' => '1', 'duration' => 60, 'published_at' => now(), 'published_by' => $this->actor->id, 'created_at' => now(), 'updated_at' => now()]);
        $published = DB::table('published_schedule_assignments')->get()->toArray();
        $service = app(RainDelayService::class);
        $preview = $service->preview($this->event, $this->input());
        $this->assertCount(1, $preview['moved']);
        $this->assertCount(1, $preview['unscheduled']);
        $this->assertCount(1, $preview['future']);
        $this->assertSame([], $preview['blockers']);
        $this->assertSame('2026-12-04 12:00:00', $preview['moved'][0]['proposed_at']);
        $this->assertNotNull($overflow->orderOfPlay);
        $service->apply($this->event, $preview['token']);
        $this->assertSame('2026-12-04 12:00:00', $first->fresh()->orderOfPlay->time);
        $this->assertNull($overflow->fresh()->orderOfPlay);
        $this->assertNull($future->fresh()->orderOfPlay);
        $this->assertNotNull($other->fresh()->orderOfPlay);
        $this->assertSame($originalCount, Fixture::count());
        $this->assertEquals($published, DB::table('published_schedule_assignments')->get()->toArray());
        $this->assertSame(1, DrawAuditLog::where('action', 'rain_delay_applied')->count());
        try { $service->apply($this->event, $preview['token']); $this->fail('Repeat must reject.'); } catch (\InvalidArgumentException) {}
        $this->assertSame('2026-12-04 12:00:00', $first->fresh()->orderOfPlay->time);
    }

    public function test_started_and_scored_matches_are_retained_including_future_days(): void
    {
        $this->booking('2026-12-04 10:00:00');
        $started = $this->booking('2026-12-04 12:00:00');
        $started->update(['match_status' => 2]);
        $scored = $this->booking('2026-12-05 10:00:00');
        FixtureResult::create(['fixture_id' => $scored->id, 'set_nr' => 1, 'registration1_score' => 2, 'registration2_score' => 1]);
        $preview = app(RainDelayService::class)->preview($this->event, $this->input(['minutes' => 60]));
        $this->assertCount(2, $preview['retained']);
        $this->assertCount(0, $preview['future']);
        app(RainDelayService::class)->apply($this->event, $preview['token']);
        $this->assertNotNull($started->fresh()->orderOfPlay);
        $this->assertNotNull($scored->fresh()->orderOfPlay);
        $this->assertSame(1, FixtureResult::count());
    }

    public function test_other_draw_court_conflict_is_reported_without_moving_it(): void
    {
        $this->booking('2026-12-04 10:00:00');
        $otherDraw = Draw::factory()->create(['event_id' => $this->event->id]);
        $other = $this->booking('2026-12-04 12:00:00', $otherDraw);
        $preview = app(RainDelayService::class)->preview($this->event, $this->input());
        $this->assertCount(0, $preview['moved']);
        $this->assertCount(1, $preview['unscheduled']);
        $this->assertStringContainsString('conflict', $preview['unscheduled'][0]['reason']);
        app(RainDelayService::class)->apply($this->event, $preview['token']);
        $this->assertSame('2026-12-04 12:00:00', $other->fresh()->orderOfPlay->time);
    }

    public function test_score_or_setup_change_rejects_old_preview_without_changes(): void
    {
        $first = $this->booking('2026-12-04 10:00:00');
        $service = app(RainDelayService::class);
        $preview = $service->preview($this->event, $this->input());
        $this->draw->update(['drawName' => 'Changed setup']);
        try { $service->apply($this->event, $preview['token']); $this->fail('Stale preview must reject.'); } catch (\InvalidArgumentException) {}
        $this->assertSame('2026-12-04 10:00:00', $first->fresh()->orderOfPlay->time);
        $preview = $service->preview($this->event, $this->input());
        $first->update(['match_status' => 2]);
        try { $service->apply($this->event, $preview['token']); $this->fail('Started match must reject.'); } catch (\InvalidArgumentException) {}
        $this->assertSame('2026-12-04 10:00:00', $first->fresh()->orderOfPlay->time);
    }

    public function test_other_venue_dependency_blocks_apply(): void
    {
        $first = $this->booking('2026-12-04 10:00:00');
        $later = $this->booking('2026-12-04 12:00:00');
        $otherVenue = new Venue(); $otherVenue->forceFill(['name' => 'Other venue'])->save();
        $this->event->venues()->attach($otherVenue->id, ['num_courts' => 1]);
        $later->orderOfPlay->update(['venue_id' => $otherVenue->id]);
        $first->update(['parent_fixture_id' => $later->id]);
        $preview = app(RainDelayService::class)->preview($this->event, $this->input());
        $this->assertNotEmpty($preview['blockers']);
        try { app(RainDelayService::class)->apply($this->event, $preview['token']); $this->fail('Dependency blocker must reject.'); } catch (\InvalidArgumentException) {}
        $this->assertSame('2026-12-04 10:00:00', $first->fresh()->orderOfPlay->time);
    }

    public function test_preview_and_apply_enforce_actor_event_and_foreign_identifiers(): void
    {
        $this->booking('2026-12-04 10:00:00');
        $preview = app(RainDelayService::class)->preview($this->event, $this->input());
        $other = User::factory()->create()->assignRole('admin');
        $this->actingAs($other)->get(route('backend.event-venue-schedule.rain-delay', $this->event))->assertForbidden();
        $this->post(route('backend.event-venue-schedule.rain-delay.apply', $this->event), ['token' => $preview['token']])->assertForbidden();
        DB::table('event_admins')->insert(['event_id' => $this->event->id, 'user_id' => $other->id]);
        $this->post(route('backend.event-venue-schedule.rain-delay.apply', $this->event), ['token' => $preview['token']])->assertSessionHasErrors();
        $foreign = Draw::factory()->create();
        $this->post(route('backend.event-venue-schedule.rain-delay', $this->event), $this->input(['draw_id' => $foreign->id]))->assertStatus(422);
    }

    public function test_all_draws_scope_custom_minutes_and_preview_page(): void
    {
        $this->booking('2026-12-04 10:00:00');
        $otherDraw = Draw::factory()->create(['event_id' => $this->event->id, 'drawName' => 'Second rainy draw', 'locked' => false]);
        $otherDraw->venues()->attach($this->venue->id, ['num_courts' => 2]);
        $this->booking('2026-12-04 11:00:00', $otherDraw, '2');
        $future = $this->booking('2026-12-05 10:00:00', $otherDraw);
        $input = $this->input(['all_draws' => true, 'minutes' => 35]);
        $service = app(RainDelayService::class);
        $preview = $service->preview($this->event, $input);
        $this->assertCount(2, $preview['moved']);
        $this->assertCount(1, $preview['future']);
        $this->assertSame('2026-12-04 10:35:00', $preview['moved'][0]['proposed_at']);
        $initial = $this->get(route('backend.event-venue-schedule.rain-delay', ['event' => $this->event->id, 'draw_id' => $this->draw->id]))->assertOk();
        $response = $this->post(route('backend.event-venue-schedule.rain-delay', $this->event), $input)->assertOk()->assertSee('Review rain delay')->assertSee('Future-day bookings to clear');
        if (getenv('CT_RAIN_DELAY_QA_HTML') === '1') {
            $directory = storage_path('app/testing/rain-delay');
            if (! is_dir($directory)) mkdir($directory, 0777, true);
            file_put_contents($directory.'/initial.html', $initial->getContent());
            file_put_contents($directory.'/preview.html', $response->getContent());
        }
        $service->apply($this->event, $preview['token']);
        $this->assertNull($future->fresh()->orderOfPlay);
    }

    public function test_empty_selection_cannot_clear_future_bookings(): void
    {
        $future = $this->booking('2026-12-05 10:00:00');
        $this->post(route('backend.event-venue-schedule.rain-delay', $this->event), $this->input())->assertSessionHasErrors();
        $this->assertNotNull($future->fresh()->orderOfPlay);
    }

    public function test_team_shift_overflow_future_clear_and_partial_protection(): void
    {
        $this->draw->forceFill(['team_category_id' => 1])->save();
        $team = function ($at, $status = 0) {
            return TeamFixture::create(['draw_id' => $this->draw->id, 'fixture_type' => 1, 'round_nr' => 1, 'match_nr' => TeamFixture::count() + 1,
                'rubber_sequence' => 1, 'match_status' => $status, 'scheduled_at' => $at, 'venue_id' => $this->venue->id,
                'court_label' => '1', 'duration_min' => 60, 'gap_minutes' => 0, 'scheduled' => true]);
        };
        $first = $team('2026-12-04 10:00:00');
        $overflow = $team('2026-12-04 15:30:00');
        $future = $team('2026-12-05 10:00:00');
        $started = $team('2026-12-04 14:00:00', 2);
        $scored = $team('2026-12-05 12:00:00');
        TeamFixtureResult::create(['team_fixture_id' => $scored->id, 'set_nr' => 1, 'team1_score' => 2, 'team2_score' => 1]);
        $service = app(RainDelayService::class);
        $preview = $service->preview($this->event, $this->input());
        $this->assertCount(1, $preview['moved']);
        $this->assertCount(1, $preview['unscheduled']);
        $this->assertCount(1, $preview['future']);
        $this->assertCount(2, $preview['retained']);
        $service->apply($this->event, $preview['token']);
        $this->assertSame('2026-12-04 12:00:00', $first->fresh()->scheduled_at->format('Y-m-d H:i:s'));
        $this->assertNull($overflow->fresh()->scheduled_at);
        $this->assertNull($future->fresh()->scheduled_at);
        $this->assertNotNull($started->fresh()->scheduled_at);
        $this->assertNotNull($scored->fresh()->scheduled_at);
        $this->assertSame(5, TeamFixture::count());
        $this->assertSame(1, TeamFixtureResult::count());
    }

    public function test_shared_player_rest_uses_player_identity_across_registration_records(): void
    {
        $first = $this->booking('2026-12-04 10:00:00');
        $otherDraw = Draw::factory()->create(['event_id' => $this->event->id]);
        $other = $this->booking('2026-12-04 13:30:00', $otherDraw, '2');
        $player = Player::factory()->create();
        DB::table('player_registrations')->insert([
            ['registration_id' => $first->registration1_id, 'player_id' => $player->id],
            ['registration_id' => $other->registration1_id, 'player_id' => $player->id],
        ]);
        $preview = app(RainDelayService::class)->preview($this->event, $this->input());
        $this->assertCount(0, $preview['moved']);
        $this->assertStringContainsString('player rest', $preview['unscheduled'][0]['reason']);
        $this->assertSame('2026-12-04 13:30:00', $other->fresh()->orderOfPlay->time);
    }

    public function test_overflow_propagates_through_dependency_chain(): void
    {
        $first = $this->booking('2026-12-04 10:00:00');
        $second = $this->booking('2026-12-04 13:00:00');
        $third = $this->booking('2026-12-04 16:00:00');
        $first->update(['parent_fixture_id' => $second->id]);
        $second->update(['parent_fixture_id' => $third->id]);
        // A retained unrelated booking makes the first delayed match unavailable.
        $otherDraw = Draw::factory()->create(['event_id' => $this->event->id]);
        $this->booking('2026-12-04 12:00:00', $otherDraw);
        $service = app(RainDelayService::class);
        $preview = $service->preview($this->event, $this->input());
        $this->assertCount(3, $preview['unscheduled']);
        $this->assertCount(0, $preview['moved']);
        $this->assertSame([], $preview['blockers']);
        $service->apply($this->event, $preview['token']);
        foreach ([$first, $second, $third] as $fixture) $this->assertNull($fixture->fresh()->orderOfPlay);
    }

    public function test_draw_only_venue_and_foreign_event_token_are_scoped(): void
    {
        $first = $this->booking('2026-12-04 10:00:00');
        $this->event->venues()->detach($this->venue->id);
        $service = app(RainDelayService::class);
        $preview = $service->preview($this->event, $this->input());
        $this->assertCount(1, $preview['moved']);
        $otherEvent = Event::factory()->create();
        DB::table('event_admins')->insert(['event_id' => $otherEvent->id, 'user_id' => $this->actor->id]);
        $this->post(route('backend.event-venue-schedule.rain-delay.apply', $otherEvent), ['token' => $preview['token']])->assertSessionHasErrors();
        $foreignVenue = Venue::forceCreate(['name' => 'Foreign courts']);
        $this->post(route('backend.event-venue-schedule.rain-delay', $this->event), $this->input(['venue_id' => $foreignVenue->id]))->assertStatus(422);
        $this->assertSame('2026-12-04 10:00:00', $first->fresh()->orderOfPlay->time);
    }

    public function test_applied_report_keeps_unscheduled_matches_and_is_event_scoped(): void
    {
        $this->booking('2026-12-04 10:00:00');
        $overflow = $this->booking('2026-12-04 15:30:00');
        $preview = app(RainDelayService::class)->preview($this->event, $this->input());
        $response = $this->post(route('backend.event-venue-schedule.rain-delay.apply', $this->event), ['token' => $preview['token']]);
        $response->assertRedirect(route('backend.event-venue-schedule.rain-delay', $this->event));
        $this->assertSame($overflow->id, session('rain_delay_result.result.unscheduled.0.fixture_id'));
        $report = $this->get($response->headers->get('Location'))->assertOk()->assertSee('Rain delay applied')->assertSee('Needs rescheduling (1)')->assertSee('Reschedule remaining matches')->assertDontSee('Apply delay and clear listed bookings');
        if (getenv('CT_RAIN_DELAY_QA_HTML') === '1') file_put_contents(storage_path('app/testing/rain-delay/applied.html'), $report->getContent());
        $otherEvent = Event::factory()->create();
        DB::table('event_admins')->insert(['event_id' => $otherEvent->id, 'user_id' => $this->actor->id]);
        $this->withSession(['rain_delay_result' => ['event_id' => (int) $this->event->id, 'input' => $this->input(), 'result' => $preview]])
            ->get(route('backend.event-venue-schedule.rain-delay', $otherEvent))->assertOk()->assertDontSee('Rain delay applied')->assertDontSee('Needs rescheduling (1)');
    }

    private function input(array $overrides = []): array
    {
        return array_replace(['draw_id' => $this->draw->id, 'venue_id' => $this->venue->id, 'date' => '2026-12-04',
            'from_time' => '10:00', 'end_time' => '18:00', 'minutes' => 120], $overrides);
    }

    private function booking(string $at, ?Draw $draw = null, string $court = '1'): Fixture
    {
        $draw ??= $this->draw;
        $fixture = Fixture::factory()->create(['draw_id' => $draw->id, 'round' => 1, 'match_nr' => Fixture::count() + 1, 'bracket_id' => 1,
            'stage' => 'RR', 'registration1_id' => Registration::factory()->create()->id, 'registration2_id' => Registration::factory()->create()->id, 'match_status' => 0, 'scheduled' => 1]);
        OrderOfPlay::create(['draw_id' => $draw->id, 'fixture_id' => $fixture->id, 'venue_id' => $this->venue->id,
            'court' => $court, 'time' => $at, 'duration_minutes' => 60, 'gap_minutes' => 0]);
        return $fixture;
    }
}
