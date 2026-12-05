<?php

namespace Tests\Feature;

use App\Models\{CategoryEvent, CategoryEventRegistration, Draw, DrawAuditLog, DrawSetting, Event, Fixture, OrderOfPlay, Player, Registration, User};
use App\Services\MatchesTodayService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class MatchesTodayTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.timezone' => 'Africa/Johannesburg']);
        $this->travelTo(\Carbon\Carbon::parse('2026-12-05 10:00:00', 'Africa/Johannesburg'));
    }

    private function context(): array
    {
        $actor = User::factory()->create(['name' => 'Fictional Parent']);
        $event = Event::factory()->create(['name' => 'Fictional Trials', 'start_date' => '2026-12-05', 'end_date' => '2026-12-06']);
        $category = CategoryEvent::factory()->create(['event_id' => $event->id]);
        $draw = Draw::factory()->create(['event_id' => $event->id, 'category_event_id' => $category->id, 'published' => true, 'oop_published' => true]);
        $draw->settings()->create(['workflow' => 'round_robin', 'num_sets' => 1]);
        $venue = DB::table('venues')->insertGetId(['name' => 'Fictional Club']);
        return [$actor, $event, $draw, $venue];
    }

    private function fixture(Draw $draw, int $venue, string $time, ?Player $player = null, int $status = 0): Fixture
    {
        $entries = [];
        foreach ([$player ?: Player::factory()->create(), Player::factory()->create()] as $participant) {
            $registration = Registration::factory()->create();
            $registration->players()->attach($participant);
            CategoryEventRegistration::factory()->create(['registration_id' => $registration->id,
                'category_event_id' => $draw->category_event_id, 'status' => 'active']);
            $entries[] = $registration;
        }
        $fixture = Fixture::factory()->create(['draw_id' => $draw->id, 'registration1_id' => $entries[0]->id,
            'registration2_id' => $entries[1]->id, 'match_status' => $status]);
        OrderOfPlay::create(['fixture_id' => $fixture->id, 'draw_id' => $draw->id, 'venue_id' => $venue,
            'court' => '1', 'time' => $time, 'duration_minutes' => 45]);
        DB::table('published_schedule_assignments')->insert(['event_id' => $draw->event_id, 'draw_id' => $draw->id,
            'fixture_kind' => 'individual', 'fixture_id' => $fixture->id, 'scheduled_at' => $time,
            'venue_id' => $venue, 'court' => '1', 'duration' => 45, 'published_at' => now()]);
        return $fixture;
    }

    private function mark(Fixture $fixture, string $action = 'match_started'): void
    {
        $fixture->update(['match_status' => $action === 'match_started' ? 2 : 0]);
        DrawAuditLog::create(['draw_id' => $fixture->draw_id, 'fixture_id' => $fixture->id, 'action' => $action,
            'payload' => ['fixture_type' => 'individual', 'venue_id' => $fixture->orderOfPlay->venue_id]]);
    }

    private function court(Fixture $fixture, string $label): void
    {
        $fixture->orderOfPlay()->update(['court' => $label]);
        DB::table('published_schedule_assignments')->where('fixture_kind', 'individual')->where('fixture_id', $fixture->id)->update(['court' => $label]);
    }

    private function read(User $actor): array
    {
        // Each read represents a fresh polling request, including publication caches.
        request()->attributes->replace([]);
        return app(MatchesTodayService::class)->for($actor);
    }

    public function test_endpoint_is_actor_only_private_and_requires_authentication(): void
    {
        $this->getJson(route('my.tennis.matches-today'))->assertUnauthorized();
        [$actor, , $draw, $venue] = $this->context();
        $other = User::factory()->create();
        $this->fixture($draw, $venue, '2026-12-05 08:00:00', Player::factory()->create(['userId' => $other->id]));
        $response = $this->actingAs($actor)->getJson(route('my.tennis.matches-today', ['user_id' => $other->id]))
            ->assertOk()->assertJsonPath('players', [])->assertJsonPath('account_id', $actor->id);
        $this->assertStringContainsString('private', $response->headers->get('Cache-Control'));
        $this->assertStringContainsString('no-store', $response->headers->get('Cache-Control'));
    }

    public function test_all_linked_players_and_past_scheduled_times_today_are_included_without_tracking(): void
    {
        [$actor, , $draw, $venue] = $this->context();
        foreach (['Daniel', 'Emma', 'Luke'] as $index => $name) {
            $player = Player::factory()->create(['name' => $name, 'userId' => $index ? null : $actor->id]);
            if ($index) $actor->players()->attach($player);
            $this->fixture($draw, $venue, '2026-12-05 08:00:00', $player);
        }
        $this->assertCount(3, app(\App\Services\MyTennisService::class)->playersFor($actor));
        $this->assertCount(3, app(\App\Services\Scheduling\SchedulePublicationService::class)->publishedRows($draw->event));
        $data = $this->read($actor);
        $this->assertCount(3, $data['players'], json_encode($data));
        foreach ($data['players'] as $player) {
            $this->assertSame('estimated', $player['matches'][0]['status']);
            $this->assertSame('08:00', $player['matches'][0]['time']);
            $this->assertNull($player['matches'][0]['ahead']);
            $this->assertNull($player['matches'][0]['alert_token']);
            $this->assertSame(1, $player['matches'][0]['estimate']['scheduled_courts']);
        }
    }

    public function test_count_tracks_canonical_cross_draw_venue_queue_and_explicit_call(): void
    {
        [$actor, $event, $draw, $venue] = $this->context();
        $linked = Player::factory()->create(['userId' => $actor->id]);
        $active = $this->fixture($draw, $venue, '2026-12-05 08:00:00');
        $first = $this->fixture($draw, $venue, '2026-12-05 08:45:00');
        $sibling = Draw::factory()->create(['event_id' => $event->id, 'category_event_id' => $draw->category_event_id,
            'published' => true, 'oop_published' => true]);
        $second = $this->fixture($sibling, $venue, '2026-12-05 09:30:00');
        $target = $this->fixture($draw, $venue, '2026-12-05 10:15:00', $linked);
        $this->mark($active);
        $this->assertSame(2, $this->read($actor)['players'][0]['matches'][0]['ahead']);
        $this->mark($first);
        $this->assertSame(1, $this->read($actor)['players'][0]['matches'][0]['ahead']);
        $second->fixtureResults()->create(['set_nr' => 1, 'registration1_score' => 6, 'registration2_score' => 2]);
        $this->assertSame('next', $this->read($actor)['players'][0]['matches'][0]['status']);
        $this->mark($target);
        $called = $this->read($actor)['players'][0]['matches'][0];
        $this->assertSame('on_court', $called['status']);
        $this->assertNotNull($called['alert_token']);
        $this->mark($target, 'match_stopped');
        $this->assertNull($this->read($actor)['players'][0]['matches'][0]['alert_token']);
        $second->fixtureResults()->delete();
        $this->assertSame(1, $this->read($actor)['players'][0]['matches'][0]['ahead']);
        $this->mark($active, 'match_stopped');
        $this->mark($first, 'match_stopped');
        $this->assertNull($this->read($actor)['players'][0]['matches'][0]['ahead']);
    }

    public function test_partial_status_without_convenor_start_does_not_enable_count_or_alert(): void
    {
        [$actor, , $draw, $venue] = $this->context();
        $this->fixture($draw, $venue, '2026-12-05 08:00:00', Player::factory()->create(['userId' => $actor->id]), 2);
        $match = $this->read($actor)['players'][0]['matches'][0];
        $this->assertSame('scheduled', $match['status']);
        $this->assertNull($match['ahead']);
        $this->assertNull($match['alert_token']);
    }

    public function test_hidden_contributor_or_private_move_suppresses_estimates_without_leaking_details(): void
    {
        [$actor, $event, $draw, $venue] = $this->context();
        $active = $this->fixture($draw, $venue, '2026-12-05 08:00:00');
        $this->mark($active);
        $target = $this->fixture($draw, $venue, '2026-12-05 10:15:00', Player::factory()->create(['userId' => $actor->id]));
        $this->assertSame(0, $this->read($actor)['players'][0]['matches'][0]['ahead']);
        $hidden = Draw::factory()->create(['event_id' => $event->id, 'category_event_id' => $draw->category_event_id,
            'drawName' => 'Private secret draw', 'published' => false]);
        $this->fixture($hidden, $venue, '2026-12-05 09:00:00');
        $data = $this->read($actor);
        $this->assertNull($data['players'][0]['matches'][0]['ahead']);
        $this->assertStringNotContainsString('secret', json_encode($data));
        $target->orderOfPlay->update(['time' => '2026-12-06 12:00:00']);
        $match = $this->read($actor)['players'][0]['matches'][0];
        $this->assertSame('10:15', $match['time']);
        $this->assertSame('Fictional Club', $match['venue']);
        $this->assertNull($match['alert_token']);
    }

    public function test_staff_preview_unlink_unpublished_and_foreign_opponent_are_not_exposed(): void
    {
        [$actor, $event, $draw, $venue] = $this->context();
        $player = Player::factory()->create();
        $actor->players()->attach($player);
        $fixture = $this->fixture($draw, $venue, '2026-12-05 09:00:00', $player);
        DB::table('player_family_relationships')->insert(['player_id' => $player->id, 'user_id' => $actor->id,
            'kind' => 'staff_preview', 'basis' => 'staff_preview', 'verified_by' => $actor->id]);
        $this->assertSame([], $this->read($actor)['players']);
        DB::table('player_family_relationships')->delete();
        $actor->players()->detach($player);
        $this->assertSame([], $this->read($actor)['players']);
        $actor->players()->attach($player);
        $foreign = Registration::factory()->create();
        $foreign->players()->attach(Player::factory()->create(['name' => 'Foreign secret identity']));
        $foreign->categoryEvents()->attach(CategoryEvent::factory()->create(), ['status' => 'active']);
        $fixture->update(['registration2_id' => $foreign->id]);
        $this->assertSame([], $this->read($actor)['players']);
        $fixture->update(['registration2_id' => null]);
        $this->assertSame('Waiting for opponent', $this->read($actor)['players'][0]['matches'][0]['status_label']);
        $event->update(['published' => false]);
        $this->assertSame([], $this->read($actor)['players']);
    }

    public function test_today_boundary_completed_and_withdrawn_entries(): void
    {
        [$actor, , $draw, $venue] = $this->context();
        $player = Player::factory()->create(['userId' => $actor->id]);
        $this->fixture($draw, $venue, '2026-12-04 23:59:59', $player);
        $today = $this->fixture($draw, $venue, '2026-12-05 23:59:59', $player);
        $this->fixture($draw, $venue, '2026-12-06 00:00:00', $player);
        $today->fixtureResults()->create(['set_nr' => 1, 'registration1_score' => 6, 'registration2_score' => 0]);
        $data = $this->read($actor);
        $this->assertCount(1, $data['players'][0]['matches']);
        $this->assertSame('completed', $data['players'][0]['matches'][0]['status']);
        CategoryEventRegistration::where('registration_id', $today->registration1_id)->update(['status' => 'withdrawn', 'withdrawn_at' => now()]);
        $this->assertSame([], $this->read($actor)['players']);
    }

    public function test_shared_header_and_body_popup_render_without_embedding_personal_match_data(): void
    {
        [$actor, , $draw, $venue] = $this->context();
        $this->fixture($draw, $venue, '2026-12-05 09:00:00', Player::factory()->create(['userId' => $actor->id]));
        $response = $this->actingAs($actor)->get(route('my.tennis'))->assertOk()
            ->assertSee('data-matches-today-open', false)->assertSee('data-matches-today-endpoint', false)
            ->assertSee('aria-controls="matches-today"', false);
        $this->assertSame(1, substr_count($response->getContent(), 'id="matches-today"'));
        if (getenv('CT_MATCHES_TODAY_QA_HTML') === '1') {
            $path = storage_path('framework/testing/matches-today');
            if (!is_dir($path)) mkdir($path, 0777, true);
            file_put_contents($path.'/page.html', $response->getContent());
        }
    }

    public function test_ready_to_play_is_queue_based_even_for_an_afternoon_slot_in_the_morning(): void
    {
        [$actor, , $draw, $venue] = $this->context();
        $active = $this->fixture($draw, $venue, '2026-12-05 08:00:00');
        $this->mark($active);
        $this->fixture($draw, $venue, '2026-12-05 16:00:00', Player::factory()->create(['userId' => $actor->id]));
        $match = $this->read($actor)['players'][0]['matches'][0];
        $this->assertSame(0, $match['ahead']);
        $this->assertSame('Ready to play', $match['status_label']);
        $this->assertNull($match['alert_token']);
    }

    public function test_first_match_only_and_malformed_snapshot_do_not_expose_hidden_assignments(): void
    {
        [$actor, , $draw, $venue] = $this->context();
        $player = Player::factory()->create(['userId' => $actor->id]);
        $first = $this->fixture($draw, $venue, '2026-12-05 08:00:00', $player);
        $later = $this->fixture($draw, $venue, '2026-12-05 09:00:00', $player);
        $later->update(['registration1_id' => $first->registration1_id, 'registration2_id' => $first->registration2_id]);
        $draw->settings()->update(['schedule_visibility' => DrawSetting::SCHEDULE_VISIBILITY_FIRST_MATCH]);
        $data = $this->read($actor);
        $this->assertCount(1, $data['players'][0]['matches']);
        $this->assertSame($first->id, $data['players'][0]['matches'][0]['fixture_id']);
        DB::table('published_schedule_assignments')->whereIn('fixture_id', [$first->id, $later->id])->update(['draw_id' => Draw::factory()->create()->id]);
        $this->assertSame([], $this->read($actor)['players']);
    }

    public function test_explicit_published_team_doubles_assignments_include_each_linked_partner_not_reserves(): void
    {
        [$actor, $event, $draw, $venue] = $this->context();
        $home = \App\Models\Team::factory()->create(['category_event_id' => $draw->category_event_id]);
        $away = \App\Models\Team::factory()->create(['category_event_id' => $draw->category_event_id]);
        $players = Player::factory()->count(3)->create(['userId' => $actor->id]);
        foreach ($players as $index => $player) \App\Models\TeamPlayer::create(['team_id' => $home->id, 'player_id' => $player->id, 'rank' => $index + 1]);
        $opponents = Player::factory()->count(2)->create();
        $actor->players()->attach($opponents->modelKeys());
        foreach ($opponents as $index => $player) \App\Models\TeamPlayer::create(['team_id' => $away->id, 'player_id' => $player->id, 'rank' => $index + 1]);
        $tie = \App\Models\TeamTie::factory()->published()->create(['draw_id' => $draw->id, 'home_team_id' => $home->id, 'away_team_id' => $away->id]);
        $fixture = \App\Models\TeamFixture::create(['draw_id' => $draw->id, 'team_tie_id' => $tie->id,
            'fixture_type' => 2, 'match_nr' => 1, 'match_status' => 2, 'scheduled_at' => '2026-12-05 09:00:00', 'venue_id' => $venue, 'court_label' => '1']);
        foreach ([0, 1] as $index) \App\Models\TeamFixturePlayer::forceCreate(['team_fixture_id' => $fixture->id,
            'team1_id' => $players[$index]->id, 'team2_id' => $opponents[$index]->id, 'slot_no' => $index + 1]);
        DB::table('published_schedule_assignments')->insert(['event_id' => $event->id, 'draw_id' => $draw->id,
            'fixture_kind' => 'team', 'fixture_id' => $fixture->id, 'scheduled_at' => '2026-12-05 09:00:00',
            'venue_id' => $venue, 'court' => '1', 'duration' => 45, 'published_at' => now()]);
        DrawAuditLog::create(['draw_id' => $draw->id, 'fixture_id' => $fixture->id, 'action' => 'match_started',
            'payload' => ['fixture_type' => 'team', 'venue_id' => $venue]]);
        $data = $this->read($actor);
        $this->assertCount(4, $data['players']);
        foreach ($data['players'] as $player) {
            $this->assertSame('on_court', $player['matches'][0]['status']);
            $this->assertNotNull($player['matches'][0]['alert_token']);
            $this->assertNull($player['matches'][0]['score']);
            $this->assertNull($player['matches'][0]['outcome']);
            $this->assertSame(route('frontend.fixtures.draw', $draw), $player['matches'][0]['url']);
        }
        $this->assertNotContains($players[2]->id, array_column($data['players'], 'id'));
        $this->actingAs($actor)->get($data['players'][0]['matches'][0]['url'])->assertOk()->assertViewIs('frontend.fixtures.team-fixtures');
        $fixture->fixtureResults()->create(['set_nr' => 1, 'team1_score' => 6, 'team2_score' => 2]);
        // A partial-status fixture is still on court, even when its first set is entered.
        foreach ($this->read($actor)['players'] as $player) {
            $this->assertSame('on_court', $player['matches'][0]['status']);
            $this->assertNull($player['matches'][0]['score']);
            $this->assertNull($player['matches'][0]['outcome']);
        }
        $fixture->update(['match_status' => 1]);
        foreach ($this->read($actor)['players'] as $player) {
            $this->assertSame('completed', $player['matches'][0]['status']);
            $this->assertSame('6-2', $player['matches'][0]['score']);
            $this->assertSame(in_array($player['id'], $players->take(2)->modelKeys(), true) ? 'won' : 'lost', $player['matches'][0]['outcome']);
            $this->assertStringContainsString($players[0]->full_name, $player['matches'][0]['participants'][0]);
            $this->assertStringContainsString($opponents[0]->full_name, $player['matches'][0]['participants'][1]);
        }
        $tie->update(['status' => \App\Models\TeamTie::STATUS_DRAFT, 'published_at' => null]);
        $this->assertSame([], $this->read($actor)['players']);
    }

    public function test_cleared_opponent_cannot_reuse_an_old_on_court_marker(): void
    {
        [$actor, , $draw, $venue] = $this->context();
        $fixture = $this->fixture($draw, $venue, '2026-12-05 09:00:00', Player::factory()->create(['userId' => $actor->id]));
        $this->mark($fixture);
        $this->assertNotNull($this->read($actor)['players'][0]['matches'][0]['alert_token']);
        $fixture->update(['registration2_id' => null]);
        $match = $this->read($actor)['players'][0]['matches'][0];
        $this->assertNull($match['alert_token']);
        $this->assertSame('Waiting for opponent', $match['status_label']);
    }

    public function test_candidate_limit_fails_closed_instead_of_presenting_a_truncated_queue(): void
    {
        [$actor, $event, $draw, $venue] = $this->context();
        $fixture = $this->fixture($draw, $venue, '2026-12-05 09:00:00', Player::factory()->create(['userId' => $actor->id]));
        $fixtures = $slots = [];
        for ($index = 1; $index <= 500; $index++) {
            $fixtures[] = ['id' => $fixture->id + $index, 'draw_id' => $draw->id,
                'registration1_id' => $fixture->registration1_id, 'registration2_id' => $fixture->registration2_id,
                'match_nr' => $index + 1, 'match_status' => 0];
            $slots[] = ['event_id' => $event->id, 'draw_id' => $draw->id, 'fixture_kind' => 'individual',
                'fixture_id' => $fixture->id + $index, 'scheduled_at' => '2026-12-05 09:00:00', 'venue_id' => $venue,
                'court' => '1', 'duration' => 45, 'published_at' => now()];
        }
        DB::table('fixtures')->insert($fixtures);
        DB::table('published_schedule_assignments')->insert($slots);
        $data = $this->read($actor);
        $this->assertTrue($data['limited']);
        $this->assertSame([], $data['players']);
    }

    public function test_three_players_at_three_venues_use_bounded_shared_reads(): void
    {
        [$actor, , $draw, $venue] = $this->context();
        foreach ([0, 1, 2] as $index) {
            $venueId = $index ? DB::table('venues')->insertGetId(['name' => 'Fictional Club '.$index]) : $venue;
            $active = $this->fixture($draw, $venueId, '2026-12-05 08:00:00');
            $this->mark($active);
            $this->fixture($draw, $venueId, '2026-12-05 14:00:00', Player::factory()->create(['userId' => $actor->id]));
        }
        DB::enableQueryLog();
        DB::flushQueryLog();
        $data = $this->read($actor);
        $queries = count(DB::getQueryLog());
        DB::disableQueryLog();
        $this->assertCount(3, $data['players']);
        $this->assertLessThan(120, $queries, 'A three-player household must not scan per-player venue histories.');
        foreach ($data['players'] as $player) $this->assertSame('Ready to play', $player['matches'][0]['status_label']);
        if (getenv('CT_MATCHES_TODAY_QA_HTML') === '1') file_put_contents(storage_path('framework/testing/matches-today/query-count.json'), json_encode(['three_players_three_venues_queries' => $queries]));
    }

    public function test_closed_walkover_and_retirement_with_released_bookings_do_not_block_another_players_queue(): void
    {
        [$actor, , $draw, $venue] = $this->context();
        $active = $this->fixture($draw, $venue, '2026-12-05 08:00:00');
        $this->mark($active);
        $closed = [];
        foreach ([3, 4] as $status) {
            $match = $this->fixture($draw, $venue, '2026-12-05 08:45:00');
            $match->update(['match_status' => $status, 'winner_registration' => $match->registration1_id]);
            $match->orderOfPlay()->delete();
            $closed[] = $match;
        }
        $this->fixture($draw, $venue, '2026-12-05 14:00:00', Player::factory()->create(['userId' => $actor->id]));
        $data = $this->read($actor);
        $this->assertSame('Ready to play', $data['players'][0]['matches'][0]['status_label']);
        $this->assertSame(0, $data['players'][0]['matches'][0]['ahead']);
        $this->assertDatabaseCount('published_schedule_assignments', 4);
        $this->assertDatabaseCount('order_of_plays', 2);
        // A correction reopening an unbooked match must immediately restore suppression.
        $closed[0]->update(['match_status' => 0, 'winner_registration' => null]);
        $this->assertNull($this->read($actor)['players'][0]['matches'][0]['ahead']);
    }

    public function test_linked_completed_walkover_does_not_disable_the_players_later_queue_status(): void
    {
        [$actor, , $draw, $venue] = $this->context();
        $player = Player::factory()->create(['userId' => $actor->id]);
        $active = $this->fixture($draw, $venue, '2026-12-05 08:00:00');
        $this->mark($active);
        $closed = $this->fixture($draw, $venue, '2026-12-05 08:45:00', $player);
        $closed->update(['match_status' => 3, 'winner_registration' => $closed->registration1_id]);
        $closed->orderOfPlay()->delete();
        $later = $this->fixture($draw, $venue, '2026-12-05 14:00:00', $player);
        $matches = collect($this->read($actor)['players'][0]['matches'])->keyBy('fixture_id');
        $this->assertCount(2, $matches);
        $this->assertSame('completed', $matches[$closed->id]['status']);
        $this->assertSame('Ready to play', $matches[$later->id]['status_label']);
        $this->assertSame(0, $matches[$later->id]['ahead']);
        $this->assertNull($matches[$closed->id]['alert_token']);
    }

    public function test_unresolved_deleted_or_privately_moved_bookings_still_suppress_the_queue(): void
    {
        [$actor, , $draw, $venue] = $this->context();
        $active = $this->fixture($draw, $venue, '2026-12-05 08:00:00');
        $this->mark($active);
        $unresolved = $this->fixture($draw, $venue, '2026-12-05 08:45:00');
        $this->fixture($draw, $venue, '2026-12-05 14:00:00', Player::factory()->create(['userId' => $actor->id]));
        $this->assertSame(1, $this->read($actor)['players'][0]['matches'][0]['ahead']);
        $unresolved->orderOfPlay->update(['time' => '2026-12-06 08:45:00']);
        $this->assertNull($this->read($actor)['players'][0]['matches'][0]['ahead']);
        $unresolved->orderOfPlay()->delete();
        $this->assertNull($this->read($actor)['players'][0]['matches'][0]['ahead']);
        // A raw automatic-looking status without a valid outcome is not a closed walkover.
        $unresolved->update(['match_status' => 3, 'winner_registration' => null]);
        $this->assertNull($this->read($actor)['players'][0]['matches'][0]['ahead']);
    }

    public function test_partial_scores_without_a_booking_cannot_be_mistaken_for_a_closed_published_match(): void
    {
        [$actor, , $draw, $venue] = $this->context();
        $draw->settings()->update(['score_format' => \App\Domain\Draws\Services\TennisScoreFormat::ONE_FULL_SET]);
        $active = $this->fixture($draw, $venue, '2026-12-05 08:00:00');
        $this->mark($active);
        $partial = $this->fixture($draw, $venue, '2026-12-05 08:45:00', null, 2);
        $partial->fixtureResults()->create(['set_nr' => 1, 'registration1_score' => 3, 'registration2_score' => 2]);
        $partial->orderOfPlay()->delete();
        $this->fixture($draw, $venue, '2026-12-05 14:00:00', Player::factory()->create(['userId' => $actor->id]));
        $this->assertNull($this->read($actor)['players'][0]['matches'][0]['ahead']);
        $partial->update(['match_status' => 1]);
        $this->assertNull($this->read($actor)['players'][0]['matches'][0]['ahead'], 'A completion flag alone does not validate an unfinished score.');
        $partial->update(['match_status' => 2]);
        $partial->fixtureResults()->update(['registration1_score' => 6, 'registration2_score' => 2]);
        $this->assertNull($this->read($actor)['players'][0]['matches'][0]['ahead'], 'In-progress status cannot release a queue slot even when a full set exists.');
        $partial->update(['match_status' => 1, 'winner_registration' => $partial->registration1_id]);
        $this->assertSame('Ready to play', $this->read($actor)['players'][0]['matches'][0]['status_label']);
    }

    public function test_view_draw_links_open_the_public_round_robin_and_playoff_pages_directly(): void
    {
        foreach (['round_robin', 'round_robin_playoffs', 'round_robin_round_robin', 'playoffs'] as $workflow) {
            [$actor, , $draw, $venue] = $this->context();
            $draw->settings()->update(['workflow' => $workflow]);
            $fixture = $this->fixture($draw, $venue, '2026-12-05 09:00:00', Player::factory()->create(['userId' => $actor->id]));
            $match = $this->read($actor)['players'][0]['matches'][0];
            $this->assertSame(route('public.roundrobin.show', $draw).'#fixture-'.$fixture->id, $match['url']);
            $response = $this->actingAs($actor)->get(strtok($match['url'], '#'))->assertOk()->assertViewIs('frontend.roundrobin.show');
            $response->assertSee('data-draw-family-focus', false);
            $draw->update(['published' => false]);
            $this->assertSame([], $this->read($actor)['players']);
            $this->get(strtok($match['url'], '#'))->assertForbidden();
        }
    }

    public function test_view_draw_link_retains_the_frontend_bracket_for_legacy_draws(): void
    {
        [$actor, , $draw, $venue] = $this->context();
        $draw->settings()->update(['workflow' => null]);
        $fixture = $this->fixture($draw, $venue, '2026-12-05 09:00:00', Player::factory()->create(['userId' => $actor->id]));
        $match = $this->read($actor)['players'][0]['matches'][0];
        $this->assertSame(route('frontend.showDraw', $draw).'#fixture-'.$fixture->id, $match['url']);
        $this->actingAs($actor)->get(strtok($match['url'], '#'))->assertOk()->assertViewIs('frontend.draw.show');
    }

    public function test_view_draw_link_opens_the_actual_generated_flexible_monrad_public_page(): void
    {
        [$actor, $event, $draw, $venue] = $this->context();
        $draw->update(['published' => false]);
        $draw->settings()->update(['workflow' => 'custom_monrad']);
        $admin = User::factory()->create();
        $event->admins()->attach($admin);
        $this->actingAs($admin);
        $slots = [];
        foreach (['aa', 'ab', 'ba', 'bb'] as $index => $path) {
            $player = Player::factory()->create(['userId' => $index === 0 ? $actor->id : null]);
            $registration = Registration::factory()->create();
            $registration->players()->attach($player);
            $registration->categoryEvents()->attach($draw->category_event_id, ['status' => 'registered', 'payment_status_id' => 1]);
            $slots[$path] = ['type' => 'player', 'id' => $registration->id];
        }
        $service = app(\App\Services\Draw\FlexibleMonradService::class);
        $service->save($draw, ['size' => 4, 'slots' => $slots], 0);
        $record = $service->generate($draw, 1);
        $draw->update(['published' => true]);
        $fixture = Fixture::findOrFail($record->fixture_map['main_a']);
        OrderOfPlay::create(['fixture_id' => $fixture->id, 'draw_id' => $draw->id, 'venue_id' => $venue,
            'court' => '1', 'time' => '2026-12-05 09:00:00', 'duration_minutes' => 45]);
        DB::table('published_schedule_assignments')->insert(['event_id' => $event->id, 'draw_id' => $draw->id,
            'fixture_kind' => 'individual', 'fixture_id' => $fixture->id, 'scheduled_at' => '2026-12-05 09:00:00',
            'venue_id' => $venue, 'court' => '1', 'duration' => 45, 'published_at' => now()]);
        $this->actingAs($actor);
        $match = $this->read($actor)['players'][0]['matches'][0];
        $this->assertSame(route('public.flexible-monrad.show', $draw).'#fixture-'.$fixture->id, $match['url']);
        $response = $this->get(strtok($match['url'], '#'))->assertOk()->assertViewIs('backend.draw.flexible-monrad');
        $response->assertSee('id="fm-config"', false)->assertSee('"readOnly":true', false);
        $draw->update(['published' => false]);
        $this->assertSame([], $this->read($actor)['players']);
        $this->get(strtok($match['url'], '#'))->assertForbidden();
    }

    public function test_untracked_queue_estimates_groups_using_six_courts_scheduled_today_across_draws(): void
    {
        [$actor, $event, $draw, $venue] = $this->context();
        // Configured physical capacity must not substitute for courts in today's programme.
        $event->venues()->attach($venue, ['num_courts' => 12]);
        $draw->venues()->attach($venue, ['num_courts' => 12]);
        $sibling = Draw::factory()->create(['event_id' => $event->id, 'category_event_id' => $draw->category_event_id,
            'published' => true, 'oop_published' => true]);
        foreach (range(1, 6) as $court) {
            $closed = $this->fixture($court <= 4 ? $draw : $sibling, $venue, '2026-12-05 08:00:00');
            $this->court($closed, (string) $court);
            $closed->update(['match_status' => 3, 'winner_registration' => $closed->registration1_id]);
        }
        // Yesterday's seventh court and another venue's eighth court do not count here.
        $yesterday = $this->fixture($draw, $venue, '2026-12-04 08:00:00');
        $this->court($yesterday, '7');
        $otherVenue = DB::table('venues')->insertGetId(['name' => 'Other Fictional Club']);
        $elsewhere = $this->fixture($draw, $otherVenue, '2026-12-05 08:00:00');
        $this->court($elsewhere, '8');
        $player = Player::factory()->create(['userId' => $actor->id]);
        $expected = [];
        foreach (range(0, 12) as $index) {
            $own = in_array($index, [0, 5, 6, 11, 12], true);
            $fixture = $this->fixture($draw, $venue, sprintf('2026-12-05 14:%02d:00', $index), $own ? $player : null);
            if ($own) $expected[$fixture->id] = (intdiv($index, 6) + 1) * 6;
        }
        $matches = $this->read($actor)['players'][0]['matches'];
        $this->assertCount(5, $matches);
        foreach ($matches as $match) {
            $band = $expected[$match['fixture_id']];
            $this->assertSame('estimated', $match['status']);
            $this->assertSame(['scheduled_courts' => 6, 'within_matches' => $band], $match['estimate']);
            $this->assertSame($band === 6 ? 'Estimated: among the next 6 matches to go on' : 'Estimated: within the next '.$band.' matches to go on', $match['status_label']);
            $this->assertSame('Based on today’s 6 scheduled courts.', $match['status_detail']);
            $this->assertNull($match['ahead']);
            $this->assertNull($match['alert_token']);
        }
    }

    public function test_live_marks_override_estimates_with_exact_counts_and_only_actual_calls(): void
    {
        [$actor, , $draw, $venue] = $this->context();
        $first = $this->fixture($draw, $venue, '2026-12-05 08:00:00');
        $second = $this->fixture($draw, $venue, '2026-12-05 08:45:00');
        $target = $this->fixture($draw, $venue, '2026-12-05 14:00:00', Player::factory()->create(['userId' => $actor->id]));
        $estimated = $this->read($actor)['players'][0]['matches'][0];
        $this->assertSame('estimated', $estimated['status']);
        $this->assertSame(3, $estimated['estimate']['within_matches']);
        $this->assertNull($estimated['alert_token']);
        $this->mark($first);
        $live = $this->read($actor)['players'][0]['matches'][0];
        $this->assertSame('1 match until you’re on', $live['status_label']);
        $this->assertSame(1, $live['ahead']);
        $this->assertNull($live['estimate']);
        $this->assertNull($live['status_detail']);
        $this->mark($second);
        $ready = $this->read($actor)['players'][0]['matches'][0];
        $this->assertSame('Ready to play', $ready['status_label']);
        $this->assertNull($ready['alert_token']);
        $this->mark($target);
        $this->assertNotNull($this->read($actor)['players'][0]['matches'][0]['alert_token']);
        $this->mark($target, 'match_stopped');
        $this->mark($first, 'match_stopped');
        $this->mark($second, 'match_stopped');
        $this->assertSame('estimated', $this->read($actor)['players'][0]['matches'][0]['status']);
    }

    public function test_unknown_courts_and_private_queue_divergence_do_not_generate_estimates(): void
    {
        [$actor, $event, $draw, $venue] = $this->context();
        $target = $this->fixture($draw, $venue, '2026-12-05 14:00:00', Player::factory()->create(['userId' => $actor->id]));
        $this->court($target, '   ');
        $unknown = $this->read($actor)['players'][0]['matches'][0];
        $this->assertSame('scheduled', $unknown['status']);
        $this->assertNull($unknown['estimate']);
        $this->court($target, '1');
        $this->assertSame('Estimated: next match to go on', $this->read($actor)['players'][0]['matches'][0]['status_label']);
        $private = Draw::factory()->create(['event_id' => $event->id, 'category_event_id' => $draw->category_event_id,
            'published' => false, 'oop_published' => false]);
        $hidden = $this->fixture($private, $venue, '2026-12-05 09:00:00');
        $this->court($hidden, 'Secret court label');
        $data = $this->read($actor);
        $this->assertSame('scheduled', $data['players'][0]['matches'][0]['status']);
        $this->assertNull($data['players'][0]['matches'][0]['estimate']);
        $this->assertStringNotContainsString('Secret court label', json_encode($data));
        $hidden->orderOfPlay()->delete();
        $target->orderOfPlay()->update(['time' => '2026-12-06 14:00:00']);
        $this->assertNull($this->read($actor)['players'][0]['matches'][0]['estimate']);
    }

    public function test_scheduled_court_count_deduplicates_labels_and_ignores_blank_rows(): void
    {
        [$actor, , $draw, $venue] = $this->context();
        foreach (['1', ' 1 ', 'A', '', '   '] as $label) {
            $closed = $this->fixture($draw, $venue, '2026-12-05 08:00:00');
            $this->court($closed, $label);
            $closed->update(['match_status' => 3, 'winner_registration' => $closed->registration1_id]);
        }
        $this->fixture($draw, $venue, '2026-12-05 14:00:00', Player::factory()->create(['userId' => $actor->id]));
        $match = $this->read($actor)['players'][0]['matches'][0];
        $this->assertSame(['scheduled_courts' => 2, 'within_matches' => 2], $match['estimate']);
        $this->assertSame('Estimated: among the next 2 matches to go on', $match['status_label']);
    }

    public function test_completed_scores_follow_displayed_participants_for_linked_winners_and_losers(): void
    {
        [$actor, , $draw, $venue] = $this->context();
        $draw->settings()->update(['score_format' => \App\Domain\Draws\Services\TennisScoreFormat::BEST_OF_3_MATCH_TIEBREAK]);
        $home = Player::factory()->create(['userId' => $actor->id]);
        $first = $this->fixture($draw, $venue, '2026-12-05 09:00:00', $home);
        $away = $first->registration2->players->first();
        $actor->players()->attach($away);
        foreach ([3 => [10, 8], 1 => [6, 4], 2 => [4, 6]] as $number => [$left, $right]) {
            $first->fixtureResults()->create(['set_nr' => $number, 'registration1_score' => $left, 'registration2_score' => $right]);
        }
        $first->update(['match_status' => 1, 'winner_registration' => $first->registration1_id]);
        $second = $this->fixture($draw, $venue, '2026-12-05 10:00:00', $home);
        $second->update(['registration1_id' => $first->registration1_id, 'registration2_id' => $first->registration2_id,
            'match_status' => 1, 'winner_registration' => $first->registration2_id]);
        foreach ([[4, 6], [6, 4], [8, 10]] as $index => [$left, $right]) {
            $second->fixtureResults()->create(['set_nr' => $index + 1, 'registration1_score' => $left, 'registration2_score' => $right]);
        }
        $groups = $this->read($actor)['players'];
        $this->assertCount(2, $groups);
        foreach ($groups as $group) {
            $matches = collect($group['matches'])->keyBy('fixture_id');
            $this->assertSame([$home->full_name, $away->full_name], $matches[$first->id]['participants']);
            $this->assertSame([$home->full_name, $away->full_name], $matches[$second->id]['participants']);
            $this->assertSame('6-4 4-6 10-8', $matches[$first->id]['score']);
            $this->assertSame('4-6 6-4 8-10', $matches[$second->id]['score']);
            $this->assertSame($group['id'] === (int) $home->id ? 'won' : 'lost', $matches[$first->id]['outcome']);
            $this->assertSame($group['id'] === (int) $home->id ? 'lost' : 'won', $matches[$second->id]['outcome']);
            $this->assertSame('completed', $matches[$first->id]['status']);
            $this->assertSame('completed', $matches[$second->id]['status']);
        }
    }

    public function test_walkover_retirement_and_void_results_do_not_invent_played_scores(): void
    {
        [$actor, , $draw, $venue] = $this->context();
        $player = Player::factory()->create(['userId' => $actor->id]);
        $walkover = $this->fixture($draw, $venue, '2026-12-05 09:00:00', $player);
        $walkover->update(['match_status' => 3, 'winner_registration' => $walkover->registration1_id]);
        $retirement = $this->fixture($draw, $venue, '2026-12-05 10:00:00', $player);
        $retirement->fixtureResults()->create(['set_nr' => 1, 'registration1_score' => 3, 'registration2_score' => 2]);
        $retirement->update(['match_status' => 4, 'winner_registration' => $retirement->registration2_id]);
        $void = $this->fixture($draw, $venue, '2026-12-05 11:00:00', $player);
        $void->fixtureResults()->create(['set_nr' => 1, 'registration1_score' => 6, 'registration2_score' => 1]);
        $void->update(['stage' => 'RR', 'round_robin_voided_registration_id' => $void->registration1_id]);
        $matches = collect($this->read($actor)['players'][0]['matches'])->keyBy('fixture_id');
        $this->assertSame('W/O', $matches[$walkover->id]['score']);
        $this->assertSame('3-2 RET', $matches[$retirement->id]['score']);
        $this->assertSame('Void · withdrawn from group', $matches[$void->id]['score']);
        $this->assertSame('won', $matches[$walkover->id]['outcome']);
        $this->assertSame('lost', $matches[$retirement->id]['outcome'], 'The retirement winner overrides the player leading the partial score.');
        $this->assertSame('void', $matches[$void->id]['outcome']);
        $this->assertStringNotContainsString('6-1', $matches[$void->id]['score']);
        foreach ($matches as $match) $this->assertSame('completed', $match['status']);
        $this->assertDatabaseCount('fixture_results', 2);
    }

    public function test_marked_partial_scores_stay_on_court_and_do_not_expose_a_completed_result(): void
    {
        [$actor, , $draw, $venue] = $this->context();
        $draw->settings()->update(['score_format' => \App\Domain\Draws\Services\TennisScoreFormat::ONE_FULL_SET]);
        $fixture = $this->fixture($draw, $venue, '2026-12-05 09:00:00', Player::factory()->create(['userId' => $actor->id]));
        $this->mark($fixture);
        $fixture->fixtureResults()->create(['set_nr' => 1, 'registration1_score' => 3, 'registration2_score' => 2]);
        $match = $this->read($actor)['players'][0]['matches'][0];
        $this->assertSame('on_court', $match['status']);
        $this->assertNull($match['score']);
        $this->assertNull($match['outcome']);
        $fixture->fixtureResults()->update(['registration1_score' => 6, 'registration2_score' => 2]);
        $this->assertNull($this->read($actor)['players'][0]['matches'][0]['score']);
        $fixture->update(['match_status' => 1, 'winner_registration' => $fixture->registration1_id]);
        $this->assertSame('6-2', $this->read($actor)['players'][0]['matches'][0]['score']);
        $this->assertSame('won', $this->read($actor)['players'][0]['matches'][0]['outcome']);
    }

    public function test_private_partial_tracking_and_unpublished_results_do_not_leak_into_public_status(): void
    {
        [$actor, $event, $draw, $venue] = $this->context();
        $target = $this->fixture($draw, $venue, '2026-12-05 14:00:00', Player::factory()->create(['userId' => $actor->id]));
        $private = Draw::factory()->create(['event_id' => $event->id, 'category_event_id' => $draw->category_event_id,
            'published' => false, 'oop_published' => false]);
        $hidden = $this->fixture($private, $venue, '2026-12-05 09:00:00');
        $this->mark($hidden);
        $hidden->fixtureResults()->create(['set_nr' => 1, 'registration1_score' => 3, 'registration2_score' => 2]);
        $match = $this->read($actor)['players'][0]['matches'][0];
        $this->assertSame('scheduled', $match['status']);
        $this->assertNull($match['estimate']);
        $this->assertNull($match['ahead']);
        $this->assertNull($match['score']);
        $target->fixtureResults()->create(['set_nr' => 1, 'registration1_score' => 6, 'registration2_score' => 4]);
        $target->update(['match_status' => 1, 'winner_registration' => $target->registration1_id]);
        $draw->update(['published' => false]);
        $this->assertSame([], $this->read($actor)['players']);
        $draw->update(['published' => true, 'oop_published' => false]);
        $this->assertSame([], $this->read($actor)['players']);
    }

    public function test_completed_timed_draw_has_a_neutral_draw_outcome(): void
    {
        [$actor, , $draw, $venue] = $this->context();
        $draw->settings()->update(['score_format' => \App\Domain\Draws\Services\TennisScoreFormat::TIMED]);
        $fixture = $this->fixture($draw, $venue, '2026-12-05 09:00:00', Player::factory()->create(['userId' => $actor->id]));
        $fixture->update(['stage' => 'RR', 'match_status' => 1]);
        $fixture->fixtureResults()->create(['set_nr' => 1, 'registration1_score' => 3, 'registration2_score' => 3]);
        $match = $this->read($actor)['players'][0]['matches'][0];
        $this->assertSame('completed', $match['status']);
        $this->assertSame('3-3', $match['score']);
        $this->assertSame('draw', $match['outcome']);
    }

    public function test_an_ambiguous_player_on_both_sides_is_not_assigned_a_won_or_lost_outcome(): void
    {
        [$actor, , $draw, $venue] = $this->context();
        $player = Player::factory()->create(['userId' => $actor->id]);
        $fixture = $this->fixture($draw, $venue, '2026-12-05 09:00:00', $player);
        $fixture->registration2->players()->sync([$player->id]);
        $fixture->update(['match_status' => 1, 'winner_registration' => $fixture->registration1_id]);
        $fixture->fixtureResults()->create(['set_nr' => 1, 'registration1_score' => 6, 'registration2_score' => 2]);
        $match = $this->read($actor)['players'][0]['matches'][0];
        $this->assertSame('completed', $match['status']);
        $this->assertSame('6-2', $match['score']);
        $this->assertNull($match['outcome']);
    }
}
