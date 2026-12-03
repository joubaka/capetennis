<?php

namespace App\Domain\Draws\Services;

use App\Models\{Draw, Fixture, FlexibleMonradDraw, OrderOfPlay, TeamFixture, Event};
use App\Services\Draw\FlexibleMonradService;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

/** Court and participant reservations shared by the individual draw schedulers. */
final class ScheduleAvailability
{
    private array $slots = [];
    private array $courtSlots = [];
    private array $participantSlots = [];
    private array $historyVenues = [];
    private array $related = [];
    private ?Event $venueHistoryEvent = null;
    private ?Carbon $venueHistoryStart = null;
    private ?Carbon $venueHistoryEnd = null;

    public static function load(array $venues, array $registrations, array $excludeFixtures = [], ?Draw $draw = null,
        ?int $participantRest = null, array $excludeTeamFixtures = [], ?Event $venueHistoryEvent = null,
        ?Carbon $planningDate = null, ?Carbon $windowStart = null, ?Carbon $windowEnd = null): self
    {
        $calendar = new self();
        $calendar->venueHistoryEvent = $venueHistoryEvent;
        if ($venueHistoryEvent) {
            $fallback = $planningDate ?? Carbon::today();
            $calendar->venueHistoryStart = Carbon::parse($venueHistoryEvent->start_date ?: $fallback)->startOfDay();
            $calendar->venueHistoryEnd = Carbon::parse($venueHistoryEvent->end_date ?: ($venueHistoryEvent->start_date ?: $fallback))->endOfDay();
        }
        $registrations = array_values(array_unique(array_filter($registrations)));
        $profileIds = collect($registrations)->filter(fn ($id) => is_string($id) && str_starts_with($id, 'profile:'))
            ->map(fn ($id) => (int) substr($id, 8))->all();
        $registrationIds = array_values(array_filter($registrations, fn ($id) => is_numeric($id)));
        $players = DB::table('player_registrations')->whereIn('registration_id', $registrationIds)
            ->orWhereIn('player_id', $profileIds)->get();
        $memberships = DB::table('player_registrations')->whereIn('player_id', $players->pluck('player_id'))->get();
        foreach ($registrations as $id) {
            $playerIds = $players->where('registration_id', $id)->pluck('player_id')->all();
            $calendar->related[$id] = array_unique(array_merge([$id], array_map(fn ($playerId) => 'profile:'.$playerId, $playerIds), $memberships->whereIn('player_id', $playerIds)->pluck('registration_id')->all()));
        }
        foreach ($memberships->groupBy('registration_id') as $id => $rows) {
            $calendar->related[$id] = array_unique(array_merge($calendar->related[$id] ?? [$id],
                $rows->pluck('player_id')->map(fn ($playerId) => 'profile:'.$playerId)->all()));
        }
        $allIds = array_unique(array_merge($registrationIds, $memberships->pluck('registration_id')->all()));
        // Future Monrad fixtures can have no resolved participants yet. Reserve their possible entrants too.
        $monrads = $allIds ? FlexibleMonradDraw::whereNotNull('graph')->when($draw, fn ($q) => $q->where('draw_id', '!=', $draw->id))->where(function ($q) use ($allIds) {
            foreach ($allIds as $id) $q->orWhereJsonContains('graph->players', (int) $id);
        })->get() : collect();
        $possible = [];
        $participantGroups = [];
        foreach ($monrads as $record) {
            $matches = app(\App\Services\Scheduling\ScheduleGraphSnapshot::class)->matches(Draw::findOrFail($record->draw_id));
            foreach (self::participants($matches) as $key => $ids) {
                $fixtureId = $matches[$key]['id'];
                $possible[$fixtureId] = $ids;
                $participantGroups[$fixtureId] = 'flexible-draw-'.$record->draw_id;
            }
        }
        // A legacy finalist may still be TBD even though their qualifier identifies the possible players.
        $legacyDraws = $allIds ? Fixture::where(fn ($q) => $q->whereIn('registration1_id', $allIds)->orWhereIn('registration2_id', $allIds))
            ->whereIn('draw_id', Fixture::select('draw_id')->whereHas('orderOfPlay', fn ($q) => $q->whereNotNull('time')))
            ->whereNotIn('draw_id', FlexibleMonradDraw::select('draw_id')->whereNotNull('graph'))
            ->when($draw, fn ($q) => $q->where('draw_id', '!=', $draw->id))
            ->distinct()->pluck('draw_id') : collect();
        if ($legacyDraws->isNotEmpty()) {
            $legacyFixtures = Fixture::whereIn('draw_id', $legacyDraws)->get()->keyBy('id');
            $possible += self::legacyParticipants($legacyFixtures);
            foreach ($legacyFixtures as $fixture) $participantGroups[$fixture->id] = self::roundRobinPositionGroup($fixture);
            $interproDraws = Draw::whereIn('id', $legacyDraws)->whereHas('settings', fn ($query) => $query
                ->where('workflow', 'round_robin_playoffs')->where('preset_key', \App\Services\Draw\InterproRoundRobinFormat::PRESET))
                ->with('settings')->get();
            foreach ($interproDraws as $legacyDraw) {
                $drawFixtures = $legacyFixtures->where('draw_id', $legacyDraw->id);
                $group = \App\Services\Scheduling\InterproParticipantGroups::forDraw($legacyDraw, $drawFixtures);
                if ($group) foreach ($drawFixtures->where('stage', '!=', 'RR') as $fixture) $participantGroups[$fixture->id] = $group;
            }
        }
        $reservationDraws = $monrads->pluck('draw_id')->merge($legacyDraws);
        $bookings = OrderOfPlay::with('fixture.draw')->whereNotIn('fixture_id', $excludeFixtures)->whereNotNull('time')
            ->when($windowEnd, fn ($query) => $query->where('time', '<', $windowEnd))
            ->where(function ($q) use ($venues, $allIds, $reservationDraws) {
                // Older trials bookings omit draw_id; the linked fixture owns the booking.
                $q->whereIn('venue_id', $venues)->orWhereHas('fixture', fn ($f) => $f->where(fn ($linked) =>
                    $linked->whereIn('draw_id', $reservationDraws)->orWhereIn('registration1_id', $allIds)->orWhereIn('registration2_id', $allIds)));
            })->orderBy('id')->get();
        $monrad = $draw?->usesFlexibleMonrad() ?? false;
        foreach ($bookings as $slot) {
            $startsAt = Carbon::parse($slot->time);
            $reservationMinutes = max($slot->occupiedMinutes(), (int) ($slot->duration_minutes ?: 75) + max(0, $participantRest ?? 0));
            if ($windowStart && $startsAt->copy()->addMinutes($reservationMinutes)->lte($windowStart)
                && (! $calendar->venueHistoryEvent || ! $calendar->historyEligible($slot->fixture?->draw?->event_id, $startsAt))) continue;
            $resolved = array_filter([$slot->fixture?->registration1_id, $slot->fixture?->registration2_id]);
            $sameDraw = $draw && (int) ($slot->fixture?->draw_id ?? $slot->draw_id) === $draw->id;
            // The local dependency checks separate winner and loser paths. Do not reserve
            // both sets of possible players against each other within that same draw.
            $participants = $sameDraw ? ($monrad ? [] : $resolved) : ($possible[$slot->fixture_id] ?? $resolved);
            $occupied = $slot->occupiedMinutes();
            $matchMinutes = (int) ($slot->duration_minutes ?: 75);
            $participantMinutes = $participantRest === null
                ? $occupied
                : $matchMinutes + max(0, $participantRest);
            // Match newly planned nodes' group: graph dependencies separate
            // sibling paths, while courts and participants in other draws remain reserved.
            $calendar->reserveWithRest((int) $slot->venue_id, (string) $slot->court, Carbon::parse($slot->time),
                $occupied, $participantMinutes, $participants, $participantGroups[$slot->fixture_id] ?? null,
                $calendar->historyEligible($slot->fixture?->draw?->event_id, Carbon::parse($slot->time)),
                $calendar->fixtureSource($slot->fixture, 'individual'));
        }
        $teamBookings = TeamFixture::withoutEagerLoads()->with(['draw', 'fixturePlayers.noProfile1', 'fixturePlayers.noProfile2'])
            ->whereNotNull('scheduled_at')->whereNotIn('id', $excludeTeamFixtures)
            ->when($windowEnd, fn ($query) => $query->where('scheduled_at', '<', $windowEnd))
            ->where(function ($query) use ($venues, $players, $registrations, $profileIds) {
                $draftIds = collect($registrations)->filter(fn ($id) => is_string($id) && str_starts_with($id, 'placement:'))
                    ->map(fn ($id) => (int) explode(':', $id)[1])->unique()->all();
                $query->whereIn('venue_id', $venues);
                if ($draftIds) $query->orWhereIn('draw_id', $draftIds);
                $query->orWhereHas('fixturePlayers', function ($slots) use ($players, $registrations, $profileIds) {
                    $profiles = array_unique(array_merge($profileIds, $players->pluck('player_id')->all()));
                    $noProfiles = collect($registrations)->filter(fn ($id) => is_string($id) && str_starts_with($id, 'no-profile:'))
                        ->map(fn ($id) => (int) substr($id, 11))->all();
                    $slots->whereIn('team1_id', $profiles)->orWhereIn('team2_id', $profiles)
                        ->orWhereIn('team1_no_profile_id', $noProfiles)->orWhereIn('team2_no_profile_id', $noProfiles)
                        ->orWhereHas('noProfile1', fn ($q) => $q->whereIn('player_profile', $profiles))
                        ->orWhereHas('noProfile2', fn ($q) => $q->whereIn('player_profile', $profiles));
                });
            })->orderBy('id')->get();
        foreach ($teamBookings as $fixture) {
            $minutes = (int) ($fixture->duration_min ?: 120);
            $startsAt = Carbon::parse($fixture->scheduled_at);
            $reservationMinutes = $minutes + max((int) ($fixture->gap_minutes ?? 0), max(0, $participantRest ?? (int) ($fixture->gap_minutes ?? 0)));
            if ($windowStart && $startsAt->copy()->addMinutes($reservationMinutes)->lte($windowStart)
                && (! $calendar->venueHistoryEvent || ! $calendar->historyEligible($fixture->draw?->event_id, $startsAt))) continue;
            $calendar->reserveWithRest((int) $fixture->venue_id, (string) $fixture->court_label,
                Carbon::parse($fixture->scheduled_at), $minutes + (int) ($fixture->gap_minutes ?? 0),
                $minutes + max(0, $participantRest ?? (int) ($fixture->gap_minutes ?? 0)),
                app(\App\Services\Scheduling\UnifiedTeamScheduleService::class)->participants($fixture), null,
                $calendar->historyEligible($fixture->draw?->event_id, Carbon::parse($fixture->scheduled_at)),
                $calendar->fixtureSource($fixture, 'team'));
        }
        return $calendar;
    }

