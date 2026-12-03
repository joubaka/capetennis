<?php

namespace Tests\Feature\Draw;

use App\Models\{CategoryEvent, CategoryEventRegistration, Draw, Event, EventType, Fixture, OrderOfPlay, Player, Registration, User, Venue};
use App\Services\Draw\{DrawFinalPlacementService, IndividualScoreRevision, PositionChallengeService, StandardBracketPresentation};
use App\Services\{DrawService, DynamicBracketEngine};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\{Bus, DB, Http, Mail, Notification, Queue};
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class PositionChallengeTest extends TestCase
{
    use RefreshDatabase;

    private function scenario(string $format = 'one_full_set'): array
    {
        Mail::fake(); Notification::fake(); Queue::fake(); Bus::fake(); Http::preventStrayRequests();
        config(['capetennis_engine.mode' => 'canonical']);
        $type = DB::table('eventtypes')->insertGetId(['name' => 'Fictional individual', 'type' => EventType::INDIVIDUAL]);
        $event = Event::factory()->create(['eventType' => $type, 'result_notifications_enabled' => false]);
        $category = CategoryEvent::factory()->create(['event_id' => $event->id]);
        $draw = Draw::factory()->create(['event_id' => $event->id, 'category_event_id' => $category->id,
            'published' => true, 'oop_published' => true, 'locked' => false]);
        $draw->settings()->create(['workflow' => 'round_robin_playoffs', 'score_format' => $format, 'playoff_score_format' => $format,
            'num_sets' => $format === 'one_full_set' ? 1 : 3, 'playoff_config' => [
                ['slug' => 'main', 'name' => 'Positions 1–4', 'size' => 4, 'positions' => [1, 2], 'enabled' => true],
                ['slug' => 'plate', 'name' => 'Positions 5–6', 'size' => 2, 'positions' => [3], 'enabled' => true],
            ]]);
        $regs = collect();
        foreach (['A', 'B'] as $name) {
            $group = $draw->groups()->create(['name' => $name]);
            for ($i = 1; $i <= 3; $i++) {
                $reg = Registration::factory()->create();
                $reg->players()->attach(Player::factory()->create(['name' => 'Fictional '.$name.$i])->id);
                CategoryEventRegistration::factory()->create(['category_event_id' => $category->id, 'registration_id' => $reg->id,
                    'payment_status_id' => 1, 'withdrawn_at' => null, 'status' => 'active']);
                $group->registrations()->attach($reg->id, ['seed' => $i]);
                $regs->push($reg);
            }
            $members = $regs->slice($name === 'A' ? 0 : 3)->values();
            foreach ([[0, 1], [0, 2], [1, 2]] as [$a, $b]) {
                $f = Fixture::factory()->create(['draw_id' => $draw->id, 'draw_group_id' => $group->id, 'stage' => 'RR',
                    'registration1_id' => $members[$a]->id, 'registration2_id' => $members[$b]->id,
                    'winner_registration' => $members[$a]->id, 'match_status' => 1]);
                $this->record($f, [[6, 2]], $members[$a]->id);
            }
        }
        $final = Fixture::factory()->create(['draw_id' => $draw->id, 'stage' => 'MAIN', 'round' => 2, 'match_nr' => 1002,
            'position' => 1, 'playoff_type' => null, 'registration1_id' => null, 'registration2_id' => null, 'winner_registration' => null, 'match_status' => 0]);
        $third = Fixture::factory()->create(['draw_id' => $draw->id, 'stage' => 'MAIN', 'round' => 2, 'match_nr' => 1003,
            'position' => 3, 'playoff_type' => '3rd/4th', 'registration1_id' => null, 'registration2_id' => null, 'winner_registration' => null, 'match_status' => 0]);
        $semis = collect([[0, 4], [3, 1]])->map(fn ($pair, $index) => Fixture::factory()->create(['draw_id' => $draw->id,
            'stage' => 'MAIN', 'round' => 1, 'match_nr' => 1000 + $index, 'position' => null, 'playoff_type' => null,
            'registration1_id' => $regs[$pair[0]]->id, 'registration2_id' => $regs[$pair[1]]->id, 'winner_registration' => null, 'match_status' => 0,
            'parent_fixture_id' => $final->id, 'loser_parent_fixture_id' => $third->id, 'feeder_slot' => $index + 1, 'loser_feeder_slot' => $index + 1]));
        $fifth = Fixture::factory()->create(['draw_id' => $draw->id, 'stage' => 'PLATE', 'round' => 1, 'match_nr' => 2000,
            'position' => 5, 'playoff_type' => null, 'registration1_id' => $regs[2]->id, 'registration2_id' => $regs[5]->id,
            'winner_registration' => null, 'match_status' => 0]);
        Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);
        $actor = User::factory()->create()->assignRole('admin');
        DB::table('event_admins')->insert(['event_id' => $event->id, 'user_id' => $actor->id]);
        $this->actingAs($actor);
        return [$draw->fresh(), $regs, $semis, $final, $third, $fifth, $actor];
    }

    private function record(Fixture $fixture, array $sets, ?int $winner): void
    {
        $fixture->fixtureResults()->delete();
        foreach ($sets as $index => [$one, $two]) $fixture->fixtureResults()->create(['set_nr' => $index + 1,
            'registration1_score' => $one, 'registration2_score' => $two,
            'winner_registration' => $one > $two ? $fixture->registration1_id : $fixture->registration2_id,
            'loser_registration' => $one > $two ? $fixture->registration2_id : $fixture->registration1_id]);
        $fixture->update(['winner_registration' => $winner, 'match_status' => $winner ? 1 : 2]);
    }

    private function append(Draw $draw, array $pairs = [2, 4], ?string $revision = null)
    {
        return $this->postJson(route('draw.position-challenges.append', $draw), ['challenge_pairs' => $pairs,
            'revision' => $revision ?? app(PositionChallengeService::class)->revision($draw->fresh())]);
    }

    private function score(Fixture $fixture, array $sets = ['6-2'])
    {
        return $this->postJson(route('backend.roundrobin.score.store', $fixture), ['sets' => $sets,
            'score_revision' => app(IndividualScoreRevision::class)->forFixture($fixture->fresh())]);
    }

    public function test_append_preserves_scores_bookings_publication_and_retry_and_pending_gets_are_read_only(): void
    {
        [$draw, , , , , $fifth] = $this->scenario();
        $this->score($fifth)->assertOk();
        $venue = Venue::forceCreate(['name' => 'Fictional courts']);
        OrderOfPlay::create(['fixture_id' => $fifth->id, 'draw_id' => $draw->id, 'venue_id' => $venue->id, 'court' => '1', 'time' => '2026-12-02 09:00:00']);
        DB::table('published_schedule_assignments')->insert(['event_id' => $draw->event_id, 'draw_id' => $draw->id,
            'fixture_kind' => 'individual', 'fixture_id' => $fifth->id, 'venue_id' => $venue->id, 'court' => '1', 'scheduled_at' => '2026-12-02 09:00:00', 'published_at' => now()]);
        $before = [DB::table('fixture_results')->get()->toJson(), DB::table('order_of_plays')->get()->toJson(), DB::table('published_schedule_assignments')->get()->toJson()];
        $payloadRevision = app(PositionChallengeService::class)->revision($draw->fresh());
        $this->append($draw, [2, 4], $payloadRevision)->assertOk()->assertJsonPath('appended', 2);
        $this->append($draw, [2, 4], $payloadRevision)->assertOk()->assertJsonPath('appended', 0);
        $this->assertSame(13, $draw->drawFixtures()->count());
        $this->assertTrue((bool) $draw->fresh()->published); $this->assertTrue((bool) $draw->fresh()->oop_published);
        $this->assertSame($before, [DB::table('fixture_results')->get()->toJson(), DB::table('order_of_plays')->get()->toJson(), DB::table('published_schedule_assignments')->get()->toJson()]);
        $pc = $draw->drawFixtures()->where('stage', 'PC4')->firstOrFail();
        $this->assertNull($pc->registration1_id); $this->assertSame($fifth->registration1_id, $pc->registration2_id);
        $this->assertNull($pc->winner_registration); $this->assertSame(0, (int) $pc->match_status);
        $snapshot = DB::table('fixtures')->where('draw_id', $draw->id)->get()->toJson();
        $brackets = app(DynamicBracketEngine::class, ['draw' => $draw->fresh()])->build()['brackets'];
        $pending = collect($brackets)->firstWhere('slug', 'PC2')['rounds'][1][0];
        $this->assertSame('L1002', $pending['feederLabel1']);
        $this->assertSame('W1003', $pending['feederLabel2']);
        $this->get(route('public.roundrobin.main-bracket', $draw))->assertOk()->assertSee('Challenge 2 v 3')->assertSee('Challenge 4 v 5')
            ->assertSee('Loser of Match 1002')->assertSee('Winner of Match 1003');
        $this->get(route('backend.draw.roundrobin.show', $draw))->assertOk()->assertSee('Add selected challenges');
        $this->assertSame($snapshot, DB::table('fixtures')->where('draw_id', $draw->id)->get()->toJson());
        $this->score($pc)->assertConflict();
    }

    public function test_real_challenges_ignore_rr_meetings_and_update_exact_final_positions(): void
    {
        [$draw, $regs, $semis, $final, $third, $fifth] = $this->scenario();
        $this->append($draw)->assertOk();
        foreach ($semis as $semi) $this->score($semi)->assertOk();
        $this->score($fifth)->assertOk(); $this->score($final)->assertOk(); $this->score($third)->assertOk();
        $pc2 = $draw->drawFixtures()->where('stage', 'PC2')->firstOrFail(); $pc4 = $draw->drawFixtures()->where('stage', 'PC4')->firstOrFail();
        $this->assertSame([$regs[3]->id, $regs[4]->id], [$pc2->registration1_id, $pc2->registration2_id]);
        $this->assertSame([$regs[1]->id, $regs[2]->id], [$pc4->registration1_id, $pc4->registration2_id]);
        $this->assertFalse(PositionChallengeService::skipped($pc2)); $this->assertFalse(PositionChallengeService::skipped($pc4));
        $positions = app(DrawFinalPlacementService::class)->forDraw($draw->fresh())->keyBy('position');
        foreach ([2, 3, 4, 5] as $position) $this->assertSame('awaiting', $positions[$position]['status']);
        $this->score($pc2, ['2-6'])->assertOk(); $this->score($pc4, ['2-6'])->assertOk();
        $positions = app(DrawFinalPlacementService::class)->forDraw($draw->fresh())->keyBy('position');
        $this->assertSame([$regs[0]->id, $regs[4]->id, $regs[3]->id, $regs[2]->id, $regs[1]->id, $regs[5]->id], $positions->pluck('registration_id')->all());
        $this->assertSame(13, DB::table('fixture_results')->count());
        $this->score($semis[0], ['2-6'])->assertConflict();
        $this->deleteJson(route('backend.roundrobin.score.delete', $semis[0]), ['score_revision' => app(IndividualScoreRevision::class)->forFixture($semis[0]->fresh())])->assertStatus(403);
    }

    public function test_prior_playoff_skips_without_duplicate_result_and_validates_reference(): void
    {
        [$draw, $regs, $semis, $final, $third, $fifth] = $this->scenario();
        foreach ($semis as $semi) $this->score($semi)->assertOk();
        $this->score($final, ['2-6'])->assertOk(); $this->score($third)->assertOk(); $this->score($fifth)->assertOk();
        $count = DB::table('fixture_results')->count();
        $this->append($draw)->assertOk();
        $pc2 = $draw->drawFixtures()->where('stage', 'PC2')->firstOrFail();
        $this->assertTrue(PositionChallengeService::skipped($pc2)); $this->assertNull($pc2->winner_registration);
        $this->assertSame($count, DB::table('fixture_results')->count());
        $positions = app(DrawFinalPlacementService::class)->forDraw($draw->fresh())->keyBy('position');
        $this->assertSame($regs[0]->id, $positions[2]['registration_id']); $this->assertSame($regs[4]->id, $positions[3]['registration_id']);
        $snapshot = DB::table('fixtures')->where('draw_id', $draw->id)->get()->toJson();
        $response = $this->get(route('public.roundrobin.main-bracket', $draw))->assertOk()->assertSee('Not played \u00b7 earlier playoff stands', false);
        preg_match('/data-interpro-payload>(.*?)<\/script>/s', $response->getContent(), $payload);
        $challenge = collect(json_decode($payload[1], true)['matches'])->firstWhere('stage', 'PC2');
        $this->assertSame($positions[2]['registration_id'], $challenge['retained_position_registration_id']);
        $this->assertNull($challenge['winner']);
        $this->assertSame([], $challenge['sets']);
        $this->assertFalse($challenge['can_score']);
        $response->assertSeeInOrder(['Final positions', $positions[1]['name'], $positions[2]['name'], $positions[3]['name']]);
        $data = app(DynamicBracketEngine::class, ['draw' => $draw->fresh()])->build();
        $blank = app(StandardBracketPresentation::class)->project($draw->fresh(), $data, true);
        foreach ($blank['matches'] as $match) {
            $this->assertNull($match['retained_position_registration_id']);
            $this->assertSame([null, null], $match['players']);
        }
        $this->assertSame($snapshot, DB::table('fixtures')->where('draw_id', $draw->id)->get()->toJson());
        $this->assertSame($count, DB::table('fixture_results')->count());
        $this->score($pc2)->assertConflict();
        $config = $draw->fresh()->settings->playoff_config;
        $config[0][PositionChallengeService::KEY][2]['skipped_source_id'] = $draw->drawFixtures()->where('stage', 'RR')->value('id');
        $draw->settings()->update(['playoff_config' => $config]);
        $this->assertFalse(PositionChallengeService::skipped($pc2->fresh()));
        $this->score($pc2)->assertConflict();
        $this->assertSame('awaiting', app(DrawFinalPlacementService::class)->forDraw($draw->fresh())->keyBy('position')[2]['status']);
        $invalid = app(StandardBracketPresentation::class)->project($draw->fresh(), app(DynamicBracketEngine::class, ['draw' => $draw->fresh()])->build());
        $this->assertNull(collect($invalid['matches'])->firstWhere('stage', 'PC2')['retained_position_registration_id']);
    }

    public function test_terminal_winner_correction_refreshes_only_its_pending_challenge_and_rechecks_prior_playoff(): void
    {
        [$draw, $regs, $semis, $final, $third, $fifth] = $this->scenario();
        foreach ($semis as $semi) $this->score($semi)->assertOk();
        $this->score($final)->assertOk(); $this->score($third)->assertOk(); $this->score($fifth)->assertOk();
        $this->append($draw)->assertOk();
        $pc4 = $draw->drawFixtures()->where('stage', 'PC4')->firstOrFail();
        $pc2 = $draw->drawFixtures()->where('stage', 'PC2')->firstOrFail();
        $this->score($pc4)->assertOk();
        $untouched = [$pc4->fresh()->getAttributes(), $pc4->fixtureResults()->get()->toArray()];
        $count = DB::table('fixture_results')->count();
        $stale = app(IndividualScoreRevision::class)->forFixture($pc2->fresh());

        $this->score($final, ['2-6'])->assertOk();

        $this->assertSame($regs[3]->id, $final->fresh()->winner_registration);
        $this->assertSame([$regs[0]->id, $regs[4]->id], [$pc2->fresh()->registration1_id, $pc2->fresh()->registration2_id]);
        $this->assertTrue(PositionChallengeService::skipped($pc2->fresh()));
        $this->assertSame($count, DB::table('fixture_results')->count());
        $this->assertSame(0, $pc2->fixtureResults()->count());
        $this->assertSame(13, $draw->drawFixtures()->count());
        $this->assertSame($untouched, [$pc4->fresh()->getAttributes(), $pc4->fixtureResults()->get()->toArray()]);
        $this->assertTrue((bool) $draw->fresh()->published);
        $positions = app(DrawFinalPlacementService::class)->forDraw($draw->fresh())->keyBy('position');
        $this->assertSame([$regs[3]->id, $regs[0]->id, $regs[4]->id], $positions->take(3)->pluck('registration_id')->all());
        $this->postJson(route('backend.roundrobin.score.store', $pc2), ['sets' => ['6-2'], 'score_revision' => $stale])->assertConflict();
        $this->assertDatabaseHas('draw_audit_logs', ['draw_id' => $draw->id, 'fixture_id' => $final->id, 'action' => 'bracket_score_corrected']);
        $audit = \App\Models\DrawAuditLog::where('fixture_id', $final->id)->where('action', 'bracket_score_corrected')->latest('id')->firstOrFail();
        $this->assertEquals([[6, 2]], $audit->payload['previous_sets']);
        $this->assertEquals([[2, 6]], $audit->payload['sets']);
    }

    public function test_terminal_correction_preserves_protected_challenges_and_authorization(): void
    {
        [$draw, , $semis, $final, $third, $fifth, $actor] = $this->scenario();
        foreach ($semis as $semi) $this->score($semi)->assertOk();
        $this->score($final)->assertOk(); $this->score($third)->assertOk(); $this->score($fifth)->assertOk();
        $this->append($draw)->assertOk();
        $pc2 = $draw->drawFixtures()->where('stage', 'PC2')->firstOrFail();
        $before = [$final->fresh()->getAttributes(), $final->fixtureResults()->get()->toArray()];
        $foreign = User::factory()->create()->assignRole('admin');
        $this->actingAs($foreign); $this->score($final, ['2-6'])->assertForbidden(); $this->actingAs($actor);
        $this->postJson(route('backend.roundrobin.score.store', $final), ['sets' => ['2-6'], 'score_revision' => str_repeat('0', 64)])->assertConflict();
        $pc2->update(['match_status' => 2]);
        $this->score($final, ['2-6'])->assertConflict();
        $pc2->update(['match_status' => 0]);
        $venue = Venue::forceCreate(['name' => 'Fictional booked challenge']);
        OrderOfPlay::create(['fixture_id' => $pc2->id, 'draw_id' => $draw->id, 'venue_id' => $venue->id, 'court' => '1', 'time' => '2026-12-02 09:00:00']);
        $this->score($final, ['2-6'])->assertConflict();
        $pc2->orderOfPlay()->delete();
        $this->score($pc2)->assertOk();
        $this->score($final, ['2-6'])->assertConflict();
        $this->score($draw->drawFixtures()->where('stage', 'RR')->first(), ['2-6'])->assertConflict();
        $this->assertSame($before, [$final->fresh()->getAttributes(), $final->fixtureResults()->get()->toArray()]);
    }

    public function test_partial_source_can_finish_after_append_and_concurrent_append_invalidates_score_form(): void
    {
        [$draw, , $semis] = $this->scenario('best_of_3_match_tiebreak');
        $this->record($semis[0], [[6, 2]], null);
        $this->assertNull($semis[0]->fresh()->winner_registration);
        $revision = app(IndividualScoreRevision::class)->forFixture($semis[0]->fresh());
        $this->append($draw)->assertOk();
        $this->postJson(route('backend.roundrobin.score.store', $semis[0]), ['sets' => ['6-2', '6-2'], 'score_revision' => $revision])->assertConflict();
        $this->score($semis[0], ['6-2', '6-2'])->assertOk();
        $this->assertSame($semis[0]->registration1_id, $semis[0]->fresh()->winner_registration);
    }

    public function test_authorization_locked_super_user_stale_revision_and_route_collision_are_atomic(): void
    {
        [$draw, , , , , , $actor] = $this->scenario();
        $foreign = User::factory()->create()->assignRole('admin'); $this->actingAs($foreign);
        $this->append($draw)->assertForbidden();
        $this->actingAs($actor);
        $this->append($draw, [2, 4], str_repeat('0', 64))->assertConflict();
        $this->assertSame(11, $draw->drawFixtures()->count());
        Role::firstOrCreate(['name' => 'super-user', 'guard_name' => 'web']); $actor->assignRole('super-user');
        $draw->update(['locked' => true]); $this->append($draw)->assertForbidden();
        $draw->update(['locked' => false]);
        $third = $draw->drawFixtures()->where('position', 3)->firstOrFail();
        $third->update(['parent_fixture_id' => $draw->drawFixtures()->where('stage', 'RR')->value('id')]);
        $before = DB::table('fixtures')->where('draw_id', $draw->id)->get()->toJson();
        $this->append($draw)->assertConflict();
        $this->assertSame($before, DB::table('fixtures')->where('draw_id', $draw->id)->get()->toJson());
        $this->assertEmpty(PositionChallengeService::metadata($draw->fresh()));
    }

    public function test_withdrawal_is_never_rehydrated_from_base_result_and_challenge_requires_review(): void
    {
        [$draw, $regs, $semis, $final, $third, $fifth, $actor] = $this->scenario();
        $this->score($fifth)->assertOk();
        $this->append($draw)->assertOk();
        $entry = CategoryEventRegistration::where('registration_id', $regs[2]->id)->firstOrFail();
        app(\App\Domain\Entries\Services\EntryService::class)->withdrawEntryAsAdmin($entry, $actor);
        foreach ($semis as $semi) $this->score($semi)->assertOk();
        $this->score($third)->assertOk();
        $pc4 = $draw->drawFixtures()->where('stage', 'PC4')->firstOrFail();
        $this->assertNull($pc4->registration2_id); $this->assertTrue(PositionChallengeService::blocked($pc4));
        $this->assertSame($regs[2]->id, $fifth->fresh()->winner_registration);
        $this->assertSame(1, $fifth->fixtureResults()->count());
        $this->score($pc4)->assertConflict();
        $this->get(route('public.roundrobin.main-bracket', $draw))->assertOk()->assertSee('Withdrawn player \u00b7 review required', false);
    }

    public function test_challenge_booking_requires_both_feeders_and_rest_and_skipped_snapshot_is_retained_but_hidden(): void
    {
        [$draw, , $semis, $final, $third] = $this->scenario();
        $this->append($draw)->assertOk();
        $pc = $draw->drawFixtures()->where('stage', 'PC2')->firstOrFail();
        $venue = Venue::forceCreate(['name' => 'Fictional challenge courts']);
        $draw->event->venues()->attach($venue->id, ['num_courts' => 3]);
        $draw->venues()->attach($venue->id, ['num_courts' => 3]);
        $url = route('backend.event-venue-schedule.manual-assignment', $draw->event);
        $assignment = ['fixture_id' => $pc->id, 'scheduled_at' => '2026-12-02 09:15:00',
            'venue_id' => $venue->id, 'court' => '3', 'duration' => 45, 'court_gap' => 0, 'player_rest' => 30];
        $this->postJson($url, $assignment)->assertUnprocessable();
        foreach ($semis as $index => $fixture) OrderOfPlay::create(['fixture_id' => $fixture->id,
            'draw_id' => $draw->id, 'venue_id' => $venue->id, 'court' => (string) ($index + 1),
            'time' => '2026-12-01 12:00:00', 'duration_minutes' => 45]);
        foreach ([$final, $third] as $index => $fixture) OrderOfPlay::create(['fixture_id' => $fixture->id,
            'draw_id' => $draw->id, 'venue_id' => $venue->id, 'court' => (string) ($index + 1),
            'time' => '2026-12-02 08:00:00', 'duration_minutes' => 45]);
        $this->postJson($url, array_replace($assignment, ['scheduled_at' => '2026-12-02 08:45:00']))->assertUnprocessable();
        $response = $this->postJson($url, $assignment);
        $this->assertSame(200, $response->status(), $response->getContent());
        DB::table('published_schedule_assignments')->insert(['event_id' => $draw->event_id, 'draw_id' => $draw->id,
            'fixture_kind' => 'individual', 'fixture_id' => $pc->id, 'venue_id' => $venue->id,
            'court' => '3', 'scheduled_at' => $assignment['scheduled_at'], 'published_at' => now()]);
        foreach ($semis as $semi) $this->score($semi)->assertOk();
        $this->score($final, ['2-6'])->assertOk();
        $this->score($third)->assertOk();
        $this->assertTrue(PositionChallengeService::skipped($pc->fresh()));
        $this->assertNull($pc->fresh()->orderOfPlay);
        $this->assertSame(1, DB::table('published_schedule_assignments')->where('fixture_id', $pc->id)->count());
        $this->assertFalse(app(\App\Services\Scheduling\SchedulePublicationService::class)
            ->publishedRows($draw->event->fresh(), drawId: $draw->id)->contains('fixture_id', $pc->id));
        $this->assertSame(0, $pc->fixtureResults()->count());
        $config = $draw->fresh()->settings->playoff_config;
        app(PositionChallengeService::class)->assertRetained($draw->fresh(), $config);
        unset($config[0][PositionChallengeService::KEY]);
        try {
            app(PositionChallengeService::class)->assertRetained($draw->fresh(), $config);
            $this->fail('General settings must retain challenge routes.');
        } catch (\Symfony\Component\HttpKernel\Exception\HttpExceptionInterface $exception) {
            $this->assertSame(422, $exception->getStatusCode());
        }
    }
}
