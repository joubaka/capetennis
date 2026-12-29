<?php

namespace Tests\Feature;

use App\Models\{Category, CategoryEvent, CategoryEventRegistration, Draw, Event, Fixture, OrderOfPlay, Player, Registration};
use App\Services\Performance\{BallRatingModel, PlayerAbilitySnapshotStore};
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class PlayerAbilityDaytimeDisplayTest extends TestCase
{
    use RefreshDatabase;

    private function saved(): array
    {
        $event = Event::factory()->ctrApproved()->create(['published' => true, 'results_published' => true]);
        $field = CategoryEvent::factory()->create(['event_id' => $event->id, 'category_id' => Category::factory()->create(['name' => 'U12 Boys'])->id]);
        $draw = Draw::factory()->create(['event_id' => $event->id, 'category_event_id' => $field->id, 'published' => true]);
        $registration = Registration::factory()->create();
        $player = Player::factory()->create();
        $opponent = Player::factory()->create();
        $registration->players()->attach($player);
        $membership = CategoryEventRegistration::factory()->create(['category_event_id' => $field->id, 'registration_id' => $registration->id,
            'status' => 'active', 'withdrawn_at' => null]);
        $fixture = Fixture::factory()->create(['draw_id' => $draw->id, 'registration1_id' => $registration->id]);
        $court = DB::table('event_venue_courts')->insertGetId(['event_id' => $event->id, 'venue_id' => 1, 'label' => '1', 'ball_type' => 'yellow', 'active' => true]);
        DB::table('draw_venue_court_allocations')->insert(['draw_id' => $draw->id, 'venue_id' => 1, 'court_label' => '1']);
        $graphs = (new BallRatingModel)->fit([['winner' => $player->id, 'loser' => $opponent->id, 'source_id' => 'match:'.$fixture->id,
            'event_id' => $event->id, 'event_name' => $event->name, 'category' => 'U12 Boys', 'cohort' => BallRatingModel::COHORTS['standard'],
            'confidence_date' => CarbonImmutable::today('Africa/Johannesburg')->toDateString(), 'confidence_date_basis' => 'scheduled match date',
            'ball_type' => 'standard']], CarbonImmutable::today('Africa/Johannesburg'));
        $payload = ['cohorts' => [], 'all_age' => $graphs['standard'], 'ball_ratings' => $graphs, 'names' => [], 'reason' => null,
            'built_at' => now()->format('Y-m-d H:i:s').' SAST', 'source_events' => [$event->id], 'source_matches' => ['match:'.$fixture->id]];
        $store = new PlayerAbilitySnapshotStore;
        $manifest = $store->manifest($payload);
        $store->replace($payload, CarbonImmutable::today('Africa/Johannesburg'), 'saved', $manifest);
        return compact('event', 'field', 'draw', 'fixture', 'registration', 'membership', 'court', 'payload', 'manifest', 'player');
    }

    public function test_daytime_scoring_schedule_and_new_results_keep_the_saved_payload_without_replacement(): void
    {
        $data = $this->saved();
        $before = DB::table('player_ability_snapshots')->first();
        OrderOfPlay::create(['draw_id' => $data['draw']->id, 'fixture_id' => $data['fixture']->id, 'venue_id' => 1, 'court' => '1', 'time' => now()->addHours(2)]);
        DB::table('fixtures')->where('id', $data['fixture']->id)->update(['match_status' => 1, 'winner_registration' => $data['registration']->id]);
        Fixture::factory()->create(['draw_id' => $data['draw']->id, 'registration1_id' => $data['registration']->id]);
        DB::table('category_results')->insert(['event_id' => $data['event']->id, 'category_id' => $data['field']->category_id, 'registration_id' => $data['registration']->id, 'position' => 1]);
        $store = new PlayerAbilitySnapshotStore;
        $this->assertFalse($store->published($data['manifest']), 'Offline build freshness stays exact');
        $this->assertNull($store->current()['reason']);
        $this->assertIsNumeric($store->current()['ball_ratings']['standard']['ratings'][$data['player']->id]['score']);
        $this->assertSame(json_decode($before->payload, true)['ball_ratings'], $store->current()['ball_ratings']);
        $this->assertNotNull($store->freshCurrent()['reason'], 'Explicit writer revalidation stays strict');
        $this->assertEquals($before, DB::table('player_ability_snapshots')->first());
        $this->assertDatabaseCount('player_ability_snapshots', 1);
    }

    public function test_same_pool_court_moves_and_time_edits_are_display_safe_but_cross_pool_moves_are_not(): void
    {
        $data = $this->saved();
        $schedule = OrderOfPlay::create(['draw_id' => $data['draw']->id, 'fixture_id' => $data['fixture']->id, 'venue_id' => 1, 'court' => '1', 'time' => now()]);
        DB::table('event_venue_courts')->insert(['event_id' => $data['event']->id, 'venue_id' => 2, 'label' => '2', 'ball_type' => 'green', 'active' => true]);
        $schedule->update(['venue_id' => 2, 'court' => '2', 'time' => now()->addDay()]);
        $this->assertNull((new PlayerAbilitySnapshotStore)->current()['reason']);
        DB::table('event_venue_courts')->where('event_id', $data['event']->id)->where('venue_id', 2)->update(['ball_type' => 'orange']);
        $this->assertNotNull((new PlayerAbilitySnapshotStore)->current()['reason']);
    }

    public function test_new_memberships_and_finishing_position_updates_wait_but_captured_withdrawals_do_not(): void
    {
        $data = $this->saved();
        $result = DB::table('category_results')->insertGetId(['event_id' => $data['event']->id, 'category_id' => $data['field']->category_id, 'registration_id' => $data['registration']->id, 'position' => 1]);
        $store = new PlayerAbilitySnapshotStore;
        $manifest = $store->manifest($data['payload']);
        $store->replace($data['payload'], CarbonImmutable::today('Africa/Johannesburg'), 'saved', $manifest);
        DB::table('category_results')->where('id', $result)->update(['position' => 2]);
        DB::table('category_results')->where('id', $result)->delete();
        DB::table('category_results')->insert(['event_id' => $data['event']->id, 'category_id' => $data['field']->category_id, 'registration_id' => $data['registration']->id, 'position' => 2]);
        CategoryEventRegistration::factory()->create(['category_event_id' => $data['field']->id]);
        $this->assertNull((new PlayerAbilitySnapshotStore)->current()['reason']);
        DB::table('category_event_registrations')->where('id', $data['membership']->id)->update(['withdrawn_at' => now()]);
        $this->assertNotNull((new PlayerAbilitySnapshotStore)->current()['reason']);
    }

    public function test_publication_and_captured_identity_changes_still_fail_closed(): void
    {
        $data = $this->saved();
        foreach (['published', 'results_published'] as $gate) {
            DB::table('events')->where('id', $data['event']->id)->update([$gate => false]);
            $this->assertNotNull((new PlayerAbilitySnapshotStore)->current()['reason']);
            DB::table('events')->where('id', $data['event']->id)->update([$gate => true]);
        }
        DB::table('player_registrations')->where('registration_id', $data['registration']->id)->update(['player_id' => Player::factory()->create()->id]);
        $this->assertNotNull((new PlayerAbilitySnapshotStore)->current()['reason']);
    }

    public function test_foreign_event_schedule_and_captured_fixture_reassignment_still_fail_closed(): void
    {
        $data = $this->saved();
        $foreign = Draw::factory()->create();
        $schedule = OrderOfPlay::create(['draw_id' => $foreign->id, 'fixture_id' => $data['fixture']->id, 'venue_id' => 1, 'court' => '1', 'time' => now()]);
        $this->assertNotNull((new PlayerAbilitySnapshotStore)->current()['reason']);
        $schedule->delete();
        DB::table('fixtures')->where('id', $data['fixture']->id)->update(['draw_id' => $foreign->id]);
        $this->assertNotNull((new PlayerAbilitySnapshotStore)->current()['reason']);
    }

    public function test_conflicting_same_pool_schedules_are_not_a_display_safe_time_move(): void
    {
        $data = $this->saved();
        foreach ([1, 2] as $hour) OrderOfPlay::create(['draw_id' => $data['draw']->id, 'fixture_id' => $data['fixture']->id,
            'venue_id' => 1, 'court' => '1', 'time' => now()->addHours($hour)]);
        $this->assertNotNull((new PlayerAbilitySnapshotStore)->current()['reason']);
    }

    public function test_unchanged_duplicate_finish_baseline_is_readable_but_a_new_duplicate_is_not(): void
    {
        $data = $this->saved();
        $result = ['event_id' => $data['event']->id, 'category_id' => $data['field']->category_id, 'registration_id' => $data['registration']->id, 'position' => 1];
        DB::table('category_results')->insert([$result, $result]);
        $store = new PlayerAbilitySnapshotStore;
        $manifest = $store->manifest($data['payload']);
        $store->replace($data['payload'], CarbonImmutable::today('Africa/Johannesburg'), 'saved', $manifest);
        $this->assertNull((new PlayerAbilitySnapshotStore)->current()['reason']);
        DB::table('category_results')->insert($result);
        $this->assertNotNull((new PlayerAbilitySnapshotStore)->current()['reason']);
    }

    public function test_team_publication_status_can_complete_but_cannot_return_to_draft(): void
    {
        $data = $this->saved();
        $tie = \App\Models\TeamTie::create(['draw_id' => $data['draw']->id, 'round_nr' => 1, 'tie_nr' => 1,
            'home_team_id' => \App\Models\Team::factory()->create()->id, 'away_team_id' => \App\Models\Team::factory()->create()->id,
            'status' => 'published', 'published_at' => now()]);
        $store = new PlayerAbilitySnapshotStore;
        $manifest = $store->manifest($data['payload']);
        $store->replace($data['payload'], CarbonImmutable::today('Africa/Johannesburg'), 'saved', $manifest);
        $tie->update(['status' => 'completed']);
        $this->assertNull((new PlayerAbilitySnapshotStore)->current()['reason']);
        foreach (['draft', 'validated'] as $status) {
            $tie->update(['status' => $status]);
            $this->assertNotNull((new PlayerAbilitySnapshotStore)->current()['reason']);
        }
    }

    public function test_new_draw_waits_but_a_new_draw_changing_the_finishing_divisions_pool_withholds(): void
    {
        $data = $this->saved();
        $draw = Draw::factory()->create(['event_id' => $data['event']->id, 'category_event_id' => $data['field']->id, 'published' => false]);
        $this->assertNull((new PlayerAbilitySnapshotStore)->current()['reason']);
        DB::table('event_venue_courts')->insert(['event_id' => $data['event']->id, 'venue_id' => 2, 'label' => '2', 'ball_type' => 'orange', 'active' => true]);
        DB::table('draw_venue_court_allocations')->insert(['draw_id' => $draw->id, 'venue_id' => 2, 'court_label' => '2']);
        $this->assertNotNull((new PlayerAbilitySnapshotStore)->current()['reason']);
    }

    public function test_extra_team_fixture_participant_does_not_broaden_saved_identity(): void
    {
        $data = $this->saved();
        $team = \App\Models\TeamFixture::create(['draw_id' => $data['draw']->id, 'match_nr' => 1, 'fixture_type' => 1]);
        DB::table('team_fixture_players')->insert(['team_fixture_id' => $team->id, 'slot_no' => 1]);
        $data['payload']['source_matches'][] = 'team-match:'.$team->id;
        $store = new PlayerAbilitySnapshotStore;
        $manifest = $store->manifest($data['payload']);
        $store->replace($data['payload'], CarbonImmutable::today('Africa/Johannesburg'), 'saved', $manifest);
        $this->assertNull((new PlayerAbilitySnapshotStore)->current()['reason']);
        DB::table('team_fixture_players')->insert(['team_fixture_id' => $team->id, 'slot_no' => 2]);
        $this->assertNotNull((new PlayerAbilitySnapshotStore)->current()['reason']);
    }
}
