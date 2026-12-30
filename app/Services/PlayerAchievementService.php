<?php

namespace App\Services;

use App\Domain\Draws\Enums\FixtureState;
use App\Models\CategoryEvent;
use App\Models\CategoryEventRegistration;
use App\Models\CategoryResult;
use App\Models\EventType;
use App\Models\Fixture;
use App\Models\Player;
use App\Services\Draw\InterproRoundRobinFormat;
use Illuminate\Support\Collection;

final class PlayerAchievementService
{
    public const MILESTONES = [10, 25, 50, 100];

    private const RECENT_LIMIT = 12;

    /** Re-read published evidence on every gallery request. */
    public function forPlayer(Player $player): array
    {
        if (! $player->exists) {
            return [];
        }

        $membership = fn ($query) => $query->active()->whereNull('withdrawn_at')
            ->whereHas('registration.players', fn ($players) => $players->whereKey($player->id));
        $history = CategoryEvent::query()
            ->join('events', 'events.id', '=', 'category_events.event_id')
            ->select('category_events.*', 'events.name as event_name')
            ->selectRaw('COALESCE(events.end_date, events.start_date) as finish_date')
            ->where('events.published', true)->where('events.results_published', true)
            ->whereNull('category_events.cancelled_at')
            ->where(fn ($q) => $q->whereNull('events.status')->orWhereNotIn('events.status', ['cancelled', 'canceled', 'postponed']))
            ->whereRaw('DATE(COALESCE(events.end_date, events.start_date)) <= ?', [now('Africa/Johannesburg')->toDateString()])
            ->whereHas('event.eventTypeModel', fn ($type) => $type->where('type', EventType::INDIVIDUAL))
            ->whereHas('categoryEventRegistrations', $membership)
            ->with(['category', 'categoryEventRegistrations' => fn ($q) => $membership($q)->limit(2)])
            ->orderByDesc('finish_date')->orderByDesc('category_events.id');

        $total = 0;
        $recent = [];
        $history->chunk(40, function ($batch, $page) use ($player, &$total, &$recent) {
            $divisions = $batch->filter(fn ($division) => $division->categoryEventRegistrations->count() === 1
                && filled($division->category?->name) && filled($division->event_name))->keyBy('id');
            $registrations = $divisions->map(fn ($division) => $division->categoryEventRegistrations->first()->registration_id);
            $wins = $this->wins($registrations->all());
            $total += array_sum($wins);
            if ($page === 1) {
                $recent = $this->recentCards($player, $divisions->take(self::RECENT_LIMIT), $wins);
            }

            // No older results can unlock additional milestones once the top one is confirmed.
            return $total < max(self::MILESTONES);
        });

        $milestones = [];
        foreach (array_reverse(self::MILESTONES) as $target) {
            if ($total >= $target) {
                $milestones[] = [
                    'key' => hash('sha256', $player->id.':career:'.$target),
                    'title' => $target.' career singles wins',
                    'detail' => 'Verified Cape Tennis results',
                    'milestone' => $target,
                    'date' => null,
                ];
            }
        }

        return array_merge($milestones, $recent);
    }

    private function recentCards(Player $player, Collection $divisions, array $wins): array
    {
        if ($divisions->isEmpty()) {
            return [];
        }

        $places = CategoryResult::query()
            ->select('event_id', 'category_id', 'registration_id')
            ->selectRaw('MIN(position) as place')
            ->where(function ($query) use ($divisions) {
                foreach ($divisions as $division) {
                    $query->orWhere([
                        'event_id' => $division->event_id,
                        'category_id' => $division->category_id,
                        'registration_id' => $division->categoryEventRegistrations->first()->registration_id,
                    ]);
                }
            })
            ->groupBy('event_id', 'category_id', 'registration_id')
            ->havingRaw('COUNT(position) = COUNT(*) AND MIN(position) = MAX(position)')
            ->get()->keyBy(fn ($row) => $row->event_id.':'.$row->category_id.':'.$row->registration_id);

        $cards = [];
        foreach ($divisions as $division) {
            $registration = $division->categoryEventRegistrations->first()->registration_id;
            $details = [
                'detail' => $division->event_name.' · '.$division->category->name,
                'date' => substr($division->finish_date, 0, 10),
            ];
            $key = fn ($award) => hash('sha256', implode(':', [$player->id, $division->id, $registration, $award]));
            $place = (int) $places->get($division->event_id.':'.$division->category_id.':'.$registration)?->place;
            if (in_array($place, [1, 2], true)) {
                $cards[] = ['key' => $key('place-'.$place), 'title' => $place === 1 ? 'Tournament champion' : 'Runner-up'] + $details;
            }
            $count = $wins[$division->id] ?? 0;
            if ($count) {
                $cards[] = ['key' => $key('wins-'.$count), 'title' => $count === 1 ? 'Singles win' : $count.' singles wins'] + $details;
            }
        }

        return array_slice($cards, 0, self::RECENT_LIMIT);
    }

