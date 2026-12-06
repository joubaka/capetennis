<?php

namespace App\Services\Scoring;

use App\Models\Fixture;
use App\Services\Draw\InterproRoundRobinFormat;
use App\Services\Draw\PositionChallengeService;
use App\Services\IndividualMatchOutcomeService;
use Illuminate\Support\Collection;

/** Read-only operational state; never manufacture played result evidence. */
final class ScoringMatchPresentation
{
    public function prepare(Collection $matches): void
    {
        $monradStates = [];
        foreach ($matches as $match) {
            $noMatch = false;
            $blocked = false;
            $label = null;
            if ($match instanceof Fixture) {
                $references = $match->draw->settings?->playoff_config[0]['trials_carries'] ?? [];
                $malformedReference = InterproRoundRobinFormat::selected($match->draw)
                    && !$this->validReferenceChain($references, (int) $match->id);
                if ($malformedReference) {
                    $blocked = true;
                    $label = 'Original result unavailable or changed · review required';
                } elseif (InterproRoundRobinFormat::noMatchRequired($match)) {
                    $label = InterproRoundRobinFormat::score($match);
                    $source = InterproRoundRobinFormat::source($match);
                    $outcomes = app(IndividualMatchOutcomeService::class);
                    $noMatch = ($source && ($outcomes->winner($source) !== null || $outcomes->isDraw($source)))
                        || InterproRoundRobinFormat::automaticWinner($match) !== null
                        || str_starts_with((string) $label, 'Challenge skipped ·');
                    $blocked = !$noMatch;
                    if ($blocked) $label = 'Original result unavailable or changed · review required';
                } elseif (PositionChallengeService::skipped($match)) {
                    $noMatch = true;
                    $label = 'Challenge skipped · already played · base positions retained';
                } elseif ($match->draw->usesFlexibleMonrad()) {
                    // Canonical FM synchronization persists skipped/disabled challenges
                    // as status 5 without creating a new played result.
                    $record = $match->draw->flexibleMonrad;
                    $key = array_search((int) $match->id, array_map('intval', $record?->fixture_map ?? []), true);
                    $noMatch = (int) $match->match_status === 5 && $record && (int) $record->draw_id === (int) $match->draw_id && $key !== false
                        && in_array($record->graph['automatic'][$key] ?? null, ['challenge_skipped', 'challenge_disabled', 'previous_result'], true);
                    $blocked = (int) $match->match_status === 5 && !$noMatch;
                    $label = $noMatch ? 'No match required · challenge skipped' : ($blocked ? 'Challenge state unavailable · review required' : null);
                    // Legacy pending fixtures can contain only their source
                    // labels, before a complete generated graph is available.
                    $graph = $record?->graph ?? [];
                    $completeGraph = (int) $record?->draw_id === (int) $match->draw_id
                        && isset($graph['players'], $graph['positions'], $graph['nodes'])
                        && !array_diff(array_keys($record->fixture_map ?? []), array_keys($graph['nodes']));
                    if ($completeGraph && $key !== false) {
                        $monradStates[$match->draw_id] ??= app(\App\Services\Draw\FlexibleMonradService::class)->state($match->draw);
                        $projection = ((array) $monradStates[$match->draw_id]['matches'])[$key] ?? [];
                        $prior = $projection['previous_result'] ?? null;
                        $players = collect($monradStates[$match->draw_id]['players'])->keyBy('id');
                        if (($record->draft['mode'] ?? null) === 'feed_in_monrad' && !($graph['rolling_challenges'] ?? false) && isset($projection['challenge_positions'])
                            && !$match->winner_registration && $match->fixtureResults->isEmpty() && (int) $match->match_status === 0
                            && empty($projection['automatic']) && empty($projection['resolved'])) {
                            $candidates = collect(array_filter($projection['players'] ?? []))->filter(fn ($id) => ($players->get($id)['eligible'] ?? false)
                                && !in_array((int) $id, array_map('intval', $projection['pending_withdrawal_players'] ?? []), true));
                            $match->setAttribute('scoring_decline_candidates', $candidates->map(fn ($id) => ['id' => (int) $id, 'name' => $players->get($id)['name']])->values()->all());
                            $match->setAttribute('scoring_challenge_declines', collect($projection['challenge_decline_registration_ids'] ?? [])->filter(fn ($id) => $players->has($id))
                                ->map(fn ($id) => ['id' => (int) $id, 'name' => $players->get($id)['name']])->values()->all());
                            $match->setAttribute('scoring_challenge_revision', (int) $record->revision);
                            if ($match->scoring_challenge_declines) {
                                $activeDeclines = $projection['challenge_declined_players'] ?? [];
                                $pendingDecline = count($activeDeclines) === 1 && count(array_filter($projection['players'])) < 2;
                                $names = collect($match->scoring_challenge_declines)->pluck('name')->implode(', ');
                                $match->setAttribute('scoring_pending_challenge_decline', $pendingDecline);
                                $match->setAttribute('scoring_challenge_decline_notice', $pendingDecline
                                    ? $names.' declined this challenge · awaiting opponent'
                                    : (count($activeDeclines) > 1 ? 'Both players declined this challenge · review required'
                                        : $names.' · decline no longer applies to the current pairing'));
                            }
                        }
                        if (($projection['automatic'] ?? null) === 'challenge_declined') {
                            $noMatch = true;
                            $blocked = false;
                            $label = 'Challenge declined · W/O · this match only';
                            $pair = array_map('intval', $projection['players']);
                            $match->setAttribute('scoring_assigned_pair', $pair);
                            $match->setAttribute('scoring_participant_labels', array_map(fn ($id) => $players->get($id)['name'] ?? 'Player unavailable', $pair));
                        }
                        if (($projection['resolved'] ?? false)
                            && in_array($projection['automatic'] ?? null, ['walkover', 'void'], true)) {
                            // Closed absence/bye routes require no court time,
                            // even when neither participant remains available.
                            $pair = app(\App\Services\Draw\WalkoverResultCorrection::class)->assignedPair($match, $projection);
                            $noMatch = !$pair;
                            $blocked = false;
                            $label = $pair ? 'W/O · opponent unavailable' : ($projection['automatic'] === 'void'
                                ? 'No match required · both positions unavailable'
                                : 'No match required · opponent unavailable');
                            if ($pair) {
                                $registrations = \App\Models\Registration::with('players')->findMany($pair)->keyBy('id');
                                $match->setAttribute('scoring_assigned_pair', $pair);
                                $match->setAttribute('scoring_participant_labels', array_map(fn ($id) => $registrations->get($id)?->displayName() ?? 'Player unavailable', $pair));
                                $match->setAttribute('scoring_automatic_walkover', true);
                            }
                        } elseif ($prior || ($record->graph['automatic'][$key] ?? null) === 'previous_result') {
                            $noMatch = $prior && count($prior['sets'] ?? []) > 0
                                && ($projection['automatic'] ?? null) === 'previous_result';
                            $blocked = !$noMatch;
                            $label = $noMatch
                                ? 'Previously met · previous result stands (match '.$prior['number'].') · '
                                    .collect($prior['sets'])->map(fn ($set) => implode('–', $set))->implode(' ')
                                : 'Original result unavailable or changed · review required';
                            if ($noMatch) {
                                // A read-only carry can precede persisted fixture participants.
                                // Use the canonical destination order, never its source match order.
                                $pair = array_map('intval', $projection['players'] ?? []);
                                $players = collect($monradStates[$match->draw_id]['players'])->keyBy('id');
                                if (count($pair) === 2 && count(array_unique($pair)) === 2
                                    && !array_diff($pair, array_map('intval', $graph['players']))
                                    && collect($pair)->every(fn ($id) => $id > 0 && trim((string) ($players->get($id)['name'] ?? '')) !== '')) {
                                    $match->setAttribute('scoring_assigned_pair', $pair);
                                    $match->setAttribute('scoring_participant_labels', array_map(fn ($id) => $players->get($id)['name'], $pair));
                                }
                            }
                        }
                        if (!$noMatch && !$match->scoring_automatic_walkover && isset($projection['challenge_positions']) && $match->fixtureResults->isEmpty()
                            && !$match->isResolvedForScoring()) {
                            $match->setAttribute('scoring_requires_participant_revision', true);
                            $pair = array_map('intval', $projection['players'] ?? []);
                            $players = collect($monradStates[$match->draw_id]['players'])->keyBy('id');
                            $assigned = [(int) $match->registration1_id, (int) $match->registration2_id];
                            $ready = ($projection['challenge_status'] ?? null) === 'ready'
                                && empty($projection['automatic']) && empty($projection['resolved'])
                                && !array_filter($projection['pending_withdrawal_players'] ?? [])
                                && count($pair) === 2 && count(array_unique($pair)) === 2
                                && !array_diff($pair, array_map('intval', $graph['players']))
                                && collect($pair)->every(fn ($id) => $id > 0 && ($players->get($id)['eligible'] ?? false)
                                    && trim((string) ($players->get($id)['name'] ?? '')) !== '')
                                && (!$assigned[0] || $assigned[0] === $pair[0])
                                && (!$assigned[1] || $assigned[1] === $pair[1]);
                            $blocked = !$ready;
                            if ($ready) {
                                $match->setAttribute('scoring_assigned_pair', $pair);
                                $match->setAttribute('scoring_participant_labels', array_map(fn ($id) => $players->get($id)['name'], $pair));
                                $match->setAttribute('scoring_participant_revision', hash_hmac('sha256', json_encode([
                                    (int) $match->draw->event_id, (int) $match->draw_id, (int) $match->id,
                                    (int) $record->revision, $pair, $match->orderOfPlay?->venue_id,
                                    $match->orderOfPlay?->court, (string) $match->orderOfPlay?->time,
                                ], JSON_THROW_ON_ERROR), (string) config('app.key')));
                            } else {
                                $label = $match->scoring_pending_challenge_decline ? 'Challenge declined · awaiting opponent' : (($projection['challenge_status'] ?? null) === 'declined_review'
                                    ? 'Both players declined this challenge · review required'
                                    : 'Required players or earlier results changed · reload the court list');
                            }
                        }
                    }
                } elseif (in_array($match->stage, ['PC2', 'PC4'], true)
                    && (!empty(PositionChallengeService::metadata($match->draw)[(int) substr($match->stage, 2)]['skipped_source_id'])
                        || PositionChallengeService::blocked($match))) {
                    $blocked = true;
                    $label = 'Challenge source unavailable or unresolved · review required';
                }
            }
            $match->setAttribute('scoring_no_match_required', $noMatch);
            $match->setAttribute('scoring_blocked', $blocked);
            $match->setAttribute('scoring_outcome_label', $label);
            $match->setAttribute('scoring_resolved', !$blocked && ($noMatch || $match->scoring_automatic_walkover || $match->isResolvedForScoring()));
        }
    }

    private function validReferenceChain(mixed $references, int $id): bool
    {
        if (!is_array($references)) return false;
        $seen = [];
        while (array_key_exists($id, $references)) {
            if (isset($seen[$id]) || count($seen) >= 100) return false;
            $seen[$id] = true;
            $reference = $references[$id];
            if (!is_array($reference) || !isset($reference['source'], $reference['fingerprint'])
                || !is_numeric($reference['source']) || (int) $reference['source'] < 1
                || !is_string($reference['fingerprint']) || !preg_match('/^[a-f0-9]{64}$/i', $reference['fingerprint'])) return false;
            $id = (int) $reference['source'];
        }
        return true;
    }
}
