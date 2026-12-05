<?php

namespace Tests\Unit;

use App\Services\Draw\{FlexibleMonradCompiler, FlexibleMonradPdfLayout};
use PHPUnit\Framework\TestCase;

class FlexibleMonradPrintResultsTest extends TestCase
{
    public function test_every_pdf_seed_band_matches_the_complete_conventional_sixteen_and_thirty_two_order(): void
    {
        $expected = [
            16 => [1,16,9,8,5,12,13,4,3,14,11,6,7,10,15,2],
            32 => [1,32,17,16,9,24,25,8,5,28,21,12,13,20,29,4,3,30,19,14,11,22,27,6,7,26,23,10,15,18,31,2],
        ];
        foreach ($expected as $size => $order) {
            $seeds = [1, 2];
            while (count($seeds) < $size) {
                $next = [];
                foreach ($seeds as $seed) array_push($next, $seed, count($seeds) * 2 + 1 - $seed);
                $seeds = $next;
            }
            $slots = [];
            foreach ($seeds as $index => $seed) {
                $path = strtr(str_pad(decbin($index), (int) log($size, 2), '0', STR_PAD_LEFT), ['0' => 'a', '1' => 'b']);
                $slots[$path] = ['type' => 'player', 'id' => $seed];
            }
            $draft = ['size' => $size, 'mode' => 'feed_in_monrad', 'slots' => $slots, 'seeds' => [], 'placement_sources' => []];
            foreach ($slots as $path => $slot) {
                $draft['seeds'][$slot['id']] = $slot['id'];
                $draft['placement_sources'][$slot['id']] = ['basis' => 'nomination', 'path' => $path, 'seed' => $slot['id']];
            }
            $graph = (new FlexibleMonradCompiler)->compile($draft);
            $matches = [];
            foreach ($graph['nodes'] as $key => $node) $matches[$key] = $node + [
                'number' => count($matches) + 1,
                'players' => array_map(fn ($source) => $source['id'] ?? null, $node['sources']), 'sets' => [], 'winner' => null,
            ];
            $state = ['draft' => $draft, 'matches' => $matches, 'players' => array_map(fn ($seed) => ['id' => $seed, 'name' => 'Seed '.$seed], range(1, $size))];
            $before = $state;
            $layout = (new FlexibleMonradPdfLayout)->build($state);
            $cards = collect($layout['boards'][0]['cards'])->filter(fn ($card) => $card['x'] === 0)->sortBy('top');
            $this->assertSame($order, $cards->flatMap(fn ($card) => $card['player_ids'])->values()->all());
            $this->assertSame($before, $state);
            unset($state['draft']['seeds'], $state['draft']['placement_sources']);
            $legacy = (new FlexibleMonradPdfLayout)->build($state);
            $legacyCards = collect($legacy['boards'][0]['cards'])->filter(fn ($card) => $card['x'] === 0)->sortBy('top');
            $this->assertSame($seeds, $legacyCards->flatMap(fn ($card) => $card['player_ids'])->values()->all(), 'Historical source order stays unchanged without recorded automatic placement.');
        }
    }

    public function test_lower_main_half_mirrors_names_scores_and_feeders_without_changing_state(): void
    {
        $state = $this->state();
        $state['draft'] = ['seed_layout' => true];
        $state['matches']['qualifier']['path'] = 'b';
        $state['matches']['qualifier']['sets'] = [[6, 2], [7, 5]];
        $state['matches']['qualifier']['winner'] = 1;
        $state['matches']['qualifier']['round'] = 2;
        $state['matches']['qualifier']['sources'] = [['type' => 'winner', 'match' => 'left'], ['type' => 'winner', 'match' => 'right']];
        foreach (['left' => 'ba', 'right' => 'bb'] as $key => $path) {
            $state['matches'][$key] = array_replace($state['matches']['qualifier'], [
                'path' => $path, 'round' => 1, 'sources' => [['type' => 'player'], ['type' => 'player']],
            ]);
        }
        $state['matches']['final']['round'] = 3;
        $before = $state;
        $layout = (new FlexibleMonradPdfLayout)->build($state);
        $card = collect($layout['boards'][0]['cards'])->firstWhere('key', 'qualifier');
        $this->assertSame(['Sam Example', 'Alex Example'], array_column($card['participants'], 'label'));
        $this->assertSame(['2 5', '6 7'], $card['scores']);
        $this->assertSame([2, 1], $card['player_ids']);
        $this->assertSame('winner', $card['participants'][1]['style']);
        $left = collect($layout['boards'][0]['cards'])->firstWhere('key', 'left');
        $edge = collect($layout['boards'][0]['connections'])->first(fn ($edge) => $edge['x1'] === $left['x'] + $left['width'] && $edge['y1'] === $left['middle'] && $edge['x2'] === $card['x']);
        $this->assertNotNull($edge);
        $this->assertSame($card['bottom'], $edge['y2']);
        $this->assertSame($before, $state);
    }

