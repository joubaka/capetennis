<?php

namespace Tests\Feature\Draw;

use App\Models\{CategoryEvent, Draw, Event, Fixture, FixtureResult, FlexibleMonradDraw, Registration};
use App\Services\Draw\FlexibleMonradService;
use App\Services\Scoring\ScoringMatchPresentation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class FlexibleMonradPreviousResultTest extends TestCase
{
    use RefreshDatabase;

    public function test_reconciliation_carries_scores_without_new_played_evidence_and_blocks_replay(): void
    {
        $event = Event::factory()->create();
        $category = CategoryEvent::factory()->create(['event_id' => $event->id]);
        $draw = Draw::factory()->create(['event_id' => $event->id, 'category_event_id' => $category->id]);
        $draw->settings()->create(['workflow' => 'feed_in_monrad', 'num_sets' => 1]);
        $players = Registration::factory()->count(2)->create();
        foreach ($players as $player) $player->categoryEvents()->attach($category->id, ['status' => 'registered', 'payment_status_id' => 1]);
        [$a, $b] = $players->pluck('id')->all();
        $source = Fixture::factory()->create(['draw_id' => $draw->id, 'stage' => 'FM', 'match_nr' => 1,
            'registration1_id' => $a, 'registration2_id' => $b, 'winner_registration' => $a, 'match_status' => 1]);
        FixtureResult::factory()->create(['fixture_id' => $source->id, 'registration1_score' => 6,
            'registration2_score' => 3, 'winner_registration' => $a, 'loser_registration' => $b]);
        $repeat = Fixture::factory()->create(['draw_id' => $draw->id, 'stage' => 'FM', 'match_nr' => 2]);
        $graph = ['nodes' => [
            'opening' => ['sources' => [['type' => 'player', 'id' => $a], ['type' => 'player', 'id' => $b]], 'section' => 'Main draw', 'round' => 1],
            'repeat' => ['sources' => [['type' => 'loser', 'match' => 'opening'], ['type' => 'winner', 'match' => 'opening']], 'section' => 'Positions 1–2', 'round' => 1],
        ], 'positions' => [1 => ['type' => 'winner', 'match' => 'repeat'], 2 => ['type' => 'loser', 'match' => 'repeat']], 'players' => [$a, $b]];
        $record = FlexibleMonradDraw::create(['draw_id' => $draw->id, 'revision' => 1,
            'draft' => ['mode' => 'feed_in_monrad', 'size' => 2, 'slots' => []], 'graph' => $graph,
            'fixture_map' => ['opening' => $source->id, 'repeat' => $repeat->id]]);
        $service = app(FlexibleMonradService::class);
        // Operational writers must recognize a carry even before reconciliation persists status 5.
        $matches = collect([$repeat->fresh()]);
        app(ScoringMatchPresentation::class)->prepare($matches);
        $this->assertTrue($matches[0]->scoring_no_match_required);
        $service->reconcileWithdrawals($draw, 1);
        $state = $service->state($draw->fresh());
        $match = ((array) $state['matches'])['repeat'];
        $this->assertSame([[3, 6]], $match['sets']);
        $this->assertSame($a, $match['winner']);
        $this->assertSame($source->id, $match['previous_result']['id']);
        $this->assertSame(5, (int) $repeat->fresh()->match_status);
        $this->assertFalse($repeat->fresh()->isWalkover());
        $this->assertSame(0, $repeat->fixtureResults()->count());
        $this->assertSame(1, FixtureResult::whereIn('fixture_id', [$source->id, $repeat->id])->count());
        $matches = collect([$repeat->fresh()]);
        app(ScoringMatchPresentation::class)->prepare($matches);
        $this->assertTrue($matches[0]->scoring_resolved);
        $this->assertTrue($matches[0]->scoring_no_match_required);
        $this->assertStringContainsString('Previous', ucfirst($matches[0]->scoring_outcome_label));
        $revision = $record->fresh()->revision;
        $service->reconcileWithdrawals($draw->fresh(), $revision);
        $this->assertSame($revision, $record->fresh()->revision);
        try {
            $service->score($draw->fresh(), $repeat->id, [[6, 2]], $revision, false);
            $this->fail('A carried result must not accept a replay score.');
        } catch (\Symfony\Component\HttpKernel\Exception\HttpException $exception) {
            $this->assertSame(422, $exception->getStatusCode());
            $this->assertStringContainsString('previous result stands', $exception->getMessage());
        }
        $this->assertSame(0, $repeat->fixtureResults()->count());
        $service->score($draw->fresh(), $source->id, [[2, 6]], $revision, false);
        $corrected = ((array) $service->state($draw->fresh())['matches'])['repeat'];
        $this->assertSame($b, $corrected['winner']);
        $this->assertSame([[2, 6]], $corrected['sets']);
        $this->assertSame(0, $repeat->fixtureResults()->count());
        $service->score($draw->fresh(), $source->id, null, $record->fresh()->revision, false);
        $this->assertFalse(((array) $service->state($draw->fresh())['matches'])['repeat']['resolved']);
        $this->assertSame(0, (int) $repeat->fresh()->match_status);
        $this->assertSame(0, $repeat->fixtureResults()->count());

        // Absence closes the scoring queue as well as the bracket routes.
        foreach ([[$a], [$a, $b]] as $absent) {
            $record->refresh();
            $graph = $record->graph;
            $graph['withdrawn'] = $absent;
            $record->update(['graph' => $graph]);
            $service->reconcileWithdrawals($draw->fresh(), $record->revision);
            $closed = collect([$source->fresh(), $repeat->fresh()]);
            app(ScoringMatchPresentation::class)->prepare($closed);
            foreach ($closed as $fixture) {
                $this->assertTrue($fixture->scoring_resolved);
                if (count($absent) === 1 && $fixture->id === $source->id) {
                    $this->assertFalse($fixture->scoring_no_match_required);
                    $this->assertTrue($fixture->scoring_automatic_walkover);
                    $this->assertSame([$a, $b], $fixture->scoring_assigned_pair);
                    $this->assertSame($b, (int) $fixture->winner_registration);
                } else {
                    $this->assertTrue($fixture->scoring_no_match_required);
                    $this->assertNull($fixture->scoring_automatic_walkover);
                }
                $this->assertFalse($fixture->scoring_blocked);
                $this->assertSame(0, $fixture->fixtureResults()->count());
            }
            if (count($absent) === 2) {
                $this->assertNull($repeat->fresh()->winner_registration);
            }
        }
    }
}
