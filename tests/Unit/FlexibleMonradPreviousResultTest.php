<?php

namespace Tests\Unit;

use App\Services\Draw\FlexibleMonradProgression;
use PHPUnit\Framework\TestCase;

class FlexibleMonradPreviousResultTest extends TestCase
{
    private function scenario(): array
    {
        $graph = ['carry_previous_results' => true, 'players' => [1, 2], 'nodes' => [
            'opening' => ['sources' => [['type' => 'player', 'id' => 1], ['type' => 'player', 'id' => 2]]],
            'repeat' => ['sources' => [['type' => 'loser', 'match' => 'opening'], ['type' => 'winner', 'match' => 'opening']]],
        ], 'positions' => [1 => ['type' => 'winner', 'match' => 'repeat'], 2 => ['type' => 'loser', 'match' => 'repeat']]];
        $fixtures = ['opening' => ['players' => [1, 2], 'winner' => 1, 'played' => true,
            'sets' => [[6, 3], [7, 5]], 'number' => 1, 'id' => 101],
            'repeat' => ['players' => [null, null], 'winner' => null, 'played' => false]];
        return [$graph, $fixtures];
    }

    public function test_feed_in_repeat_carries_original_outcome_and_aligns_scores_in_reversed_slots(): void
    {
        [$graph, $fixtures] = $this->scenario();
        ksort($graph['nodes']);
        $before = $fixtures;
        $state = (new FlexibleMonradProgression)->resolve($graph, $fixtures, []);
        $repeat = $state['matches']['repeat'];
        $this->assertSame('previous_result', $repeat['automatic']);
        $this->assertTrue($repeat['resolved']);
        $this->assertSame([2, 1], $repeat['players']);
        $this->assertSame(1, $repeat['winner']);
        $this->assertSame([[3, 6], [5, 7]], $repeat['sets']);
        $this->assertSame(101, $repeat['previous_result']['id']);
        $this->assertSame([1, 2], array_column($state['positions'], 'player'));
        $this->assertSame($before, $fixtures);
        $this->assertSame($state, (new FlexibleMonradProgression)->resolve($graph, $fixtures, []));
    }

    public function test_walkovers_retirements_and_fresh_matches_do_not_carry(): void
    {
        foreach (['walkover', 'retired'] as $type) {
            [$graph, $fixtures] = $this->scenario();
            $fixtures['opening'][$type] = true;
            $state = (new FlexibleMonradProgression)->resolve($graph, $fixtures, []);
            $this->assertFalse($state['matches']['repeat']['resolved']);
            $this->assertArrayNotHasKey('previous_result', $state['matches']['repeat']);
        }
        [$graph, $fixtures] = $this->scenario();
        unset($graph['carry_previous_results']);
        $this->assertFalse((new FlexibleMonradProgression)->resolve($graph, $fixtures, [])['matches']['repeat']['resolved']);
    }

    public function test_position_challenge_uses_earlier_winner_for_higher_position(): void
    {
        [$graph, $fixtures] = $this->scenario();
        unset($graph['nodes']['repeat'], $fixtures['repeat']);
        $graph['positions'] = [2 => ['type' => 'player', 'id' => 2], 3 => ['type' => 'player', 'id' => 1]];
        $graph['nodes']['challenge_2'] = ['sources' => array_values($graph['positions']), 'challenge_positions' => [2, 3], 'prerequisites' => ['opening']];
        $fixtures['challenge_2'] = ['players' => [null, null], 'winner' => null, 'played' => false];
        $state = (new FlexibleMonradProgression)->resolve($graph, $fixtures, []);
        $this->assertSame(1, $state['matches']['challenge_2']['winner']);
        $this->assertSame([[3, 6], [5, 7]], $state['matches']['challenge_2']['sets']);
        $this->assertSame([1, 2], array_column($state['positions'], 'player'));
        $this->assertTrue($state['positions_complete']);
    }
}
