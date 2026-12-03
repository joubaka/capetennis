<?php

namespace App\Services\Performance;

use App\Domain\Draws\Enums\FixtureState;
use App\Models\{CategoryEventRegistration, Draw, Fixture, Player, Registration, TeamFixture};
use App\Services\{IndividualMatchOutcomeService, TeamFixtureLineupPresenter, TeamRubberResultService};
use Illuminate\Support\Collection;

/** Bounded public singles results, never a target player's private saved record. */
class PublishedPlayerRecentResults
{
    private const CANDIDATE_LIMIT = 100;

    private const RESULT_LIMIT = 5;

    public function forPlayer(Player $target, string $stage): array
    {
        if (! array_key_exists($stage, BallRatingModel::LABELS)) return [];
        $publicEvent = fn ($query) => $query->visibleTo(null)->where('published', true);
        $individual = Fixture::query()->select('fixtures.*')
            ->join('draws as public_draw', 'public_draw.id', '=', 'fixtures.draw_id')
            ->join('events as public_event', 'public_event.id', '=', 'public_draw.event_id')
            ->whereHas('draw', fn ($query) => $query->where('published', true)->whereHas('event', $publicEvent))
            ->whereNull('fixtures.round_robin_voided_registration_id')
            ->whereIn('fixtures.match_status', [FixtureState::STATUS_COMPLETED, FixtureState::STATUS_BYE, FixtureState::STATUS_RETIRED])
            ->where(fn ($query) => $query->whereHas('registration1.players', fn ($players) => $players->whereKey($target->id))
                ->orWhereHas('registration2.players', fn ($players) => $players->whereKey($target->id)))
            ->withRecordedResult()
            ->with(['draw.event', 'draw.settings', 'draw.categoryEvent.category', 'fixtureResults',
                'registration1.players', 'registration2.players'])
            ->withMax('fixtureResults as score_updated_at', 'updated_at')
            ->orderByDesc('public_event.start_date')->orderByDesc('score_updated_at')->orderByDesc('fixtures.id')
            ->limit(self::CANDIDATE_LIMIT)->get();

        $team = TeamFixture::query()->select('team_fixtures.*')
            ->join('draws as public_draw', 'public_draw.id', '=', 'team_fixtures.draw_id')
            ->join('events as public_event', 'public_event.id', '=', 'public_draw.event_id')
            ->publicDrawFixtures()->publishedTeamTies()->whereHas('draw.event', $publicEvent)
            ->where('team_fixtures.match_status', '!=', FixtureState::STATUS_PARTIAL)
            ->whereHas('fixturePlayers', fn ($players) => $players->where(fn ($side) => $side
                ->where('team1_id', $target->id)->orWhere('team2_id', $target->id)))
            ->whereHas('teamResults')
            ->with(['draw.event', 'draw.settings', 'draw.categoryEvent.category', 'teamTie', 'teamResults', 'fixturePlayers'])
            ->withMax('teamResults as score_updated_at', 'updated_at')
            ->orderByDesc('public_event.start_date')->orderByDesc('score_updated_at')->orderByDesc('team_fixtures.id')
            ->limit(self::CANDIDATE_LIMIT)->get();
        $presenter = app(TeamFixtureLineupPresenter::class);
        $team = $presenter->eligiblePublicLineups($team);
        $presenter->prepare($team, publicDraw: true, selectedPlayerId: $target->id, includeProfileIds: true);

        $pools = [];
        $samePool = function ($fixture) use ($stage, &$pools) {
            $draw = $fixture->draw;
            if (! $draw || ! $draw->published || ! $draw->event?->published) return false;
            if (! array_key_exists($draw->id, $pools)) $pools[$draw->id] = app(BallRatingContext::class)->stage($draw);
            return $pools[$draw->id] === $stage;
        };
        $candidates = [...$individual, ...$team];
        usort($candidates, fn ($a, $b) => strcmp((string) $b->draw?->event?->start_date, (string) $a->draw?->event?->start_date)
            ?: strcmp((string) ($b->score_updated_at ?? $b->updated_at), (string) ($a->score_updated_at ?? $a->updated_at))
            ?: strcmp(get_class($b).':'.str_pad((string) $b->id, 20, '0', STR_PAD_LEFT), get_class($a).':'.str_pad((string) $a->id, 20, '0', STR_PAD_LEFT)));
        $rows = [];
        foreach ($candidates as $fixture) {
            if (! $samePool($fixture)) continue;
            $row = $fixture instanceof Fixture ? $this->individual($fixture, $target) : $this->team($fixture);
            if ($row) $rows[] = $row;
            if (count($rows) === self::RESULT_LIMIT) break;
        }
        usort($rows, fn ($a, $b) => strcmp($b['date'], $a['date'])
            ?: strcmp($b['_updated'], $a['_updated']) ?: strcmp($b['_key'], $a['_key']));
        return array_map(function ($row) {
            unset($row['_updated'], $row['_key']);
            return $row;
        }, array_slice($rows, 0, self::RESULT_LIMIT));
    }

