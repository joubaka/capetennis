<?php

namespace Tests\Feature\Draw;

use App\Domain\Entries\Services\EntryService;
use App\Domain\Draws\Services\TennisScoreFormat;
use App\Models\{Category, CategoryEvent, CategoryEventRegistration, Draw, DrawAuditLog, Event, Fixture, FlexibleMonradDraw, Player, RankingList, Registration, Series, SeriesRanking, User};
use App\Services\Draw\FlexibleMonradService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\URL;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class FlexibleMonradTest extends TestCase
{
    use RefreshDatabase;

    public function test_event_absence_applies_to_walkover_loser_preserves_history_and_retries_once(): void
    {
        [$draw, $draft] = $this->setupDraw();
        $service = app(FlexibleMonradService::class);
        $service->save($draw, $draft, 0);
        $record = $service->generate($draw, 1);
        $fixture = Fixture::findOrFail($record->fixture_map['main_a']);
        $loser = (int) $fixture->registration1_id;
        Registration::findOrFail($loser)->players()->attach(Player::factory()->create()->id);
        $winner = (int) $fixture->registration2_id;
        $url = route('flexible-monrad.score', [$draw, $fixture->id]);
        $this->putJson($url, ['revision' => 2, 'walkover_winner_id' => $winner, 'absence_scope' => 'event'])->assertOk();
        $this->assertDatabaseHas('event_competition_absences', ['event_id' => $draw->event_id, 'registration_id' => $loser]);
        $this->assertDatabaseMissing('event_competition_absences', ['event_id' => $draw->event_id, 'registration_id' => $winner]);
        $this->assertSame($winner, (int) $fixture->fresh()->winner_registration);
        $state = $service->state($draw->fresh());
        $this->assertContains($loser, $record->fresh()->graph['withdrawn']);
        $this->assertNotContains($loser, ((array) $state['matches'])['place_3']['players']);
        $this->assertContains($winner, ((array) $state['matches'])['main_final']['players']);
        // Historical source remains unchanged; reconfirming must not duplicate the absence.
        app(\App\Services\Draw\EventCompetitionAbsenceService::class)->record($fixture->fresh(), $loser);
        $this->assertSame(1, DB::table('event_competition_absences')->count());
        $this->assertSame(1, DrawAuditLog::where('action', 'event_competition_absence_recorded')->count());
        $this->assertSame(0, $fixture->fixtureResults()->count());
    }

    public function test_match_only_absence_does_not_remove_loser_and_event_scope_rejects_played_result(): void
    {
        [$draw, $draft] = $this->setupDraw();
        $service = app(FlexibleMonradService::class);
        $service->save($draw, $draft, 0);
        $record = $service->generate($draw, 1);
        $fixture = Fixture::findOrFail($record->fixture_map['main_a']);
        $url = route('flexible-monrad.score', [$draw, $fixture->id]);
        $this->putJson($url, ['revision' => 2, 'sets' => [[6, 2]], 'absence_scope' => 'event'])->assertUnprocessable();
        $this->putJson($url, ['revision' => 2, 'walkover_winner_id' => $fixture->registration2_id, 'absence_scope' => 'match'])->assertOk();
        $this->assertSame(0, DB::table('event_competition_absences')->count());
        $this->assertContains((int) $fixture->registration1_id, ((array) $service->state($draw->fresh())['matches'])['place_3']['players']);
    }

    public function test_event_absence_batch_snapshots_all_losers_and_voids_both_absent_future_pair_without_rewriting_history(): void
    {
        [$draw, $draft, $registrations] = $this->setupDraw();
        foreach ($registrations as $registration) $registration->players()->attach(Player::factory()->create()->id);
        $service = app(FlexibleMonradService::class);
        $service->save($draw, $draft, 0);
        $record = $service->generate($draw, 1);
        foreach (['main_a', 'main_b'] as $key) {
            $fixture = Fixture::findOrFail($record->fixture_map[$key]);
            $service->score($draw, $fixture->id, null, $record->fresh()->revision, false, null, (int) $fixture->registration2_id);
        }
        $absence = app(\App\Services\Draw\EventCompetitionAbsenceService::class);
        $preview = $absence->preview($draw->event);
        $this->assertCount(2, $preview['registration_ids']);
        $before = Fixture::whereIn('id', [$record->fixture_map['main_a'], $record->fixture_map['main_b']])
            ->orderBy('id')->get()->map->only(['id', 'registration1_id', 'registration2_id', 'winner_registration', 'match_status'])->all();
        $absence->applyExisting($draw->event, $preview['revision']);
        $this->assertSame($before, Fixture::whereIn('id', array_column($before, 'id'))->orderBy('id')->get()
            ->map->only(['id', 'registration1_id', 'registration2_id', 'winner_registration', 'match_status'])->all());
        $placement = ((array) $service->state($draw->fresh())['matches'])['place_3'];
        $this->assertNull($placement['winner']);
        $this->assertSame('void', $placement['automatic']);
        $this->assertSame(0, Fixture::findOrFail($record->fixture_map['place_3'])->fixtureResults()->count());
        $this->assertSame(2, DB::table('event_competition_absences')->count());
        $this->expectException(\Symfony\Component\HttpKernel\Exception\HttpException::class);
        $absence->applyExisting($draw->event, $preview['revision']);
    }

    public function test_event_absence_rejects_unrelated_actor_foreign_identity_and_does_not_change_entries(): void
    {
        [$draw, $draft] = $this->setupDraw();
        $service = app(FlexibleMonradService::class);
        $service->save($draw, $draft, 0);
        $record = $service->generate($draw, 1);
        $fixture = Fixture::findOrFail($record->fixture_map['main_a']);
        $loser = Registration::findOrFail($fixture->registration1_id);
        $loser->players()->attach(Player::factory()->create()->id);
        $service->score($draw, $fixture->id, null, 2, false, null, (int) $fixture->registration2_id);
        $entryBefore = DB::table('category_event_registrations')->where('registration_id', $loser->id)->first();
        $this->actingAs(User::factory()->create());
        try {
            app(\App\Services\Draw\EventCompetitionAbsenceService::class)->record($fixture->fresh(), $loser->id);
            $this->fail('Unauthorized actor accepted.');
        } catch (\Illuminate\Auth\Access\AuthorizationException $exception) {
            $this->assertSame(0, DB::table('event_competition_absences')->count());
        }
        $this->assertEquals($entryBefore, DB::table('category_event_registrations')->where('registration_id', $loser->id)->first());
    }

    public function test_event_absence_is_not_authorized_by_venue_scoring_convenor_or_another_event_admin(): void
    {
        foreach (['score-keeper', 'convenor', 'foreign-admin'] as $role) {
            [$draw, $draft] = $this->setupDraw();
            $service = app(FlexibleMonradService::class);
            $service->save($draw, $draft, 0);
            $record = $service->generate($draw, 1);
            $fixture = Fixture::findOrFail($record->fixture_map['main_a']);
            $actor = User::factory()->create();
            if ($role === 'foreign-admin') {
                DB::table('event_admins')->insert(['event_id' => Event::factory()->create()->id, 'user_id' => $actor->id]);
            } else {
                Role::firstOrCreate(['name' => $role, 'guard_name' => 'web']);
                $actor->assignRole($role);
                \App\Models\EventConvenor::create(['event_id' => $draw->event_id, 'user_id' => $actor->id, 'role' => $role]);
            }
            $this->actingAs($actor);
            $url = route('flexible-monrad.score', [$draw, $fixture->id]);
            $before = $fixture->getAttributes();
            $auditCount = DrawAuditLog::count();
            $this->putJson($url, ['revision' => 2, 'walkover_winner_id' => $fixture->registration2_id, 'absence_scope' => 'event'])->assertForbidden();
            $this->assertSame($before, $fixture->fresh()->getAttributes());
            $this->assertSame($auditCount, DrawAuditLog::count());
            $this->assertSame(0, DB::table('event_competition_absences')->count());
            if ($role !== 'foreign-admin') $this->putJson($url, ['revision' => 2, 'walkover_winner_id' => $fixture->registration2_id, 'absence_scope' => 'match'])->assertOk();
        }
    }

    public function test_event_retirement_retains_partial_scores_and_locked_affected_draw_rolls_everything_back(): void
    {
        [$draw, $draft, $registrations] = $this->setupDraw();
        foreach ($registrations as $registration) $registration->players()->attach(Player::factory()->create()->id);
        $service = app(FlexibleMonradService::class);
        $service->save($draw, $draft, 0);
        $record = $service->generate($draw, 1);
        $otherCategory = CategoryEvent::factory()->create(['event_id' => $draw->event_id]);
        foreach ($registrations as $registration) $registration->categoryEvents()->attach($otherCategory->id, ['status' => 'registered', 'payment_status_id' => 1]);
        $other = Draw::factory()->create(['event_id' => $draw->event_id, 'category_event_id' => $otherCategory->id]);
        $other->settings()->create(['workflow' => 'custom_monrad', 'num_sets' => 1]);
        $other->registrations()->attach($registrations->modelKeys());
        $service->save($other, $draft, 0);
        $service->generate($other, 1);
        $other->update(['locked' => true]);
        $fixture = Fixture::findOrFail($record->fixture_map['main_a']);
        $url = route('flexible-monrad.score', [$draw, $fixture->id]);
        $payload = ['revision' => 2, 'sets' => [[3, 2]], 'retired_registration_id' => $fixture->registration1_id, 'absence_scope' => 'event'];
        $auditCount = DrawAuditLog::count();
        $this->putJson($url, $payload)->assertConflict();
        $this->assertNull($fixture->fresh()->winner_registration);
        $this->assertSame(0, $fixture->fixtureResults()->count());
        $this->assertSame(0, DB::table('event_competition_absences')->count());
        $this->assertSame($auditCount, DrawAuditLog::count());
        $other->update(['locked' => false]);
        $this->putJson($url, $payload)->assertOk();
        $this->assertTrue($fixture->fresh()->isRetired());
        $this->assertDatabaseHas('fixture_results', ['fixture_id' => $fixture->id, 'registration1_score' => 3, 'registration2_score' => 2]);
        $this->assertContains((int) $fixture->registration1_id, $other->flexibleMonrad->fresh()->graph['withdrawn']);
    }

    public function test_event_batch_preserves_later_walkover_won_by_an_earlier_walkover_loser(): void
    {
        [$draw, $draft, $registrations] = $this->setupDraw();
        foreach ($registrations as $registration) $registration->players()->attach(Player::factory()->create()->id);
        $service = app(FlexibleMonradService::class);
        $service->save($draw, $draft, 0);
        $record = $service->generate($draw, 1);
        foreach (['main_a', 'main_b', 'place_3'] as $key) {
            $fixture = Fixture::findOrFail($record->fixture_map[$key]);
            $winner = (int) ($key === 'place_3' ? $fixture->registration1_id : $fixture->registration2_id);
            $service->score($draw, $fixture->id, null, $record->fresh()->revision, false, null, $winner);
        }
        $source = Fixture::findOrFail($record->fixture_map['place_3']);
        $historicalWinner = (int) $source->winner_registration;
        $absence = app(\App\Services\Draw\EventCompetitionAbsenceService::class);
        $preview = $absence->preview($draw->event);
        $this->assertCount(3, $preview['sources']);
        $this->assertCount(2, $preview['registration_ids']);
        $absence->applyExisting($draw->event, $preview['revision']);
        $this->assertSame($historicalWinner, (int) $source->fresh()->winner_registration);
        $this->assertTrue($source->fresh()->isWalkover());
        $this->assertContains($historicalWinner, $record->fresh()->graph['withdrawn']);
        $this->assertSame(0, $source->fixtureResults()->count());
    }

    public function test_event_absence_rejects_unsupported_ungenerated_draw_membership_atomically(): void
    {
        [$draw, $draft] = $this->setupDraw();
        $service = app(FlexibleMonradService::class);
        $service->save($draw, $draft, 0);
        $record = $service->generate($draw, 1);
        $fixture = Fixture::findOrFail($record->fixture_map['main_a']);
        Registration::findOrFail($fixture->registration1_id)->players()->attach(Player::factory()->create()->id);
        $other = Draw::factory()->create(['event_id' => $draw->event_id]);
        $other->registrations()->attach($fixture->registration1_id);
        $this->putJson(route('flexible-monrad.score', [$draw, $fixture->id]),
            ['revision' => 2, 'walkover_winner_id' => $fixture->registration2_id, 'absence_scope' => 'event'])->assertConflict();
        $this->assertSame(0, DB::table('event_competition_absences')->count());
        $this->assertNull($fixture->fresh()->winner_registration);
    }

    public function test_event_absence_rejects_doubles_and_alternate_event_identity_without_partial_writes(): void
    {
        [$draw, $draft] = $this->setupDraw();
        $service = app(FlexibleMonradService::class);
        $service->save($draw, $draft, 0);
        $record = $service->generate($draw, 1);
        $fixture = Fixture::findOrFail($record->fixture_map['main_a']);
        $registration = Registration::findOrFail($fixture->registration1_id);
        $players = Player::factory()->count(2)->create();
        $registration->players()->attach($players->modelKeys());
        $url = route('flexible-monrad.score', [$draw, $fixture->id]);
        $payload = ['revision' => 2, 'walkover_winner_id' => $fixture->registration2_id, 'absence_scope' => 'event'];
        $this->putJson($url, $payload)->assertConflict();
        $this->assertNull($fixture->fresh()->winner_registration);
        $registration->players()->detach($players[1]->id);
        $alternate = Registration::factory()->create();
        $alternate->players()->attach($players[0]->id);
        $alternate->categoryEvents()->attach($draw->category_event_id, ['status' => 'registered', 'payment_status_id' => 1]);
        $this->putJson($url, $payload)->assertConflict();
        $this->assertNull($fixture->fresh()->winner_registration);
        $this->assertSame(0, DB::table('event_competition_absences')->count());
    }

    public function test_placement_sources_save_privately_and_manual_changes_cannot_retain_automatic_attribution(): void
    {
        [$draw, $draft, $registrations] = $this->setupDraw();
        foreach ($draft['slots'] as $path => $slot) {
            $seed = array_search($slot['id'], $registrations->pluck('id')->all(), true) + 1;
            $draft['seeds'][$slot['id']] = $seed;
            $draft['placement_sources'][$slot['id']] = ['basis' => 'nomination', 'path' => $path, 'seed' => $seed];
        }
        $service = app(FlexibleMonradService::class);
        $record = $service->save($draw, $draft, 0);
        $this->assertSame($draft['placement_sources'], $record->draft['placement_sources']);
        $first = $registrations[0]->id;
        $second = $registrations[1]->id;
        $draft['seeds'][$first] = 2;
        $draft['seeds'][$second] = 1;
        $saved = $service->save($draw, $draft, 1)->draft;
        $this->assertSame('manual', $saved['placement_sources'][$first]['basis']);
        $this->assertSame('manual', $saved['placement_sources'][$second]['basis']);
        $draft = $saved;
        $draft['placement_sources'][$first]['basis'] = 'ctr';
        $this->putJson(route('flexible-monrad.save', $draw), ['revision' => 2, 'draft' => $draft])->assertUnprocessable();
        $foreign = Registration::factory()->create();
        $foreignDraft = $saved;
        $foreignDraft['placement_sources'][$foreign->id] = ['basis' => 'nomination', 'path' => 'aa', 'seed' => 1];
        $this->putJson(route('flexible-monrad.save', $draw), ['revision' => 2, 'draft' => $foreignDraft])->assertUnprocessable();
        Role::firstOrCreate(['name' => 'super-user', 'guard_name' => 'web']);
        auth()->user()->assignRole('super-user');
        $record = $service->save($draw, $draft, 2);
        $this->assertSame('ctr', $record->draft['placement_sources'][$first]['basis']);
        $service->generate($draw, 3);
        $service->publish($draw, 4, true);
        $this->getJson(route('public.flexible-monrad.live', $draw))->assertOk()->assertJsonMissingPath('state.draft.placement_sources');
        auth()->logout();
        $this->getJson(route('public.flexible-monrad.live', $draw))->assertOk()->assertJsonMissingPath('state.draft.placement_sources');
        $this->assertSame('ctr', $service->state($draw->fresh())['draft']['placement_sources'][$first]['basis']);
    }

    public function test_automatic_placement_projection_scopes_nominations_and_ctr_to_the_draw_and_role(): void
    {
        [$draw, , $registrations] = $this->setupDraw();
        $players = Player::factory()->count(4)->create();
        foreach ($registrations as $index => $registration) $registration->players()->sync([$players[$index]->id]);
        foreach ([2, 0, 1, 3] as $rank => $index) {
            \App\Models\EventNomination::forceCreate(['event_id' => $draw->event_id,
                'category_event_id' => $draw->category_event_id, 'player_id' => $players[$index]->id, 'roster_position' => $rank + 1]);
        }
        $foreign = CategoryEvent::factory()->create();
        \App\Models\EventNomination::forceCreate(['event_id' => $foreign->event_id,
            'category_event_id' => $foreign->id, 'player_id' => $players[0]->id, 'roster_position' => 0]);
        $this->mock(\App\Services\Performance\BallRatingContext::class)->shouldReceive('stage')->andReturn('orange');
        $snapshot = ['ball_ratings' => ['orange' => ['ratings' => []], 'standard' => ['ratings' => []]]];
        foreach ($players as $index => $player) {
            $snapshot['ball_ratings']['orange']['ratings'][$player->id] = ['score' => 20 + $index, 'comparable' => true, 'component' => 'reference'];
            $snapshot['ball_ratings']['standard']['ratings'][$player->id] = ['score' => 90, 'comparable' => true, 'component' => 'reference'];
        }
        $store = $this->mock(\App\Services\Performance\PlayerAbilitySnapshotStore::class);
        unset($snapshot['ball_ratings']['orange']['ratings'][$players[3]->id]);
        $disconnected = $snapshot;
        $disconnected['ball_ratings']['orange']['ratings'][$players[1]->id]['component'] = 'other';
        $store->shouldReceive('current')->times(4)->andReturn($snapshot,
            $snapshot + ['snapshot_stale' => true, 'snapshot_as_of' => now()->subDay()->toDateString()],
            $snapshot + ['reason' => 'Saved ability estimates are withheld because their source publication or context changed.', 'snapshot_stale' => true], $disconnected);
        $service = app(\App\Services\Draw\FlexibleMonradPlacement::class);
        $state = app(FlexibleMonradService::class)->state($draw);
        $ordinary = $service->forDraw($draw, $state['players']);
        $this->assertFalse($ordinary['canUseCtr']);
        $this->assertNull($ordinary['snapshot_issue']);
        $this->assertSame([null, null, null, null], array_column($ordinary['players'], 'score'));
        $this->assertSame([null, null, null, null], array_column($ordinary['players'], 'rating_label'));
        Role::firstOrCreate(['name' => 'super-user', 'guard_name' => 'web']);
        auth()->user()->assignRole('super-user');
        $projection = $service->forDraw($draw, $state['players']);
        $rows = collect($projection['players'])->keyBy('id');
        $this->assertSame(1, $rows[$registrations[0]->id]['nomination']);
        $this->assertSame(2, $rows[$registrations[0]->id]['nomination_position']);
        $this->assertSame(0, $rows[$registrations[2]->id]['nomination']);
        $this->assertSame(20.0, $rows[$registrations[0]->id]['score']);
        $this->assertSame('Suggested CTR', $rows[$registrations[0]->id]['rating_label']);
        $this->assertSame(\App\Services\Performance\SuggestedCtrPresentation::EXPLANATION, $rows[$registrations[0]->id]['rating_explanation']);
        $this->assertNull($rows[$registrations[3]->id]['score'], 'Never borrow the standard-pool score.');
        $this->assertSame('orange', $projection['pool']);
        $this->assertSame('ready', $projection['ctr_status']);
        $previousDay = $service->forDraw($draw, $state['players']);
        $this->assertSame('saved_previous', $previousDay['ctr_status']);
        $this->assertTrue($previousDay['using_saved_update']);
        $this->assertSame(now()->subDay()->toDateString(), $previousDay['snapshot_as_of']);
        $this->assertSame(20.0, collect($previousDay['players'])->keyBy('id')[$registrations[0]->id]['score']);
        foreach (range(1, 2) as $attempt) {
            $unavailableProjection = $service->forDraw($draw, $state['players']);
            $this->assertSame($attempt === 1 ? 'snapshot_unavailable' : 'different_components', $unavailableProjection['ctr_status']);
            $this->assertSame($attempt === 1 ? 'publication_changed' : null, $unavailableProjection['snapshot_issue']);
            $unavailable = $unavailableProjection['players'];
            $this->assertSame([null, null, null, null], array_column($unavailable, 'score'));
            $this->assertSame([null, null, null, null], array_column($unavailable, 'rating_label'));
        }
        $this->assertDatabaseCount('fixtures', 0);
        $this->assertDatabaseCount('flexible_monrad_draws', 0);
    }

    public function test_cavaliers_draw_rankings_use_the_saved_selected_roster_without_publishing_or_reseeding(): void
    {
        [$draw, $draft, $registrations] = $this->setupDraw();
        $draw->event->update(['eventType' => 5]);
        $draw->unsetRelation('event');
        $players = Player::factory()->count(5)->create();
        foreach ($registrations as $index => $registration) $registration->players()->sync([$players[$index]->id]);
        foreach ([0, 1, 3] as $index => $playerIndex) {
            \App\Models\EventNomination::forceCreate(['event_id' => $draw->event_id,
                'category_event_id' => $draw->category_event_id, 'player_id' => $players[$playerIndex]->id, 'roster_position' => $index + 1]);
        }
        $selected = [$players[2]->id, $players[4]->id, $players[0]->id, $players[1]->id];
        $saved = ['event_id' => $draw->event_id, 'category_event_id' => $draw->category_event_id,
            'revision' => (string) \Illuminate\Support\Str::uuid(), 'selected' => json_encode($selected), 'reserves' => '[]'];
        DB::table('cavaliers_trial_roster_drafts')->insert($saved);
        $foreignEvent = Event::factory()->create();
        $foreignCategory = CategoryEvent::factory()->create(['event_id' => $draw->event_id]);
        DB::table('cavaliers_trial_roster_drafts')->insert([
            array_replace($saved, ['event_id' => $foreignEvent->id, 'selected' => json_encode(array_reverse($selected))]),
            array_replace($saved, ['category_event_id' => $foreignCategory->id, 'selected' => json_encode(array_reverse($selected))]),
        ]);
        $service = app(FlexibleMonradService::class);
        $service->save($draw, $draft, 0);
        $service->generate($draw, 1);
        $recordBefore = $draw->fresh()->flexibleMonrad->getAttributes();
        $nominationsBefore = DB::table('event_nominations')->orderBy('id')->get()->toJson();
        $rostersBefore = DB::table('cavaliers_trial_roster_drafts')->orderBy('event_id')->orderBy('category_event_id')->get()->toJson();
        $projection = $this->getJson(route('flexible-monrad.live', $draw))->assertOk()->json('placement');
        $this->assertSame('saved_private_roster', $projection['nomination_source']);
        $rows = collect($projection['players'])->keyBy('id');
        $this->assertSame([3, 4, 1, null], $registrations->map(fn ($registration) => $rows[$registration->id]['nomination_position'])->all());
        $this->assertSame([1, 2, 0, null], $registrations->map(fn ($registration) => $rows[$registration->id]['nomination'])->all());
        $this->assertSame($recordBefore, $draw->fresh()->flexibleMonrad->getAttributes());
        $this->assertSame($nominationsBefore, DB::table('event_nominations')->orderBy('id')->get()->toJson());
        $this->assertSame($rostersBefore, DB::table('cavaliers_trial_roster_drafts')->orderBy('event_id')->orderBy('category_event_id')->get()->toJson());
        $this->assertFalse((bool) $draw->fresh()->published);
        // A saved empty selection must not revive the older published selection.
        DB::table('cavaliers_trial_roster_drafts')->where('event_id', $draw->event_id)
            ->where('category_event_id', $draw->category_event_id)->update(['selected' => '[]']);
        $empty = $this->getJson(route('flexible-monrad.live', $draw))->assertOk()->json('placement');
        $this->assertSame('saved_private_roster', $empty['nomination_source']);
        $this->assertSame([null, null, null, null], array_column($empty['players'], 'nomination'));
        DB::table('cavaliers_trial_roster_drafts')->where('event_id', $draw->event_id)
            ->where('category_event_id', $draw->category_event_id)->delete();
        $fallback = $this->getJson(route('flexible-monrad.live', $draw))->assertOk()->json('placement');
        $this->assertSame('published_nominations', $fallback['nomination_source']);
        $fallbackRows = collect($fallback['players'])->keyBy('id');
        $this->assertSame([0, 1, null, 2], $registrations->map(fn ($registration) => $fallbackRows[$registration->id]['nomination'])->all());
    }

    public function test_cavaliers_private_nomination_ranking_is_withheld_from_other_draw_readers_and_public_payloads(): void
    {
        [$draw, $draft, $registrations] = $this->setupDraw();
        $draw->event->update(['eventType' => 5]);
        $draw->unsetRelation('event');
        $players = Player::factory()->count(4)->create();
        foreach ($registrations as $index => $registration) {
            $registration->players()->sync([$players[$index]->id]);
            \App\Models\EventNomination::forceCreate(['event_id' => $draw->event_id,
                'category_event_id' => $draw->category_event_id, 'player_id' => $players[$index]->id, 'roster_position' => $index + 1]);
        }
        DB::table('cavaliers_trial_roster_drafts')->insert(['event_id' => $draw->event_id,
            'category_event_id' => $draw->category_event_id, 'revision' => (string) \Illuminate\Support\Str::uuid(),
            'selected' => json_encode($players->reverse()->pluck('id')->all()), 'reserves' => '[]']);
        $admin = auth()->user();
        $service = app(FlexibleMonradService::class);
        $service->save($draw, $draft, 0);
        $service->generate($draw, 1);
        $service->publish($draw, 2, true);
        $projection = app(\App\Services\Draw\FlexibleMonradPlacement::class);
        foreach ([User::factory()->create(), User::factory()->create()->assignRole('admin')] as $actor) {
            $this->actingAs($actor);
            $result = $projection->forDraw($draw, $service->state($draw)['players']);
            $this->assertSame('published_nominations', $result['nomination_source']);
            $this->assertSame(0, collect($result['players'])->keyBy('id')[$registrations[0]->id]['nomination']);
        }
        Role::firstOrCreate(['name' => 'super-user', 'guard_name' => 'web']);
        $this->actingAs(User::factory()->create()->assignRole('super-user'));
        $this->mock(\App\Services\Performance\PlayerAbilitySnapshotStore::class)->shouldReceive('current')->once()->andReturn([]);
        $superUser = $projection->forDraw($draw, $service->state($draw)['players']);
        $this->assertSame('saved_private_roster', $superUser['nomination_source']);
        $this->assertSame(3, collect($superUser['players'])->keyBy('id')[$registrations[0]->id]['nomination']);
        $this->actingAs($admin)->getJson(route('public.flexible-monrad.live', $draw))->assertOk()->assertJsonPath('placement', null);
        auth()->logout();
        $this->getJson(route('public.flexible-monrad.live', $draw))->assertOk()->assertJsonPath('placement', null);
    }

    public function test_workflow_finishes_only_after_all_placement_results_are_recorded(): void
    {
        [$draw, $draft] = $this->setupDraw();
        $service = app(FlexibleMonradService::class);
        $service->save($draw, $draft, 0);
        $record = $service->generate($draw, 1);
        $presenter = app(\App\Services\Draw\DrawWorkflow::class);
        foreach (range(1, 4) as $index) {
            $state = $service->state($draw->fresh());
            $match = collect((array) $state['matches'])->first(fn ($match) => !$match['automatic'] && !$match['winner'] && count(array_filter($match['players'])) === 2);
            $this->assertNotNull($match);
            $this->assertFalse($presenter->forDraw($draw->fresh())['resultsComplete']);
            $service->score($draw, $match['id'], [[6, 0]], $record->fresh()->revision, false);
        }
        $this->assertTrue($presenter->forDraw($draw->fresh())['steps']['results']['complete']);
        $this->assertTrue($presenter->forDraw($draw->fresh())['resultsComplete']);
    }

    public function test_workflow_schedule_and_publication_progress_tracks_private_changes(): void
    {
        [$draw, $draft] = $this->setupDraw();
        $service = app(FlexibleMonradService::class);
        $service->save($draw, $draft, 0);
        $service->generate($draw, 1);
        $venue = \App\Models\Venue::forceCreate(['name'=>'Workflow test courts']);
        foreach ($draw->drawFixtures()->get() as $index => $fixture) {
            \App\Models\OrderOfPlay::create(['fixture_id'=>$fixture->id, 'draw_id'=>$draw->id, 'venue_id'=>$venue->id, 'court'=>(string) ($index + 1), 'time'=>'2026-11-14 09:00:00']);
        }
        $presenter = app(\App\Services\Draw\DrawWorkflow::class);
        $this->assertSame('review', $presenter->forDraw($draw->fresh())['next']);
        $this->assertFalse($presenter->forDraw($draw->fresh())['steps']['review']['complete']);
        $draw->update(['published'=>true]);
        app(\App\Services\Scheduling\SchedulePublicationService::class)->publish($draw->event, ['draw_id'=>$draw->id]);
        $this->assertTrue($presenter->forDraw($draw->fresh())['steps']['review']['complete']);
        $this->assertSame('results', $presenter->forDraw($draw->fresh())['next']);
        \App\Models\OrderOfPlay::where('draw_id', $draw->id)->first()->update(['time'=>'2026-11-14 10:00:00']);
        $this->assertSame('review', $presenter->forDraw($draw->fresh())['next']);
        $this->assertFalse($presenter->forDraw($draw->fresh())['steps']['review']['complete']);
        $this->assertNull($service->state($draw->fresh())['reopen_blocker']);
        $this->assertTrue($service->state($draw->fresh())['reopen_has_schedule']);
    }

    public function test_all_standalone_formats_keep_saved_byes_and_player_progress_without_generation(): void
    {
        foreach (['playoffs', 'monrad', 'feed_in_monrad', 'custom_monrad'] as $format) {
            [$draw, $draft] = $this->setupDraw();
            $draw->settings()->update(['workflow'=>$format]);
            $draft['slots']['bb'] = ['type'=>'bye'];
            app(FlexibleMonradService::class)->save($draw->fresh(), $draft, 0);
            $state = app(\App\Services\Draw\DrawWorkflow::class)->forDraw($draw->fresh());
            $this->assertTrue($state['playersReady'], $format);
            $this->assertFalse($state['generated']);
            $this->assertSame('matches', $state['next']);
            $this->assertSame('bye', $draw->fresh()->flexibleMonrad->draft['slots']['bb']['type']);
        }
        $this->assertDatabaseCount('fixtures', 0);
    }

    public function test_workflow_distinguishes_saved_players_from_matches_and_is_read_only(): void
    {
        [$draw, $draft] = $this->setupDraw();
        $service = app(FlexibleMonradService::class);
        $service->save($draw, $draft, 0);
        $presenter = app(\App\Services\Draw\DrawWorkflow::class);
        $before = $draw->fresh()->flexibleMonrad->toArray();
        $state = $presenter->forDraw($draw->fresh());
        $this->assertTrue($state['steps']['players']['complete']);
        $this->assertFalse($state['steps']['matches']['complete']);
        $this->assertSame('matches', $state['next']);
        $this->assertDatabaseCount('fixtures', 0);
        $this->assertSame($before, $draw->fresh()->flexibleMonrad->toArray());
        $service->generate($draw, 1);
        $state = $presenter->forDraw($draw->fresh());
        $this->assertTrue($state['steps']['matches']['complete']);
        $this->assertSame('schedule', $state['next']);
        $this->get(route('backend.draw.roundrobin.show', $draw))->assertOk()->assertSee('data-draw-journey', false)->assertSee('Review &amp; publish', false);
    }

    public function test_workflow_partial_drafts_and_missing_generated_records_are_not_complete(): void
    {
        [$draw, $draft] = $this->setupDraw();
        $service = app(FlexibleMonradService::class);
        $service->save($draw, $draft, 0);
        $record = $draw->fresh()->flexibleMonrad;
        $record->update(['draft' => ['size' => 4, 'slots' => []]]);
        $this->assertFalse(app(\App\Services\Draw\DrawWorkflow::class)->forDraw($draw->fresh())['playersReady']);
        $record->update(['draft' => $draft]);
        $record = $service->generate($draw, 1);
        Fixture::whereKey(array_values($record->fixture_map)[0])->delete();
        $this->assertFalse(app(\App\Services\Draw\DrawWorkflow::class)->forDraw($draw->fresh())['generated']);
    }

    public function test_scoring_one_match_preserves_other_on_court_matches_and_refreshed_workspace(): void
    {
        [$draw, $draft, $registrations] = $this->setupDraw();
        foreach ($registrations as $index => $registration) {
            $registration->players()->attach(Player::factory()->create(['name' => 'Fictional Court Player', 'surname' => 'Example '.($index + 1)])->id);
        }
        $service = app(FlexibleMonradService::class);
        $service->save($draw, $draft, 0);
        $record = $service->generate($draw, 1);
        $service->publish($draw, $record->revision, true);
        $venue = new \App\Models\Venue();
        $venue->forceFill(['name' => 'Fictional on-court venue'])->save();
        $draw->event->venues()->attach($venue->id, ['num_courts' => 2]);
        $fixtures = collect(['main_a', 'main_b'])->map(fn ($key) => Fixture::findOrFail($record->fixture_map[$key]));
        foreach ($fixtures as $index => $fixture) {
            \App\Models\OrderOfPlay::create(['fixture_id' => $fixture->id, 'draw_id' => $draw->id, 'venue_id' => $venue->id,
                'court' => (string) ($index + 1), 'time' => now()->toDateString().' 12:00:00']);
            $this->postJson(route('frontend.scoring.fixtures.playing', [$draw->event, $fixture]), ['playing' => true])
                ->assertOk()->assertJsonPath('status', 'playing');
            $this->assertSame(2, (int) $fixture->fresh()->match_status);
        }
        $workspaceUrl = route('frontend.scoring.workspace', ['event' => $draw->event_id, 'venue' => $venue->id]);
        $page = $this->get($workspaceUrl)->assertOk();
        $page->assertSee('Yes, mark off court')->assertSee('Keep on court')->assertSee('mark-off-court-description');
        if ($path = getenv('CT_COURT_STATUS_QA_HTML')) {
            \Illuminate\Support\Facades\File::ensureDirectoryExists(dirname($path));
            file_put_contents($path, $page->getContent());
        }
        [$scored, $other] = $fixtures->all();
        $this->putJson(route('flexible-monrad.score', [$draw, $scored]), ['revision' => $record->fresh()->revision, 'sets' => [[6, 2]]])->assertOk();
        $this->assertSame(1, (int) $scored->fresh()->match_status);
        $this->assertSame(2, (int) $other->fresh()->match_status);
        $this->assertSame(0, $other->fixtureResults()->count());
        $html = $this->get($workspaceUrl)->assertOk()->getContent();
        $dom = new \DOMDocument(); @$dom->loadHTML($html); $xpath = new \DOMXPath($dom);
        $this->assertSame(1, $xpath->query('//article[@data-score-fixture="'.$other->id.'" and @data-score-state="playing"]')->length);
        $this->assertSame(1, $xpath->query('//article[@data-score-fixture="'.$scored->id.'" and @data-score-state="completed"]')->length);
        $service->reconcileWithdrawals($draw, $record->fresh()->revision);
        $this->assertSame(2, (int) $other->fresh()->match_status, 'Repeated reconciliation preserves an unchanged active match');
    }

    public function test_scorer_full_draw_preview_reuses_public_projection_and_remains_read_only(): void
    {
        [$draw, $draft, $registrations] = $this->setupDraw();
        $extra = Registration::factory()->count(28)->create();
        foreach ($extra as $registration) $registration->categoryEvents()->attach($draw->category_event_id, ['status' => 'registered', 'payment_status_id' => 1]);
        $registrations = $registrations->concat($extra);
        $draft = ['size' => 32, 'slots' => []];
        foreach ($registrations as $index => $registration) {
            $registration->players()->attach(Player::factory()->create(['name' => 'Fictional Draw Player', 'surname' => sprintf('%02d', $index + 1)])->id);
            $draft['slots'][strtr(str_pad(decbin($index), 5, '0', STR_PAD_LEFT), ['0' => 'a', '1' => 'b'])] = ['type' => 'player', 'id' => $registration->id];
        }
        $service = app(FlexibleMonradService::class);
        $service->save($draw, $draft, 0);
        $record = $service->generate($draw, 1);
        $service->publish($draw, $record->revision, true);
        $venue = new \App\Models\Venue();
        $venue->forceFill(['name' => 'Fictional preview venue'])->save();
        $draw->event->venues()->attach($venue->id, ['num_courts' => 2]);
        $fixture = Fixture::findOrFail(array_values($record->fixture_map)[0]);
        \App\Models\OrderOfPlay::create(['fixture_id' => $fixture->id, 'draw_id' => $draw->id, 'venue_id' => $venue->id, 'court' => '1', 'time' => '2026-12-05 09:30:00']);
        Role::findOrCreate('score-keeper', 'web');
        $scorer = User::factory()->create()->assignRole('score-keeper');
        \App\Models\EventConvenor::create(['event_id' => $draw->event_id, 'user_id' => $scorer->id, 'role' => 'score-keeper', 'venue_id' => $venue->id]);
        $this->actingAs($scorer);
        $workspace = $this->get(route('frontend.scoring.workspace', ['event' => $draw->event_id, 'draw' => $draw->id, 'venue' => $venue->id]))
            ->assertOk()->assertSee('data-scoring-draw-open', false)->assertSee('scoring-draw-modal')->assertSee(route('public.flexible-monrad.show', $draw), false);
        $before = $record->fresh()->toArray();
        $preview = $this->get(route('public.flexible-monrad.show', [$draw, 'scoring_embed' => 1]))->assertOk()->assertSee('scoring-draw-embed.css');
        $config = $preview->viewData('config');
        $this->assertTrue($config['readOnly']);
        $this->assertFalse($config['canScore']);
        $this->assertFalse($config['canEdit']);
        $this->assertCount(32, $config['state']['players']);
        foreach ($config['state']['matches'] as $match) $this->assertArrayNotHasKey('schedule', $match, 'Unpublished working times stay private');
        $this->assertSame($before, $record->fresh()->toArray(), 'Opening a preview never changes the draw');
        app(\App\Services\Scheduling\SchedulePublicationService::class)->publish($draw->event, ['draw_id' => $draw->id]);
        $preview = $this->get(route('public.flexible-monrad.show', [$draw, 'scoring_embed' => 1]))->assertOk();
        $scheduledMatch = collect($preview->viewData('config')['state']['matches'])->firstWhere('id', $fixture->id);
        $this->assertNotEmpty($scheduledMatch['schedule']);
        $this->assertStringContainsString('Fictional preview venue', json_encode($scheduledMatch['schedule']));
        $this->assertStringContainsString('09:30', json_encode($scheduledMatch['schedule']));
        if ($directory = getenv('CT_DRAW_PREVIEW_QA_DIR')) {
            \Illuminate\Support\Facades\File::ensureDirectoryExists($directory);
            file_put_contents($directory.'/workspace.html', $workspace->getContent());
            file_put_contents($directory.'/draw.html', $preview->getContent());
        }
        $draw->refresh()->update(['published' => false]);
        $this->get(route('public.flexible-monrad.show', [$draw, 'scoring_embed' => 1]))->assertForbidden();
        $this->get(route('frontend.scoring.workspace', ['event' => $draw->event_id, 'draw' => $draw->id, 'venue' => $venue->id]))
            ->assertOk()->assertSee('preview unavailable')->assertDontSee('data-url="'.route('public.flexible-monrad.show', $draw).'"', false);
        $this->actingAs(User::factory()->create());
        $this->get(route('public.flexible-monrad.show', [$draw, 'scoring_embed' => 1]))->assertForbidden();
    }

    public function test_reconciliation_clears_on_court_when_participants_change_or_match_closes_automatically(): void
    {
        [$draw, $draft] = $this->setupDraw();
        $service = app(FlexibleMonradService::class);
        $service->save($draw, $draft, 0); $record = $service->generate($draw, 1);
        $final = Fixture::findOrFail($record->fixture_map['main_final']);
        $final->update(['match_status' => 2]);
        $service->reconcileWithdrawals($draw, $record->fresh()->revision);
        $this->assertSame(0, (int) $final->fresh()->match_status, 'An unresolved future pairing cannot stay on court');
        $fixture = Fixture::findOrFail($record->fixture_map['main_a']);
        $originalPlayer = $fixture->registration1_id;
        $fixture->update(['registration1_id' => null, 'match_status' => 2]);
        $service->reconcileWithdrawals($draw, $record->fresh()->revision);
        $this->assertSame($originalPlayer, $fixture->fresh()->registration1_id);
        $this->assertSame(0, (int) $fixture->fresh()->match_status, 'A changed pairing must not retain its old on-court flag');
        $fixture->update(['match_status' => 2]);
        $this->withdrawRegistration($draw, $originalPlayer);
        $service->reconcileWithdrawals($draw, $record->fresh()->revision);
        $this->assertSame(3, (int) $fixture->fresh()->match_status, 'A withdrawal walkover must close the active match');
        $this->assertSame(0, $fixture->fixtureResults()->count());
    }

    public function test_clear_automatic_walkover_restores_assigned_match_booking_and_keeps_original_result(): void
    {
        [$draw, $record, $source, $target, $loser, $venue] = $this->walkoverCorrectionSetup();
        $original = $source->fresh()->getAttributes();
        $entry = DB::table('category_event_registrations')->where('registration_id', $loser)->first();
        $sets = DB::table('fixture_results')->orderBy('id')->get()->all();
        $published = DB::table('published_schedule_assignments')->get()->all();
        $this->assertNull($target->fresh()->registration1_id);
        $this->assertDatabaseMissing('order_of_plays', ['fixture_id' => $target->id]);
        $this->get('/events/'.$draw->event_id.'/scoring?venue='.$venue.'&date=2026-09-05&queue=completed')
            ->assertOk()->assertSee('data-score-fixture="'.$target->id.'"', false)->assertSee('data-automatic-walkover="1"', false)->assertSee('Clear result');
        $this->putJson(route('flexible-monrad.score', [$draw, $target]), [
            'sets' => null, 'revision' => $record->fresh()->revision, 'clear_walkover' => true,
        ])->assertOk();
        $this->assertSame(0, (int) $target->fresh()->match_status);
        $this->assertSame($loser, (int) $target->fresh()->registration1_id);
        $this->assertNull($target->fresh()->winner_registration);
        $this->assertSame($original, $source->fresh()->getAttributes());
        $this->assertEquals($entry, DB::table('category_event_registrations')->where('registration_id', $loser)->first());
        $this->assertEquals($sets, DB::table('fixture_results')->orderBy('id')->get()->all());
        $this->assertEquals($published, DB::table('published_schedule_assignments')->get()->all());
        $this->assertDatabaseHas('order_of_plays', ['fixture_id' => $target->id, 'time' => '2026-09-05 09:00:00', 'venue_id' => $venue, 'court' => '1']);
        $this->assertDatabaseMissing('event_competition_absences', ['event_id' => $draw->event_id, 'registration_id' => $loser]);
        $this->assertNotContains($loser, $record->fresh()->graph['withdrawn']);
        $this->assertTrue($draw->registrations()->where('registrations.id', $loser)->exists());
        $this->assertSame(4, $draw->drawFixtures()->count());
        $this->assertSame(1, DrawAuditLog::where('action', 'monrad_walkover_cleared')->count());
        $this->assertDatabaseCount('match_result_notifications', 0);
    }

    public function test_clear_walkover_rejects_stale_foreign_and_registration_withdrawal_without_changing_state(): void
    {
        [$draw, $record, $source, $target, $loser] = $this->walkoverCorrectionSetup();
        $url = route('flexible-monrad.score', [$draw, $target]);
        $payload = ['sets' => null, 'revision' => $record->fresh()->revision, 'clear_walkover' => true];
        $this->putJson($url, [...$payload, 'revision' => 0])->assertConflict();
        $other = Draw::factory()->create();
        $this->putJson(route('flexible-monrad.score', [$other, $target]), $payload)->assertForbidden();
        CategoryEventRegistration::where('registration_id', $loser)->update(['status' => 'withdrawn']);
        $this->putJson($url, $payload)->assertConflict();
        $this->assertSame(3, (int) $target->fresh()->match_status);
        $this->assertDatabaseHas('event_competition_absences', ['event_id' => $draw->event_id, 'registration_id' => $loser]);
        $this->assertSame(0, DrawAuditLog::where('action', 'monrad_walkover_cleared')->count());
    }

    public function test_clear_walkover_rolls_back_restoration_when_original_court_is_now_booked(): void
    {
        [$draw, $record, $source, $target, $loser, $venue] = $this->walkoverCorrectionSetup();
        $other = Fixture::factory()->create(['draw_id' => $draw->id, 'stage' => 'RR']);
        DB::table('order_of_plays')->insert(['fixture_id' => $other->id, 'draw_id' => $draw->id, 'venue_id' => $venue,
            'court' => '1', 'time' => '2026-09-05 09:00:00', 'duration_minutes' => 60]);
        $before = $record->fresh()->getAttributes();
        $this->putJson(route('flexible-monrad.score', [$draw, $target]), [
            'sets' => null, 'revision' => $record->fresh()->revision, 'clear_walkover' => true,
        ])->assertConflict();
        $this->assertSame($before, $record->fresh()->getAttributes());
        $this->assertSame(3, (int) $target->fresh()->match_status);
        $this->assertDatabaseHas('event_competition_absences', ['event_id' => $draw->event_id, 'registration_id' => $loser]);
        $this->assertDatabaseMissing('order_of_plays', ['fixture_id' => $target->id]);
    }

    public function test_clear_walkover_requires_event_absence_authority_and_rejects_foreign_fixture_for_authorized_actor(): void
    {
        [$draw, $record, $source, $target, $loser] = $this->walkoverCorrectionSetup();
        $admin = auth()->user();
        Role::firstOrCreate(['name' => 'score-keeper', 'guard_name' => 'web']);
        $scorer = User::factory()->create()->assignRole('score-keeper');
        \App\Models\EventConvenor::create(['event_id' => $draw->event_id, 'user_id' => $scorer->id, 'role' => 'score-keeper']);
        $this->actingAs($scorer);
        $this->assertTrue($scorer->can('deleteScore', $draw));
        $this->assertFalse($scorer->can('recordEventAbsence', $draw));
        $this->putJson(route('flexible-monrad.score', [$draw, $target]), [
            'sets' => null, 'revision' => $record->fresh()->revision, 'clear_walkover' => true,
        ])->assertForbidden();
        $this->assertDatabaseHas('event_competition_absences', ['registration_id' => $loser]);
        $this->actingAs($admin);
        $foreign = Fixture::factory()->create();
        $this->putJson(route('flexible-monrad.score', [$draw, $foreign]), [
            'sets' => null, 'revision' => $record->fresh()->revision, 'clear_walkover' => true,
        ])->assertNotFound();
    }

    public function test_clear_walkover_protects_later_played_results_and_rejects_structural_byes(): void
    {
        [$draw, $record, $source, $target, $loser] = $this->walkoverCorrectionSetup();
        $service = app(FlexibleMonradService::class);
        $final = Fixture::findOrFail($record->fixture_map['main_final']);
        $service->score($draw, $final->id, [[6, 2]], $record->fresh()->revision, false);
        $before = $final->fresh()->getAttributes();
        $sets = $final->fixtureResults()->get()->map->getAttributes()->all();
        $this->putJson(route('flexible-monrad.score', [$draw, $source]), [
            'sets' => null, 'revision' => $record->fresh()->revision, 'clear_walkover' => true,
        ])->assertConflict();
        $this->assertSame($before, $final->fresh()->getAttributes());
        $this->assertSame($sets, $final->fixtureResults()->get()->map->getAttributes()->all());
        $this->assertDatabaseHas('event_competition_absences', ['registration_id' => $loser]);
        $this->assertSame(0, DrawAuditLog::where('action', 'event_competition_absence_restored')->count());
        // A fabricated one-sided closure has no canonical assigned-pair evidence.
        $final->fixtureResults()->delete();
        $final->update(['registration1_id' => null, 'match_status' => 3]);
        $this->putJson(route('flexible-monrad.score', [$draw, $final]), [
            'sets' => null, 'revision' => $record->fresh()->revision, 'clear_walkover' => true,
        ])->assertUnprocessable();
    }

    public function test_clear_walkover_invalidates_pending_notice_and_retry_does_not_create_notices_or_a_second_audit(): void
    {
        [$draw, $record, $source, $target] = $this->walkoverCorrectionSetup();
        \Illuminate\Support\Facades\Bus::fake();
        $draw->update(['published' => true]);
        $draw->event->update(['published' => true, 'result_notifications_enabled' => true]);
        app(\App\Services\MatchResultNotificationService::class)->record($target->fresh());
        $notifications = \App\Models\MatchResultNotification::where('fixture_id', $target->id)->get();
        $this->assertCount(2, $notifications);
        $revision = $record->fresh()->revision;
        $url = route('flexible-monrad.score', [$draw, $target]);
        $this->putJson($url, ['sets' => null, 'revision' => $revision, 'clear_walkover' => true])->assertOk();
        $this->assertSame(2, \App\Models\MatchResultNotification::count());
        foreach ($notifications as $notice) $this->assertNotNull($notice->fresh()->invalidated_at);
        $this->putJson($url, ['sets' => null, 'revision' => $revision, 'clear_walkover' => true])->assertConflict();
        $this->putJson($url, ['sets' => null, 'revision' => $record->fresh()->revision, 'clear_walkover' => true])->assertUnprocessable();
        $this->assertSame(1, DrawAuditLog::where('action', 'monrad_walkover_cleared')->count());
        $this->assertSame(2, \App\Models\MatchResultNotification::count());
    }

    public function test_clear_walkover_repeated_absence_restores_the_latest_saved_booking(): void
    {
        [$draw, $record, $source, $target, $loser, $venue] = $this->walkoverCorrectionSetup();
        $url = route('flexible-monrad.score', [$draw, $target]);
        $this->putJson($url, ['sets' => null, 'revision' => $record->fresh()->revision, 'clear_walkover' => true])->assertOk();
        app(\App\Services\ScheduleEngine::class)->saveFixture($draw, $target->id, '2026-09-05 11:00:00', $venue, '1', 60, true);
        app(\App\Services\Draw\EventCompetitionAbsenceService::class)->record($source->fresh(), $loser);
        $this->assertDatabaseMissing('order_of_plays', ['fixture_id' => $target->id]);
        $this->putJson($url, ['sets' => null, 'revision' => $record->fresh()->revision, 'clear_walkover' => true])->assertOk();
        $this->assertDatabaseHas('order_of_plays', ['fixture_id' => $target->id, 'time' => '2026-09-05 11:00:00']);
        $this->assertDatabaseMissing('order_of_plays', ['fixture_id' => $target->id, 'time' => '2026-09-05 09:00:00']);
    }

    public function test_clear_manual_source_walkover_restores_both_original_and_reopened_dependent_bookings(): void
    {
        [$draw, $record, $source, $target, $loser, $venue] = $this->walkoverCorrectionSetup();
        $this->putJson(route('flexible-monrad.score', [$draw, $source]), [
            'sets' => null, 'revision' => $record->fresh()->revision, 'clear_walkover' => true,
        ])->assertOk();
        $this->assertSame(0, (int) $source->fresh()->match_status);
        $this->assertNull($source->fresh()->winner_registration);
        $this->assertSame(0, (int) $target->fresh()->match_status);
        $this->assertNull($target->fresh()->winner_registration);
        $this->assertDatabaseHas('order_of_plays', ['fixture_id' => $source->id, 'time' => '2026-09-04 08:00:00']);
        $this->assertDatabaseHas('order_of_plays', ['fixture_id' => $target->id, 'time' => '2026-09-05 09:00:00']);
        $this->assertDatabaseMissing('event_competition_absences', ['registration_id' => $loser]);
        $this->assertDatabaseCount('fixture_results', 1);
    }

    public function test_clear_historical_automatic_walkover_recovers_exact_retained_public_time_without_republishing(): void
    {
        [$draw, $record, $source, $target, $loser, $venue] = $this->walkoverCorrectionSetup();
        $graph = $record->graph;
        unset($graph['absence_bookings']);
        $record->update(['graph' => $graph]);
        $public = DB::table('published_schedule_assignments')->get()->all();
        $this->get('/events/'.$draw->event_id.'/scoring?venue='.$venue.'&date=2026-09-05&queue=completed')
            ->assertOk()->assertSee('data-score-fixture="'.$target->id.'"', false)->assertSee('2026-09-05');
        $this->putJson(route('flexible-monrad.score', [$draw, $target]), [
            'sets' => null, 'revision' => $record->fresh()->revision, 'clear_walkover' => true,
        ])->assertOk();
        $this->assertDatabaseHas('order_of_plays', ['fixture_id' => $target->id, 'time' => '2026-09-05 09:00:00', 'venue_id' => $venue]);
        $this->assertEquals($public, DB::table('published_schedule_assignments')->get()->all());
    }

    public function test_clear_automatic_walkover_rejects_recorded_descendant_even_when_projection_preserves_its_old_result(): void
    {
        [$draw, $draft, $registrations] = $this->setupDraw();
        $more = Registration::factory()->count(4)->create();
        foreach ($more as $registration) $registration->categoryEvents()->attach($draw->category_event_id, ['status' => 'registered', 'payment_status_id' => 1]);
        $registrations = $registrations->concat($more)->values();
        $draft = ['size' => 8, 'slots' => []];
        foreach (['aaa','aab','aba','abb','baa','bab','bba','bbb'] as $index => $path) {
            $draft['slots'][$path] = ['type' => 'player', 'id' => $registrations[$index]->id];
            $registrations[$index]->players()->attach(Player::factory()->create()->id);
        }
        $service = app(FlexibleMonradService::class);
        $service->save($draw, $draft, 0);
        $record = $service->generate($draw, 1);
        $source = Fixture::findOrFail($record->fixture_map['main_aa']);
        $service->score($draw, $source->id, null, $record->fresh()->revision, false, null, (int) $source->registration2_id);
        $other = Fixture::findOrFail($record->fixture_map['main_ab']);
        $service->score($draw, $other->id, [[6,2]], $record->fresh()->revision, false);
        app(\App\Services\Draw\EventCompetitionAbsenceService::class)->record($source->fresh(), (int) $source->registration1_id);
        $state = (array) $service->state($draw->fresh())['matches'];
        $automaticKey = array_key_first(array_filter($state, fn ($m) => ($m['automatic'] ?? null) === 'walkover'
            && in_array((int) $source->registration1_id, $m['withdrawn_players'] ?? [], true)));
        $this->assertNotNull($automaticKey);
        $childKey = array_key_first(array_filter($record->fresh()->graph['nodes'], fn ($node) => in_array($automaticKey, \App\Services\Draw\FlexibleMonradCompiler::dependencies($node), true)));
        $this->assertNotNull($childKey);
        $child = Fixture::findOrFail($record->fixture_map[$childKey]);
        $child->update(['registration1_id' => $registrations[3]->id, 'registration2_id' => $registrations[5]->id,
            'winner_registration' => $registrations[3]->id, 'match_status' => 1]);
        $child->fixtureResults()->create(['set_nr' => 1, 'registration1_score' => 6, 'registration2_score' => 2,
            'winner_registration' => $registrations[3]->id, 'loser_registration' => $registrations[5]->id]);
        $before = $child->fresh()->getAttributes();
        $this->putJson(route('flexible-monrad.score', [$draw, $record->fixture_map[$automaticKey]]), [
            'sets' => null, 'revision' => $record->fresh()->revision, 'clear_walkover' => true,
        ])->assertConflict();
        $this->assertSame($before, $child->fresh()->getAttributes());
        $this->assertDatabaseHas('event_competition_absences', ['registration_id' => $source->registration1_id]);
        $this->assertSame(1, $child->fixtureResults()->count());
        $this->assertSame(0, DrawAuditLog::where('action', 'event_competition_absence_restored')->count());
        $child->fixtureResults()->delete();
        $child->update(['winner_registration' => null, 'match_status' => \App\Domain\Draws\Enums\FixtureState::STATUS_PARTIAL]);
        $this->putJson(route('flexible-monrad.score', [$draw, $record->fixture_map[$automaticKey]]), [
            'sets' => null, 'revision' => $record->fresh()->revision, 'clear_walkover' => true,
        ])->assertConflict();
        $this->assertSame(\App\Domain\Draws\Enums\FixtureState::STATUS_PARTIAL, (int) $child->fresh()->match_status);
        $this->assertDatabaseHas('event_competition_absences', ['registration_id' => $source->registration1_id]);
    }

    private function walkoverCorrectionSetup(): array
    {
        [$draw, $draft, $registrations] = $this->setupDraw();
        foreach ($registrations as $registration) $registration->players()->attach(Player::factory()->create()->id);
        $service = app(FlexibleMonradService::class);
        $service->save($draw, $draft, 0);
        $record = $service->generate($draw, 1);
        $source = Fixture::findOrFail($record->fixture_map['main_a']);
        $other = Fixture::findOrFail($record->fixture_map['main_b']);
        $venue = DB::table('venues')->insertGetId(['name' => 'Correction venue', 'event_id' => $draw->event_id]);
        $draw->venues()->attach($venue, ['num_courts' => 1]);
        app(\App\Services\ScheduleEngine::class)->saveFixture($draw, $source->id, '2026-09-04 08:00:00', $venue, '1', 60, true);
        app(\App\Services\ScheduleEngine::class)->saveFixture($draw, $other->id, '2026-09-04 09:00:00', $venue, '1', 60, true);
        $service->score($draw, $source->id, null, $record->fresh()->revision, false, null, (int) $source->registration2_id);
        $service->score($draw, $other->id, [[6, 2]], $record->fresh()->revision, false);
        $target = Fixture::findOrFail($record->fixture_map['place_3']);
        app(\App\Services\ScheduleEngine::class)->saveFixture($draw, $target->id, '2026-09-05 09:00:00', $venue, '1', 60, true);
        app(\App\Services\Scheduling\SchedulePublicationService::class)->publish($draw->event, ['fixture_keys' => ['individual:'.$target->id]]);
        $loser = (int) $source->registration1_id;
        app(\App\Services\Draw\EventCompetitionAbsenceService::class)->record($source->fresh(), $loser);
        return [$draw->fresh(), $record->fresh(), $source, $target, $loser, $venue];
    }

    private function setupDraw(): array
    {
        $event = Event::factory()->create();
        $category = CategoryEvent::factory()->create(['event_id' => $event->id]);
        $draw = Draw::factory()->create(['event_id' => $event->id, 'category_event_id' => $category->id]);
        $draw->settings()->create(['workflow' => 'custom_monrad', 'num_sets' => 1]);
        Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);
        $admin = User::factory()->create()->assignRole('admin');
        DB::table('event_admins')->insert(['event_id' => $event->id, 'user_id' => $admin->id]);
        $players = Registration::factory()->count(4)->create();
        foreach ($players as $player) $player->categoryEvents()->attach($category->id, [
            'status' => 'registered',
            'payment_status_id' => 1,
        ]);
        $slots = [];
        foreach (['aa', 'ab', 'ba', 'bb'] as $i => $path) $slots[$path] = ['type' => 'player', 'id' => $players[$i]->id];
        $this->actingAs($admin);
        return [$draw, ['size' => 4, 'slots' => $slots], $players];
    }

    public function test_generation_numbers_rounds_and_does_not_renumber_an_existing_graph(): void
    {
        [$draw, $draft] = $this->setupDraw();
        $service = app(FlexibleMonradService::class);
        $service->save($draw, $draft, 0);
        $record = $service->generate($draw, 1);
        $numbers = Fixture::whereIn('id', array_values($record->fixture_map))->pluck('match_nr', 'id');
        $this->assertSame(1, (int) $numbers[$record->fixture_map['main_a']]);
        $this->assertSame(2, (int) $numbers[$record->fixture_map['main_b']]);
        $this->assertSame(3, (int) $numbers[$record->fixture_map['main_final']]);
        $this->assertCount(4, $record->fixture_map);
        Fixture::whereKey($record->fixture_map['main_a'])->update(['match_nr' => 91]);
        $existing = $service->generate($draw, $record->revision);
        $originalMap = $record->fixture_map;
        $existingMap = $existing->fixture_map;
        ksort($originalMap);
        ksort($existingMap);
        $this->assertSame($originalMap, $existingMap);
        $this->assertSame(91, (int) Fixture::findOrFail($record->fixture_map['main_a'])->match_nr);
        $this->assertSame(4, $draw->drawFixtures()->count());
        $state = $service->state($draw->fresh());
        $this->assertSame(91, (int) ((array) $state['matches'])['main_a']['number']);
        $this->assertSame(3, (int) ((array) $state['matches'])['main_final']['number']);
    }

    public function test_demo_preview_uses_the_same_round_order_as_new_fixtures(): void
    {
        $slots = [];
        foreach (['aaa', 'aab', 'aba', 'abb', 'baa', 'bab', 'bba', 'bbb'] as $index => $path) {
            $slots[$path] = ['type' => 'player', 'id' => $index + 1];
        }
        $this->postJson(route('flexible-monrad.demo-preview'), ['draft' => ['size' => 8, 'slots' => $slots]])
            ->assertOk()->assertJsonPath('fixture_order.0', 'main_aa')
            ->assertJsonPath('fixture_order.1', 'main_ab')
            ->assertJsonPath('fixture_order.2', 'main_ba')
            ->assertJsonPath('fixture_order.3', 'main_bb');
    }

    public function test_retirement_preserves_score_and_opponent_winner_then_clear_and_correct(): void
    {
        [$draw, $draft] = $this->setupDraw();
        $draw->settings()->update(['num_sets' => 3, 'score_format' => 'best_of_3_full']);
        $service = app(FlexibleMonradService::class);
        $service->save($draw, $draft, 0);
        $record = $service->generate($draw, 1);
        $fixture = Fixture::findOrFail($record->fixture_map['main_a']);
        $url = route('flexible-monrad.score', [$draw, $fixture->id]);
        $payload = ['revision' => 2, 'retired_registration_id' => $fixture->registration1_id, 'sets' => [[6, 4], [3, 2]]];
        $this->putJson($url, $payload)->assertOk()->assertJsonPath('matches.main_a.retired', true)
            ->assertJsonPath('matches.main_a.retired_registration_id', $fixture->registration1_id)
            ->assertJsonPath('matches.main_a.winner', $fixture->registration2_id)->assertJsonPath('revision', 3);
        $this->assertTrue($fixture->fresh()->isRetired());
        $this->assertSame('6-4 3-2 RET', $fixture->fresh()->score);
        $this->putJson($url, array_replace($payload, ['revision' => 3]))->assertOk()->assertJsonPath('revision', 3);
        $this->putJson($url, ['revision' => 3, 'sets' => [[4, 6], [2, 6]]])->assertOk()->assertJsonPath('matches.main_a.retired', false);
        $this->assertFalse($fixture->fresh()->isRetired());
        $this->putJson($url, array_replace($payload, ['revision' => 4]))->assertOk();
        $this->putJson($url, ['revision' => 5, 'sets' => null])->assertOk()->assertJsonPath('matches.main_a.retired', false);
        $this->assertNull($fixture->fresh()->winner_registration);
        $this->assertSame(0, $fixture->fixtureResults()->count());
    }

    public function test_retirement_rejects_invalid_scores_and_requires_reset_of_later_retirements(): void
    {
        [$draw, $draft] = $this->setupDraw();
        $service = app(FlexibleMonradService::class);
        $service->save($draw, $draft, 0);
        $record = $service->generate($draw, 1);
        $first = Fixture::findOrFail($record->fixture_map['main_a']);
        $url = route('flexible-monrad.score', [$draw, $first->id]);
        $this->putJson($url, ['revision' => 2, 'retired_registration_id' => Registration::factory()->create()->id, 'sets' => [[3, 2]]])->assertUnprocessable();
        $this->putJson($url, ['revision' => 2, 'retired_registration_id' => $first->registration1_id, 'walkover_winner_id' => $first->registration2_id, 'sets' => [[3, 2]]])->assertUnprocessable();
        foreach (['main_a', 'main_b', 'main_final'] as $key) {
            $fixture = Fixture::findOrFail($record->fixture_map[$key]);
            $this->putJson(route('flexible-monrad.score', [$draw, $fixture->id]),
                ['revision' => $record->fresh()->revision, 'retired_registration_id' => $fixture->registration1_id, 'sets' => [[3, 2]]])->assertOk();
        }
        $payload = ['revision' => $record->fresh()->revision, 'retired_registration_id' => $first->registration2_id, 'sets' => [[3, 2]]];
        $this->putJson($url, $payload)->assertConflict();
        $this->putJson($url, $payload + ['reset_dependents' => true])->assertOk();
        $final = Fixture::findOrFail($record->fixture_map['main_final']);
        $this->assertFalse($final->isRetired());
        $this->assertSame(0, $final->fixtureResults()->count());
    }

    public function test_manual_walkover_preserves_players_advances_both_paths_and_can_be_cleared(): void
    {
        [$draw, $draft] = $this->setupDraw();
        $service = app(FlexibleMonradService::class);
        $service->save($draw, $draft, 0);
        $record = $service->generate($draw, 1);
        $fixture = Fixture::findOrFail($record->fixture_map['main_a']);
        $url = route('flexible-monrad.score', [$draw, $fixture->id]);
        $this->putJson($url, ['revision' => 2, 'walkover_winner_id' => Registration::factory()->create()->id])->assertUnprocessable();
        $payload = ['revision' => 2, 'walkover_winner_id' => $fixture->registration2_id];
        $this->putJson($url, $payload)->assertOk()->assertJsonPath('matches.main_a.walkover', true)
            ->assertJsonPath('matches.main_a.automatic', null)->assertJsonPath('revision', 3);
        $this->assertTrue($fixture->fresh()->isWalkover());
        $this->assertSame(0, $fixture->fixtureResults()->count());
        $matches = (array) $service->state($draw->fresh())['matches'];
        $this->assertContains((int) $fixture->registration2_id, array_map('intval', $matches['main_final']['players']));
        $payload['revision'] = 3;
        $this->putJson($url, $payload)->assertOk()->assertJsonPath('revision', 3);
        $this->postJson(route('flexible-monrad.reopen', $draw), ['revision' => 3])->assertConflict();
        $this->putJson($url, ['revision' => 3, 'sets' => null])->assertOk()->assertJsonPath('matches.main_a.walkover', false);
        $this->assertNull($fixture->fresh()->winner_registration);
    }

    public function test_manual_walkover_corrections_require_confirmation_to_reset_later_walkovers(): void
    {
        [$draw, $draft] = $this->setupDraw();
        $service = app(FlexibleMonradService::class);
        $service->save($draw, $draft, 0);
        $record = $service->generate($draw, 1);
        foreach (['main_a', 'main_b', 'main_final'] as $key) {
            $fixture = Fixture::findOrFail($record->fixture_map[$key]);
            $this->putJson(route('flexible-monrad.score', [$draw, $fixture->id]),
                ['revision' => $record->fresh()->revision, 'walkover_winner_id' => $fixture->registration1_id])->assertOk();
        }
        $first = Fixture::findOrFail($record->fixture_map['main_a']);
        $payload = ['revision' => $record->fresh()->revision, 'walkover_winner_id' => $first->registration2_id];
        $url = route('flexible-monrad.score', [$draw, $first->id]);
        $this->putJson($url, $payload)->assertConflict();
        $this->putJson($url, $payload + ['reset_dependents' => true])->assertOk();
        $this->assertFalse(Fixture::findOrFail($record->fixture_map['main_final'])->isWalkover());
    }

    public function test_timed_deciding_point_is_separate_from_equal_games_and_propagates_the_selected_winner(): void
    {
        [$draw, $draft] = $this->setupDraw();
        $draw->settings->update(['score_format' => \App\Domain\Draws\Services\TennisScoreFormat::TIMED, 'num_sets' => 1,
            'match_duration_minutes' => 20, 'changeover_minutes' => 5]);
        $service = app(FlexibleMonradService::class);
        $service->save($draw, $draft, 0);
        $record = $service->generate($draw, 1);
        $fixture = Fixture::findOrFail($record->fixture_map['main_a']);
        $url = route('flexible-monrad.score', [$draw, $fixture->id]);
        $this->putJson($url, ['revision' => $record->revision, 'sets' => [[3, 3]]])->assertUnprocessable();
        $this->putJson($url, ['revision' => $record->revision, 'sets' => [[3, 3]], 'deciding_point_winner_id' => Registration::factory()->create()->id])->assertUnprocessable();
        $this->putJson($url, ['revision' => $record->revision, 'sets' => [[3, 3]], 'deciding_point_winner_id' => $fixture->registration2_id])->assertOk();
        $fixture->refresh();
        $this->assertSame((int) $fixture->registration2_id, (int) $fixture->winner_registration);
        $this->assertSame(3, (int) $fixture->fixtureResults()->first()->registration1_score);
        $this->assertSame(3, (int) $fixture->fixtureResults()->first()->registration2_score);
        $this->assertNull($fixture->fixtureResults()->first()->winner_registration);
        $final = Fixture::findOrFail($record->fixture_map['main_final']);
        $this->assertContains((int) $fixture->registration2_id, [(int) $final->registration1_id, (int) $final->registration2_id]);
        $revision = $draw->fresh()->flexibleMonrad->revision;
        $this->putJson($url, ['revision' => $revision, 'sets' => [[3, 3]], 'deciding_point_winner_id' => $fixture->registration2_id])->assertOk();
        $this->assertSame($revision, $draw->fresh()->flexibleMonrad->revision);
        $this->assertSame(1, $fixture->fixtureResults()->count());
    }

    public function test_setup_withdrawal_projects_clean_slots_without_writing_and_save_keeps_disabled_roster(): void
    {
        [$draw, $draft, $players] = $this->setupDraw();
        $service = app(FlexibleMonradService::class);
        $service->save($draw, $draft, 0);
        $otherCategory = CategoryEvent::factory()->create(['event_id' => $draw->event_id]);
        $players[1]->categoryEvents()->attach($otherCategory->id, ['status' => 'withdrawn', 'payment_status_id' => 1]);
        $this->withdrawRegistration($draw, $players[0]->id);
        DB::table('category_event_registrations')->where('category_event_id', $draw->category_event_id)
            ->where('registration_id', $players[2]->id)->update(['withdrawn_at' => now()]);

        $state = $service->state($draw->fresh());
        $slots = (array) $state['draft']['slots'];
        $this->assertArrayNotHasKey('aa', $slots);
        $this->assertArrayNotHasKey('ba', $slots);
        $this->assertEquals($draft['slots']['ab'], $slots['ab']);
        $this->assertEquals($draft['slots']['bb'], $slots['bb']);
        $this->assertTrue($state['setup_withdrawals_removed']);
        $this->assertTrue($state['players']->firstWhere('id', $players[0]->id)['withdrawn']);
        $this->assertFalse($state['players']->firstWhere('id', $players[0]->id)['eligible']);
        $this->assertTrue($state['players']->firstWhere('id', $players[1]->id)['eligible']);
        $this->assertSame(1, $draw->fresh()->flexibleMonrad->revision);
        $this->assertEquals($draft['slots'], $draw->fresh()->flexibleMonrad->draft['slots']);

        // A stale editor can save safely; only previously saved withdrawals are cleaned.
        $this->putJson(route('flexible-monrad.save', $draw), ['draft' => $draft, 'revision' => 1])->assertOk();
        $saved = $draw->fresh()->flexibleMonrad;
        $this->assertEquals($slots, $saved->draft['slots']);
        $this->assertSame(2, $saved->revision);
        $again = $service->state($draw->fresh());
        $this->assertFalse($again['setup_withdrawals_removed']);
        $this->assertTrue($again['players']->firstWhere('id', $players[0]->id)['withdrawn']);
        $this->assertCount(4, $again['players']);
        $this->assertDatabaseCount('fixtures', 0);
        $this->assertDatabaseCount('registrations', 4);
        $this->assertDatabaseCount('category_event_registrations', 5);
    }

    public function test_generation_cleans_saved_setup_withdrawal_without_changing_other_players(): void
    {
        [$draw, $draft, $players] = $this->setupDraw();
        $service = app(FlexibleMonradService::class);
        $service->save($draw, $draft, 0);
        $this->withdrawRegistration($draw, $players[0]->id);
        $this->postJson(route('flexible-monrad.generate', $draw), ['revision' => 1])->assertUnprocessable();
        $this->assertDatabaseCount('fixtures', 0);
        $this->assertSame(1, $draw->fresh()->flexibleMonrad->revision);
        // Removed players leave an empty position; the organiser explicitly chooses its replacement or bye.
        $draft['slots']['aa'] = ['type' => 'bye'];
        $service->save($draw, $draft, 1);
        $generated = $service->generate($draw, 2);
        $this->assertSame(['type' => 'bye'], $generated->draft['slots']['aa']);
        $this->assertNotContains($players[0]->id, $generated->graph['players']);
        $this->assertEqualsCanonicalizing($players->skip(1)->pluck('id')->all(), $generated->graph['players']);
        $this->assertDatabaseHas('category_event_registrations', ['category_event_id' => $draw->category_event_id,
            'registration_id' => $players[0]->id, 'status' => 'withdrawn']);
    }

    public function test_admin_can_add_system_player_to_existing_draft_without_event_or_payment_changes(): void
    {
        [$draw, $draft] = $this->setupDraw();
        $player = Player::factory()->create(['name' => 'System', 'surname' => 'Entrant']);
        $service = app(FlexibleMonradService::class);
        $service->save($draw, $draft, 0);
        $counts = [];
        foreach (['category_event_registrations', 'transactions_pf', 'registration_orders', 'wallet_transactions'] as $table) {
            $counts[$table] = DB::table($table)->count();
        }
        $this->getJson(route('flexible-monrad.players.search', $draw).'?q=System%20Entrant')
            ->assertOk()->assertExactJson(['players' => [['id' => $player->id, 'name' => 'System Entrant']]]);
        $this->postJson(route('flexible-monrad.players.add', $draw), ['player_id' => $player->id, 'revision' => 1])
            ->assertOk()->assertJsonPath('revision', 2)->assertJsonCount(5, 'players');
        $registrationId = $draw->registrations()->whereHas('players', fn ($q) => $q->whereKey($player->id))->sole()->id;
        $this->assertEquals($draft['slots'], FlexibleMonradDraw::where('draw_id', $draw->id)->sole()->draft['slots']);
        $draft['slots']['aa']['id'] = $registrationId;
        $draft['additional_registration_ids'] = [999999]; // Submitted membership must never be authoritative.
        $this->putJson(route('flexible-monrad.save', $draw), ['revision' => 2, 'draft' => $draft])->assertOk();
        $this->assertSame([$registrationId], FlexibleMonradDraw::where('draw_id', $draw->id)->sole()->draft['additional_registration_ids']);
        $this->postJson(route('flexible-monrad.players.add', $draw), ['player_id' => $player->id, 'revision' => 3])
            ->assertOk()->assertJsonPath('revision', 3)->assertJsonCount(5, 'players');
        foreach ($counts as $table => $count) $this->assertSame($count, DB::table($table)->count(), $table);
        $this->postJson(route('flexible-monrad.generate', $draw), ['revision' => 3])->assertOk();
        $this->assertContains($registrationId, $draw->fresh()->flexibleMonrad->graph['players']);
        $this->assertFalse($service->state($draw->fresh())['players']->firstWhere('id', $registrationId)['withdrawn']);
    }

    public function test_shared_numeric_score_grid_exposes_configured_formats_and_preserves_server_validation(): void
    {
        [$draw, $draft] = $this->setupDraw();
        $service = app(FlexibleMonradService::class);
        $service->save($draw, $draft, 0);
        $record = $service->generate($draw, 1);
        $fixture = $record->fixture_map['main_a'];
        foreach ([
            TennisScoreFormat::SHORT_SET_4 => [[4, 1]],
            TennisScoreFormat::PRO_SET_8 => [[8, 6]],
            TennisScoreFormat::MATCH_TIEBREAK_10 => [[1001, 999]],
            TennisScoreFormat::BEST_OF_5_FULL => [[6, 0], [6, 0], [6, 0]],
        ] as $format => $sets) {
            $draw->settings()->update(['score_format' => $format, 'num_sets' => 1]);
            $state = $service->state($draw->fresh());
            $this->assertSame(TennisScoreFormat::maxSets($format), $state['score_max_sets']);
            $this->assertSame(TennisScoreFormat::rules($format), $state['score_guidance']);
            $this->assertSame(TennisScoreFormat::get($format)['set_types'], $state['score_set_types']);
            $this->putJson(route('flexible-monrad.score', [$draw, $fixture]), ['revision' => $state['revision'], 'sets' => $sets])->assertOk();
        }
        $this->get(route('backend.draw.roundrobin.show', $draw))->assertOk()
            ->assertSee('data-set-score-grid', false)->assertSee('Set 5 home score')->assertDontSee('id="fm-sets"', false);
        $state = $service->state($draw->fresh());
        $this->putJson(route('flexible-monrad.score', [$draw, $fixture]), ['revision' => $state['revision'], 'sets' => [[3, 1]]])->assertUnprocessable();
        $this->putJson(route('flexible-monrad.score', [$draw, $fixture]), ['revision' => $state['revision'], 'sets' => null])->assertOk();
        $this->assertSame(0, Fixture::findOrFail($fixture)->fixtureResults()->count());
    }

    public function test_system_player_add_rejects_foreign_admin_and_unsafe_draw_states(): void
    {
        [$draw, $draft] = $this->setupDraw();
        $admin = auth()->user();
        $player = Player::factory()->create();
        $url = route('flexible-monrad.players.add', $draw);
        $this->actingAs(User::factory()->create())->postJson($url, ['player_id' => $player->id, 'revision' => 0])->assertForbidden();
        $this->getJson(route('flexible-monrad.players.search', $draw).'?q=System')->assertForbidden();
        $foreignAdmin = User::factory()->create()->assignRole('admin');
        DB::table('event_admins')->insert(['event_id' => Event::factory()->create()->id, 'user_id' => $foreignAdmin->id]);
        $this->actingAs($foreignAdmin)->postJson($url, ['player_id' => $player->id, 'revision' => 0])->assertForbidden();
        $this->actingAs($admin);
        $draw->settings->update(['draw_format_id' => \App\Models\DrawFormats::where('name', 'Flexible Monrad')->sole()->id]);
        $draw->update(['published' => true]);
        $this->get(route('backend.draw.roundrobin.show', $draw))->assertOk()
            ->assertViewHas('config', fn ($config) => $config['canAddPlayer'] === true);
        $this->postJson($url, ['player_id' => $player->id, 'revision' => 0])->assertForbidden();
        $draw->update(['published' => false, 'locked' => true]);
        $this->postJson($url, ['player_id' => $player->id, 'revision' => 0])->assertForbidden();
        $draw->update(['locked' => false]);
        $service = app(FlexibleMonradService::class);
        $service->save($draw, $draft, 0);
        $this->postJson($url, ['player_id' => $player->id, 'revision' => 0])->assertConflict();
        $service->generate($draw, 1);
        $this->postJson($url, ['player_id' => $player->id, 'revision' => 2])->assertConflict();
        $this->assertDatabaseMissing('player_registrations', ['player_id' => $player->id]);
    }

    public function test_trials_draw_cannot_bypass_nomination_registration_with_draw_only_players(): void
    {
        [$draw] = $this->setupDraw();
        $type = \App\Models\EventType::unguarded(fn () => \App\Models\EventType::firstOrCreate(
            ['name' => 'Interprovincial Trials'], ['code' => \App\Models\EventType::INTERPROVINCIAL_TRIALS_CODE]
        ));
        $draw->event->update(['eventType' => $type->id]);
        $player = Player::factory()->create();
        $this->postJson(route('flexible-monrad.players.add', $draw), ['player_id' => $player->id, 'revision' => 0])->assertUnprocessable();
        $this->assertDatabaseMissing('player_registrations', ['player_id' => $player->id]);
        $this->assertDatabaseMissing('flexible_monrad_draws', ['draw_id' => $draw->id]);
    }

    public function test_trials_draw_exposes_paid_player_action_and_adds_any_system_player(): void
    {
        [$draw] = $this->setupDraw();
        \Illuminate\Support\Facades\Event::fake([\App\Domain\Entries\Events\EntryCreated::class]);
        $type = DB::table('eventtypes')->insertGetId(['name' => 'Trials paid draw test', 'code' => \App\Models\EventType::INTERPROVINCIAL_TRIALS_CODE, 'type' => \App\Models\EventType::INDIVIDUAL]);
        $draw->event->update(['eventType' => $type, 'entryFee' => 123.45]);
        $draw->settings->update(['draw_format_id' => \App\Models\DrawFormats::where('name', 'Flexible Monrad')->sole()->id]);
        $this->get(route('backend.draw.roundrobin.show', $draw))->assertOk()->assertSee('Add paid player')
            ->assertViewHas('config', fn ($config) => $config['canAddPlayer'] && $config['paidEntryRequired']);
        $player = Player::factory()->create();
        $payload = ['player_id' => $player->id, 'revision' => 0, 'add_paid_entry' => true];
        $this->postJson(route('flexible-monrad.players.add', $draw), $payload)->assertOk()->assertJsonCount(5, 'players');
        $this->assertDatabaseMissing('event_nominations', ['event_id' => $draw->event_id, 'player_id' => $player->id]);
        $entry = $draw->categoryEvent->categoryEventRegistrations()->whereHas('registration.players', fn ($q) => $q->whereKey($player->id))->sole();
        $this->assertSame('paid', $entry->admin_payment_status);
        $this->assertTrue(app(FlexibleMonradService::class)->eligible($draw->fresh())->whereKey($entry->registration_id)->exists());
    }

    public function test_admin_can_add_paid_entry_after_draw_creation_and_reuse_draw_only_identity(): void
    {
        [$draw, $draft] = $this->setupDraw();
        \Illuminate\Support\Facades\Event::fake([\App\Domain\Entries\Events\EntryCreated::class]);
        $player = Player::factory()->create();
        $url = route('flexible-monrad.players.add', $draw);
        $this->postJson($url, ['player_id' => $player->id, 'revision' => 0])->assertOk();
        $registrationId = $draw->fresh()->flexibleMonrad->draft['additional_registration_ids'][0];
        $draft['slots']['aa']['id'] = $registrationId;
        $this->putJson(route('flexible-monrad.save', $draw), ['draft' => $draft, 'revision' => 1])->assertOk();
        $beforeRegistrations = Registration::count();
        $beforeEntries = CategoryEventRegistration::count();
        $beforeTransactions = DB::table('transactions_pf')->count();
        $beforeWallet = DB::table('wallet_transactions')->count();
        $this->postJson($url, ['player_id' => $player->id, 'revision' => 2, 'add_paid_entry' => true])->assertOk();
        $this->assertSame($beforeRegistrations, Registration::count());
        $this->assertSame($beforeEntries + 1, CategoryEventRegistration::count());
        $this->assertSame($beforeTransactions + 1, DB::table('transactions_pf')->count());
        $this->assertSame($beforeWallet, DB::table('wallet_transactions')->count());
        $this->assertDatabaseHas('category_event_registrations', [
            'category_event_id' => $draw->category_event_id, 'registration_id' => $registrationId,
            'payment_status_id' => 1, 'admin_payment_status' => 'paid', 'status' => 'active',
        ]);
        $this->assertDatabaseHas('transactions_pf', ['registration_id' => $registrationId, 'amount_gross' => 0, 'amount_net' => 0]);
        $this->assertEquals($draft['slots'], $draw->fresh()->flexibleMonrad->draft['slots']);
        $this->postJson($url, ['player_id' => $player->id, 'revision' => 3, 'add_paid_entry' => true])->assertUnprocessable();
        $this->assertSame($beforeTransactions + 1, DB::table('transactions_pf')->count());
        $this->assertSame($beforeEntries + 1, CategoryEventRegistration::count());
        $this->assertSame(1, $draw->registrations()->whereKey($registrationId)->count());
    }

    public function test_existing_entries_action_after_draw_creation_reuses_draw_only_player_and_preserves_fixtures(): void
    {
        [$draw, $draft] = $this->setupDraw();
        \Illuminate\Support\Facades\Event::fake([\App\Domain\Entries\Events\EntryCreated::class]);
        $player = Player::factory()->create();
        $service = app(FlexibleMonradService::class);
        $service->addSystemPlayer($draw, $player->id, 0);
        $registrationId = $draw->fresh()->flexibleMonrad->draft['additional_registration_ids'][0];
        $draft['slots']['aa']['id'] = $registrationId;
        $service->save($draw, $draft, 1);
        $service->generate($draw, 2);
        $fixtures = $draw->drawFixtures()->orderBy('id')->get()->toArray();
        $this->postJson(route('admin.category.addPlayer', $draw->category_event_id), [
            'registration_id' => $player->id, 'collection_status' => 'paid_privately',
        ])->assertOk();
        $this->assertDatabaseHas('category_event_registrations', [
            'category_event_id' => $draw->category_event_id, 'registration_id' => $registrationId,
            'payment_status_id' => 1, 'admin_payment_status' => 'paid',
        ]);
        $this->assertSame($fixtures, $draw->drawFixtures()->orderBy('id')->get()->toArray());
        $this->assertCount(1, $service->state($draw->fresh())['players']->where('id', $registrationId));
    }

    public function test_draw_paid_entry_mode_respects_category_lock_and_has_no_partial_writes(): void
    {
        [$draw] = $this->setupDraw();
        $draw->categoryEvent->update(['locked_at' => now()]);
        $player = Player::factory()->create();
        $registrations = Registration::count();
        $transactions = DB::table('transactions_pf')->count();
        $this->postJson(route('flexible-monrad.players.add', $draw), [
            'player_id' => $player->id, 'revision' => 0, 'add_paid_entry' => true,
        ])->assertUnprocessable();
        $this->assertSame($registrations, Registration::count());
        $this->assertSame($transactions, DB::table('transactions_pf')->count());
        $this->assertDatabaseMissing('flexible_monrad_draws', ['draw_id' => $draw->id]);
    }

    public function test_fresh_paid_entry_is_available_without_draw_only_membership(): void
    {
        [$draw] = $this->setupDraw();
        \Illuminate\Support\Facades\Event::fake([\App\Domain\Entries\Events\EntryCreated::class]);
        $player = Player::factory()->create();
        $this->postJson(route('flexible-monrad.players.add', $draw), [
            'player_id' => $player->id, 'revision' => 0, 'add_paid_entry' => true,
        ])->assertOk()->assertJsonCount(5, 'players');
        $entry = CategoryEventRegistration::where('category_event_id', $draw->category_event_id)
            ->whereHas('registration.players', fn ($q) => $q->whereKey($player->id))->sole();
        $this->assertSame('paid', $entry->admin_payment_status);
        $this->assertEmpty($draw->fresh()->flexibleMonrad->draft['additional_registration_ids'] ?? []);
        $this->assertTrue(app(FlexibleMonradService::class)->eligible($draw)->whereKey($entry->registration_id)->exists());
    }

    public function test_system_player_modes_respect_canonical_disciplinary_eligibility(): void
    {
        [$draw] = $this->setupDraw();
        $player = Player::factory()->create();
        $this->mock(\App\Services\PlayerEligibilityService::class, function ($mock) use ($draw, $player) {
            $mock->shouldReceive('assertEligible')->twice()->with($player->id, $draw->event_id)
                ->andThrow(new \RuntimeException('Player has an active event suspension.'));
        });
        foreach ([false, true] as $paid) {
            $this->postJson(route('flexible-monrad.players.add', $draw), [
                'player_id' => $player->id, 'revision' => 0, 'add_paid_entry' => $paid,
            ])->assertUnprocessable()->assertJsonValidationErrors('player_id');
        }
        $this->assertDatabaseMissing('player_registrations', ['player_id' => $player->id]);
        $this->assertDatabaseMissing('flexible_monrad_draws', ['draw_id' => $draw->id]);
    }

    public function test_additional_players_are_draw_scoped_and_withdrawn_entries_cannot_be_readded(): void
    {
        [$draw, $draft, $registrations] = $this->setupDraw();
        $player = Player::factory()->create();
        $registrations[0]->players()->attach($player);
        DB::table('category_event_registrations')->where('registration_id', $registrations[0]->id)->update(['status' => 'withdrawn']);
        $this->postJson(route('flexible-monrad.players.add', $draw), ['player_id' => $player->id, 'revision' => 0])->assertUnprocessable();
        $additional = Player::factory()->create();
        $this->postJson(route('flexible-monrad.players.add', $draw), ['player_id' => $additional->id, 'revision' => 0])->assertOk();
        $record = $draw->fresh()->flexibleMonrad;
        $registrationId = $record->draft['additional_registration_ids'][0];
        $other = Draw::factory()->create(['event_id' => $draw->event_id, 'category_event_id' => $draw->category_event_id]);
        $other->settings()->create(['workflow' => 'custom_monrad']);
        $this->assertFalse(app(FlexibleMonradService::class)->eligible($other)->whereKey($registrationId)->exists());
        $draft['slots']['aa']['id'] = $registrationId;
        $draft['additional_registration_ids'] = [$registrationId];
        $this->putJson(route('flexible-monrad.save', $other), ['revision' => 0, 'draft' => $draft])->assertUnprocessable();
        $this->postJson(route('flexible-monrad.players.add', $other), ['player_id' => $additional->id, 'revision' => 0])->assertUnprocessable();
    }

    public function test_draft_revision_isolation_generation_and_publication(): void
    {
        [$draw, $draft] = $this->setupDraw();
        $this->get(route('flexible-monrad.show', $draw))->assertRedirect(route('backend.draw.roundrobin.show', $draw));
        $this->putJson(route('flexible-monrad.save', $draw), ['draft' => $draft, 'revision' => 0])->assertOk()->assertJsonPath('revision', 1);
        $this->putJson(route('flexible-monrad.save', $draw), ['draft' => $draft, 'revision' => 0])->assertConflict();
        $this->get(route('public.flexible-monrad.show', $draw))->assertRedirect(route('backend.draw.roundrobin.show', $draw));
        $this->postJson(route('flexible-monrad.generate', $draw), ['revision' => 1])->assertOk()->assertJsonPath('generated', true);
        $this->assertSame(4, $draw->drawFixtures()->count());
        $this->postJson(route('flexible-monrad.generate', $draw), ['revision' => 2])->assertOk();
        $this->assertSame(4, $draw->drawFixtures()->count());
        $this->postJson(route('flexible-monrad.publish', $draw), ['revision' => 2, 'published' => true])->assertOk();
        $this->get(route('public.flexible-monrad.show', $draw))->assertOk();
        $this->putJson(route('flexible-monrad.save', $draw), ['draft' => $draft, 'revision' => 3])->assertForbidden();
    }

    public function test_unpublishing_retains_the_flexible_monrad_schedule_for_authorized_preview(): void
    {
        [$draw, $draft] = $this->setupDraw();
        $service = app(FlexibleMonradService::class);
        $service->save($draw, $draft, 0);
        $service->generate($draw, 1);
        $draw->update(['published' => true, 'oop_published' => true]);

        $service->publish($draw, 2, false);

        $draw->refresh();
        $this->assertFalse((bool) $draw->published);
        $this->assertTrue((bool) $draw->oop_published);
    }

    public function test_real_draw_players_link_to_a_signed_name_only_public_profile(): void
    {
        [$draw, $draft, $registrations] = $this->setupDraw();
        $player = Player::factory()->create([
            'name' => 'Privacy', 'surname' => 'Safe',
            'email' => 'private@example.test', 'cellNr' => '0821234567', 'dateOfBirth' => '2010-04-03',
        ]);
        $registrations[0]->players()->attach($player);
        $service = app(FlexibleMonradService::class);
        $service->save($draw, $draft, 0);
        $service->generate($draw, 1);
        $draw->update(['published' => true]);

        $statePlayer = $service->state($draw)['players']->firstWhere('id', $registrations[0]->id);
        $this->assertCount(1, $statePlayer['profiles']);
        $this->assertSame('Privacy Safe', $statePlayer['profiles'][0]['name']);
        $this->assertSame([], $service->state($draw)['players']->firstWhere('id', $registrations[1]->id)['profiles']);

        $signedUrl = URL::signedRoute('public.player.profile', $player);
        $this->get($signedUrl)
            ->assertOk()
            ->assertSee('Privacy Safe')
            ->assertDontSee('private@example.test')
            ->assertDontSee('0821234567')
            ->assertDontSee('2010-04-03');
        $this->get(route('public.player.profile', $player))->assertForbidden();
    }

    public function test_admin_can_publish_and_open_a_schedule_preview_while_guests_cannot_open_the_draft_draw(): void
    {
        [$draw] = $this->setupScheduledDraw();

        $this->postJson(route('draw.toggle.publish.schedule', $draw))
            ->assertOk()
            ->assertJsonPath('oop_published', true)
            ->assertJsonPath('preview_only', true);

        $previewResponse = $this->get(route('public.flexible-monrad.show', $draw))
            ->assertOk()
            ->assertSee('2026-09-05 08:00:00');
        $this->assertStringContainsString('private', (string) $previewResponse->headers->get('Cache-Control'));
        $this->assertStringContainsString('no-store', (string) $previewResponse->headers->get('Cache-Control'));

        auth()->logout();
        $this->get(route('public.flexible-monrad.show', $draw))->assertForbidden();
    }

    public function test_super_user_sees_private_saved_times_on_the_public_bracket_without_publishing_or_leaking_them(): void
    {
        [$draw, $record] = $this->setupScheduledDraw();
        $admin = auth()->user();
        $draw->update(['published' => true]);
        $publication = app(\App\Services\Scheduling\SchedulePublicationService::class);
        $publication->publish($draw->event, ['draw_id' => $draw->id]);
        $fixtureId = $record->fixture_map['main_a'];
        $slot = \App\Models\OrderOfPlay::where('fixture_id', $fixtureId)->sole();
        $slot->update(['time' => '2026-09-06 14:45:00', 'court' => '8']);
        $before = DB::table('published_schedule_assignments')->get()->toJson();
        Role::firstOrCreate(['name' => 'super-user', 'guard_name' => 'web']);
        $super = User::factory()->create()->assignRole('super-user');

        $response = $this->actingAs($super)->get(route('public.flexible-monrad.show', $draw))->assertOk();
        $matches = $response->viewData('config')['state']['matches'];
        $match = collect($matches)->firstWhere('id', $fixtureId);
        $this->assertSame('2026-09-06 14:45:00', $match['schedule']['time']);
        $this->assertTrue($match['schedule']['preview']);
        $unchanged = collect($matches)->firstWhere('id', $record->fixture_map['main_b']);
        $this->assertArrayNotHasKey('preview', $unchanged['schedule']);
        $this->assertStringContainsString('no-store', $response->headers->get('Cache-Control'));
        $this->assertStringContainsString('private', $response->headers->get('Cache-Control'));

        $otherSlot = \App\Models\OrderOfPlay::where('fixture_id', $record->fixture_map['main_b'])->sole();
        $otherSlot->update(['court' => '7']);
        $courtPreview = $this->get(route('public.flexible-monrad.show', $draw))->assertOk();
        $courtMatch = collect($courtPreview->viewData('config')['state']['matches'])->firstWhere('id', $otherSlot->fixture_id);
        $this->assertTrue($courtMatch['schedule']['preview']);
        $sameNameVenue = DB::table('venues')->insertGetId(['name' => 'Shared courts', 'event_id' => $draw->event_id]);
        $otherSlot->update(['court' => '1', 'venue_id' => $sameNameVenue]);
        $venuePreview = $this->get(route('public.flexible-monrad.show', $draw))->assertOk();
        $venueMatch = collect($venuePreview->viewData('config')['state']['matches'])->firstWhere('id', $otherSlot->fixture_id);
        $this->assertTrue($venueMatch['schedule']['preview']);

        foreach ([$admin, User::factory()->create(), null] as $viewer) {
            if ($viewer) $this->actingAs($viewer); else auth()->logout();
            $public = $this->get(route('public.flexible-monrad.show', $draw))->assertOk();
            $public->assertDontSee('2026-09-06 14:45:00')->assertDontSee('"preview":true', false);
            $publicMatch = collect($public->viewData('config')['state']['matches'])->firstWhere('id', $fixtureId);
            $this->assertSame('2026-09-05 08:00:00', $publicMatch['schedule']['time']);
        }
        $this->assertSame($before, DB::table('published_schedule_assignments')->get()->toJson());
        $this->assertSame('2026-09-06 14:45:00', $slot->fresh()->time);
    }

    public function test_super_user_preview_works_when_no_times_are_published_and_rejects_foreign_draw_slots(): void
    {
        [$draw, $record] = $this->setupScheduledDraw();
        $draw->update(['published' => true, 'oop_published' => false]);
        Role::firstOrCreate(['name' => 'super-user', 'guard_name' => 'web']);
        $this->actingAs(User::factory()->create()->assignRole('super-user'));
        $url = route('public.flexible-monrad.show', $draw);
        $response = $this->get($url)->assertOk()->assertSee('id="fm-timetable"', false);
        $match = collect($response->viewData('config')['state']['matches'])->firstWhere('id', $record->fixture_map['main_a']);
        $this->assertTrue($match['schedule']['preview']);
        $this->assertFalse($match['schedule_hidden']);
        $foreign = Draw::factory()->create();
        \App\Models\OrderOfPlay::where('fixture_id', $record->fixture_map['main_a'])
            ->update(['draw_id' => $foreign->id, 'time' => '2026-09-07 17:43:00']);
        $this->get($url)->assertOk()->assertDontSee('2026-09-07 17:43:00');
        auth()->logout();
        $this->get($url)->assertOk()->assertDontSee('2026-09-05 08:00:00')->assertDontSee('"preview":true', false);
        $this->assertDatabaseCount('published_schedule_assignments', 0);
        $this->assertFalse((bool) $draw->fresh()->oop_published);
    }

    public function test_workspace_shows_the_active_series_ranking_for_the_draw_category(): void
    {
        [$draw, $draft] = $this->setupDraw();
        app(FlexibleMonradService::class)->save($draw, $draft, 0);
        $series = Series::factory()->create(['name' => 'CAT Tennis Series', 'year' => 2026]);
        $category = Category::factory()->create(['name' => 'Boys U14']);
        $draw->event->update(['series_id' => $series->id]);
        $draw->categoryEvent->update(['category_id' => $category->id]);
        $list = RankingList::factory()->create(['series_id' => $series->id, 'category_id' => $category->id]);
        $first = Player::factory()->create(['name' => 'Alex', 'surname' => 'Topseed']);
        $second = Player::factory()->create(['name' => 'Blake', 'surname' => 'Second']);
        $otherCategory = Category::factory()->create(['name' => 'Girls U14']);

        foreach ([
            [$first, 1, 320, $category->id, $list->id],
            [$second, 2, 275, $category->id, $list->id],
            [Player::factory()->create(['name' => 'Other', 'surname' => 'Category']), 1, 500, $otherCategory->id, null],
        ] as [$player, $position, $points, $categoryId, $rankingListId]) {
            SeriesRanking::create([
                'series_id' => $series->id,
                'ranking_list_id' => $rankingListId,
                'category_id' => $categoryId,
                'player_id' => $player->id,
                'rank_position' => $position,
                'total_points' => $points,
                'status' => 'reviewed',
                'run_id' => 'current-run',
            ]);
        }

        SeriesRanking::create([
            'series_id' => $series->id,
            'ranking_list_id' => $list->id,
            'category_id' => $category->id,
            'player_id' => Player::factory()->create(['name' => 'Old', 'surname' => 'Snapshot'])->id,
            'rank_position' => 1,
            'total_points' => 999,
            'status' => 'archived',
            'run_id' => 'old-run',
        ]);

        $this->get(route('backend.draw.roundrobin.show', $draw))
            ->assertOk()
            ->assertSee('Boys U14 rankings')
            ->assertSee('CAT Tennis Series')
            ->assertSee('Reviewed')
            ->assertSeeInOrder(['Alex Topseed', 'Blake Second'])
            ->assertDontSee('Other Category')
            ->assertDontSee('Old Snapshot');
    }

    public function test_foreign_withdrawn_duplicate_and_overlapping_assignments_are_rejected(): void
    {
        [$draw, $draft, $players] = $this->setupDraw();
        $foreign = Registration::factory()->create();
        $bad = $draft; $bad['slots']['aa']['id'] = $foreign->id;
        $this->putJson(route('flexible-monrad.save', $draw), ['draft' => $bad, 'revision' => 0])->assertUnprocessable();
        $bad = $draft; $bad['slots']['aa']['id'] = $players[1]->id;
        $this->putJson(route('flexible-monrad.save', $draw), ['draft' => $bad, 'revision' => 0])->assertUnprocessable();
        $bad = $draft; $bad['slots']['a'] = ['type' => 'bye'];
        $this->putJson(route('flexible-monrad.save', $draw), ['draft' => $bad, 'revision' => 0])->assertUnprocessable();
        DB::table('category_event_registrations')->where('registration_id', $players[0]->id)->update(['status' => 'withdrawn']);
        $this->putJson(route('flexible-monrad.save', $draw), ['draft' => $draft, 'revision' => 0])->assertUnprocessable();
        $this->assertDatabaseCount('flexible_monrad_draws', 0);
    }

    public function test_unpaid_duplicate_registration_for_the_same_player_is_excluded(): void
    {
        [$draw, , $players] = $this->setupDraw();
        $paid = $players->first();
        $unpaidDuplicate = Registration::factory()->create();
        $unpaidDuplicate->players()->sync($paid->players()->pluck('players.id'));
        $unpaidDuplicate->categoryEvents()->attach($draw->category_event_id, [
            'status' => 'active',
            'payment_status_id' => 0,
        ]);

        $state = app(FlexibleMonradService::class)->state($draw);

        $this->assertCount(4, $state['players']);
        $this->assertTrue($state['players']->contains('id', $paid->id));
        $this->assertFalse($state['players']->contains('id', $unpaidDuplicate->id));
        $this->assertFalse(app(FlexibleMonradService::class)->eligible($draw)
            ->where('registrations.id', $unpaidDuplicate->id)->exists());
    }

    public function test_unassigned_slots_are_not_byes_and_other_event_admin_cannot_edit(): void
    {
        [$draw, $draft] = $this->setupDraw();
        unset($draft['slots']['aa']);
        $this->putJson(route('flexible-monrad.save', $draw), ['draft' => $draft, 'revision' => 0])->assertOk();
        $this->postJson(route('flexible-monrad.generate', $draw), ['revision' => 1])->assertUnprocessable();
        $this->assertSame(0, $draw->drawFixtures()->count());
        $other = User::factory()->create()->assignRole('admin');
        $this->actingAs($other)->get(route('flexible-monrad.show', $draw))->assertForbidden();
        $this->putJson(route('flexible-monrad.save', $draw), ['draft' => $draft, 'revision' => 1])->assertForbidden();
    }

    public function test_published_scoring_both_paths_idempotency_and_guarded_correction(): void
    {
        [$draw, $draft, $players] = $this->setupDraw();
        $service = app(FlexibleMonradService::class);
        $service->save($draw, $draft, 0); $record = $service->generate($draw, 1);
        $service->publish($draw, 2, true);
        $a = $record->fixture_map['main_a']; $b = $record->fixture_map['main_b']; $final = $record->fixture_map['main_final'];
        $url = fn ($id) => route('flexible-monrad.score', [$draw, $id]);
        $this->putJson($url($final), ['revision' => 3, 'sets' => [[6, 2]]])->assertUnprocessable();
        $this->putJson($url($a), ['revision' => 3, 'sets' => [[6, 2]]])->assertOk()->assertJsonPath('revision', 4);
        $this->putJson($url($a), ['revision' => 4, 'sets' => [[6, 2]]])->assertOk()->assertJsonPath('revision', 4);
        $this->assertSame(1, Fixture::find($a)->fixtureResults()->count());
        $this->putJson($url($b), ['revision' => 4, 'sets' => [[6, 2]]])->assertOk();
        $this->assertSame($players[0]->id, Fixture::find($final)->registration1_id);
        $placement = $draw->drawFixtures()->whereNotIn('id', [$a, $b, $final])->firstOrFail();
        $this->assertEquals([$players[1]->id, $players[3]->id], [$placement->registration1_id, $placement->registration2_id]);
        $this->putJson($url($final), ['revision' => 5, 'sets' => [[6, 3]]])->assertOk();
        $this->putJson($url($placement->id), ['revision' => 6, 'sets' => [[6, 4]]])->assertOk();
        $this->putJson($url($a), ['revision' => 7, 'sets' => [[2, 6]]])->assertConflict();
        $this->assertSame($players[0]->id, Fixture::find($final)->winner_registration);
        $this->putJson($url($a), ['revision' => 7, 'sets' => [[2, 6]], 'reset_dependents' => true])->assertOk();
        $this->assertNull(Fixture::find($final)->winner_registration);
        $this->assertSame(0, $placement->fixtureResults()->count());
        $this->assertSame($players[1]->id, Fixture::find($final)->registration1_id);
        $foreign = Fixture::factory()->create();
        $this->putJson($url($foreign->id), ['revision' => 8, 'sets' => [[6, 2]]])->assertNotFound();
        $draw->update(['locked' => true]);
        $this->putJson($url($b), ['revision' => 8, 'sets' => null])->assertForbidden();
    }

    public function test_reopen_preserves_assignments_and_legacy_mutations_are_blocked(): void
    {
        [$draw, $draft] = $this->setupDraw();
        $service = app(FlexibleMonradService::class);
        $service->save($draw, $draft, 0); $record = $service->generate($draw, 1);
        $this->postJson(route('draws.players.update', $draw), ['players' => []])->assertConflict();
        $this->postJson(route('draw.toggle.publish', $draw))->assertConflict();
        $this->postJson(route('flexible-monrad.reopen', $draw), ['revision' => 2])->assertOk()->assertJsonPath('generated', false);
        $this->assertSame(0, $draw->drawFixtures()->count());
        $this->assertEquals($draft + ['mode' => 'custom_monrad', 'seeds' => [], 'show_seeds_publicly' => false, 'seed_layout' => false], FlexibleMonradDraw::where('draw_id', $draw->id)->first()->draft);
        $record = $service->generate($draw, 3);
        $service->score($draw, $record->fixture_map['main_a'], [[6, 2]], 4, false);
        $this->postJson(route('flexible-monrad.reopen', $draw), ['revision' => 5])->assertConflict();
        $this->assertSame(4, $draw->drawFixtures()->count());
    }

    public function test_scheduled_draw_reopen_requires_current_confirmation_and_preserves_other_draws(): void
    {
        [$draw, $draft] = $this->setupDraw();
        $service = app(FlexibleMonradService::class);
        $service->save($draw, $draft, 0);
        $record = $service->generate($draw, 1);
        $fixtureId = $record->fixture_map['main_a'];
        $venue = \App\Models\Venue::forceCreate(['name' => 'Rebuild courts']);
        $slot = \App\Models\OrderOfPlay::create(['fixture_id' => $fixtureId, 'draw_id' => $draw->id,
            'venue_id' => $venue->id, 'court' => '1', 'time' => '2026-11-14 09:00:00']);
        $otherDraw = Draw::factory()->create(['event_id' => Event::factory()->create()->id]);
        $other = Fixture::factory()->create(['draw_id' => $otherDraw->id]);
        $otherSlot = \App\Models\OrderOfPlay::create(['fixture_id' => $other->id, 'draw_id' => $other->draw_id,
            'venue_id' => $venue->id, 'court' => '2', 'time' => '2026-11-14 09:00:00']);
        foreach ([$slot, $otherSlot] as $booking) {
            DB::table('schedules')->insert(['fixture_id' => $booking->fixture_id, 'draw_id' => $booking->draw_id,
                'venue_id' => $venue->id, 'time' => $booking->time]);
            DB::table('published_schedule_assignments')->insert(['event_id' => Fixture::findOrFail($booking->fixture_id)->draw->event_id,
                'draw_id' => $booking->draw_id, 'fixture_kind' => 'individual', 'fixture_id' => $booking->fixture_id,
                'venue_id' => $venue->id, 'court' => $booking->court, 'scheduled_at' => $booking->time, 'published_at' => now()]);
        }
        $url = route('flexible-monrad.reopen', $draw);
        $preview = $this->postJson($url, ['revision' => 2])->assertConflict();
        $this->assertSame(4, $draw->drawFixtures()->count());
        $this->assertDatabaseHas('order_of_plays', ['id' => $slot->id]);
        $token = $preview->json('schedule_confirmation');
        $slot->update(['court' => '3']);
        $current = $this->postJson($url, ['revision' => 2, 'schedule_confirmation' => $token])->assertConflict();
        $this->assertNotSame($token, $current->json('schedule_confirmation'));
        $this->assertDatabaseHas('order_of_plays', ['id' => $slot->id]);
        $this->postJson($url, ['revision' => 2, 'schedule_confirmation' => $current->json('schedule_confirmation')])
            ->assertOk()->assertJsonPath('generated', false)->assertJsonPath('revision', 3);
        $this->assertSame(0, $draw->drawFixtures()->count());
        $this->assertDatabaseMissing('order_of_plays', ['id' => $slot->id]);
        $this->assertDatabaseHas('order_of_plays', ['id' => $otherSlot->id]);
        foreach (['schedules', 'published_schedule_assignments'] as $table) {
            $this->assertDatabaseMissing($table, ['fixture_id' => $fixtureId]);
            $this->assertDatabaseHas($table, ['fixture_id' => $other->id]);
        }
        $this->assertDatabaseHas('fixtures', ['id' => $other->id]);
        $this->postJson($url, ['revision' => 2, 'schedule_confirmation' => $current->json('schedule_confirmation')])->assertConflict();
        $service->generate($draw->fresh(), 3);
        $this->assertSame(4, $draw->drawFixtures()->count());
    }

    public function test_scheduled_reopen_confirmation_cannot_bypass_actor_or_new_result_guards(): void
    {
        [$draw, $draft] = $this->setupDraw();
        $admin = auth()->user();
        $service = app(FlexibleMonradService::class);
        $service->save($draw, $draft, 0);
        $record = $service->generate($draw, 1);
        $fixture = Fixture::findOrFail($record->fixture_map['main_a']);
        $venue = \App\Models\Venue::forceCreate(['name' => 'Confirmed edit courts']);
        $slot = \App\Models\OrderOfPlay::create(['fixture_id' => $fixture->id, 'draw_id' => $draw->id,
            'venue_id' => $venue->id, 'court' => '1', 'time' => '2026-11-14 09:00:00']);
        $url = route('flexible-monrad.reopen', $draw);
        $token = $this->postJson($url, ['revision' => 2])->assertConflict()->json('schedule_confirmation');
        $outsider = User::factory()->create()->assignRole('admin');
        $this->actingAs($outsider)->postJson($url, ['revision' => 2, 'schedule_confirmation' => $token])->assertForbidden();
        DB::table('event_admins')->insert(['event_id' => $draw->event_id, 'user_id' => $outsider->id]);
        $this->postJson($url, ['revision' => 2, 'schedule_confirmation' => $token])->assertConflict();
        $this->actingAs($admin);
        $fixture->fixtureResults()->create(['set_nr' => 1, 'registration1_score' => 1, 'registration2_score' => 0]);
        $this->postJson($url, ['revision' => 2, 'schedule_confirmation' => $token])->assertConflict();
        $this->assertDatabaseHas('order_of_plays', ['id' => $slot->id]);
        $this->assertSame(4, $draw->drawFixtures()->count());
        $this->assertSame(1, $fixture->fixtureResults()->count());
    }

    public function test_mixed_round_generation_uses_correct_direct_slots_and_public_view_hides_unassigned_players(): void
    {
        [$draw, , $players] = $this->setupDraw();
        foreach (Registration::factory()->count(19)->create() as $player) {
            $player->categoryEvents()->attach($draw->category_event_id, [
                'status' => 'registered',
                'payment_status_id' => 1,
            ]);
            $players->push($player);
        }
        $draft = \Tests\Unit\FlexibleMonradCompilerTest::mixedDraft();
        foreach ($draft['slots'] as &$slot) $slot['id'] = $players[$slot['id'] - 1]->id;
        unset($slot);
        $service = app(FlexibleMonradService::class);
        $service->save($draw, $draft, 0); $record = $service->generate($draw, 1);
        $this->assertSame(45, $draw->drawFixtures()->count());
        $qf = Fixture::findOrFail($record->fixture_map['main_aa']);
        $this->assertSame($players[0]->id, $qf->registration1_id);
        $this->assertNull($qf->registration2_id);
        $record = $service->score($draw, $record->fixture_map['main_aabb'], [[6, 1]], 2, false);
        $record = $service->score($draw, $record->fixture_map['main_aab'], [[6, 1]], $record->revision, false);
        $this->assertSame($players[0]->id, $qf->fresh()->registration1_id);
        $this->assertSame($players[2]->id, $qf->fresh()->registration2_id);
        $service->publish($draw, $record->revision, true);
        auth()->logout();
        $response = $this->get(route('public.flexible-monrad.show', $draw))->assertOk();
        $response->assertDontSee('Manage players');
        $response->assertDontSee('"id":'.$players[22]->id.',"name"', false);
        $this->assertSame(45, $draw->drawFixtures()->count());
    }

    public function test_legacy_score_requests_cannot_write_before_rejection(): void
    {
        [$draw, $draft] = $this->setupDraw();
        $service = app(FlexibleMonradService::class);
        $service->save($draw, $draft, 0);
        $record = $service->generate($draw, 1);
        $id = $record->fixture_map['main_a'];
        $service->score($draw, $id, [[6, 2]], 2, false);
        foreach (['individual', 'individualNew'] as $type) {
            $before = Fixture::findOrFail($id)->getAttributes();
            $results = Fixture::findOrFail($id)->fixtureResults->toArray();
            $this->postJson(route('draw.insert.result'), ['type' => $type, 'fixture_id' => $id,
                'set_player1' => [2], 'set_player2' => [6], 'sets' => [['player1' => 2, 'player2' => 6]]])->assertConflict();
            $this->assertEquals($before, Fixture::findOrFail($id)->getAttributes());
            $this->assertEquals($results, Fixture::findOrFail($id)->fixtureResults->toArray());
            $this->assertSame(3, $record->fresh()->revision);
        }
    }

    public function test_venues_remain_editable_but_bracket_mutations_and_unauthorized_changes_are_blocked(): void
    {
        [$draw, $draft] = $this->setupDraw();
        $admin = auth()->user();
        app(FlexibleMonradService::class)->save($draw, $draft, 0);
        $venue = DB::table('venues')->insertGetId(['name' => 'Monrad courts', 'event_id' => $draw->event_id]);
        $this->postJson(route('backend.draw.venues.store', $draw), ['venue_id' => [$venue], 'num_courts' => [3]])->assertRedirect();
        $this->assertDatabaseHas('draw_venues', ['draw_id' => $draw->id, 'venue_id' => $venue, 'num_courts' => 3]);
        $this->deleteJson(route('remove.venue.draw', $draw), ['venue' => $venue])->assertOk();
        $this->postJson(route('add.venue.draw', $draw), ['venue' => $venue, 'numCourts' => 2])->assertOk();
        $this->post(route('save.draw.venues'), ['draw' => $draw->id, 'venues' => [$venue]])->assertRedirect();
        $this->postJson(route('draws.players.update', $draw), ['players' => []])->assertConflict();
        $this->actingAs(User::factory()->create()->assignRole('admin'))
            ->postJson(route('backend.draw.venues.store', $draw), ['venue_id' => [$venue], 'num_courts' => [1]])->assertForbidden();
        $this->actingAs($admin);
        $draw->update(['locked' => true]);
        $this->postJson(route('backend.draw.venues.store', $draw), ['venue_id' => [$venue], 'num_courts' => [1]])->assertForbidden();
    }

    public function test_withdrawal_preserves_results_names_and_unrelated_scoring_with_walkovers(): void
    {
        [$draw, $draft, $players] = $this->setupDraw();
        $service = app(FlexibleMonradService::class);
        $service->save($draw, $draft, 0);
        $record = $service->generate($draw, 1);
        $a = $record->fixture_map['main_a']; $b = $record->fixture_map['main_b']; $final = $record->fixture_map['main_final'];
        $service->score($draw, $a, [[6, 2]], 2, false);
        $original = Fixture::findOrFail($a)->fixtureResults->toArray();
        $this->withdrawRegistration($draw, $players[0]->id);
        // Reading projects the new paths but must never write fixtures or revisions.
        $before = $draw->drawFixtures()->get()->toArray();
        $state = $service->state($draw);
        $this->assertTrue($state['withdrawals_pending']);
        $this->assertSame($players[0]->displayName(), $state['players']->firstWhere('id', $players[0]->id)['name']);
        $this->assertTrue($state['players']->firstWhere('id', $players[0]->id)['withdrawn']);
        $this->assertEquals($before, $draw->drawFixtures()->get()->toArray());
        $this->putJson(route('flexible-monrad.score', [$draw, $b]), ['revision' => 3, 'sets' => [[6, 3]]])
            ->assertOk()->assertJsonPath('revision', 4)->assertJsonPath('matches.main_final.automatic', 'walkover');
        $this->assertEquals($original, Fixture::findOrFail($a)->fixtureResults->toArray());
        $this->assertSame($players[2]->id, Fixture::findOrFail($final)->winner_registration);
        $this->assertSame(0, Fixture::findOrFail($final)->fixtureResults()->count());
        $this->assertDatabaseMissing('draw_registrations', ['draw_id' => $draw->id, 'registration_id' => $players[0]->id]);
        // Clearing an old result is permitted and recomputes automatic paths.
        $this->putJson(route('flexible-monrad.score', [$draw, $a]), ['revision' => 4, 'sets' => null])
            ->assertOk()->assertJsonPath('matches.main_a.automatic', 'walkover')
            ->assertJsonPath('matches.main_final.automatic', null);
        $this->assertSame($players[1]->id, Fixture::findOrFail($final)->registration1_id);
        $this->assertNull(Fixture::findOrFail($final)->winner_registration);
    }

    public function test_player_withdrawal_after_publication_is_flagged_until_admin_chooses_late_withdrawal(): void
    {
        [$draw, $draft, $players] = $this->setupDraw();
        $service = app(FlexibleMonradService::class);
        $service->save($draw, $draft, 0);
        $record = $service->generate($draw, 1);
        $service->publish($draw, 2, true);

        $playerUser = User::factory()->create();
        $entry = CategoryEventRegistration::query()
            ->where('category_event_id', $draw->category_event_id)
            ->where('registration_id', $players[0]->id)
            ->firstOrFail();
        $entry->update(['user_id' => $playerUser->id]);
        $draw->categoryEvent->update(['locked_at' => now()]);

        app(EntryService::class)->withdrawEntry($entry->fresh(), $playerUser);

        $state = $service->state($draw->fresh());
        $statePlayer = $state['players']->firstWhere('id', $players[0]->id);
        $this->assertTrue($statePlayer['withdrawn']);
        $this->assertTrue($statePlayer['late_withdrawal']);
        $this->assertTrue($state['withdrawals_pending']);
        $matches = (array) $state['matches'];
        $this->assertSame($players[0]->id, $matches['main_a']['pending_withdrawal_players'][0]);
        $this->assertNull($matches['main_a']['winner']);
        $this->assertDatabaseHas('category_event_registrations', [
            'id' => $entry->id,
            'status' => 'withdrawn',
            'withdrawn_by' => $playerUser->id,
        ]);

        $pendingRecord = FlexibleMonradDraw::where('draw_id', $draw->id)->firstOrFail();
        $this->assertArrayHasKey((string) $players[0]->id, $pendingRecord->graph['late_withdrawals']);
        $this->assertNotContains($players[0]->id, $pendingRecord->graph['withdrawn'] ?? []);

        $service->reconcileWithdrawals($draw->fresh(), $pendingRecord->revision);

        $resolvedRecord = $pendingRecord->fresh();
        $this->assertContains($players[0]->id, $resolvedRecord->graph['withdrawn']);
        $resolvedMatches = (array) $service->state($draw->fresh())['matches'];
        $this->assertSame($players[0]->id, $resolvedMatches['main_a']['withdrawn_players'][0]);
        $this->assertSame($players[1]->id, $resolvedMatches['main_a']['winner']);
        $this->assertNull($resolvedMatches['place_3']['withdrawn_players'][0]);
        $this->assertTrue($resolvedMatches['place_3']['byes'][0]);
        $this->assertSame($players[1]->id, Fixture::findOrFail($record->fixture_map['main_a'])->winner_registration);

        $script = file_get_contents(public_path('js/flexible-monrad.js'));
        $styles = file_get_contents(public_path('css/flexible-monrad.css'));
        $this->assertStringContainsString("player.late_withdrawal ? 'LW' : 'W'", $script);
        $this->assertStringContainsString("'Late withdrawal (LW)'", $script);
        $this->assertStringContainsString('background: #dc3545;', $styles);
    }

    public function test_admin_withdrawal_after_publication_has_the_same_late_withdrawal_alarm(): void
    {
        [$draw, $draft, $players] = $this->setupDraw();
        $service = app(FlexibleMonradService::class);
        $service->save($draw, $draft, 0);
        $service->generate($draw, 1);
        $service->publish($draw, 2, true);

        $entry = CategoryEventRegistration::query()
            ->where('category_event_id', $draw->category_event_id)
            ->where('registration_id', $players[0]->id)
            ->firstOrFail();
        app(EntryService::class)->withdrawEntryAsAdmin($entry, auth()->user());

        $record = FlexibleMonradDraw::where('draw_id', $draw->id)->firstOrFail();
        $statePlayer = $service->state($draw->fresh())['players']->firstWhere('id', $players[0]->id);
        $this->assertTrue($statePlayer['late_withdrawal']);
        $this->assertTrue($service->state($draw->fresh())['withdrawals_pending']);
        $this->assertSame('admin', $record->graph['late_withdrawals'][$players[0]->id]['initiated_by']);
    }

    public function test_dashboard_detects_an_existing_published_draw_withdrawal_without_a_new_marker(): void
    {
        [$draw, $draft, $players] = $this->setupDraw();
        $draw->event->update(['eventType' => 6]);
        $service = app(FlexibleMonradService::class);
        $service->save($draw, $draft, 0);
        $service->generate($draw, 1);
        $service->publish($draw, 2, true);

        DB::table('category_event_registrations')
            ->where('category_event_id', $draw->category_event_id)
            ->where('registration_id', $players[0]->id)
            ->update(['status' => 'withdrawn', 'withdrawn_at' => now()]);

        $this->assertArrayNotHasKey('late_withdrawals', FlexibleMonradDraw::where('draw_id', $draw->id)->firstOrFail()->graph);
        $this->get(route('headOffice.show', $draw->event_id))
            ->assertOk()
            ->assertSee('draw-attention-badge', false)
            ->assertSee('1 late withdrawal');
    }

    public function test_double_withdrawal_waits_for_unresolved_opponents_and_reconciliation_is_guarded(): void
    {
        [$draw, $draft, $players] = $this->setupDraw();
        $admin = auth()->user();
        $service = app(FlexibleMonradService::class);
        $service->save($draw, $draft, 0); $record = $service->generate($draw, 1);
        $this->withdrawRegistration($draw, $players[0]->id);
        $this->withdrawRegistration($draw, $players[1]->id);
        $url = route('flexible-monrad.withdrawals', $draw);
        $this->actingAs(User::factory()->create()->assignRole('admin'))->postJson($url, ['revision' => 2])->assertForbidden();
        $this->actingAs($admin)->postJson($url, ['revision' => 1])->assertConflict();
        $this->postJson($url, ['revision' => 2])->assertOk()->assertJsonPath('revision', 3)
            ->assertJsonPath('matches.main_a.automatic', 'void')
            ->assertJsonPath('matches.main_final.automatic', null);
        $this->postJson($url, ['revision' => 3])->assertOk()->assertJsonPath('revision', 3);
        $this->putJson(route('flexible-monrad.score', [$draw, $record->fixture_map['main_b']]), ['revision' => 3, 'sets' => [[6, 1]]])
            ->assertOk()->assertJsonPath('matches.main_final.automatic', 'walkover');
        $state = $service->state($draw);
        $this->assertCount(2, array_filter($state['positions'], fn ($p) => $p['vacant']));
        $draw->update(['locked' => true]);
        $this->postJson($url, ['revision' => 4])->assertForbidden();
    }

    public function test_withdrawal_correction_still_requires_reset_of_played_descendants(): void
    {
        [$draw, $draft, $players] = $this->setupDraw();
        $service = app(FlexibleMonradService::class);
        $service->save($draw, $draft, 0); $record = $service->generate($draw, 1);
        $a = $record->fixture_map['main_a']; $b = $record->fixture_map['main_b'];
        $service->score($draw, $a, [[6, 2]], 2, false);
        $service->score($draw, $b, [[6, 2]], 3, false);
        $service->score($draw, $record->fixture_map['main_final'], [[6, 2]], 4, false);
        $this->withdrawRegistration($draw, $players[0]->id);
        $url = route('flexible-monrad.score', [$draw, $a]);
        $this->putJson($url, ['revision' => 5, 'sets' => null])->assertConflict();
        $this->assertSame(1, Fixture::findOrFail($record->fixture_map['main_final'])->fixtureResults()->count());
        $this->putJson($url, ['revision' => 5, 'sets' => null, 'reset_dependents' => true])->assertOk();
        $this->assertSame(0, Fixture::findOrFail($record->fixture_map['main_final'])->fixtureResults()->count());
        $this->assertSame($players[1]->id, Fixture::findOrFail($record->fixture_map['main_final'])->registration1_id);
    }

    private function withdrawRegistration(Draw $draw, int $registration): void
    {
        // Flexible Monrad retains its generated fixtures until the operator
        // chooses either walkovers or a category-scoped redraw.
        DB::table('category_event_registrations')->where('registration_id', $registration)
            ->where('category_event_id', $draw->category_event_id)->update(['status' => 'withdrawn']);
    }

    public function test_withdrawal_reconciliation_is_category_scoped_and_removes_only_closed_match_schedules(): void
    {
        [$draw, $draft, $players] = $this->setupDraw();
        $service = app(FlexibleMonradService::class);
        $service->save($draw, $draft, 0); $record = $service->generate($draw, 1);
        $otherCategory = CategoryEvent::factory()->create(['event_id' => $draw->event_id]);
        $players[0]->categoryEvents()->attach($otherCategory->id, [
            'status' => 'withdrawn',
            'payment_status_id' => 1,
        ]);
        $this->assertSame(2, $service->reconcileWithdrawals($draw, 2)->revision);
        $a = $record->fixture_map['main_a']; $b = $record->fixture_map['main_b'];
        foreach ([$a, $b] as $id) DB::table('schedules')->insert([
            'fixture_id' => $id, 'draw_id' => $draw->id, 'venue_id' => 1, 'time' => now(),
        ]);
        $this->withdrawRegistration($draw, $players[0]->id);
        $service->reconcileWithdrawals($draw, 2);
        $this->assertDatabaseMissing('schedules', ['fixture_id' => $a, 'draw_id' => $draw->id]);
        $this->assertDatabaseHas('schedules', ['fixture_id' => $b, 'draw_id' => $draw->id]);
        $this->assertSame($players[1]->id, Fixture::findOrFail($a)->winner_registration);
        $this->assertSame(0, Fixture::findOrFail($a)->fixtureResults()->count());
        $this->assertCount(4, $service->state($draw)['players']);
        $this->postJson(route('flexible-monrad.publish', $draw), ['revision' => 3, 'published' => true])->assertOk();
        auth()->logout();
        $this->get(route('public.flexible-monrad.show', $draw))->assertOk()
            ->assertSee($players[0]->displayName())->assertSee('"withdrawn":true', false)->assertDontSee('Manage draw');
    }

    public function test_all_inactive_entry_states_are_excluded_from_monrad(): void
    {
        foreach (['withdrawn_pending_refund', 'withdrawn_refunded', 'refund_requested', 'refunded', 'cancelled'] as $status) {
            [$draw, $draft, $players] = $this->setupDraw();
            $service = app(FlexibleMonradService::class);
            $service->save($draw, $draft, 0); $record = $service->generate($draw, 1);
            DB::table('category_event_registrations')->where('category_event_id', $draw->category_event_id)
                ->where('registration_id', $players[0]->id)->update(['status' => $status]);
            $this->assertFalse($service->eligible($draw)->where('registrations.id', $players[0]->id)->exists(), $status);
            $this->assertTrue($service->state($draw)['players']->firstWhere('id', $players[0]->id)['withdrawn'], $status);
            $this->putJson(route('flexible-monrad.score', [$draw, $record->fixture_map['main_a']]), ['revision' => 2, 'sets' => [[6, 2]]])->assertUnprocessable();
            $service->score($draw, $record->fixture_map['main_b'], [[6, 2]], 2, false);
            $this->assertSame($players[1]->id, Fixture::findOrFail($record->fixture_map['main_final'])->registration1_id);
            $this->assertDatabaseMissing('draw_registrations', ['draw_id' => $draw->id, 'registration_id' => $players[0]->id]);
        }
    }

    public function test_withdrawn_timestamp_cannot_be_reactivated_by_a_stale_status(): void
    {
        [$draw, , $players] = $this->setupDraw();
        DB::table('category_event_registrations')->where('category_event_id', $draw->category_event_id)
            ->where('registration_id', $players[0]->id)->update(['withdrawn_at' => now()]);
        $this->assertFalse(app(FlexibleMonradService::class)->eligible($draw)->where('registrations.id', $players[0]->id)->exists());
    }

    private function setupMixedMonrad(): array
    {
        [$draw, , $players] = $this->setupDraw();
        foreach (Registration::factory()->count(18)->create() as $player) {
            $player->categoryEvents()->attach($draw->category_event_id, [
                'status' => 'registered',
                'payment_status_id' => 1,
            ]);
            $players->push($player);
        }
        $draft = \Tests\Unit\FlexibleMonradCompilerTest::mixedDraft();
        foreach ($draft['slots'] as &$slot) $slot['id'] = $players[$slot['id'] - 1]->id;
        unset($slot);
        $service = app(FlexibleMonradService::class);
        $service->save($draw, $draft, 0);
        return [$draw, $service->generate($draw, 1), $players];
    }

    public function test_reconciliation_is_a_true_no_op_after_mysql_json_key_reordering(): void
    {
        [$draw, $record] = $this->setupMixedMonrad();
        DB::table('category_event_registrations')->where('category_event_id', $draw->category_event_id)->update(['status' => 'withdrawn']);
        $service = app(FlexibleMonradService::class);
        $record = $service->reconcileWithdrawals($draw, 2);
        $revision = $record->revision;
        $fixtures = $draw->drawFixtures()->get()->toArray();
        $logs = \App\Models\DrawAuditLog::where('draw_id', $draw->id)->count();
        $this->travel(1)->minutes();
        $this->assertSame($revision, $service->reconcileWithdrawals($draw, $revision)->revision);
        $this->assertSame($revision, $service->score($draw, $record->fixture_map['main_final'], null, $revision, false)->revision);
        $this->assertEquals($fixtures, $draw->drawFixtures()->get()->toArray());
        $this->assertSame($logs, \App\Models\DrawAuditLog::where('draw_id', $draw->id)->count());
    }

    public function test_name_only_edits_work_without_allowing_structural_or_unauthorized_changes(): void
    {
        [$draw, $draft] = $this->setupDraw();
        $admin = auth()->user();
        $service = app(FlexibleMonradService::class);
        $service->save($draw, $draft, 0); $record = $service->generate($draw, 1);
        $graph = $record->graph;
        $settings = $draw->settings->getAttributes();
        unset($settings['updated_at']); // Saving unchanged settings may touch their timestamp.
        $this->postJson(route('backend.draw.update-settings', $draw), ['name' => 'Monrad Singles'])->assertOk();
        $this->postJson(route('draws.update', $draw), ['name' => 'Updated Monrad'])->assertRedirect();
        $this->assertSame('Updated Monrad', $draw->fresh()->drawName);
        $actualSettings = $draw->settings->fresh()->getAttributes();
        unset($actualSettings['updated_at']);
        $this->assertEquals($settings, $actualSettings);
        $this->assertEquals($graph, $record->fresh()->graph);
        $this->get(route('draws.manage', $draw))->assertRedirect(route('backend.draw.roundrobin.show', $draw).'#settings');
        $this->get(route('backend.draw.roundrobin.show', $draw))->assertOk()
            ->assertSee('name="name"', false)->assertDontSee('name="draw_type"', false)->assertDontSee('name="num_sets"', false);
        $this->postJson(route('backend.draw.update-settings', $draw), ['name' => 'Bad edit', 'boxes' => 2])->assertConflict();
        $this->postJson(route('draws.update', $draw), ['name' => 'Bad edit', 'draw_type' => 1])->assertConflict();
        $this->postJson(route('backend.draw.update-settings', $draw), ['name' => str_repeat('x', 256)])->assertUnprocessable();
        $this->actingAs(User::factory()->create()->assignRole('admin'))->postJson(route('backend.draw.update-settings', $draw), ['name' => 'Other event'])->assertForbidden();
        $this->actingAs($admin);
        $draw->update(['locked' => true]);
        $this->postJson(route('backend.draw.update-settings', $draw), ['name' => 'Locked'])->assertForbidden();
        $draw->update(['locked' => false, 'published' => true]);
        $this->postJson(route('backend.draw.update-settings', $draw), ['name' => 'Published'])->assertForbidden();
    }

    private function setupScheduledDraw(): array
    {
        [$draw, $draft, $players] = $this->setupDraw();
        $service = app(FlexibleMonradService::class);
        $service->save($draw, $draft, 0);
        $record = $service->generate($draw, 1);
        $venue = DB::table('venues')->insertGetId(['name' => 'Shared courts', 'event_id' => $draw->event_id]);
        $draw->venues()->attach($venue, ['num_courts' => 1]);
        $this->postJson(route('backend.individual-schedule.auto', $draw), [
            'start' => '2026-09-05 08:00:00', 'duration' => 60,
        ])->assertOk();
        return [$draw, $record->fresh(), $venue, $players];
    }

    public function test_admin_withdrawal_can_prepare_a_category_scoped_redraw_without_disturbing_other_schedules(): void
    {
        [$draw, $record, $venue, $players] = $this->setupScheduledDraw();
        $eventAdmin = auth()->user();
        $draw->update(['published' => true, 'oop_published' => true, 'oop_created' => true]);

        $otherCategory = CategoryEvent::factory()->create(['event_id' => $draw->event_id]);
        $otherDraw = Draw::factory()->create([
            'event_id' => $draw->event_id,
            'category_event_id' => $otherCategory->id,
        ]);
        $otherFixture = Fixture::factory()->create(['draw_id' => $otherDraw->id, 'scheduled' => 1]);
        \App\Models\OrderOfPlay::create([
            'draw_id' => $otherDraw->id,
            'fixture_id' => $otherFixture->id,
            'venue_id' => $venue,
            'court' => 2,
            'time' => '2026-09-05 08:00:00',
            'duration_minutes' => 60,
        ]);

        $entry = CategoryEventRegistration::query()
            ->where('category_event_id', $draw->category_event_id)
            ->where('registration_id', $players[0]->id)
            ->firstOrFail();
        app(EntryService::class)->withdrawEntryAsAdmin($entry, auth()->user());

        // Withdrawal preserves the complete old footprint until the operator
        // explicitly chooses redraw instead of walkover progression.
        $this->assertSame(4, DB::table('order_of_plays')->where('draw_id', $draw->id)->count());
        $this->assertTrue(app(FlexibleMonradService::class)->state($draw)['withdrawals_pending']);
        $record = $record->fresh();

        $this->actingAs(User::factory()->create()->assignRole('admin'))
            ->postJson(route('flexible-monrad.withdrawal-redraw', $draw), ['revision' => $record->revision])
            ->assertForbidden();
        $this->actingAs($eventAdmin);

        $this->postJson(route('flexible-monrad.withdrawal-redraw', $draw), ['revision' => $record->revision])
            ->assertOk()
            ->assertJsonPath('generated', false)
            ->assertJsonPath('published', false)
            ->assertJsonPath('preserved_schedule_count', 4);

        $draw->refresh();
        $this->assertFalse((bool) $draw->published);
        $this->assertFalse((bool) $draw->oop_published);
        $this->assertFalse((bool) $draw->oop_created);
        $this->assertSame(0, $draw->drawFixtures()->count());
        $this->assertSame(0, DB::table('order_of_plays')->where('draw_id', $draw->id)->count());
        $this->assertDatabaseHas('order_of_plays', ['fixture_id' => $otherFixture->id]);
        $this->assertDatabaseHas('fixtures', ['id' => $otherFixture->id, 'scheduled' => 1]);
        $this->assertDatabaseMissing('draw_registrations', [
            'draw_id' => $draw->id,
            'registration_id' => $players[0]->id,
        ]);

        $updated = FlexibleMonradDraw::where('draw_id', $draw->id)->firstOrFail();
        $this->assertNull($updated->graph);
        $this->assertNull($updated->fixture_map);
        $this->assertFalse(collect($updated->draft['slots'])->contains(
            fn ($slot) => ($slot['type'] ?? null) === 'player' && (int) ($slot['id'] ?? 0) === $players[0]->id
        ));

        $audit = DrawAuditLog::where('draw_id', $draw->id)
            ->where('action', 'monrad_withdrawal_redraw_prepared')->latest('id')->firstOrFail();
        $this->assertSame(4, $audit->payload['schedule_count']);
        $this->assertTrue($audit->payload['published_before']);
        $this->assertTrue($audit->payload['schedule_published_before']);
        $this->assertCount(4, $audit->payload['schedule_snapshot']);
    }

    public function test_withdrawal_redraw_is_blocked_after_results_exist(): void
    {
        [$draw, $record, , $players] = $this->setupScheduledDraw();
        $record = app(FlexibleMonradService::class)->score(
            $draw,
            $record->fixture_map['main_a'],
            [[6, 2]],
            $record->revision,
            false
        );
        $this->withdrawRegistration($draw, $players[0]->id);

        $this->postJson(route('flexible-monrad.withdrawal-redraw', $draw), ['revision' => $record->revision])
            ->assertConflict();

        $this->assertSame(4, $draw->drawFixtures()->count());
        $this->assertSame(4, DB::table('order_of_plays')->where('draw_id', $draw->id)->count());
        $this->assertDatabaseMissing('draw_audit_logs', [
            'draw_id' => $draw->id,
            'action' => 'monrad_withdrawal_redraw_prepared',
        ]);
    }

    public function test_failed_monrad_reset_preserves_schedule_and_success_keeps_played_history(): void
    {
        [$draw, $record] = $this->setupScheduledDraw();
        $snapshot = fn () => DB::table('order_of_plays')->where('draw_id', $draw->id)->orderBy('id')->get()->toJson();
        $before = $snapshot();
        foreach ([['start' => '2026-09-05 08:00:00', 'duration' => 0], ['duration' => 60]] as $payload) {
            $this->postJson(route('backend.individual-schedule.reset', $draw), $payload)->assertUnprocessable();
            $this->assertSame($before, $snapshot());
            $this->assertEquals(4, $draw->drawFixtures()->where('scheduled', 1)->count());
        }
        $draw->update(['published' => true]);
        $this->postJson(route('backend.individual-schedule.reset', $draw), ['start' => '2026-09-05 12:00:00'])->assertUnprocessable();
        $this->assertSame($before, $snapshot());
        $draw->update(['published' => false]);
        app(FlexibleMonradService::class)->score($draw, $record->fixture_map['main_a'], [[6, 2]], $record->revision, false);
        $this->postJson(route('backend.individual-schedule.reset', $draw), ['start' => '2026-09-05 12:00:00', 'duration' => 60])->assertOk();
        $this->assertDatabaseHas('order_of_plays', ['fixture_id' => $record->fixture_map['main_a'], 'time' => '2026-09-05 08:00:00']);
        $this->assertDatabaseHas('order_of_plays', ['fixture_id' => $record->fixture_map['main_b'], 'time' => '2026-09-05 12:00:00']);
        $this->assertSame(4, DB::table('order_of_plays')->where('draw_id', $draw->id)->count());
    }

    public function test_monrad_shared_court_bookings_are_respected_by_auto_and_manual_scheduling(): void
    {
        [$draw, $record, $venue] = $this->setupScheduledDraw();
        $other = Draw::factory()->create(['event_id' => $draw->event_id]);
        foreach (['2026-09-05 08:00:00', '2026-09-05 10:30:00'] as $time) {
            $fixture = Fixture::factory()->create(['draw_id' => $other->id]);
            \App\Models\OrderOfPlay::create(['draw_id' => $other->id, 'fixture_id' => $fixture->id,
                'venue_id' => $venue, 'court' => 1, 'time' => $time, 'duration_minutes' => 60]);
        }
        $this->postJson(route('backend.individual-schedule.auto', $draw), ['start' => '2026-09-05 08:00:00', 'duration' => 60])->assertOk();
        $this->assertDatabaseHas('order_of_plays', ['fixture_id' => $record->fixture_map['main_a'], 'time' => '2026-09-05 09:00:00']);
        $this->assertDatabaseHas('order_of_plays', ['fixture_id' => $record->fixture_map['main_b'], 'time' => '2026-09-05 11:30:00']);
        $this->postJson(route('backend.individual-schedule.save', $draw), [
            'fixture_id' => $record->fixture_map['main_a'], 'scheduled_at' => '2026-09-05 08:30:00',
            'venue_id' => $venue, 'court_label' => 1, 'duration_minutes' => 60,
        ])->assertUnprocessable();
        $this->assertDatabaseHas('order_of_plays', ['fixture_id' => $record->fixture_map['main_a'], 'time' => '2026-09-05 09:00:00']);
        $this->assertSame(2, DB::table('order_of_plays')->where('draw_id', $other->id)->count());
    }

    public function test_legacy_scheduling_respects_existing_monrad_courts_and_saves_duration(): void
    {
        [$draw, $record, $venue] = $this->setupScheduledDraw();
        $other = Draw::factory()->create(['event_id' => $draw->event_id]);
        $other->venues()->attach($venue, ['num_courts' => 1]);
        $fixture = Fixture::factory()->create(['draw_id' => $other->id, 'round' => 1]);
        $auto = fn () => $this->postJson(route('backend.individual-schedule.auto', $other), [
            'start' => '2026-09-05 08:00:00', 'duration' => 60,
        ]);
        $auto()->assertOk();
        $this->assertDatabaseHas('order_of_plays', ['fixture_id' => $fixture->id, 'time' => '2026-09-05 12:00:00', 'duration_minutes' => 60]);
        $auto()->assertOk();
        $this->assertSame(1, DB::table('order_of_plays')->where('draw_id', $other->id)->count());
        app(\App\Services\ScheduleEngine::class)->scheduleRound($other->id, 1, $venue, '2026-09-05 08:00:00', '1', 60);
        $this->assertDatabaseHas('order_of_plays', ['fixture_id' => $fixture->id, 'time' => '2026-09-05 12:00:00']);
        $this->postJson(route('backend.individual-schedule.save', $other), [
            'fixture_id' => $fixture->id, 'scheduled_at' => '2026-09-05 08:30:00',
            'venue_id' => $venue, 'court_label' => 1, 'duration_minutes' => 60,
        ])->assertUnprocessable();
        $this->assertSame(4, DB::table('order_of_plays')->where('draw_id', $draw->id)->count());
    }

    public function test_monrad_checks_player_bookings_across_venues_and_different_registrations(): void
    {
        [$draw, $record, $venue] = $this->setupScheduledDraw();
        $a = Fixture::findOrFail($record->fixture_map['main_a']);
        $player = \App\Models\Player::factory()->create();
        Registration::findOrFail($a->registration1_id)->players()->attach($player->id);
        $other = Draw::factory()->create(['event_id' => $draw->event_id]);
        $otherVenue = DB::table('venues')->insertGetId(['name' => 'Second venue', 'event_id' => $draw->event_id]);
        $otherRegistration = Registration::factory()->create();
        $otherRegistration->players()->attach($player->id);
        $fixture = Fixture::factory()->create(['draw_id' => $other->id, 'registration1_id' => $a->registration1_id]);
        \App\Models\OrderOfPlay::create(['draw_id' => $other->id, 'fixture_id' => $fixture->id,
            'venue_id' => $otherVenue, 'court' => 1, 'time' => '2026-09-05 07:00:00', 'duration_minutes' => 120]);
        foreach ([$a->registration1_id, $otherRegistration->id] as $registration) {
            $fixture->update(['registration1_id' => $registration]);
            $this->postJson(route('backend.individual-schedule.auto', $draw), ['start' => '2026-09-05 08:00:00', 'duration' => 60])->assertOk();
            $this->assertDatabaseHas('order_of_plays', ['fixture_id' => $a->id, 'time' => '2026-09-05 09:00:00']);
            $this->postJson(route('backend.individual-schedule.save', $draw), [
                'fixture_id' => $a->id, 'scheduled_at' => '2026-09-05 07:00:00',
                'venue_id' => $venue, 'court_label' => 1, 'duration_minutes' => 60,
            ])->assertUnprocessable();
            $this->assertDatabaseHas('order_of_plays', ['fixture_id' => $a->id, 'time' => '2026-09-05 09:00:00']);
        }
    }

    public function test_other_draws_respect_possible_players_in_unresolved_monrad_matches(): void
    {
        [$draw, $record] = $this->setupScheduledDraw();
        $registration = Fixture::findOrFail($record->fixture_map['main_a'])->registration1_id;
        $this->assertNull(Fixture::findOrFail($record->fixture_map['main_final'])->registration1_id);
        $other = Draw::factory()->create(['event_id' => $draw->event_id]);
        $venue = DB::table('venues')->insertGetId(['name' => 'Second venue', 'event_id' => $draw->event_id]);
        $other->venues()->attach($venue, ['num_courts' => 1]);
        $fixture = Fixture::factory()->create(['draw_id' => $other->id, 'registration1_id' => $registration]);
        $this->postJson(route('backend.individual-schedule.auto', $other), ['start' => '2026-09-05 10:00:00', 'duration' => 60])->assertOk();
        $this->assertDatabaseHas('order_of_plays', ['fixture_id' => $fixture->id, 'time' => '2026-09-05 12:00:00']);
        $this->postJson(route('backend.individual-schedule.save', $other), [
            'fixture_id' => $fixture->id, 'scheduled_at' => '2026-09-05 10:00:00',
            'venue_id' => $venue, 'court_label' => 1, 'duration_minutes' => 60,
        ])->assertUnprocessable();
    }

    public function test_legacy_brackets_wait_for_delayed_winner_and_loser_feeders(): void
    {
        [$draw, , $players] = $this->setupDraw();
        $venue = DB::table('venues')->insertGetId(['name' => 'Bracket courts', 'event_id' => $draw->event_id]);
        $draw->venues()->attach($venue, ['num_courts' => 2]);
        $final = Fixture::factory()->create(['draw_id' => $draw->id, 'round' => 2, 'match_nr' => 3]);
        $placement = Fixture::factory()->create(['draw_id' => $draw->id, 'round' => 1, 'match_nr' => 0]);
        $a = Fixture::factory()->create(['draw_id' => $draw->id, 'round' => 1, 'match_nr' => 1,
            'registration1_id' => $players[0]->id, 'registration2_id' => $players[1]->id,
            'parent_fixture_id' => $final->id, 'loser_parent_fixture_id' => $placement->id]);
        $b = Fixture::factory()->create(['draw_id' => $draw->id, 'round' => 1, 'match_nr' => 2,
            'registration1_id' => $players[2]->id, 'registration2_id' => $players[3]->id,
            'parent_fixture_id' => $final->id, 'loser_parent_fixture_id' => $placement->id]);
        $other = Draw::factory()->create(['event_id' => $draw->event_id]);
        $otherVenue = DB::table('venues')->insertGetId(['name' => 'Other courts', 'event_id' => $draw->event_id]);
        $busy = Fixture::factory()->create(['draw_id' => $other->id, 'registration1_id' => $players[0]->id]);
        \App\Models\OrderOfPlay::create(['draw_id' => $other->id, 'fixture_id' => $busy->id, 'venue_id' => $otherVenue,
            'court' => 1, 'time' => '2026-09-05 08:00:00', 'duration_minutes' => 120]);
        $this->postJson(route('backend.individual-schedule.auto', $draw), ['start' => '2026-09-05 08:00:00', 'duration' => 60])->assertOk();
        $this->assertDatabaseHas('order_of_plays', ['fixture_id' => $a->id, 'time' => '2026-09-05 10:00:00']);
        foreach ([$final, $placement] as $target) {
            foreach ([$a, $b] as $feeder) {
                $this->assertTrue(\Carbon\Carbon::parse($target->orderOfPlay->time)->gte(\Carbon\Carbon::parse($feeder->orderOfPlay->time)->addMinutes(60)));
            }
        }
        $this->postJson(route('backend.individual-schedule.save', $draw), ['fixture_id' => $final->id,
            'scheduled_at' => '2026-09-05 09:00:00', 'venue_id' => $venue, 'court_label' => 2, 'duration_minutes' => 60])->assertUnprocessable();
        $this->postJson(route('backend.individual-schedule.save', $draw), ['fixture_id' => $a->id, 'scheduled_at' => null])->assertUnprocessable();
        $before = DB::table('order_of_plays')->where('draw_id', $draw->id)->orderBy('id')->get()->toJson();
        $this->postJson(route('backend.trials.auto', $draw), ['start' => '2026-09-05 12:00:00', 'duration' => 60, 'rounds' => [1]])->assertUnprocessable();
        $this->assertSame($before, DB::table('order_of_plays')->where('draw_id', $draw->id)->orderBy('id')->get()->toJson());
    }

    public function test_trials_uses_shared_bookings_preserves_filters_byes_gap_and_idempotency(): void
    {
        [$monrad, , $venue] = $this->setupScheduledDraw();
        $draw = Draw::factory()->create(['event_id' => $monrad->event_id]);
        $draw->venues()->attach($venue, ['num_courts' => 1]);
        $a = Fixture::factory()->create(['draw_id' => $draw->id, 'bracket_id' => 2, 'round' => 1, 'match_nr' => 1]);
        $b = Fixture::factory()->create(['draw_id' => $draw->id, 'bracket_id' => 2, 'round' => 1, 'match_nr' => 2]);
        $bye = Fixture::factory()->create(['draw_id' => $draw->id, 'bracket_id' => 1, 'round' => 1, 'scheduled' => 1]);
        $outside = Fixture::factory()->create(['draw_id' => $draw->id, 'bracket_id' => 3, 'round' => 1, 'scheduled' => 1]);
        foreach ([$bye, $outside] as $fixture) \App\Models\OrderOfPlay::create(['fixture_id' => $fixture->id,
            'draw_id' => $draw->id, 'venue_id' => $venue, 'court' => 1, 'time' => '2026-09-05 18:00:00', 'duration_minutes' => 60]);
        $payload = ['start' => '2026-09-05 08:00:00', 'duration' => 60, 'gap' => 10, 'brackets' => [1, 2], 'rounds' => [1]];
        for ($run = 0; $run < 2; $run++) {
            $this->postJson(route('backend.trials.auto', $draw), $payload)->assertOk();
            $this->assertDatabaseHas('order_of_plays', ['fixture_id' => $a->id, 'draw_id' => $draw->id, 'time' => '2026-09-05 12:00:00', 'duration_minutes' => 60]);
            $this->assertDatabaseHas('order_of_plays', ['fixture_id' => $b->id, 'time' => '2026-09-05 13:10:00']);
            $this->assertDatabaseHas('order_of_plays', ['fixture_id' => $outside->id, 'time' => '2026-09-05 18:00:00']);
            $this->assertDatabaseMissing('order_of_plays', ['fixture_id' => $bye->id]);
            $this->assertEquals(0, $bye->fresh()->scheduled);
            $this->assertSame(3, DB::table('order_of_plays')->where('draw_id', $draw->id)->count());
        }
        $before = DB::table('order_of_plays')->where('draw_id', $draw->id)->orderBy('id')->get()->toJson();
        $this->postJson(route('backend.trials.auto', $draw), array_replace($payload, ['duration' => 0]))->assertUnprocessable();
        $draw->update(['published' => true]);
        $this->postJson(route('backend.trials.auto', $draw), $payload)->assertUnprocessable();
        $this->assertSame($before, DB::table('order_of_plays')->where('draw_id', $draw->id)->orderBy('id')->get()->toJson());
        $this->actingAs(User::factory()->create()->assignRole('admin'))->postJson(route('backend.trials.auto', $draw), $payload)->assertForbidden();
    }

    public function test_pending_winner_and_loser_qualifiers_are_not_first_round_byes(): void
    {
        foreach (['parent_fixture_id', 'loser_parent_fixture_id'] as $link) {
            [$draw, , $players] = $this->setupDraw();
            $venue = DB::table('venues')->insertGetId(['name' => 'Qualifier courts', 'event_id' => $draw->event_id]);
            $draw->venues()->attach($venue, ['num_courts' => 2]);
            $final = Fixture::factory()->create(['draw_id' => $draw->id, 'bracket_id' => 1, 'round' => 2, 'match_nr' => 3]);
            $waiting = Fixture::factory()->create(['draw_id' => $draw->id, 'bracket_id' => 1, 'round' => 1, 'match_nr' => 2,
                'registration1_id' => $players[0]->id, 'registration2_id' => null, 'parent_fixture_id' => $final->id]);
            $qualifier = Fixture::factory()->create(['draw_id' => $draw->id, 'bracket_id' => 2, 'round' => 1, 'match_nr' => 1,
                'registration1_id' => $players[1]->id, 'registration2_id' => $players[2]->id, $link => $waiting->id]);
            $this->postJson(route('backend.individual-schedule.auto', $draw), [
                'start' => '2026-09-05 08:00:00', 'duration' => 60,
            ])->assertOk();
            $this->assertDatabaseHas('order_of_plays', ['fixture_id' => $qualifier->id, 'time' => '2026-09-05 08:00:00']);
            $this->assertDatabaseHas('order_of_plays', ['fixture_id' => $waiting->id, 'time' => '2026-09-05 09:00:00']);
            $this->assertDatabaseHas('order_of_plays', ['fixture_id' => $final->id, 'time' => '2026-09-05 10:00:00']);
            $this->assertEquals(1, $waiting->fresh()->scheduled);
            $this->postJson(route('backend.individual-schedule.save', $draw), [
                'fixture_id' => $final->id, 'scheduled_at' => '2026-09-05 09:00:00',
                'venue_id' => $venue, 'court_label' => 2, 'duration_minutes' => 60,
            ])->assertUnprocessable();
            $this->postJson(route('backend.individual-schedule.save', $draw), [
                'fixture_id' => $waiting->id, 'scheduled_at' => null,
            ])->assertUnprocessable();
            $this->assertDatabaseHas('order_of_plays', ['fixture_id' => $waiting->id]);
        }
    }

    public function test_saved_gaps_survive_partial_trials_and_manual_edits_and_reserve_shared_courts(): void
    {
        [$draw, , $players] = $this->setupDraw();
        $venue = DB::table('venues')->insertGetId(['name' => 'Gap courts', 'event_id' => $draw->event_id]);
        $draw->venues()->attach($venue, ['num_courts' => 2]);
        $b = Fixture::factory()->create(['draw_id' => $draw->id, 'bracket_id' => 2, 'round' => 2, 'match_nr' => 2]);
        $a = Fixture::factory()->create(['draw_id' => $draw->id, 'bracket_id' => 2, 'round' => 1, 'match_nr' => 1,
            'registration1_id' => $players[0]->id, 'registration2_id' => $players[1]->id, 'parent_fixture_id' => $b->id]);
        $payload = ['start' => '2026-09-05 08:00:00', 'duration' => 60, 'gap' => 15];
        $this->postJson(route('backend.trials.auto', $draw), $payload)->assertOk();
        for ($run = 0; $run < 2; $run++) {
            $this->postJson(route('backend.trials.auto', $draw), $payload + ['rounds' => [2]])->assertOk();
            $this->assertDatabaseHas('order_of_plays', ['fixture_id' => $b->id, 'time' => '2026-09-05 09:15:00', 'gap_minutes' => 15]);
        }
        $this->assertDatabaseHas('order_of_plays', ['fixture_id' => $a->id, 'time' => '2026-09-05 08:00:00', 'duration_minutes' => 60, 'gap_minutes' => 15]);
        $save = fn ($fixture, $time, $court) => $this->postJson(route('backend.individual-schedule.save', $draw), [
            'fixture_id' => $fixture->id, 'scheduled_at' => $time, 'venue_id' => $venue,
            'court_label' => $court, 'duration_minutes' => 60,
        ]);
        $save($b, '2026-09-05 09:00:00', 2)->assertUnprocessable();
        $save($a, '2026-09-05 08:05:00', 1)->assertUnprocessable();
        $save($b, '2026-09-05 09:15:00', 2)->assertOk();
        $this->assertDatabaseHas('order_of_plays', ['fixture_id' => $b->id, 'gap_minutes' => 15]);
        $other = Draw::factory()->create(['event_id' => $draw->event_id]);
        $other->venues()->attach($venue, ['num_courts' => 1]);
        $fixture = Fixture::factory()->create(['draw_id' => $other->id]);
        $this->postJson(route('backend.individual-schedule.auto', $other), ['start' => '2026-09-05 09:00:00', 'duration' => 60])->assertOk();
        $this->assertDatabaseHas('order_of_plays', ['fixture_id' => $fixture->id, 'time' => '2026-09-05 09:15:00']);
    }

    public function test_screen_saves_preserve_duration_and_gap_unless_duration_is_explicit(): void
    {
        foreach ([true, false] as $monrad) {
            foreach ([60, 90] as $duration) {
                [$draw, $draft, $players] = $this->setupDraw();
                $venue = DB::table('venues')->insertGetId(['name' => 'Manual duration courts', 'event_id' => $draw->event_id]);
                $draw->venues()->attach($venue, ['num_courts' => 1]);
                if ($monrad) {
                    $service = app(FlexibleMonradService::class);
                    $service->save($draw, $draft, 0);
                    $record = $service->generate($draw, 1);
                    $fixtureId = $record->fixture_map['main_a'];
                } else {
                    $fixtureId = Fixture::factory()->create(['draw_id' => $draw->id, 'round' => 1, 'bracket_id' => 2,
                        'match_nr' => 1, 'registration1_id' => $players[0]->id, 'registration2_id' => $players[1]->id])->id;
                    Fixture::factory()->create(['draw_id' => $draw->id, 'round' => 1, 'bracket_id' => 2,
                        'match_nr' => 2, 'registration1_id' => $players[2]->id, 'registration2_id' => $players[3]->id]);
                }
                $response = $this->postJson(route($monrad ? 'backend.individual-schedule.auto' : 'backend.trials.auto', $draw), [
                    'start' => '2026-09-05 08:00:00', 'duration' => $duration, 'gap' => $monrad ? 0 : 15,
                ]);
                $this->assertSame(200, $response->status(), sprintf(
                    'Auto-schedule failed for monrad=%s duration=%d: %s',
                    $monrad ? 'true' : 'false',
                    $duration,
                    $response->getContent(),
                ));
                $payload = ['fixture_id' => $fixtureId, 'scheduled_at' => '2026-09-05 08:00:00',
                    'venue_id' => $venue, 'court_label' => 1];
                $revision = $monrad ? $record->fresh()->revision : null;
                foreach ([$payload, $payload + ['duration_minutes' => null]] as $save) {
                    $this->postJson(route('backend.individual-schedule.save', $draw), $save)->assertOk();
                    $this->assertDatabaseHas('order_of_plays', ['fixture_id' => $fixtureId,
                        'duration_minutes' => $duration, 'gap_minutes' => $monrad ? 0 : 15]);
                    if ($monrad) $this->assertSame($revision, $record->fresh()->revision);
                }
                $this->postJson(route('backend.individual-schedule.save', $draw), $payload + ['duration_minutes' => 0])->assertUnprocessable();
                $this->postJson(route('backend.individual-schedule.save', $draw), $payload + ['duration_minutes' => 45])->assertOk();
                $this->assertDatabaseHas('order_of_plays', ['fixture_id' => $fixtureId,
                    'duration_minutes' => 45, 'gap_minutes' => $monrad ? 0 : 15]);
            }
        }
    }

    public function test_monrad_reserves_unresolved_legacy_winner_and_loser_paths_across_registrations(): void
    {
        [$draw, $draft, $players] = $this->setupDraw();
        $service = app(FlexibleMonradService::class);
        $service->save($draw, $draft, 0);
        $record = $service->generate($draw, 1);
        $venue = DB::table('venues')->insertGetId(['name' => 'Monrad venue', 'event_id' => $draw->event_id]);
        $draw->venues()->attach($venue, ['num_courts' => 2]);
        $legacy = Draw::factory()->create(['event_id' => $draw->event_id]);
        $otherVenue = DB::table('venues')->insertGetId(['name' => 'Legacy venue', 'event_id' => $draw->event_id]);
        $legacy->venues()->attach($otherVenue, ['num_courts' => 2]);
        $aliases = Registration::factory()->count(4)->create();
        foreach ($players as $i => $registration) {
            $player = \App\Models\Player::factory()->create();
            $registration->players()->attach($player->id);
            $aliases[$i]->players()->attach($player->id);
        }
        $final = Fixture::factory()->create(['draw_id' => $legacy->id, 'round' => 2, 'bracket_id' => 2]);
        $plate = Fixture::factory()->create(['draw_id' => $legacy->id, 'round' => 2, 'bracket_id' => 3]);
        foreach ([0, 2] as $i) Fixture::factory()->create(['draw_id' => $legacy->id, 'round' => 1, 'bracket_id' => 2,
            'registration1_id' => $aliases[$i]->id, 'registration2_id' => $aliases[$i + 1]->id,
            'parent_fixture_id' => $final->id, 'loser_parent_fixture_id' => $plate->id]);
        $this->postJson(route('backend.trials.auto', $legacy), ['start' => '2026-09-05 08:00:00', 'duration' => 60, 'gap' => 15])->assertOk();
        // Legacy feeder paths share possible players until their results are known.
        // Unlike a proven flexible topology, spare courts cannot make them concurrent.
        $this->assertSame(['2026-09-05 09:15:00', '2026-09-05 10:30:00'],
            DB::table('order_of_plays')->whereIn('fixture_id', [$final->id, $plate->id])->orderBy('time')->pluck('time')->all());
        $before = DB::table('order_of_plays')->where('draw_id', $legacy->id)->orderBy('id')->get()->toJson();
        for ($run = 0; $run < 2; $run++) {
            $this->postJson(route('backend.individual-schedule.auto', $draw), ['start' => '2026-09-05 09:15:00', 'duration' => 60])->assertOk();
            foreach (['main_a', 'main_b'] as $key) {
                $this->assertDatabaseHas('order_of_plays', ['fixture_id' => $record->fixture_map[$key], 'time' => '2026-09-05 11:45:00']);
            }
        }
        $this->postJson(route('backend.individual-schedule.save', $draw), ['fixture_id' => $record->fixture_map['main_a'],
            'scheduled_at' => '2026-09-05 09:15:00', 'venue_id' => $venue, 'court_label' => 1])->assertUnprocessable();
        $this->assertSame($before, DB::table('order_of_plays')->where('draw_id', $legacy->id)->orderBy('id')->get()->toJson());
    }

    private function setupReverseSchedulingDraws(): array
    {
        [$monrad, $draft, $players] = $this->setupDraw();
        $service = app(FlexibleMonradService::class);
        $service->save($monrad, $draft, 0);
        $record = $service->generate($monrad, 1);
        $monradVenue = DB::table('venues')->insertGetId(['name' => 'Reverse Monrad venue', 'event_id' => $monrad->event_id]);
        $monrad->venues()->attach($monradVenue, ['num_courts' => 2]);
        $legacy = Draw::factory()->create(['event_id' => $monrad->event_id]);
        $venue = DB::table('venues')->insertGetId(['name' => 'Reverse legacy venue', 'event_id' => $monrad->event_id]);
        $legacy->venues()->attach($venue, ['num_courts' => 2]);
        $aliases = Registration::factory()->count(4)->create();
        foreach ($players as $i => $registration) {
            $player = \App\Models\Player::factory()->create();
            $registration->players()->attach($player->id);
            $aliases[$i]->players()->attach($player->id);
        }
        $final = Fixture::factory()->create(['draw_id' => $legacy->id, 'round' => 2, 'bracket_id' => 2, 'match_nr' => 3]);
        $plate = Fixture::factory()->create(['draw_id' => $legacy->id, 'round' => 2, 'bracket_id' => 3, 'match_nr' => 4]);
        foreach ([0, 2] as $i) Fixture::factory()->create(['draw_id' => $legacy->id, 'round' => 1, 'bracket_id' => 2,
            'match_nr' => $i / 2 + 1, 'registration1_id' => $aliases[$i]->id, 'registration2_id' => $aliases[$i + 1]->id,
            'parent_fixture_id' => $final->id, 'loser_parent_fixture_id' => $plate->id]);
        $this->postJson(route('backend.individual-schedule.auto', $legacy), ['start' => '2026-09-05 08:00:00', 'duration' => 60])->assertOk();
        foreach ([$final, $plate] as $i => $fixture) {
            $this->postJson(route('backend.individual-schedule.save', $legacy), ['fixture_id' => $fixture->id,
                'scheduled_at' => '2026-09-05 12:00:00', 'venue_id' => $venue, 'court_label' => $i + 1])->assertOk();
        }
        $this->postJson(route('backend.individual-schedule.auto', $monrad), ['start' => '2026-09-05 09:00:00', 'duration' => 60])->assertOk();
        foreach (['main_a', 'main_b'] as $key) $this->assertDatabaseHas('order_of_plays', [
            'fixture_id' => $record->fixture_map[$key], 'time' => '2026-09-05 09:00:00']);
        return [$legacy, $final, $plate, $venue, $monrad, $record, $monradVenue];
    }

    public function test_all_legacy_scheduling_paths_respect_monrad_and_reserve_unresolved_legacy_paths(): void
    {
        foreach (['manual', 'full', 'trials', 'filtered', 'round'] as $mode) {
            [$legacy, $final, $plate, $venue, $monrad] = $this->setupReverseSchedulingDraws();
            $before = DB::table('order_of_plays')->where('draw_id', $monrad->id)->orderBy('id')->get()->toJson();
            $payload = ['start' => '2026-09-05 08:00:00', 'duration' => 60];
            if ($mode === 'manual') {
                foreach ([$final, $plate] as $i => $fixture) {
                    $save = ['fixture_id' => $fixture->id, 'venue_id' => $venue, 'court_label' => $i + 1];
                    $this->postJson(route('backend.individual-schedule.save', $legacy), $save + ['scheduled_at' => '2026-09-05 09:00:00'])->assertUnprocessable();
                    $this->assertDatabaseHas('order_of_plays', ['fixture_id' => $fixture->id, 'time' => '2026-09-05 12:00:00']);
                    $this->postJson(route('backend.individual-schedule.save', $legacy), $save + ['scheduled_at' => $i === 0 ? '2026-09-05 11:00:00' : '2026-09-05 12:00:00'])->assertOk();
                }
            } elseif ($mode === 'round') {
                app(\App\Services\ScheduleEngine::class)->scheduleRound($legacy->id, 2, $venue, $payload['start'], '1', 60);
            } else {
                if ($mode === 'filtered') $payload['rounds'] = [2];
                $this->postJson(route($mode === 'full' ? 'backend.individual-schedule.auto' : 'backend.trials.auto', $legacy), $payload)->assertOk();
            }
            $this->assertSame(['2026-09-05 11:00:00', '2026-09-05 12:00:00'],
                DB::table('order_of_plays')->whereIn('fixture_id', [$final->id, $plate->id])->orderBy('time')->pluck('time')->all(), $mode);
            $this->assertSame($before, DB::table('order_of_plays')->where('draw_id', $monrad->id)->orderBy('id')->get()->toJson());
            $this->assertSame(4, $legacy->drawFixtures()->where('scheduled', 1)->count());
        }
    }

    public function test_historical_and_partially_updated_trials_bookings_reserve_possible_players(): void
    {
        [$legacy, $final, $plate, $venue, $monrad, $record, $monradVenue] = $this->setupReverseSchedulingDraws();
        $ids = $legacy->drawFixtures()->pluck('id');
        foreach (['current', 'historical', 'mixed'] as $version) {
            if ($version === 'historical') DB::table('order_of_plays')->whereIn('fixture_id', $ids)->update(['draw_id' => null]);
            if ($version === 'mixed') DB::table('order_of_plays')->where('fixture_id', $plate->id)->update(['draw_id' => $legacy->id]);
            $before = DB::table('order_of_plays')->whereIn('fixture_id', $ids)->orderBy('id')->get()->toJson();
            $this->postJson(route('backend.individual-schedule.auto', $monrad), ['start' => '2026-09-05 12:00:00', 'duration' => 60])->assertOk();
            foreach (['main_a', 'main_b'] as $key) $this->assertDatabaseHas('order_of_plays', [
                'fixture_id' => $record->fixture_map[$key], 'time' => '2026-09-05 13:00:00']);
            $this->postJson(route('backend.individual-schedule.save', $monrad), ['fixture_id' => $record->fixture_map['main_a'],
                'scheduled_at' => '2026-09-05 12:00:00', 'venue_id' => $monradVenue, 'court_label' => 1])->assertUnprocessable();
            $this->assertSame($before, DB::table('order_of_plays')->whereIn('fixture_id', $ids)->orderBy('id')->get()->toJson());
        }
    }

    public function test_legacy_reservations_follow_chains_and_release_players_after_results(): void
    {
        [$draw, , $players] = $this->setupDraw();
        $venue = DB::table('venues')->insertGetId(['name' => 'Legacy paths', 'event_id' => $draw->event_id]);
        $otherVenue = DB::table('venues')->insertGetId(['name' => 'Other venue', 'event_id' => $draw->event_id]);
        $final = Fixture::factory()->create(['draw_id' => $draw->id, 'round' => 3]);
        $plate = Fixture::factory()->create(['draw_id' => $draw->id, 'round' => 2]);
        $semi = Fixture::factory()->create(['draw_id' => $draw->id, 'round' => 2,
            'registration1_id' => $players[2]->id, 'parent_fixture_id' => $final->id]);
        $qualifier = Fixture::factory()->create(['draw_id' => $draw->id, 'round' => 1,
            'registration1_id' => $players[0]->id, 'registration2_id' => $players[1]->id,
            'parent_fixture_id' => $semi->id, 'loser_parent_fixture_id' => $plate->id]);
        foreach ([[$final, '2026-09-05 10:00:00'], [$plate, '2026-09-05 09:00:00']] as [$fixture, $time]) {
            \App\Models\OrderOfPlay::create(['fixture_id' => $fixture->id, 'draw_id' => $draw->id,
                'venue_id' => $venue, 'court' => 1, 'time' => $time, 'duration_minutes' => 60]);
        }
        $at = function ($registration, $time) use ($otherVenue) {
            return \App\Domain\Draws\Services\ScheduleAvailability::load([$otherVenue], [$registration->id])
                ->nextAvailable(\Carbon\Carbon::parse($time), 60, $otherVenue, '1', [$registration->id])->format('H:i');
        };
        $this->assertSame('11:00', $at($players[0], '2026-09-05 09:00:00'));
        $this->assertSame('11:00', $at($players[1], '2026-09-05 09:00:00'));
        $qualifier->update(['winner_registration' => $players[0]->id]);
        $this->assertSame('09:00', $at($players[0], '2026-09-05 09:00:00'));
        $this->assertSame('10:00', $at($players[1], '2026-09-05 09:00:00'));
        $this->assertSame('11:00', $at($players[0], '2026-09-05 10:00:00'));
        $this->assertSame('10:00', $at($players[1], '2026-09-05 10:00:00'));
        $this->assertSame('09:00', $at($players[3], '2026-09-05 09:00:00'));
    }

    public function test_partial_schedule_with_missing_feeders_or_cycles_does_not_write(): void
    {
        [$draw] = $this->setupDraw();
        $venue = DB::table('venues')->insertGetId(['name' => 'Trial courts', 'event_id' => $draw->event_id]);
        $draw->venues()->attach($venue, ['num_courts' => 1]);
        $final = Fixture::factory()->create(['draw_id' => $draw->id, 'round' => 2]);
        $feeder = Fixture::factory()->create(['draw_id' => $draw->id, 'round' => 1, 'parent_fixture_id' => $final->id]);
        $this->postJson(route('backend.trials.auto', $draw), ['start' => '2026-09-05 08:00:00', 'rounds' => [2]])->assertUnprocessable();
        $this->assertSame(0, DB::table('order_of_plays')->where('draw_id', $draw->id)->count());
        $final->update(['parent_fixture_id' => $feeder->id]);
        Fixture::factory()->create(['draw_id' => $draw->id, 'round' => 1, 'match_nr' => 0]);
        $this->postJson(route('backend.individual-schedule.auto', $draw), ['start' => '2026-09-05 08:00:00'])->assertUnprocessable();
        $this->assertSame(0, DB::table('order_of_plays')->where('draw_id', $draw->id)->count());
        $this->assertSame(0, $draw->drawFixtures()->where('scheduled', 1)->count());
    }

    public function test_feeder_time_removal_requires_clearing_all_dependent_paths_first(): void
    {
        [$draw, $record] = $this->setupScheduledDraw();
        $remove = fn ($id) => $this->postJson(route('backend.individual-schedule.save', $draw), ['fixture_id' => $id, 'scheduled_at' => null]);
        $a = $record->fixture_map['main_a'];
        $remove($a)->assertUnprocessable();
        $this->assertDatabaseHas('order_of_plays', ['fixture_id' => $a]);
        $remove($record->fixture_map['main_final'])->assertOk();
        $remove($a)->assertUnprocessable(); // The loser placement path still depends on it.
        foreach ($record->fixture_map as $key => $id) {
            if (! in_array($key, ['main_a', 'main_b', 'main_final'])) $remove($id)->assertOk();
        }
        $remove($a)->assertOk();
        $this->assertDatabaseMissing('order_of_plays', ['fixture_id' => $a]);
        $this->assertEquals(0, Fixture::findOrFail($a)->scheduled);
        $revision = $record->fresh()->revision;
        $remove($a)->assertOk();
        $this->assertSame($revision, $record->fresh()->revision);
    }

    public function test_missing_match_length_defaults_to_best_of_three_in_state_and_scoring(): void
    {
        [$draw, $draft] = $this->setupDraw();
        $draw->settings()->update(['num_sets' => null]);
        $service = app(FlexibleMonradService::class);
        $service->save($draw, $draft, 0);
        $record = $service->generate($draw, 1);
        $fixture = Fixture::findOrFail($record->fixture_map['main_a']);
        $url = route('flexible-monrad.score', [$draw, $fixture]);

        $state = $service->state($draw->fresh());
        $this->assertSame(3, $state['best_of']);
        $this->assertSame(3, $state['score_max_sets']);
        $this->putJson($url, ['revision' => $record->revision, 'sets' => [[1, 6]]])
            ->assertUnprocessable();
        $this->assertNull($fixture->fresh()->winner_registration);
        $this->assertSame(0, $fixture->fixtureResults()->count());
        $this->assertSame($record->revision, $record->fresh()->revision);

        $this->putJson($url, ['revision' => $record->revision, 'sets' => [[1, 6], [1, 6]]])
            ->assertOk();
        $this->assertSame($fixture->registration2_id, $fixture->fresh()->winner_registration);
        $this->assertSame(2, $fixture->fixtureResults()->count());
        $this->assertNull($draw->fresh()->settings->num_sets);
        $final = Fixture::findOrFail($record->fixture_map['main_final']);
        $this->assertContains($fixture->registration2_id, [$final->registration1_id, $final->registration2_id]);
    }

    public function test_explicit_one_set_match_length_is_preserved_in_state_and_scoring(): void
    {
        [$draw, $draft] = $this->setupDraw();
        $service = app(FlexibleMonradService::class);
        $service->save($draw, $draft, 0);
        $record = $service->generate($draw, 1);
        $fixture = Fixture::findOrFail($record->fixture_map['main_a']);
        $url = route('flexible-monrad.score', [$draw, $fixture]);

        $state = $service->state($draw->fresh());
        $this->assertSame(1, $state['best_of']);
        $this->assertSame(1, $state['score_max_sets']);
        $this->putJson($url, ['revision' => $record->revision, 'sets' => [[1, 6], [1, 6]]])
            ->assertUnprocessable();
        $this->assertSame(0, $fixture->fixtureResults()->count());
        $this->putJson($url, ['revision' => $record->revision, 'sets' => [[1, 6]]])
            ->assertOk();
        $this->assertSame($fixture->registration2_id, $fixture->fresh()->winner_registration);
        $this->assertSame(1, $fixture->fixtureResults()->count());
    }

    public function test_monrad_scoring_requires_completed_sets_and_configured_match_length(): void
    {
        [$draw, $draft] = $this->setupDraw();
        $service = app(FlexibleMonradService::class);
        $service->save($draw, $draft, 0); $record = $service->generate($draw, 1);
        $url = route('flexible-monrad.score', [$draw, $record->fixture_map['main_a']]);
        foreach ([[[1, 0]], [[6, 5]], [[7, 4]], [[8, 6]], [[6, 4], [6, 2]]] as $sets) {
            $this->putJson($url, ['revision' => 2, 'sets' => $sets])->assertUnprocessable();
            $this->assertSame(2, $record->fresh()->revision);
            $this->assertNull(Fixture::findOrFail($record->fixture_map['main_a'])->winner_registration);
        }
        $draw->settings()->update(['num_sets' => 3]);
        $this->putJson($url, ['revision' => 2, 'sets' => [[6, 4]]])->assertUnprocessable();
        $this->putJson($url, ['revision' => 2, 'sets' => [[6, 4], [6, 2], [2, 6]]])->assertUnprocessable();
        $this->putJson($url, ['revision' => 2, 'sets' => [[7, 6], [5, 7], [9, 7]]])->assertUnprocessable();
        $this->putJson($url, ['revision' => 2, 'sets' => [[7, 6], [5, 7], [10, 9]]])->assertUnprocessable();
        $this->putJson($url, ['revision' => 2, 'sets' => [[7, 6], [5, 7], [23, 21]]])->assertOk();
        $this->assertSame(3, Fixture::findOrFail($record->fixture_map['main_a'])->fixtureResults()->count());
    }

    public function test_monrad_scoring_accepts_custom_set_scores_when_the_rule_is_disabled(): void
    {
        [$draw, $draft] = $this->setupDraw();
        $draw->settings()->update(['num_sets' => 3, 'require_full_sets' => false]);
        $service = app(FlexibleMonradService::class);
        $service->save($draw, $draft, 0);
        $record = $service->generate($draw, 1);
        $url = route('flexible-monrad.score', [$draw, $record->fixture_map['main_a']]);

        $this->putJson($url, ['revision' => 2, 'sets' => [[1, 4], [3, 5]]])
            ->assertOk();

        $fixture = Fixture::findOrFail($record->fixture_map['main_a']);
        $this->assertSame($fixture->registration2_id, $fixture->winner_registration);
        $this->assertSame(
            [[1, 4], [3, 5]],
            $fixture->fixtureResults()->orderBy('set_nr')->get()
                ->map(fn ($set) => [(int) $set->registration1_score, (int) $set->registration2_score])
                ->all(),
        );
    }

    public function test_monrad_scoring_enforces_the_selected_short_set_format(): void
    {
        [$draw, $draft] = $this->setupDraw();
        $draw->settings()->update([
            'num_sets' => 3,
            'score_format' => TennisScoreFormat::BEST_OF_3_TO_4,
        ]);
        $service = app(FlexibleMonradService::class);
        $service->save($draw, $draft, 0);
        $record = $service->generate($draw, 1);
        $url = route('flexible-monrad.score', [$draw, $record->fixture_map['main_a']]);

        $this->putJson($url, ['revision' => 2, 'sets' => [[4, 2]]])
            ->assertUnprocessable();
        $this->putJson($url, ['revision' => 2, 'sets' => [[4, 2], [1, 4], [4, 3]]])
            ->assertOk();

        $fixture = Fixture::findOrFail($record->fixture_map['main_a']);
        $this->assertSame($fixture->registration1_id, $fixture->winner_registration);
        $this->assertSame(3, $fixture->fixtureResults()->count());
    }

    public function test_custom_set_scores_still_require_a_decisive_completed_match(): void
    {
        [$draw, $draft] = $this->setupDraw();
        $draw->settings()->update(['num_sets' => 3, 'require_full_sets' => false]);
        $service = app(FlexibleMonradService::class);
        $service->save($draw, $draft, 0);
        $record = $service->generate($draw, 1);
        $url = route('flexible-monrad.score', [$draw, $record->fixture_map['main_a']]);

        $this->putJson($url, ['revision' => 2, 'sets' => [[4, 4], [3, 5]]])
            ->assertUnprocessable();
        $this->putJson($url, ['revision' => 2, 'sets' => [[1, 4], [5, 3]]])
            ->assertUnprocessable();

        $this->assertNull(Fixture::findOrFail($record->fixture_map['main_a'])->winner_registration);
    }

    public function test_auto_schedule_respects_every_winner_and_loser_dependency_on_one_and_multiple_courts(): void
    {
        [$draw, $record] = $this->setupMixedMonrad();
        $venue = DB::table('venues')->insertGetId(['name' => 'Schedule courts', 'event_id' => $draw->event_id]);
        foreach ([1, 3] as $courts) {
            $draw->venues()->sync([$venue => ['num_courts' => $courts]]);
            $this->postJson(route('backend.individual-schedule.auto', $draw), ['start' => '2026-09-05 08:00:00', 'duration' => 60])->assertOk();
            $slots = \App\Models\OrderOfPlay::where('draw_id', $draw->id)->get()->keyBy('fixture_id');
            $this->assertCount(45, $slots);
            foreach ($record->graph['nodes'] as $key => $node) {
                $slot = $slots[$record->fixture_map[$key]];
                $this->assertEquals(60, $slot->duration_minutes);
                foreach ($node['sources'] as $source) {
                    if (! isset($source['match'])) continue;
                    $feeder = $slots[$record->fixture_map[$source['match']]];
                    $this->assertTrue(\Carbon\Carbon::parse($slot->time)->gte(\Carbon\Carbon::parse($feeder->time)->addMinutes(60)), $key.' precedes '.$source['match']);
                }
            }
            foreach ($slots->groupBy('court') as $courtSlots) {
                $end = null;
                foreach ($courtSlots->sortBy('time') as $slot) {
                    $time = \Carbon\Carbon::parse($slot->time);
                    if ($end) $this->assertTrue($time->gte($end));
                    $end = $time->addMinutes(60);
                }
            }
        }
        $revision = $record->fresh()->revision;
        $this->postJson(route('backend.individual-schedule.auto', $draw), ['start' => '2026-09-05 08:00:00', 'duration' => 60])->assertOk();
        $this->assertSame($revision, $record->fresh()->revision);
        $draw->update(['locked' => true]);
        $this->postJson(route('backend.individual-schedule.auto', $draw), ['start' => '2026-09-05 08:00:00'])->assertForbidden();
    }

    public function test_scheduler_skips_walkovers_and_manual_changes_cannot_break_dependencies(): void
    {
        [$draw, $draft, $players] = $this->setupDraw();
        $service = app(FlexibleMonradService::class);
        $service->save($draw, $draft, 0); $record = $service->generate($draw, 1);
        $venue = DB::table('venues')->insertGetId(['name' => 'Schedule court', 'event_id' => $draw->event_id]);
        $draw->venues()->attach($venue, ['num_courts' => 2]);
        $this->withdrawRegistration($draw, $players[0]->id);
        $this->postJson(route('backend.individual-schedule.auto', $draw), ['start' => '2026-09-05 08:00:00', 'duration' => 60])->assertOk();
        $a = $record->fixture_map['main_a']; $b = $record->fixture_map['main_b']; $final = $record->fixture_map['main_final'];
        $this->assertDatabaseMissing('order_of_plays', ['fixture_id' => $a]);
        $this->assertSame(0, Fixture::findOrFail($a)->scheduled);
        $save = fn ($id, $time) => $this->postJson(route('backend.individual-schedule.save', $draw), [
            'fixture_id' => $id, 'scheduled_at' => $time, 'venue_id' => $venue, 'court_label' => 2, 'duration_minutes' => 60,
        ]);
        $save($a, '2026-09-05 07:00:00')->assertUnprocessable();
        $save($final, '2026-09-05 07:00:00')->assertUnprocessable();
        $save($b, '2026-09-05 10:00:00')->assertUnprocessable();
        $save($final, '2026-09-05 10:00:00')->assertOk();
        $this->assertDatabaseHas('order_of_plays', ['fixture_id' => $final, 'duration_minutes' => 60]);
        $this->actingAs(User::factory()->create()->assignRole('admin'))
            ->postJson(route('backend.individual-schedule.auto', $draw), ['start' => '2026-09-05 08:00:00'])->assertForbidden();
    }
}
