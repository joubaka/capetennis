<?php

namespace Tests\Feature\Draw;

use App\Domain\Draws\Enums\FixtureState;
use App\Models\Draw;
use App\Models\DrawAuditLog;
use App\Models\Event;
use App\Models\EventConvenor;
use App\Models\EventType;
use App\Models\Fixture;
use App\Models\FixtureResult;
use App\Models\FlexibleMonradDraw;
use App\Models\OrderOfPlay;
use App\Models\Registration;
use App\Models\TeamFixture;
use App\Models\User;
use App\Models\Venue;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class VenueScoringWorkspaceTest extends TestCase
{
    use RefreshDatabase;

    public function createApplication()
    {
        $app = parent::createApplication();
        $connection = $app['config']->get('database.default');
        $database = $app['config']->get('database.connections.'.$connection.'.database');
        if ($app->environment() !== 'testing' || ! (($connection === 'sqlite' && $database === ':memory:')
            || ($connection === 'mysql' && $database === 'ct_testing'))) {
            throw new \RuntimeException('Venue scoring tests require an isolated testing database.');
        }
        return $app;
    }

    public function test_walkover_is_completed_and_cannot_be_marked_on_court(): void
    {
        [$event, $draw, $venue, $fixture] = $this->scheduledFixture('Walkover Venue');
        $fixture->update(['winner_registration' => $fixture->registration1_id, 'match_status' => 3]);
        $this->actingAs($this->scorerFor($event));
        $response = $this->get(route('frontend.scoring.workspace', [
            'event' => $event, 'venue' => $venue->id, 'schedule_source' => 'working',
        ]))->assertOk()->assertSee('W/O')->assertSee('data-score-state="completed"', false);
        $this->assertSame(1, $response->viewData('completed'));
        $this->assertCount(0, $response->viewData('nextMatches'));
        $this->postJson(route('frontend.scoring.fixtures.playing', [$event, $fixture]), ['playing' => true])->assertUnprocessable();
        $this->assertTrue($fixture->fresh()->isWalkover());
        $this->assertDatabaseCount('fixture_results', 0);
    }

    public function test_carried_result_is_completed_without_duplicate_scores_and_invalid_references_require_review(): void
    {
        [$event, $draw, , $source] = $this->scheduledFixture('Earlier playoff');
        $source->orderOfPlay()->delete();
        $source->update(['stage' => 'MAIN', 'match_nr' => 2002, 'winner_registration' => $source->registration1_id, 'match_status' => 1]);
        $source->fixtureResults()->create(['set_nr' => 1, 'registration1_score' => 6, 'registration2_score' => 4]);
        $target = Fixture::factory()->create(['draw_id' => $draw->id, 'stage' => 'CHALLENGE', 'match_nr' => 5002,
            'registration1_id' => $source->registration2_id, 'registration2_id' => $source->registration1_id,
            'winner_registration' => null, 'match_status' => 0]);
        $pending = Fixture::factory()->create(['draw_id' => $draw->id, 'stage' => 'CHALLENGE', 'match_nr' => 5004,
            'registration1_id' => Registration::factory()->create()->id, 'registration2_id' => Registration::factory()->create()->id,
            'winner_registration' => null, 'match_status' => 0]);
        $config = \App\Services\Draw\InterproRoundRobinFormat::configuration();
        $config['challenge_playoffs'] = true;
        $config['challenge_pairs'] = [2, 4];
        $config['challenge_first_result_stands'] = true;
        $config[0]['trials_confirmed'] = true;
        $draw->settings()->updateOrCreate([], ['workflow' => 'round_robin_playoffs',
            'preset_key' => \App\Services\Draw\InterproRoundRobinFormat::PRESET, 'playoff_config' => $config,
            'num_sets' => 1, 'score_format' => 'one_full_set']);
        // Generate the reference and fingerprint through the canonical read-only projection.
        $projected = \App\Services\Draw\InterproRoundRobinFormat::projectChallenges($draw->fresh(), $draw->drawFixtures()->with('fixtureResults')->get());
        $config = $projected->firstWhere('id', $target->id)->draw->settings->playoff_config;
        $draw->settings()->update(['playoff_config' => $config]);
        $this->assertSame($source->id, \App\Services\Draw\InterproRoundRobinFormat::source($target->fresh())?->id);
        $this->actingAs($this->scorerFor($event));
        $snapshot = fn () => collect(['fixtures', 'fixture_results', 'order_of_plays', 'published_schedule_assignments'])
            ->mapWithKeys(fn ($table) => [$table => DB::table($table)->orderBy('id')->get()->toJson()])->all();
        $before = $snapshot();
        $url = route('frontend.scoring.workspace', ['event' => $event, 'queue' => 'unscheduled', 'all_venues' => 1]);
        $page = $this->get($url)->assertOk()->assertSee('4-6 · First result stands (match 2002)');
        if (getenv('CARRIED_SCORING_SNAPSHOT') === '1') {
            file_put_contents(storage_path('framework/testing/carried-scoring-review.html'), $page->getContent());
        }
        $this->assertTrue($page->viewData('matches')->firstWhere('id', $target->id)->scoring_resolved);
        $this->assertSame(1, $page->viewData('ready'));
        $this->assertSame(2, $page->viewData('completed'));
        $html = $page->getContent();
        preg_match('/<article[^>]*data-score-fixture="'.$target->id.'"[^>]*>.*?<\/article>/s', $html, $card);
        $this->assertNotEmpty($card);
        $this->assertStringNotContainsString('js-open-score', $card[0]);
        $this->assertStringNotContainsString('js-toggle-match', $card[0]);
        $this->get(route('frontend.scoring.workspace', ['event' => $event, 'queue' => 'completed', 'all_venues' => 1]))
            ->assertOk()->assertSee('First result stands (match 2002)');
        $this->assertSame($before, $snapshot());
        $this->assertSame(0, $target->fixtureResults()->count());

        foreach ([['source' => $source->id], ['source' => $source->id, 'fingerprint' => str_repeat('0', 64)]] as $badReference) {
            $config[0]['trials_carries'][$target->id] = $badReference;
            $draw->settings()->update(['playoff_config' => $config]);
            $page = $this->get($url)->assertOk()->assertSee('Original result unavailable or changed · review required');
            $actual = $page->viewData('matches')->firstWhere('id', $target->id);
            $this->assertTrue($actual->scoring_blocked);
            $this->assertFalse($actual->scoring_resolved);
            $this->assertSame(1, $page->viewData('ready'));
        }
    }

    public function test_unscheduled_queue_ignores_date_lists_individual_and_team_matches_and_keeps_completed_results_accessible(): void
    {
        [$event, $draw, $venue, $fixture] = $this->scheduledFixture('Unscheduled results');
        $fixture->orderOfPlay()->delete();
        $draw->settings()->updateOrCreate([], ['num_sets' => 1]);
        [, $foreignDraw, , $foreign] = $this->scheduledFixture('Foreign results');
        $foreign->orderOfPlay()->delete();
        $team = TeamFixture::create(['draw_id' => $draw->id, 'round_nr' => 1, 'match_nr' => 90]);
        $actor = $this->scorerFor($event);
        $url = route('frontend.scoring.workspace', ['event' => $event, 'queue' => 'unscheduled', 'date' => '2026-12-02', 'all_venues' => 1]);
        $page = $this->actingAs($actor)->get($url)->assertOk()->assertSee('Unscheduled matches')->assertSee('Enter score');
        if (getenv('UNSCHEDULED_SCORING_SNAPSHOT') === '1') {
            file_put_contents(storage_path('framework/testing/unscheduled-scoring-review.html'), $page->getContent());
        }
        $page->assertSee(route('frontend.scoring.workspace', ['event' => $event, 'schedule_source' => 'working', 'draw' => $draw->id, 'queue' => 'unscheduled', 'all_venues' => 1]));
        $this->assertEqualsCanonicalizing([$fixture->id], $page->viewData('matches')->filter(fn ($match) => $match instanceof Fixture)->pluck('id')->all());
        $this->assertSame([$team->id], $page->viewData('matches')->filter(fn ($match) => $match instanceof TeamFixture)->pluck('id')->all());
        $this->assertNull($page->viewData('scheduleDate'));
        $this->assertCount(0, $page->viewData('nextMatches'));
        $this->postJson(route('api.draws.fixtures.score.store', ['draw' => $draw, 'fixture' => $fixture]), [
            'score_revision' => app(\App\Services\Draw\IndividualScoreRevision::class)->forFixture($fixture->fresh()),
            'sets' => ['6-3'],
        ])->assertOk();
        $completed = $this->get(route('frontend.scoring.workspace', ['event' => $event, 'queue' => 'completed', 'all_venues' => 1]))->assertOk()->assertSee('Correct score');
        $this->assertSame(1, $completed->viewData('completed'));
        $this->assertFalse($fixture->fresh()->orderOfPlay()->exists());
        $this->assertSame(0, \App\Models\OrderOfPlay::where('fixture_id', $fixture->id)->count());
        $this->get(route('frontend.scoring.workspace', ['event' => $event, 'queue' => 'unscheduled', 'draw' => $foreignDraw]))->assertNotFound();
        $this->get(route('frontend.scoring.workspace', ['event' => $event, 'queue' => 'unscheduled', 'schedule_source' => 'published']))->assertForbidden();
        $html = view('frontend.event.partials._venue-scoring', ['event' => $event])->render();
        $this->assertStringContainsString('data-event-unscheduled-scoring', $html);
    }

    public function test_venue_restricted_scorer_cannot_open_global_unscheduled_queue(): void
    {
        [$event, $draw, $venue, $fixture] = $this->scheduledFixture('Restricted results');
        $fixture->orderOfPlay()->delete();
        $actor = $this->scorerFor($event);
        EventConvenor::where('event_id', $event->id)->where('user_id', $actor->id)->update(['venue_id' => $venue->id]);
        $this->actingAs($actor)->get(route('frontend.scoring.workspace', ['event' => $event,
            'queue' => 'unscheduled', 'all_venues' => 1, 'draw' => $draw, 'date' => '2026-12-02',
        ]))->assertForbidden();
        $html = view('frontend.event.partials._venue-scoring', ['event' => $event])->render();
        $this->assertStringNotContainsString('data-event-unscheduled-scoring', $html);
    }

    public function test_unscheduled_timed_match_with_incomplete_settings_does_not_break_the_queue(): void
    {
        [$event, $draw, , $fixture] = $this->scheduledFixture('Incomplete timed settings');
        $fixture->orderOfPlay()->delete();
        $draw->settings()->updateOrCreate([], ['score_format' => 'timed', 'num_sets' => 1,
            'match_duration_minutes' => null, 'changeover_minutes' => null]);
        $this->actingAs($this->scorerFor($event))->get(route('frontend.scoring.workspace', [
            'event' => $event, 'queue' => 'unscheduled', 'all_venues' => 1,
        ]))->assertOk()->assertSee('Review timed settings before entering this unscheduled match.')
            ->assertDontSee('class="btn btn-sm btn-primary score-action js-open-score"', false);
    }

    public function test_scoreless_retirement_and_voided_matches_are_resolved_in_every_venue_count_and_queue(): void
    {
        $this->travelTo(\Carbon\Carbon::parse('2026-09-10 09:00:00', config('app.timezone')));
        [$event, $draw, $venue, $retired] = $this->scheduledFixture('Withdrawal progress');
        $retired->update(['match_status' => FixtureState::STATUS_RETIRED, 'winner_registration' => $retired->registration2_id]);
        $void = Fixture::factory()->create(['draw_id' => $draw->id, 'stage' => 'RR', 'match_status' => 0,
            'registration1_id' => $retired->registration1_id, 'registration2_id' => $retired->registration2_id,
            'round_robin_voided_registration_id' => $retired->registration1_id]);
        OrderOfPlay::create(['fixture_id' => $void->id, 'draw_id' => $draw->id, 'venue_id' => $venue->id,
            'court' => '2', 'time' => '2026-09-10 10:00:00']);
        $response = $this->actingAs($this->scorerFor($event))->get(route('frontend.scoring.workspace', [
            'event' => $event, 'venue' => $venue->id, 'date' => '2026-09-10', 'schedule_source' => 'working',
        ]))->assertOk()->assertSee('RET')->assertSee('Void');
        $this->assertSame(2, $response->viewData('completed'));
        $this->assertCount(0, $response->viewData('nextMatches'));
        $this->assertSame(2, Fixture::where('draw_id', $draw->id)->resolvedForScoring()->count());
        $counts = app(\App\Services\Scoring\VenueScoringProgress::class)->venues($event, $venue->id)->sole();
        $this->assertSame(2, $counts->today_scored_count);
        $this->assertSame(2, $counts->today_fixture_count);
        foreach ([$retired, $void] as $fixture) {
            $this->postJson(route('frontend.scoring.fixtures.playing', [$event, $fixture]), ['playing' => true])->assertUnprocessable();
        }
        $this->assertDatabaseCount('fixture_results', 0);
        // Operational completion must not turn void history into recorded score evidence.
        $this->assertSame(0, Fixture::where('draw_id', $draw->id)->withRecordedResult()->count());
        $this->travelBack();
    }

    public function test_unresolved_monrad_queue_shows_qualification_paths_without_enabling_scoring(): void
    {
        [$event, $draw, $venue, $opening] = $this->scheduledFixture('Feeder Venue');
        $opening->update(['stage' => 'FM', 'match_nr' => 1]);
        $otherOpening = Fixture::factory()->create(['draw_id' => $draw->id, 'stage' => 'FM', 'match_nr' => 2]);
        $feedIn = Fixture::factory()->create(['draw_id' => $draw->id, 'stage' => 'FM', 'match_nr' => 17,
            'registration1_id' => null, 'registration2_id' => null]);
        OrderOfPlay::create(['fixture_id' => $feedIn->id, 'draw_id' => $draw->id, 'venue_id' => $venue->id,
            'court' => '1', 'time' => '2026-09-10 16:30:00']);
        FlexibleMonradDraw::create(['draw_id' => $draw->id, 'revision' => 1, 'draft' => ['size' => 4, 'slots' => []],
            'graph' => ['nodes' => ['feed' => ['sources' => [
                ['type' => 'loser', 'match' => 'a'], ['type' => 'loser', 'match' => 'b'],
            ]]]], 'fixture_map' => ['a' => $opening->id, 'b' => $otherOpening->id, 'feed' => $feedIn->id]]);
        $url = route('frontend.scoring.workspace', ['event' => $event, 'venue' => $venue->id, 'schedule_source' => 'working']);
        $response = $this->actingAs($this->scorerFor($event))->get($url)->assertOk()
            ->assertSee('Loser of Match 1')->assertSee('Loser of Match 2')->assertSee('Waiting for players');
        $this->assertSame(['Loser of Match 1', 'Loser of Match 2'],
            $response->viewData('matches')->firstWhere('id', $feedIn->id)->scoring_participant_labels);
        $this->assertSame(1, $response->viewData('ready'));
        $this->assertSame([$opening->id], $response->viewData('nextMatches')->pluck('id')->all());
        $this->assertDatabaseHas('fixtures', ['id' => $feedIn->id, 'registration1_id' => null, 'registration2_id' => null]);
        $this->assertDatabaseCount('fixture_results', 0);
    }

    protected function setUp(): void
    {
        parent::setUp();
        Role::firstOrCreate(['name' => 'super-user', 'guard_name' => 'web']);
        Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);
        Role::firstOrCreate(['name' => 'convenor', 'guard_name' => 'web']);
        Role::firstOrCreate(['name' => 'score-keeper', 'guard_name' => 'web']);
    }

    public function test_event_score_keeper_sees_only_the_selected_venues_fixture_queue(): void
    {
        [$event, $draw, $venue, $fixture] = $this->scheduledFixture('Main Venue');
        [, , $otherVenue, $otherFixture] = $this->scheduledFixture('Other Venue', $event, $draw);
        $user = $this->scorerFor($event);

        $response = $this->actingAs($user)->get(route('frontend.scoring.workspace', [
            'event' => $event,
            'venue' => $venue->id,
        ]));

        $response->assertOk()
            ->assertSee('Venue scoring')
            ->assertSee('Main Venue')
            ->assertSee('id="venue-filter"', false)
            ->assertSee('id="draw-filter"', false)
            ->assertSee('class="match-card-main"', false)
            ->assertSee('Mark as on court')
            ->assertSee('Next on court')
            ->assertSee('Next two matches')
            ->assertSee('aria-label="Filter match queue"', false)
            ->assertSee('aria-pressed="true"', false)
            ->assertSee('score-filter-empty', false)
            ->assertSee('Match '.$fixture->match_nr)
            ->assertDontSee('Match '.$otherFixture->match_nr);
        $this->assertNotSame($venue->id, $otherVenue->id);
    }

    public function test_specific_draw_can_be_scored_without_scheduling_its_matches(): void
    {
        [$event, $draw, , $fixture] = $this->scheduledFixture('Unscheduled Venue');
        $fixture->orderOfPlay()->delete();
        $fixture->update(['scheduled' => 0]);

        $response = $this->actingAs($this->scorerFor($event))->get(route('frontend.scoring.workspace', [
            'event' => $event,
            'draw' => $draw,
            'all_venues' => 1,
        ]));

        $response->assertOk()
            ->assertSee('Draw scoring')
            ->assertSee('No schedule required')
            ->assertSee('All venues / unscheduled')
            ->assertSee('Match '.$fixture->match_nr)
            ->assertSee('Enter score');
    }

    public function test_venue_queue_uses_canonical_time_then_natural_court_order(): void
    {
        [$event, $draw, $venue, $courtTen] = $this->scheduledFixture('Canonical Venue');
        $courtTen->update(['match_nr' => 10, 'play_order' => 1]);
        $courtTen->orderOfPlay()->update(['court' => 'Court 10']);

        $courtTwo = Fixture::factory()->create([
            'draw_id' => $draw->id,
            'stage' => 'RR',
            'round' => 1,
            'match_nr' => 2,
            'play_order' => 2,
            'registration1_id' => Registration::factory()->create()->id,
            'registration2_id' => Registration::factory()->create()->id,
        ]);
        OrderOfPlay::create([
            'fixture_id' => $courtTwo->id,
            'draw_id' => $draw->id,
            'venue_id' => $venue->id,
            'court' => 'Court 2',
            'time' => '2026-09-10 08:00:00',
        ]);

        $response = $this->actingAs($this->scorerFor($event))->get(route('frontend.scoring.workspace', [
            'event' => $event,
            'venue' => $venue->id,
        ]));

        $response->assertOk();
        $this->assertSame([$courtTwo->id, $courtTen->id], $response->viewData('matches')->pluck('id')->all());
    }

    public function test_next_on_court_panel_contains_only_the_next_two_eligible_matches(): void
    {
        [$event, $draw, $venue, $first] = $this->scheduledFixture('Queue Venue');
        $first->update(['match_nr' => 11]);
        $first->orderOfPlay()->update(['time' => '2026-09-10 08:00:00']);

        $makeFixture = function (int $number, string $time, int $status = FixtureState::STATUS_PENDING) use ($draw, $venue): Fixture {
            $fixture = Fixture::factory()->create([
                'draw_id' => $draw->id,
                'stage' => 'RR',
                'round' => 1,
                'match_nr' => $number,
                'match_status' => $status,
                'registration1_id' => Registration::factory()->create()->id,
                'registration2_id' => Registration::factory()->create()->id,
            ]);
            OrderOfPlay::create([
                'fixture_id' => $fixture->id,
                'draw_id' => $draw->id,
                'venue_id' => $venue->id,
                'court' => (string) $number,
                'time' => $time,
            ]);

            return $fixture;
        };

        $playing = $makeFixture(9, '2026-09-10 07:00:00', FixtureState::STATUS_PARTIAL);
        $completed = $makeFixture(10, '2026-09-10 07:30:00');
        FixtureResult::factory()->create(['fixture_id' => $completed->id, 'set_nr' => 1]);
        $second = $makeFixture(12, '2026-09-10 09:00:00');
        $third = $makeFixture(13, '2026-09-10 10:00:00');
        $user = $this->scorerFor($event);

        $response = $this->actingAs($user)->get(route('frontend.scoring.workspace', [
            'event' => $event,
            'venue' => $venue->id,
        ]));

        $response->assertOk();
        $this->assertSame([$first->id, $second->id], $response->viewData('nextMatches')->pluck('id')->all());
        $response->assertSee('data-next-fixture="'.$first->id.'"', false)
            ->assertSee('data-next-fixture="'.$second->id.'"', false)
            ->assertDontSee('data-next-fixture="'.$playing->id.'"', false)
            ->assertDontSee('data-next-fixture="'.$completed->id.'"', false)
            ->assertDontSee('data-next-fixture="'.$third->id.'"', false);
    }

    public function test_venue_limited_score_keeper_cannot_view_or_score_another_venue(): void
    {
        [$event, $draw, $venue, $fixture] = $this->scheduledFixture('Assigned Venue');
        [, , $otherVenue, $otherFixture] = $this->scheduledFixture('Blocked Venue', $event, $draw);
        $user = $this->scorerFor($event);
        EventConvenor::where('event_id', $event->id)
            ->where('user_id', $user->id)
            ->update(['venue_id' => $venue->id]);

        $response = $this->actingAs($user)->get(route('frontend.scoring.workspace', [
            'event' => $event,
            'all_venues' => 1,
        ]));

        $response->assertOk()->assertSee('Assigned Venue');
        $this->assertTrue($response->viewData('venueRestricted'));
        $this->assertSame($venue->id, $response->viewData('selectedVenue')->id);
        $this->assertSame([$fixture->id], $response->viewData('matches')->pluck('id')->all());

        $this->actingAs($user)
            ->get(route('frontend.scoring.workspace', ['event' => $event, 'venue' => $otherVenue->id]))
            ->assertForbidden();

        $this->actingAs($user)
            ->postJson(route('backend.roundrobin.score.store', $otherFixture), ['score_revision' => app(\App\Services\Draw\IndividualScoreRevision::class)->forFixture($otherFixture->fresh()), 'sets' => ['6-2', '6-3']])
            ->assertForbidden();
        $this->actingAs($user)
            ->postJson(route('frontend.scoring.fixtures.playing', [$event, $otherFixture]), ['playing' => true])
            ->assertForbidden();
        $this->assertDatabaseMissing('fixture_results', ['fixture_id' => $otherFixture->id]);
        $this->assertSame(FixtureState::STATUS_PENDING, (int) $otherFixture->fresh()->match_status);
    }

    public function test_queue_defaults_to_time_then_age_group_then_natural_court_number_and_scores_do_not_change_that_order(): void
    {
        [$event, $under14, , $under14Court2] = $this->scheduledFixture('Under 14 Venue');
        $under14->update(['drawName' => 'Under 14']);
        $under14Court2->orderOfPlay()->update(['court' => '2']);
        $under14Court2->update(['match_nr' => 142]);

        $under12 = Draw::factory()->create([
            'event_id' => $event->id,
            'drawName' => 'Under 12',
            'published' => true,
            'locked' => false,
        ]);
        [, , , $under12Court10] = $this->scheduledFixture('Under 12 Court 10 Venue', $event, $under12);
        $under12Court10->orderOfPlay()->update(['court' => '10']);
        $under12Court10->update(['match_nr' => 1210]);
        [, , , $under12Court1] = $this->scheduledFixture('Under 12 Court 1 Venue', $event, $under12);
        $under12Court1->orderOfPlay()->update(['court' => '1']);
        $under12Court1->update(['match_nr' => 121]);

        $under18 = Draw::factory()->create([
            'event_id' => $event->id,
            'drawName' => 'Under 18',
            'published' => true,
            'locked' => false,
        ]);
        [, , , $earlierUnder18] = $this->scheduledFixture('Earlier Venue', $event, $under18);
        $earlierUnder18->orderOfPlay()->update(['court' => '9', 'time' => '2026-09-10 07:30:00']);
        $earlierUnder18->update(['match_nr' => 189]);

        $user = $this->scorerFor($event);
        $expected = [$earlierUnder18->id, $under12Court1->id, $under12Court10->id, $under14Court2->id];

        $before = $this->actingAs($user)->get(route('frontend.scoring.workspace', ['event' => $event, 'all_venues' => 1]));
        $before->assertOk();
        $this->assertSame($expected, $before->viewData('matches')->pluck('id')->all());

        FixtureResult::create([
            'fixture_id' => $under12Court10->id,
            'registration1_score' => 6,
            'registration2_score' => 3,
            'set_nr' => 1,
        ]);

        $after = $this->actingAs($user)->get(route('frontend.scoring.workspace', ['event' => $event, 'all_venues' => 1]));
        $after->assertOk()->assertSee('data-score-state="completed"', false);
        $this->assertSame($expected, $after->viewData('matches')->pluck('id')->all());
    }

    public function test_workspace_uses_ajax_for_filters_operator_and_score_lifecycle_actions(): void
    {
        $template = file_get_contents(resource_path('views/frontend/scoring/workspace.blade.php'));

        $this->assertStringContainsString('refreshWorkspace(select.value', $template);
        $this->assertStringContainsString('new FormData(operatorForm)', $template);
        $this->assertStringContainsString("request(toggleButton.dataset.playingUrl, 'POST', {playing: playing, participant_revision: toggleButton.dataset.participantRevision || undefined})", $template);
        $this->assertStringContainsString('Mark off court', $template);
        $this->assertStringContainsString("showWorkspaceNotice(result.message, playing ? 'success' : 'warning')", $template);
        $this->assertStringContainsString('saveButton.disabled = false;', $template);
        $this->assertStringContainsString('clearButton.disabled = false;', $template);
        $this->assertStringContainsString("@include('frontend.scoring.score-button')", $template);
        $this->assertStringContainsString('data-num-sets=', file_get_contents(resource_path('views/frontend/scoring/score-button.blade.php')));
        $this->assertStringContainsString('CTSetScoreGrid.populate', $template);
        $this->assertStringContainsString('shared.scoring.set-grid', $template);
        $this->assertTrue(method_exists(\App\Http\Controllers\Frontend\VenueScoringController::class, 'startFixture'));
        $this->assertTrue(method_exists(\App\Http\Controllers\Frontend\VenueScoringController::class, 'startTeamFixture'));
        $this->assertStringContainsString('await refreshWorkspace(window.location.href)', $template);
        $this->assertStringContainsString("history.pushState({}, '', options.historyUrl || url)", $template);
        $this->assertStringContainsString("window.addEventListener('popstate'", $template);
        $this->assertStringNotContainsString('window.location.reload()', $template);
        $this->assertStringNotContainsString('window.location.assign(', $template);
    }

    public function test_venue_scoring_control_offers_assigned_convenor_a_link_for_each_scheduled_venue(): void
    {
        [$event, , $venue] = $this->scheduledFixture('Main Venue');
        $venue->fixture_count = 2;
        $user = $this->scorerFor($event);

        $this->actingAs($user);
        $html = view('frontend.event.partials._venue-scoring', [
            'event' => $event,
            'scoringVenues' => collect([$venue]),
        ])->render();

        $this->assertStringContainsString('Score fixtures by venue', $html);
        $this->assertStringContainsString(
            e(route('frontend.scoring.workspace', ['event' => $event, 'schedule_source' => 'working', 'venue' => $venue->id])),
            $html
        );
        $this->assertStringContainsString('2 scheduled total', $html);
    }

    public function test_individual_event_page_offers_tomorrows_scheduled_venues_with_event_and_scorer_scope(): void
    {
        $this->travelTo(\Carbon\Carbon::parse('2026-11-27 10:00:00', config('app.timezone')));
        $event = Event::factory()->create([
            'eventType' => 6, 'start_date' => '2026-11-28', 'end_date' => '2026-11-28',
        ]);
        [, $draw, $firstVenue, $firstFixture] = $this->scheduledFixture('Tomorrow Alpha', $event);
        [, , $secondVenue, $secondFixture] = $this->scheduledFixture('Tomorrow Beta', $event, $draw);
        [, , $foreignVenue, $foreignFixture] = $this->scheduledFixture('Foreign tomorrow venue');
        OrderOfPlay::whereIn('fixture_id', [$firstFixture->id, $secondFixture->id, $foreignFixture->id])
            ->update(['time' => '2026-11-28 08:00:00']);
        $user = $this->scorerFor($event);
        $response = $this->actingAs($user)->get('/events/'.$event->id)->assertOk();

        $this->assertSame([$firstVenue->id, $secondVenue->id], $response->viewData('scoringVenues')->pluck('id')->all());
        foreach ([$firstVenue, $secondVenue] as $venue) {
            $response->assertSee(e(route('frontend.scoring.workspace', [
                'event' => $event, 'schedule_source' => 'working', 'venue' => $venue->id,
            ])), false);
        }
        $response->assertDontSee($foreignVenue->name);
        $this->assertTrue(app(\App\Services\Scoring\VenueScoringProgress::class)->venues($event)->isEmpty());
        $this->assertSame([0, 0], $response->viewData('scoringVenues')->pluck('today_fixture_count')->all());

        EventConvenor::where('event_id', $event->id)->where('user_id', $user->id)
            ->update(['venue_id' => $firstVenue->id]);
        $restricted = $this->get('/events/'.$event->id)->assertOk();
        $this->assertSame([$firstVenue->id], $restricted->viewData('scoringVenues')->pluck('id')->all());
        $restricted->assertDontSee(e(route('frontend.scoring.workspace', [
            'event' => $event, 'schedule_source' => 'working', 'venue' => $secondVenue->id,
        ])), false);

        $this->actingAs(User::factory()->create())->get('/events/'.$event->id)
            ->assertOk()->assertDontSee('Score fixtures by venue');
        $this->assertDatabaseCount('order_of_plays', 3);
        $this->assertDatabaseCount('fixture_results', 0);
    }

    public function test_venue_scoring_control_is_hidden_from_an_unassigned_user(): void
    {
        [$event, , $venue] = $this->scheduledFixture('Main Venue');
        $venue->fixture_count = 1;
        $user = User::factory()->create();

        $this->actingAs($user);
        $html = view('frontend.event.partials._venue-scoring', [
            'event' => $event,
            'scoringVenues' => collect([$venue]),
        ])->render();

        $this->assertStringNotContainsString('Score fixtures by venue', $html);
    }

    public function test_unassigned_score_keeper_cannot_open_another_events_workspace(): void
    {
        [$event] = $this->scheduledFixture('Main Venue');
        $otherEvent = Event::factory()->create();
        $user = $this->scorerFor($otherEvent);

        $this->actingAs($user)
            ->get(route('frontend.scoring.workspace', $event))
            ->assertForbidden();
    }

    public function test_operator_is_remembered_and_added_to_the_score_audit(): void
    {
        [$event, $draw, , $fixture] = $this->scheduledFixture('Main Venue');
        $user = $this->scorerFor($event);

        $this->actingAs($user)
            ->post(route('frontend.scoring.operator', $event), ['operator' => 'Court phone A'])
            ->assertSessionHas('venue_scoring.operator', 'Court phone A');

        $this->actingAs($user)
            ->withSession(['venue_scoring.operator' => 'Court phone A'])
            ->post(route('backend.roundrobin.score.store', $fixture), ['score_revision' => app(\App\Services\Draw\IndividualScoreRevision::class)->forFixture($fixture->fresh()), 'sets' => ['6-2', '6-3']])
            ->assertOk();

        $audit = DrawAuditLog::where('draw_id', $draw->id)->where('fixture_id', $fixture->id)->latest()->firstOrFail();
        $this->assertSame('Court phone A', $audit->payload['operator']);
    }

    public function test_individual_match_can_be_marked_playing_and_score_completion_turns_it_green(): void
    {
        [$event, $draw, $venue, $fixture] = $this->scheduledFixture('Main Venue');
        $user = $this->scorerFor($event);

        $this->actingAs($user)
            ->withSession(['venue_scoring.operator' => 'Court phone A'])
            ->postJson(route('frontend.scoring.fixtures.playing', [$event, $fixture]))
            ->assertOk()
            ->assertJsonPath('status', 'playing');

        $this->assertSame(FixtureState::STATUS_PARTIAL, (int) $fixture->fresh()->match_status);
        $this->assertDatabaseHas('draw_audit_logs', [
            'draw_id' => $draw->id,
            'fixture_id' => $fixture->id,
            'action' => 'match_started',
        ]);
        $this->actingAs($user)
            ->postJson(route('frontend.scoring.fixtures.playing', [$event, $fixture]), ['playing' => true])
            ->assertOk();
        $this->assertSame(1, DrawAuditLog::where('draw_id', $draw->id)
            ->where('fixture_id', $fixture->id)
            ->where('action', 'match_started')
            ->count());

        $playing = $this->actingAs($user)->get(route('frontend.scoring.workspace', ['event' => $event, 'venue' => $venue->id]));
        $playing->assertOk()
            ->assertSee('data-score-state="playing"', false)
            ->assertSee('is-playing', false)
            ->assertSee('Playing now')
            ->assertSee('Mark off court');

        $this->actingAs($user)
            ->withSession(['venue_scoring.operator' => 'Court phone A'])
            ->postJson(route('frontend.scoring.fixtures.playing', [$event, $fixture]), ['playing' => false])
            ->assertOk()
            ->assertJsonPath('status', 'outstanding')
            ->assertJsonPath('message', 'Players are now marked off court.');
        $this->assertSame(FixtureState::STATUS_PENDING, (int) $fixture->fresh()->match_status);
        $this->assertDatabaseHas('draw_audit_logs', [
            'draw_id' => $draw->id,
            'fixture_id' => $fixture->id,
            'action' => 'match_stopped',
        ]);

        $offCourt = $this->actingAs($user)->get(route('frontend.scoring.workspace', ['event' => $event, 'venue' => $venue->id]));
        $offCourt->assertOk()
            ->assertSee('data-score-state="outstanding"', false)
            ->assertSee('Awaiting court')
            ->assertSee('Mark as on court');

        $this->actingAs($user)
            ->postJson(route('frontend.scoring.fixtures.playing', [$event, $fixture]), ['playing' => true])
            ->assertOk();

        $this->actingAs($user)
            ->postJson(route('api.draws.fixtures.score.store', [$draw, $fixture]), ['score_revision' => app(\App\Services\Draw\IndividualScoreRevision::class)->forFixture($fixture->fresh()), 'sets' => ['6-2', '6-3']])
            ->assertOk();

        $this->assertSame(FixtureState::STATUS_COMPLETED, (int) $fixture->fresh()->match_status);
        $completed = $this->actingAs($user)->get(route('frontend.scoring.workspace', ['event' => $event, 'venue' => $venue->id]));
        $completed->assertOk()
            ->assertSee('data-score-state="completed"', false)
            ->assertSee('is-completed', false)
            ->assertSee('Completed');

        $this->actingAs($user)
            ->postJson(route('frontend.scoring.fixtures.playing', [$event, $fixture]), ['playing' => false])
            ->assertUnprocessable();
        $this->assertSame(FixtureState::STATUS_COMPLETED, (int) $fixture->fresh()->match_status);
    }

    public function test_flexible_monrad_match_can_be_marked_on_court_without_using_a_legacy_draw_mutation(): void
    {
        [$event, $draw, , $fixture] = $this->scheduledFixture('Monrad Venue');
        FlexibleMonradDraw::create([
            'draw_id' => $draw->id,
            'revision' => 1,
            'draft' => ['size' => 4, 'slots' => []],
        ]);
        $user = $this->scorerFor($event);

        $this->actingAs($user)
            ->withSession(['venue_scoring.operator' => 'Monrad court phone'])
            ->postJson(route('frontend.scoring.fixtures.playing', [$event, $fixture]), ['playing' => true])
            ->assertOk()
            ->assertJsonPath('status', 'playing')
            ->assertJsonPath('message', 'Players are now marked on court.');

        $this->assertSame(FixtureState::STATUS_PARTIAL, (int) $fixture->fresh()->match_status);
        $this->assertDatabaseHas('draw_audit_logs', [
            'draw_id' => $draw->id,
            'fixture_id' => $fixture->id,
            'action' => 'match_started',
        ]);
    }

    public function test_score_keeper_cannot_mark_another_events_match_playing(): void
    {
        [$event] = $this->scheduledFixture('Main Venue');
        [$otherEvent, , , $otherFixture] = $this->scheduledFixture('Other Venue');
        $user = $this->scorerFor($event);

        $this->actingAs($user)
            ->postJson(route('frontend.scoring.fixtures.playing', [$otherEvent, $otherFixture]), ['playing' => true])
            ->assertForbidden();

        $this->assertSame(FixtureState::STATUS_PENDING, (int) $otherFixture->fresh()->match_status);
    }

    public function test_event_scoring_ability_is_limited_to_an_assigned_scorer(): void
    {
        [$event] = $this->scheduledFixture('Main Venue');
        $assigned = $this->scorerFor($event);
        $unassigned = User::factory()->create()->assignRole('score-keeper');

        $this->assertTrue(Gate::forUser($assigned)->allows('event.score', $event));
        $this->assertFalse(Gate::forUser($unassigned)->allows('event.score', $event));
        $draw = $event->draws()->firstOrFail();
        $this->assertTrue(Gate::forUser($assigned)->allows('saveScore', $draw));
        $this->assertTrue(Gate::forUser($assigned)->allows('deleteScore', $draw));
        $this->assertFalse(Gate::forUser($assigned)->allows('update', $draw));
        $this->assertFalse(Gate::forUser($assigned)->allows('publish', $draw));
        $this->assertFalse(Gate::forUser($assigned)->allows('lockToggle', $draw));
    }

    public function test_scoped_assignments_authorize_scoring_without_requiring_a_duplicate_global_role(): void
    {
        [$event, $draw] = $this->scheduledFixture('Main Venue');
        $eventAdmin = User::factory()->create();
        DB::table('event_admins')->insert([
            'event_id' => $event->id,
            'user_id' => $eventAdmin->id,
        ]);
        $eventConvenor = User::factory()->create();
        EventConvenor::create([
            'event_id' => $event->id,
            'user_id' => $eventConvenor->id,
        ]);
        $unassignedConvenor = User::factory()->create()->assignRole('convenor');

        foreach ([$eventAdmin, $eventConvenor] as $assigned) {
            $this->assertTrue(Gate::forUser($assigned)->allows('event.score', $event));
            $this->assertTrue(Gate::forUser($assigned)->allows('saveScore', $draw));
            $this->actingAs($assigned)
                ->get(route('frontend.scoring.workspace', ['event' => $event, 'draw' => $draw]))
                ->assertOk();
        }

        $this->assertFalse(Gate::forUser($unassignedConvenor)->allows('event.score', $event));
        $this->assertFalse(Gate::forUser($unassignedConvenor)->allows('saveScore', $draw));
        $this->actingAs($unassignedConvenor)
            ->get(route('frontend.scoring.workspace', $event))
            ->assertForbidden();
    }

    public function test_super_user_can_open_the_scoring_workspace_without_an_event_assignment(): void
    {
        [$event, $draw] = $this->scheduledFixture('Main Venue');
        $superUser = User::factory()->create()->assignRole('super-user');

        $this->assertTrue(Gate::forUser($superUser)->allows('event.score', $event));
        $this->assertTrue(Gate::forUser($superUser)->allows('saveScore', $draw));
        $this->actingAs($superUser)
            ->get(route('frontend.scoring.workspace', ['event' => $event, 'draw' => $draw]))
            ->assertOk();
    }

    public function test_individual_event_score_action_uses_the_scoped_canonical_workspace(): void
    {
        $template = file_get_contents(resource_path('views/frontend/event/eventTypes/individual.blade.php'))
            .file_get_contents(resource_path('views/frontend/event/partials/event-draws.blade.php'));

        $this->assertStringContainsString("can('event.score', \$event)", $template);
        $this->assertStringContainsString("route('frontend.scoring.workspace'", $template);
        $this->assertStringNotContainsString("route('frontend.fixtures.enter-scores'", $template);
    }

    public function test_legacy_individual_score_url_redirects_to_the_canonical_workspace(): void
    {
        [$event, $draw] = $this->scheduledFixture('Main Venue');
        $user = $this->scorerFor($event);

        $this->actingAs($user)
            ->get(route('frontend.fixtures.enter-scores', $draw))
            ->assertRedirect(route('frontend.scoring.workspace', [
                'event' => $event,
                'draw' => $draw,
            ]));
    }

    public function test_published_bracket_match_is_scoreable_in_the_frontend_workspace(): void
    {
        [$event, $draw, , $fixture] = $this->scheduledFixture('Main Venue');
        $draw->update(['published' => true]);
        $fixture->update(['stage' => 'MAIN']);
        $user = $this->scorerFor($event);

        $this->actingAs($user)
            ->get(route('frontend.scoring.workspace', ['event' => $event, 'draw' => $draw]))
            ->assertOk()
            ->assertSee('Enter score')
            ->assertDontSee('Published bracket scores must be managed from the draw workspace.');
    }

    public function test_team_fixture_queue_and_score_writes_use_the_same_workspace_audit(): void
    {
        DB::table('eventtypes')->updateOrInsert(
            ['id' => 990],
            ['name' => 'Venue scoring team event', 'type' => EventType::TEAM]
        );
        $event = Event::factory()->create(['eventType' => 990]);
        $draw = Draw::factory()->create(['event_id' => $event->id, 'drawName' => 'Team Cup', 'published' => false, 'locked' => false]);
        $venue = new Venue();
        $venue->forceFill(['name' => 'Team Venue'])->save();
        $event->venues()->attach($venue->id, ['num_courts' => 2]);
        $fixture = TeamFixture::create([
            'draw_id' => $draw->id,
            'match_nr' => 7,
            'round_nr' => 1,
            'venue_id' => $venue->id,
            'scheduled_at' => '2026-09-10 09:00:00',
            'fixture_type' => 1,
        ]);
        $user = $this->scorerFor($event);

        $this->actingAs($user)
            ->withSession(['venue_scoring.operator' => 'Team phone'])
            ->postJson(route('frontend.scoring.team-fixtures.playing', [$event, $fixture]))
            ->assertOk()
            ->assertJsonPath('status', 'playing');
        $this->assertSame(FixtureState::STATUS_PARTIAL, (int) $fixture->fresh()->match_status);

        $this->actingAs($user)->get(route('frontend.scoring.workspace', ['event' => $event, 'venue' => $venue->id]))
            ->assertOk()
            ->assertSee('Team Cup')
            ->assertSee('Match 7');

        $this->actingAs($user)
            ->withSession(['venue_scoring.operator' => 'Team phone'])
            ->postJson(route('frontend.fixtures.score.store', $fixture), [
                'score_revision' => app(\App\Services\TeamFixtureScoreService::class)->revision($fixture->fresh()),
                'set1_home' => 6,
                'set1_away' => 3,
                'set2_home' => 6,
                'set2_away' => 4,
            ])->assertOk();

        $this->assertSame(FixtureState::STATUS_COMPLETED, (int) $fixture->fresh()->match_status);

        $audit = DrawAuditLog::where('draw_id', $draw->id)->where('fixture_id', $fixture->id)->latest()->firstOrFail();
        $this->assertSame('team', $audit->payload['fixture_type']);
        $this->assertSame('Team phone', $audit->payload['operator']);
        $this->assertSame($venue->id, $audit->payload['venue_id']);
    }

    public function test_published_venue_queue_retains_snapshot_after_private_move_and_schedule_deletion(): void
    {
        [$event, $draw, $venue, $fixture] = $this->scheduledFixture('Published Venue');
        [, , $otherVenue, $otherFixture] = $this->scheduledFixture('Private Venue', $event, $draw);
        $publication = app(\App\Services\Scheduling\SchedulePublicationService::class);
        $publication->publish($event, ['draw_id' => $draw->id]);
        $fixture->orderOfPlay()->update(['venue_id' => $otherVenue->id, 'time' => '2026-09-11 14:00:00']);
        $fixture->orderOfPlay()->delete();

        $response = $this->actingAs($this->scorerFor($event))->get(route('frontend.scoring.workspace', [
            'event' => $event, 'venue' => $venue->id, 'schedule_source' => 'published',
        ]));
        $response->assertOk()->assertSee('Published order of play');
        $matches = $response->viewData('matches');
        $this->assertSame([$fixture->id], $matches->pluck('id')->all());
        $this->assertSame('2026-09-10 08:00:00', $matches->first()->orderOfPlay->time);
        $this->assertSame($venue->id, (int) $matches->first()->orderOfPlay->venue_id);
        $this->assertStringContainsString('schedule_source=published', $response->getContent());
    }

    public function test_restricted_keeper_cannot_act_on_a_published_match_moved_to_another_working_venue(): void
    {
        [$event, $draw, $venue, $fixture] = $this->scheduledFixture('Published Venue');
        [, , $otherVenue] = $this->scheduledFixture('Private Venue', $event, $draw);
        app(\App\Services\Scheduling\SchedulePublicationService::class)->publish($event, ['draw_id' => $draw->id]);
        $user = $this->scorerFor($event);
        EventConvenor::where('event_id', $event->id)->where('user_id', $user->id)->update(['venue_id' => $venue->id]);
        $fixture->orderOfPlay()->update(['venue_id' => $otherVenue->id]);
        $response = $this->actingAs($user)->get(route('frontend.scoring.workspace', [
            'event' => $event, 'venue' => $venue->id, 'schedule_source' => 'published',
        ]));
        $response->assertOk()->assertSee('Venue assignment changed.');
        $this->assertTrue($response->viewData('matches')->first()->scoring_venue_changed);
        $response->assertDontSee('class="btn btn-sm btn-primary score-action js-open-score"', false);
        $this->postJson(route('frontend.scoring.fixtures.playing', [$event, $fixture]))->assertForbidden();
        $this->assertSame(0, $fixture->fixtureResults()->count());
    }

    public function test_published_day_filter_uses_snapshot_date_and_survives_navigation(): void
    {
        [$event, $draw, $venue, $fixture] = $this->scheduledFixture('Day Venue');
        [, , $otherVenue, $otherFixture] = $this->scheduledFixture('Next Day Venue', $event, $draw);
        $otherFixture->orderOfPlay()->update(['venue_id' => $venue->id, 'time' => '2026-09-11 08:00:00']);
        app(\App\Services\Scheduling\SchedulePublicationService::class)->publish($event, ['draw_id' => $draw->id]);
        $fixture->orderOfPlay()->update(['time' => '2026-09-11 09:00:00']);
        $response = $this->actingAs($this->scorerFor($event))->get(route('frontend.scoring.workspace', [
            'event' => $event, 'venue' => $venue->id, 'schedule_source' => 'published', 'date' => '2026-09-10',
        ]));
        $response->assertOk();
        $this->assertSame([$fixture->id], $response->viewData('matches')->pluck('id')->all());
        $this->assertStringContainsString('date=2026-09-10', $response->getContent());
    }

    public function test_missing_restricted_venue_does_not_fall_back_to_all_published_matches(): void
    {
        [$event, $draw, $venue] = $this->scheduledFixture('Remaining Venue');
        $removedVenue = Venue::forceCreate(['name' => 'Removed assigned venue']);
        app(\App\Services\Scheduling\SchedulePublicationService::class)->publish($event, ['draw_id' => $draw->id]);
        $user = $this->scorerFor($event);
        EventConvenor::where('event_id', $event->id)->where('user_id', $user->id)->update(['venue_id' => $removedVenue->id]);
        $this->actingAs($user)->get(route('frontend.scoring.workspace', [
            'event' => $event, 'schedule_source' => 'published',
        ]))->assertForbidden();
    }

    public function test_print_draw_selection_is_preserved_and_rejects_foreign_draws(): void
    {
        [$event, $draw, $venue, $fixture] = $this->scheduledFixture('Selected Age Venue');
        $otherDraw = Draw::factory()->create(['event_id' => $event->id, 'published' => true]);
        [, , , $otherFixture] = $this->scheduledFixture('Other Age Venue', $event, $otherDraw);
        $otherFixture->orderOfPlay()->update(['venue_id' => $venue->id]);
        $publication = app(\App\Services\Scheduling\SchedulePublicationService::class);
        $publication->publish($event, ['draw_id' => $draw->id]);
        $publication->publish($event, ['draw_id' => $otherDraw->id]);
        $response = $this->actingAs($this->scorerFor($event))->get(route('frontend.scoring.workspace', [
            'event' => $event, 'venue' => $venue->id, 'schedule_source' => 'published', 'draw_ids' => [$draw->id],
        ]));
        $response->assertOk();
        $this->assertSame([$fixture->id], $response->viewData('matches')->pluck('id')->all());
        $this->assertStringContainsString('draw_ids%5B0%5D='.$draw->id, $response->getContent());
        $foreign = Draw::factory()->create();
        $this->get(route('frontend.scoring.workspace', [
            'event' => $event, 'schedule_source' => 'published', 'draw_ids' => [$draw->id, $foreign->id],
        ]))->assertNotFound();
    }

    public function test_convener_print_options_reuse_admin_venue_sheet_and_enforce_scope(): void
    {
        [$event, $draw, $venue] = $this->scheduledFixture('Convener print venue');
        $event->update(['eventType' => 3]);
        [, , $otherVenue] = $this->scheduledFixture('Other private venue', $event, $draw);
        $fixture = TeamFixture::create([
            'draw_id' => $draw->id, 'round_nr' => 1, 'match_nr' => 1,
            'venue_id' => $venue->id, 'scheduled' => true, 'scheduled_at' => '2026-10-09 09:00:00',
        ]);
        [$foreignEvent, $foreignDraw] = $this->scheduledFixture('Foreign event venue');
        TeamFixture::create(['draw_id' => $foreignDraw->id, 'round_nr' => 1, 'match_nr' => 1,
            'venue_id' => $venue->id, 'scheduled' => true, 'scheduled_at' => '2026-10-10 10:00:00']);
        $user = $this->scorerFor($event);
        EventConvenor::where('event_id', $event->id)->where('user_id', $user->id)->update(['venue_id' => $venue->id]);
        $url = route('frontend.scoring.print', ['event' => $event, 'venue' => $venue, 'source' => 'working']);
        $this->actingAs($user)->get(route('frontend.scoring.workspace', ['event' => $event, 'venue' => $venue]))
            ->assertOk()->assertSee('Print options')->assertSee($url, false);
        $print = $this->get($url)->assertOk()->assertViewIs('backend.headOffice.venue-fixtures')
            ->assertSee('Save as PDF')->assertSee('Day to print')->assertSee('window.print()', false)
            ->assertDontSee('id="edit-btn-', false)->assertDontSee('Foreign event venue');
        $pdf = $this->get($url.'&download=1')->assertOk()->assertHeader('content-type', 'application/pdf');
        $this->assertStringContainsString('attachment;', $pdf->headers->get('content-disposition'));
        $this->assertStringStartsWith('%PDF-', $pdf->getContent());
        $this->assertSame([$fixture->id], $print->viewData('fixtures')->pluck('id')->all());
        $this->assertSame(['2026-10-09'], $print->viewData('availableDays')->all());
        app(\App\Services\Scheduling\SchedulePublicationService::class)->publish($event, ['date' => '2026-10-09']);
        $fixture->update(['venue_id' => $otherVenue->id, 'scheduled_at' => '2026-10-11 11:00:00']);
        $published = $this->get(route('frontend.scoring.print', [
            'event' => $event, 'venue' => $venue, 'source' => 'published', 'date' => '2026-10-09',
        ]))->assertOk()->assertSee('Published schedule');
        $this->assertSame([$fixture->id], $published->viewData('fixtures')->pluck('id')->all());
        $this->assertSame('2026-10-09 09:00:00', $published->viewData('fixtures')->first()->scheduled_at->format('Y-m-d H:i:s'));
        $fixture->update(['venue_id' => $venue->id, 'scheduled_at' => '2026-10-09 09:00:00']);

        $admin = User::factory()->create()->assignRole('admin');
        DB::table('event_admins')->insert(['event_id' => $event->id, 'user_id' => $admin->id]);
        $adminPrint = $this->actingAs($admin)->get(route('headoffice.venue.fixtures', ['event' => $event, 'venue' => $venue, 'source' => 'working']))->assertOk();
        $this->assertSame($adminPrint->viewData('fixtures')->pluck('id')->all(), $print->viewData('fixtures')->pluck('id')->all());
        $this->actingAs($user)->get(route('frontend.scoring.print', ['event' => $event, 'venue' => $otherVenue]))->assertForbidden();
        $this->get(route('frontend.scoring.print', ['event' => $foreignEvent, 'venue' => $venue]))->assertForbidden();
        $this->getJson($url.'&date=invalid')->assertUnprocessable();
        $this->get($url.'&date=2026-10-10')->assertOk()->assertViewHas('fixtures', fn ($rows) => $rows->isEmpty());
        $this->actingAs(User::factory()->create())->get($url)->assertForbidden();
    }

    public function test_convener_individual_print_is_constrained_to_venue_and_ignores_pack_overrides(): void
    {
        [$event, $draw, $venue, $fixture] = $this->scheduledFixture('Individual print venue');
        [, , $otherVenue, $other] = $this->scheduledFixture('Excluded print venue', $event, $draw);
        $response = $this->actingAs($this->scorerFor($event))->get(route('frontend.scoring.print', [
            'event' => $event, 'venue' => $venue, 'source' => 'working',
            'print_type' => 'pack', 'venue_id' => $otherVenue->id, 'include_standings' => true,
        ]))->assertOk()->assertViewIs('backend.draw.pdf.draw-pack');
        $this->assertSame('venue', $response->viewData('printType'));
        $this->assertFalse($response->viewData('includeStandings'));
        $this->assertSame([$fixture->id], $response->viewData('schedule')->pluck('id')->all());
    }

    public function test_private_day_queue_keeps_hidden_friday_matches_and_scoring_available(): void
    {
        [$event, $draw, $venue, $friday] = $this->scheduledFixture('Friday venue');
        $friday->orderOfPlay()->update(['time' => '2026-10-09 08:00:00']);
        [, , $otherVenue, $saturday] = $this->scheduledFixture('Saturday venue', $event, $draw);
        $saturday->orderOfPlay()->update(['venue_id' => $venue->id, 'time' => '2026-10-10 08:00:00']);
        $team = TeamFixture::create(['draw_id' => $draw->id, 'round_nr' => 1, 'match_nr' => 8,
            'venue_id' => $venue->id, 'scheduled_at' => '2026-10-09 09:00:00']);
        TeamFixture::create(['draw_id' => $draw->id, 'round_nr' => 1, 'match_nr' => 9,
            'venue_id' => $otherVenue->id, 'scheduled_at' => '2026-10-11 09:00:00']);
        [$foreignEvent, $foreignDraw] = $this->scheduledFixture('Foreign venue');
        TeamFixture::create(['draw_id' => $foreignDraw->id, 'round_nr' => 1, 'match_nr' => 10,
            'venue_id' => $venue->id, 'scheduled_at' => '2026-10-12 09:00:00']);
        $publication = app(\App\Services\Scheduling\SchedulePublicationService::class);
        $publication->publish($event, ['date' => '2026-10-09']);
        $publication->hide($event, ['date' => '2026-10-09']);
        $publication->publish($event, ['date' => '2026-10-10']);
        $user = $this->scorerFor($event);
        EventConvenor::where('event_id', $event->id)->where('user_id', $user->id)->update(['venue_id' => $venue->id]);

        $response = $this->actingAs($user)->get(route('frontend.scoring.workspace', [
            'event' => $event, 'schedule_source' => 'working', 'date' => '2026-10-09',
        ]))->assertOk()->assertSee('id="day-filter"', false)->assertSee('Enter score');
        $this->assertSame(['2026-10-09', '2026-10-10'], $response->viewData('availableDates')->all());
        $this->assertEqualsCanonicalizing([$friday->id, $team->id], $response->viewData('matches')->pluck('id')->all());
        $this->assertSame('2026-10-09', $response->viewData('scheduleDate'));
        $this->assertStringContainsString('date=2026-10-09', $response->getContent());
        $public = $this->get(route('frontend.scoring.workspace', ['event' => $event,
            'schedule_source' => 'published', 'date' => '2026-10-09']))->assertOk()->assertSee('Open private scoring schedule');
        $this->assertCount(0, $public->viewData('matches'));
        $this->postJson(route('frontend.scoring.fixtures.playing', [$event, $friday]))->assertOk();
        $this->assertSame(FixtureState::STATUS_PARTIAL, (int) $friday->fresh()->match_status);
        $this->postJson(route('api.draws.fixtures.score.store', [$draw, $friday]), ['score_revision' => app(\App\Services\Draw\IndividualScoreRevision::class)->forFixture($friday->fresh()), 'sets' => ['6-2', '6-3']])->assertOk();
        $this->assertSame(FixtureState::STATUS_COMPLETED, (int) $friday->fresh()->match_status);
        $this->assertSame(2, $friday->fixtureResults()->count());
        $this->get(route('frontend.scoring.workspace', ['event' => $event, 'date' => '2026-10-09', 'venue' => $otherVenue->id]))->assertForbidden();
        $this->get(route('frontend.scoring.workspace', ['event' => $foreignEvent, 'date' => '2026-10-09']))->assertForbidden();
        $this->getJson(route('frontend.scoring.workspace', ['event' => $event, 'date' => 'invalid']))->assertUnprocessable();
        $this->assertSame(['2026-10-10'], $publication->publishedRows($event)->pluck('scheduled_at')->map(fn ($time) => substr($time, 0, 10))->unique()->values()->all());
        $this->app['auth']->forgetGuards();
        $this->get(route('frontend.scoring.workspace', ['event' => $event, 'date' => '2026-10-09']))->assertRedirect(route('login'));
    }

    public function test_private_team_only_venue_is_available_without_direct_event_venue_link(): void
    {
        $event = Event::factory()->create();
        $draw = Draw::factory()->create(['event_id' => $event->id, 'published' => true, 'locked' => false]);
        $venue = Venue::forceCreate(['name' => 'Team only venue']);
        $fixture = TeamFixture::create(['draw_id' => $draw->id, 'round_nr' => 1, 'match_nr' => 1,
            'venue_id' => $venue->id, 'scheduled_at' => '2026-10-09 09:00:00']);
        $user = $this->scorerFor($event);
        EventConvenor::where('event_id', $event->id)->where('user_id', $user->id)->update(['venue_id' => $venue->id]);
        $response = $this->actingAs($user)->get(route('frontend.scoring.workspace', [
            'event' => $event, 'venue' => $venue->id, 'date' => '2026-10-09',
        ]))->assertOk();
        $this->assertSame([$fixture->id], $response->viewData('matches')->pluck('id')->all());
        $this->assertSame(['2026-10-09'], $response->viewData('availableDates')->all());
    }

    public function test_venue_cards_count_todays_completed_matches_once_and_keep_all_day_totals(): void
    {
        $this->travelTo(\Carbon\Carbon::parse('2026-10-09 00:30:00', config('app.timezone')));
        [$event, $draw, $venue, $complete] = $this->scheduledFixture('Progress venue');
        $complete->orderOfPlay()->update(['time' => '2026-10-09 08:00:00']);
        $complete->update(['match_status' => FixtureState::STATUS_COMPLETED]);
        FixtureResult::create(['fixture_id' => $complete->id, 'set_nr' => 1, 'registration1_score' => 6, 'registration2_score' => 2]);
        FixtureResult::create(['fixture_id' => $complete->id, 'set_nr' => 2, 'registration1_score' => 6, 'registration2_score' => 3]);
        [, , $saturdayVenue, $saturday] = $this->scheduledFixture('Saturday only', $event, $draw);
        $saturday->orderOfPlay()->update(['time' => '2026-10-10 08:00:00']);
        $saturday->update(['match_status' => FixtureState::STATUS_COMPLETED]);
        $completedTeam = TeamFixture::create(['draw_id' => $draw->id, 'round_nr' => 1, 'match_nr' => 1, 'venue_id' => $venue->id,
            'scheduled_at' => '2026-10-09 09:00:00', 'match_status' => FixtureState::STATUS_COMPLETED]);
        $completedTeam->fixtureResults()->create(['set_nr' => 1, 'team1_score' => 6, 'team2_score' => 2]);
        TeamFixture::create(['draw_id' => $draw->id, 'round_nr' => 1, 'match_nr' => 2, 'venue_id' => $venue->id,
            'scheduled_at' => '2026-10-09 10:00:00', 'match_status' => FixtureState::STATUS_PARTIAL]);
        TeamFixture::create(['draw_id' => $draw->id, 'round_nr' => 1, 'match_nr' => 3, 'venue_id' => $venue->id,
            'scheduled_at' => '2026-10-10 10:00:00', 'match_status' => FixtureState::STATUS_COMPLETED]);
        TeamFixture::create(['draw_id' => $draw->id, 'round_nr' => 1, 'match_nr' => 4, 'venue_id' => $venue->id]);
        [$foreignEvent, $foreignDraw] = $this->scheduledFixture('Foreign progress');
        TeamFixture::create(['draw_id' => $foreignDraw->id, 'round_nr' => 1, 'match_nr' => 1, 'venue_id' => $venue->id,
            'scheduled_at' => '2026-10-09 10:00:00', 'match_status' => FixtureState::STATUS_COMPLETED]);
        $publication = app(\App\Services\Scheduling\SchedulePublicationService::class);
        $publication->publish($event, ['date' => '2026-10-09']);
        $publication->hide($event, ['date' => '2026-10-09']);
        $progress = app(\App\Services\Scoring\VenueScoringProgress::class);
        $venues = $progress->venues($event);
        $counts = $venues->firstWhere('id', $venue->id);
        $this->assertSame(4, $counts->fixture_count);
        $this->assertSame(3, $counts->today_fixture_count);
        $this->assertSame(2, $counts->today_scored_count);
        $this->assertNull($venues->firstWhere('id', $saturdayVenue->id));
        $this->assertTrue($progress->venues($event, $saturdayVenue->id)->isEmpty());
        $this->assertSame([$venue->id], $progress->venues($event, $venue->id)->pluck('id')->all());
        $this->actingAs($this->scorerFor($event));
        $html = view('frontend.event.partials._venue-scoring', ['event' => $event, 'scoringVenues' => $venues])->render();
        $this->assertStringContainsString('Friday: 2 of 3 resolved', $html);
        $this->assertStringContainsString('4 scheduled total', $html);
        $this->travelBack();
    }

    public function test_venue_cards_follow_the_current_app_day_and_exclude_other_days_undated_and_foreign_matches(): void
    {
        config(['app.timezone' => 'Africa/Johannesburg']);
        [$event, $draw, $bloemhof, $saturday] = $this->scheduledFixture('Bloemhof');
        $saturday->orderOfPlay()->update(['time' => '2026-10-31 08:30:00']);
        $saturday->fixtureResults()->create(['set_nr' => 1, 'registration1_score' => 6, 'registration2_score' => 2]);
        $saturdayTeam = TeamFixture::create(['draw_id' => $draw->id, 'round_nr' => 1, 'match_nr' => 1,
            'venue_id' => $bloemhof->id, 'scheduled_at' => '2026-10-31 10:30:00']);
        $saturdayTeam->fixtureResults()->create(['set_nr' => 1, 'team1_score' => 6, 'team2_score' => 2]);
        [, , $paulRoos, $sunday] = $this->scheduledFixture('Paul Roos', $event, $draw);
        $sunday->orderOfPlay()->update(['time' => '2026-11-01 08:30:00']);
        $sunday->fixtureResults()->create(['set_nr' => 1, 'registration1_score' => 6, 'registration2_score' => 2]);
        TeamFixture::create(['draw_id' => $draw->id, 'round_nr' => 1, 'match_nr' => 2,
            'venue_id' => $paulRoos->id, 'scheduled_at' => '2026-11-01 10:30:00']);
        foreach (['2026-10-30 08:30:00', '2026-11-02 08:30:00'] as $time) TeamFixture::create([
            'draw_id' => $draw->id, 'round_nr' => 1, 'match_nr' => 3, 'venue_id' => $paulRoos->id, 'scheduled_at' => $time]);
        [, , $pastVenue, $past] = $this->scheduledFixture('Past only', $event, $draw);
        $past->orderOfPlay()->update(['time' => '2026-10-30 08:30:00']);
        $futureVenue = Venue::forceCreate(['name' => 'Future team only']);
        TeamFixture::create(['draw_id' => $draw->id, 'round_nr' => 1, 'match_nr' => 4,
            'venue_id' => $futureVenue->id, 'scheduled_at' => '2026-11-02 08:30:00']);
        [, , $undatedVenue, $undated] = $this->scheduledFixture('Undated only', $event, $draw);
        $undated->orderOfPlay()->delete();
        TeamFixture::create(['draw_id' => $draw->id, 'round_nr' => 1, 'match_nr' => 5, 'venue_id' => $undatedVenue->id]);
        [, $foreignDraw, $foreignVenue, $foreign] = $this->scheduledFixture('Foreign only');
        $foreign->orderOfPlay()->update(['time' => '2026-11-01 08:30:00']);
        TeamFixture::create(['draw_id' => $foreignDraw->id, 'round_nr' => 1, 'match_nr' => 6,
            'venue_id' => $bloemhof->id, 'scheduled_at' => '2026-11-01 10:30:00']);
        $progress = app(\App\Services\Scoring\VenueScoringProgress::class);
        $this->travelTo(\Carbon\Carbon::parse('2026-10-31 12:00:00', 'Africa/Johannesburg'));
        $saturdayVenues = $progress->venues($event);
        $this->assertSame([$bloemhof->id], $saturdayVenues->pluck('id')->all());
        $this->assertSame(2, $saturdayVenues->sole()->today_fixture_count);
        $this->assertSame(2, $saturdayVenues->sole()->today_scored_count, 'Completed venues remain visible for today.');
        // It is still Saturday in UTC, but already Sunday in the app timezone.
        $this->travelTo(\Carbon\Carbon::parse('2026-10-31 22:30:00', 'UTC'));
        $sundayVenues = $progress->venues($event);
        $this->assertSame([$paulRoos->id], $sundayVenues->pluck('id')->all());
        $this->assertSame('2026-11-01', $sundayVenues->sole()->scoring_date);
        $this->assertSame(2, $sundayVenues->sole()->today_fixture_count);
        $this->assertSame(1, $sundayVenues->sole()->today_scored_count);
        $this->assertSame(4, $sundayVenues->sole()->fixture_count, 'The scheduled total still spans all days.');
        $this->assertTrue($progress->venues($event, $bloemhof->id)->isEmpty());
        $this->assertTrue($progress->venues($event, $foreignVenue->id)->isEmpty());
        $this->assertSame([$paulRoos->id], $progress->venues($event, $paulRoos->id)->pluck('id')->all());
        $this->actingAs($this->scorerFor($event));
        $html = view('frontend.event.partials._venue-scoring', ['event' => $event, 'scoringVenues' => $sundayVenues])->render();
        $this->assertStringContainsString('Paul Roos', $html);
        foreach (['Bloemhof', 'Past only', 'Future team only', 'Undated only', 'Foreign only'] as $hidden) $this->assertStringNotContainsString($hidden, $html);
        $this->assertStringContainsString('Sunday: 1 of 2 resolved', $html);
        $this->assertStringContainsString('4 scheduled total', $html);

        $allScheduledVenues = $progress->venues($event, todayOnly: false);
        $this->assertSame([$bloemhof->id, $futureVenue->id, $pastVenue->id, $paulRoos->id], $allScheduledVenues->pluck('id')->all());
        $this->assertSame([$bloemhof->id], $progress->venues($event, $bloemhof->id, todayOnly: false)->pluck('id')->all());
        if (getenv('TODAY_VENUES_SNAPSHOT') === '1') {
            @mkdir(storage_path('app/testing'), 0777, true);
            file_put_contents(storage_path('app/testing/today-scoring-venues.html'), '<!doctype html><html><head><meta charset="utf-8"><title>Sunday scoring venues — fictional QA</title></head><body>'.$html.'</body></html>');
        }
        $this->travelBack();
    }

    public function test_today_team_only_venue_is_included_without_exposing_scoring_controls_to_guests(): void
    {
        $this->travelTo(\Carbon\Carbon::parse('2026-11-01 09:00:00', config('app.timezone')));
        [$event, $draw, $pastVenue, $past] = $this->scheduledFixture('Individual yesterday');
        $past->orderOfPlay()->update(['time' => '2026-10-31 08:30:00']);
        $venue = Venue::forceCreate(['name' => 'Today team only']);
        TeamFixture::create(['draw_id' => $draw->id, 'round_nr' => 1, 'match_nr' => 1,
            'venue_id' => $venue->id, 'scheduled_at' => '2026-11-01 10:00:00']);
        $venues = app(\App\Services\Scoring\VenueScoringProgress::class)->venues($event);
        $this->assertSame([$venue->id], $venues->pluck('id')->all());
        $html = view('frontend.event.partials._venue-scoring', ['event' => $event, 'scoringVenues' => $venues])->render();
        $this->assertStringNotContainsString('Score fixtures by venue', $html);
        $this->get(route('frontend.scoring.workspace', ['event' => $event, 'venue' => $venue->id]))->assertRedirect(route('login'));
        $this->actingAs(User::factory()->create());
        $html = view('frontend.event.partials._venue-scoring', ['event' => $event, 'scoringVenues' => $venues])->render();
        $this->assertStringNotContainsString('Score fixtures by venue', $html);
        $this->get(route('frontend.scoring.workspace', ['event' => $event, 'venue' => $venue->id]))->assertForbidden();
        $this->travelBack();
    }

    public function test_venue_card_scored_count_matches_workspace_for_legacy_results_draws_and_walkovers(): void
    {
        $this->travelTo(\Carbon\Carbon::parse('2026-09-10 09:00:00', config('app.timezone')));
        [$event, $draw, $venue, $legacy] = $this->scheduledFixture('Consistent progress');
        $draw->settings()->create(['score_format' => \App\Domain\Draws\Services\TennisScoreFormat::TIMED,
            'match_duration_minutes' => 15, 'changeover_minutes' => 0]);
        $legacy->update(['stage' => 'RR', 'match_status' => FixtureState::STATUS_PENDING]);
        $legacy->fixtureResults()->create(['set_nr' => 1, 'registration1_score' => 1, 'registration2_score' => 1]);
        foreach ([FixtureState::STATUS_BYE, FixtureState::STATUS_RETIRED, FixtureState::STATUS_COMPLETED, FixtureState::STATUS_BYE] as $index => $status) {
            $fixture = Fixture::factory()->create(['draw_id' => $draw->id,
                'registration1_id' => $legacy->registration1_id,
                // A one-player bye is not a scoring-workspace walkover.
                'registration2_id' => $index === 3 ? null : $legacy->registration2_id,
                'winner_registration' => $legacy->registration1_id, 'match_status' => $status]);
            OrderOfPlay::create(['fixture_id' => $fixture->id, 'draw_id' => $draw->id, 'venue_id' => $venue->id,
                'court' => '1', 'time' => '2026-09-10 08:00:00']);
            if ($status === FixtureState::STATUS_RETIRED) {
                $fixture->fixtureResults()->create(['set_nr' => 1, 'registration1_score' => 2, 'registration2_score' => 1]);
            }
        }
        $legacyTeam = TeamFixture::create(['draw_id' => $draw->id, 'round_nr' => 1, 'match_nr' => 1,
            'venue_id' => $venue->id, 'scheduled_at' => '2026-09-10 08:00:00', 'match_status' => FixtureState::STATUS_PENDING]);
        $legacyTeam->fixtureResults()->create(['set_nr' => 1, 'team1_score' => 6, 'team2_score' => 2]);
        TeamFixture::create(['draw_id' => $draw->id, 'round_nr' => 1, 'match_nr' => 2,
            'venue_id' => $venue->id, 'scheduled_at' => '2026-09-10 08:00:00', 'match_status' => FixtureState::STATUS_COMPLETED]);

        $response = $this->actingAs($this->scorerFor($event))->get(route('frontend.scoring.workspace', [
            'event' => $event, 'venue' => $venue->id, 'date' => '2026-09-10', 'schedule_source' => 'working',
        ]))->assertOk();
        $counts = app(\App\Services\Scoring\VenueScoringProgress::class)->venues($event, $venue->id)->sole();
        $this->assertSame(7, $counts->today_fixture_count);
        $this->assertSame(4, $counts->today_scored_count);
        $this->assertSame($response->viewData('matches')->count(), $counts->today_fixture_count);
        $this->assertSame($response->viewData('completed'), $counts->today_scored_count);
        $this->travelBack();
    }

    public function test_team_cards_show_database_short_names_for_each_singles_and_doubles_player_in_every_queue_state(): void
    {
        $this->travelTo(\Carbon\Carbon::parse('2026-09-10 09:00:00'));
        [$event, $draw, $venue] = $this->scheduledFixture('Short names');
        $homeRegion = \App\Models\TeamRegion::create(['region_name' => 'Western Province', 'short_name' => ' WP ']);
        $awayRegion = \App\Models\TeamRegion::create(['region_name' => 'No abbreviation', 'short_name' => null]);
        $expected = [];
        foreach (['playing', 'upcoming', 'outstanding'] as $state) {
            foreach ([1, 2] as $playerCount) {
                $fixture = TeamFixture::create([
                    'draw_id' => $draw->id, 'round_nr' => 1, 'match_nr' => count($expected) + 1,
                    'region1' => $homeRegion->id, 'region2' => $awayRegion->id,
                    'venue_id' => $venue->id,
                    'scheduled_at' => $state === 'upcoming' ? '2026-09-10 10:00:00' : '2026-09-10 08:00:00',
                    'match_status' => $state === 'playing' ? FixtureState::STATUS_PARTIAL : FixtureState::STATUS_PENDING,
                ]);
                $homeNames = $awayNames = [];
                for ($slot = 1; $slot <= $playerCount; $slot++) {
                    $home = \App\Models\Player::factory()->create(['name' => 'Home'.$fixture->id.'Slot'.$slot, 'surname' => 'Player']);
                    $away = \App\Models\Player::factory()->create(['name' => 'Away'.$fixture->id.'Slot'.$slot, 'surname' => 'Player']);
                    \App\Models\TeamFixturePlayer::create([
                        'team_fixture_id' => $fixture->id, 'slot_no' => $slot,
                        'team1_id' => $home->id, 'team2_id' => $away->id,
                    ]);
                    $homeNames[] = $home->full_name.' (WP)';
                    $awayNames[] = $away->full_name;
                }
                $expected[] = [implode(' + ', $homeNames), implode(' + ', $awayNames)];
            }
        }
        $response = $this->actingAs($this->scorerFor($event))->get(route('frontend.scoring.workspace', [
            'event' => $event, 'venue' => $venue->id,
        ]))->assertOk();
        foreach ($expected as [$home, $away]) {
            $response->assertSee('>'.$home.'</div>', false)
                ->assertSee('>'.$away.'</div>', false)
                ->assertDontSee($away.' ()');
        }
        $response->assertSee('data-score-state="playing"', false)
            ->assertSee('data-score-state="outstanding"', false)
            ->assertSee('data-score-timing="upcoming"', false);
        $this->travelBack();
    }

    private function scorerFor(Event $event): User
    {
        $user = User::factory()->create()->assignRole('score-keeper');
        EventConvenor::create([
            'event_id' => $event->id,
            'user_id' => $user->id,
            'role' => 'score-keeper',
        ]);

        return $user;
    }

    public function test_playoff_prompt_readiness_counts_the_whole_draw_and_only_exposes_authorized_pending_draws(): void
    {
        [$event, $draw, $venue, $fixture] = $this->scheduledFixture('Prompt venue');
        $draw->settings()->updateOrCreate([], ['workflow' => 'round_robin_playoffs', 'num_sets' => 1]);
        [, , , $otherVenueFixture] = $this->scheduledFixture('Elsewhere', $event, $draw);
        FixtureResult::factory()->create(['fixture_id' => $fixture->id]);
        $url = route('frontend.scoring.workspace', ['event' => $event, 'venue' => $venue->id]);
        $admin = User::factory()->create()->assignRole('admin');
        DB::table('event_admins')->insert(['event_id' => $event->id, 'user_id' => $admin->id]);
        $page = $this->actingAs($admin)->get($url)->assertOk();
        $state = $page->viewData('playoffProgression')->get($draw->id);
        $this->assertSame(2, $state['total']);
        $this->assertSame(1, $state['completed']);
        $this->assertTrue($state['pending']);
        $page->assertDontSee('Review &amp; progress to playoffs', false);

        FixtureResult::factory()->create(['fixture_id' => $otherVenueFixture->id]);
        $readyPage = $this->get($url)->assertOk()->assertSee('Review &amp; progress to playoffs', false);
        $html = $readyPage->getContent();
        $this->assertLessThan(strpos($html, '/js/draw-progression.js'), strpos($html, '/assets/vendor/libs/jquery/jquery.js'));
        if (getenv('CT_SCORING_PROGRESS_SNAPSHOT')) file_put_contents(getenv('CT_SCORING_PROGRESS_SNAPSHOT'), $html);
        $this->actingAs($this->scorerFor($event))->get($url)->assertOk()
            ->assertViewHas('playoffProgression', fn ($states) => $states->isEmpty())
            ->assertDontSee('Review &amp; progress to playoffs', false);

        $this->actingAs($admin);
        Fixture::factory()->create(['draw_id' => $draw->id, 'stage' => 'MAIN',
            'registration1_id' => $fixture->registration1_id, 'registration2_id' => $fixture->registration2_id]);
        $this->get($url)->assertOk()->assertDontSee('Review &amp; progress to playoffs', false)
            ->assertViewHas('playoffProgression', fn ($states) => !$states->get($draw->id)['pending']);
        $draw->update(['locked' => true]);
        $this->get($url)->assertOk()->assertViewHas('playoffProgression', fn ($states) => $states->isEmpty());
    }

    public function test_ready_playoff_actions_follow_selected_venue_draw_and_date(): void
    {
        [$event, $visibleDraw, $venue, $visibleFixture] = $this->scheduledFixture('Selected venue');
        [, $otherVenueDraw, , $otherVenueFixture] = $this->scheduledFixture('Different venue', $event);
        [, $otherDateDraw, , $otherDateFixture] = $this->scheduledFixture('Date setup venue', $event);
        $otherDateFixture->orderOfPlay()->update(['venue_id' => $venue->id, 'time' => '2026-09-11 08:00:00']);
        foreach ([$visibleDraw, $otherVenueDraw, $otherDateDraw] as $index => $draw) {
            $draw->update(['drawName' => 'Ready draw '.($index + 1)]);
            $draw->settings()->updateOrCreate([], ['workflow' => 'round_robin_playoffs', 'num_sets' => 1]);
        }
        foreach ([$visibleFixture, $otherVenueFixture, $otherDateFixture] as $fixture) {
            FixtureResult::factory()->create(['fixture_id' => $fixture->id]);
        }
        $admin = User::factory()->create()->assignRole('admin');
        DB::table('event_admins')->insert(['event_id' => $event->id, 'user_id' => $admin->id]);
        $this->actingAs($admin);
        $route = fn (array $filters = []) => route('frontend.scoring.workspace', [
            'event' => $event, 'schedule_source' => 'working', ...$filters,
        ]);
        $page = $this->get($route(['venue' => $venue->id, 'date' => '2026-09-10']))->assertOk();
        $this->assertSame([$visibleDraw->id], $page->viewData('playoffProgression')->keys()->all());
        $this->assertSame(1, substr_count($page->getContent(), 'class="btn btn-primary progress-draw"'));
        $this->get($route(['venue' => $venue->id, 'date' => '2026-09-11']))->assertOk()
            ->assertViewHas('playoffProgression', fn ($states) => $states->keys()->all() === [$otherDateDraw->id]);
        $this->get($route(['draw' => $otherVenueDraw->id, 'all_venues' => 1]))->assertOk()
            ->assertViewHas('playoffProgression', fn ($states) => $states->keys()->all() === [$otherVenueDraw->id]);
        $this->get($route(['venue' => $venue->id, 'draw' => $otherVenueDraw->id]))->assertOk()
            ->assertViewHas('playoffProgression', fn ($states) => $states->isEmpty())
            ->assertDontSee('Review &amp; progress to playoffs', false);
        $this->get($route(['venue' => $venue->id, 'date' => '2026-09-12']))->assertOk()
            ->assertViewHas('playoffProgression', fn ($states) => $states->isEmpty());
    }

    public function test_partial_team_score_stays_playing_until_the_rubber_is_won(): void
    {
        [$event, $draw, $venue] = $this->scheduledFixture('Partial rubber');
        $draw->update(['team_scoring_rules' => app(\App\Services\TeamEventRulesService::class)->forDraw($draw)]);
        $tie = \App\Models\TeamTie::create(['draw_id' => $draw->id, 'round_nr' => 1, 'tie_nr' => 1,
            'home_team_id' => \App\Models\Team::factory()->create()->id,
            'away_team_id' => \App\Models\Team::factory()->create()->id,
            'status' => \App\Models\TeamTie::STATUS_PUBLISHED, 'published_at' => now()]);
        $rubber = TeamFixture::create(['draw_id' => $draw->id, 'team_tie_id' => $tie->id,
            'match_nr' => 1, 'round_nr' => 1, 'rubber_sequence' => 1, 'rubber_code' => 'singles',
            'fixture_type' => 1, 'venue_id' => $venue->id, 'scheduled_at' => '2026-09-10 08:00:00']);
        \App\Models\TeamFixturePlayer::create(['team_fixture_id' => $rubber->id, 'slot_no' => 1,
            'team1_id' => \App\Models\Player::factory()->create()->id,
            'team2_id' => \App\Models\Player::factory()->create()->id]);
        $scores = app(\App\Services\TeamFixtureScoreService::class);
        $scores->save($rubber->fresh(), ['score_revision' => $scores->revision($rubber->fresh()), 'set1_home' => 6, 'set1_away' => 3]);
        $this->assertFalse($rubber->fresh()->isResolvedForScoring());
        $this->actingAs(User::factory()->create()->assignRole('super-user'));
        $url = route('frontend.scoring.workspace', ['event' => $event, 'venue' => $venue->id]);
        $page = $this->get($url)->assertOk()->assertSee('Playing now')->assertSee('6–3')->assertSee('Continue score')->assertViewHas('completed', 0);
        $document = new \DOMDocument();
        @$document->loadHTML($page->getContent());
        $xpath = new \DOMXPath($document);
        $this->assertSame(1, $xpath->query('//article[@data-score-state="playing" and not(contains(@class,"d-none"))]')->length);
        $this->assertSame(1, $xpath->query('//article[@data-score-state="playing"]//button[@data-has-result="1"]')->length);
        $this->assertSame(0, $xpath->query('//article[@data-score-state="playing"]//button[contains(@class,"js-toggle-match")]')->length);
        $scores->save($rubber->fresh(), ['score_revision' => $scores->revision($rubber->fresh()),
            'set1_home' => 6, 'set1_away' => 3, 'set2_home' => 6, 'set2_away' => 4]);
        $this->assertTrue($rubber->fresh()->isResolvedForScoring());
        $this->get($url)->assertOk()->assertViewHas('completed', 1)->assertDontSee('Playing now</span>', false);
    }

    public function test_queue_filter_is_rendered_server_side_and_links_work_without_javascript(): void
    {
        [$event, $draw, $venue, $fixture] = $this->scheduledFixture('Server filter');
        FixtureResult::factory()->create(['fixture_id' => $fixture->id]);
        $this->actingAs($this->scorerFor($event));
        $url = route('frontend.scoring.workspace', ['event' => $event, 'venue' => $venue->id]);
        foreach (['uncompleted' => 0, 'completed' => 1, 'all' => 1] as $filter => $count) {
            $page = $this->get($url.'&queue='.$filter)->assertOk();
            $document = new \DOMDocument();
            @$document->loadHTML($page->getContent());
            $xpath = new \DOMXPath($document);
            $this->assertSame($count, $xpath->query('//article[@data-score-state="completed" and not(contains(@class,"d-none"))]')->length);
            $this->assertSame(1, $xpath->query('//a[@data-score-filter="'.$filter.'" and @aria-pressed="true"]')->length);
            $this->assertSame((string) $count, $xpath->query('//*[@id="score-visible-count"]')->item(0)->textContent);
        }
        $this->get($url.'&queue=invalid')->assertSessionHasErrors('queue');
    }

    public function test_legacy_team_fixture_keeps_final_score_semantics_on_a_rules_configured_draw(): void
    {
        [$event, $draw, $venue] = $this->scheduledFixture('Legacy rubber');
        $draw->update(['team_scoring_rules' => app(\App\Services\TeamEventRulesService::class)->forDraw($draw)]);
        $rubber = TeamFixture::create(['draw_id' => $draw->id, 'match_nr' => 1, 'round_nr' => 1,
            'fixture_type' => 1, 'venue_id' => $venue->id, 'match_status' => FixtureState::STATUS_COMPLETED]);
        // Retained legacy history can predate the draw's current scoring rules.
        $rubber->fixtureResults()->create(['set_nr' => 1, 'team1_score' => 6, 'team2_score' => 3]);
        $this->assertSame(FixtureState::STATUS_COMPLETED, $rubber->fresh()->match_status);
        $this->assertTrue($rubber->fresh()->isResolvedForScoring());
    }

    private function scheduledFixture(
        string $venueName,
        ?Event $event = null,
        ?Draw $draw = null
    ): array {
        $event ??= Event::factory()->create();
        $draw ??= Draw::factory()->create([
            'event_id' => $event->id,
            'drawName' => 'Boys Under 14',
            'published' => true,
            'locked' => false,
        ]);
        $venue = new Venue();
        $venue->forceFill(['name' => $venueName])->save();
        $event->venues()->attach($venue->id, ['num_courts' => 2]);
        $fixture = Fixture::factory()->create([
            'draw_id' => $draw->id,
            'stage' => 'RR',
            'round' => 1,
            'match_nr' => $venueName === 'Main Venue' ? 101 : 202,
            'registration1_id' => Registration::factory()->create()->id,
            'registration2_id' => Registration::factory()->create()->id,
        ]);
        OrderOfPlay::create([
            'fixture_id' => $fixture->id,
            'draw_id' => $draw->id,
            'venue_id' => $venue->id,
            'court' => '1',
            'time' => '2026-09-10 08:00:00',
        ]);

        return [$event, $draw, $venue, $fixture];
    }
}
