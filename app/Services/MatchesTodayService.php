<?php

namespace App\Services;

use App\Domain\Draws\Enums\FixtureState;
use App\Models\{DrawAuditLog, Event, Fixture, TeamFixture, User};
use App\Services\Scheduling\{SchedulePublicationService, VenueMatchOrder};
use App\Services\Scoring\{ScoringMatchPresentation, VenueQueueState};
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/** Personal, read-only view of today's public matches and the actual venue queue. */
final class MatchesTodayService
{
    private const CANDIDATE_LIMIT = 500;
    private const VENUE_LIMIT = 2000;
    private const EVENT_LIMIT = 20;
    private const PUBLICATION_LIMIT = 2500;

    public function for(User $actor): array
    {
        $start = CarbonImmutable::now(config('app.timezone'))->startOfDay();
        $end = $start->addDay();
        $result = ['day' => $start->toDateString(), 'account_id' => (int) $actor->id, 'players' => [], 'limited' => false];
        $players = app(MyTennisService::class)->playersFor($actor)->keyBy('id');
        $previews = DB::table('player_family_relationships')->where('user_id', $actor->id)
            ->whereIn('player_id', $players->keys())->where('kind', 'staff_preview')->whereNull('revoked_at')->pluck('player_id');
        $players = $players->except($previews->all())->keyBy('id');
        if ($players->isEmpty()) return $result;

        $registrations = DB::table('player_registrations')->whereIn('player_id', $players->keys())->select('registration_id');
        $individualIds = Fixture::query()->where(fn ($query) => $query->whereIn('registration1_id', $registrations)
            ->orWhereIn('registration2_id', $registrations))->select('id');
        // A team roster or a possible feeder is never a personal assignment.
        $teamIds = DB::table('team_fixture_players')->where(fn ($query) => $query->whereIn('team1_id', $players->keys())
            ->orWhereIn('team2_id', $players->keys()))->select('team_fixture_id');
        $candidates = DB::table('published_schedule_assignments')->where('scheduled_at', '>=', $start->toDateTimeString())
            ->where('scheduled_at', '<', $end->toDateTimeString())->where(fn ($query) => $query
                ->where(fn ($individual) => $individual->where('fixture_kind', 'individual')->whereIn('fixture_id', $individualIds))
                ->orWhere(fn ($team) => $team->where('fixture_kind', 'team')->whereIn('fixture_id', $teamIds)))
            ->orderBy('scheduled_at')->orderBy('fixture_id')->limit(self::CANDIDATE_LIMIT + 1)->get();
        if ($candidates->count() > self::CANDIDATE_LIMIT || $candidates->pluck('event_id')->unique()->count() > self::EVENT_LIMIT) {
            $result['limited'] = true;
            return $result;
        }
        $events = Event::query()->visibleTo(null)->whereIn('id', $candidates->pluck('event_id'))->get();
        $groups = [];
        foreach ($events as $event) {
            // The publication projector applies hidden days and first-match-only rules.
            // Bound its input before using its canonical event projection.
            if (DB::table('published_schedule_assignments')->where('event_id', $event->id)->count() > self::PUBLICATION_LIMIT) {
                $result['limited'] = true;
                continue;
            }
            $rows = app(SchedulePublicationService::class)->publishedRows($event, includeParticipants: false)
                ->filter(fn ($row) => $row['scheduled_at'] >= $start->toDateTimeString()
                    && $row['scheduled_at'] < $end->toDateTimeString())->keyBy('fixture_key');
            $ownRows = $rows->filter(fn ($row) => $candidates->contains(fn ($candidate) => (int) $candidate->event_id === (int) $event->id
                && $candidate->fixture_kind === $row['fixture_kind'] && (int) $candidate->fixture_id === (int) $row['fixture_id']));
            // Count courts actually present in today's public programme, not a venue's
            // physical/configured capacity or a speculative number of simultaneous matches.
            $scheduledCourtCounts = $rows->groupBy('venue_id')->map(fn ($venueRows) => $venueRows->pluck('court')
                ->map(fn ($label) => trim((string) $label))->filter(fn ($label) => $label !== '')->uniqueStrict()->count());
            $workingAll = $this->workingQueues($event, $ownRows->pluck('venue_id')->unique(), $start, $end);
            if ($workingAll === null) $result['limited'] = true;
            $markedAll = $workingAll === null ? collect() : $this->markedOnCourt($workingAll, $start);
            // Completed walkovers can release their working booking while their published
            // snapshot remains. Classify those bounded public rows once, independently of slots.
            $publishedFixtures = $workingAll?->keyBy(fn ($fixture) => $this->key($fixture)) ?? collect();
            $missingPublished = $rows->whereIn('venue_id', $ownRows->pluck('venue_id')->unique())
                ->reject(fn ($row) => $publishedFixtures->has($row['fixture_key']));
            if ($missingPublished->isNotEmpty()) {
                $missingFixtures = $this->fixtures($missingPublished->where('fixture_kind', 'individual')->pluck('fixture_id'),
                    $missingPublished->where('fixture_kind', 'team')->pluck('fixture_id'), $event);
                app(ScoringMatchPresentation::class)->prepare($missingFixtures);
                foreach ($missingFixtures as $fixture) $publishedFixtures->put($this->key($fixture), $fixture);
            }
            $closedKeys = $publishedFixtures->filter(function ($fixture) use ($rows) {
                $row = $rows->get($this->key($fixture));
                return $row && (int) $fixture->draw_id === (int) $row['draw_id'] && $this->closed($fixture);
            })->keys()->flip();
            foreach ($ownRows->groupBy('venue_id', preserveKeys: true) as $venueId => $venueRows) {
                $working = $workingAll?->filter(fn ($match) => (int) ($match instanceof Fixture ? $match->orderOfPlay?->venue_id : $match->venue_id) === (int) $venueId)->values();
                // Targets moved privately to another venue/day still display their public slot,
                // but cannot receive a queue estimate or on-court call.
                $targets = $publishedFixtures->filter(fn ($fixture) => $venueRows->has($this->key($fixture)));
                $team = app(TeamFixtureLineupPresenter::class)->eligiblePublicLineups($targets->filter(fn ($fixture) => $fixture instanceof TeamFixture));
                $targetMap = $targets->keyBy(fn ($fixture) => $this->key($fixture));
                $aligned = $working !== null && $this->aligned($working, $rows, $venueRows, $closedKeys);
                $marked = $markedAll->filter(fn ($match) => (int) ($match instanceof Fixture ? $match->orderOfPlay?->venue_id : $match->venue_id) === (int) $venueId);
                $tracking = $aligned && $marked->isNotEmpty();
                $waiting = $working?->filter(fn ($fixture) => app(VenueQueueState::class)->waiting($fixture))->values() ?? collect();
                foreach ($players as $player) {
                    app(TeamFixtureLineupPresenter::class)->prepare($team, publicDraw: true, selectedPlayerId: (int) $player->id);
                    foreach ($venueRows as $row) {
                        $fixture = $targetMap->get($row['fixture_key']);
                        if (!$fixture || !$this->assigned($fixture, (int) $player->id, $team)) continue;
                        $resolved = $this->closed($fixture);
                        if ($fixture->scoring_no_match_required) continue;
                        $knownPair = $fixture instanceof Fixture ? (bool) ($fixture->registration1_id && $fixture->registration2_id)
                            : collect(['home', 'away'])->every(fn ($side) => collect($fixture->lineup_display[$side]['players'] ?? [])
                                ->contains(fn ($entry) => !empty($entry['name']) && $entry['name'] !== 'TBD'));
                        $onCourt = !$resolved && $knownPair && $aligned && $marked->has($row['fixture_key']);
                        $position = $waiting->search(fn ($waitingMatch) => $this->key($waitingMatch) === $row['fixture_key']);
                        $ahead = !$resolved && !$onCourt && !$fixture->scoring_blocked && $tracking && $position !== false ? $position : null;
                        $courtCount = (int) ($scheduledCourtCounts[$venueId] ?? 0);
                        $estimatedWithin = !$resolved && !$onCourt && $knownPair && !$fixture->scoring_blocked && $aligned && !$tracking
                            && $position !== false && $courtCount > 0 ? (intdiv($position, $courtCount) + 1) * $courtCount : null;
                        $status = $resolved ? 'completed' : ($onCourt ? 'on_court' : ($ahead === 0 ? 'next' : ($ahead !== null ? 'waiting' : 'scheduled')));
                        if ($estimatedWithin !== null) $status = 'estimated';
                        $label = match ($status) {
                            'completed' => 'Completed', 'on_court' => 'On court', 'next' => 'Ready to play',
                            'waiting' => $ahead.' '.($ahead === 1 ? 'match' : 'matches').' until you’re on',
                            'estimated' => $estimatedWithin === 1 ? 'Estimated: next match to go on'
                                : ($position < $courtCount ? 'Estimated: among the next ' : 'Estimated: within the next ').$estimatedWithin.' matches to go on',
                            default => $fixture->scoring_blocked || ($fixture instanceof Fixture && (!$fixture->registration1_id || !$fixture->registration2_id))
                                ? 'Waiting for opponent' : 'Scheduled · live queue unavailable',
                        };
                        $participants = $fixture instanceof Fixture
                            ? [$fixture->registration1?->displayName() ?: 'Opponent to be confirmed', $fixture->registration2?->displayName() ?: 'Opponent to be confirmed']
                            : collect(['home', 'away'])->map(fn ($side) => collect($fixture->lineup_display[$side]['players'] ?? [])->pluck('name')->join(' / '))->all();
                        $url = $this->publicDrawUrl($fixture);
                        $groups[$player->id] ??= ['id' => (int) $player->id, 'name' => $player->full_name, 'matches' => []];
                        $groups[$player->id]['matches'][] = ['key' => $row['fixture_key'], 'fixture_id' => (int) $fixture->id,
                            'event' => $event->name, 'draw' => $fixture->draw->drawName, 'participants' => $participants,
                            'scheduled_at' => $row['scheduled_at'], 'time' => CarbonImmutable::parse($row['scheduled_at'])->format('H:i'),
                            'venue' => $row['venue_name'] ?: 'Venue to be confirmed', 'url' => $url,
                            'status' => $status, 'status_label' => $label, 'ahead' => $ahead,
                            'score' => $resolved ? $this->completedScore($fixture) : null,
                            'outcome' => $resolved ? $this->completedOutcome($fixture, (int) $player->id) : null,
                            'estimate' => $estimatedWithin === null ? null : ['scheduled_courts' => $courtCount, 'within_matches' => $estimatedWithin],
                            'status_detail' => $estimatedWithin === null ? null : 'Based on today’s '.$courtCount.' scheduled '.($courtCount === 1 ? 'court' : 'courts').'.',
                            // Once per match/day, even if stopped and restarted or corrected.
                            'alert_token' => $onCourt ? $start->toDateString().':'.$event->id.':'.$row['fixture_key'].':'.$player->id : null];
                    }
                }
            }
        }
        foreach ($groups as &$group) $group['matches'] = collect($group['matches'])->sortBy('scheduled_at')->values()->all();
        unset($group);
        $result['players'] = array_values($groups);
        return $result;
    }