    public function fingerprint(): string
    {
        return hash('sha256', json_encode(['slots' => $this->slots, 'identities' => $this->related,
            'venue_history' => ['event_id' => $this->venueHistoryEvent?->id,
                'start' => $this->venueHistoryStart?->toDateTimeString(), 'end' => $this->venueHistoryEnd?->toDateTimeString()]], JSON_THROW_ON_ERROR));
    }

    public static function legacyParticipants($fixtures): array
    {
        $groupIds = collect($fixtures)->flatMap(fn ($fixture) => [$fixture->registration1_source_group_id, $fixture->registration2_source_group_id])->filter()->unique();
        $groups = \App\Models\DrawGroup::with('groupRegistrations')->whereIn('id', $groupIds)->get()->keyBy('id');
        $possible = [];
        foreach ($fixtures as $fixture) {
            $sourceParticipants = [];
            foreach ([1, 2] as $slot) {
                if ($fixture->getAttribute("registration{$slot}_id")) continue;
                $group = $groups->get($fixture->getAttribute("registration{$slot}_source_group_id"));
                if ($group && ((int) $group->draw_id === (int) $fixture->draw_id
                    || \App\Services\Draw\QualificationDrawService::sourceFor($fixture, $slot))) {
                    $sourceParticipants = array_merge($sourceParticipants, $group->groupRegistrations->pluck('registration_id')->all());
                }
            }
            $possible[$fixture->id] = array_values(array_unique(array_filter(array_merge(
                [$fixture->registration1_id, $fixture->registration2_id], $sourceParticipants
            ))));
        }
        // Propagate to a fixed point so fixture ordering and malformed cycles cannot cause recursion failures.
        do {
            $changed = false;
            foreach ($fixtures as $fixture) {
                foreach (['parent_fixture_id' => true, 'loser_parent_fixture_id' => false] as $link => $winnerPath) {
                    $target = $fixtures[$fixture->$link] ?? null;
                    if (! $target || $target->draw_id !== $fixture->draw_id
                        || ($target->registration1_id && $target->registration2_id)) continue;
                    $ids = $possible[$fixture->id];
                    if ($fixture->winner_registration) {
                        $ids = $winnerPath ? [$fixture->winner_registration] : array_values(array_diff(
                            array_filter([$fixture->registration1_id, $fixture->registration2_id]), [$fixture->winner_registration]));
                    }
                    $merged = array_values(array_unique(array_merge($possible[$target->id], $ids)));
                    if (count($merged) !== count($possible[$target->id])) {
                        $possible[$target->id] = $merged;
                        $changed = true;
                    }
                }
            }
        } while ($changed);
        return $possible;
    }

