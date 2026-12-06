<?php

namespace App\Services\Draw;

/** Resolve absent entrants separately from opponents who have not qualified yet. */
final class FlexibleMonradProgression
{
    public function resolve(array $graph, array $fixtures, array $withdrawn): array
    {
        $matches = [];
        // MySQL JSON objects reorder keys, so persistence cannot preserve compiler order.
        $visiting = [];
        $resolve = function (string $key) use (&$resolve, &$matches, &$visiting, $graph, $fixtures, $withdrawn): void {
            if (isset($matches[$key])) return;
            if (isset($visiting[$key])) throw new \LogicException('Cyclic Monrad source graph.');
            $visiting[$key] = true;
            $node = $graph['nodes'][$key];
            foreach ($node['sources'] as $source) {
                if (isset($source['match'])) $resolve($source['match']);
            }
            $fixture = $fixtures[$key];
            // Completed games are historical facts, even if a player later withdraws.
            if ($fixture['played']) {
                $matches[$key] = $fixture + ['resolved' => true, 'automatic' => null,
                    'vacant' => [false, false], 'withdrawn_players' => [null, null], 'byes' => [false, false]];
                unset($visiting[$key]);
                return;
            }
            $sources = array_map(fn ($source) => $this->source($source, $matches, $withdrawn), $node['sources']);
            $players = array_column($sources, 'player');
            $ready = $sources[0]['resolved'] && $sources[1]['resolved'];
            $automatic = $ready && in_array(null, $players, true);
            $matches[$key] = [
                'players' => $players,
                'winner' => $automatic ? ($players[0] ?? $players[1]) : null,
                'resolved' => $automatic,
                'automatic' => $automatic ? (array_filter($players) ? 'walkover' : 'void') : null,
                'vacant' => array_map(fn ($s) => $s['resolved'] && $s['player'] === null, $sources),
                'withdrawn_players' => array_column($sources, 'withdrawn_player'),
                'byes' => array_column($sources, 'bye'),
            ];
            if ($ready && ! $automatic && ($graph['carry_previous_results'] ?? false)) {
                $prior = $this->previousResult($players, array_intersect_key($fixtures, $matches), $key);
                if ($prior) $matches[$key] = array_replace($matches[$key], [
                    'winner' => $prior['winner'], 'resolved' => true, 'automatic' => 'previous_result',
                    'previous_result' => $prior, 'sets' => $prior['sets'],
                ]);
            }
            unset($visiting[$key]);
        };
        foreach ($graph['nodes'] as $key => $node) if (! isset($node['challenge_positions'])) $resolve($key);
        $positions = [];
        foreach ($graph['positions'] as $position => $source) {
            $value = $this->source($source, $matches, $withdrawn);
            $positions[] = ['position' => $position, 'player' => $value['player'],
                'vacant' => $value['resolved'] && $value['player'] === null,
                'bye' => $value['bye']];
        }
        $basePositions = $positions;
        $complete = ! array_filter($matches, fn ($match) => ! $match['resolved']);
        $playedPairs = [];
        foreach ($graph['nodes'] as $key => $node) {
            if (isset($node['challenge_positions']) || ! ($fixtures[$key]['played'] ?? false)
                || ($fixtures[$key]['walkover'] ?? false) || ($fixtures[$key]['retired'] ?? false)) continue;
            $pair = array_filter($fixtures[$key]['players']);
            if (count($pair) !== 2) continue;
            sort($pair);
            $playedPairs[implode(':', $pair)] = $key;
        }
        // JSON key order is not dependency order (the repeat sorts before 3–4).
        $challengeOrder = [];
        $visitChallenge = function (string $key) use (&$visitChallenge, &$challengeOrder, $graph): void {
            if (isset($challengeOrder[$key]) || ! isset($graph['nodes'][$key]['challenge_positions'])) return;
            foreach ($graph['nodes'][$key]['prerequisites'] ?? [] as $dependency) $visitChallenge($dependency);
            $challengeOrder[$key] = true;
        };
        foreach (array_keys($graph['nodes']) as $key) $visitChallenge($key);
        foreach (array_keys($challengeOrder) as $key) {
            $node = $graph['nodes'][$key];
            if (! ($node['challenge_enabled'] ?? true) && ! $fixtures[$key]['played']) {
                $matches[$key] = ['players' => [null, null], 'winner' => null, 'resolved' => true,
                    'automatic' => 'challenge_disabled', 'vacant' => [false, false],
                    'withdrawn_players' => [null, null], 'byes' => [false, false],
                    'challenge_status' => 'disabled', 'skip_reason' => 'This challenge stage is not selected.'];
                continue;
            }
            [$upper, $lower] = $node['challenge_positions'];
            $liveSlots = ($graph['live_challenge_slots'] ?? false) && ! ($graph['rolling_challenges'] ?? false);
            $ready = ($node['rolling_gate'] ?? false)
                ? ! array_filter($node['prerequisites'] ?? [], fn ($dependency) => ! ($matches[$dependency]['resolved'] ?? false)) : $complete;
            if ($graph['rolling_challenges'] ?? false) {
                // Older saved rolling graphs gated every starting pair on all
                // base matches. Only the pair's base ranks and earlier challenge
                // stages determine readiness; unrelated placements cannot block it.
                $base = array_map(fn ($position) => $this->source($graph['positions'][$position], $matches, $withdrawn), [$upper, $lower]);
                $earlierChallenges = array_filter($node['prerequisites'] ?? [],
                    fn ($dependency) => isset($graph['nodes'][$dependency]['challenge_positions']));
                $ready = $base[0]['resolved'] && $base[1]['resolved']
                    && ! array_filter($earlierChallenges, fn ($dependency) => ! ($matches[$dependency]['resolved'] ?? false));
            }
            if ($node['rolling_challenge'] ?? false) {
                $ranks = array_column($positions, 'player', 'position');
                $players = [$ranks[$upper] ?? null, $ranks[$lower] ?? null];
            } else {
                $sources = array_map(fn ($source) => $this->source($source, $matches, $withdrawn), $node['sources']);
                if ($liveSlots) {
                    foreach ($node['sources'] as $slot => $source) {
                        if (! $this->settledSource($source, $graph, $matches)) {
                            $sources[$slot] = ['resolved' => false, 'player' => null, 'withdrawn_player' => null, 'bye' => false];
                        }
                    }
                    $ready = $sources[0]['resolved'] && $sources[1]['resolved'];
                }
                $players = array_column($sources, 'player');
            }
            $pair = array_filter($players);
            sort($pair);
            $reason = ! $ready ? null : (count($pair) !== 2 ? 'A position player is unavailable or withdrawn.'
                : (isset($playedPairs[implode(':', $pair)]) ? 'These players already played each other in this draw.' : null));
            if ($ready && ($node['requires_new_third'] ?? false)
                && ($matches['challenge_3']['players'][0] ?? null) === $players[1]) {
                $reason = 'Position 3 did not change after the 3–4 challenge.';
            }
            $fixture = $fixtures[$key];
            $status = ! $ready ? 'pending' : ($reason ? 'skipped' : 'ready');
            if ($fixture['played']) {
                // Keep played evidence even after a later withdrawal. Corrections
                // to base results explicitly reset dependent challenge results.
                $match = $fixture + ['resolved' => true, 'automatic' => null, 'vacant' => [false, false],
                    'withdrawn_players' => [null, null], 'byes' => [false, false]];
                $status = 'completed';
                $reason = null;
                if (count(array_filter($fixture['players'])) === 2 && in_array($fixture['winner'], $fixture['players'], true)) {
                    $winner = $fixture['winner'];
                    $loser = $fixture['players'][0] === $winner ? $fixture['players'][1] : $fixture['players'][0];
                    foreach ($positions as &$position) {
                        $id = (int) $position['position'] === $upper ? $winner : ((int) $position['position'] === $lower ? $loser : null);
                        if ($id !== null) {
                            $position['player'] = in_array($id, $withdrawn, true) ? null : $id;
                            $position['vacant'] = $position['player'] === null;
                            $position['bye'] = false;
                        }
                    }
                    unset($position);
                }
                if (! ($fixture['walkover'] ?? false) && ! ($fixture['retired'] ?? false) && count($pair = array_filter($fixture['players'])) === 2) {
                    sort($pair);
                    $playedPairs[implode(':', $pair)] = $key;
                }
            } else {
                $match = ['players' => ($ready || $liveSlots) ? $players : [null, null], 'winner' => null,
                    'resolved' => $status === 'skipped', 'automatic' => $status === 'skipped' ? 'challenge_skipped' : null,
                    'vacant' => [false, false], 'withdrawn_players' => [null, null], 'byes' => [false, false]];
                if ($ready && $reason === 'These players already played each other in this draw.') {
                    $prior = $this->previousResult($players, $fixtures, $key,
                        [$playedPairs[implode(':', $pair)]]);
                    if ($prior) {
                        $match = array_replace($match, ['winner' => $prior['winner'], 'automatic' => 'previous_result',
                            'previous_result' => $prior, 'sets' => $prior['sets']]);
                        $loser = $players[0] === $prior['winner'] ? $players[1] : $players[0];
                        foreach ($positions as &$position) {
                            if ((int) $position['position'] === $upper) $position['player'] = $prior['winner'];
                            if ((int) $position['position'] === $lower) $position['player'] = $loser;
                        }
                        unset($position);
                    }
                }
            }
            $declined = []; $declared = [];
            foreach ($liveSlots ? ($graph['challenge_declines'][$key] ?? []) : [] as $registration => $intent) {
                if (is_array($intent) && (int) ($intent['fixture_id'] ?? 0) === (int) ($fixture['id'] ?? 0)
                    && (int) ($intent['event_id'] ?? 0) > 0 && (int) ($intent['draw_id'] ?? 0) > 0
                    && (int) $intent['event_id'] === (int) ($graph['challenge_decline_context']['event_id'] ?? 0)
                    && (int) $intent['draw_id'] === (int) ($graph['challenge_decline_context']['draw_id'] ?? 0)
                    && (int) ($intent['registration_id'] ?? 0) === (int) $registration) {
                    $declared[] = (int) $registration;
                    if (in_array((int) $registration, array_map('intval', array_filter($match['players'])), true)) $declined[] = (int) $registration;
                }
            }
            if ($declared) $match['challenge_decline_registration_ids'] = $declared;
            if ($declined) $match['challenge_declined_players'] = $declined;
            // A declaration is conditional on this exact player qualifying for
            // this exact challenge. Played and carried results take precedence.
            if (!$fixture['played'] && $ready && empty($match['automatic']) && $status === 'ready' && $declined) {
                if (count($declined) > 1) {
                    $status = 'declined_review';
                    $reason = 'Both players declined this challenge · review required';
                } else {
                    $loser = $declined[0];
                    $winner = $players[0] === $loser ? $players[1] : $players[0];
                    $match = array_replace($match, ['winner' => $winner, 'resolved' => true,
                        'automatic' => 'challenge_declined', 'walkover' => true, 'declined_registration_id' => $loser]);
                    $status = 'completed';
                    foreach ($positions as &$position) {
                        if ((int) $position['position'] === $upper) $position['player'] = $winner;
                        if ((int) $position['position'] === $lower) $position['player'] = $loser;
                    }
                    unset($position);
                }
            }
            $matches[$key] = $match + ['challenge_status' => $status, 'skip_reason' => $reason];
        }
        $positionsComplete = ! array_filter($matches, fn ($match) => ! $match['resolved']);
        return ['matches' => $matches, 'positions' => $positions, 'base_positions' => $basePositions,
            'positions_complete' => $positionsComplete];
    }

