<?php

namespace Tests\Feature\Draw;

use App\Models\{CategoryEvent, Draw, Event, EventConvenor, Fixture, FixtureResult, FlexibleMonradDraw, OrderOfPlay, Player, Registration, User, Venue};
use App\Services\Scoring\VenueQueueState;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class FlexibleMonradReadyParticipantTest extends TestCase
{
    use RefreshDatabase;

    public function test_ready_challenges_show_names_and_can_be_called_without_changing_any_schedule_across_all_six_categories(): void
    {
        foreach (['U11 boys', 'U11 girls', 'U12 boys', 'U12 girls', 'U13 boys', 'U13 girls'] as $name) {
            [$event, $draw, $target, $sources, $venue] = $this->context($name);
            $before = $this->snapshot();
            $page = $this->get($this->workspace($event, $draw))->assertOk();
            $match = $page->viewData('matches')->firstWhere('id', $target->id);
            $expected = [$sources[0]->registration1_id, $sources[1]->registration1_id];
            $this->assertSame($expected, $match->scoring_assigned_pair);
            $this->assertSame([$name.' Alpha Player', $name.' Gamma Player'], $match->scoring_participant_labels);
            $this->assertFalse($match->scoring_blocked);
            $this->assertFalse($match->scoring_resolved);
            $this->assertTrue(app(VenueQueueState::class)->waiting($match));
            $this->assertSame(1, $page->viewData('ready'));
            $this->assertTrue($page->viewData('nextMatches')->contains('id', $target->id));
            $this->assertSame($before, $this->snapshot(), 'Reading ready names must not synchronize or schedule anything.');
            $xpath = $this->xpath($page->getContent());
            $card = $xpath->query('//article[@data-score-fixture="'.$target->id.'"]')->item(0);
            $this->assertNotNull($card);
            $this->assertStringContainsString($name.' Alpha Player', $card->textContent);
            $this->assertStringContainsString($name.' Gamma Player', $card->textContent);
            $button = $xpath->query('.//button[contains(@class,"js-toggle-match")]', $card)->item(0);
            $this->assertNotNull($button);
            $token = $button->getAttribute('data-participant-revision');
            $this->assertMatchesRegularExpression('/^[a-f0-9]{64}$/', $token);
            $this->assertSame($match->scoring_participant_revision, $token);
            $url = route('frontend.scoring.fixtures.playing', [$event, $target]);
            $this->postJson($url, ['playing' => true, 'participant_revision' => $token])->assertOk()->assertJsonPath('status', 'playing');
            $this->assertSame($expected, [(int) $target->fresh()->registration1_id, (int) $target->fresh()->registration2_id]);
            $this->assertSame(2, (int) $target->fresh()->match_status);
            $this->assertSame($before['order_of_plays'], $this->snapshot()['order_of_plays']);
            $this->assertSame($before['published_schedule_assignments'], $this->snapshot()['published_schedule_assignments']);
            $this->assertSame($before['fixture_results'], $this->snapshot()['fixture_results']);
            $this->assertSame($before['flexible_monrad_draws'], $this->snapshot()['flexible_monrad_draws']);
            $this->assertSame(0, $target->fixtureResults()->count());
            $this->postJson($url, ['playing' => true, 'participant_revision' => $token])->assertOk();
            $this->assertSame(1, DB::table('draw_audit_logs')->where('fixture_id', $target->id)->where('action', 'match_started')->count());
            $this->postJson($url, ['playing' => false, 'participant_revision' => $token])->assertOk()->assertJsonPath('status', 'outstanding');
            $this->assertSame($before['order_of_plays'], $this->snapshot()['order_of_plays']);
        }
    }

    public function test_unknown_partial_invalid_and_previous_result_matches_cannot_be_called(): void
    {
        foreach (['unknown', 'partial', 'conflict', 'carry', 'automatic'] as $case) {
            [$event, $draw, $target, $sources] = $this->context($case);
            if ($case === 'unknown') {
                $sources[0]->fixtureResults()->delete();
                $sources[0]->update(['winner_registration' => null, 'match_status' => 0]);
            } elseif ($case === 'partial') {
                $sources[0]->update(['match_status' => 2]);
            } elseif ($case === 'conflict') {
                $target->update(['registration1_id' => $sources[0]->registration2_id]);
            } elseif ($case === 'carry') {
                $record = $draw->flexibleMonrad;
                $graph = $record->graph;
                $graph['nodes']['challenge_2']['sources'] = [['type' => 'loser', 'match' => 'a', 'base_position' => 2], ['type' => 'winner', 'match' => 'a', 'base_position' => 1]];
                $record->update(['graph' => $graph]);
            } else {
                $record = $draw->flexibleMonrad;
                $graph = $record->graph;
                $graph['withdrawn'] = [$sources[0]->registration1_id];
                $record->update(['graph' => $graph]);
            }
            $before = $this->snapshot();
            $page = $this->get($this->workspace($event, $draw))->assertOk();
            $match = $page->viewData('matches')->firstWhere('id', $target->id);
            $this->assertFalse(app(VenueQueueState::class)->waiting($match));
            $xpath = $this->xpath($page->getContent());
            $this->assertSame(0, $xpath->query('//article[@data-score-fixture="'.$target->id.'"]//button[contains(@class,"js-toggle-match")]')->length);
            $this->postJson(route('frontend.scoring.fixtures.playing', [$event, $target]), ['playing' => true])->assertStatus($case === 'carry' ? 422 : 409);
            $this->assertSame($before, $this->snapshot());
        }
    }

    public function test_stale_missing_forged_or_other_fixture_tokens_reject_without_domain_writes(): void
    {
        foreach (['missing', 'forged', 'source', 'venue', 'other_fixture'] as $case) {
            [$event, $draw, $target, $sources, $venue] = $this->context($case);
            $page = $this->get($this->workspace($event, $draw))->assertOk();
            $token = $page->viewData('matches')->firstWhere('id', $target->id)->scoring_participant_revision;
            if ($case === 'missing') $token = null;
            if ($case === 'forged') $token = str_repeat('a', 64);
            if ($case === 'source') {
                $sources[0]->fixtureResults()->delete();
                $sources[0]->update(['winner_registration' => null, 'match_status' => 0]);
            }
            if ($case === 'venue') $target->orderOfPlay()->update(['court' => '2']);
            if ($case === 'other_fixture') {
                $other = Fixture::factory()->create(['draw_id' => $draw->id, 'stage' => 'FM', 'match_nr' => 101]);
                $record = $draw->flexibleMonrad;
                $graph = $record->graph;
                $graph['nodes']['challenge_4'] = $graph['nodes']['challenge_2'];
                $graph['nodes']['challenge_4']['challenge_positions'] = [4, 5];
                $map = $record->fixture_map; $map['challenge_4'] = $other->id;
                $record->update(['graph' => $graph, 'fixture_map' => $map]);
                OrderOfPlay::create(['fixture_id' => $other->id, 'draw_id' => $draw->id, 'venue_id' => $venue->id, 'time' => '2026-12-06 11:30:00', 'court' => '2']);
                $target = $other;
            }
            $before = $this->snapshot();
            $this->postJson(route('frontend.scoring.fixtures.playing', [$event, $target]), ['playing' => true, 'participant_revision' => $token])->assertConflict();
            $this->assertSame($before, $this->snapshot());
        }
    }

    public function test_event_and_assigned_venue_authorization_are_rechecked_before_calling(): void
    {
        [$event, $draw, $target, , $venue] = $this->context('Scoped girls');
        $token = $this->get($this->workspace($event, $draw))->assertOk()->viewData('matches')->firstWhere('id', $target->id)->scoring_participant_revision;
        $otherVenue = Venue::forceCreate(['name' => 'Other venue']);
        $otherUser = User::factory()->create()->assignRole('score-keeper');
        EventConvenor::create(['event_id' => $event->id, 'user_id' => $otherUser->id, 'role' => 'score-keeper', 'venue_id' => $otherVenue->id]);
        $before = $this->snapshot();
        $this->actingAs($otherUser)->postJson(route('frontend.scoring.fixtures.playing', [$event, $target]), ['playing' => true, 'participant_revision' => $token])->assertForbidden();
        $otherEvent = Event::factory()->create();
        EventConvenor::create(['event_id' => $otherEvent->id, 'user_id' => $otherUser->id, 'role' => 'score-keeper']);
        $this->postJson(route('frontend.scoring.fixtures.playing', [$otherEvent, $target]), ['playing' => true, 'participant_revision' => $token])->assertNotFound();
        $this->assertSame($before, $this->snapshot());
    }

    public function test_assigned_automatic_walkover_is_completed_and_cannot_be_called(): void
    {
        [$event, $draw, $target, $sources] = $this->context('Automatic girls');
        $pair = [$sources[0]->registration1_id, $sources[1]->registration1_id];
        $record = $draw->flexibleMonrad;
        $graph = $record->graph;
        unset($graph['nodes']['challenge_2']['challenge_positions']);
        $graph['nodes']['challenge_2']['section'] = 'Positions 1–2';
        $graph['challenge_playoffs'] = false;
        $graph['withdrawn'] = [$pair[0]];
        $graph['automatic']['challenge_2'] = 'walkover';
        $graph['notification_pairs']['challenge_2'] = ['players' => $pair, 'winner' => $pair[1], 'unavailable' => $pair[0]];
        $record->update(['graph' => $graph]);
        $target->update(['match_status' => 3, 'winner_registration' => $pair[1]]);
        $before = $this->snapshot();
        $page = $this->get($this->workspace($event, $draw))->assertOk();
        $match = $page->viewData('matches')->firstWhere('id', $target->id);
        $this->assertTrue($match->scoring_automatic_walkover);
        $this->assertTrue($match->scoring_resolved);
        $this->assertFalse($match->scoring_no_match_required);
        $this->assertSame($pair, $match->scoring_assigned_pair);
        $this->assertFalse(app(VenueQueueState::class)->waiting($match));
        $this->postJson(route('frontend.scoring.fixtures.playing', [$event, $target]), ['playing' => true])->assertUnprocessable();
        $this->assertSame($before, $this->snapshot());
    }

    public function test_legitimate_repeat_call_can_assign_only_compatible_missing_slots_without_moving_bookings(): void
    {
        [$event, $draw, $target, $sources] = $this->context('Compatible boys');
        $target->update(['match_status' => 2, 'registration1_id' => $sources[0]->registration1_id]);
        $before = $this->snapshot();
        $match = $this->get($this->workspace($event, $draw))->assertOk()->viewData('matches')->firstWhere('id', $target->id);
        $this->assertNotNull($match->scoring_participant_revision);
        $this->postJson(route('frontend.scoring.fixtures.playing', [$event, $target]), ['playing' => true, 'participant_revision' => $match->scoring_participant_revision])->assertOk();
        $this->assertSame($sources[0]->registration1_id, (int) $target->fresh()->registration1_id);
        $this->assertSame($sources[1]->registration1_id, (int) $target->fresh()->registration2_id);
        $this->assertSame($before['order_of_plays'], $this->snapshot()['order_of_plays']);
        $this->assertSame($before['published_schedule_assignments'], $this->snapshot()['published_schedule_assignments']);
        $this->assertSame($before['fixture_results'], $this->snapshot()['fixture_results']);
        $this->assertSame($before['flexible_monrad_draws'], $this->snapshot()['flexible_monrad_draws']);
    }

    private function workspace(Event $event, Draw $draw): string
    {
        return route('frontend.scoring.workspace', ['event' => $event, 'draw' => $draw->id, 'queue' => 'uncompleted', 'schedule_source' => 'working', 'all_venues' => 1]);
    }

    private function context(string $name): array
    {
        $event = Event::factory()->create(['start_date' => '2026-12-05', 'end_date' => '2026-12-06']);
        $category = CategoryEvent::factory()->create(['event_id' => $event->id]);
        $draw = Draw::factory()->create(['event_id' => $event->id, 'category_event_id' => $category->id, 'drawName' => $name, 'published' => true, 'locked' => false]);
        $draw->settings()->create(['workflow' => 'feed_in_monrad', 'num_sets' => 1]);
        $venue = Venue::forceCreate(['name' => $name.' venue']);
        $event->venues()->attach($venue->id, ['num_courts' => 6]);
        $user = User::factory()->create()->assignRole('score-keeper');
        EventConvenor::create(['event_id' => $event->id, 'user_id' => $user->id, 'role' => 'score-keeper', 'venue_id' => $venue->id]);
        $this->actingAs($user);
        $registrations = Registration::factory()->count(4)->create();
        foreach ($registrations as $index => $registration) {
            $registration->players()->attach(Player::factory()->create(['name' => $name.' '.['Alpha', 'Beta', 'Gamma', 'Delta'][$index], 'surname' => 'Player'])->id);
            $registration->categoryEvents()->attach($category->id, ['status' => 'registered', 'payment_status_id' => 1]);
        }
        $nodes = []; $map = []; $positions = []; $sources = [];
        foreach (['a', 'b'] as $index => $key) {
            $pair = $registrations->slice($index * 2, 2)->pluck('id')->values()->all();
            $source = Fixture::factory()->create(['draw_id' => $draw->id, 'stage' => 'FM', 'match_nr' => $index + 1,
                'registration1_id' => $pair[0], 'registration2_id' => $pair[1], 'winner_registration' => $pair[0], 'match_status' => 1]);
            FixtureResult::factory()->create(['fixture_id' => $source->id, 'registration1_score' => 6, 'registration2_score' => 2, 'winner_registration' => $pair[0], 'loser_registration' => $pair[1]]);
            $nodes[$key] = ['sources' => array_map(fn ($id) => ['type' => 'player', 'id' => $id], $pair), 'section' => 'Main draw', 'round' => 1, 'label' => 'Base match', 'path' => null];
            $map[$key] = $source->id; $sources[] = $source;
            $positions[$index * 2 + 1] = ['type' => 'winner', 'match' => $key];
            $positions[$index * 2 + 2] = ['type' => 'loser', 'match' => $key];
            OrderOfPlay::create(['fixture_id' => $source->id, 'draw_id' => $draw->id, 'venue_id' => $venue->id, 'time' => '2026-12-05 08:00:00', 'court' => (string) ($index + 1)]);
        }
        $target = Fixture::factory()->create(['draw_id' => $draw->id, 'stage' => 'FM', 'match_nr' => 100]);
        $nodes['challenge_2'] = ['sources' => [['type' => 'winner', 'match' => 'a', 'base_position' => 1], ['type' => 'winner', 'match' => 'b', 'base_position' => 3]],
            'prerequisites' => ['a', 'b'], 'challenge_positions' => [2, 3], 'section' => 'Challenge play-offs', 'round' => 1, 'label' => 'Challenge', 'path' => null];
        $map['challenge_2'] = $target->id;
        FlexibleMonradDraw::create(['draw_id' => $draw->id, 'revision' => 1, 'draft' => ['mode' => 'feed_in_monrad', 'size' => 4, 'slots' => []],
            'graph' => ['players' => $registrations->pluck('id')->all(), 'positions' => $positions, 'base_positions' => $positions, 'nodes' => $nodes, 'challenge_playoffs' => true, 'challenge_pairs' => [2]], 'fixture_map' => $map]);
        OrderOfPlay::create(['fixture_id' => $target->id, 'draw_id' => $draw->id, 'venue_id' => $venue->id, 'time' => '2026-12-06 10:30:00', 'court' => '1']);
        DB::table('published_schedule_assignments')->insert(['event_id' => $event->id, 'draw_id' => $draw->id, 'fixture_kind' => 'individual', 'fixture_id' => $target->id,
            'scheduled_at' => '2026-12-06 11:30:00', 'venue_id' => $venue->id, 'court' => '2', 'duration' => 60, 'published_at' => now()]);
        return [$event, $draw->fresh(), $target, $sources, $venue];
    }

    private function xpath(string $html): \DOMXPath
    {
        $document = new \DOMDocument();
        @$document->loadHTML($html);
        return new \DOMXPath($document);
    }

    private function snapshot(): array
    {
        return collect(['fixtures', 'fixture_results', 'order_of_plays', 'flexible_monrad_draws', 'published_schedule_assignments', 'draw_audit_logs'])
            ->mapWithKeys(fn ($table) => [$table => DB::table($table)->orderBy('id')->get()->toJson()])->all();
    }
}