    /** Exact disjoint ranks in the same unambiguous source groups prove separate entrants. */
    public static function roundRobinPositionGroup(Fixture $fixture): ?string
    {
        if (($fixture->stage === 'RR' && !($fixture->draw?->hasTopBottomRoundRobin()
            && (int) $fixture->drawGroup?->round_robin_phase === 2)) || $fixture->registration1_id || $fixture->registration2_id) return null;
        $groupIds = [(int) $fixture->registration1_source_group_id, (int) $fixture->registration2_source_group_id];
        if (min($groupIds) < 1) return null;
        $groups = \App\Models\DrawGroup::with('groupRegistrations')->whereIn('id', $groupIds)->get()->keyBy('id');
        if ($groups->count() !== count(array_unique($groupIds))
            || $groups->contains(fn ($group) => (int) $group->draw_id !== (int) $fixture->draw_id)) return null;
        $registrations = $groups->flatMap(fn ($group) => $group->groupRegistrations->pluck('registration_id'));
        if ($registrations->count() !== $registrations->unique()->count()) return null;
        $positions = [(int) $fixture->registration1_source_position, (int) $fixture->registration2_source_position];
        foreach ($positions as $slot => $position) {
            if ($position < 1 || $position > $groups[$groupIds[$slot]]->groupRegistrations->count()) return null;
        }
        if ($groupIds[0] === $groupIds[1] && $positions[0] === $positions[1]) return null;
        // Two registration records for the same person cannot prove disjoint participants.
        $players = DB::table('player_registrations')->whereIn('registration_id', $registrations)->pluck('player_id');
        if ($players->count() !== $players->unique()->count()) return null;
        if (Fixture::where('draw_id', $fixture->draw_id)->where(fn ($query) => $query
            ->where('parent_fixture_id', $fixture->id)->orWhere('loser_parent_fixture_id', $fixture->id))->exists()) return null;
        if ($groupIds[0] === $groupIds[1]) {
            sort($positions);
            return 'rr-position:'.$fixture->draw_id.':'.$groupIds[0].':'.implode(',', $positions);
        }
        $sources = [$groupIds[0].'.'.$positions[0], $groupIds[1].'.'.$positions[1]];
        sort($sources, SORT_NATURAL);
        sort($groupIds, SORT_NUMERIC);
        return 'rr-position:'.$fixture->draw_id.':'.implode(',', $groupIds).':'.implode(',', $sources);
    }

