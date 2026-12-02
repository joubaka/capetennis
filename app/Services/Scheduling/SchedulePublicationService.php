<?php

namespace App\Services\Scheduling;

use App\Models\{Draw, DrawAuditLog, Event, Fixture, OrderOfPlay, TeamFixture, Venue};
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

final class SchedulePublicationService
{
    /** Labels derive exclusively from the same visible snapshots as public schedules. */
    public function publicDrawDayLabels(Event $event): Collection
    {
        if (! $event->exists) return collect();
        return $this->publishedRows($event, includeParticipants: false)->groupBy('draw_id')->map(function ($rows) {
            $dates = $rows->pluck('scheduled_at')->map(fn ($time) => Carbon::parse($time)->toDateString())->unique()->sort()->values();
            $weekdays = $dates->map(fn ($date) => Carbon::parse($date)->format('l'));
            // Disambiguate repeated weekdays when a competition spans multiple weeks.
            return $dates->map(fn ($date) => Carbon::parse($date)->format($weekdays->unique()->count() === $weekdays->count() ? 'l' : 'l j M'))->join(', ');
        });
    }

    public function workingRows(Event $event): Collection
    {
        $draws = $event->draws()->get()->keyBy('id');
        $individual = Fixture::with(['orderOfPlay.venue', 'registration1.players', 'registration2.players'])
            ->whereIn('draw_id', $draws->keys())->whereHas('orderOfPlay', fn ($q) => $q->whereNotNull('time'))->get();
        $team = TeamFixture::with(['venue', 'teamTie', 'team1', 'team2'])->whereIn('draw_id', $draws->keys())
            ->whereNotNull('scheduled_at')->get();
        foreach ($individual->concat($team) as $fixture) $fixture->setRelation('draw', $draws[$fixture->draw_id]);
        return $individual->concat($team)->sort(fn ($left, $right) => app(VenueMatchOrder::class)->compare($left, $right))->map(function ($fixture) use ($draws, $event) {
            $team = $fixture instanceof TeamFixture;
            $slot = $team ? $fixture : $fixture->orderOfPlay;
            $time = $team ? $slot->scheduled_at : $slot->time;
            return ['event_id' => (int) $event->id, 'fixture_kind' => $team ? 'team' : 'individual',
                'fixture_id' => (int) $fixture->id, 'fixture_key' => ($team ? 'team:' : 'individual:').$fixture->id,
                'draw_id' => (int) $fixture->draw_id, 'draw_name' => $draws[$fixture->draw_id]->drawName,
                'round_nr' => $team ? $fixture->round_nr : null, 'tie_nr' => $team ? $fixture->tie_nr : null,
                'rubber_sequence' => $team ? $fixture->rubber_sequence : null, 'match_nr' => $fixture->match_nr,
                'rank' => $team ? app(TeamFixtureOrder::class)->rank($fixture) : null,
                'scheduled_at' => Carbon::parse($time)->format('Y-m-d H:i:s'), 'venue_id' => (int) $slot->venue_id,
                'venue_name' => $slot->venue?->name ?? 'Venue unassigned',
                'court' => (string) ($team ? $slot->court_label : $slot->court),
                'duration' => (int) (($team ? $slot->duration_min : $slot->duration_minutes) ?: ($team ? 120 : 75)),
                'participants' => $team ? [$fixture->teamTie?->home_side_name ?: $fixture->team1->map(fn ($p) => trim($p->name.' '.$p->surname))->join(' / '), $fixture->teamTie?->away_side_name ?: $fixture->team2->map(fn ($p) => trim($p->name.' '.$p->surname))->join(' / ')]
                    : [($fixture->registration1?->players?->map(fn ($p) => trim($p->name.' '.$p->surname))->join(' / ') ?: app(\App\Services\Scoring\FixtureParticipantLabels::class)->groupPositionLabel($fixture, 1)), ($fixture->registration2?->players?->map(fn ($p) => trim($p->name.' '.$p->surname))->join(' / ') ?: app(\App\Services\Scoring\FixtureParticipantLabels::class)->groupPositionLabel($fixture, 2))]];
        })->values();
    }

    /** Snapshot timing; optional names always come from current event records. */
    public function publishedRows(Event $event, bool $includeParticipants = true, ?int $drawId = null): Collection
    {
        return $this->visibleRows($event, $includeParticipants, drawId: $drawId);
    }

