<?php

namespace App\Services\Draw;

use App\Domain\Draws\Services\{ScoreValidationService, TennisScoreFormat};
use App\Models\Draw;
use App\Services\IndividualMatchOutcomeService;

/** Read-only group titles; never merges independent groups into category positions. */
final class RoundRobinGroupResultService
{
    public function annotate(Draw $draw, array $standings): array
    {
        $standings = app(RoundRobinStandingsDetailService::class)->annotate($draw, $standings);
        if ($draw->isTwoStageRoundRobin()) {
            $offset = $draw->hasHybridRoundRobin() ? 4 : 0;
            foreach ($draw->groups->sortBy(fn ($group) => sprintf('%d_%04d_%010d', $group->round_robin_phase, $group->qualifying_position ?? 0, $group->id)) as $group) {
                $rows = array_values($standings[$group->id] ?? []);
                $fixtures = HybridRoundRobinService::effectiveFixtures($draw)->where('draw_group_id', $group->id)->where('stage', 'RR');
                $complete = app(TwoStageRoundRobinService::class)->complete($draw, $group, $fixtures);
                $tied = ! app(TwoStageRoundRobinService::class)->positionsResolved($draw, $rows, $fixtures);
                $second = (int) $group->round_robin_phase === 2;
                if ($second && $draw->hasTopBottomRoundRobin()) $offset = (int) $group->qualifying_position === 1 ? 0 : 4;
                foreach ($rows as $index => &$row) {
                    $row['group_result_status'] = ! $complete ? 'incomplete' : ($tied ? 'tied' : 'complete');
                    $row['group_winner'] = $second && $complete && ! $tied && $index === 0;
                    $row['display_position'] = $second ? ($complete && ! $tied ? $offset + $index + 1 : '—') : $index + 1;
                    $row['group_result_message'] = $second
                        ? ($complete && ! $tied ? 'Stage 2 — final positions.' : 'Stage 2 — final positions pending complete results and resolved ties.')
                        : ($draw->hasTopBottomRoundRobin() ? 'Stage 1 — top two qualify for the championship round robin (positions 1–4); bottom two qualify for the consolation round robin (positions 5–8). Their mutual results carry forward once; only new opponents are played.' : ($draw->hasHybridRoundRobin() ? 'Stage 1 — top two qualify for positions 1–4; remaining players carry mutual results into positions 5 onward.' : 'Stage 1 — equal finishing positions qualify together for stage 2.'));
                }
                unset($row);
                $standings[$group->id] = $rows;
                if ($second) $offset += count($rows);
            }
            return $standings;
        }
        if (! $draw->isRoundRobinOnly()) return $standings;

        $playoutCurrent = true;
        if (FourthPlacePlayoutService::isChild($draw)) {
            try { app(FourthPlacePlayoutService::class)->assertCurrent($draw); }
            catch (\Symfony\Component\HttpKernel\Exception\HttpExceptionInterface $exception) {
                if ($exception->getStatusCode() !== 409) throw $exception;
                $playoutCurrent = false;
            }
        }

        foreach ($draw->groups as $group) {
            $rows = array_values($standings[$group->id] ?? []);
            $withdrawn = RoundRobinWithdrawalService::withdrawnIds($draw->drawFixtures, (int) $group->id);
            $ids = $group->groupRegistrations->pluck('registration_id')->map(fn ($id) => (int) $id)->diff($withdrawn)->sort()->values();
            $fixtures = $draw->drawFixtures->filter(fn ($fixture) => $fixture->stage === 'RR' && (int) $fixture->draw_group_id === (int) $group->id && !$fixture->isRoundRobinVoided());
            $pairs = [];
            $complete = $ids->count() >= 2 && $fixtures->count() === $ids->count() * ($ids->count() - 1) / 2;
            foreach ($fixtures as $fixture) {
                $pair = [(int) $fixture->registration1_id, (int) $fixture->registration2_id];
                sort($pair);
                $key = implode(':', $pair);
                $sets = $fixture->fixtureResults->sortBy('set_nr')->map(fn ($set) => [(int) $set->registration1_score, (int) $set->registration2_score])->values()->all();
                $complete = $complete && $pair[0] !== $pair[1] && $ids->contains($pair[0]) && $ids->contains($pair[1]) && ! isset($pairs[$key])
                    && app(ScoreValidationService::class)->validate($fixture, $sets)['valid']
                    && (app(IndividualMatchOutcomeService::class)->isDraw($fixture) || app(IndividualMatchOutcomeService::class)->winner($fixture) !== null);
                $pairs[$key] = true;
            }

            $status = ! $complete || count($rows) !== $ids->count() ? 'incomplete' : 'complete';
            if (!$playoutCurrent) $status = 'incomplete';
            if ($status === 'complete' && ! app(\App\Domain\Draws\Services\StandingsService::class)->hasUniqueLeader($draw, $rows, $fixtures)) $status = 'tied';
            if ($status === 'complete' && FourthPlacePlayoutService::isChild($draw)
                && !app(TwoStageRoundRobinService::class)->positionsResolved($draw, $rows, $fixtures)) $status = 'tied';
            foreach ($rows as $index => &$row) {
                $row['group_result_status'] = $status;
                $row['group_winner'] = $status === 'complete' && $index === 0;
                if (FourthPlacePlayoutService::isChild($draw)) {
                    $row['display_position'] = $status === 'complete' ? 13 + $index : '—';
                    $row['group_result_message'] = 'Fourth-place play-out — positions 13 onward.';
                }
            }
            unset($row);
            $standings[$group->id] = $rows;
        }

        return $standings;
    }

}
