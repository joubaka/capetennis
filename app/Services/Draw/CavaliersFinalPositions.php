<?php

namespace App\Services\Draw;

use App\Models\{Draw, Registration};
use App\Support\EventTypePresentation;
use Illuminate\Support\Collection;

/** Final ranking only: a conceded walkover does not change historical routes or scores. */
final class CavaliersFinalPositions
{
    public function project(Draw $draw, Collection $rows, string $identity = 'registration_id'): Collection
    {
        if (EventTypePresentation::template($draw->event) !== 'cavaliers_trials') return $rows;

        $conceded = [];
        foreach ($draw->drawFixtures()->with('fixtureResults')->get() as $fixture) {
            $pair = [(int) $fixture->registration1_id, (int) $fixture->registration2_id];
            $winner = (int) $fixture->winner_registration;
            if (!$fixture->isRoundRobinVoided() && $fixture->isWalkover() && count(array_unique(array_filter($pair))) === 2 && in_array($winner, $pair, true)) {
                $conceded[] = $pair[0] === $winner ? $pair[1] : $pair[0];
            }
        }
        // Automatic absence routes remove the unavailable slot; the graph retains
        // the actual assigned pair. Structural byes never have this evidence.
        $graph = $draw->flexibleMonrad?->graph ?? [];
        foreach ($graph['notification_pairs'] ?? [] as $key => $evidence) {
            $pair = array_map('intval', $evidence['players'] ?? []);
            $loser = (int) ($evidence['unavailable'] ?? 0);
            $winner = (int) ($evidence['winner'] ?? 0);
            if (($graph['automatic'][$key] ?? null) === 'walkover' && count(array_unique(array_filter($pair))) === 2
                && $loser !== $winner && in_array($loser, $pair, true) && in_array($winner, $pair, true)) $conceded[] = $loser;
        }
        $conceded = array_values(array_unique($conceded));
        if (!$conceded) return $rows;

        $ranked = $rows->reject(fn ($row) => in_array((int) ($row[$identity] ?? 0), $conceded, true))->values();
        foreach (Registration::with('players')->whereIn('id', $conceded)->orderBy('id')->get() as $registration) {
            $ranked->push(['position' => null, $identity => (int) $registration->id,
                'name' => $registration->displayName(), 'status' => 'dnf', 'label' => 'DNF',
                'vacant' => false, 'bye' => false]);
        }
        return $ranked;
    }
}