    private function wins(array $registrations): array
    {
        if (! $registrations) {
            return [];
        }

        $wins = [];
        Fixture::query()
            ->where('match_status', FixtureState::STATUS_COMPLETED)
            ->whereIn('winner_registration', $registrations)
            ->whereColumn('registration1_id', '<>', 'registration2_id')
            ->whereHas('draw', fn ($q) => $q->where('published', true)->whereNull('team_category_id')
                ->where(fn ($draw) => $draw->whereNull('category_event_id')
                    ->orWhereHas('categoryEvent', fn ($field) => $field->whereKey(array_keys($registrations))
                        ->whereColumn('category_events.event_id', 'draws.event_id'))))
            ->has('registration1.players', '=', 1)->has('registration2.players', '=', 1)
            ->whereHas('fixtureResults')
            ->with(['draw' => fn ($q) => $q->without('venues')->with('settings'), 'registration1.players:id',
                'registration2.players:id', 'fixtureResults' => fn ($q) => $q->limit(6)])
            ->chunkById(80, function ($fixtures) use ($registrations, &$wins) {
                $this->countVerifiedWins($fixtures, $registrations, $wins);
            });

        return $wins;
    }

    private function countVerifiedWins(Collection $fixtures, array $registrations, array &$wins): void
    {
        $legacy = $fixtures->filter(fn ($fixture) => $fixture->draw->category_event_id === null);
        // Resolve across the entire draw event, not just this page of the player's history.
        $inferred = $legacy->isEmpty() ? collect() : CategoryEvent::query()
            ->join('draws', 'draws.event_id', '=', 'category_events.event_id')
            ->join('fixtures', 'fixtures.draw_id', '=', 'draws.id')
            ->whereNull('draws.category_event_id')->whereIn('fixtures.id', $legacy->pluck('id'))
            ->whereHas('categoryEventRegistrations', fn ($q) => $q->whereColumn('registration_id', 'fixtures.registration1_id'))
            ->whereHas('categoryEventRegistrations', fn ($q) => $q->whereColumn('registration_id', 'fixtures.registration2_id'))
            ->groupBy('fixtures.id')->havingRaw('COUNT(*) = 1')
            ->selectRaw('fixtures.id as fixture_id, MIN(category_events.id) as division_id')
            ->get()->pluck('division_id', 'fixture_id');

        $participants = $fixtures->pluck('registration1_id')->merge($fixtures->pluck('registration2_id'))->unique();
        // Later withdrawal does not erase a played, non-voided result against that opponent.
        $entries = CategoryEventRegistration::query()
            ->whereIn('category_event_id', array_keys($registrations))->whereIn('registration_id', $participants)
            ->distinct()->get(['category_event_id', 'registration_id'])->groupBy('category_event_id');

        foreach ($fixtures as $fixture) {
            $division = $fixture->draw->category_event_id ?? $inferred->get($fixture->id);
            if (! isset($registrations[$division]) || InterproRoundRobinFormat::source($fixture)) {
                continue;
            }
            $members = $entries->get($division, collect())->pluck('registration_id');
            $sets = $fixture->fixtureResults;
            if ($fixture->isRoundRobinVoided() || ! $members->contains($fixture->registration1_id)
                || ! $members->contains($fixture->registration2_id)
                || $fixture->registration1->players->first()->id === $fixture->registration2->players->first()->id
                || $sets->pluck('set_nr')->sort()->values()->map(fn ($nr) => (int) $nr)->all() !== range(1, $sets->count())
                || $sets->contains(fn ($set) => $set->registration1_score === null || $set->registration2_score === null)
                || (int) $fixture->winner_registration !== (int) $registrations[$division]
                || app(IndividualMatchOutcomeService::class)->winner($fixture) !== (int) $registrations[$division]) {
                continue;
            }
            $wins[$division] = ($wins[$division] ?? 0) + 1;
        }
    }
}