    private function fixtures(Collection $individualIds, Collection $teamIds, Event $event): Collection
    {
        $individual = Fixture::query()->with(['draw.settings', 'draw.categoryEvent', 'draw.flexibleMonrad', 'orderOfPlay.venue', 'fixtureResults',
            'registration1.players', 'registration2.players', 'registration1.categoryEventRegistrations.categoryEvent',
            'registration2.categoryEventRegistrations.categoryEvent'])->whereIn('id', $individualIds)
            ->whereHas('draw', fn ($query) => $query->where('event_id', $event->id))->get();
        $team = TeamFixture::query()->with(['draw.settings', 'draw.categoryEvent', 'teamTie.homeTeam.category', 'teamTie.awayTeam.category',
            'fixtureResults', 'venue', 'team1', 'team2'])->whereIn('id', $teamIds)
            ->whereHas('draw', fn ($query) => $query->where('event_id', $event->id))->get();
        return $individual->concat($team);
    }

    private function publicDrawUrl(Fixture|TeamFixture $fixture): string
    {
        if ($fixture instanceof TeamFixture) return route('frontend.fixtures.draw', $fixture->draw_id);
        $draw = $fixture->draw;
        $route = $draw->usesFlexibleMonrad() ? 'public.flexible-monrad.show'
            : (in_array($draw->settings?->workflow, ['round_robin', 'round_robin_playoffs', 'round_robin_round_robin', 'playoffs'], true)
                ? 'public.roundrobin.show' : 'frontend.showDraw');
        return route($route, $draw->id).'#fixture-'.$fixture->id;
    }