    private function individual(Fixture $fixture, Player $target): ?array
    {
        $draw = $fixture->draw;
        foreach ([$fixture->registration1, $fixture->registration2] as $registration) {
            if (! $this->inDrawField($registration, $draw) || $registration->players->count() !== 1) return null;
        }
        // A carried result is the original match, never another recent meeting.
        if (\App\Services\Draw\InterproRoundRobinFormat::source($fixture)) return null;
        $home = $fixture->registration1->players->contains('id', $target->id);
        $away = $fixture->registration2->players->contains('id', $target->id);
        if ($home === $away) return null;
        $outcome = app(IndividualMatchOutcomeService::class);
        $winner = $outcome->winner($fixture);
        if (! $winner && ! $outcome->isDraw($fixture)) return null;
        $own = $home ? $fixture->registration1 : $fixture->registration2;
        $opponent = ($home ? $fixture->registration2 : $fixture->registration1)->players->first();
        if ((int) $opponent->id === (int) $target->id) return null;
        $score = $fixture->isWalkover() ? 'W/O' : $this->score($fixture->fixtureResults, 'registration', $home);
        if ($fixture->isRetired()) $score = trim($score.' RET');
        return $this->row($fixture, $opponent->full_name, $winner ? ((int) $winner === (int) $own->id ? 'Win' : 'Loss') : 'Draw', $score, 'public.roundrobin.show');
    }

    private function inDrawField(?Registration $registration, Draw $draw): bool
    {
        return $registration && (CategoryEventRegistration::query()->where('registration_id', $registration->id)
            ->whereHas('categoryEvent', fn ($field) => $field->where('event_id', $draw->event_id)
                ->when($draw->category_event_id, fn ($query) => $query->whereKey($draw->category_event_id)))->exists()
            || $registration->isAuditedPlayoffLuckyLoserFor($draw));
    }

    private function team(TeamFixture $fixture): ?array
    {
        if (! $fixture->isSingles()) return null;
        $lineup = $fixture->lineup_display;
        $home = $lineup['home']['selected_player_assigned'];
        $away = $lineup['away']['selected_player_assigned'];
        if ($home === $away) return null;
        foreach (['home', 'away'] as $side) {
            $players = $lineup[$side]['players'] ?? [];
            if (count($players) !== 1 || empty($players[0]['player_id']) || empty($players[0]['name'])) return null;
        }
        if ($lineup['home']['players'][0]['player_id'] === $lineup['away']['players'][0]['player_id']) return null;
        $outcome = app(TeamRubberResultService::class)->outcome($fixture);
        if (! $outcome['complete'] || ! in_array($outcome['winner'], ['home', 'away'], true)) return null;
        return $this->row($fixture, $lineup[$home ? 'away' : 'home']['players'][0]['name'],
            $outcome['winner'] === ($home ? 'home' : 'away') ? 'Win' : 'Loss',
            $this->score($fixture->teamResults, 'team', $home), 'frontend.fixtures.show');
    }

    private function score(Collection $scores, string $prefix, bool $home): string
    {
        return $scores->sortBy('set_nr')->unique('set_nr')
            ->filter(fn ($score) => is_numeric($score->{$prefix.'1_score'}) && is_numeric($score->{$prefix.'2_score'}))
            ->map(fn ($score) => $home ? $score->{$prefix.'1_score'}.'-'.$score->{$prefix.'2_score'}
                : $score->{$prefix.'2_score'}.'-'.$score->{$prefix.'1_score'})->implode(' ');
    }

    private function row(Fixture|TeamFixture $fixture, string $opponent, string $outcome, string $score, string $route): ?array
    {
        $date = substr((string) $fixture->draw->event->start_date, 0, 10);
        if (! preg_match('/^\d{4}-\d{2}-\d{2}$/D', $date)) return null;
        return ['date' => $date, 'date_label' => 'Event date', 'event' => $fixture->draw->event->name,
            'opponent' => $opponent, 'score' => $score, 'outcome' => $outcome,
            'url' => route($route, $fixture->draw_id), '_updated' => (string) ($fixture->score_updated_at ?? $fixture->updated_at),
            '_key' => get_class($fixture).':'.str_pad((string) $fixture->id, 20, '0', STR_PAD_LEFT)];
    }
}