    private function state(array $changes = []): array
    {
        return ['players' => [['id' => 1, 'name' => 'Alex Example'], ['id' => 2, 'name' => 'Sam Example']],
            'matches' => ['final' => array_replace([
                'section' => 'Main draw', 'round' => 2, 'label' => 'Final', 'number' => 7,
                'sources' => [['type' => 'winner', 'match' => 'qualifier'], ['type' => 'player']],
                'players' => [null, 2], 'sets' => [], 'winner' => null,
            ], $changes), 'qualifier' => [
                'section' => 'Main draw', 'round' => 1, 'label' => 'Semifinal', 'number' => 3,
                'sources' => [['type' => 'player'], ['type' => 'player']],
                'players' => [1, 2], 'sets' => [], 'winner' => null,
            ]], 'positions' => [['position' => 1, 'player' => null], ['position' => 2, 'player' => null]]];
    }

    public function test_unplayed_print_results_are_empty_but_feeder_labels_are_preserved(): void
    {
        $layout = (new FlexibleMonradPdfLayout)->build($this->state());
        $this->assertSame(['', ''], $layout['boards'][0]['cards'][0]['scores']);
        $this->assertSame('', $layout['boards'][0]['endpoints'][0]['name']);
        $this->assertSame(['', ''], array_column($layout['positions'], 'name'));
        $this->assertSame('Winner of Match 3', $layout['boards'][0]['cards'][0]['participants'][0]['label']);
        $this->assertSame('Sam Example', $layout['boards'][0]['cards'][0]['participants'][1]['label']);
    }

    public function test_entered_results_and_automatic_outcomes_remain_printable(): void
    {
        $state = $this->state(['players' => [1, 2], 'winner' => 1, 'sets' => [[6, 4], [6, 2]]]);
        $state['positions'] = [['position' => 1, 'player' => 1], ['position' => 2, 'player' => 2]];
        $layout = (new FlexibleMonradPdfLayout)->build($state);
        $this->assertSame(['6 6', '4 2'], $layout['boards'][0]['cards'][0]['scores']);
        $this->assertSame('Alex Example', $layout['boards'][0]['endpoints'][0]['name']);
        $this->assertSame(['Alex Example', 'Sam Example'], array_column($layout['positions'], 'name'));
        $walkover = (new FlexibleMonradPdfLayout)->build($this->state(['automatic' => 'walkover', 'winner' => 2]));
        $this->assertNull($walkover['boards'][0]['cards'][0]['note']);
        $this->assertSame(['', 'W/O'], $walkover['boards'][0]['cards'][0]['scores']);
        $this->assertSame('Sam Example', $walkover['boards'][0]['endpoints'][0]['name']);
        $skipped = (new FlexibleMonradPdfLayout)->build($this->state(['challenge_status' => 'skipped', 'skip_reason' => 'already played']));
        $this->assertSame('Skipped - positions unchanged', $skipped['boards'][0]['endpoints'][0]['name']);
        $this->assertSame('Skipped - already played', $skipped['boards'][0]['cards'][0]['note']);
    }

    public function test_pending_challenge_result_note_is_blank_without_hiding_byes_or_withdrawal_outcomes(): void
    {
        $state = $this->state(['challenge_status' => 'pending']);
        $state['positions'] = [['position' => 1, 'bye' => true], ['position' => 2, 'vacant' => true]];
        $layout = (new FlexibleMonradPdfLayout)->build($state);
        $this->assertNull($layout['boards'][0]['cards'][0]['note']);
        $this->assertSame(['Bye - no position awarded', 'Unassigned after withdrawal'], array_column($layout['positions'], 'name'));
    }

    public function test_later_withdrawal_does_not_relabel_or_recolour_earlier_played_or_carried_results(): void
    {
        $state = $this->state(['players' => [1, 2], 'winner' => 2, 'sets' => [[2, 6], [2, 6]],
            'pending_withdrawal_players' => [1, null]]);
        $state['players'][0] += ['withdrawn' => true, 'late_withdrawal' => true];
        $state['players'][1] += ['withdrawn' => true, 'late_withdrawal' => true];
        foreach ([false, true] as $carried) {
            if ($carried) $state['matches']['final']['previous_result'] = ['number' => 47];
            $before = $state;
            $card = (new FlexibleMonradPdfLayout)->build($state)['boards'][0]['cards'][0];
            $this->assertSame(['Alex Example', 'Sam Example'], array_column($card['participants'], 'label'));
            $this->assertSame(['loser', 'winner'], array_column($card['participants'], 'style'));
            $this->assertSame(['2 2', '6 6'], $card['scores']);
            $this->assertSame($carried ? 'Previous result stands - match 47' : null, $card['note']);
            $this->assertSame($before, $state);
        }
    }