    /** Project the scoped publication in memory; never change public snapshots or flags. */
    public function previewAfterPublishingRows(Event $event, array $scope): Collection
    {
        $inScope = fn ($row) => (empty($scope['date']) || $scope['date'] === 'all' || substr($row['scheduled_at'], 0, 10) === $scope['date'])
            && (empty($scope['venue_id']) || (int) $row['venue_id'] === (int) $scope['venue_id'])
            && (empty($scope['draw_id']) || (int) $row['draw_id'] === (int) $scope['draw_id']);
        $working = $this->workingRows($event)->filter($inScope)->keyBy('fixture_key');
        $existing = $this->publishedAssignments($event);
        $affectedDrawIds = $working->pluck('draw_id')->concat($existing->filter($inScope)->pluck('draw_id'))->unique();
        $snapshots = $existing->reject($inScope)
            ->reject(fn ($row) => $working->has($row['fixture_key']))->concat($working)
            ->map(fn ($row) => (object) array_intersect_key($row, array_flip([
                'event_id', 'fixture_kind', 'fixture_id', 'draw_id', 'scheduled_at', 'venue_id', 'court', 'duration',
            ])))->values();

        return $this->visibleRows($event, true, $snapshots, $affectedDrawIds);
    }

    private function visibleRows(Event $event, bool $includeParticipants, ?Collection $projectedSnapshots = null, ?Collection $affectedDrawIds = null, ?int $drawId = null): Collection
    {
        if (! app(\App\Services\PublicTournamentVisibility::class)->eventIsVisible($event)) return collect();
        // Metadata-only reads must never replace the default participant cache.
        $cacheKey = 'published_schedule_rows_'.$event->id.($includeParticipants ? '' : '_timing');
        if ($drawId !== null) $cacheKey .= '_draw_'.$drawId;
        if ($projectedSnapshots === null && request()->attributes->has($cacheKey)) return request()->attributes->get($cacheKey);
        $draws = $event->draws()->with('settings')->where('published', true)
            ->when($drawId !== null, fn ($query) => $query->whereKey($drawId))
            ->where(fn ($query) => $query->where('oop_published', true)
                ->when($affectedDrawIds !== null, fn ($query) => $query->orWhereIn('id', $affectedDrawIds)))->get()->keyBy('id');
        $snapshots = $projectedSnapshots?->whereIn('draw_id', $draws->keys())
            ?? DB::table('published_schedule_assignments')->where('event_id', $event->id)->whereIn('draw_id', $draws->keys())->get();
        $individualIds = $snapshots->where('fixture_kind', 'individual')->pluck('fixture_id');
        $teamIds = $snapshots->where('fixture_kind', 'team')->pluck('fixture_id');
        $firstMatchDrawIds = $draws->filter(fn ($draw) => $draw->settings?->showsFirstMatchOnly())->keys();
        $individual = Fixture::query()
            ->when($includeParticipants, fn ($query) => $query->with(['registration1.players', 'registration2.players']))
            ->when($firstMatchDrawIds->isNotEmpty(), fn ($query) => $query->withExists([
                'fixtureResults' => fn ($results) => $results->whereIn('fixtures.draw_id', $firstMatchDrawIds),
            ]))
            ->whereIn('draw_id', $draws->keys())->whereIn('id', $individualIds)->get()->keyBy('id');
        $team = TeamFixture::without($includeParticipants ? ['draw'] : ['draw', 'teamResults', 'fixturePlayers'])
            ->with($includeParticipants ? ['fixtureResults', 'teamTie', 'team1', 'team2'] : [])->publicDrawFixtures()
            ->whereIn('draw_id', $draws->keys())->whereIn('id', $teamIds)->get()->keyBy('id');
        foreach ($individual->concat($team) as $fixture) $fixture->setRelation('draw', $draws->get($fixture->draw_id));
        if ($includeParticipants) app(\App\Services\TeamFixtureLineupPresenter::class)->prepare($team, publicDraw: true);
        $venues = Venue::whereIn('id', $snapshots->pluck('venue_id'))->get()->keyBy('id');
        $venueOrder = app(VenueMatchOrder::class);
        $rows = $snapshots->map(function ($row) use ($individual, $team, $draws, $venues, $includeParticipants) {
            $fixture = ($row->fixture_kind === 'team' ? $team : $individual)->get($row->fixture_id);
            if (! $fixture || (int) $fixture->draw_id !== (int) $row->draw_id) return null;
            $fixture->setRelation('draw', $draws[$row->draw_id]);
            if ($fixture instanceof Fixture && \App\Services\Draw\InterproRoundRobinFormat::noMatchRequired($fixture)) return null;
            if ($fixture instanceof Fixture && \App\Services\Draw\PositionChallengeService::skipped($fixture)) return null;
            if ($fixture instanceof Fixture && \App\Services\Draw\PositionChallengeService::blocked($fixture)) return null;
            if ($fixture instanceof TeamFixture) {
                $fixture->setAttribute('scheduled_at', $row->scheduled_at);
                $fixture->setAttribute('court_label', $row->court);
                $fixture->setRelation('venue', $venues->get($row->venue_id));
            } else {
                $slot = new OrderOfPlay(['time' => $row->scheduled_at, 'court' => $row->court, 'venue_id' => $row->venue_id,
                    'duration_minutes' => $row->duration]);
                $slot->setRelation('venue', $venues->get($row->venue_id));
                $fixture->setRelation('orderOfPlay', $slot);
            }
            return (array) $row + ['fixture_key' => $row->fixture_kind.':'.$row->fixture_id,
                'draw_name' => $draws[$row->draw_id]->drawName, 'venue_name' => $venues->get($row->venue_id)?->name,
                'round_nr' => $fixture instanceof TeamFixture ? $fixture->round_nr : null,
                'tie_nr' => $fixture instanceof TeamFixture ? $fixture->tie_nr : null,
                'rubber_sequence' => $fixture instanceof TeamFixture ? $fixture->rubber_sequence : null, 'match_nr' => $fixture->match_nr,
                'rank' => $fixture instanceof TeamFixture ? app(TeamFixtureOrder::class)->rank($fixture) : null,
                '_fixture' => $fixture] + ($includeParticipants ? ['participants' => $row->fixture_kind === 'team'
                    ? ($fixture->teamTie
                        ? [$fixture->tie_display['home'], $fixture->tie_display['away']]
                        : [$fixture->team1->map(fn ($p) => trim($p->name.' '.$p->surname))->join(' / '), $fixture->team2->map(fn ($p) => trim($p->name.' '.$p->surname))->join(' / ')])
                    : [($fixture->registration1?->players?->map(fn ($p) => trim($p->name.' '.$p->surname))->join(' / ') ?: app(\App\Services\Scoring\FixtureParticipantLabels::class)->groupPositionLabel($fixture, 1)), ($fixture->registration2?->players?->map(fn ($p) => trim($p->name.' '.$p->surname))->join(' / ') ?: app(\App\Services\Scoring\FixtureParticipantLabels::class)->groupPositionLabel($fixture, 2))]] : []);
        })->filter()->sort(fn ($left, $right) => $venueOrder->compare($left['_fixture'], $right['_fixture']))->values();
        if ($firstMatchDrawIds->isNotEmpty()) {
            // Keep the original venue order while applying each draw's visibility rule.
            $rows = $rows->groupBy('draw_id', preserveKeys: true)->map(function ($rows, $drawId) use ($draws) {
                if (! $draws[$drawId]->settings?->showsFirstMatchOnly()) return $rows;
                $seen = [];
                $visible = [];
                $rr = in_array($draws[$drawId]->settings?->workflow, ['round_robin', 'round_robin_playoffs', 'round_robin_round_robin'], true)
                    || $rows->contains(fn ($row) => $row['fixture_kind'] === 'individual' && (strtoupper((string) $row['_fixture']->stage) === 'RR' || $row['_fixture']->draw_group_id !== null));
                foreach ($rows as $position => $row) {
                    $fixture = $row['_fixture'];
                    if ($row['fixture_kind'] === 'team') { $visible[$position] = $row; continue; }
                    if ($fixture->fixture_results_exists) continue;
                    $ids = array_values(array_filter([(int) $fixture->registration1_id, (int) $fixture->registration2_id]));
                    $unseen = array_filter($ids, fn ($id) => ! isset($seen[$id]));
                    if ($ids && ($rr ? (bool) $unseen : count($unseen) === count($ids))) $visible[$position] = $row;
                    foreach ($ids as $id) $seen[$id] = true;
                }
                return $visible;
            })->collapseWithKeys()->sortKeys();
        }
        $publicRows = $rows->map(fn ($row) => array_diff_key($row, ['_fixture' => true]))->values();
        if ($projectedSnapshots === null) request()->attributes->set($cacheKey, $publicRows);
        return $publicRows;
    }

