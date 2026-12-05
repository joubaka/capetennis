<?php

namespace App\Services\Scoring;

use App\Domain\Draws\Enums\FixtureState;
use App\Models\{Fixture, TeamFixture};

/** Shared eligibility for the convenor's next-on-court list and family queue. */
final class VenueQueueState
{
    public function waiting(Fixture|TeamFixture $match): bool
    {
        return $match->fixtureResults->isEmpty()
            && !$match->scoring_resolved && !$match->scoring_blocked
            && (int) $match->match_status !== FixtureState::STATUS_PARTIAL
            && ($match instanceof Fixture ? (bool) $match->orderOfPlay?->time : (bool) $match->scheduled_at)
            && ($match instanceof Fixture ? $this->hasKnownParticipants($match)
                : (bool) ($match->fixturePlayers->isNotEmpty() || ($match->homeTeam && $match->awayTeam)));
    }

    public function hasKnownParticipants(Fixture $match): bool
    {
        $pair = array_map('intval', $match->scoring_assigned_pair ?: [$match->registration1_id, $match->registration2_id]);
        return count($pair) === 2 && min($pair) > 0 && count(array_unique($pair)) === 2;
    }
}