    private static function disjointParticipantGroups(?string $left, ?string $right): bool
    {
        if (! $left || ! $right) return false;
        if (str_starts_with($left, 'flexible-draw-') || str_starts_with($left, 'interpro-draw-')) return $left === $right;
        if (! str_starts_with($left, 'rr-position:') || ! str_starts_with($right, 'rr-position:')) return false;
        $one = explode(':', $left); $two = explode(':', $right);
        return $one[1] === $two[1] && $one[2] === $two[2]
            && ! array_intersect(explode(',', $one[3]), explode(',', $two[3]));
    }

    public static function participants(array $matches): array
    {
        $result = [];
        $visit = function ($key) use (&$visit, &$result, $matches) {
            if (isset($result[$key])) return $result[$key];
            $match = $matches[$key];
            if ($match['automatic'] ?? false) return $result[$key] = [];
            $ids = [];
            foreach ($match['sources'] as $slot => $source) {
                if ($id = $match['players'][$slot] ?? null) $ids[] = $id;
                elseif (isset($source['match'])) $ids = array_merge($ids, $visit($source['match']));
                elseif (($source['type'] ?? null) === 'player') $ids[] = $source['id'];
            }
            if (($match['rolling_challenge'] ?? false) && count(array_filter($match['players'] ?? [])) < 2) {
                // Current ranks can change in earlier challenges. Until resolved,
                // reserve those possible players as well as the original paths.
                foreach ($match['prerequisites'] ?? [] as $dependency) {
                    if (isset($matches[$dependency]['challenge_positions'])) $ids = array_merge($ids, $visit($dependency));
                }
            }
            return $result[$key] = array_values(array_unique($ids));
        };
        foreach (array_keys($matches) as $key) $visit($key);
        return $result;
    }