    private function workingQueues(Event $event, Collection $venueIds, CarbonImmutable $start, CarbonImmutable $end): ?Collection
    {
        $individual = Fixture::query()->whereHas('draw', fn ($query) => $query->where('event_id', $event->id))
            ->whereHas('orderOfPlay', fn ($query) => $query->whereIn('venue_id', $venueIds)
                ->where('time', '>=', $start->toDateTimeString())->where('time', '<', $end->toDateTimeString()))
            ->limit(self::VENUE_LIMIT + 1)->pluck('id');
        $team = TeamFixture::query()->whereHas('draw', fn ($query) => $query->where('event_id', $event->id))
            ->whereIn('venue_id', $venueIds)->where('scheduled_at', '>=', $start->toDateTimeString())
            ->where('scheduled_at', '<', $end->toDateTimeString())->limit(self::VENUE_LIMIT + 1)->pluck('id');
        if ($individual->count() + $team->count() > self::VENUE_LIMIT) return null;
        $matches = $this->fixtures($individual, $team, $event);
        app(ScoringMatchPresentation::class)->prepare($matches);
        return $matches->sort(fn ($left, $right) => app(VenueMatchOrder::class)->compare($left, $right))->values();
    }

    private function assigned(Fixture|TeamFixture $fixture, int $playerId, Collection $publicTeams): bool
    {
        if ((int) $fixture->draw->categoryEvent?->event_id !== (int) $fixture->draw->event_id) return false;
        if ($fixture instanceof TeamFixture) {
            return $publicTeams->contains('id', $fixture->id)
                && (($fixture->lineup_display['home']['selected_player_assigned'] ?? false)
                    || ($fixture->lineup_display['away']['selected_player_assigned'] ?? false));
        }
        if (!$this->validIndividualParticipants($fixture)) return false;
        foreach ([$fixture->registration1, $fixture->registration2] as $registration) {
            if (!$registration || !$registration->players->contains('id', $playerId)) continue;
            return $registration->categoryEventRegistrations->contains(fn ($entry) => !$entry->withdrawn_at
                && !in_array($entry->status, ['pending_checkout', 'withdrawn', 'withdrawn_pending_refund', 'withdrawn_refunded'], true)
                && (int) $entry->category_event_id === (int) $fixture->draw->category_event_id
                && (int) $entry->categoryEvent?->event_id === (int) $fixture->draw->event_id);
        }
        return false;
    }

