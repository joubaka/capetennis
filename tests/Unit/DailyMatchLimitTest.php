<?php

namespace Tests\Unit;

use App\Services\Draw\FlexibleMonradCompiler;
use App\Services\Scheduling\DailyMatchLimit;
use PHPUnit\Framework\TestCase;

class DailyMatchLimitTest extends TestCase
{
    private function graph(int $size, bool $challenge = false, bool $bye = false, bool $rolling = false): array
    {
        $slots = [];
        foreach (range(0, $size - 1) as $index) {
            $path = strtr(str_pad(decbin($index), (int) log($size, 2), '0', STR_PAD_LEFT), ['0' => 'a', '1' => 'b']);
            $slots[$path] = $bye && $index === $size - 1 ? ['type' => 'bye'] : ['type' => 'player', 'id' => $index + 1];
        }
        $graph = (new FlexibleMonradCompiler)->compile(['size' => $size, 'mode' => 'feed_in_monrad', 'slots' => $slots, 'challenge_playoffs' => $challenge, 'rolling_challenges' => $rolling]);
        $matches = []; $depths = [];
        foreach ($graph['nodes'] as $key => $node) {
            $dependencies = FlexibleMonradCompiler::dependencies($node);
            $depths[$key] = $dependencies ? max(array_map(fn ($parent) => $depths[$parent], $dependencies)) + 1 : 1;
            $matches[$key] = $node + ['id' => count($matches) + 1, 'players' => [null, null], 'winner' => null, 'automatic' => false];
        }
        return [$matches, $depths];
    }

    public function test_alternative_winner_and_loser_paths_are_not_added_together(): void
    {
        [$matches] = $this->graph(8);
        $bookings = array_fill_keys(array_map(fn ($match) => 'individual:'.$match['id'], $matches), '2026-10-30');
        $counts = DailyMatchLimit::pathCounts($matches, $bookings, '2026-10-30', []);
        $this->assertCount(8, $counts);
        $this->assertSame([3], array_values(array_unique($counts)));
    }

    public function test_challenges_count_one_appearance_and_not_all_base_prerequisites(): void
    {
        [$matches] = $this->graph(8, true);
        $bookings = array_fill_keys(array_map(fn ($match) => 'individual:'.$match['id'], $matches), '2026-10-30');
        $counts = DailyMatchLimit::pathCounts($matches, $bookings, '2026-10-30', []);
        $this->assertSame(4, max($counts));
        $this->assertLessThan(count($matches), max($counts));
    }

    public function test_eight_sixteen_and_thirty_two_player_splits_preserve_three_per_day_including_challenges(): void
    {
        foreach ([8, 16, 32] as $size) {
            [$matches, $depths] = $this->graph($size, true);
            $bookings = [];
            $dates = ['2026-10-30', '2026-10-31', '2026-11-01'];
            foreach ($matches as $key => $match) $bookings['individual:'.$match['id']] = $dates[intdiv($depths[$key] - 1, 3)];
            foreach ($dates as $date) {
                $counts = DailyMatchLimit::pathCounts($matches, $bookings, $date, []);
                $this->assertLessThanOrEqual(3, $counts ? max($counts) : 0, 'Size '.$size.' on '.$date);
            }
        }
    }

    public function test_byes_and_skipped_challenges_do_not_use_daily_allowance(): void
    {
        [$matches] = $this->graph(8, true, true);
        foreach ($matches as &$match) if (isset($match['challenge_positions'])) $match['automatic'] = 'challenge_skipped';
        unset($match);
        $bookings = array_fill_keys(array_map(fn ($match) => 'individual:'.$match['id'], $matches), '2026-10-30');
        $counts = DailyMatchLimit::pathCounts($matches, $bookings, '2026-10-30', []);
        $this->assertArrayNotHasKey('registration:8', $counts);
        $this->assertLessThanOrEqual(3, max($counts));
    }