    public static function courtKey(string $court): string
    {
        $court = trim($court);
        if (preg_match('/^(?:Court\\s*)?(\\d+)$/i', $court, $matches)) return (string) (int) $matches[1];
        return $court;
    }

    private function identities(array $ids): array
    {
        $expanded = [];
        foreach (array_filter($ids) as $id) $expanded = array_merge($expanded, $this->related[$id] ?? [$id]);
        return array_values(array_unique($expanded));
    }

    private function historyEligible(?int $eventId, Carbon $at): bool
    {
        return ! $this->venueHistoryEvent || ((int) $eventId === (int) $this->venueHistoryEvent->id
            && $at->betweenIncluded($this->venueHistoryStart, $this->venueHistoryEnd));
    }

    public function venueChanges(array $ids, Carbon $at, int $venue): array
    {
        $changes = [];
        foreach ($this->identities($ids) as $id) {
            if (! is_string($id) || (! str_starts_with($id, 'profile:') && ! str_starts_with($id, 'no-profile:'))) continue;
            $venues = $this->historyVenues[$id] ?? [];
            if (! $venues || (count($venues) === 1 && isset($venues[$venue]))) continue;
            $prior = array_filter($this->slots, fn ($slot) => $slot['venue_history_eligible'] && $slot['start']->lte($at) && in_array($id, $slot['registrations'], true) && $slot['venue']);
            usort($prior, fn ($a, $b) => $b['start'] <=> $a['start']);
            if ($prior && $prior[0]['venue'] !== $venue) $changes[] = [
                'participant_id' => $id, 'from_venue_id' => $prior[0]['venue'], 'to_venue_id' => $venue,
                'from_booking' => ['scheduled_at' => $prior[0]['start']->format('Y-m-d H:i:s'),
                    'court' => $prior[0]['court'], 'venue_id' => $prior[0]['venue'],
                    'fixture' => $prior[0]['source'] ?? null],
            ];
        }
        return $changes;
    }

    public function reserve(int $venue, string $court, Carbon $start, int $duration, array $registrations): void
    {
        $this->reserveWithRest($venue, $court, $start, $duration, $duration, $registrations);
    }

