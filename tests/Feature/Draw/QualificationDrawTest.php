<?php

namespace Tests\Feature\Draw;

use App\Domain\Draws\Guards\DrawGuard;
use App\Domain\Draws\Services\{ScheduleAvailability, TennisScoreFormat};
use App\Models\{CategoryEvent, Draw, Event, Fixture, OrderOfPlay, Player, Registration, User, Venue};
use App\Services\Draw\{DrawFormatResetService, DrawWorkflow, GroupAssignmentService, QualificationDrawService};
use App\Services\Scheduling\RoundRobinPlayoffScheduleService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class QualificationDrawTest extends TestCase
{
    use RefreshDatabase;

    private function draft(): array
    {
        $event = Event::factory()->create();
        $category = CategoryEvent::factory()->create(['event_id' => $event->id]);
        $draw = Draw::factory()->create(['event_id' => $event->id, 'category_event_id' => $category->id]);
        Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);
        $admin = User::factory()->create()->assignRole('admin');
        DB::table('event_admins')->insert(['event_id' => $event->id, 'user_id' => $admin->id]);
        $this->actingAs($admin);
        $ids = [];
        foreach (range(1, 7) as $index) {
            $registration = Registration::factory()->create();
            $player = Player::factory()->create(['name' => 'Example '.$index, 'surname' => 'Player']);
            $registration->players()->attach($player);
            $registration->categoryEvents()->attach($category->id, ['status' => 'registered', 'payment_status_id' => 1]);
            $ids[] = $registration->id;
        }
        $input = ['revision' => app(QualificationDrawService::class)->setupRevision($draw), 'confirm_reset' => 1,
            'qualifiers' => array_slice($ids, 0, 2), 'group_a' => array_slice($ids, 2, 3), 'group_b' => array_slice($ids, 5, 2),
            'qualification_name' => 'Example Boys Qualification', 'main_name' => 'Example Boys Main Draw', 'score_format' => TennisScoreFormat::ONE_SET_TO_3];
        return [$draw, $input, $ids];
    }

    private function programme(): array
    {
        [$source, $input, $ids] = $this->draft();
        $main = app(QualificationDrawService::class)->create($source, $input);
        return [$source->fresh(), $main, $ids];
    }

    private function score(Draw $source): Fixture
    {
        $fixture = $source->drawFixtures()->sole();
        $fixture->fixtureResults()->create(['set_nr' => 1, 'registration1_score' => 3, 'registration2_score' => 1,
            'winner_registration' => $fixture->registration1_id, 'loser_registration' => $fixture->registration2_id]);
        $fixture->update(['winner_registration' => $fixture->registration1_id, 'match_status' => 2]);
        return $fixture->fresh();
    }

    public function test_setup_creates_private_linked_draws_full_programme_and_reserved_place(): void
    {
        [$source, $input, $ids] = $this->draft();
        $setup = $this->get(route('draw.qualification.setup', $source))->assertOk()->assertSee('Create linked draws');
        $this->post(route('draw.qualification.store', $source), $input)->assertRedirect();
        $source->refresh();
        $link = QualificationDrawService::metadata($source);
        $main = Draw::findOrFail($link['main_draw_id']);
        $this->assertSame(1, $source->drawFixtures()->count());
        $this->assertSame(6, $main->drawFixtures()->where('stage', 'RR')->count());
        $this->assertSame(5, $main->drawFixtures()->where('stage', '!=', 'RR')->count());
        $this->assertSame(2, $main->drawFixtures()->whereNull('registration2_id')->where('stage', 'RR')->count());
        $this->assertSame(5, $main->groups()->withCount('groupRegistrations')->get()->sum('group_registrations_count'));
        $this->assertDatabaseCount('registrations', 7);
        $this->assertFalse((bool) $main->published);
        $this->assertFalse((bool) $source->published);
        $this->assertTrue(app(QualificationDrawService::class)->structureValid($main));
        $this->assertTrue(app(DrawWorkflow::class)->forDraw($main)['playersReady']);
        $page = $this->get(route('backend.draw.roundrobin.show', $main))->assertOk()->assertSee('Qualifier 1')->assertSee('Review qualification winner');
        if (getenv('QUALIFICATION_QA_EXPORT')) {
            file_put_contents(storage_path('app/qualification-setup.html'), $setup->getContent());
            file_put_contents(storage_path('app/qualification-pending.html'), $page->getContent());
        }
        $this->get(route('draw.qualification.review', $source))->assertOk()->assertSee('Waiting for a completed');
    }

    public function test_browser_form_numeric_string_player_ids_keep_the_exact_seven_players(): void
    {
        [$source, $input, $ids] = $this->draft();
        foreach (['qualifiers', 'group_a', 'group_b'] as $field) {
            $input[$field] = array_map(static fn ($id) => (string) $id, $input[$field]);
        }
        $this->post(route('draw.qualification.store', $source), $input)->assertSessionHasNoErrors()->assertRedirect();
        $link = QualificationDrawService::metadata($source->fresh());
        $main = Draw::findOrFail($link['main_draw_id']);
        $this->assertSame(array_slice($ids, 0, 2), $link['qualifiers']);
        $this->assertSame(array_slice($ids, 2, 3), $link['direct_a']);
        $this->assertSame(array_slice($ids, 5, 2), $link['direct_b']);
        $this->assertEqualsCanonicalizing(array_slice($ids, 0, 2), $source->registrations()->reorder()->pluck('registrations.id')->all());
        $this->assertEqualsCanonicalizing(array_slice($ids, 2, 5), $main->registrations()->reorder()->pluck('registrations.id')->all());
        $this->assertTrue(app(QualificationDrawService::class)->structureValid($main));
        $this->assertSame(1, $source->drawFixtures()->count());
        $this->assertSame(11, $main->drawFixtures()->count());
        $this->assertDatabaseCount('registrations', 7);
    }

    public function test_confirmation_fills_only_winner_and_preserves_fixture_ids_and_bookings_idempotently(): void
    {
        [$source, $main, $ids] = $this->programme();
        $fixture = $this->score($source);
        $link = QualificationDrawService::metadata($main);
        $pending = $main->drawFixtures()->find($link['pending_fixture_ids'][0]);
        $venue = Venue::forceCreate(['name' => 'Example courts']);
        $booking = OrderOfPlay::create(['fixture_id' => $pending->id, 'draw_id' => $main->id, 'venue_id' => $venue->id, 'time' => '2026-12-01 09:00:00', 'court' => '1']);
        $fixtureIds = $main->drawFixtures()->orderBy('id')->pluck('id')->all();
        // Published competition progression is allowed; publication itself is unchanged.
        $source->update(['published' => 1]); $main->update(['published' => 1]);
        $service = app(QualificationDrawService::class);
        $review = $service->review($source->fresh());
        $service->confirm($source, $review['revision']);
        $service->confirm($source, $review['revision']);
        $this->assertSame($fixtureIds, $main->drawFixtures()->orderBy('id')->pluck('id')->all());
        $this->assertSame('2026-12-01 09:00:00', $booking->fresh()->getRawOriginal('time'));
        $this->assertSame(2, $main->drawFixtures()->whereIn('id', $link['pending_fixture_ids'])->where('registration2_id', $fixture->registration1_id)->count());
        $this->assertSame(6, $main->groups()->withCount('groupRegistrations')->get()->sum('group_registrations_count'));
        $this->assertFalse($main->registrations()->whereKey($ids[1])->exists());
        $this->assertSame(2, DB::table('draw_audit_logs')->where('action', 'qualification_confirmed')->count());
        app(RoundRobinPlayoffScheduleService::class)->resolveFromStandings($main->fresh(), []);
        $this->assertSame($fixture->registration1_id, $pending->fresh()->registration2_id);
        $this->assertTrue(app(DrawWorkflow::class)->forDraw($main->fresh())['playersReady']);
        $page = $this->get(route('backend.draw.roundrobin.show', $main))->assertOk();
        if (getenv('QUALIFICATION_QA_EXPORT')) file_put_contents(storage_path('app/qualification-confirmed.html'), $page->getContent());
    }

    public function test_historical_registration_aliases_do_not_block_the_valid_linked_source_winner(): void
    {
        [$source, $main] = $this->programme();
        $fixture = $this->score($source);
        $winner = Registration::findOrFail($fixture->registration1_id);
        $historical = Registration::factory()->create();
        $historical->players()->attach($winner->players()->sole());
        $sourceRoster = $source->registrations()->reorder()->pluck('registrations.id')->sort()->values()->all();
        $playerLinks = DB::table('player_registrations')->orderBy('registration_id')->orderBy('player_id')->get()->all();
        $entries = DB::table('category_event_registrations')->orderBy('id')->get()->all();
        $service = app(QualificationDrawService::class);
        $review = $service->review($main);

        $this->post(route('draw.qualification.confirm', $main), ['revision' => $review['revision'], 'confirm_qualification' => 1])
            ->assertSessionHasNoErrors()->assertRedirect(route('backend.draw.roundrobin.show', $main));
        $this->post(route('draw.qualification.confirm', $source), ['revision' => $review['revision'], 'confirm_qualification' => 1])
            ->assertRedirect(route('backend.draw.roundrobin.show', $main));

        $link = QualificationDrawService::metadata($main->fresh());
        $this->assertSame('confirmed', $link['state']);
        $this->assertSame((int) $winner->id, $link['winner_registration_id']);
        $this->assertSame($sourceRoster, $source->registrations()->reorder()->pluck('registrations.id')->sort()->values()->all());
        $this->assertSame(2, $main->drawFixtures()->whereIn('id', $link['pending_fixture_ids'])->where('registration2_id', $winner->id)->count());
        $this->assertFalse($main->registrations()->whereKey($historical->id)->exists());
        $this->assertEquals($playerLinks, DB::table('player_registrations')->orderBy('registration_id')->orderBy('player_id')->get()->all());
        $this->assertEquals($entries, DB::table('category_event_registrations')->orderBy('id')->get()->all());
        $this->assertSame(2, DB::table('draw_audit_logs')->where('action', 'qualification_confirmed')->count());
    }

    public function test_a_real_sibling_draw_with_the_same_qualifier_registration_still_blocks_confirmation(): void
    {
        $this->assertSiblingQualifierConflict(false);
    }

    public function test_a_real_sibling_draw_with_a_historical_player_alias_still_blocks_confirmation(): void
    {
        $this->assertSiblingQualifierConflict(true);
    }

    private function assertSiblingQualifierConflict(bool $historicalAlias): void
    {
        [$source, $main] = $this->programme();
        $fixture = $this->score($source);
        $winner = Registration::findOrFail($fixture->registration1_id);
        $registration = $winner;
        if ($historicalAlias) {
            $registration = Registration::factory()->create();
            $registration->players()->attach($winner->players()->sole());
        }
        $sibling = Draw::factory()->create(['event_id' => $main->event_id, 'category_event_id' => $main->category_event_id]);
        $sibling->registrations()->attach($registration);
        $service = app(QualificationDrawService::class);
        $review = $service->review($main);
        $data = ['revision' => $review['revision'], 'confirm_qualification' => 1];
        $this->post(route('draw.qualification.confirm', $main), $data)
            ->assertRedirect(route('draw.qualification.review', $main))->assertSessionHasErrors('qualification');
        $this->get(route('draw.qualification.review', $main))->assertOk()->assertSee('The qualifier is already assigned to another draw.');
        $this->postJson(route('draw.qualification.confirm', $main), $data)->assertConflict()
            ->assertJsonPath('message', 'The qualifier is already assigned to another draw.');
        $this->assertSame('pending', QualificationDrawService::metadata($main->fresh())['state']);
        $this->assertFalse($main->registrations()->whereKey($winner->id)->exists());
        $this->assertTrue($source->registrations()->whereKey($winner->id)->exists());
        $this->assertTrue($sibling->registrations()->whereKey($registration->id)->exists());
        $this->assertSame(0, DB::table('draw_audit_logs')->where('action', 'qualification_confirmed')->count());
    }

    public function test_pending_scores_are_rejected_and_confirmed_source_scores_are_frozen(): void
    {
        [$source, $main] = $this->programme();
        try { DrawGuard::requireScoreable($main->drawFixtures()->first()); $this->fail('Pending main score was allowed.'); }
        catch (\Symfony\Component\HttpKernel\Exception\HttpException $exception) { $this->assertStringContainsString('Confirm the qualification', $exception->getMessage()); }
        $fixture = $this->score($source);
        $service = app(QualificationDrawService::class);
        $service->confirm($source, $service->review($source)['revision']);
        $this->expectException(\Symfony\Component\HttpKernel\Exception\HttpException::class);
        DrawGuard::requireScoreable($fixture->fresh());
    }

    public function test_setup_rejects_duplicate_foreign_and_stale_entry_selections_without_partial_creation(): void
    {
        [$draw, $input] = $this->draft();
        $bad = $input; $bad['group_b'][0] = $bad['qualifiers'][0];
        $this->postJson(route('draw.qualification.store', $draw), $bad)->assertUnprocessable();
        $bad = $input; $bad['group_b'][0] = Registration::factory()->create()->id;
        $this->postJson(route('draw.qualification.store', $draw), $bad)->assertUnprocessable();
        $bad = $input; $bad['revision'] = str_repeat('0', 64);
        $this->postJson(route('draw.qualification.store', $draw), $bad)->assertConflict();
        $this->assertDatabaseCount('draws', 1);
        $this->assertDatabaseCount('fixtures', 0);
    }

    public function test_unauthorized_setup_and_confirmation_are_rejected(): void
    {
        [$source, $main] = $this->programme();
        $this->score($source);
        $revision = app(QualificationDrawService::class)->review($source)['revision'];
        $this->actingAs(User::factory()->create()->assignRole('admin'));
        $this->postJson(route('draw.qualification.confirm', $source), ['revision' => $revision, 'confirm_qualification' => 1])->assertForbidden();
        $this->get(route('draw.qualification.setup', $main))->assertForbidden();
        $this->assertSame('pending', QualificationDrawService::metadata($main->fresh())['state']);
    }

    public function test_reserved_source_participants_are_known_for_conflicts_and_foreign_sources_are_rejected(): void
    {
        [$source, $main, $ids] = $this->programme();
        $pending = $main->drawFixtures()->whereNotNull('registration2_source_group_id')->first();
        $possible = ScheduleAvailability::legacyParticipants(collect([$pending->id => $pending]));
        $this->assertEqualsCanonicalizing([$pending->registration1_id, ...array_slice($ids, 0, 2)], $possible[$pending->id]);
        $pending->registration2_source_group_id = Draw::factory()->create()->groups()->create(['name' => 'Foreign'])->id;
        $this->assertNull(QualificationDrawService::sourceFor($pending, 2));
    }

    public function test_linked_draw_reset_and_generic_group_changes_are_rejected(): void
    {
        [$source, $main] = $this->programme();
        $this->postJson(route('draw.setup.store', $source), ['workflow' => 'round_robin'])->assertConflict();
        $this->expectException(\Symfony\Component\HttpKernel\Exception\HttpException::class);
        app(DrawFormatResetService::class)->reset($main);
    }

    public function test_stale_review_and_withdrawn_qualifier_do_not_transfer(): void
    {
        [$source, $main] = $this->programme();
        $fixture = $this->score($source);
        $service = app(QualificationDrawService::class);
        $review = $service->review($source);
        $this->postJson(route('draw.qualification.confirm', $source), ['revision' => str_repeat('0', 64), 'confirm_qualification' => 1])->assertConflict();
        DB::table('category_event_registrations')->where('category_event_id', $source->category_event_id)->where('registration_id', $fixture->registration1_id)->update(['withdrawn_at' => now(), 'status' => 'withdrawn']);
        $this->postJson(route('draw.qualification.confirm', $source), ['revision' => $review['revision'], 'confirm_qualification' => 1])->assertConflict();
        $this->assertSame('pending', QualificationDrawService::metadata($main->fresh())['state']);
        $this->assertSame(5, $main->registrations()->count());
    }

    public function test_main_draw_completes_through_normal_crossovers_and_all_six_positions(): void
    {
        [$source, $main] = $this->programme();
        $this->score($source);
        $qualification = app(QualificationDrawService::class);
        $qualification->confirm($source, $qualification->review($source)['revision']);
        $original = $main->drawFixtures()->orderBy('id')->pluck('id')->all();
        foreach ($main->drawFixtures()->where('stage', 'RR')->get() as $fixture) {
            $homeWins = (int) $fixture->registration1_id < (int) $fixture->registration2_id;
            app(\App\Services\DrawService::class)->saveScore($fixture, [$homeWins ? [3, 1] : [1, 3]]);
        }
        $review = $this->getJson(route('backend.draw.progress-review', $main))->assertOk()->json('review');
        $this->postJson(route('backend.draw.progress', $main), ['confirmed_group_ids' => collect($review['groups'])->pluck('id')->all(),
            'standings_snapshot' => $review['snapshot']])->assertOk();
        $this->assertSame($original, $main->drawFixtures()->orderBy('id')->pluck('id')->all());
        $semis = $main->drawFixtures()->where('stage', 'MAIN')->where('round', 1)->orderBy('match_nr')->get();
        $this->assertCount(2, $semis);
        foreach ($semis as $semi) {
            $firstGroup = $main->groups()->whereHas('groupRegistrations', fn ($q) => $q->where('registration_id', $semi->registration1_id))->value('id');
            $secondGroup = $main->groups()->whereHas('groupRegistrations', fn ($q) => $q->where('registration_id', $semi->registration2_id))->value('id');
            $this->assertNotSame($firstGroup, $secondGroup);
        }
        for ($iteration = 0; $iteration < 5; $iteration++) {
            $fixture = $main->drawFixtures()->where('stage', '!=', 'RR')->whereNull('winner_registration')
                ->whereNotNull('registration1_id')->whereNotNull('registration2_id')->orderBy('round')->orderBy('match_nr')->firstOrFail();
            app(\App\Services\DrawService::class)->saveBracketScore($fixture, [[3, 1]]);
        }
        $positions = app(\App\Services\Draw\DrawFinalPlacementService::class)->forDraw($main->fresh())->sortBy('position')->values();
        $this->assertCount(6, $positions);
        $this->assertEquals(range(1, 6), $positions->pluck('position')->all());
        $this->assertCount(6, $positions->pluck('registration_id')->unique());
        $this->assertTrue($positions->every(fn ($row) => $row['status'] === 'resolved'));
    }

    public function test_main_only_scheduler_honours_saved_qualifier_time_and_rest(): void
    {
        [$source, $main] = $this->programme();
        $venue = Venue::forceCreate(['name' => 'Example four courts']);
        $event = $main->event;
        $event->update(['start_date' => '2026-11-30', 'end_date' => '2026-12-01']);
        $event->venues()->attach($venue->id, ['num_courts' => 4]);
        $source->venues()->attach($venue->id, ['num_courts' => 4]);
        $main->venues()->attach($venue->id, ['num_courts' => 4]);
        OrderOfPlay::create(['draw_id' => $source->id, 'fixture_id' => $source->drawFixtures()->sole()->id, 'venue_id' => $venue->id,
            'court' => '1', 'time' => '2026-12-01 09:00:00', 'duration_minutes' => 30, 'gap_minutes' => 0]);
        $options = ['draw_ids' => [$main->id], 'venue_ids' => [$venue->id], 'start' => '2026-12-01 08:00:00', 'end' => '2026-12-01 20:00:00',
            'duration' => 30, 'court_gap' => 0, 'player_rest' => 15];
        $service = app(\App\Services\Scheduling\EventVenueScheduleService::class);
        $preview = $service->preview($event->fresh(), $options);
        $this->assertSame([], $preview['unscheduled']);
        $this->assertCount(11, $preview['matches']);
        $this->assertGreaterThanOrEqual('2026-12-01 09:45:00', collect($preview['matches'])->min('scheduled_at'));
        $this->assertSame(11, $service->apply($event->fresh(), $options, $preview['revision'])['count']);
        $this->assertSame(12, OrderOfPlay::count());
    }

    public function test_confirmed_source_result_cannot_be_deleted_through_score_route(): void
    {
        [$source, $main] = $this->programme();
        $fixture = $this->score($source);
        $service = app(QualificationDrawService::class);
        $service->confirm($source, $service->review($source)['revision']);
        $fixture->refresh();
        $before = $fixture->fixtureResults()->get()->toJson();
        $ids = $main->drawFixtures()->orderBy('id')->get(['id', 'registration1_id', 'registration2_id'])->toJson();
        $revision = app(\App\Services\Draw\IndividualScoreRevision::class)->forFixture($fixture);
        $this->deleteJson(route('backend.roundrobin.score.delete', $fixture), ['score_revision' => $revision])->assertConflict();
        $this->postJson(route('backend.roundrobin.score.store', $fixture), ['score_revision' => $revision, 'sets' => ['1-3']])->assertConflict();
        $this->assertSame($before, $fixture->fixtureResults()->get()->toJson());
        $this->assertSame($ids, $main->drawFixtures()->orderBy('id')->get(['id', 'registration1_id', 'registration2_id'])->toJson());
    }

    public function test_alias_and_foreign_category_entries_cannot_create_a_programme(): void
    {
        [$draw, $input, $ids] = $this->draft();
        $foreignCategory = CategoryEvent::factory()->create(['event_id' => Event::factory()->create()->id]);
        $foreign = Registration::factory()->create();
        $foreign->players()->attach(Player::factory()->create());
        $foreign->categoryEvents()->attach($foreignCategory->id, ['payment_status_id' => 1, 'status' => 'registered']);
        $bad = $input; $bad['group_a'][0] = $foreign->id;
        $this->postJson(route('draw.qualification.store', $draw), $bad)->assertUnprocessable();
        Registration::find($ids[6])->players()->sync(Registration::find($ids[0])->players()->pluck('players.id')->all());
        $this->postJson(route('draw.qualification.store', $draw), $input)->assertUnprocessable();
        $this->assertDatabaseCount('draws', 1);
        $this->assertDatabaseCount('fixtures', 0);
    }

    public function test_stage_specific_scoring_uses_distinct_qualification_main_and_playoff_rules(): void
    {
        [$source, $input] = $this->draft();
        $input['score_format'] = TennisScoreFormat::BEST_OF_3_START_2_MATCH_TIEBREAK;
        $input['main_score_format'] = TennisScoreFormat::BEST_OF_3_MATCH_TIEBREAK;
        $input['playoff_score_format'] = TennisScoreFormat::BEST_OF_3_MATCH_TIEBREAK;
        $main = app(QualificationDrawService::class)->create($source, $input);
        $qualifier = $source->drawFixtures()->sole();
        $mainFixture = $main->drawFixtures()->where('stage', 'RR')->whereNotNull('registration2_id')->firstOrFail();
        $playoff = $main->drawFixtures()->where('stage', '!=', 'RR')->firstOrFail();
        $validator = app(\App\Domain\Draws\Services\ScoreValidationService::class);
        $qualificationSets = [[6, 2], [2, 6], [10, 7]];
        $mainSets = [[6, 0], [0, 6], [10, 7]];
        $this->assertSame(TennisScoreFormat::BEST_OF_3_START_2_MATCH_TIEBREAK, $source->fresh()->settings->score_format);
        $this->assertSame(TennisScoreFormat::BEST_OF_3_MATCH_TIEBREAK, $main->settings->score_format);
        $this->assertSame(TennisScoreFormat::BEST_OF_3_MATCH_TIEBREAK, $main->settings->scoreFormatForStage($playoff->stage));
        $this->assertTrue($validator->validate($qualifier, $qualificationSets)['valid']);
        $this->assertFalse($validator->validate($qualifier, $mainSets)['valid']);
        $this->assertTrue($validator->validate($mainFixture, $mainSets)['valid']);
        $this->assertTrue($validator->validate($playoff, $mainSets)['valid']);
        $outcomes = app(\App\Services\IndividualMatchOutcomeService::class);
        $this->assertSame((int) $qualifier->registration1_id, $outcomes->winnerFromSets($qualifier, $qualificationSets));
        $this->assertSame((int) $mainFixture->registration1_id, $outcomes->winnerFromSets($mainFixture, $mainSets));
        $this->assertFalse($validator->validate($mainFixture, [[6, 0], [0, 6], [8, 7]])['valid']);
    }

    public function test_stage_specific_presets_validate_and_main_set_count_follows_its_own_preset(): void
    {
        [$draw, $input] = $this->draft();
        $bad = $input + ['main_score_format' => 'unknown'];
        $this->postJson(route('draw.qualification.store', $draw), $bad)->assertUnprocessable();
        $bad = $input + ['playoff_score_format' => 'unknown'];
        $this->postJson(route('draw.qualification.store', $draw), $bad)->assertUnprocessable();
        $this->assertDatabaseCount('draws', 1);
        $this->assertDatabaseCount('fixtures', 0);
        $input['score_format'] = TennisScoreFormat::BEST_OF_3_START_2_MATCH_TIEBREAK;
        $input['main_score_format'] = TennisScoreFormat::ONE_FULL_SET;
        $input['playoff_score_format'] = TennisScoreFormat::BEST_OF_3_MATCH_TIEBREAK;
        $main = app(QualificationDrawService::class)->create($draw, $input);
        $this->assertSame(3, $draw->fresh()->settings->num_sets);
        $this->assertSame(1, $main->settings->num_sets);
        $this->assertSame(3, $main->settings->numSetsForStage('MAIN'));
        $this->get(route('draw.qualification.review', $main))->assertOk();
    }
}
