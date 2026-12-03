<?php

namespace App\Services\Draw;

use App\Models\Draw;
use App\Services\IndividualMatchOutcomeService;
use Illuminate\Support\Collection;

/** Read-only adapter: retain the engine's sections and canonical fixture routes. */
final class StandardBracketPresentation
{
    public function project(Draw $draw, array $data, bool $empty = false, ?Collection $schedules = null): array
    {
        $matches = [];
        $sections = [];
        $allRows = [];
        $fixtureKeys = [];
        $retainedPlacements = null;
        foreach ($data['brackets'] as $index => $bracket) {
            $rows = array_merge(...array_values($bracket['rounds']));
            $rows = array_merge($rows, $bracket['positionPlayoffs'] ?? []);
            foreach ($rows as $rowIndex => $row) {
                $allRows[] = $row;
                if ($row['fx']) $fixtureKeys[$row['fx']->id] = 'b'.$index.'m'.$rowIndex;
            }
        }
        $backend = request()->routeIs('backend.*');
        $canScore = $backend && !$draw->locked && (auth()->user()?->can('saveScore', $draw) ?? false);
        $canReplace = $backend && !$draw->locked && (auth()->user()?->can('replacePlayoffLuckyLoser', $draw) ?? false);
        $showOrigins = $backend && ((auth()->user()?->hasRole('admin') ?? false) || (auth()->user()?->hasRole('super-user') ?? false));
        foreach ($data['brackets'] as $index => $bracket) {
            $entries = [];
            foreach ($bracket['rounds'] as $round => $rows) {
                foreach ($rows as $row) $entries[] = $row + ['displayRound' => $round];
            }
            $placements = $bracket['positionPlayoffs'] ?? [];
            $all = array_merge($entries, $placements);
            $keys = [];
            $virtual = [];
            foreach ($all as $rowIndex => $row) {
                $key = 'b'.$index.'m'.$rowIndex;
                if ($row['fx']) $keys[$row['fx']->id] = $key;
                if (isset($row['virtualMatchNr'])) $virtual[$row['virtualMatchNr']] = $key;
            }
            $sectionKeys = [[], []];
            foreach ($all as $rowIndex => $row) {
                $key = 'b'.$index.'m'.$rowIndex;
                $fixture = $empty ? null : $row['fx'];
                $fixture?->setRelation('draw', $draw);
                $routingFixture = $row['fx'];
                $placement = $rowIndex >= count($entries);
                $sources = [];
                foreach ([1, 2] as $slot) {
                    $source = null;
                    if ($routingFixture) {
                        $feeds = [];
                        foreach ($allRows as $candidate) {
                            $feeder = $candidate['fx'];
                            if (!$feeder) continue;
                            foreach (['winner' => ['parent_fixture_id', 'feeder_slot'], 'loser' => ['loser_parent_fixture_id', 'loser_feeder_slot']] as $type => [$target, $targetSlot]) {
                                if ((int) $feeder->$target !== (int) $routingFixture->id) continue;
                                $feeds[] = ['slot' => (int) $feeder->$targetSlot, 'number' => $feeder->match_nr,
                                    'source' => ['type' => $type, 'match' => $fixtureKeys[$feeder->id], 'label' => ucfirst($type).' of Match '.$feeder->match_nr]];
                            }
                        }
                        // Legacy generators omitted target slots. Preserve their ordered
                        // winner-then-loser fallback without displacing explicit routes.
                        usort($feeds, fn ($a, $b) => (($a['source']['type'] === 'loser') <=> ($b['source']['type'] === 'loser')) ?: ($a['number'] <=> $b['number']));
                        $assigned = [];
                        foreach ($feeds as $feed) if (in_array($feed['slot'], [1, 2], true)) $assigned[$feed['slot']] = $feed['source'];
                        foreach ($feeds as $feed) if (!$feed['slot']) {
                            foreach ([1, 2] as $free) if (!isset($assigned[$free])) { $assigned[$free] = $feed['source']; break; }
                        }
                        $source = $assigned[$slot] ?? null;
                    }
                    $label = $row['feederLabel'.$slot] ?? $row['seedLabel'.$slot] ?? 'Awaiting player';
                    if (!$source && !$fixture && preg_match('/^(?:([WL])|(Winner|Loser) (?:of )?[Mm]atch )(\d+)$/', $label, $parts) && isset($virtual[$parts[3]])) {
                        $source = ['type' => ($parts[1] === 'W' || $parts[2] === 'Winner') ? 'winner' : 'loser', 'match' => $virtual[$parts[3]], 'label' => $label];
                    }
                    if (!$source && $fixture?->{'registration'.$slot.'_source_group_id'}) {
                        $label = ($draw->groups->firstWhere('id', $fixture->{'registration'.$slot.'_source_group_id'})?->name ?? 'Group').' position '.$fixture->{'registration'.$slot.'_source_position'};
                    } elseif (!$source && $fixture && !$fixture->{'registration'.$slot.'_id'} && (int) $fixture->round === 1) {
                        $label = 'Bye';
                    }
                    if ($fixture && !$fixture->{'registration'.$slot.'_id'} && !empty($data['byeSlots'][$fixture->id]['slot'.$slot])) {
                        $source = ['type' => 'bye', 'label' => 'Bye'];
                    }
                    $sources[] = $source ?? ['type' => 'group', 'label' => $label];
                }
                $sets = $fixture?->fixtureResults->sortBy('set_nr')->values() ?? collect();
                $skipped = $fixture && PositionChallengeService::skipped($fixture);
                if ($skipped) $retainedPlacements ??= app(DrawFinalPlacementService::class)->forDraw($draw)->keyBy('position');
                $round = $row['displayRound'] ?? (1 + (int) round(($row['x'] - 60) / 200));
                $matches[$key] = [
                    'number' => $fixture?->match_nr ?? $row['virtualMatchNr'] ?? '',
                    'fixture_id' => $fixture?->id, 'stage' => $fixture?->stage ?? '', 'round' => $round,
                    'position' => $routingFixture?->position ?? $row['position'] ?? ($placement ? null : ($bracket['posFrom'] ?? null)),
                    'sources' => $sources,
                    'can_lucky_loser' => $canReplace && $fixture && (int) $fixture->match_status === 0 && !$fixture->winner_registration,
                    'can_score' => $canScore && $fixture && $fixture->registration1_id && $fixture->registration2_id
                        && !$fixture->winner_registration && !PositionChallengeService::skipped($fixture) && !PositionChallengeService::blocked($fixture),
                    'players' => collect([$fixture?->registration1, $fixture?->registration2])->map(fn ($registration) => $registration ? [
                        'id' => (int) $registration->id, 'name' => $registration->display_name,
                        'publicRegistration' => !$backend,
                        'seed' => $showOrigins ? ($data['seedOriginMap'][$registration->id] ?? null) : null,
                        'lucky_loser' => (bool) ($registration->competition_replacement['show_lucky_loser'] ?? false),
                    ] : null)->all(),
                    'winner' => $fixture ? app(IndividualMatchOutcomeService::class)->winner($fixture) : null,
                    // A skipped challenge retains a position, never a newly played winner.
                    'retained_position_registration_id' => $skipped ? ($retainedPlacements->get((int) $fixture->position)['registration_id'] ?? null) : null,
                    'sets' => $sets->map(fn ($set) => [$set->registration1_score, $set->registration2_score])->all(),
                    'note' => $skipped ? 'Not played · earlier playoff stands'
                        : ($fixture && PositionChallengeService::blocked($fixture) ? 'Withdrawn player · review required'
                        : ($fixture?->isWalkover() ? 'W/O' : ($fixture?->isRetired() ? 'RET' :
                        ($fixture?->winner_registration && (bool) $fixture->registration1_id !== (bool) $fixture->registration2_id ? 'Bye · opponent advances' : '')))),
                    'schedule' => $fixture ? $schedules?->get($fixture->id) : null,
                ];
                $sectionKeys[$placement ? 1 : 0][] = $key;
            }
            foreach ($sectionKeys as $placement => $selected) {
                if (!$selected) continue;
                $rounds = collect($selected)->map(fn ($key) => $matches[$key]['round'])->unique()->sort()->values();
                $labels = $rounds->map(function ($round) use ($all, $placement) {
                    if ($placement) return 'Placement matches';
                    foreach ($all as $row) if (($row['displayRound'] ?? null) === $round) return $row['roundLabel'] ?? 'Round '.$round;
                    return 'Round '.$round;
                })->all();
                $sections[] = ['title' => $bracket['name'].($placement ? ' · Position playoffs' : ''), 'matches' => $selected, 'roundLabels' => $labels];
            }
        }

        return ['matches' => $matches, 'boards' => [['key' => 'standard', 'title' => 'Playoff bracket', 'sections' => $sections]]];
    }
}
