<?php

namespace Tests\Unit;

use App\Services\Draw\FlexibleMonradProgression;
use PHPUnit\Framework\TestCase;

class FlexibleMonradLiveChallengeSlotsTest extends TestCase
{
    private function state(bool $first, bool $second, bool $ancestor = true, bool $live = true, bool $rolling = false): array
    {
        $source = fn ($key) => ['type' => 'winner', 'match' => $key];
        $players = fn ($a, $b) => [['type' => 'player', 'id' => $a], ['type' => 'player', 'id' => $b]];
        $graph = ['live_challenge_slots' => $live, 'rolling_challenges' => $rolling, 'nodes' => [
            'ancestor' => ['sources' => $players(101, 102)],
            'first' => ['sources' => [$source('ancestor'), ['type' => 'player', 'id' => 103]]],
            'second' => ['sources' => $players(104, 105)],
            'unrelated' => ['sources' => $players(106, 107)],
            'challenge' => ['sources' => [$source('first'), $source('second')], 'challenge_positions' => [2, 3]],
        ], 'positions' => [2 => $source('first'), 3 => $source('second')]];
        $fixtures = [];
        foreach (['ancestor' => [[101, 102], $ancestor], 'first' => [[101, 103], $first], 'second' => [[104, 105], $second]] as $key => [$pair, $settled]) {
            $fixtures[$key] = ['players' => $pair, 'winner' => $pair[0], 'played' => true, 'canonical_settled' => $settled];
        }
        foreach (['unrelated', 'challenge'] as $key) $fixtures[$key] = ['players' => [null, null], 'winner' => null, 'played' => false];
        if ($rolling && ! $first) $fixtures['first']['played'] = false;
        return (new FlexibleMonradProgression)->resolve($graph, $fixtures, [])['matches']['challenge'];
    }

    public function test_known_slot_is_visible_before_its_opponent_is_settled(): void
    {
        $match = $this->state(true, false);
        $this->assertSame([101, null], $match['players']);
        $this->assertSame('pending', $match['challenge_status']);
    }

    public function test_both_slots_are_ready_despite_unrelated_unfinished_matches(): void
    {
        $match = $this->state(true, true);
        $this->assertSame([101, 104], $match['players']);
        $this->assertSame('ready', $match['challenge_status']);
    }

    public function test_partial_required_ancestry_does_not_supply_a_player(): void
    {
        $match = $this->state(true, true, false);
        $this->assertSame([null, 104], $match['players']);
        $this->assertSame('pending', $match['challenge_status']);
    }

    public function test_legacy_fixed_challenges_keep_the_global_gate(): void
    {
        $match = $this->state(true, true, true, false);
        $this->assertSame([null, null], $match['players']);
        $this->assertSame('pending', $match['challenge_status']);
    }

    public function test_runtime_flag_does_not_expose_speculative_rolling_follow_on_slots(): void
    {
        // A rolling graph uses its existing gate, rather than fixed-slot exposure.
        $match = $this->state(false, true, true, true, true);
        $this->assertSame([null, null], $match['players']);
        $this->assertSame('pending', $match['challenge_status']);
    }

    public function test_prior_meeting_carries_its_winner_and_reverses_scores_to_destination_slots(): void
    {
        $a = ['type' => 'player', 'id' => 201];
        $b = ['type' => 'player', 'id' => 202];
        $graph = ['live_challenge_slots' => true, 'nodes' => [
            'original' => ['sources' => [$b, $a]],
            'challenge' => ['sources' => [$a, $b], 'challenge_positions' => [2, 3]],
        ], 'positions' => [2 => $a, 3 => $b]];
        $fixtures = [
            'original' => ['players' => [202, 201], 'winner' => 201, 'played' => true,
                'number' => 1, 'sets' => [[7, 6], [5, 7], [2, 10]]],
            'challenge' => ['players' => [null, null], 'winner' => null, 'played' => false, 'number' => 2],
        ];
        $match = (new FlexibleMonradProgression)->resolve($graph, $fixtures, [])['matches']['challenge'];
        $this->assertSame([201, 202], $match['players']);
        $this->assertSame(201, $match['winner']);
        $this->assertSame([[6, 7], [7, 5], [10, 2]], $match['sets']);
        $this->assertSame('original', $match['previous_result']['key']);
        $this->assertSame('previous_result', $match['automatic']);
    }
}