    public function projectFixtures(Collection $fixtures, ?Collection $scheduleRows = null): Collection
    {
        if ($scheduleRows === null) {
            $events = $fixtures->map(fn ($fixture) => $fixture->draw?->event_id ?? $fixture->draws?->event_id)->filter()->unique();
            $scheduleRows = $events->flatMap(fn ($id) => $this->publishedRows(Event::findOrFail($id), includeParticipants: false));
        }
        $rows = $scheduleRows->keyBy('fixture_key');
        $venues = Venue::whereIn('id', $rows->pluck('venue_id')->filter()->unique())->get()->keyBy('id');
        foreach ($fixtures as $fixture) {
            $team = $fixture instanceof TeamFixture;
            $row = $rows->get(($team ? 'team:' : 'individual:').$fixture->id);
            $venue = $row ? $venues->get($row['venue_id']) : null;
            $fixture->setAttribute('scheduled', $row ? 1 : 0);
            if ($team) $fixture->setAttribute('clash_flag', false);
            if ($team) {
                $fixture->setAttribute('scheduled_at', $row['scheduled_at'] ?? null);
                $fixture->setAttribute('venue_id', $row['venue_id'] ?? null);
                $fixture->setAttribute('court_label', $row['court'] ?? null);
                $fixture->setAttribute('duration_min', $row['duration'] ?? null);
                $fixture->setRelation('venue', $venue);
            } else {
                $slot = $row ? new OrderOfPlay(['fixture_id' => $fixture->id, 'draw_id' => $fixture->draw_id,
                    'time' => $row['scheduled_at'], 'venue_id' => $row['venue_id'], 'court' => $row['court'], 'duration_minutes' => $row['duration']]) : null;
                $slot?->setRelation('venue', $venue);
                foreach (['orderOfPlay', 'schedule', 'oop'] as $relation) $fixture->setRelation($relation, $slot);
                $fixture->setAttribute('scheduled_at', $row['scheduled_at'] ?? null);
                $fixture->setAttribute('venue_id', $row['venue_id'] ?? null);
                $fixture->setRelation('venue', $venue);
            }
        }
        return $fixtures;
    }