    /** A required path must contain terminal outcomes, never a saved partial score. */
    private function settledSource(array $source, array $graph, array $matches): bool
    {
        if (! isset($source['match'])) return true;
        $key = $source['match'];
        $match = $matches[$key] ?? [];
        if (! ($match['resolved'] ?? false) || ! ($match['canonical_settled'] ?? true)) return false;
        foreach ($graph['nodes'][$key]['sources'] as $ancestor) {
            if (! $this->settledSource($ancestor, $graph, $matches)) return false;
        }
        return true;
    }

    /** Original played evidence only: carried projections and walkovers never become a new meeting. */
    private function previousResult(array $players, array $fixtures, string $destination, ?array $keys = null): ?array
    {
        $pair = $players;
        sort($pair);
        foreach ($keys ?? array_keys($fixtures) as $key) {
            $fixture = $fixtures[$key];
            if ($key === $destination || ! ($fixture['played'] ?? false) || ! ($fixture['previous_eligible'] ?? true) || ($fixture['walkover'] ?? false)
                || ($fixture['retired'] ?? false) || ! in_array($fixture['winner'] ?? null, $players, true)) continue;
            if (isset($fixture['number'], $fixtures[$destination]['number'])
                && $fixture['number'] >= $fixtures[$destination]['number']) continue;
            $original = $fixture['players'];
            sort($original);
            if ($pair !== $original) continue;
            $reverse = $fixture['players'][0] !== $players[0];
            return ['key' => $key, 'id' => $fixture['id'] ?? null, 'number' => $fixture['number'] ?? null,
                'winner' => $fixture['winner'],
                'sets' => array_map(fn ($set) => $reverse ? array_reverse($set) : $set, $fixture['sets'] ?? [])];
        }
        return null;
    }

