<?php

namespace Tests\Feature\Draw;

use App\Models\{CategoryEvent, Draw, Event, EventConvenor, Fixture, FixtureResult, FlexibleMonradDraw, OrderOfPlay, Player, Registration, User, Venue};
use App\Services\Draw\{FlexibleMonradPdfLayout, FlexibleMonradService};
use App\Services\Scoring\VenueQueueState;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class ChallengeDeclineTest extends TestCase
{
    use RefreshDatabase;

    public function test_confirmed_player_can_decline_before_opponent_qualifies_then_normal_walkover_applies_in_all_six_categories(): void
    {
        foreach (['U11 boys', 'U11 girls', 'U12 boys', 'U12 girls', 'U13 boys', 'U13 girls'] as $index => $name) {
            $c = $this->context($name);
            $before = $this->snapshot();
            $page = $this->get($this->workspace($c))->assertOk();
            $match = $page->viewData('matches')->firstWhere('id', $c['target']->id);
            $this->assertSame([['id' => $c['players'][0]->id, 'name' => $name.' Alpha Player']], $match->scoring_decline_candidates);
            $this->assertSame($before, $this->snapshot());
            $this->assertStringContainsString('js-challenge-decline', $page->getContent());
            if ($index === 0) $this->export('before', $page->getContent());
            $this->putJson($this->endpoint($c), $this->payload($c))->assertOk();
            $pending = $this->snapshot();
            foreach ($before as $table => $rows) if (!in_array($table, ['flexible_monrad_draws', 'draw_audit_logs'], true)) $this->assertSame($rows, $pending[$table], $table);
            $this->assertNull($c['target']->fresh()->winner_registration);
            $this->assertNull($c['target']->fresh()->registration1_id);
            $this->assertSame(0, (int) $c['target']->fresh()->match_status);
            $record = $c['draw']->flexibleMonrad()->first();
            $intent = $record->graph['challenge_declines']['challenge_2'][$c['players'][0]->id];
            $this->assertSame($c['actor']->id, $intent['recorded_by']);
            $this->assertSame($c['draw']->id, $intent['draw_id']);
            $this->assertSame($c['event']->id, $intent['event_id']);
            $this->assertSame($c['target']->id, $intent['fixture_id']);
            $this->putJson($this->endpoint($c), $this->payload($c))->assertOk();
            $this->assertSame($pending, $this->snapshot(), 'Repeated declaration must be idempotent.');
            $page = $this->get($this->workspace($c))->assertOk();
            if ($index === 0) $this->export('pending', $page->getContent());
            $page->assertSee($name.' Alpha Player declined this challenge · awaiting opponent');
            $this->assertSame([['id' => $c['players'][0]->id, 'name' => $name.' Alpha Player']], $page->viewData('matches')->firstWhere('id', $c['target']->id)->scoring_challenge_declines);
            $public = $this->getJson(route('public.flexible-monrad.live', $c['draw']))->assertOk();
            $this->assertStringNotContainsString('recorded_by', $public->getContent());
            $this->assertStringNotContainsString('recorded_at', $public->getContent());
            $this->assertStringNotContainsString('challenge_decline_registration_ids', $public->getContent());
            app(FlexibleMonradService::class)->score($c['draw'], $c['sources'][1]->id, [[6, 2]], $record->revision, false);
            $target = $c['target']->fresh();
            $this->assertTrue($target->isWalkover());
            $this->assertSame($c['players'][2]->id, (int) $target->winner_registration);
            $this->assertSame([$c['players'][0]->id, $c['players'][2]->id], [(int) $target->registration1_id, (int) $target->registration2_id]);
            $this->assertSame(0, $target->fixtureResults()->count());
            $this->assertSame(0, $target->orderOfPlay()->count());
            $this->assertSame(0, DB::table('schedules')->where('fixture_id', $target->id)->count());
            $this->assertSame($before['published_schedule_assignments'], $this->snapshot()['published_schedule_assignments']);
            $this->assertSame($before['category_event_registrations'], $this->snapshot()['category_event_registrations']);
            $this->assertDatabaseMissing('event_competition_absences', ['registration_id' => $c['players'][0]->id]);
            $state = app(FlexibleMonradService::class)->state($c['draw']->fresh());
            $positions = collect($state['positions']);
            $this->assertSame(2, $positions->firstWhere('player', $c['players'][2]->id)['position']);
            $this->assertSame(3, $positions->firstWhere('player', $c['players'][0]->id)['position']);
            $this->assertFalse($positions->contains(fn ($row) => ($row['status'] ?? null) === 'dnf'));
            $this->assertNotContains('DNF', array_column(app(FlexibleMonradPdfLayout::class)->build($state)['positions'], 'position'));
            $page = $this->get($this->workspace($c, 'completed'))->assertOk();
            $completed = $page->viewData('matches')->firstWhere('id', $target->id);
            $this->assertNotNull($completed);
            $this->assertTrue($completed->scoring_resolved);
            $this->assertFalse(app(VenueQueueState::class)->waiting($completed));
            if ($index === 0) $this->export('completed', $page->getContent());
        }
    }

    public function test_ready_declaration_closes_only_its_target_and_preserves_unrelated_automatic_booking_and_withdrawn_membership(): void
    {
        $c = $this->context('Scoped ready girls', true);
        $unrelated = Fixture::factory()->create(['draw_id' => $c['draw']->id, 'stage' => 'FM', 'match_nr' => 50,
            'registration1_id' => $c['players'][1]->id, 'registration2_id' => $c['players'][3]->id]);
        OrderOfPlay::create(['fixture_id' => $unrelated->id, 'draw_id' => $c['draw']->id, 'venue_id' => $c['venue']->id, 'court' => '2', 'time' => '2026-12-06 12:00:00']);
        $record = $c['draw']->flexibleMonrad;
        $graph = $record->graph; $map = $record->fixture_map;
        $graph['nodes']['unrelated'] = ['sources' => [['type' => 'player', 'id' => $c['players'][1]->id], ['type' => 'player', 'id' => $c['players'][3]->id]], 'section' => 'Other placements', 'round' => 1];
        $map['unrelated'] = $unrelated->id;
        $graph['withdrawn'] = [$c['players'][1]->id];
        $graph['automatic']['unrelated'] = 'walkover';
        $graph['notification_pairs']['unrelated'] = ['players' => [$c['players'][1]->id, $c['players'][3]->id], 'winner' => $c['players'][3]->id, 'unavailable' => $c['players'][1]->id];
        $record->update(['graph' => $graph, 'fixture_map' => $map]);
        $c['draw']->registrations()->attach($c['players'][1]->id);
        DB::table('category_event_registrations')->where('registration_id', $c['players'][1]->id)->update(['withdrawn_at' => now()]);
        $before = $this->snapshot();
        $unrelatedBefore = $unrelated->fresh()->getAttributes();
        $unrelatedBooking = $unrelated->orderOfPlay()->first()->getAttributes();
        $this->putJson($this->endpoint($c), $this->payload($c))->assertOk();
        $this->assertTrue($c['target']->fresh()->isWalkover());
        $this->assertSame($unrelatedBefore, $unrelated->fresh()->getAttributes());
        $this->assertSame($unrelatedBooking, $unrelated->orderOfPlay()->first()->getAttributes());
        foreach (['fixture_results', 'published_schedule_assignments', 'category_event_registrations', 'draw_registrations', 'event_competition_absences'] as $table) $this->assertSame($before[$table], $this->snapshot()[$table], $table);
        $afterGraph = $record->fresh()->graph;
        $this->assertSame($graph['withdrawn'], $afterGraph['withdrawn']);
        $this->assertSame($graph['notification_pairs'], $afterGraph['notification_pairs']);
        $this->assertSame('walkover', $afterGraph['automatic']['unrelated']);
        $this->assertArrayNotHasKey('unrelated', $afterGraph['absence_bookings'] ?? []);
    }

    public function test_pending_cancel_is_idempotent_and_applied_walkover_clear_removes_intent_before_canonical_rollback(): void
    {
        $c = $this->context('Cancellation girls');
        $before = $this->snapshot();
        $this->putJson($this->endpoint($c), $this->payload($c))->assertOk();
        $this->putJson($this->endpoint($c), $this->payload($c, false))->assertOk();
        $cancelled = $this->snapshot();
        foreach ($before as $table => $rows) if (!in_array($table, ['flexible_monrad_draws', 'draw_audit_logs'], true)) $this->assertSame($rows, $cancelled[$table]);
        $this->assertArrayNotHasKey('challenge_declines', $c['draw']->flexibleMonrad()->first()->graph);
        $this->putJson($this->endpoint($c), $this->payload($c, false))->assertOk();
        $this->assertSame($cancelled, $this->snapshot());
        $c = $this->context('Applied girls', true);
        $booking = $c['target']->orderOfPlay()->first()->getAttributes();
        $this->putJson($this->endpoint($c), $this->payload($c))->assertOk();
        $revision = $c['draw']->flexibleMonrad()->value('revision');
        $this->putJson(route('flexible-monrad.score', [$c['draw'], $c['target']->id]), ['revision' => $revision, 'sets' => null, 'clear_walkover' => true])->assertOk();
        $this->assertArrayNotHasKey('challenge_declines', $c['draw']->flexibleMonrad()->first()->graph);
        $this->assertNull($c['target']->fresh()->winner_registration);
        $this->assertSame(0, (int) $c['target']->fresh()->match_status);
        $this->assertSame($booking['time'], $c['target']->orderOfPlay()->first()->time);
        $state = app(FlexibleMonradService::class)->state($c['draw']->fresh());
        $this->assertNull(((array) $state['matches'])['challenge_2']['automatic']);
        $this->assertSame(0, $c['target']->fixtureResults()->count());
    }

    public function test_previous_result_stands_and_changed_qualification_never_transfers_the_decline(): void
    {
        $c = $this->context('Prior girls');
        $prior = Fixture::factory()->create(['draw_id' => $c['draw']->id, 'stage' => 'FM', 'match_nr' => 0,
            'registration1_id' => $c['players'][0]->id, 'registration2_id' => $c['players'][2]->id, 'winner_registration' => $c['players'][0]->id, 'match_status' => 1]);
        $prior->fixtureResults()->create(['set_nr' => 1, 'registration1_score' => 6, 'registration2_score' => 4]);
        $record = $c['draw']->flexibleMonrad;
        $graph = $record->graph; $map = $record->fixture_map;
        $graph['nodes']['prior'] = ['sources' => [['type' => 'player', 'id' => $c['players'][0]->id], ['type' => 'player', 'id' => $c['players'][2]->id]], 'section' => 'Earlier match', 'round' => 1];
        $map['prior'] = $prior->id;
        $record->update(['graph' => $graph, 'fixture_map' => $map]);
        $this->putJson($this->endpoint($c), $this->payload($c))->assertOk();
        app(FlexibleMonradService::class)->score($c['draw'], $c['sources'][1]->id, [[6, 2]], $c['draw']->flexibleMonrad()->value('revision'), false);
        $this->assertSame(5, (int) $c['target']->fresh()->match_status);
        $this->assertSame($c['players'][0]->id, (int) $c['target']->fresh()->winner_registration);
        $match = ((array) app(FlexibleMonradService::class)->state($c['draw']->fresh())['matches'])['challenge_2'];
        $this->assertSame('previous_result', $match['automatic']);
        $this->assertFalse($c['target']->fresh()->isWalkover());
        $this->assertSame(0, $c['target']->fixtureResults()->count());
        $before = $this->snapshot();
        $this->putJson($this->endpoint($c), $this->payload($c))->assertUnprocessable();
        $this->assertSame($before, $this->snapshot());
        $c = $this->context('Changed boys');
        $this->putJson($this->endpoint($c), $this->payload($c))->assertOk();
        $service = app(FlexibleMonradService::class);
        $service->score($c['draw'], $c['sources'][0]->id, [[2, 6]], $c['draw']->flexibleMonrad()->value('revision'), false);
        $service->score($c['draw'], $c['sources'][1]->id, [[6, 2]], $c['draw']->flexibleMonrad()->value('revision'), false);
        $this->assertSame(0, (int) $c['target']->fresh()->match_status);
        $this->assertNull($c['target']->fresh()->winner_registration);
        $this->assertSame($c['players'][1]->id, (int) $c['target']->fresh()->registration1_id);
        $this->get($this->workspace($c))->assertOk()->assertSee('decline no longer applies to the current pairing');
    }

    public function test_unknown_players_stale_revisions_conflicting_assignments_and_foreign_intent_bindings_reject_without_writes(): void
    {
        foreach (['unknown', 'stale', 'conflict', 'event_id', 'draw_id', 'fixture_id', 'registration_id'] as $case) {
            $c = $this->context($case);
            $payload = $this->payload($c);
            if ($case === 'unknown') $payload['registration_id'] = $c['players'][2]->id;
            if ($case === 'stale') $payload['revision'] = 0;
            if ($case === 'conflict') $c['target']->update(['registration1_id' => $c['players'][1]->id]);
            if (in_array($case, ['event_id', 'draw_id', 'fixture_id', 'registration_id'], true)) {
                $record = $c['draw']->flexibleMonrad;
                $graph = $record->graph;
                $graph['challenge_declines']['challenge_2'][$c['players'][0]->id] = array_replace(['event_id' => $c['event']->id,
                    'draw_id' => $c['draw']->id, 'fixture_id' => $c['target']->id, 'registration_id' => $c['players'][0]->id], [$case => 999999]);
                $record->update(['graph' => $graph]);
            }
            $before = $this->snapshot();
            $this->putJson($this->endpoint($c), $payload)->assertConflict();
            $this->assertSame($before, $this->snapshot(), $case);
        }
    }

    public function test_supported_format_current_venue_and_event_authorization_remain_required(): void
    {
        foreach (['legacy', 'rolling', 'disabled', 'venue', 'event'] as $case) {
            $c = $this->context($case);
            $record = $c['draw']->flexibleMonrad;
            if ($case === 'legacy') { $draft = $record->draft; $draft['mode'] = 'custom_monrad'; $record->update(['draft' => $draft]); }
            if (in_array($case, ['rolling', 'disabled'], true)) {
                $graph = $record->graph;
                if ($case === 'rolling') $graph['rolling_challenges'] = true;
                else $graph['nodes']['challenge_2']['challenge_enabled'] = false;
                $record->update(['graph' => $graph]);
            }
            if ($case === 'venue') {
                $actor = User::factory()->create()->assignRole('score-keeper');
                EventConvenor::create(['event_id' => $c['event']->id, 'user_id' => $actor->id, 'role' => 'score-keeper', 'venue_id' => Venue::forceCreate(['name' => 'Other venue'])->id]);
                $this->actingAs($actor);
            }
            $url = $this->endpoint($c);
            if ($case === 'event') {
                $other = Event::factory()->create();
                DB::table('event_admins')->insert(['event_id' => $other->id, 'user_id' => $c['actor']->id]);
                $url = route('frontend.scoring.fixtures.challenge-decline', [$other, $c['target']]);
            }
            $before = $this->snapshot();
            $this->putJson($url, $this->payload($c))->assertStatus($case === 'venue' ? 403 : ($case === 'event' ? 404 : 422));
            $this->assertSame($before, $this->snapshot());
        }
    }

    public function test_both_declines_are_review_only_and_cancelling_one_allows_the_other_declaration_to_resolve(): void
    {
        $c = $this->context('Both declined', true);
        $record = $c['draw']->flexibleMonrad; $graph = $record->graph;
        foreach ([0, 2] as $index) $graph['challenge_declines']['challenge_2'][$c['players'][$index]->id] = [
            'event_id' => $c['event']->id, 'draw_id' => $c['draw']->id, 'fixture_id' => $c['target']->id, 'registration_id' => $c['players'][$index]->id];
        $record->update(['graph' => $graph]);
        $before = $this->snapshot();
        $page = $this->get($this->workspace($c))->assertOk()->assertSee('Both players declined this challenge');
        $match = $page->viewData('matches')->firstWhere('id', $c['target']->id);
        $this->assertTrue($match->scoring_blocked);
        $this->assertFalse($match->scoring_resolved);
        $this->assertFalse(app(VenueQueueState::class)->waiting($match));
        $this->assertSame($before, $this->snapshot());
        $this->putJson($this->endpoint($c), $this->payload($c, false))->assertOk();
        $this->assertSame($c['players'][0]->id, (int) $c['target']->fresh()->winner_registration);
        $this->assertTrue($c['target']->fresh()->isWalkover());
    }

    public function test_applied_clear_rejects_scored_descendants_or_booking_conflicts_and_rolls_back_its_intent_removal(): void
    {
        foreach (['descendant', 'booking'] as $case) {
            $c = $this->context($case, true);
            $this->putJson($this->endpoint($c), $this->payload($c))->assertOk();
            if ($case === 'descendant') {
                $later = Fixture::factory()->create(['draw_id' => $c['draw']->id, 'stage' => 'FM', 'match_nr' => 101,
                    'registration1_id' => $c['players'][2]->id, 'registration2_id' => $c['players'][1]->id, 'winner_registration' => $c['players'][2]->id, 'match_status' => 1]);
                $later->fixtureResults()->create(['set_nr' => 1, 'registration1_score' => 6, 'registration2_score' => 2]);
                $record = $c['draw']->flexibleMonrad()->first(); $graph = $record->graph; $map = $record->fixture_map;
                $graph['nodes']['later'] = ['sources' => [['type' => 'winner', 'match' => 'challenge_2'], ['type' => 'player', 'id' => $c['players'][1]->id]], 'section' => 'Later result', 'round' => 2];
                $map['later'] = $later->id;
                $record->update(['graph' => $graph, 'fixture_map' => $map]);
            } else {
                $other = Fixture::factory()->create(['draw_id' => Draw::factory()->create(['event_id' => $c['event']->id])->id]);
                OrderOfPlay::create(['fixture_id' => $other->id, 'draw_id' => $other->draw_id, 'venue_id' => $c['venue']->id,
                    'time' => '2026-12-06 10:30:00', 'court' => '1', 'duration_minutes' => 60]);
            }
            $before = $this->snapshot();
            $this->putJson(route('flexible-monrad.score', [$c['draw'], $c['target']->id]), ['revision' => $c['draw']->flexibleMonrad()->value('revision'),
                'sets' => null, 'clear_walkover' => true])->assertConflict();
            $this->assertSame($before, $this->snapshot(), $case);
            $this->assertTrue($c['target']->fresh()->isWalkover());
        }
    }

    public function test_explicit_played_correction_cancels_the_applied_declaration_without_later_reapplication(): void
    {
        $c = $this->context('Corrected decline', true);
        $this->putJson($this->endpoint($c), $this->payload($c))->assertOk();
        $service = app(FlexibleMonradService::class);
        $service->score($c['draw'], $c['target']->id, [[6, 2]], $c['draw']->flexibleMonrad()->value('revision'), false);
        $this->assertArrayNotHasKey('challenge_declines', $c['draw']->flexibleMonrad()->first()->graph);
        $this->assertSame(1, (int) $c['target']->fresh()->match_status);
        $service->score($c['draw'], $c['target']->id, null, $c['draw']->flexibleMonrad()->value('revision'), false);
        $this->assertSame(0, (int) $c['target']->fresh()->match_status);
        $this->assertNull($c['target']->fresh()->winner_registration);
    }

    public function test_venue_bound_scorer_can_clear_only_an_owned_declaration_at_their_authorized_venue(): void
    {
        foreach (['own', 'other', 'forged', 'reassigned'] as $case) {
            $c = $this->context('Venue clear '.$case, true);
            $this->putJson($this->endpoint($c), $this->payload($c))->assertOk();
            $otherVenue = Venue::forceCreate(['name' => 'Other scoring venue']);
            $scorer = User::factory()->create()->assignRole('score-keeper');
            EventConvenor::create(['event_id' => $c['event']->id, 'user_id' => $scorer->id, 'role' => 'score-keeper',
                'venue_id' => $case === 'other' ? $otherVenue->id : $c['venue']->id]);
            if ($case === 'forged') {
                $record = $c['draw']->flexibleMonrad()->first(); $graph = $record->graph;
                $graph['challenge_declines']['challenge_2'][$c['players'][0]->id]['fixture_id'] = 999999;
                $record->update(['graph' => $graph]);
            }
            if ($case === 'reassigned') OrderOfPlay::create(['fixture_id' => $c['target']->id, 'draw_id' => $c['draw']->id,
                'venue_id' => $otherVenue->id, 'time' => '2026-12-06 12:00:00', 'court' => '1']);
            $before = $this->snapshot();
            $this->actingAs($scorer);
            $response = $this->putJson(route('flexible-monrad.score', [$c['draw'], $c['target']->id]),
                ['revision' => $c['draw']->flexibleMonrad()->value('revision'), 'sets' => null, 'clear_walkover' => true]);
            if ($case === 'own') {
                $response->assertOk();
                $this->assertSame(0, (int) $c['target']->fresh()->match_status);
                $this->assertArrayNotHasKey('challenge_declines', $c['draw']->flexibleMonrad()->first()->graph);
                $this->assertSame($c['venue']->id, (int) $c['target']->orderOfPlay()->first()->venue_id);
                $this->assertSame(0, $c['target']->fixtureResults()->count());
                $this->assertSame($before['event_competition_absences'], $this->snapshot()['event_competition_absences']);
            } else {
                $response->assertForbidden();
                $this->assertSame($before, $this->snapshot(), $case);
                if ($case === 'other') {
                    try {
                        app(\App\Services\Draw\WalkoverResultCorrection::class)->clear($c['draw']->fresh(), $c['target']->id,
                            $c['draw']->flexibleMonrad()->value('revision'));
                        $this->fail('The locked correction service must independently enforce the assigned venue.');
                    } catch (\Symfony\Component\HttpKernel\Exception\HttpException $error) {
                        $this->assertSame(403, $error->getStatusCode());
                    }
                    $this->assertSame($before, $this->snapshot());
                }
            }
        }
    }

    private function context(string $name, bool $ready = false): array
    {
        $event = Event::factory()->create(['eventType' => 5, 'start_date' => '2026-12-05', 'end_date' => '2026-12-06']);
        $category = CategoryEvent::factory()->create(['event_id' => $event->id]);
        $draw = Draw::factory()->create(['event_id' => $event->id, 'category_event_id' => $category->id, 'drawName' => $name, 'published' => true, 'locked' => false]);
        $draw->settings()->create(['workflow' => 'feed_in_monrad', 'num_sets' => 1, 'playoff_config' => []]);
        $venue = Venue::forceCreate(['name' => $name.' venue']);
        $event->venues()->attach($venue->id, ['num_courts' => 6]);
        $draw->venues()->attach($venue->id, ['num_courts' => 6]);
        \Spatie\Permission\Models\Role::findOrCreate('admin', 'web');
        $actor = User::factory()->create()->assignRole('admin');
        DB::table('event_admins')->insert(['event_id' => $event->id, 'user_id' => $actor->id]);
        $this->actingAs($actor);
        $players = Registration::factory()->count(4)->create();
        foreach ($players as $index => $registration) {
            $registration->players()->attach(Player::factory()->create(['name' => $name.' '.['Alpha', 'Beta', 'Gamma', 'Delta'][$index], 'surname' => 'Player'])->id);
            $registration->categoryEvents()->attach($category->id, ['status' => 'registered', 'payment_status_id' => 1]);
        }
        $nodes = []; $map = []; $sources = [];
        foreach (['a', 'b'] as $index => $key) {
            $pair = [$players[$index * 2]->id, $players[$index * 2 + 1]->id];
            $played = $index === 0 || $ready;
            $fixture = Fixture::factory()->create(['draw_id' => $draw->id, 'stage' => 'FM', 'match_nr' => $index + 1,
                'registration1_id' => $pair[0], 'registration2_id' => $pair[1], 'winner_registration' => $played ? $pair[0] : null, 'match_status' => $played ? 1 : 0]);
            if ($played) FixtureResult::factory()->create(['fixture_id' => $fixture->id, 'registration1_score' => 6, 'registration2_score' => 2, 'winner_registration' => $pair[0], 'loser_registration' => $pair[1]]);
            $nodes[$key] = ['sources' => array_map(fn ($id) => ['type' => 'player', 'id' => $id], $pair), 'section' => 'Main draw', 'round' => 1, 'label' => 'Base', 'path' => null];
            $map[$key] = $fixture->id; $sources[] = $fixture;
        }
        $positions = [1 => ['type' => 'loser', 'match' => 'a'], 2 => ['type' => 'winner', 'match' => 'a'], 3 => ['type' => 'winner', 'match' => 'b'], 4 => ['type' => 'loser', 'match' => 'b']];
        $target = Fixture::factory()->create(['draw_id' => $draw->id, 'stage' => 'FM', 'match_nr' => 100, 'position' => 2]);
        $nodes['challenge_2'] = ['sources' => [['type' => 'winner', 'match' => 'a', 'base_position' => 2], ['type' => 'winner', 'match' => 'b', 'base_position' => 3]],
            'challenge_positions' => [2, 3], 'prerequisites' => ['a', 'b'], 'section' => 'Challenge play-offs', 'round' => 1, 'label' => 'Challenge 2–3', 'path' => null];
        $map['challenge_2'] = $target->id;
        FlexibleMonradDraw::create(['draw_id' => $draw->id, 'revision' => 1, 'draft' => ['mode' => 'feed_in_monrad', 'size' => 4, 'slots' => []],
            'graph' => ['nodes' => $nodes, 'positions' => $positions, 'base_positions' => $positions, 'players' => $players->pluck('id')->all(), 'challenge_playoffs' => true, 'challenge_pairs' => [2]], 'fixture_map' => $map]);
        OrderOfPlay::create(['fixture_id' => $target->id, 'draw_id' => $draw->id, 'venue_id' => $venue->id, 'time' => '2026-12-06 10:30:00', 'court' => '1', 'duration_minutes' => 60, 'gap_minutes' => 0]);
        DB::table('schedules')->insert(['draw_id' => $draw->id, 'fixture_id' => $target->id, 'venue_id' => $venue->id, 'time' => '2026-12-06 10:30:00']);
        DB::table('published_schedule_assignments')->insert(['event_id' => $event->id, 'draw_id' => $draw->id, 'fixture_kind' => 'individual', 'fixture_id' => $target->id, 'scheduled_at' => '2026-12-06 10:30:00', 'venue_id' => $venue->id, 'court' => '1', 'duration' => 60, 'published_at' => now()]);
        $draw = $draw->fresh();
        return compact('event', 'draw', 'target', 'sources', 'players', 'venue', 'actor');
    }

    private function payload(array $c, bool $declined = true): array
    {
        return ['revision' => $c['draw']->flexibleMonrad()->value('revision'), 'registration_id' => $c['players'][0]->id, 'declined' => $declined];
    }

    private function endpoint(array $c): string { return route('frontend.scoring.fixtures.challenge-decline', [$c['event'], $c['target']]); }
    private function workspace(array $c, string $queue = 'uncompleted'): string { return route('frontend.scoring.workspace', ['event' => $c['event'], 'draw' => $c['draw']->id, 'queue' => $queue, 'schedule_source' => 'working', 'all_venues' => 1]); }
    private function export(string $name, string $html): void
    {
        if (getenv('CHALLENGE_DECLINE_SNAPSHOT') !== '1') return;
        @mkdir(storage_path('app/testing'), 0777, true);
        file_put_contents(storage_path('app/testing/challenge-decline-'.$name.'.html'), $html);
    }
    private function snapshot(): array
    {
        return collect(['fixtures', 'fixture_results', 'order_of_plays', 'schedules', 'published_schedule_assignments', 'category_event_registrations', 'draw_registrations', 'event_competition_absences', 'flexible_monrad_draws', 'draw_audit_logs'])
            ->mapWithKeys(fn ($table) => [$table => DB::table($table)->orderBy('id')->get()->toJson()])->all();
    }
}
