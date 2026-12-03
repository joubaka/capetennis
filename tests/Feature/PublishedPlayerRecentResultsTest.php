<?php

namespace Tests\Feature;

use App\Domain\Draws\Enums\FixtureState;
use App\Domain\Draws\Services\TennisScoreFormat;
use App\Models\{Category, CategoryEvent, CategoryEventRegistration, Draw, Event, EventType, Fixture, NoProfileTeamPlayer, Player, Registration, Team, TeamFixture, TeamFixturePlayer, TeamPlayer, User, Venue};
use App\Services\Performance\{PlayerAbilitySnapshotStore, PlayerPlusRecordService, PlayerRatingHistoryService, PlayerRatingHistoryStore, PlayerSharedAbilityService, PublishedPlayerRecentResults};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\{Bus, DB, Mail};
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class PublishedPlayerRecentResultsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(\Carbon\Carbon::parse('2026-12-01 12:00:00', 'Africa/Johannesburg'));
        Mail::fake();
        Bus::fake();
        $this->mock(PlayerRatingHistoryService::class)->shouldNotReceive('recordSource', 'forPlayer');
        $this->mock(PlayerRatingHistoryStore::class)->shouldNotReceive('read', 'readForPlayer');
        $this->mock(PlayerPlusRecordService::class)->shouldNotReceive('forPlayer');
        $this->mock(PlayerSharedAbilityService::class)->shouldNotReceive('calculateSnapshot', 'historySnapshot', 'validationSnapshot');
        $this->mock(PlayerAbilitySnapshotStore::class)->shouldNotReceive('current');
    }

    private function match(Player $target, string $name, string $date = '2026-11-28', string $pool = 'standard', bool $away = false): array
    {
        $event = Event::factory()->create(['name' => $name, 'eventType' => 1, 'published' => true,
            'results_published' => false, 'start_date' => $date, 'end_date' => $date]);
        $label = ['standard' => 'U13 Girls', 'red' => 'Red Ball U8', 'orange' => 'Orange Ball U9'][$pool];
        $category = Category::factory()->create(['name' => $label]);
        $field = CategoryEvent::factory()->create(['event_id' => $event->id, 'category_id' => $category->id]);
        $draw = Draw::factory()->create(['event_id' => $event->id, 'category_event_id' => $field->id,
            'drawName' => $name.' singles', 'published' => true]);
        $draw->settings()->create(['workflow' => 'round_robin', 'score_format' => 'one_set_to_6', 'num_sets' => 1]);
        $opponent = Player::factory()->create(['name' => 'Public', 'surname' => $name,
            'email' => 'PRIVATE_OPPONENT_EMAIL@example.test', 'cellNr' => 'PRIVATE_OPPONENT_PHONE', 'dateOfBirth' => '2013-04-05']);
        $home = Registration::factory()->create();
        $visitor = Registration::factory()->create();
        $home->players()->attach($away ? $opponent : $target);
        $visitor->players()->attach($away ? $target : $opponent);
        $homeEntry = CategoryEventRegistration::factory()->create(['category_event_id' => $field->id, 'registration_id' => $home->id]);
        $awayEntry = CategoryEventRegistration::factory()->create(['category_event_id' => $field->id, 'registration_id' => $visitor->id]);
        $fixture = Fixture::factory()->create(['draw_id' => $draw->id, 'stage' => 'RR',
            'registration1_id' => $home->id, 'registration2_id' => $visitor->id,
            'match_status' => FixtureState::STATUS_COMPLETED, 'winner_registration' => $away ? $visitor->id : $home->id]);
        $fixture->fixtureResults()->create(['set_nr' => 1, 'registration1_score' => $away ? 2 : 6,
            'registration2_score' => $away ? 6 : 2]);
        return compact('event', 'category', 'field', 'draw', 'opponent', 'home', 'visitor', 'homeEntry', 'awayEntry', 'fixture');
    }

    private function rows(Player $target, string $pool = 'standard'): array
    {
        return app(PublishedPlayerRecentResults::class)->forPlayer($target, $pool);
    }

    public function test_newest_five_use_public_event_date_then_recorded_score_and_fixture_id(): void
    {
        $target = Player::factory()->create();
        $this->match($target, 'Sixth excluded event', '2026-10-01');
        $this->match($target, 'Fifth public event', '2026-10-15');
        $older = $this->match($target, 'Older corrected event', '2026-11-01');
        $early = $this->match($target, 'Earlier same-day score', '2026-11-30');
        $first = $this->match($target, 'First tied timestamp', '2026-11-30');
        $second = $this->match($target, 'Second tied timestamp', '2026-11-30');
        foreach ([[$older, '2026-12-01 11:00:00'], [$early, '2026-11-30 08:00:00'],
            [$first, '2026-11-30 09:00:00'], [$second, '2026-11-30 09:00:00']] as [$context, $updated]) {
            DB::table('fixture_results')->where('fixture_id', $context['fixture']->id)->update(['updated_at' => $updated]);
            DB::table('fixtures')->where('id', $context['fixture']->id)->update(['updated_at' => $updated]);
        }
        $rows = $this->rows($target);
        $this->assertCount(5, $rows);
        $this->assertSame(['Second tied timestamp', 'First tied timestamp', 'Earlier same-day score', 'Older corrected event', 'Fifth public event'], array_column($rows, 'event'));
        $this->assertSame(['2026-11-30', '2026-11-30', '2026-11-30', '2026-11-01', '2026-10-15'], array_column($rows, 'date'));
        $this->assertSame(array_fill(0, 5, 'Event date'), array_column($rows, 'date_label'));
        $this->assertSame($rows, $this->rows($target), 'Reading public results must not change the source or their order.');
    }

    public function test_red_orange_and_standard_results_remain_exactly_separate_and_unknown_pool_is_empty(): void
    {
        $target = Player::factory()->create();
        foreach (['red', 'orange', 'standard'] as $pool) $this->match($target, strtoupper($pool).' public result', pool: $pool);
        foreach (['red', 'orange', 'standard'] as $pool) {
            $rows = $this->rows($target, $pool);
            $this->assertCount(1, $rows);
            $this->assertSame(strtoupper($pool).' public result', $rows[0]['event']);
        }
        $this->assertSame([], $this->rows($target, 'mixed'));
        $this->assertSame([], $this->rows($target, ''));
    }

    public function test_public_projection_never_uses_super_user_visibility_for_hidden_events_or_draws(): void
    {
        $target = Player::factory()->create();
        $public = $this->match($target, 'Visible public result');
        $hiddenEvent = $this->match($target, 'PRIVATE_EVENT_SENTINEL');
        $hiddenEvent['event']->update(['published' => false]);
        $hiddenDraw = $this->match($target, 'PRIVATE_DRAW_SENTINEL');
        $hiddenDraw['draw']->update(['published' => false]);
        Role::findOrCreate('super-user', 'web');
        $this->actingAs(User::factory()->create()->assignRole('super-user'));
        $rows = $this->rows($target);
        $this->assertSame([$public['event']->name], array_column($rows, 'event'));
        $this->assertStringNotContainsString('PRIVATE_', json_encode($rows, JSON_THROW_ON_ERROR));
    }

    public function test_partial_void_unscored_invalid_byes_and_doubles_are_not_finished_singles_results(): void
    {
        $target = Player::factory()->create();
        $partial = $this->match($target, 'Partial');
        $partial['fixture']->update(['match_status' => FixtureState::STATUS_PARTIAL]);
        $void = $this->match($target, 'Void');
        $void['fixture']->update(['round_robin_voided_registration_id' => $void['home']->id]);
        $unscored = $this->match($target, 'Unscored');
        $unscored['fixture']->fixtureResults()->delete();
        $invalid = $this->match($target, 'Invalid tied set');
        $invalid['fixture']->fixtureResults()->update(['registration1_score' => 6, 'registration2_score' => 6]);
        $invalid['fixture']->update(['stage' => 'MAIN']);
        $bye = $this->match($target, 'Unplayed bye');
        $bye['fixture']->fixtureResults()->delete();
        $bye['fixture']->update(['registration2_id' => null, 'match_status' => FixtureState::STATUS_BYE]);
        $doubles = $this->match($target, 'Doubles');
        $doubles['visitor']->players()->attach(Player::factory()->create());
        $bothSides = $this->match($target, 'Ambiguous same player');
        $bothSides['visitor']->players()->sync([$target->id]);
        $this->assertSame([], $this->rows($target));
    }

    public function test_both_registration_fields_and_the_draw_category_must_match_the_exact_event(): void
    {
        $target = Player::factory()->create();
        $homeWrong = $this->match($target, 'Wrong home division');
        $homeWrong['homeEntry']->update(['category_event_id' => CategoryEvent::factory()->create(['event_id' => $homeWrong['event']->id])->id]);
        $awayWrong = $this->match($target, 'Wrong away event');
        $awayWrong['awayEntry']->update(['category_event_id' => CategoryEvent::factory()->create()->id]);
        $drawWrong = $this->match($target, 'Wrong draw event field');
        $drawWrong['draw']->update(['category_event_id' => CategoryEvent::factory()->create()->id]);
        $this->assertSame([], $this->rows($target));
    }

    public function test_soft_deleted_participation_is_withheld_without_excluding_recorded_withdrawn_results(): void
    {
        $target = Player::factory()->create();
        $context = $this->match($target, 'Recorded public result');
        $context['awayEntry']->delete();
        $this->assertTrue($context['visitor']->categoryEvents()->whereKey($context['field']->id)->exists(),
            'The plain belongs-to-many relation still sees the soft-deleted pivot.');
        $this->assertSame([], $this->rows($target));
        $context['awayEntry']->restore();
        $context['awayEntry']->update(['status' => 'withdrawn', 'withdrawn_at' => now(), 'payment_status_id' => null]);
        $this->assertCount(1, $this->rows($target), 'A historical public result does not require active or paid entry state.');
    }

    public function test_walkover_retirement_and_draw_use_canonical_outcomes_with_away_score_orientation(): void
    {
        $walkoverTarget = Player::factory()->create();
        $walkover = $this->match($walkoverTarget, 'Walkover', away: true);
        $walkover['fixture']->fixtureResults()->delete();
        $walkover['fixture']->update(['match_status' => FixtureState::STATUS_BYE, 'winner_registration' => $walkover['visitor']->id]);
        $this->assertSame('W/O', $this->rows($walkoverTarget)[0]['score']);
        $this->assertSame('Win', $this->rows($walkoverTarget)[0]['outcome']);
        $retiredTarget = Player::factory()->create();
        $retired = $this->match($retiredTarget, 'Retirement', away: true);
        $retired['fixture']->fixtureResults()->update(['registration1_score' => 3, 'registration2_score' => 1]);
        $retired['fixture']->update(['match_status' => FixtureState::STATUS_RETIRED, 'winner_registration' => $retired['home']->id]);
        $this->assertSame('1-3 RET', $this->rows($retiredTarget)[0]['score']);
        $this->assertSame('Loss', $this->rows($retiredTarget)[0]['outcome']);
        $drawTarget = Player::factory()->create();
        $draw = $this->match($drawTarget, 'Timed RR draw', away: true);
        $draw['draw']->settings->update(['score_format' => TennisScoreFormat::TIMED]);
        $draw['fixture']->fixtureResults()->update(['registration1_score' => 4, 'registration2_score' => 4]);
        $draw['fixture']->update(['winner_registration' => null]);
        $this->assertSame('Draw', $this->rows($drawTarget)[0]['outcome']);
        $this->assertSame('4-4', $this->rows($drawTarget)[0]['score']);
    }

    public function test_public_row_is_whitelisted_and_reads_no_private_history_or_working_booking(): void
    {
        $target = Player::factory()->create();
        $context = $this->match($target, 'Public event', away: true);
        $venue = Venue::forceCreate(['name' => 'PRIVATE_BOOKING_LOCATION']);
        $context['fixture']->orderOfPlay()->create(['draw_id' => $context['draw']->id, 'venue_id' => $venue->id,
            'court' => 'PRIVATE_BOOKING_COURT', 'time' => '2026-11-29 21:35:00']);
        $queries = [];
        DB::listen(function ($query) use (&$queries) { $queries[] = $query->sql; });
        $rows = $this->rows($target);
        $this->assertCount(1, $rows);
        $this->assertEqualsCanonicalizing(['event', 'opponent', 'score', 'outcome', 'date', 'date_label', 'url'], array_keys($rows[0]));
        $this->assertSame($context['opponent']->full_name, $rows[0]['opponent']);
        $this->assertSame('6-2', $rows[0]['score']);
        $this->assertSame('Win', $rows[0]['outcome']);
        $this->assertSame('2026-11-28', $rows[0]['date']);
        $this->assertSame('Event date', $rows[0]['date_label']);
        $this->assertSame(route('public.roundrobin.show', $context['draw']), $rows[0]['url']);
        foreach (['PRIVATE_', '2013-04-05', '21:35', 'recorded_at', 'player_id', 'fixture_id', 'source_fingerprint'] as $private) {
            $this->assertStringNotContainsString($private, json_encode($rows, JSON_THROW_ON_ERROR));
        }
        $this->assertSame([], array_values(array_filter($queries, fn ($sql) => str_contains(strtolower($sql), 'order_of_plays'))));
        Mail::assertNothingSent();
        Bus::assertNothingDispatched();
    }

    public function test_audited_lucky_loser_requires_a_live_same_event_source_without_creating_an_entry(): void
    {
        $target = Player::factory()->create();
        $context = $this->match($target, 'Audited lucky loser');
        $otherDivision = CategoryEvent::factory()->create(['event_id' => $context['event']->id]);
        $context['homeEntry']->update(['category_event_id' => $otherDivision->id, 'payment_status_id' => 1, 'status' => 'confirmed']);
        $alias = Registration::factory()->create(['competition_replacement' => ['draw_id' => $context['draw']->id,
            'source_entry_id' => $context['homeEntry']->id, 'source_registration_id' => $context['home']->id, 'show_lucky_loser' => true]]);
        $alias->players()->attach($target);
        $context['fixture']->update(['registration1_id' => $alias->id, 'winner_registration' => $alias->id, 'stage' => 'MAIN']);
        $this->assertSame([], $this->rows($target));
        $context['draw']->team_draw_selection = ['playoff_lucky_losers' => [$context['fixture']->id.':1' =>
            ['incoming_registration_id' => $alias->id, 'source_entry_id' => $context['homeEntry']->id, 'source_registration_id' => $context['home']->id]]];
        $context['draw']->save();
        $this->assertTrue($alias->fresh()->isAuditedPlayoffLuckyLoserFor($context['draw']->fresh()), 'The fixture must use a canonically audited alias.');
        $this->assertSame($alias->id, app(\App\Services\IndividualMatchOutcomeService::class)->winner($context['fixture']->fresh()), 'The recorded score must produce its canonical winner.');
        $entries = CategoryEventRegistration::count();
        $this->assertCount(1, $this->rows($target));
        $this->assertSame($entries, CategoryEventRegistration::count());
        $this->assertSame(0, $alias->categoryEvents()->count());
        $context['homeEntry']->update(['category_event_id' => CategoryEvent::factory()->create()->id]);
        $this->assertSame([], $this->rows($target));
    }

    public function test_published_team_singles_use_canonical_profiles_and_away_orientation_only(): void
    {
        $target = Player::factory()->create();
        $opponent = Player::factory()->create(['name' => 'Public', 'surname' => 'Team Opponent']);
        $type = DB::table('eventtypes')->insertGetId(['name' => 'Fictional team result', 'type' => EventType::TEAM]);
        $event = Event::factory()->create(['eventType' => $type, 'published' => true, 'start_date' => '2026-11-30']);
        $field = CategoryEvent::factory()->create(['event_id' => $event->id,
            'category_id' => Category::factory()->create(['name' => 'U13 Girls'])->id]);
        $draw = Draw::factory()->create(['event_id' => $event->id, 'category_event_id' => $field->id, 'published' => true]);
        $team = Team::factory()->create(['category_event_id' => $field->id, 'published' => true]);
        foreach ([$target, $opponent] as $rank => $player) TeamPlayer::create(['team_id' => $team->id, 'player_id' => $player->id, 'rank' => $rank + 1]);
        $fixture = TeamFixture::create(['draw_id' => $draw->id, 'fixture_type' => 1, 'numSets' => 1,
            'match_nr' => 1, 'round_nr' => 1, 'match_status' => FixtureState::STATUS_COMPLETED]);
        $slot = TeamFixturePlayer::create(['team_fixture_id' => $fixture->id, 'slot_no' => 1,
            'team1_id' => $opponent->id, 'team2_id' => $target->id]);
        $fixture->teamResults()->create(['set_nr' => 1, 'team1_score' => 2, 'team2_score' => 6]);
        $rows = $this->rows($target);
        $this->assertCount(1, $rows);
        $this->assertSame('Win', $rows[0]['outcome']);
        $this->assertSame('6-2', $rows[0]['score']);
        $this->assertSame($opponent->full_name, $rows[0]['opponent']);
        $this->assertSame(route('frontend.fixtures.show', $draw), $rows[0]['url']);
        $fixture->update(['match_status' => FixtureState::STATUS_PARTIAL]);
        $this->assertSame([], $this->rows($target));
        $fixture->update(['match_status' => FixtureState::STATUS_COMPLETED]);
        $imported = NoProfileTeamPlayer::forceCreate(['team_id' => $team->id, 'name' => $opponent->name,
            'surname' => $opponent->surname, 'rank' => 3, 'pay_status' => 0, 'player_profile' => null]);
        $slot->update(['team1_id' => null, 'team1_no_profile_id' => $imported->id]);
        $this->assertSame([], $this->rows($target), 'A matching imported name does not establish a profile identity.');
    }
}
