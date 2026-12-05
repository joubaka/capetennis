<?php

namespace Tests\Feature\Draw;

use App\Models\{CategoryEvent, Draw, Event, Fixture, FlexibleMonradDraw, OrderOfPlay, Registration, User};
use App\Services\Draw\{CavaliersFinalPositions, DrawFinalPlacementService, FlexibleMonradPdfLayout, FlexibleMonradService};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class CavaliersFinalPositionsTest extends TestCase
{
    use RefreshDatabase;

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
            'sources' => array_map(fn ($i) => ['type' => 'player', 'id' => $players[$i]->id], $pair), 'section' => 'Main draw', 'round' => 1];
        FlexibleMonradDraw::create(['draw_id' => $draw->id, 'revision' => 1, 'draft' => ['size' => 4, 'mode' => 'feed_in_monrad', 'slots' => []],
            'graph' => ['nodes' => $nodes, 'positions' => $positions, 'players' => $players->pluck('id')->all()],
            'fixture_map' => ['opening' => $walkover->id, 'retirement' => $retirement->id]]);
        return [$draw, $players, $walkover, $retirement];
    }
}