    public function publishedAssignments(Event $event): Collection
    {
        return DB::table('published_schedule_assignments')->where('event_id', $event->id)->get()
            ->map(fn ($row) => (array) $row + ['fixture_key' => $row->fixture_kind.':'.$row->fixture_id]);
    }

    public function revision(Event $event): string
    {
        return hash('sha256', json_encode([$this->workingRows($event)->map(fn ($row) => array_diff_key($row, ['participants' => true, 'venue_name' => true, 'draw_name' => true]))->all(),
            DB::table('published_schedule_assignments')->where('event_id', $event->id)->orderBy('fixture_kind')->orderBy('fixture_id')->get()->all()]));
    }

    public function publish(Event $event, array $scope): int
    {
        return $this->mutate($event, $scope, false);
    }

    public function hide(Event $event, array $scope): int
    {
        return $this->mutate($event, $scope, true);
    }

    public function hideFixturesForCourtCorrection(Event $event, array $fixtureKeys): int
    {
        return $this->mutate($event, ['fixture_keys' => $fixtureKeys], true);
    }

    private function mutate(Event $event, array $scope, bool $hide): int
    {
        return DB::transaction(function () use ($event, $scope, $hide) {
            Venue::orderBy('id')->limit(1)->lockForUpdate()->get();
            DB::table('events')->where('id', $event->id)->lockForUpdate()->get();
            if (isset($scope['revision']) && ! hash_equals($this->revision($event), $scope['revision'])) throw new \InvalidArgumentException('The saved or public schedule changed. Refresh the calendar before publishing.');
            $drawId = isset($scope['draw_id']) ? (int) $scope['draw_id'] : null;
            if ($drawId && ! $event->draws()->whereKey($drawId)->exists()) throw new \InvalidArgumentException('The draw does not belong to this event.');
            $working = $this->workingRows($event)->filter(fn ($row) => (! $drawId || $row['draw_id'] === $drawId)
                && (empty($scope['date']) || substr($row['scheduled_at'], 0, 10) === $scope['date'])
                && (empty($scope['venue_id']) || $row['venue_id'] === (int) $scope['venue_id'])
                && (! isset($scope['fixture_keys']) || in_array($row['fixture_kind'].':'.$row['fixture_id'], $scope['fixture_keys'], true)))->values();
            if (!$hide && $event->draws()->whereIn('id', $working->pluck('draw_id')->when($drawId, fn ($ids) => $ids->push($drawId)))->get()->contains(fn ($draw) => $draw->isPlacementDraft())) {
                throw new \InvalidArgumentException('This is a proposed playoff schedule. Confirm qualified teams before publishing it.');
            }
            if (!$hide && TeamFixture::whereIn('id', $working->where('fixture_kind', 'team')->pluck('fixture_id'))->where('clash_flag', true)
                ->whereHas('draw', fn ($q) => $q->where('team_draw_selection->competition->phase', 'playoff'))->exists()) throw new \InvalidArgumentException('Review the retained playoff schedule conflicts before publishing these times.');
            $old = DB::table('published_schedule_assignments')->where('event_id', $event->id)
                ->when($drawId, fn ($q) => $q->where('draw_id', $drawId))
                ->when(! empty($scope['date']), fn ($q) => $q->whereDate('scheduled_at', $scope['date']))
                ->when(! empty($scope['venue_id']), fn ($q) => $q->where('venue_id', $scope['venue_id']));
            if (isset($scope['fixture_keys'])) $old->where(function ($query) use ($scope) {
                $query->whereRaw('1 = 0');
                foreach (['individual', 'team'] as $kind) {
                    $ids = collect($scope['fixture_keys'])->filter(fn ($key) => str_starts_with($key, $kind.':'))
                        ->map(fn ($key) => (int) substr($key, strlen($kind) + 1))->all();
                    $query->orWhere(fn ($row) => $row->where('fixture_kind', $kind)->whereIn('fixture_id', $ids));
                }
            });
            $before = $this->publishedAssignments($event);
            $notificationDraws = $working->pluck('draw_id')->concat((clone $old)->pluck('draw_id'))->when($drawId, fn ($ids) => $ids->push($drawId))->unique();
            foreach (Draw::whereIn('id', $notificationDraws)->get() as $notificationDraw) {
                app(\App\Services\PlusPublicationNotificationService::class)->record($notificationDraw, baseline: true);
            }
            $oldDrawIds = (clone $old)->pluck('draw_id'); $removed = $old->delete();
            if (! $hide) foreach ($working as $row) DB::table('published_schedule_assignments')->updateOrInsert([
                'event_id' => $event->id, 'fixture_kind' => $row['fixture_kind'], 'fixture_id' => $row['fixture_id'],
            ], array_intersect_key($row, array_flip(['draw_id', 'scheduled_at', 'venue_id', 'court', 'duration']))
                + ['published_at' => now(), 'published_by' => auth()->id(), 'created_at' => now(), 'updated_at' => now()]);
            $affected = $working->pluck('draw_id')->concat($oldDrawIds)->when($drawId, fn ($ids) => $ids->push($drawId))->unique();
            foreach ($affected as $id) {
                request()->attributes->remove('draw_schedule_exists_'.$event->id.'_'.$id);
                DB::table('schedule_publication_baselines')->insertOrIgnore(['draw_id' => $id, 'captured_at' => now()]);
                Draw::whereKey($id)->update(['oop_published' => DB::table('published_schedule_assignments')->where('draw_id', $id)->exists()]);
                DrawAuditLog::record((int) $id, $hide ? 'schedule_scope_hidden' : 'schedule_scope_published', null,
                    ['scope' => array_diff_key($scope, ['revision' => true]), 'count' => $hide ? $removed : $working->count(),
                        'before' => $before->where('draw_id', $id)->map(fn ($row) => array_intersect_key($row, array_flip(['fixture_kind','fixture_id','scheduled_at','venue_id','court','duration'])))->values()->all(),
                        'after' => $this->publishedAssignments($event)->where('draw_id', $id)->map(fn ($row) => array_intersect_key($row, array_flip(['fixture_kind','fixture_id','scheduled_at','venue_id','court','duration'])))->values()->all()]);
            }
            request()->attributes->remove('published_schedule_rows_'.$event->id);
            request()->attributes->remove('published_schedule_rows_'.$event->id.'_timing');
            foreach (Draw::whereIn('id', $notificationDraws)->get() as $notificationDraw) {
                app(\App\Services\PlusPublicationNotificationService::class)->record($notificationDraw);
            }
            return $hide ? $removed : $working->count();
        });
    }
}
