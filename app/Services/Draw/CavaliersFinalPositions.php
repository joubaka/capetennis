<?php

namespace App\Services\Draw;

use App\Domain\Draws\Enums\FixtureState;
use App\Models\{Draw, Registration};
use App\Services\IndividualMatchOutcomeService;
use App\Support\EventTypePresentation;
use Illuminate\Support\Collection;

/** Final ranking only: a conceded walkover does not change historical routes or scores. */
final class CavaliersFinalPositions
{
    public function project(Draw $draw, Collection $rows, string $identity = 'registration_id'): Collection
    {
        $event = $draw->event;
        if (!$event || EventTypePresentation::template($event) !== 'cavaliers_trials') return $rows;

        $conceded = [];
        $record = $draw->flexibleMonrad;
        $graph = $record?->graph ?? [];
        $keys = array_flip($record?->fixture_map ?? []);
        $sources = [];
        $fixtures = $draw->drawFixtures()->with('fixtureResults')->get()->keyBy('id');
        $rows = app(MedicalWalkover::class)->rankingRows($draw, $rows, $identity, $fixtures);
        // Challenge concessions decide a normal finishing position. They are
        // not unfinished main/placement participation, even as the last match.
        $challengeKeys = $record && (int) $record->draw_id === (int) $draw->id
            ? array_fill_keys(array_keys(array_filter($graph['nodes'] ?? [], fn ($node) => isset($node['challenge_positions']))), true) : [];
        $challengeIds = [];
        foreach (PositionChallengeService::metadata($draw) as $upper => $entry) {
            $fixture = $fixtures->get($entry['fixture_id'] ?? 0);
            if (in_array((int) $upper, [2, 4], true) && $fixture?->stage === 'PC'.$upper) $challengeIds[$fixture->id] = true;
        }
        $interpro = InterproRoundRobinFormat::selected($draw) ? InterproRoundRobinFormat::template($draw) : [];
        foreach ($fixtures as $fixture) {
            if ($fixture->walkover_reason === 'medical' && app(MedicalWalkover::class)->supported($draw)) continue;
            if (isset($challengeKeys[$keys[$fixture->id] ?? '']) || isset($challengeIds[$fixture->id])
                || ($fixture->stage === 'CHALLENGE' && ($interpro[(int) $fixture->match_nr][0] ?? null) === 'CHALLENGE')) continue;
            $pair = [(int) $fixture->registration1_id, (int) $fixture->registration2_id];
            $winner = (int) $fixture->winner_registration;
            if (!$fixture->isRoundRobinVoided() && $fixture->isWalkover() && count(array_unique(array_filter($pair))) === 2 && in_array($winner, $pair, true)) {
                $loser = $pair[0] === $winner ? $pair[1] : $pair[0];
                $conceded[] = $loser;
                $sources[$loser][] = $keys[$fixture->id] ?? null;
            }
        }
        // Automatic absence routes remove the unavailable slot; the graph retains
        // the actual assigned pair. Structural byes never have this evidence.
        foreach ($graph['notification_pairs'] ?? [] as $key => $evidence) {
            if (isset($challengeKeys[$key])) continue;
            if (app(MedicalWalkover::class)->automaticMedical($draw, (string) $key, $evidence)) continue;
            $pair = array_map('intval', $evidence['players'] ?? []);
            $loser = (int) ($evidence['unavailable'] ?? 0);
            $winner = (int) ($evidence['winner'] ?? 0);
            if (($graph['automatic'][$key] ?? null) === 'walkover' && count(array_unique(array_filter($pair))) === 2
                && $loser !== $winner && in_array($loser, $pair, true) && in_array($winner, $pair, true)) {
                $conceded[] = $loser;
                $sources[$loser][] = $key;
            }
        }
        $conceded = array_values(array_unique($conceded));
        if (!$conceded) return $rows;

        if ($record && $draw->usesFlexibleMonrad()) {
            $unavailable = array_map('intval', array_merge($graph['withdrawn'] ?? [], app(EventCompetitionAbsenceService::class)->ids((int) $draw->event_id)));
            $active = array_map('intval', app(FlexibleMonradService::class)->activeRegistrationIds($draw, $conceded));
            $carried = [];
            if (in_array('previous_result', $graph['automatic'] ?? [], true)) {
                try {
                    $carried = array_filter(app(FlexibleMonradService::class)->progression($record, $fixtures, $unavailable)['matches'],
                        fn ($match) => ($match['automatic'] ?? null) === 'previous_result' && isset($match['previous_result']));
                } catch (\Throwable) { /* Unknown provenance cannot prove a return. */ }
            }
            $children = []; $played = []; $routed = [];
            foreach ($graph['nodes'] ?? [] as $key => $node) {
                $fixture = $fixtures->get($record->fixture_map[$key] ?? 0);
                if (!$fixture || count($node['sources'] ?? []) !== 2) continue;
                $expected = [];
                foreach ($node['sources'] as $source) {
                    $player = $this->sourcePlayer($source, $record->fixture_map, $fixtures, $draw, $carried);
                    $expected[] = $player;
                    if (isset($source['match'])) $children[$source['match']][] = ['match' => $key, 'player' => $player];
                }
                $routed[$key] = !in_array(null, $expected, true)
                    && $expected === [(int) $fixture->registration1_id, (int) $fixture->registration2_id];
                if (!empty($graph['automatic'][$key]) || $fixture->isRoundRobinVoided()
                    || (int) $fixture->match_status !== FixtureState::STATUS_COMPLETED || $fixture->fixtureResults->isEmpty()) continue;
                $pair = [(int) $fixture->registration1_id, (int) $fixture->registration2_id];
                if (count(array_unique(array_filter($pair))) !== 2 || !in_array((int) $fixture->winner_registration, $pair, true)) continue;
                $fixture->setRelation('draw', $draw);
                if (app(IndividualMatchOutcomeService::class)->winner($fixture) === (int) $fixture->winner_registration) $played[$key] = $pair;
            }
            $conceded = array_values(array_filter($conceded, function ($registration) use ($sources, $active, $unavailable, $children, $played, $routed) {
                if (!in_array($registration, $active, true) || in_array($registration, $unavailable, true)) return true;
                // A later genuine game establishes return only for its ancestor
                // concession. A later terminal concession still means DNF.
                foreach ($sources[$registration] ?? [null] as $source) {
                    if ($source === null || !$this->playedDescendant($source, $registration, $children, $played, $routed)) return true;
                }
                return false;
            }));
            if (!$conceded) return $rows;
        }

        $ranked = $rows->reject(fn ($row) => in_array((int) ($row[$identity] ?? 0), $conceded, true))->values();
        foreach (Registration::with('players')->whereIn('id', $conceded)->orderBy('id')->get() as $registration) {
            $ranked->push(['position' => null, $identity => (int) $registration->id,
                'name' => $registration->displayName(), 'status' => 'dnf', 'label' => 'DNF',
                'vacant' => false, 'bye' => false]);
        }
        return $ranked;
    }

