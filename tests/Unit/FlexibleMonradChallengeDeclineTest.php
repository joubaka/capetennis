<?php

namespace Tests\Unit;

use App\Services\Draw\FlexibleMonradProgression;
use PHPUnit\Framework\TestCase;

class FlexibleMonradChallengeDeclineTest extends TestCase
{
    private function context(bool $ready = true): array
    {
        $source = fn ($key) => ['type' => 'winner', 'match' => $key];
        $pair = fn ($a, $b) => [['type' => 'player', 'id' => $a], ['type' => 'player', 'id' => $b]];
        $graph = ['players' => [1, 2, 3, 4], 'live_challenge_slots' => true, 'carry_previous_results' => true,
            'challenge_decline_context' => ['event_id' => 100, 'draw_id' => 200],
            'nodes' => ['a' => ['sources' => $pair(1, 2)], 'b' => ['sources' => $pair(3, 4)],
                'challenge' => ['sources' => [$source('a'), $source('b')], 'challenge_positions' => [2, 3], 'prerequisites' => ['a', 'b']]],
            'positions' => [2 => $source('a'), 3 => $source('b')]];
        $fixtures = ['a' => ['id' => 10, 'number' => 1, 'players' => [1, 2], 'winner' => 1, 'played' => true, 'canonical_settled' => true, 'sets' => [[6, 2]]],
            'b' => ['id' => 20, 'number' => 2, 'players' => [3, 4], 'winner' => $ready ? 3 : null, 'played' => $ready, 'canonical_settled' => $ready, 'sets' => $ready ? [[6, 2]] : []],
            'challenge' => ['id' => 30, 'number' => 3, 'players' => [null, null], 'winner' => null, 'played' => false, 'sets' => []]];
        $intent = ['event_id' => 100, 'draw_id' => 200, 'fixture_id' => 30, 'registration_id' => 1];
        $graph['challenge_declines']['challenge'][1] = $intent;
        return [$graph, $fixtures];
    }

    public function test_decline_waits_for_the_opponent_then_awards_normal_winner_and_loser_positions(): void
    {
        [$graph, $fixtures] = $this->context(false);
        $pending = (new FlexibleMonradProgression)->resolve($graph, $fixtures, [])['matches']['challenge'];
        $this->assertSame([1, null], $pending['players']);
        $this->assertNull($pending['winner']);
        $this->assertFalse($pending['resolved']);
        $this->assertNull($pending['automatic']);
        [$graph, $fixtures] = $this->context();
        $state = (new FlexibleMonradProgression)->resolve($graph, $fixtures, []);
        $match = $state['matches']['challenge'];
        $this->assertSame([1, 3], $match['players']);
        $this->assertSame(3, $match['winner']);
        $this->assertTrue($match['walkover']);
        $this->assertSame('challenge_declined', $match['automatic']);
        $this->assertSame([3, 1], array_column($state['positions'], 'player'));
    }

    public function test_foreign_context_stale_fixture_and_player_who_never_qualifies_cannot_apply(): void
    {
        foreach (['event_id', 'draw_id', 'fixture_id', 'registration_id'] as $field) {
            [$graph, $fixtures] = $this->context();
            $graph['challenge_declines']['challenge'][1][$field] = 999;
            $match = (new FlexibleMonradProgression)->resolve($graph, $fixtures, [])['matches']['challenge'];
            $this->assertNull($match['automatic'], $field);
            $this->assertNull($match['winner'], $field);
        }
        [$graph, $fixtures] = $this->context();
        $fixtures['a']['winner'] = 2;
        $fixtures['a']['sets'] = [[2, 6]];
        $match = (new FlexibleMonradProgression)->resolve($graph, $fixtures, [])['matches']['challenge'];
        $this->assertSame([2, 3], $match['players']);
        $this->assertNull($match['automatic']);
        $this->assertNull($match['winner']);
    }

    public function test_both_declines_require_review_and_an_existing_played_result_is_never_replaced(): void
    {
        [$graph, $fixtures] = $this->context();
        $graph['challenge_declines']['challenge'][3] = array_replace($graph['challenge_declines']['challenge'][1], ['registration_id' => 3]);
        $match = (new FlexibleMonradProgression)->resolve($graph, $fixtures, [])['matches']['challenge'];
        $this->assertSame('declined_review', $match['challenge_status']);
        $this->assertNull($match['winner']);
        $this->assertFalse($match['resolved']);
        $fixtures['challenge'] = ['id' => 30, 'number' => 3, 'players' => [1, 3], 'winner' => 1, 'played' => true, 'sets' => [[6, 3]]];
        $match = (new FlexibleMonradProgression)->resolve($graph, $fixtures, [])['matches']['challenge'];
        $this->assertSame(1, $match['winner']);
        $this->assertSame([[6, 3]], $match['sets']);
        $this->assertNull($match['automatic']);
    }

    public function test_previous_result_stands_before_a_pending_decline(): void
    {
        [$graph, $fixtures] = $this->context();
        $graph['nodes']['prior'] = ['sources' => [['type' => 'player', 'id' => 1], ['type' => 'player', 'id' => 3]]];
        $fixtures['prior'] = ['id' => 5, 'number' => 0, 'players' => [1, 3], 'winner' => 1, 'played' => true, 'sets' => [[6, 4]]];
        $match = (new FlexibleMonradProgression)->resolve($graph, $fixtures, [])['matches']['challenge'];
        $this->assertSame('previous_result', $match['automatic']);
        $this->assertSame(1, $match['winner']);
        $this->assertSame([[6, 4]], $match['sets']);
        $this->assertArrayNotHasKey('walkover', $match);
    }

    public function test_stored_decline_is_ignored_after_switching_to_rolling_or_legacy_mode(): void
    {
        foreach (['legacy', 'rolling'] as $mode) {
            [$graph, $fixtures] = $this->context();
            if ($mode === 'legacy') $graph['live_challenge_slots'] = false;
            else $graph['rolling_challenges'] = true;
            $state = (new FlexibleMonradProgression)->resolve($graph, $fixtures, []);
            $this->assertNull($state['matches']['challenge']['automatic'], $mode);
            $this->assertNull($state['matches']['challenge']['winner'], $mode);
            $this->assertSame([1, 3], array_column($state['positions'], 'player'), $mode);
        }
    }
}
