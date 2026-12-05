<?php

namespace Tests\Feature\Draw;

use App\Models\{CategoryEvent, Draw, Event, EventConvenor, Fixture, FixtureResult, FlexibleMonradDraw, OrderOfPlay, Player, Registration, User, Venue};
use App\Services\Scoring\{FixtureParticipantLabels, ScoringMatchPresentation, VenueQueueState};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class FlexibleMonradCarriedParticipantLabelsTest extends TestCase
{
    use RefreshDatabase;

    public function test_completed_cards_use_canonical_names_in_destination_order_for_all_age_groups(): void
    {
        $event = Event::factory()->create();
        $user = User::factory()->create()->assignRole('score-keeper');
        EventConvenor::create(['event_id' => $event->id, 'user_id' => $user->id, 'role' => 'score-keeper']);
        $this->actingAs($user);

        foreach (['U11 boys', 'U11 girls', 'U12 boys', 'U12 girls', 'U13 boys', 'U13 girls'] as $categoryName) {
            [$draw, $repeat, $a, $b] = $this->carriedFixture($event, $categoryName);
            $before = $this->snapshot();
            $response = $this->get(route('frontend.scoring.workspace', ['event' => $event,
                'draw' => $draw->id, 'queue' => 'completed', 'schedule_source' => 'working', 'all_venues' => 1]))->assertOk();
            $match = $response->viewData('matches')->firstWhere('id', $repeat->id);
            $this->assertSame([$b, $a], $match->scoring_assigned_pair);
            $this->assertSame([$categoryName.' Beta Player', $categoryName.' Alpha Player'], $match->scoring_participant_labels);
            $this->assertTrue($match->scoring_resolved);
            $this->assertTrue($match->scoring_no_match_required);
            $this->assertFalse($match->scoring_blocked);
            $this->assertFalse(app(VenueQueueState::class)->waiting($match));
            $this->assertStringContainsString('3–6', $match->scoring_outcome_label);
            $document = new \DOMDocument();
            @$document->loadHTML($response->getContent());
            $xpath = new \DOMXPath($document);
            $card = $xpath->query('//article[@data-score-fixture="'.$repeat->id.'"]')->item(0);
            $this->assertNotNull($card);
            $this->assertSame('completed', $card->getAttribute('data-score-state'));
            $this->assertStringContainsString($categoryName.' Beta Player', $card->textContent);
            $this->assertStringContainsString($categoryName.' Alpha Player', $card->textContent);
            $this->assertSame(0, $xpath->query('.//button', $card)->length);
            $this->assertSame($before, $this->snapshot(), 'Reading a completed carry must not persist participants or release its booking.');
            $this->assertNull($repeat->fresh()->registration1_id);
            $this->assertSame(0, (int) $repeat->fresh()->match_status);
            $this->assertSame(0, $repeat->fixtureResults()->count());
        }
    }

    public function test_unknown_or_changed_previous_result_keeps_source_labels_without_assigning_names(): void
    {
        [$draw, $repeat] = $this->carriedFixture(Event::factory()->create(), 'Unresolved girls');
        $source = $draw->drawFixtures()->where('match_nr', 1)->first();
        $source->fixtureResults()->delete();
        $source->update(['winner_registration' => null, 'match_status' => 0]);
        $matches = collect([$repeat->fresh()]);
        app(FixtureParticipantLabels::class)->prepare($matches);
        $labels = $matches[0]->scoring_participant_labels;
        app(ScoringMatchPresentation::class)->prepare($matches);
        $this->assertSame($labels, $matches[0]->scoring_participant_labels);
        $this->assertNull($matches[0]->scoring_assigned_pair);
        $this->assertFalse($matches[0]->scoring_no_match_required);
        $this->assertFalse($matches[0]->scoring_resolved);

        // A stale persisted carry whose original result disappeared must require review.
        $record = $draw->flexibleMonrad;
        $graph = $record->graph;
        $graph['automatic']['repeat'] = 'previous_result';
        $record->update(['graph' => $graph]);
        $repeat->update(['match_status' => 5]);
        $matches = collect([$repeat->fresh()]);
        app(FixtureParticipantLabels::class)->prepare($matches);
        app(ScoringMatchPresentation::class)->prepare($matches);
        $this->assertSame($labels, $matches[0]->scoring_participant_labels);
        $this->assertNull($matches[0]->scoring_assigned_pair);
        $this->assertTrue($matches[0]->scoring_blocked);
        $this->assertFalse($matches[0]->scoring_resolved);
    }

    public function test_foreign_draw_record_cannot_supply_participant_names(): void
    {
        [$draw, $repeat] = $this->carriedFixture(Event::factory()->create(), 'Local girls');
        [$foreignDraw] = $this->carriedFixture(Event::factory()->create(), 'Foreign girls');
        $record = $foreignDraw->flexibleMonrad;
        $record->fixture_map = ['opening' => $draw->drawFixtures()->where('match_nr', 1)->value('id'), 'repeat' => $repeat->id];
        $draw->setRelation('flexibleMonrad', $record);
        $repeat->setRelation('draw', $draw);
        $repeat->setAttribute('scoring_participant_labels', ['Base position 14', 'Base position 15']);
        app(ScoringMatchPresentation::class)->prepare(collect([$repeat]));
        $this->assertSame(['Base position 14', 'Base position 15'], $repeat->scoring_participant_labels);
        $this->assertNull($repeat->scoring_assigned_pair);
        $this->assertFalse($repeat->scoring_no_match_required);
        $this->assertFalse($repeat->scoring_resolved);
    }

    private function snapshot(): array
    {
        return collect(['fixtures', 'fixture_results', 'order_of_plays', 'flexible_monrad_draws', 'published_schedule_assignments'])
            ->mapWithKeys(fn ($table) => [$table => DB::table($table)->orderBy('id')->get()->toJson()])->all();
    }

    private function carriedFixture(Event $event, string $name): array
    {
        $category = CategoryEvent::factory()->create(['event_id' => $event->id]);
        $draw = Draw::factory()->create(['event_id' => $event->id, 'category_event_id' => $category->id,
            'drawName' => $name, 'published' => true, 'locked' => false]);
        $draw->settings()->create(['workflow' => 'feed_in_monrad', 'num_sets' => 1]);
        $registrations = Registration::factory()->count(2)->create();
        foreach ($registrations as $index => $registration) {
            $registration->players()->attach(Player::factory()->create(['name' => $name.($index === 0 ? ' Alpha' : ' Beta'), 'surname' => 'Player'])->id);
            $registration->categoryEvents()->attach($category->id, ['status' => 'registered', 'payment_status_id' => 1]);
        }
        [$a, $b] = $registrations->pluck('id')->all();
        $source = Fixture::factory()->create(['draw_id' => $draw->id, 'stage' => 'FM', 'match_nr' => 1,
            'registration1_id' => $a, 'registration2_id' => $b, 'winner_registration' => $a, 'match_status' => 1]);
        FixtureResult::factory()->create(['fixture_id' => $source->id, 'registration1_score' => 6,
            'registration2_score' => 3, 'winner_registration' => $a, 'loser_registration' => $b]);
        $repeat = Fixture::factory()->create(['draw_id' => $draw->id, 'stage' => 'FM', 'match_nr' => 2]);
        $graph = ['nodes' => [
            'opening' => ['sources' => [['type' => 'player', 'id' => $a], ['type' => 'player', 'id' => $b]], 'section' => 'Main draw', 'round' => 1],
            'repeat' => ['sources' => [['type' => 'loser', 'match' => 'opening'], ['type' => 'winner', 'match' => 'opening']], 'section' => 'Positions 1–2', 'round' => 1],
        ], 'positions' => [1 => ['type' => 'winner', 'match' => 'repeat'], 2 => ['type' => 'loser', 'match' => 'repeat']], 'players' => [$a, $b]];
        FlexibleMonradDraw::create(['draw_id' => $draw->id, 'revision' => 1,
            'draft' => ['mode' => 'feed_in_monrad', 'size' => 2, 'slots' => []], 'graph' => $graph,
            'fixture_map' => ['opening' => $source->id, 'repeat' => $repeat->id]]);
        $venue = new Venue();
        $venue->forceFill(['name' => $name.' venue'])->save();
        $event->venues()->attach($venue->id, ['num_courts' => 6]);
        OrderOfPlay::create(['fixture_id' => $repeat->id, 'draw_id' => $draw->id,
            'venue_id' => $venue->id, 'court' => '1', 'time' => '2026-12-06 10:30:00']);
        return [$draw->fresh(), $repeat, $a, $b];
    }
}
