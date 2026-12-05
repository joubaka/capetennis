<?php

namespace Tests\Feature\Draw;

use App\Models\{CategoryEvent, Draw, Event, Fixture, FlexibleMonradDraw, Registration};
use App\Services\Draw\{CavaliersFinalPositions, DrawFinalPlacementService, FlexibleMonradPdfLayout, FlexibleMonradService};
use Illuminate\Foundation\Testing\RefreshDatabase;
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
