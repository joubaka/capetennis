<?php

namespace Tests\Feature\Draw;

use App\Models\{CategoryEvent, Draw, Event, Fixture, FlexibleMonradDraw, OrderOfPlay, Player, Registration, User};
use App\Services\Draw\{CavaliersFinalPositions, DrawFinalPlacementService, FlexibleMonradPdfLayout, FlexibleMonradService};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class CavaliersFinalPositionsTest extends TestCase
{
    use RefreshDatabase;

    public function test_medical_reason_annotation_is_private_read_only_for_routes_and_keeps_normal_positions_in_all_six_draws(): void
    {
        \Spatie\Permission\Models\Role::findOrCreate('super-user', 'web');
        $this->actingAs(User::factory()->create()->assignRole('super-user'));
        foreach (['U11 boys', 'U11 girls', 'U12 boys', 'U12 girls', 'U13 boys', 'U13 girls'] as $name) {
            [$draw, $players, $walkover] = $this->setupDraw();
            $draw->update(['drawName' => $name, 'published' => true]);
            foreach ($players as $index => $registration) $registration->players()->attach(Player::factory()->create(['name' => ['Alex', 'Casey', 'Dani', 'Eden'][$index], 'surname' => 'Example'])->id);
            $record = $draw->flexibleMonrad;
            $before = $this->rankingSnapshot();
            $attributes = $walkover->fresh()->getAttributes();
            $url = route('flexible-monrad.score', [$draw, $walkover->id]);
            $payload = ['revision' => $record->revision, 'sets' => null, 'walkover_winner_id' => $players[0]->id,
                'absence_scope' => 'match', 'walkover_reason' => 'medical'];
            $response = $this->putJson($url, $payload)->assertOk();
            $this->assertSame(2, collect($response->json('positions'))->firstWhere('player', $players[1]->id)['position']);
            $this->assertSame('medical', $walkover->fresh()->walkover_reason);
            $after = $this->rankingSnapshot();
            foreach ($before as $table => $rows) if (!in_array($table, ['fixtures', 'flexible_monrad_draws'], true)) $this->assertSame($rows, $after[$table], $table);
            $changed = $walkover->fresh()->getAttributes();
            unset($attributes['updated_at'], $changed['updated_at']);
            $attributes['walkover_reason'] = 'medical';
            ksort($attributes); ksort($changed);
            $this->assertSame($attributes, $changed);
            $this->assertStringNotContainsString('medical', json_encode($walkover->fresh()->toArray()));
            $public = $this->getJson(route('public.flexible-monrad.live', $draw))->assertOk();
            $this->assertStringNotContainsString('walkover_reason', $public->getContent());
            $this->assertNull($public->json('medicalWalkovers'));
            $this->assertNull($public->json('medicalSupported'));
            if ($name === 'U11 boys' && getenv('MEDICAL_WALKOVER_SNAPSHOT') === '1') {
                @mkdir(storage_path('app/testing'), 0777, true);
                file_put_contents(storage_path('app/testing/medical-walkover-workspace.html'), $this->get(route('frontend.scoring.workspace', ['event' => $draw->event_id,
                    'draw' => $draw->id, 'queue' => 'completed', 'schedule_source' => 'working', 'all_venues' => 1]))->assertOk()->getContent());
                file_put_contents(storage_path('app/testing/medical-walkover-draw.html'), app(\App\Http\Controllers\Backend\FlexibleMonradController::class)->workspace($draw->fresh())->render());
            }
            $saved = $this->rankingSnapshot();
            $payload['revision'] = $record->fresh()->revision;
            $this->putJson($url, $payload)->assertOk();
            $this->assertSame($saved, $this->rankingSnapshot(), 'Repeated medical classification must be idempotent.');
            $oldPayload = $payload; unset($oldPayload['walkover_reason']);
            $this->putJson($url, $oldPayload)->assertOk();
            $this->assertSame($saved, $this->rankingSnapshot(), 'Cached clients must preserve the existing medical classification.');
            $payload['revision']--;
            $this->putJson($url, $payload)->assertConflict();
            $this->assertSame($saved, $this->rankingSnapshot());
        }
    }

    public function test_medical_concession_does_not_excuse_an_independent_ordinary_concession_and_correction_clears_reason(): void
    {
        \Spatie\Permission\Models\Role::findOrCreate('super-user', 'web');
        $this->actingAs(User::factory()->create()->assignRole('super-user'));
        [$draw, $players, $walkover] = $this->setupDraw();
        $walkover->update(['walkover_reason' => 'medical']);
        Fixture::factory()->create(['draw_id' => $draw->id, 'stage' => 'FM', 'registration1_id' => $players[1]->id,
            'registration2_id' => $players[2]->id, 'winner_registration' => $players[2]->id, 'match_status' => 3]);
        $positions = app(CavaliersFinalPositions::class)->project($draw, $this->rows($players), 'player');
        $this->assertSame('dnf', $positions->firstWhere('player', $players[1]->id)['status']);
        app(FlexibleMonradService::class)->score($draw, $walkover->id, [[6, 2]], $draw->flexibleMonrad->revision, false);
        $this->assertNull($walkover->fresh()->walkover_reason);
        $this->assertSame(1, (int) $walkover->fresh()->match_status);
    }

    public function test_medical_event_absence_keeps_unavailability_and_only_proven_loss_ranks_are_restored_without_writes(): void
    {
        \Spatie\Permission\Models\Role::findOrCreate('super-user', 'web');
        $this->actingAs(User::factory()->create()->assignRole('super-user'));
        [$draw, $players, $walkover] = $this->setupDraw();
        foreach ($players as $registration) $registration->players()->attach(Player::factory()->create()->id);
        $this->putJson(route('flexible-monrad.score', [$draw, $walkover->id]), ['revision' => 1, 'sets' => null,
            'walkover_winner_id' => $players[0]->id, 'walkover_reason' => 'medical', 'absence_scope' => 'event'])->assertOk();
        $this->assertDatabaseHas('event_competition_absences', ['event_id' => $draw->event_id, 'fixture_id' => $walkover->id,
            'registration_id' => $players[1]->id, 'walkover_reason' => 'medical']);
        $before = $this->rankingSnapshot();
        $state = app(FlexibleMonradService::class)->state($draw->fresh());
        $this->assertSame(2, collect($state['positions'])->firstWhere('player', $players[1]->id)['position']);
        $this->assertTrue(collect($state['players'])->firstWhere('id', $players[1]->id)['withdrawn']);
        $this->assertFalse(collect($state['players'])->firstWhere('id', $players[1]->id)['eligible']);
        $this->assertSame($before, $this->rankingSnapshot());
        $occupied = collect([['position' => 2, 'player' => $players[3]->id]]);
        $this->assertSame($occupied->all(), app(\App\Services\Draw\MedicalWalkover::class)->rankingRows($draw->fresh(), $occupied, 'player',
            $draw->drawFixtures()->with('fixtureResults')->get()->keyBy('id'))->all());
    }

    public function test_medical_main_loss_then_challenge_loss_uses_final_loss_position_not_the_base_position(): void
    {
        [$draw, $players, $main, $other] = $this->setupDraw();
        $main->update(['walkover_reason' => 'medical']);
        $challenge = Fixture::factory()->create(['draw_id' => $draw->id, 'stage' => 'FM', 'match_nr' => 3,
            'registration1_id' => $players[1]->id, 'registration2_id' => $players[2]->id, 'winner_registration' => $players[2]->id, 'match_status' => 3]);
        $record = $draw->flexibleMonrad; $graph = $record->graph; $map = $record->fixture_map;
        $graph['nodes']['challenge_2'] = ['sources' => [['type' => 'loser', 'match' => 'opening'], ['type' => 'winner', 'match' => 'retirement']],
            'challenge_positions' => [2, 3], 'round' => 2, 'section' => 'Challenge play-offs'];
        $map['challenge_2'] = $challenge->id;
        $record->update(['graph' => $graph, 'fixture_map' => $map]);
        $state = app(FlexibleMonradService::class)->state($draw->fresh());
        $this->assertSame(3, collect($state['positions'])->firstWhere('player', $players[1]->id)['position']);
        $this->assertSame(2, collect($state['positions'])->firstWhere('player', $players[2]->id)['position']);
        $this->assertNotContains('DNF', array_column(app(FlexibleMonradPdfLayout::class)->build($state)['positions'], 'position'));
    }

    public function test_automatic_medical_rank_requires_exact_causal_evidence_and_does_not_write_or_restore_availability(): void
    {
        foreach (['valid', 'ordinary_cause', 'foreign_cause', 'wrong_winner', 'unresolved'] as $case) {
            [$draw, $players, $main] = $this->setupDraw();
            $main->update(['walkover_reason' => $case === 'ordinary_cause' ? null : 'medical']);
            $next = $this->continuation($draw, $players, false);
            $next->fixtureResults()->delete();
            $next->update(['registration1_id' => null, 'match_status' => $case === 'unresolved' ? 0 : 3]);
            $record = $draw->flexibleMonrad; $graph = $record->graph;
            $graph['withdrawn'] = [$players[1]->id];
            $graph['positions'][2] = ['type' => 'winner', 'match' => 'return'];
            $graph['positions'][3] = ['type' => 'loser', 'match' => 'return'];
            $graph['automatic']['return'] = 'walkover';
            $graph['notification_pairs']['return'] = ['players' => [$players[1]->id, $players[2]->id],
                'winner' => $case === 'wrong_winner' ? $players[3]->id : $players[2]->id, 'unavailable' => $players[1]->id];
            $record->update(['graph' => $graph]); $draw->unsetRelation('flexibleMonrad');
            DB::table('event_competition_absences')->insert(['event_id' => $case === 'foreign_cause' ? Event::factory()->create()->id : $draw->event_id,
                'registration_id' => $players[1]->id, 'fixture_id' => $main->id, 'walkover_reason' => 'medical',
                'user_id' => User::factory()->create()->id, 'created_at' => now(), 'updated_at' => now()]);
            $before = $this->rankingSnapshot();
            $rows = collect([['position' => 2, 'player' => $players[2]->id], ['position' => 3, 'player' => null]]);
            $ranked = app(\App\Services\Draw\MedicalWalkover::class)->rankingRows($draw->fresh(), $rows, 'player', $draw->drawFixtures()->with('fixtureResults')->get()->keyBy('id'));
            $this->assertSame($case === 'valid' ? $players[1]->id : null, $ranked->firstWhere('position', 3)['player'], $case);
            $this->assertSame($before, $this->rankingSnapshot(), $case);
        }
    }

    public function test_medical_metadata_is_venue_scoped_and_locked_writer_denies_a_different_venue(): void
    {
        [$draw, $players, $own, $other] = $this->setupDraw();
        $own->update(['walkover_reason' => 'medical']); $other->update(['match_status' => 3, 'walkover_reason' => 'medical']);
        $a = \App\Models\Venue::forceCreate(['name' => 'Authorized venue']);
        $b = \App\Models\Venue::forceCreate(['name' => 'Other venue']);
        foreach ([[$own, $a], [$other, $b]] as [$fixture, $venue]) OrderOfPlay::create(['fixture_id' => $fixture->id, 'draw_id' => $draw->id,
            'venue_id' => $venue->id, 'time' => '2026-12-06 08:00:00', 'court' => '1']);
        \Spatie\Permission\Models\Role::findOrCreate('score-keeper', 'web');
        $actor = User::factory()->create()->assignRole('score-keeper');
        \App\Models\EventConvenor::create(['event_id' => $draw->event_id, 'user_id' => $actor->id, 'role' => 'score-keeper', 'venue_id' => $a->id]);
        $this->actingAs($actor);
        $this->getJson(route('flexible-monrad.live', $draw))->assertForbidden();
        $this->assertSame([$own->id], app(\App\Services\Draw\MedicalWalkover::class)->visibleFixtureIds($draw));
        $before = $this->rankingSnapshot();
        try {
            app(FlexibleMonradService::class)->score($draw, $other->id, null, 1, false, null, $players[2]->id, null, 'match', null);
            $this->fail('Locked service must reject another venue even when called directly.');
        } catch (\Symfony\Component\HttpKernel\Exception\HttpException $exception) {
            $this->assertSame(403, $exception->getStatusCode());
        }
        $this->assertSame($before, $this->rankingSnapshot());
        $this->putJson(route('flexible-monrad.score', [$draw, $own->id]), ['revision' => 1, 'sets' => null,
            'walkover_winner_id' => $players[0]->id, 'absence_scope' => 'event', 'walkover_reason' => 'medical'])->assertForbidden();
        $this->assertSame($before, $this->rankingSnapshot());
        $this->putJson(route('flexible-monrad.score', [$draw, $own->id]), ['revision' => 1, 'sets' => null,
            'walkover_winner_id' => $players[0]->id, 'absence_scope' => 'match', 'walkover_reason' => null])->assertOk();
        $this->assertNull($own->fresh()->walkover_reason);
        $this->assertSame('medical', $other->fresh()->walkover_reason);
    }

    public function test_new_medical_walkover_advances_opponent_and_rejects_reason_without_a_walkover_or_supported_event(): void
    {
        \Spatie\Permission\Models\Role::findOrCreate('super-user', 'web');
        $this->actingAs(User::factory()->create()->assignRole('super-user'));
        [$draw, $players, $fixture] = $this->setupDraw();
        $fixture->update(['winner_registration' => null, 'match_status' => 0]);
        $url = route('flexible-monrad.score', [$draw, $fixture->id]);
        $before = $this->rankingSnapshot();
        $this->putJson($url, ['revision' => 1, 'sets' => [[6, 2]], 'walkover_reason' => 'medical'])->assertUnprocessable();
        $this->assertSame($before, $this->rankingSnapshot());
        $this->putJson($url, ['revision' => 1, 'sets' => null, 'walkover_winner_id' => $players[0]->id,
            'walkover_reason' => 'medical'])->assertOk();
        $this->assertTrue($fixture->fresh()->isWalkover());
        $this->assertSame($players[0]->id, (int) $fixture->fresh()->winner_registration);
        $this->assertSame('medical', $fixture->fresh()->walkover_reason);
        $this->assertSame(0, $fixture->fixtureResults()->count());
        $draw->event()->update(['eventType' => 1]);
        $before = $this->rankingSnapshot();
        $this->putJson($url, ['revision' => $draw->flexibleMonrad()->value('revision'), 'sets' => null,
            'walkover_winner_id' => $players[0]->id, 'walkover_reason' => 'medical'])->assertUnprocessable();
        $this->assertSame($before, $this->rankingSnapshot());
    }

    public function test_walkover_loser_is_unranked_in_shared_state_pdf_and_standard_positions_but_retirement_and_winner_keep_positions(): void
    {
        [$draw, $players, $walkover, $retirement] = $this->setupDraw();
        $state = app(FlexibleMonradService::class)->state($draw);
        $positions = collect($state['positions']);
        $this->assertSame([$players[0]->id, $players[2]->id, $players[3]->id, $players[1]->id], $positions->pluck('player')->all());
        $this->assertSame([1, 3, 4, null], $positions->pluck('position')->all());
        $this->assertSame('dnf', $positions->last()['status']);
        $layout = app(FlexibleMonradPdfLayout::class)->build($state);
        $this->assertSame('DNF', end($layout['positions'])['position']);
        $standard = app(DrawFinalPlacementService::class)->forDraw($draw);
        $this->assertSame('dnf', $standard->last()['status']);
        $html = view('draw.partials.final-positions', ['draw' => $draw, 'placements' => $standard, 'adjustments' => collect()])->render();
        $this->assertStringContainsString('Did not finish', $html);
        $this->assertStringContainsString('DNF', $html);
        $this->assertSame(3, (int) $walkover->fresh()->match_status);
        $this->assertSame(4, (int) $retirement->fresh()->match_status);
        $this->assertSame(0, $walkover->fixtureResults()->count());
    }

    public function test_corrections_remove_dnf_and_other_events_and_structural_byes_do_not_disqualify_players(): void
    {
        [$draw, $players, $walkover] = $this->setupDraw();
        $other = Draw::factory()->create();
        Fixture::factory()->create(['draw_id' => $other->id, 'registration1_id' => $players[2]->id,
            'registration2_id' => $players[3]->id, 'winner_registration' => $players[2]->id, 'match_status' => 3]);
        $walkover->update(['registration2_id' => null]);
        $rows = collect($players)->map(fn ($player, $index) => ['position' => $index + 1, 'player' => $player->id]);
        $this->assertSame($rows->all(), app(CavaliersFinalPositions::class)->project($draw, $rows, 'player')->all());
        $walkover->update(['registration2_id' => $players[1]->id, 'match_status' => 0, 'winner_registration' => null]);
        $this->assertSame($rows->all(), app(CavaliersFinalPositions::class)->project($draw, $rows, 'player')->all());
        $walkover->update(['match_status' => 3, 'winner_registration' => $players[0]->id]);
        $walkover->update(['stage' => 'RR', 'round_robin_voided_registration_id' => $players[1]->id]);
        $this->assertSame($rows->all(), app(CavaliersFinalPositions::class)->project($draw, $rows, 'player')->all());
        $walkover->update(['stage' => 'FM', 'round_robin_voided_registration_id' => null]);
        $draw->event->update(['eventType' => 1]);
        $draw->unsetRelation('event');
        $this->assertSame($rows->all(), app(CavaliersFinalPositions::class)->project($draw, $rows, 'player')->all());
    }

    public function test_automatic_assigned_walkover_retains_dnf_identity_after_slot_is_removed(): void
    {
        [$draw, $players, $walkover] = $this->setupDraw();
        $walkover->update(['registration2_id' => null]);
        $record = $draw->flexibleMonrad;
        $graph = $record->graph;
        $graph['automatic']['opening'] = 'walkover';
        $graph['notification_pairs']['opening'] = ['players' => [$players[0]->id, $players[1]->id],
            'winner' => $players[0]->id, 'unavailable' => $players[1]->id];
        $record->update(['graph' => $graph]);
        $draw->unsetRelation('flexibleMonrad');
        $result = app(CavaliersFinalPositions::class)->project($draw, collect(), 'player');
        $this->assertSame($players[1]->id, $result->sole()['player']);
        $this->assertNull($result->sole()['position']);
        $graph['automatic']['opening'] = 'void';
        $record->update(['graph' => $graph]);
        $draw->unsetRelation('flexibleMonrad');
        $this->assertTrue(app(CavaliersFinalPositions::class)->project($draw, collect(), 'player')->isEmpty());
    }

    public function test_real_played_return_restores_original_position_in_state_standard_and_pdf_without_mutating_history_or_booking(): void
    {
        [$draw, $players, $walkover] = $this->setupDraw();
        $played = $this->continuation($draw, $players);
        $pending = Fixture::factory()->create(['draw_id' => $draw->id, 'stage' => 'FM', 'registration1_id' => $players[1]->id, 'registration2_id' => $players[3]->id, 'match_nr' => 4]);
        OrderOfPlay::create(['draw_id' => $draw->id, 'fixture_id' => $pending->id, 'venue_id' => 1, 'court' => '3', 'time' => '2026-12-06 09:30:00']);
        $record = $draw->flexibleMonrad;
        $graph = $record->graph; $map = $record->fixture_map;
        $graph['nodes']['challenge'] = ['sources' => [['type' => 'winner', 'match' => 'return'], ['type' => 'player', 'id' => $players[3]->id]], 'round' => 3, 'section' => 'Challenge'];
        $map['challenge'] = $pending->id; $record->update(['graph' => $graph, 'fixture_map' => $map]);
        $draw->unsetRelation('flexibleMonrad');
        $tables = ['fixtures', 'fixture_results', 'order_of_plays', 'published_schedule_assignments', 'event_competition_absences',
            'category_event_registrations', 'draws', 'flexible_monrad_draws', 'wallet_transactions'];
        $before = collect($tables)->mapWithKeys(fn ($table) => [$table => DB::table($table)->orderBy('id')->get()->all()]);
        $state = app(FlexibleMonradService::class)->state($draw);
        $this->assertSame(2, collect($state['positions'])->firstWhere('player', $players[1]->id)['position']);
        $this->assertFalse(collect($state['positions'])->contains(fn ($row) => ($row['status'] ?? null) === 'dnf'));
        $this->assertFalse(app(DrawFinalPlacementService::class)->forDraw($draw)->contains(fn ($row) => ($row['status'] ?? null) === 'dnf'));
        $standardRows = $this->rows($players)->map(fn ($row) => ['position' => $row['position'], 'registration_id' => $row['player']]);
        $this->assertSame($standardRows->all(), app(CavaliersFinalPositions::class)->project($draw, $standardRows)->all());
        $layout = app(FlexibleMonradPdfLayout::class)->build($state);
        $this->assertNotContains('DNF', array_column($layout['positions'], 'position'));
        foreach ($before as $table => $rows) $this->assertEquals($rows, DB::table($table)->orderBy('id')->get()->all(), $table.' changed during ranking reads');
        $this->assertTrue($walkover->fresh()->isWalkover());
        $this->assertSame(1, $played->fresh()->fixtureResults->count());
        $this->assertSame(0, (int) $pending->fresh()->match_status);
    }

    public function test_playing_again_can_be_a_loss_and_dependency_order_does_not_follow_fixture_ids(): void
    {
        [$draw, $players, $walkover] = $this->setupDraw();
        $played = $this->continuation($draw, $players, false);
        $replacement = $walkover->replicate(); $replacement->id = $played->id + 100; $replacement->save(); $walkover->delete();
        $record = $draw->flexibleMonrad; $map = $record->fixture_map; $map['opening'] = $replacement->id;
        $record->update(['fixture_map' => $map]); $draw->unsetRelation('flexibleMonrad');
        $this->assertGreaterThan($played->id, $replacement->id);
        $this->assertSame($this->rows($players)->all(), app(CavaliersFinalPositions::class)->project($draw, $this->rows($players), 'player')->all());
    }

    public function test_a_later_terminal_conceded_walkover_still_means_dnf_after_return(): void
    {
        [$draw, $players] = $this->setupDraw(); $this->continuation($draw, $players);
        $last = Fixture::factory()->create(['draw_id' => $draw->id, 'registration1_id' => $players[1]->id, 'registration2_id' => $players[3]->id,
            'winner_registration' => $players[3]->id, 'match_status' => 3]);
        $record = $draw->flexibleMonrad; $graph = $record->graph; $map = $record->fixture_map;
        $graph['nodes']['last'] = ['sources' => [['type' => 'winner', 'match' => 'return'], ['type' => 'player', 'id' => $players[3]->id]], 'round' => 3, 'section' => 'Final'];
        $map['last'] = $last->id; $record->update(['graph' => $graph, 'fixture_map' => $map]); $draw->unsetRelation('flexibleMonrad');
        $this->assertSame('dnf', app(CavaliersFinalPositions::class)->project($draw, $this->rows($players), 'player')->last()['status']);
    }

    public function test_explicit_event_absence_retained_graph_withdrawal_and_inactive_entry_override_a_played_return(): void
    {
        foreach (['event', 'graph', 'entry'] as $kind) {
            [$draw, $players, $walkover] = $this->setupDraw(); $this->continuation($draw, $players);
            if ($kind === 'event') DB::table('event_competition_absences')->insert(['event_id' => $draw->event_id, 'registration_id' => $players[1]->id,
                'fixture_id' => $walkover->id, 'user_id' => User::factory()->create()->id, 'created_at' => now(), 'updated_at' => now()]);
            if ($kind === 'graph') { $record = $draw->flexibleMonrad; $graph = $record->graph; $graph['withdrawn'] = [$players[1]->id]; $record->update(['graph' => $graph]); $draw->unsetRelation('flexibleMonrad'); }
            if ($kind === 'entry') DB::table('category_event_registrations')->where('registration_id', $players[1]->id)->update(['withdrawn_at' => now()]);
            $this->assertSame('dnf', app(CavaliersFinalPositions::class)->project($draw, $this->rows($players), 'player')->last()['status'], $kind);
        }
    }

    public function test_carried_bye_received_walkover_partial_retired_void_and_invalid_scores_do_not_prove_return(): void
    {
        foreach (['carried', 'bye', 'received', 'partial', 'retired', 'void', 'invalid', 'wrong_winner'] as $kind) {
            [$draw, $players] = $this->setupDraw(); $fixture = $this->continuation($draw, $players);
            if ($kind === 'carried') { $record = $draw->flexibleMonrad; $graph = $record->graph; $graph['automatic']['return'] = 'previous_result'; $record->update(['graph' => $graph]); $draw->unsetRelation('flexibleMonrad'); }
            if (in_array($kind, ['bye', 'received'], true)) { $fixture->fixtureResults()->delete(); $fixture->update(['match_status' => 3]); }
            if ($kind === 'bye') $fixture->update(['registration2_id' => null]);
            if ($kind === 'partial') $fixture->update(['match_status' => 2]);
            if ($kind === 'retired') $fixture->update(['match_status' => 4]);
            if ($kind === 'void') $fixture->update(['stage' => 'RR', 'round_robin_voided_registration_id' => $players[1]->id]);
            if ($kind === 'invalid') $fixture->fixtureResults()->update(['registration1_score' => 2, 'registration2_score' => 2]);
            if ($kind === 'wrong_winner') $fixture->update(['winner_registration' => $players[2]->id]);
            $this->assertSame('dnf', app(CavaliersFinalPositions::class)->project($draw, $this->rows($players), 'player')->last()['status'], $kind);
        }
    }

    public function test_wrong_branch_unrelated_graph_and_foreign_draw_results_do_not_prove_return(): void
    {
        foreach (['winner_branch', 'independent', 'foreign', 'stale_source', 'invalid_source_winner'] as $kind) {
            [$draw, $players] = $this->setupDraw(); $fixture = $this->continuation($draw, $players);
            $record = $draw->flexibleMonrad; $graph = $record->graph;
            if ($kind === 'winner_branch') $graph['nodes']['return']['sources'][0]['type'] = 'winner';
            if ($kind === 'independent') $graph['nodes']['return']['sources'][0] = ['type' => 'player', 'id' => $players[1]->id];
            if ($kind === 'foreign') $fixture->update(['draw_id' => Draw::factory()->create()->id]);
            if ($kind === 'stale_source') $graph['nodes']['opening']['sources'][1]['id'] = $players[3]->id;
            if ($kind === 'invalid_source_winner') Fixture::whereKey($record->fixture_map['retirement'])->update(['winner_registration' => $players[0]->id]);
            $record->update(['graph' => $graph]); $draw->unsetRelation('flexibleMonrad');
            $this->assertSame('dnf', app(CavaliersFinalPositions::class)->project($draw, $this->rows($players), 'player')->last()['status'], $kind);
        }
    }

    public function test_earlier_played_game_does_not_clear_a_later_walkover_even_with_a_higher_fixture_id(): void
    {
        [$draw, $players] = $this->setupDraw();
        $earlier = Fixture::factory()->create(['draw_id' => $draw->id, 'stage' => 'FM', 'registration1_id' => $players[1]->id,
            'registration2_id' => $players[3]->id, 'winner_registration' => $players[1]->id, 'match_status' => 1]);
        $earlier->fixtureResults()->create(['set_nr' => 1, 'registration1_score' => 6, 'registration2_score' => 2,
            'winner_registration' => $players[1]->id, 'loser_registration' => $players[3]->id]);
        $record = $draw->flexibleMonrad; $graph = $record->graph; $map = $record->fixture_map;
        $graph['nodes']['before'] = ['sources' => [['type' => 'player', 'id' => $players[1]->id], ['type' => 'player', 'id' => $players[3]->id]], 'round' => 0, 'section' => 'Before'];
        $graph['nodes']['opening']['sources'][1] = ['type' => 'winner', 'match' => 'before'];
        $map['before'] = $earlier->id; $record->update(['graph' => $graph, 'fixture_map' => $map]); $draw->unsetRelation('flexibleMonrad');
        $this->assertSame('dnf', app(CavaliersFinalPositions::class)->project($draw, $this->rows($players), 'player')->last()['status']);
    }

    public function test_valid_carried_intermediate_can_route_to_a_real_return_but_does_not_itself_clear_dnf(): void
    {
        [$draw, $players, , $retirement] = $this->setupDraw(); $carry = $this->continuation($draw, $players);
        $retirement->fixtureResults()->create(['set_nr' => 1, 'registration1_score' => 3, 'registration2_score' => 1,
            'winner_registration' => $players[2]->id, 'loser_registration' => $players[3]->id]);
        $carry->fixtureResults()->delete(); $carry->update(['match_status' => 5]);
        $prior = Fixture::factory()->create(['draw_id' => $draw->id, 'stage' => 'FM', 'match_nr' => 0,
            'registration1_id' => $players[1]->id, 'registration2_id' => $players[2]->id, 'winner_registration' => $players[1]->id, 'match_status' => 1]);
        $prior->fixtureResults()->create(['set_nr' => 1, 'registration1_score' => 6, 'registration2_score' => 2,
            'winner_registration' => $players[1]->id, 'loser_registration' => $players[2]->id]);
        $record = $draw->flexibleMonrad; $graph = $record->graph; $map = $record->fixture_map;
        $graph['nodes']['prior'] = ['sources' => [['type' => 'player', 'id' => $players[1]->id], ['type' => 'player', 'id' => $players[2]->id]], 'round' => 0, 'section' => 'Prior'];
        $graph['nodes']['opening']['sources'][1] = ['type' => 'winner', 'match' => 'prior'];
        $graph['automatic']['return'] = 'previous_result';
        $map['prior'] = $prior->id;
        $record->update(['graph' => $graph, 'fixture_map' => $map]); $draw->unsetRelation('flexibleMonrad');
        $this->assertSame('dnf', app(CavaliersFinalPositions::class)->project($draw, $this->rows($players), 'player')->last()['status']);
        $played = Fixture::factory()->create(['draw_id' => $draw->id, 'stage' => 'FM', 'match_nr' => 4, 'registration1_id' => $players[1]->id,
            'registration2_id' => $players[3]->id, 'winner_registration' => $players[1]->id, 'match_status' => 1]);
        $played->fixtureResults()->create(['set_nr' => 1, 'registration1_score' => 6, 'registration2_score' => 2,
            'winner_registration' => $players[1]->id, 'loser_registration' => $players[3]->id]);
        $graph['nodes']['after'] = ['sources' => [['type' => 'winner', 'match' => 'return'], ['type' => 'loser', 'match' => 'retirement']], 'round' => 3, 'section' => 'After carry'];
        $map['after'] = $played->id; $record->update(['graph' => $graph, 'fixture_map' => $map]); $draw->unsetRelation('flexibleMonrad');
        $this->assertSame($this->rows($players)->all(), app(CavaliersFinalPositions::class)->project($draw, $this->rows($players), 'player')->all());
        $prior->update(['match_status' => 0]);
        $this->assertSame('dnf', app(CavaliersFinalPositions::class)->project($draw, $this->rows($players), 'player')->last()['status']);
        $prior->update(['match_status' => 1]);
        $carry->update(['winner_registration' => $players[2]->id]);
        $this->assertSame('dnf', app(CavaliersFinalPositions::class)->project($draw, $this->rows($players), 'player')->last()['status']);
    }

    public function test_match_only_challenge_walkover_keeps_normal_loser_position_in_all_six_categories_and_all_presentations(): void
    {
        foreach (['U11 boys', 'U11 girls', 'U12 boys', 'U12 girls', 'U13 boys', 'U13 girls'] as $name) {
            [$draw, $players, $opening, $other] = $this->setupDraw();
            $draw->update(['published' => true, 'drawName' => $name]);
            $draw->settings()->update(['playoff_config' => []]);
            foreach ($players as $index => $registration) $registration->players()->attach(Player::factory()->create(['name' => $name, 'surname' => 'Player '.$index])->id);
            foreach ([[$opening, 0, 1], [$other, 2, 3]] as [$fixture, $winner, $loser]) {
                $fixture->update(['match_status' => 1, 'winner_registration' => $players[$winner]->id]);
                $fixture->fixtureResults()->create(['set_nr' => 1, 'registration1_score' => 6, 'registration2_score' => 2,
                    'winner_registration' => $players[$winner]->id, 'loser_registration' => $players[$loser]->id]);
            }
            $target = Fixture::factory()->create(['draw_id' => $draw->id, 'stage' => 'FM', 'match_nr' => 100, 'position' => 2]);
            $record = $draw->flexibleMonrad; $graph = $record->graph; $map = $record->fixture_map;
            $graph['positions'] = [1 => ['type' => 'loser', 'match' => 'opening'], 2 => ['type' => 'winner', 'match' => 'opening'],
                3 => ['type' => 'winner', 'match' => 'retirement'], 4 => ['type' => 'loser', 'match' => 'retirement']];
            $graph['base_positions'] = $graph['positions'];
            $graph['challenge_playoffs'] = true; $graph['challenge_pairs'] = [2];
            $graph['nodes']['challenge_2'] = ['sources' => [['type' => 'winner', 'match' => 'opening', 'base_position' => 2],
                ['type' => 'winner', 'match' => 'retirement', 'base_position' => 3]], 'prerequisites' => ['opening', 'retirement'],
                'challenge_positions' => [2, 3], 'round' => 1, 'section' => 'Challenge play-offs', 'label' => 'Challenge 2–3', 'path' => null];
            $map['challenge_2'] = $target->id;
            $record->update(['graph' => $graph, 'fixture_map' => $map]);
            $draw->unsetRelation('flexibleMonrad');
            app(FlexibleMonradService::class)->score($draw, $target->id, null, $record->revision, false,
                walkoverWinnerId: $players[2]->id, absenceScope: 'match');
            $this->assertSame(3, (int) $target->fresh()->match_status);
            $this->assertSame($players[2]->id, (int) $target->fresh()->winner_registration);
            $this->assertSame(0, $target->fixtureResults()->count());
            $this->assertDatabaseMissing('event_competition_absences', ['registration_id' => $players[0]->id]);
            $before = $this->rankingSnapshot();
            $state = app(FlexibleMonradService::class)->state($draw->fresh());
            $positions = collect($state['positions']);
            $this->assertSame(2, $positions->firstWhere('player', $players[2]->id)['position']);
            $this->assertSame(3, $positions->firstWhere('player', $players[0]->id)['position']);
            $this->assertFalse($positions->contains(fn ($row) => ($row['status'] ?? null) === 'dnf'));
            $layout = app(FlexibleMonradPdfLayout::class)->build($state);
            $this->assertNotContains('DNF', array_column($layout['positions'], 'position'));
            $standard = app(DrawFinalPlacementService::class)->forDraw($draw->fresh());
            $this->assertNotNull($standard->firstWhere('registration_id', $players[0]->id), json_encode($standard->all()));
            $this->assertSame(3, $standard->firstWhere('registration_id', $players[0]->id)['position']);
            $this->assertFalse($standard->contains(fn ($row) => ($row['status'] ?? null) === 'dnf'));
            $html = view('draw.partials.final-positions', ['draw' => $draw->fresh(), 'placements' => $standard, 'adjustments' => collect()])->render();
            $this->assertStringNotContainsString('DNF', $html);
            $public = $this->getJson(route('public.flexible-monrad.live', $draw))->assertOk()->json('state.positions');
            $this->assertSame(3, collect($public)->firstWhere('player', $players[0]->id)['position']);
            $this->assertSame($before, $this->rankingSnapshot());
        }
    }

    public function test_challenge_raw_and_automatic_pair_evidence_do_not_make_dnf_but_an_independent_main_concession_still_does(): void
    {
        [$draw, $players, $walkover] = $this->setupDraw();
        $record = $draw->flexibleMonrad; $graph = $record->graph;
        $graph['nodes']['opening']['challenge_positions'] = [2, 3];
        $record->update(['graph' => $graph]); $draw->unsetRelation('flexibleMonrad');
        $this->assertSame($this->rows($players)->all(), app(CavaliersFinalPositions::class)->project($draw, $this->rows($players), 'player')->all());
        $walkover->update(['registration2_id' => null]);
        $graph['automatic']['opening'] = 'walkover';
        $graph['notification_pairs']['opening'] = ['players' => [$players[0]->id, $players[1]->id], 'winner' => $players[0]->id, 'unavailable' => $players[1]->id];
        $record->update(['graph' => $graph]); $draw->unsetRelation('flexibleMonrad');
        $this->assertSame($this->rows($players)->all(), app(CavaliersFinalPositions::class)->project($draw, $this->rows($players), 'player')->all());
        Fixture::factory()->create(['draw_id' => $draw->id, 'stage' => 'FM', 'registration1_id' => $players[1]->id,
            'registration2_id' => $players[3]->id, 'winner_registration' => $players[3]->id, 'match_status' => 3]);
        $rows = app(CavaliersFinalPositions::class)->project($draw, $this->rows($players), 'player');
        $this->assertSame($players[1]->id, $rows->last()['player']);
        $this->assertSame('dnf', $rows->last()['status']);
    }

    public function test_only_canonical_challenge_metadata_exempts_a_walkover(): void
    {
        foreach (['ordinary', 'fake_stage', 'foreign_record', 'pc', 'pc_foreign', 'interpro', 'interpro_unknown'] as $kind) {
            [$draw, $players, $walkover] = $this->setupDraw();
            if ($kind === 'fake_stage') $walkover->update(['stage' => 'CHALLENGE', 'match_nr' => 5002]);
            if ($kind === 'foreign_record') {
                [$foreign] = $this->setupDraw();
                $record = $foreign->flexibleMonrad; $graph = $record->graph;
                $graph['nodes']['opening']['challenge_positions'] = [2, 3]; $record->graph = $graph;
                $record->fixture_map = ['opening' => $walkover->id];
                $draw->setRelation('flexibleMonrad', $record);
            }
            if (str_starts_with($kind, 'pc')) {
                $walkover->update(['stage' => 'PC2']);
                $id = $kind === 'pc' ? $walkover->id : Fixture::factory()->create(['draw_id' => Draw::factory()->create()->id, 'stage' => 'PC2'])->id;
                $draw->settings()->update(['workflow' => 'round_robin_playoffs', 'playoff_config' => [[\App\Services\Draw\PositionChallengeService::KEY => [2 => ['fixture_id' => $id]]]]]);
                $draw->unsetRelation('settings');
            }
            if (str_starts_with($kind, 'interpro')) {
                $walkover->update(['stage' => 'CHALLENGE', 'match_nr' => $kind === 'interpro' ? 5002 : 9999]);
                $draw->settings()->update(['workflow' => 'round_robin_playoffs', 'preset_key' => \App\Services\Draw\InterproRoundRobinFormat::PRESET,
                    'playoff_config' => ['challenge_playoffs' => true, 'challenge_pairs' => [2]]]);
                $draw->unsetRelation('settings');
            }
            $rows = app(CavaliersFinalPositions::class)->project($draw, $this->rows($players), 'player');
            $this->assertSame(in_array($kind, ['pc', 'interpro'], true), !$rows->contains(fn ($row) => ($row['status'] ?? null) === 'dnf'), $kind);
        }
    }

    public function test_earlier_main_draw_dnf_is_not_cleared_by_a_later_challenge_walkover_on_its_loser_route(): void
    {
        [$draw, $players, $opening, $other] = $this->setupDraw();
        $other->update(['match_status' => 1]);
        $other->fixtureResults()->create(['set_nr' => 1, 'registration1_score' => 6, 'registration2_score' => 2,
            'winner_registration' => $players[2]->id, 'loser_registration' => $players[3]->id]);
        $challenge = Fixture::factory()->create(['draw_id' => $draw->id, 'stage' => 'FM', 'match_nr' => 100,
            'registration1_id' => $players[1]->id, 'registration2_id' => $players[2]->id, 'winner_registration' => $players[2]->id, 'match_status' => 3]);
        $record = $draw->flexibleMonrad; $graph = $record->graph; $map = $record->fixture_map;
        $graph['nodes']['challenge_2'] = ['sources' => [['type' => 'loser', 'match' => 'opening'], ['type' => 'winner', 'match' => 'retirement']],
            'challenge_positions' => [2, 3], 'round' => 1, 'section' => 'Challenge play-offs'];
        $graph['challenge_playoffs'] = true; $graph['challenge_pairs'] = [2];
        $map['challenge_2'] = $challenge->id;
        $record->update(['graph' => $graph, 'fixture_map' => $map]); $draw->unsetRelation('flexibleMonrad');
        $rows = app(CavaliersFinalPositions::class)->project($draw, $this->rows($players), 'player');
        $this->assertSame($players[1]->id, $rows->last()['player']);
        $this->assertSame('dnf', $rows->last()['status']);
        $this->assertTrue($opening->fresh()->isWalkover());
        $this->assertTrue($challenge->fresh()->isWalkover());
        $this->assertSame(0, $challenge->fixtureResults()->count());
    }

    private function rankingSnapshot(): array
    {
        return collect(['fixtures', 'fixture_results', 'order_of_plays', 'schedules', 'published_schedule_assignments', 'event_competition_absences', 'category_event_registrations', 'flexible_monrad_draws', 'match_result_notifications'])
            ->mapWithKeys(fn ($table) => [$table => DB::table($table)->orderBy('id')->get()->toJson()])->all();
    }

    private function rows($players)
    {
        return collect($players)->map(fn ($player, $index) => ['position' => $index + 1, 'player' => $player->id]);
    }

    private function continuation(Draw $draw, $players, bool $win = true): Fixture
    {
        $fixture = Fixture::factory()->create(['draw_id' => $draw->id, 'stage' => 'FM', 'match_nr' => 3, 'registration1_id' => $players[1]->id,
            'registration2_id' => $players[2]->id, 'winner_registration' => $players[$win ? 1 : 2]->id, 'match_status' => 1]);
        $fixture->fixtureResults()->create(['set_nr' => 1, 'registration1_score' => $win ? 6 : 2, 'registration2_score' => $win ? 2 : 6,
            'winner_registration' => $players[$win ? 1 : 2]->id, 'loser_registration' => $players[$win ? 2 : 1]->id]);
        $record = $draw->flexibleMonrad; $graph = $record->graph; $map = $record->fixture_map;
        $graph['nodes']['return'] = ['sources' => [['type' => 'loser', 'match' => 'opening'], ['type' => 'winner', 'match' => 'retirement']], 'round' => 2, 'section' => 'Lower placement'];
        $map['return'] = $fixture->id; $record->update(['graph' => $graph, 'fixture_map' => $map]); $draw->unsetRelation('flexibleMonrad');
        return $fixture;
    }

    private function setupDraw(): array
    {
        $event = Event::factory()->create(['eventType' => 5]);
        $category = CategoryEvent::factory()->create(['event_id' => $event->id]);
        $draw = Draw::factory()->create(['event_id' => $event->id, 'category_event_id' => $category->id]);
        $draw->settings()->create(['workflow' => 'feed_in_monrad', 'num_sets' => 1]);
        $players = Registration::factory()->count(4)->create();
        foreach ($players as $player) $player->categoryEvents()->attach($category->id, ['status' => 'registered', 'payment_status_id' => 1]);
        $walkover = Fixture::factory()->create(['draw_id' => $draw->id, 'stage' => 'FM', 'match_nr' => 1,
            'registration1_id' => $players[0]->id, 'registration2_id' => $players[1]->id, 'winner_registration' => $players[0]->id, 'match_status' => 3]);
        $retirement = Fixture::factory()->create(['draw_id' => $draw->id, 'stage' => 'FM', 'match_nr' => 2,
            'registration1_id' => $players[2]->id, 'registration2_id' => $players[3]->id, 'winner_registration' => $players[2]->id, 'match_status' => 4]);
        $nodes = [];
        $positions = [];
        foreach ($players as $index => $player) $positions[$index + 1] = ['type' => 'player', 'id' => $player->id];
        foreach (['opening' => [0, 1], 'retirement' => [2, 3]] as $key => $pair) $nodes[$key] = [
            'sources' => array_map(fn ($i) => ['type' => 'player', 'id' => $players[$i]->id], $pair), 'section' => 'Main draw', 'round' => 1,
            'path' => $key === 'opening' ? 'a' : 'b', 'label' => 'Semifinals'];
        FlexibleMonradDraw::create(['draw_id' => $draw->id, 'revision' => 1, 'draft' => ['size' => 4, 'mode' => 'feed_in_monrad', 'slots' => []],
            'graph' => ['nodes' => $nodes, 'positions' => $positions, 'players' => $players->pluck('id')->all()],
            'fixture_map' => ['opening' => $walkover->id, 'retirement' => $retirement->id]]);
        return [$draw, $players, $walkover, $retirement];
    }
}