    public function test_walkover_retirement_pending_absence_and_bye_labels_use_this_match_only(): void
    {
        $cases = [
            [['players' => [1, 2], 'winner' => 2, 'walkover' => true], ['Alex Example (W/O)', 'Sam Example'], null],
            [['players' => [1, 2], 'winner' => 2, 'sets' => [[3, 2]], 'retired' => true, 'retired_registration_id' => 1], ['Alex Example (RET)', 'Sam Example'], 'RET - Retired'],
            [['players' => [null, 2], 'winner' => 2, 'automatic' => 'walkover', 'withdrawn_players' => [1, null]], ['Alex Example (W/O)', 'Sam Example'], null],
            [['players' => [1, 2], 'pending_withdrawal_players' => [1, null]], ['Alex Example (LW)', 'Sam Example'], null],
            [['players' => [null, 2], 'winner' => 2, 'automatic' => 'walkover', 'byes' => [true, false]], ['Bye', 'Sam Example'], 'Bye - no match played'],
        ];
        foreach ($cases as [$match, $labels, $note]) {
            $state = $this->state($match);
            foreach ($state['players'] as &$player) $player += ['withdrawn' => true, 'late_withdrawal' => true];
            unset($player);
            $before = $state;
            $card = (new FlexibleMonradPdfLayout)->build($state)['boards'][0]['cards'][0];
            $this->assertSame($labels, array_column($card['participants'], 'label'));
            $this->assertSame($note, $card['note']);
            $this->assertSame($before, $state);
        }
    }

    public function test_walkover_outcome_uses_the_winners_score_slot_in_either_player_order(): void
    {
        foreach ([1, 2] as $winner) {
            foreach ([false, true] as $automatic) {
                $match = ['players' => [1, 2], 'winner' => $winner];
                if ($automatic) {
                    $match['automatic'] = 'walkover';
                    $match['players'][$winner === 1 ? 1 : 0] = null;
                    $match['withdrawn_players'] = $winner === 1 ? [null, 2] : [1, null];
                } else {
                    $match['walkover'] = true;
                }
                $state = $this->state($match);
                $card = (new FlexibleMonradPdfLayout)->build($state)['boards'][0]['cards'][0];
                $this->assertSame($winner === 1 ? ['W/O', ''] : ['', 'W/O'], $card['scores']);
                $this->assertNull($card['note']);
                $this->assertSame($winner, $card['winner']);
            }
        }
    }

    public function test_disabled_challenge_branches_are_absent_but_selected_pending_and_skipped_matches_remain(): void
    {
        $state = $this->state();
        foreach (['challenge_2' => [2, 3], 'challenge_4' => [4, 5], 'challenge_6' => [6, 7], 'challenge_8' => [8, 9],
            'challenge_3' => [3, 4], 'challenge_2_repeat' => [2, 3]] as $key => $pair) {
            $state['matches'][$key] = ['section' => 'Challenge play-offs', 'round' => $key === 'challenge_3' ? 2 : ($key === 'challenge_2_repeat' ? 3 : 1),
                'label' => implode('–', $pair), 'number' => count($state['matches']) + 1, 'challenge_positions' => $pair,
                'sources' => array_map(fn ($rank) => ['type' => 'player', 'base_position' => $rank], $pair),
                'players' => [null, null], 'sets' => [], 'winner' => null,
                'challenge_status' => in_array($key, ['challenge_6', 'challenge_8'], true) ? 'disabled' : ($key === 'challenge_4' ? 'skipped' : 'pending')];
        }
        $before = $state;
        $layout = (new FlexibleMonradPdfLayout)->build($state);
        $challenge = collect($layout['boards'])->firstWhere('section', 'Challenge play-offs');
        $this->assertSame(['challenge_2', 'challenge_4', 'challenge_3', 'challenge_2_repeat'], array_column($challenge['cards'], 'key'));
        $this->assertCount(4, $challenge['endpoints']);
        $this->assertSame($before, $state);
        foreach ($state['matches'] as &$match) if (isset($match['challenge_positions'])) $match['challenge_status'] = 'disabled';
        unset($match);
        $off = (new FlexibleMonradPdfLayout)->build($state);
        $this->assertNotContains('Challenge play-offs', array_column($off['boards'], 'section'));
        $this->assertSame($layout['positions'], $off['positions']);
    }
}