    private function sourcePlayer(array $source, array $map, Collection $fixtures, Draw $draw, array $carried): ?int
    {
        if (($source['type'] ?? null) === 'player') return (int) ($source['id'] ?? 0) > 0 ? (int) $source['id'] : null;
        if (!in_array($source['type'] ?? null, ['winner', 'loser'], true)) return null;
        $fixture = $fixtures->get($map[$source['match'] ?? ''] ?? 0);
        if (!$fixture || $fixture->isRoundRobinVoided()) return null;
        $pair = [(int) $fixture->registration1_id, (int) $fixture->registration2_id];
        if (count(array_unique(array_filter($pair))) !== 2) return null;
        $fixture->setRelation('draw', $draw);
        $winner = app(IndividualMatchOutcomeService::class)->winner($fixture);
        $carry = $carried[$source['match'] ?? ''] ?? null;
        $validCarry = false;
        if ($carry && (int) $fixture->match_status === FixtureState::STATUS_DOUBLE_BYE && $fixture->fixtureResults->isEmpty()
            && array_map('intval', $carry['players'] ?? []) === $pair && (int) $fixture->winner_registration === (int) $carry['winner']) {
            $original = $fixtures->get($carry['previous_result']['id'] ?? 0);
            if ($original && (int) $original->match_status === FixtureState::STATUS_COMPLETED && !$original->isRoundRobinVoided()
                && $original->fixtureResults->isNotEmpty() && !isset($carried[$carry['previous_result']['key'] ?? ''])) {
                $original->setRelation('draw', $draw);
                $originalPair = [(int) $original->registration1_id, (int) $original->registration2_id]; sort($originalPair);
                $currentPair = $pair; sort($currentPair);
                if ($originalPair === $currentPair && app(IndividualMatchOutcomeService::class)->winner($original) === (int) $carry['winner']) {
                    $winner = (int) $carry['winner'];
                    $validCarry = true;
                }
            }
        }
        if (($carry && !$validCarry) || !$winner || !in_array($winner, $pair, true) || $winner !== (int) $fixture->winner_registration
            || (!$validCarry && !$fixture->isWalkover() && !$fixture->isRetired() && (int) $fixture->match_status !== FixtureState::STATUS_COMPLETED)) return null;
        return $source['type'] === 'winner' ? $winner : ($pair[0] === $winner ? $pair[1] : $pair[0]);
    }

    private function playedDescendant(string $source, int $registration, array $children, array $played, array $routed): bool
    {
        if (!($routed[$source] ?? false)) return false;
        $queue = $children[$source] ?? []; $seen = [$source => true];
        while ($queue) {
            $edge = array_pop($queue); $key = $edge['match'];
            if ($edge['player'] !== $registration || isset($seen[$key]) || !($routed[$key] ?? false)) continue;
            $seen[$key] = true;
            if (in_array($registration, $played[$key] ?? [], true)) return true;
            foreach ($children[$key] ?? [] as $child) $queue[] = $child;
        }
        return false;
    }
}
