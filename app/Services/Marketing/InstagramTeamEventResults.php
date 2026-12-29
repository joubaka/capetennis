<?php

namespace App\Services\Marketing;

use App\Domain\Draws\Enums\FixtureState;
use App\Models\Event;
use App\Models\TeamFixture;
use App\Models\TeamTie;
use App\Services\EventStandingsService;
use App\Services\PublicTournamentVisibility;
use App\Services\TeamRubberResultService;

final class InstagramTeamEventResults
{
    public function __construct(
        private readonly EventStandingsService $standings,
        private readonly PublicTournamentVisibility $visibility,
        private readonly TeamRubberResultService $rubberResults,
    ) {}

    public function divisions(Event $event): array
    {
        if (! $event->published || ! $event->isTeam() || ! $event->standings_published || ! $this->visibility->eventIsVisible($event)) {
            return [];
        }

        $standings = $this->standings->forEvent($event, publishedOnly: true);
        $playoffAges = collect($standings['placementSections'])->pluck('age')->all();
        foreach ($standings['sections'] as $section) {
            $competition = $section['draw']->team_draw_selection['competition'] ?? [];
            if (($competition['phase'] ?? null) === 'round_robin' && ! empty($competition['playoff_format'])) {
                $playoffAges[] = $section['age'];
            }
        }

        $divisions = [];
        $drawsByAge = collect($standings['sections'])->groupBy('age');
        foreach ($standings['ageStandings'] as $age => $rows) {
            // Public standings with differing scoring rules intentionally have no combined places.
            $hasResults = collect($rows)->contains(fn (array $row) => $row['rubber_wins'] + $row['rubber_losses'] > 0);
            if (! $hasResults || in_array($age, $playoffAges, true)) {
                continue;
            }

            $ranked = collect($rows)->whereNotNull('rank')->map(fn (array $row): array => [
                'place' => $row['rank'],
                'name' => $row['name'],
                'points' => $row['points'],
            ])->values()->all();
            if ($ranked !== [] && $this->hasFinishedFixtures($drawsByAge[$age]->pluck('draw.id')->all())) {
                $divisions[] = [
                    'name' => $age === 'Unspecified' ? 'Age group unspecified' : $age.' standings',
                    'points_label' => 'Total points',
                    'rows' => $ranked,
                ];
            }
        }

        foreach ($standings['placementSections'] as $section) {
            $placed = $this->completedPlacements($section['results']);
            $qualifiers = $section['draw']->team_draw_selection['competition']['qualified_team_ids'] ?? [];
            if ($placed !== [] && ($qualifiers === [] || count($placed) === count($qualifiers))) {
                $divisions[] = ['name' => $section['draw']->drawName, 'points_label' => null, 'rows' => $placed];
            }
        }

        return $divisions;
    }

    private function hasFinishedFixtures(array $drawIds): bool
    {
        $fixtures = TeamFixture::query()->without('fixturePlayers')->publicDrawFixtures()
            ->whereIn('draw_id', $drawIds)
            ->where(fn ($query) => $query->whereNull('match_status')
                ->orWhereNotIn('match_status', [FixtureState::STATUS_BYE, FixtureState::STATUS_DOUBLE_BYE]))
            ->with(['draw', 'teamResults', 'teamTie'])->lazyById(100);

        return $fixtures->every(fn (TeamFixture $fixture): bool => (! $fixture->team_tie_id
            || ($fixture->teamTie?->published_at && in_array($fixture->teamTie->status, [TeamTie::STATUS_PUBLISHED, TeamTie::STATUS_COMPLETED], true)))
            && $this->rubberResults->outcome($fixture)['complete']);
    }

    private function completedPlacements(array $results): array
    {
        $rows = [];
        foreach ($results as $result) {
            if (! $result['complete'] || empty($result['winner_name'])) {
                return [];
            }
            $rows[] = ['place' => $result['position'], 'name' => $result['winner_name'], 'points' => null];
            if (! empty($result['loser_name'])) {
                $rows[] = ['place' => $result['position'] + 1, 'name' => $result['loser_name'], 'points' => null];
            }
        }

        $places = array_column($rows, 'place');

        return count($places) >= 2 && $places === range(1, count($places)) ? $rows : [];
    }
}