    public function test_resolved_winner_cannot_also_take_loser_branch(): void
    {
        [$matches] = $this->graph(8);
        $first = array_key_first($matches);
        $matches[$first]['players'] = [1, 2]; $matches[$first]['winner'] = 1;
        $bookings = [];
        foreach ($matches as $match) foreach ($match['sources'] as $source) {
            if (($source['match'] ?? null) === $first && $source['type'] === 'loser') $bookings['individual:'.$match['id']] = '2026-10-30';
        }
        $counts = DailyMatchLimit::pathCounts($matches, $bookings, '2026-10-30', [1 => ['profile:10'], 2 => ['profile:20']]);
        $this->assertArrayNotHasKey('profile:10', $counts);
        $this->assertSame(1, $counts['profile:20']);
    }

    public function test_rolling_challenges_include_preceding_appearances_and_disabled_stages_do_not_count(): void
    {
        foreach ([true, false] as $includeFourFive) {
            $graph = ['nodes' => ['base_five' => ['sources' => [['type' => 'player', 'id' => 5], ['type' => 'player', 'id' => 6]]]],
                'positions' => [], 'players' => range(1, 6)];
            foreach (range(1, 6) as $rank) $graph['positions'][$rank] = ['type' => 'player', 'id' => $rank];
            $graph['positions'][5] = ['type' => 'winner', 'match' => 'base_five'];
            $stages = $includeFourFive ? FlexibleMonradCompiler::ROLLING_STAGES : ['challenge_2', 'challenge_3', 'challenge_2_repeat'];
            $graph = FlexibleMonradCompiler::withRollingChallenges($graph, $stages);
            $input = array_map(fn ($node) => ['players' => [null, null], 'winner' => null, 'played' => false], $graph['nodes']);
            $projection = (new \App\Services\Draw\FlexibleMonradProgression)->resolve($graph, $input, []);
            $matches = []; $bookings = [];
            foreach ($graph['nodes'] as $key => $node) {
                $id = count($matches) + 1;
                $matches[$key] = $node + $projection['matches'][$key] + ['id' => $id];
                $bookings['individual:'.$id] = '2026-11-01';
            }
            $counts = DailyMatchLimit::pathCounts($matches, $bookings, '2026-11-01', []);
            $this->assertSame($includeFourFive ? 4 : 1, $counts['registration:5']);
            $limit = new DailyMatchLimit;
            (new \ReflectionProperty($limit, 'graphs'))->setValue($limit, [$matches]);
            foreach ($bookings as $key => $date) $limit->reserve($key, $date);
            $error = $limit->error('individual:'.$matches['challenge_2_repeat']['id'], '2026-11-01', 3);
            if ($includeFourFive) $this->assertStringContainsString('Maximum 3 matches', $error);
            else $this->assertNull($error);
        }
    }