    private function validIndividualParticipants(Fixture $fixture): bool
    {
        if ($fixture->registration1_id && (int) $fixture->registration1_id === (int) $fixture->registration2_id) return false;
        foreach ([$fixture->registration1_id => $fixture->registration1, $fixture->registration2_id => $fixture->registration2] as $id => $registration) {
            if (!$id) continue;
            if (!$registration || !$registration->categoryEventRegistrations->contains(fn ($entry) => !$entry->withdrawn_at
                && !in_array($entry->status, ['pending_checkout', 'withdrawn', 'withdrawn_pending_refund', 'withdrawn_refunded'], true)
                && (int) $entry->category_event_id === (int) $fixture->draw->category_event_id
                && (int) $entry->categoryEvent?->event_id === (int) $fixture->draw->event_id)) return false;
        }
        return true;
    }

    private function aligned(Collection $working, Collection $published, Collection $targets, Collection $closedKeys): bool
    {
        $relevant = $working->filter(fn ($match) => !$this->closed($match) && !$match->scoring_no_match_required);
        foreach ($relevant as $match) {
            $row = $published->get($this->key($match));
            if (!$row || !$this->sameSlot($match, $row) || ($match instanceof Fixture && !$this->validIndividualParticipants($match))) return false;
        }
        foreach ($targets as $row) {
            if ($closedKeys->has($row['fixture_key'])) continue;
            $target = $working->first(fn ($match) => $this->key($match) === $row['fixture_key']);
            if (!$target || !$this->sameSlot($target, $row)) return false;
        }
        // Public matches moved privately out of this venue must not disappear from the count.
        $venue = (int) $targets->first()['venue_id'];
        foreach ($published->where('venue_id', $venue) as $row) {
            if ($closedKeys->has($row['fixture_key'])) continue;
            if (!$working->contains(fn ($match) => $this->key($match) === $row['fixture_key'])) return false;
        }
        return true;
    }

    private function closed(Fixture|TeamFixture $fixture): bool
    {
        if ((int) $fixture->match_status === FixtureState::STATUS_PARTIAL || $fixture->scoring_blocked || !$fixture->scoring_resolved) return false;
        if ($fixture->scoring_no_match_required || $fixture->scoring_automatic_walkover) return true;
        if ($fixture instanceof TeamFixture) return app(TeamRubberResultService::class)->outcome($fixture)['complete'];
        if ($fixture->isWalkover() || $fixture->isRetired() || $fixture->isRoundRobinVoided()) return true;
        $outcomes = app(IndividualMatchOutcomeService::class);
        return $outcomes->winner($fixture) !== null || $outcomes->isDraw($fixture);
    }

