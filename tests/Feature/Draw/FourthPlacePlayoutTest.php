<?php

namespace Tests\Feature\Draw;

use App\Domain\Draws\Services\RoundRobinGenerationService;
use App\Models\{CategoryEvent, Draw, Event, Fixture, OrderOfPlay, Player, Registration, User, Venue};
use App\Services\Draw\{AlternateReplacementService, DrawFinalPlacementService, DrawFormatResetService, DrawResultOrderService, DrawWorkflow, FourthPlacePlayoutService, IndividualScoreRevision, InterproRoundRobinFormat, QualificationDrawService};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\{Bus, DB, Http, Mail, Notification, Queue};
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class FourthPlacePlayoutTest extends TestCase
{
    use RefreshDatabase;

    private function programme(int $fourths = 3): Draw
    {
        Mail::fake(); Notification::fake(); Queue::fake(); Bus::fake(); Http::preventStrayRequests();
        $event = Event::factory()->create(['name' => 'Fictional school trials', 'result_notifications_enabled' => false]);
        $category = CategoryEvent::factory()->create(['event_id' => $event->id]);
        $source = Draw::factory()->create(['event_id' => $event->id, 'category_event_id' => $category->id,
            'drawName' => 'Fictional girls qualifying draw', 'published' => 0, 'oop_published' => 0, 'locked' => 0]);
        $source->settings()->create(['workflow' => 'round_robin_playoffs', 'preset_key' => InterproRoundRobinFormat::PRESET,
            'playoff_config' => InterproRoundRobinFormat::configuration(), 'boxes' => 4, 'score_format' => 'one_set_to_6',
            'playoff_score_format' => 'one_set_to_6', 'num_sets' => 1]);
        $all = [];
        foreach (['A', 'B', 'C', 'D'] as $name) {
            $group = $source->groups()->create(['name' => $name]);
            $members = [];
            foreach (range(1, $name === 'B' && $fourths === 3 ? 3 : 4) as $seed) {
                $registration = Registration::factory()->create();
                $registration->players()->attach(Player::factory()->create(['name' => 'Fictional '.$name, 'surname' => 'Player '.$seed]));
                $registration->categoryEvents()->attach($category->id, ['status' => 'registered', 'payment_status_id' => 1]);
                $members[$registration->id] = ['seed' => $seed];
                $all[] = $registration->id;
            }
            $group->registrations()->sync($members);
        }
        $source->registrations()->sync($all);
        app(RoundRobinGenerationService::class)->generate($source);
        app(InterproRoundRobinFormat::class)->prepare($source->fresh());
        foreach ($source->drawFixtures()->where('stage', 'RR')->get() as $fixture) $this->record($fixture);
        app(InterproRoundRobinFormat::class)->resolve($source->fresh(), confirm: true);
        $source->update(['published' => 1]);
        Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);
        $admin = User::factory()->create()->assignRole('admin');
        DB::table('event_admins')->insert(['event_id' => $event->id, 'user_id' => $admin->id]);
        $this->actingAs($admin);
        return $source->fresh();
    }

    private function record(Fixture $fixture): void
    {
        $firstWins = $fixture->registration1_id < $fixture->registration2_id;
        $winner = $firstWins ? $fixture->registration1_id : $fixture->registration2_id;
        $fixture->fixtureResults()->create(['set_nr' => 1, 'registration1_score' => $firstWins ? 6 : 2,
            'registration2_score' => $firstWins ? 2 : 6, 'winner_registration' => $winner,
            'loser_registration' => $firstWins ? $fixture->registration2_id : $fixture->registration1_id]);
        $fixture->update(['winner_registration' => $winner, 'match_status' => 1]);
    }

    private function createChild(Draw $source): Draw
    {
        $service = app(FourthPlacePlayoutService::class);
        return $service->create($source, $service->review($source)['revision']);
    }

    public function test_three_fourths_create_private_round_robin_without_changing_source_or_entries_and_retry_is_idempotent(): void
    {
        $source = $this->programme();
        $venue = Venue::forceCreate(['name' => 'Fictional school venue']);
        $booked = $source->drawFixtures()->where('stage', 'MAIN')->firstOrFail();
        OrderOfPlay::create(['draw_id' => $source->id, 'fixture_id' => $booked->id, 'venue_id' => $venue->id,
            'court' => '1', 'time' => '2026-12-01 08:00:00', 'duration_minutes' => 45]);
        DB::table('published_schedule_assignments')->insert(['event_id' => $source->event_id, 'draw_id' => $source->id,
            'fixture_kind' => 'individual', 'fixture_id' => $booked->id, 'venue_id' => $venue->id, 'court' => '1',
            'scheduled_at' => '2026-12-01 08:00:00', 'published_at' => now()]);
        $bookings = DB::table('order_of_plays')->orderBy('id')->get()->toJson();
        $published = DB::table('published_schedule_assignments')->orderBy('id')->get()->toJson();
        $sourceFixtures = DB::table('fixtures')->where('draw_id', $source->id)->orderBy('id')->get()->toJson();
        $results = DB::table('fixture_results')->orderBy('id')->get()->toJson();
        $entries = DB::table('category_event_registrations')->orderBy('id')->get()->toJson();
        $review = app(FourthPlacePlayoutService::class)->review($source);
        $this->assertCount(3, $review['players']);
        $page = $this->get(route('draw.fourth-place-playout.review', $source))->assertOk()->assertSee('13–15')->assertSee('One round robin');
        $this->post(route('draw.fourth-place-playout.store', $source), ['revision' => $review['revision'], 'confirm_playout' => 1])->assertRedirect();
        $child = Draw::findOrFail(FourthPlacePlayoutService::metadata($source->fresh())['playout_draw_id']);
        $this->assertSame($child->id, $this->createChild($source->fresh())->id);
        $this->assertFalse((bool) $child->published);
        $this->assertFalse((bool) $child->oop_published);
        $this->assertSame(3, $child->drawFixtures()->count());
        $this->assertSame(0, DB::table('order_of_plays')->where('draw_id', $child->id)->count());
        $this->assertSame($sourceFixtures, DB::table('fixtures')->where('draw_id', $source->id)->orderBy('id')->get()->toJson());
        $this->assertSame($results, DB::table('fixture_results')->orderBy('id')->get()->toJson());
        $this->assertSame($entries, DB::table('category_event_registrations')->orderBy('id')->get()->toJson());
        $this->assertSame($bookings, DB::table('order_of_plays')->orderBy('id')->get()->toJson());
        $this->assertSame($published, DB::table('published_schedule_assignments')->orderBy('id')->get()->toJson());
        $workspace = $this->get(route('backend.draw.roundrobin.show', $child))->assertOk()->assertSee('Back to qualifying draw')
            ->assertDontSee('Playoff lucky loser')->assertDontSee('Review pairings &amp; create matches', false)->assertDontSee('Change format')
            ->assertSee('Fourth-place play-out players')->assertSee('data-assignment-editable="0"', false)->assertSee('data-generation-editable="0"', false);
        if (getenv('FOURTH_PLAYOUT_QA_EXPORT')) {
            file_put_contents(storage_path('app/testing/fourth-playout-review.html'), $page->getContent());
            file_put_contents(storage_path('app/testing/fourth-playout-workspace.html'), $workspace->getContent());
        }
        $fixture = $child->drawFixtures()->firstOrFail();
        $this->postJson(route('rr.fixture.saveScore', $fixture), ['sets' => ['6-2'],
            'score_revision' => app(IndividualScoreRevision::class)->forFixture($fixture)])->assertOk();
        $this->assertSame(1, $fixture->fixtureResults()->count());
    }

    public function test_four_fourths_have_fixed_semifinals_final_and_bronze_with_normal_scoring_routes(): void
    {
        $source = $this->programme(4);
        $child = $this->createChild($source);
        $this->assertSame('playoffs', $child->settings->workflow);
        $this->assertSame(4, $child->drawFixtures()->count());
        $this->assertSame(0, $child->groups()->count());
        $this->get(route('backend.draw.roundrobin.show', $child))->assertOk();
        foreach ($child->drawFixtures()->where('round', 1)->orderBy('match_nr')->get() as $fixture) {
            $this->postJson(route('rr.fixture.saveScore', $fixture), ['sets' => ['6-2'],
                'score_revision' => app(IndividualScoreRevision::class)->forFixture($fixture)])->assertOk();
        }
        foreach ($child->drawFixtures()->where('round', 2)->get() as $fixture) {
            $this->assertNotNull($fixture->registration1_id);
            $this->assertNotNull($fixture->registration2_id);
            $this->postJson(route('rr.fixture.saveScore', $fixture), ['sets' => ['6-2'],
                'score_revision' => app(IndividualScoreRevision::class)->forFixture($fixture)])->assertOk();
        }
        $rows = app(DrawFinalPlacementService::class)->forDraw($child->fresh());
        $this->assertSame([13, 14, 15, 16], $rows->pluck('position')->all());
        $this->assertTrue($rows->every(fn ($row) => $row['status'] === 'resolved'));
        $child->update(['published' => 1]);
        $this->get(route('frontend.fixtures.index', $child))->assertOk();
    }

    public function test_source_playoffs_and_publication_can_evolve_but_changed_qualifying_evidence_blocks_child_scoring(): void
    {
        $source = $this->programme();
        $child = $this->createChild($source);
        $source->update(['published' => 0, 'oop_published' => 1]);
        $source->settings()->update(['playoff_score_format' => 'one_full_set']);
        $this->record($source->drawFixtures()->where('stage', 'MAIN')->where('round', 1)->firstOrFail());
        app(FourthPlacePlayoutService::class)->assertCurrent($child->fresh());
        foreach ($child->drawFixtures()->get() as $fixture) $this->record($fixture);
        $this->assertSame([13, 14, 15], app(DrawFinalPlacementService::class)->forDraw($child->fresh())->where('status', 'resolved')->pluck('position')->all());
        $category = $source->categoryEvent;
        $order = app(DrawResultOrderService::class)->forCategory($category, collect([$source->fresh(), $child->fresh()]),
            $child->registrations()->pluck('registrations.id'), collect());
        $this->assertCount(0, $order->intersect($child->registrations()->pluck('registrations.id')));
        $rr = $source->drawFixtures()->where('stage', 'RR')->firstOrFail();
        $rr->fixtureResults()->update(['registration1_score' => 7]);
        $this->assertTrue(app(DrawFinalPlacementService::class)->forDraw($child->fresh())->every(fn ($row) => $row['status'] === 'awaiting'));
        $this->expectException(\Symfony\Component\HttpKernel\Exception\HttpException::class);
        QualificationDrawService::assertScoreMutable($child->drawFixtures()->firstOrFail());
    }

    public function test_stale_foreign_and_structural_mutations_are_rejected_without_creating_a_child(): void
    {
        $source = $this->programme();
        $this->postJson(route('draw.fourth-place-playout.store', $source), ['revision' => str_repeat('0', 64), 'confirm_playout' => 1])->assertConflict();
        $this->assertSame(1, Draw::count());
        $this->actingAs(User::factory()->create());
        $this->get(route('draw.fourth-place-playout.review', $source))->assertForbidden();
        $this->postJson(route('draw.fourth-place-playout.store', $source), ['revision' => str_repeat('0', 64), 'confirm_playout' => 1])->assertForbidden();
        $this->assertSame(1, Draw::count());
    }

    public function test_linked_child_cannot_be_reset_or_replaced_through_generic_services(): void
    {
        $source = $this->programme();
        $child = $this->createChild($source);
        foreach ([$source->fresh(), $child] as $draw) {
            try { app(DrawFormatResetService::class)->reset($draw); $this->fail('Linked draw reset was allowed.'); }
            catch (\Symfony\Component\HttpKernel\Exception\HttpException $exception) { $this->assertSame(409, $exception->getStatusCode()); }
        }
        $this->expectException(\Symfony\Component\HttpKernel\Exception\HttpException::class);
        app(AlternateReplacementService::class)->replace($child, $child->registrations()->value('registrations.id'), Player::factory()->create()->id, false, auth()->id());
    }

    public function test_genuine_sibling_alias_conflict_rolls_back_without_a_child_or_source_link(): void
    {
        $source = $this->programme();
        $review = app(FourthPlacePlayoutService::class)->review($source);
        $id = $review['players']->first()['registration_id'];
        $alias = Registration::factory()->create();
        $alias->players()->attach(Registration::findOrFail($id)->players()->value('players.id'));
        $other = Draw::factory()->create(['event_id' => $source->event_id, 'category_event_id' => $source->category_event_id]);
        $other->registrations()->attach($alias->id);
        $this->postJson(route('draw.fourth-place-playout.store', $source), ['revision' => $review['revision'], 'confirm_playout' => 1])->assertConflict();
        $this->assertSame(2, Draw::count());
        $this->assertNull(FourthPlacePlayoutService::metadata($source->fresh()));
    }

    public function test_unpaid_fourth_and_foreign_assigned_admin_cannot_create_playout(): void
    {
        $source = $this->programme();
        $review = app(FourthPlacePlayoutService::class)->review($source);
        DB::table('category_event_registrations')->where('category_event_id', $source->category_event_id)
            ->where('registration_id', $review['players']->first()['registration_id'])->update(['payment_status_id' => 2]);
        $this->postJson(route('draw.fourth-place-playout.store', $source), ['revision' => $review['revision'], 'confirm_playout' => 1])->assertConflict();
        $foreign = User::factory()->create()->assignRole('admin');
        DB::table('event_admins')->insert(['event_id' => Event::factory()->create()->id, 'user_id' => $foreign->id]);
        $this->actingAs($foreign)->get(route('draw.fourth-place-playout.review', $source))->assertForbidden();
        $this->assertSame(1, Draw::count());
    }

    public function test_malformed_link_and_repeated_source_player_identity_are_rejected_without_children(): void
    {
        $source = $this->programme();
        $review = app(FourthPlacePlayoutService::class)->review($source);
        $fourth = Registration::findOrFail($review['players']->first()['registration_id']);
        $other = $source->registrations()->whereNotIn('registrations.id', $review['players']->pluck('registration_id'))->firstOrFail();
        $fourth->players()->attach($other->players()->value('players.id'));
        $this->postJson(route('draw.fourth-place-playout.store', $source), ['revision' => $review['revision'], 'confirm_playout' => 1])->assertConflict();
        $fourth->players()->detach($other->players()->value('players.id'));
        $config = $source->settings->playoff_config;
        $config[FourthPlacePlayoutService::KEY] = ['version' => 1];
        $source->settings()->update(['playoff_config' => $config]);
        $this->postJson(route('draw.fourth-place-playout.store', $source), ['revision' => $review['revision'], 'confirm_playout' => 1])->assertConflict();
        $this->assertSame(1, Draw::count());
    }

    public function test_non_fourth_entry_status_changes_do_not_invalidate_child_but_fourth_changes_do(): void
    {
        $source = $this->programme();
        $child = $this->createChild($source);
        $ids = FourthPlacePlayoutService::metadata($child)['registration_ids'];
        DB::table('category_event_registrations')->where('category_event_id', $source->category_event_id)
            ->whereNotIn('registration_id', $ids)->update(['status' => 'withdrawn', 'withdrawn_at' => now()]);
        app(FourthPlacePlayoutService::class)->assertCurrent($child);
        $this->addToAssertionCount(1);
        DB::table('category_event_registrations')->where('category_event_id', $source->category_event_id)
            ->where('registration_id', $ids[0])->update(['status' => 'withdrawn', 'withdrawn_at' => now()]);
        $this->expectException(\Symfony\Component\HttpKernel\Exception\HttpException::class);
        app(FourthPlacePlayoutService::class)->assertCurrent($child);
    }

    public function test_voided_withdrawn_fourth_is_not_included_and_remaining_three_get_round_robin(): void
    {
        $source = $this->programme(4);
        $group = $source->groups()->where('name', 'B')->firstOrFail();
        $withdrawn = $group->groupRegistrations()->orderByDesc('seed')->value('registration_id');
        DB::table('category_event_registrations')->where('category_event_id', $source->category_event_id)
            ->where('registration_id', $withdrawn)->update(['status' => 'withdrawn', 'withdrawn_at' => now()]);
        $source->drawFixtures()->where('stage', 'RR')->where('draw_group_id', $group->id)
            ->where(fn ($query) => $query->where('registration1_id', $withdrawn)->orWhere('registration2_id', $withdrawn))
            ->update(['round_robin_voided_registration_id' => $withdrawn]);
        $review = app(FourthPlacePlayoutService::class)->review($source->fresh());
        $this->assertSame(['A', 'C', 'D'], $review['players']->pluck('group')->all());
        $this->assertSame('round_robin', $review['format']);
        $this->assertSame(3, $this->createChild($source->fresh())->drawFixtures()->count());
    }

    public function test_category_prefill_does_not_compress_child_positions_when_a_resolved_parent_is_ineligible(): void
    {
        $source = $this->programme();
        $child = $this->createChild($source);
        foreach (array_keys(InterproRoundRobinFormat::template($source->fresh())) as $number) {
            $fixture = $source->drawFixtures()->where('match_nr', $number)->where('stage', '!=', 'RR')->firstOrFail();
            $this->record($fixture);
            app(InterproRoundRobinFormat::class)->resolve($source->fresh());
        }
        foreach ($child->drawFixtures()->get() as $fixture) $this->record($fixture);
        $parentRows = app(DrawFinalPlacementService::class)->forDraw($source->fresh());
        $this->assertCount(12, $parentRows->where('status', 'resolved'));
        $eligible = $source->registrations()->pluck('registrations.id');
        $draws = collect([$source->fresh(), $child->fresh()]);
        $service = app(DrawResultOrderService::class);
        $full = $service->forCategory($source->categoryEvent, $draws, $eligible, collect());
        $this->assertCount(15, $full);
        $missing = $parentRows->first()['registration_id'];
        $partial = $service->forCategory($source->categoryEvent, $draws, $eligible->reject(fn ($id) => (int) $id === $missing), collect());
        $this->assertCount(11, $partial);
        $this->assertCount(0, $partial->intersect($child->registrations()->pluck('registrations.id')));
        $this->assertSame([13, 14, 15], app(DrawFinalPlacementService::class)->forDraw($child->fresh())->pluck('position')->all());
    }

    public function test_playout_finals_reject_premature_and_forged_qualifiers_without_score_writes(): void
    {
        $source = $this->programme(4);
        $child = $this->createChild($source);
        $final = $child->drawFixtures()->where('position', 13)->firstOrFail();
        $submit = fn (Fixture $fixture) => $this->postJson(route('rr.fixture.saveScore', $fixture), ['sets' => ['6-2'],
            'score_revision' => app(IndividualScoreRevision::class)->forFixture($fixture->fresh())]);
        $submit($final)->assertConflict();
        $this->assertSame(0, $final->fixtureResults()->count());
        foreach ($child->drawFixtures()->where('round', 1)->orderBy('match_nr')->get() as $fixture) $submit($fixture)->assertOk();
        $final->refresh();
        $semi = $child->drawFixtures()->where('match_nr', 1)->firstOrFail();
        $wrong = (int) $semi->winner_registration === (int) $semi->registration1_id ? $semi->registration2_id : $semi->registration1_id;
        $correct = $final->registration1_id;
        $final->update(['registration1_id' => $wrong]);
        $submit($final)->assertConflict();
        $this->assertSame(0, $final->fixtureResults()->count());
        $final->update(['registration1_id' => $correct]);
        $bronze = $child->drawFixtures()->where('position', 15)->firstOrFail();
        $bronze->update(['registration1_id' => $semi->winner_registration]);
        $submit($bronze)->assertConflict();
        $this->assertSame(0, $bronze->fixtureResults()->count());
    }

    private function assertLegacyScoringInherited(int $count, bool $fullSets, int $maxSets = 1): void
    {
        $source = $this->programme($count);
        if ($maxSets === 3) {
            foreach ($source->drawFixtures()->where('stage', 'RR')->get() as $match) {
                $secondSet = $match->fixtureResults()->firstOrFail()->replicate();
                $secondSet->set_nr = 2;
                $secondSet->save();
            }
        }
        $source->settings()->update(['score_format' => null, 'playoff_score_format' => null, 'num_sets' => $maxSets, 'require_full_sets' => $fullSets]);
        $originalSettings = $source->fresh('settings')->settings->only(['score_format', 'playoff_score_format', 'num_sets', 'require_full_sets', 'preset_key']);
        $originalFixtures = DB::table('fixtures')->where('draw_id', $source->id)->orderBy('id')->get()->toJson();
        $this->get(route('draw.fourth-place-playout.review', $source))->assertOk()->assertSee('Scoring: same rules as the qualifying draw, up to '.$maxSets.' '.($maxSets === 1 ? 'set' : 'sets').' per match.');
        $child = $this->createChild($source->fresh());
        $this->assertNull($child->settings->score_format);
        $this->assertNull($child->settings->playoff_score_format);
        $this->assertNull($child->settings->preset_key);
        $this->assertSame($maxSets, (int) $child->settings->num_sets);
        $this->assertSame($fullSets, $child->settings->requiresFullSets());
        $this->assertSame($originalSettings, $source->fresh('settings')->settings->only(['score_format', 'playoff_score_format', 'num_sets', 'require_full_sets', 'preset_key']));
        $this->assertSame($originalFixtures, DB::table('fixtures')->where('draw_id', $source->id)->orderBy('id')->get()->toJson());
        $workflow = app(DrawWorkflow::class)->forDraw($child);
        $this->assertTrue($workflow['steps']['setup']['complete']);
        $this->assertSame('schedule', $workflow['next']);
        $this->assertStringContainsString('Scoring inherited from the qualifying draw', $workflow['steps']['setup']['detail']);
        $fixture = $child->drawFixtures()->whereNotNull('registration1_id')->whereNotNull('registration2_id')->firstOrFail();
        $this->postJson(route('rr.fixture.saveScore', $fixture), ['sets' => $maxSets === 3 ? ['6-2', '6-2'] : ['6-2'],
            'score_revision' => app(IndividualScoreRevision::class)->forFixture($fixture)])->assertOk();
        $this->assertSame($maxSets === 3 ? 2 : 1, $fixture->fixtureResults()->count());
    }

    public function test_three_player_playout_inherits_blank_legacy_scoring_without_selecting_a_preset(): void
    {
        $this->assertLegacyScoringInherited(3, false);
    }

    public function test_four_player_playout_inherits_blank_legacy_scoring_without_selecting_a_preset(): void
    {
        $this->assertLegacyScoringInherited(4, true);
    }

    public function test_legacy_best_of_three_scoring_is_inherited_and_remains_scoreable(): void
    {
        $this->assertLegacyScoringInherited(3, true, 3);
    }

    public function test_unknown_nonblank_source_scoring_is_rejected_with_actionable_browser_feedback(): void
    {
        $source = $this->programme();
        $source->settings()->update(['score_format' => 'unknown_preset']);
        $this->getJson(route('draw.fourth-place-playout.review', $source))->assertConflict();
        $this->get(route('draw.fourth-place-playout.review', $source))->assertRedirect(route('backend.draw.roundrobin.show', $source))
            ->assertSessionHasErrors('playout');
        $this->assertSame(1, Draw::count());
    }
}