    public function test_two_three_current_three_four_and_repeat_are_alternative_routes_not_three_appearances_for_one_player(): void
    {
        $graph = ['nodes' => [], 'positions' => [], 'players' => range(1, 6)];
        foreach ([1, 3, 5] as $rank) {
            $key = 'base_'.$rank;
            $graph['nodes'][$key] = ['sources' => [['type' => 'player', 'id' => $rank], ['type' => 'player', 'id' => $rank + 1]]];
            $graph['positions'][$rank] = ['type' => 'winner', 'match' => $key];
            $graph['positions'][$rank + 1] = ['type' => 'loser', 'match' => $key];
        }
        $graph = FlexibleMonradCompiler::withRollingChallenges($graph, ['challenge_2', 'challenge_3', 'challenge_2_repeat']);
        $input = array_map(fn ($node) => ['players' => [null, null], 'winner' => null, 'played' => false], $graph['nodes']);
        $projection = (new \App\Services\Draw\FlexibleMonradProgression)->resolve($graph, $input, []);
        $matches = []; $bookings = [];
        foreach ($graph['nodes'] as $key => $node) {
            $id = count($matches) + 1;
            $matches[$key] = $node + $projection['matches'][$key] + ['id' => $id];
            $bookings['individual:'.$id] = '2026-11-01';
        }
        $counts = DailyMatchLimit::pathCounts($matches, $bookings, '2026-11-01', []);
        foreach ([1, 2, 3, 4] as $player) $this->assertSame(3, $counts['registration:'.$player]);
        foreach ([5, 6] as $player) $this->assertSame(1, $counts['registration:'.$player]);
        $limit = new DailyMatchLimit;
        (new \ReflectionProperty($limit, 'graphs'))->setValue($limit, [$matches]);
        foreach ($bookings as $key => $date) $limit->reserve($key, $date);
        $this->assertNull($limit->error('individual:'.$matches['challenge_2_repeat']['id'], '2026-11-01', 3));
    }
    public function test_cached_checks_equal_reference_across_draw_identities_reservations_and_moves(): void
    {
        [$first]=$this->graph(32,true,false,true);
        $second=$first;
        foreach($second as &$match){$match['id']+=1000;foreach($match['sources'] as &$source)if(($source['type']??null)==='player')$source['id']+=100;unset($source);}unset($match);
        $graphs=[$first,$second];$identities=[];
        foreach(range(1,32) as $player){$identities[$player]=['profile:'.$player];$identities[$player+100]=['profile:'.($player===1?1:$player+100)];}
        $flat=['team:1'=>['profile:1','profile:900'],'team:2'=>['profile:900']];$unknown=['team:2'=>true];
        $limit=new DailyMatchLimit;
        foreach(['graphs'=>$graphs,'identities'=>$identities,'flat'=>$flat,'unknown'=>$unknown] as $property=>$value)(new \ReflectionProperty($limit,$property))->setValue($limit,$value);
        $bookings=[];$dates=['2026-12-04','2026-12-05','2026-12-06'];
        $keys=array_merge(array_map(fn($match)=>'individual:'.$match['id'],array_values($first)),array_map(fn($match)=>'individual:'.$match['id'],array_values($second)),array_keys($flat));
        $stageKeys=[];foreach($graphs as $matches)foreach(['challenge_2','challenge_4','challenge_3','challenge_2_repeat'] as $stage)if(isset($matches[$stage]))$stageKeys[]='individual:'.$matches[$stage]['id'];
        $check=function()use($limit,$graphs,$identities,$flat,$unknown,&$bookings,$dates,$keys,$first,$stageKeys):void{
            foreach(array_merge(array_slice($keys,0,12),array_slice($keys,count($first),12),$stageKeys,array_keys($flat)) as $key)foreach($dates as $date)foreach([1,3] as $maximum){
                $candidate=$bookings;$candidate[$key]=$date;$totals=[];$affected=$flat[$key]??[];$error=null;
                foreach($unknown as $fixture=>$_)if(($candidate[$fixture]??null)===$date)$error='Resolve the players in non-Monrad or team matches on '.$date.' before using the daily player limit.';
                if(!$error){foreach($graphs as $matches){foreach(DailyMatchLimit::pathCounts($matches,$candidate,$date,$identities) as $player=>$count)$totals[$player]=($totals[$player]??0)+$count;foreach($matches as $match)if('individual:'.$match['id']===$key)$affected=array_keys(DailyMatchLimit::pathCounts($matches,[$key=>$date],$date,$identities));}
                    foreach($flat as $fixture=>$players)if(($candidate[$fixture]??null)===$date)foreach(array_unique($players) as $player)$totals[$player]=($totals[$player]??0)+1;
                    foreach($affected as $player)if(($totals[$player]??0)>$maximum)$error='Maximum '.$maximum.' matches per player on '.$date.'. Move this match or an earlier round to another day; conditional play-offs count too.';
                }
                $this->assertSame($error,$limit->error($key,$date,$maximum));
            }
        };
        $check();
        foreach(array_merge(array_slice($keys,0,8),array_slice($keys,count($first),8),['team:1','team:2','team:2','team:1',$keys[0],$keys[count($first)]],$stageKeys,array_reverse($stageKeys)) as $index=>$key){$date=$dates[$index%3];$limit->reserve($key,$date);$bookings[$key]=$date;$check();}
    }

}