    public function reserveWithRest(int $venue, string $court, Carbon $start, int $courtMinutes,
        int $participantMinutes, array $registrations, ?string $participantGroup = null, bool $venueHistoryEligible = true, ?array $source = null): void
    {
        $index = count($this->slots);
        $identities = $this->identities($registrations);
        $this->courtSlots[$venue][self::courtKey($court)][$index] = true;
        foreach ($identities as $identity) $this->participantSlots[$identity][$participantGroup ?? ''][$index] = true;
        if ($venueHistoryEligible && $venue) foreach ($identities as $identity) $this->historyVenues[$identity][$venue] = true;
        $this->slots[] = ['venue' => $venue, 'court' => self::courtKey($court),
            'start' => $start->copy(), 'court_end' => $start->copy()->addMinutes($courtMinutes),
            'participant_end' => $start->copy()->addMinutes($participantMinutes), 'registrations' => $identities,
            'participant_group' => $participantGroup, 'venue_history_eligible' => $venueHistoryEligible,
            'source' => $venueHistoryEligible ? $source : null];
    }

    private function fixtureSource(Fixture|TeamFixture|null $fixture, string $kind): ?array
    {
        if (! $fixture || ! $this->venueHistoryEvent || (int) $fixture->draw?->event_id !== (int) $this->venueHistoryEvent->id) return null;
        return ['fixture_key' => $kind.':'.$fixture->id, 'draw_name' => $fixture->draw->drawName,
            'discipline' => $kind === 'team' ? ($fixture->rubber_name ?: $fixture->rubber_code ?: 'Team rubber') : ($fixture->stage ?: 'Match'),
            'round' => $kind === 'team' ? $fixture->round_nr : $fixture->round,
            'match' => $fixture->match_nr];
    }

    public function nextAvailable(Carbon $start, int $duration, int $venue, string $court, array $registrations): Carbon
    {
        return $this->nextAvailableForMatch($start, $duration, $duration, $venue, $court, $registrations);
    }

    /** Exact union of existing physical-court occupancy, clipped to a playing window. */
    public function occupiedMinutes(int $venue, string $court, Carbon $start, Carbon $end): float
    {
        $intervals=[];
        foreach($this->courtSlots[$venue][self::courtKey($court)] ?? [] as $index=>$_){
            $slot=$this->slots[$index];$from=max($start->timestamp,$slot['start']->timestamp);$until=min($end->timestamp,$slot['court_end']->timestamp);
            if($until>$from)$intervals[]=[$from,$until];
        }
        usort($intervals,fn($left,$right)=>$left[0]<=>$right[0]);$seconds=0;$until=0;
        foreach($intervals as [$from,$to]){$seconds+=max(0,$to-max($from,$until));$until=max($until,$to);}
        return $seconds/60;
    }

    public function nextAvailableForMatch(Carbon $start, int $courtMinutes, int $participantMinutes,
        int $venue, string $court, array $registrations, ?string $participantGroup = null): Carbon
    {
        $ids = $this->identities($registrations);
        $court = self::courtKey($court);
        $keys = $this->courtSlots[$venue][$court] ?? [];
        foreach ($ids as $id) foreach ($this->participantSlots[$id] ?? [] as $group => $groupKeys) {
            if (! self::disjointParticipantGroups($participantGroup, (string)$group)) $keys += $groupKeys;
        }
        $slots = array_filter(array_intersect_key($this->slots, $keys), fn ($s) => ($s['venue'] === $venue && $s['court'] === $court)
            || ! self::disjointParticipantGroups($participantGroup, $s['participant_group'])
                && array_intersect($ids, $s['registrations']));
        usort($slots, fn ($a, $b) => $a['start'] <=> $b['start']);
        $at = $start->copy();
        foreach ($slots as $slot) {
            $courtConflict = $slot['venue'] === $venue && $slot['court'] === $court
                && $at->lt($slot['court_end']) && $at->copy()->addMinutes($courtMinutes)->gt($slot['start']);
            $participantConflict = ! self::disjointParticipantGroups($participantGroup, $slot['participant_group'])
                && array_intersect($ids, $slot['registrations'])
                && $at->lt($slot['participant_end']) && $at->copy()->addMinutes($participantMinutes)->gt($slot['start']);
            if ($courtConflict || $participantConflict) {
                $end = $courtConflict ? $slot['court_end']->copy() : $slot['participant_end']->copy();
                if ($participantConflict) $end = $end->max($slot['participant_end'])->copy();
                $at = $end;
            }
        }
        return $at;
    }
}