    private function source(array $source, array $matches, array $withdrawn): array
    {
        if ($source['type'] === 'player') {
            $player = (int) $source['id'];
            $withdrawnPlayer = in_array($player, $withdrawn, true) ? $player : null;
            $bye = false;
        } else {
            $match = $matches[$source['match']];
            if (! $match['resolved']) return ['resolved' => false, 'player' => null, 'withdrawn_player' => null, 'bye' => false];
            if ($source['type'] === 'winner') {
                $player = $match['winner'];
                $winnerSlot = $player === null ? false : array_search($player, $match['players'], true);
                $withdrawnPlayer = $winnerSlot === false ? null : ($match['withdrawn_players'][$winnerSlot] ?? null);
                $bye = $player === null;
            } else {
                $loserSlot = $match['winner'] === null ? null : ($match['winner'] === $match['players'][0] ? 1 : 0);
                $player = $loserSlot === null ? null : $match['players'][$loserSlot];
                // A withdrawal is recorded against the original match only.
                // Its loser path becomes a bye so the withdrawn player never
                // reappears in a back-draw or placement match.
                $withdrawnPlayer = null;
                $bye = $loserSlot === null || $player === null;
            }
        }
        if ($player !== null && in_array($player, $withdrawn, true)) {
            $withdrawnPlayer = $player;
            $player = null;
        }
        return ['resolved' => true, 'player' => $player, 'withdrawn_player' => $withdrawnPlayer, 'bye' => $bye];
    }
}