    private function sameSlot(Fixture|TeamFixture $match, array $row): bool
    {
        $team = $match instanceof TeamFixture;
        $slot = $team ? $match : $match->orderOfPlay;
        $time = $team ? $slot?->scheduled_at : $slot?->time;
        return (int) $match->draw_id === (int) $row['draw_id'] && (int) $slot?->venue_id === (int) $row['venue_id']
            && $time && CarbonImmutable::parse($time)->format('Y-m-d H:i:s') === $row['scheduled_at']
            && (string) ($team ? $slot?->court_label : $slot?->court) === (string) $row['court'];
    }

    private function completedScore(Fixture|TeamFixture $fixture): ?string
    {
        if ($fixture instanceof Fixture) {
            // Voided group matches are history, not valid played-result evidence.
            if ($fixture->isRoundRobinVoided()) return 'Void · withdrawn from group';
            if ($fixture->scoring_no_match_required || $fixture->scoring_automatic_walkover) {
                return $fixture->scoring_outcome_label ?: null;
            }
            // The canonical accessor preserves registration1/registration2 order,
            // including W/O and the retained set scores followed by RET.
            return $fixture->score;
        }
        if (!app(TeamRubberResultService::class)->outcome($fixture)['complete']) return null;
        // Same home/away order as the public fixture display and participants above.
        return $fixture->teamResults->sortBy('set_nr')->unique('set_nr')
            ->filter(fn ($set) => is_numeric($set->team1_score) && is_numeric($set->team2_score))
            ->map(fn ($set) => $set->team1_score.'-'.$set->team2_score)->implode(' ');
    }

    private function completedOutcome(Fixture|TeamFixture $fixture, int $playerId): ?string
    {
        if ($fixture instanceof TeamFixture) {
            $home = (bool) ($fixture->lineup_display['home']['selected_player_assigned'] ?? false);
            $away = (bool) ($fixture->lineup_display['away']['selected_player_assigned'] ?? false);
            if ($home === $away) return null;
            $result = app(TeamRubberResultService::class)->outcome($fixture);
            if (!$result['complete'] || !in_array($result['winner'], ['home', 'away'], true)) return null;
            return $result['winner'] === ($home ? 'home' : 'away') ? 'won' : 'lost';
        }
        if ($fixture->isRoundRobinVoided()) return 'void';
        $home = $fixture->registration1?->players->contains('id', $playerId) ?? false;
        $away = $fixture->registration2?->players->contains('id', $playerId) ?? false;
        if ($home === $away) return null;
        $outcomes = app(IndividualMatchOutcomeService::class);
        $winner = $outcomes->winner($fixture);
        if ($winner === null) return $outcomes->isDraw($fixture) ? 'draw' : null;
        if (!in_array((int) $winner, [(int) $fixture->registration1_id, (int) $fixture->registration2_id], true)) return null;
        return (int) $winner === (int) ($home ? $fixture->registration1_id : $fixture->registration2_id) ? 'won' : 'lost';
    }

    private function markedOnCourt(Collection $matches, CarbonImmutable $start): Collection
    {
        $active = $matches->filter(fn ($match) => (int) $match->match_status === FixtureState::STATUS_PARTIAL
            && !$this->closed($match) && !$match->scoring_no_match_required && !$match->scoring_blocked);
        if ($active->isEmpty()) return collect();
        // A partial score alone is not a convenor's explicit call to court.
        $audits = DrawAuditLog::query()->whereIn('draw_id', $active->pluck('draw_id')->unique())
            ->whereIn('fixture_id', $active->pluck('id'))->whereIn('action', ['match_started', 'match_stopped'])
            ->where('created_at', '>=', $start->toDateTimeString())->orderByDesc('id')->limit(self::VENUE_LIMIT * 4)->get();
        return $active->filter(function ($match) use ($audits) {
            $kind = $match instanceof TeamFixture ? 'team' : 'individual';
            $audit = $audits->first(fn ($audit) => (int) $audit->draw_id === (int) $match->draw_id
                && (int) $audit->fixture_id === (int) $match->id && ($audit->payload['fixture_type'] ?? null) === $kind);
            $venueId = $match instanceof Fixture ? $match->orderOfPlay?->venue_id : $match->venue_id;
            return $audit?->action === 'match_started' && (int) ($audit->payload['venue_id'] ?? 0) === (int) $venueId;
        })->keyBy(fn ($match) => $this->key($match));
    }

    private function key(Fixture|TeamFixture $fixture): string
    {
        return ($fixture instanceof TeamFixture ? 'team:' : 'individual:').$fixture->id;
    }
}
