<?php

namespace Tests\Feature;

use App\Models\{Category, CategoryEvent, CategoryEventRegistration, Draw, DrawSetting, Event, Fixture, FixtureResult, OrderOfPlay, Player, Registration, User, Venue};
use App\Services\Performance\{AllAgeRatingModel, PlayerAbilitySnapshotStore, PlayerSharedAbilityService};
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class AllAgeRatingPipelineTest extends TestCase
{
    use RefreshDatabase;

    public function test_revoked_event_is_removed_from_every_pool_and_saved_ratings_are_withheld(): void
    {
        $event = Event::factory()->ctrApproved()->create(['name' => 'Open', 'start_date' => '2026-10-01', 'end_date' => '2026-10-02']);
        $venue = Venue::forceCreate(['name' => 'Approval courts']);
        $players = Player::factory()->count(2)->create();
        foreach (['Red Ball', 'Orange Ball', 'U13 Boys'] as $label) {
            $this->match($event, $venue, $label, $players[0], $players[1]);
        }
        $ability = app(PlayerSharedAbilityService::class);
        $date = CarbonImmutable::parse('2026-10-31');
        $before = $ability->fingerprint();
        $snapshot = $ability->calculateSnapshot($date);
        $store = new PlayerAbilitySnapshotStore;
        $manifest = $store->manifest($snapshot);
        $archive = $store->archiveManifest($manifest);
        $this->assertTrue($store->published($manifest));
        $this->assertCount(3, $snapshot['source_matches']);
        $event->ctrPublicApproval()->update(['approved' => false, 'excluded' => true]);
        $this->assertNotSame($before, $ability->fingerprint());
        $this->assertFalse($store->displayPublished($manifest));
        $this->assertFalse($store->published($manifest));
        $this->assertFalse($store->archivePublished($archive));
        $event->update(['name' => 'Regional Trials']);
        $sources = [];
        $this->assertSame([], $ability->historySnapshot($date, $sources)['source_matches']);
        $event->update(['name' => 'Open']);
        $this->assertSame([], $ability->calculateSnapshot($date)['source_events']);
        $event->ctrPublicApproval()->update(['approved' => true, 'excluded' => false]);
        $this->assertSame($before, $ability->fingerprint());
        $this->assertTrue($store->displayPublished($manifest));
    }

    public function test_timed_partial_totals_stay_excluded_until_canonical_final_score_save(): void
    {
        $event = Event::factory()->ctrApproved()->create(['start_date' => '2026-10-01', 'end_date' => '2026-11-02', 'published' => true]);
        $venue = Venue::forceCreate(['name' => 'Synthetic timed courts']);
        $players = Player::factory()->count(2)->create();
        $fixture = $this->match($event, $venue, 'Orange Ball', $players[0], $players[1]);
        $draw = $fixture->draw;
        $draw->settings->update(['score_format' => 'timed', 'workflow' => 'round_robin_playoffs', 'num_sets' => 1]);
        $fixture->update(['stage' => 'RR']);
        $ability = app(PlayerSharedAbilityService::class);
        $date = CarbonImmutable::parse('2026-10-31');
        foreach ([[0, 1], [2, 1], [0, 4], [1, 2], [1, 2], [4, 0], [2, 1], [1, 2], [0, 2]] as [$first, $second]) {
            $fixture->fixtureResults()->update(['registration1_score' => $first, 'registration2_score' => $second]);
            $fixture->update(['match_status' => 2, 'winner_registration' => null]);
            foreach (['round_robin_playoffs', 'round_robin'] as $workflow) {
                $draw->settings->update(['workflow' => $workflow]);
                $this->assertSame([], $ability->calculateSnapshot($date)['all_age']['ratings'], 'A valid timed score is not proof the live match finished.');
            }
            app(\App\Services\DrawService::class)->saveScore($fixture->fresh(), [[$first, $second]]);
            $fixture->refresh();
            $this->assertSame(1, (int) $fixture->match_status);
            $this->assertSame((int) ($first > $second ? $fixture->registration1_id : $fixture->registration2_id), (int) $fixture->winner_registration);
            $sources = [];
            $snapshot = $ability->historySnapshot($date, $sources);
            $this->assertCount(1, $snapshot['ball_ratings']['orange']['history_evidence']['matches']);
            $this->assertSame([], $snapshot['all_age']['ratings']);
            $this->assertDatabaseCount('fixture_results', 1);
        }
        app(\App\Services\DrawService::class)->saveScore($fixture->fresh(), [[2, 2]]);
        $this->assertSame(1, (int) $fixture->fresh()->match_status);
        $this->assertSame([], $ability->calculateSnapshot($date)['all_age']['ratings'], 'A completed timed draw has no winner-based rating evidence.');
    }

    public function test_red_orange_and_ctr_are_independent_in_saved_snapshots_headlines_and_evidence(): void
    {
        $event = Event::factory()->ctrApproved()->create(['start_date' => '2026-10-01', 'end_date' => '2026-11-02', 'published' => true]);
        $venue = Venue::forceCreate(['name' => 'Synthetic disconnected courts']);
        $players = Player::factory()->count(4)->create();
        $this->match($event, $venue, 'Green ball', $players[0], $players[1]);
        $this->match($event, $venue, 'Orange ball', $players[2], $players[3]);
        $service = app(PlayerSharedAbilityService::class);
        $sources = [];
        $date = CarbonImmutable::parse('2026-10-31');
        $snapshot = $service->historySnapshot($date, $sources);
        $this->assertCount(2, $snapshot['all_age']['ratings']);
        $this->assertSame($snapshot['ball_ratings']['standard'], $snapshot['all_age']);
        $this->assertSame([], $snapshot['cohorts']);
        $this->assertArrayNotHasKey($players[2]->id, $snapshot['all_age']['ratings']);
        foreach ($snapshot['all_age']['ratings'] as $rating) $this->assertIsFloat($rating['score']);
        $orange = $snapshot['ball_ratings']['orange']['ratings'][$players[2]->id];
        $this->assertTrue($orange['comparable']);
        $this->assertSame(1, $orange['played']);
        $store = new PlayerAbilitySnapshotStore;
        $store->replace($snapshot, $date, $service->fingerprint(), $store->manifest($snapshot));
        $saved = (new PlayerAbilitySnapshotStore)->current();
        $this->assertArrayNotHasKey($players[2]->id, $saved['all_age']['ratings']);
        $this->assertNull($service->forPlayer($players[2])['headline']);
        $builder = new \App\Services\Performance\PlayerRatingEvidenceBuilder;
        $builder->append($snapshot, $sources, 11);
        $this->assertCount(1, collect($builder->all())->where('cohort', AllAgeRatingModel::COHORT));
        $corrupt = $snapshot;
        $corrupt['all_age'] = $snapshot['ball_ratings']['orange'];
        try {
            $store->replace($corrupt, $date, $service->fingerprint(), $store->manifest($snapshot));
            $this->fail('A mixed compatibility graph was accepted.');
        } catch (\UnexpectedValueException $exception) {
            $this->assertStringContainsString('Green/Yellow', $exception->getMessage());
        }
        $corrupt = $snapshot;
        $corrupt['ball_ratings']['standard']['history_evidence']['matches'][0]['rating_ball_type'] = 'orange';
        $corrupt['all_age'] = $corrupt['ball_ratings']['standard'];
        try {
            $store->replace($corrupt, $date, $service->fingerprint(), $store->manifest($snapshot));
            $this->fail('Cross-pool match evidence was accepted.');
        } catch (\UnexpectedValueException $exception) {
            $this->assertStringContainsString('Cross-pool', $exception->getMessage());
        }
        DB::table('player_ability_snapshots')->where('snapshot_key', 'current')->update(['policy_hash' => str_repeat('0', 64)]);
        $oldPolicy = (new PlayerAbilitySnapshotStore)->current();
        $this->assertStringContainsString('earlier policy', $oldPolicy['reason']);
        $this->assertArrayNotHasKey('all_age', $oldPolicy);
    }

    private function match(Event $event, Venue $venue, string $label, Player $winner, Player $loser, bool $published = true): Fixture
    {
        $field = CategoryEvent::factory()->create(['event_id' => $event->id, 'category_id' => Category::factory()->create(['name' => $label])->id]);
        $registrations = [];
        foreach ([$winner, $loser] as $player) {
            $registration = Registration::factory()->create();
            $registration->players()->attach($player);
            CategoryEventRegistration::factory()->create(['category_event_id' => $field->id, 'registration_id' => $registration->id]);
            $registrations[] = $registration;
        }
        $draw = Draw::factory()->create(['event_id' => $event->id, 'category_event_id' => $field->id, 'drawName' => $label, 'published' => $published]);
        DrawSetting::create(['draw_id' => $draw->id, 'workflow' => 'round_robin', 'score_format' => 'one_full_set', 'num_sets' => 1]);
        $fixture = Fixture::factory()->create(['draw_id' => $draw->id, 'registration1_id' => $registrations[0]->id, 'registration2_id' => $registrations[1]->id, 'match_status' => 1, 'winner_registration' => $registrations[0]->id]);
        FixtureResult::create(['fixture_id' => $fixture->id, 'set_nr' => 1, 'registration1_score' => 6, 'registration2_score' => 2]);
        OrderOfPlay::create(['draw_id' => $draw->id, 'fixture_id' => $fixture->id, 'venue_id' => $venue->id, 'court' => '1', 'time' => '2026-10-01 09:00:00']);
        return $fixture;
    }

    public function test_three_green_ball_results_join_the_same_cross_age_head_to_head_reference_and_saved_history(): void
    {
        $event = Event::factory()->ctrApproved()->create(['start_date' => '2026-10-01', 'end_date' => '2026-11-02', 'published' => true, 'results_published' => false]);
        $venue = Venue::forceCreate(['name' => 'Synthetic mixed levels courts']);
        DB::table('event_venue_courts')->insert(['event_id' => $event->id, 'venue_id' => $venue->id, 'label' => '1', 'ball_type' => 'green', 'active' => true]);
        $players = Player::factory()->count(5)->create();
        $fixtures = [
            $this->match($event, $venue, 'Green ball', $players[0], $players[1]),
            $this->match($event, $venue, 'Green ball', $players[0], $players[2]),
            $this->match($event, $venue, 'Green ball', $players[3], $players[0]),
            $this->match($event, $venue, 'U18 Girls A', $players[3], $players[4]),
        ];
        // A different playing condition/category shares an opponent with the green-ball matches.
        DB::table('event_venue_courts')->insert(['event_id' => $event->id, 'venue_id' => $venue->id, 'label' => '2', 'ball_type' => 'yellow', 'active' => true]);
        $fixtures[3]->oop()->update(['court' => '2']);
        $service = app(PlayerSharedAbilityService::class);
        $sources = [];
        $snapshot = $service->historySnapshot(CarbonImmutable::parse('2026-10-31'), $sources);
        $this->assertCount(1, $snapshot['all_age']['components']);
        $this->assertCount(5, $snapshot['all_age']['ratings']);
        $this->assertNotNull($snapshot['all_age']['ratings'][$players[0]->id]['score']);
        $this->assertSame($snapshot['all_age']['ratings'][$players[0]->id]['component'], $snapshot['all_age']['ratings'][$players[4]->id]['component']);
        $builder = new \App\Services\Performance\PlayerRatingEvidenceBuilder;
        $builder->append($snapshot, $sources, 11);
        $personal = collect($builder->all())->where('cohort', AllAgeRatingModel::COHORT)->filter(fn ($row) => in_array($players[0]->id, $row['players'], true));
        $this->assertCount(3, $personal);
        $this->assertSame(2, $personal->filter(fn ($row) => $row['players'][$row['winner_side'] - 1] === $players[0]->id)->count());
        $this->assertSame([], $snapshot['all_age']['excluded']);
    }

    public function test_published_played_results_build_one_saved_cross_age_rating_and_metadata_changes_withhold_it(): void
    {
        $event = Event::factory()->ctrApproved()->create(['start_date' => '2026-10-01', 'end_date' => '2026-10-02', 'published' => true, 'results_published' => true]);
        $venue = Venue::forceCreate(['name' => 'Synthetic shared court']);
        DB::table('event_venue_courts')->insert(['event_id' => $event->id, 'venue_id' => $venue->id, 'label' => '1', 'ball_type' => 'yellow', 'active' => true]);
        $players = Player::factory()->count(6)->create();
        $this->match($event, $venue, 'U10 Boys A', $players[0], $players[1]);
        $this->match($event, $venue, 'U13 Boys A', $players[1], $players[2]);
        $this->match($event, $venue, 'U18 Boys A', $players[2], $players[3]);
        $this->match($event, $venue, 'U16 Boys A', $players[4], $players[5], false);
        $before = [Player::count(), Fixture::count(), FixtureResult::count(), DB::table('user_players')->count()];
        $ability = app(PlayerSharedAbilityService::class);
        $asOf = CarbonImmutable::parse('2026-10-03');
        $snapshot = $ability->calculateSnapshot($asOf);
        $this->assertNull($snapshot['reason']);
        $this->assertCount(4, $snapshot['all_age']['ratings']);
        $this->assertCount(1, $snapshot['all_age']['components']);
        $this->assertSame(['u10 boys', 'u13 boys', 'u18 boys'], $snapshot['all_age']['ratings'][$players[0]->id]['component_age_groups']);
        $this->assertGreaterThan($snapshot['all_age']['ratings'][$players[3]->id]['score'], $snapshot['all_age']['ratings'][$players[0]->id]['score']);
        $this->assertSame($before, [Player::count(), Fixture::count(), FixtureResult::count(), DB::table('user_players')->count()]);
        $store = app(PlayerAbilitySnapshotStore::class);
        $store->replace($snapshot, $asOf, $ability->fingerprint(), $store->manifest($snapshot));
        $this->assertSame(AllAgeRatingModel::COHORT, $ability->forPlayer($players[0])['headline']['cohort']);
        Role::findOrCreate('super-user', 'web');
        $this->actingAs(User::factory()->create()->assignRole('super-user'));
        $badges = $ability->allAgeBadgeSnapshot();
        $this->assertSame($snapshot['all_age']['ratings'][$players[0]->id]['score'], $badges[$players[0]->id]['score']);
        $this->assertArrayNotHasKey('local_score', $badges[$players[0]->id]);
        $this->assertArrayNotHasKey('strength', $badges[$players[0]->id]);
        DB::table('event_venue_courts')->where('event_id', $event->id)->update(['ball_type' => 'green']);
        $this->assertNull((new PlayerAbilitySnapshotStore)->current()['reason'], 'Green and Yellow use the same pool.');
        DB::table('event_venue_courts')->where('event_id', $event->id)->update(['ball_type' => 'orange']);
        $this->assertStringContainsString('withheld', (new PlayerAbilitySnapshotStore)->current()['reason']);
        $rebuilt = $ability->calculateSnapshot($asOf);
        $this->assertSame([], $rebuilt['all_age']['ratings']);
        $this->assertCount(4, $rebuilt['ball_ratings']['orange']['ratings'], 'The evidence belongs only in the new ball pool.');
    }

    public function test_corrupt_saved_shared_reference_and_nonconverged_components_are_withheld_on_read(): void
    {
        $event = Event::factory()->ctrApproved()->create(['start_date' => '2026-10-01', 'end_date' => '2026-10-02', 'published' => true]);
        $venue = Venue::forceCreate(['name' => 'Synthetic standard court']);
        $players = Player::factory()->count(2)->create();
        $this->match($event, $venue, 'U13 Boys A', $players[0], $players[1]);
        $service = app(PlayerSharedAbilityService::class);
        $snapshot = $service->calculateSnapshot(CarbonImmutable::parse('2026-10-03'));
        $store = new PlayerAbilitySnapshotStore;
        $store->replace($snapshot, CarbonImmutable::parse('2026-10-03'), $service->fingerprint(), $store->manifest($snapshot));
        foreach (['reference', 'convergence'] as $case) {
            $corrupt = $snapshot;
            if ($case === 'reference') { $corrupt['all_age']['reference_component'] = 'missing'; }
            else { $corrupt['all_age']['components'][$snapshot['all_age']['reference_component']]['converged'] = false; }
            DB::table('player_ability_snapshots')->where('snapshot_key', 'current')->update(['payload' => json_encode($corrupt, JSON_THROW_ON_ERROR)]);
            $this->assertStringContainsString('unreadable', (new PlayerAbilitySnapshotStore)->current()['reason']);
        }
    }
}
