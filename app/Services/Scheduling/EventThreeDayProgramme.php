<?php

namespace App\Services\Scheduling;

use App\Models\Event;
use Illuminate\Support\Collection;

/** Expand shared age-group court pools through the canonical round allocator. */
final class EventThreeDayProgramme
{
    public function courtSetups(Event $event, Collection $draws, array $ageCourts): array
    {
        $ages = $draws->groupBy(function ($draw) {
            $age = app(ScheduleProgramme::class)->age($draw);
            if ($age === null) throw new \InvalidArgumentException('Set an age group for every event draw before scheduling all draws.');
            return $age;
        });
        $provided = collect($ageCourts)->keyBy('age');
        if ($provided->count() !== count($ageCourts) || $provided->keys()->diff($ages->keys())->isNotEmpty()
            || $ages->keys()->diff($provided->keys())->isNotEmpty()) {
            throw new \InvalidArgumentException('Choose venues and courts once for every age group in the complete event.');
        }
        $available = app(EventVenueScheduleService::class)->availableDrawRounds($draws, true);
        $rows = [];
        foreach ($ages as $age => $ageDraws) {
            $courts = $provided[$age]['court_allocations'] ?? [];
            if (! $courts) throw new \InvalidArgumentException('Choose at least one physical court for Under '.$age.'.');
            foreach ($ageDraws as $draw) foreach ($available[$draw->id] ?? [] as $round) {
                $rows[] = ['draw_id' => (int) $draw->id, 'round' => $round,
                    'venue_ids' => array_column($courts, 'venue_id'), 'court_allocations' => $courts, 'rank_venue_preferences' => []];
            }
        }
        $rows = array_values(app(RoundVenueSetup::class)->normalize($event, $rows));
        $normalizedAges = $ages->map(fn ($ageDraws, $age) => ['age' => (int) $age,
            'court_allocations' => collect($rows)->firstWhere('draw_id', $ageDraws->first()->id)['court_allocations']])->values()->all();
        return ['rounds' => $rows, 'ages' => $normalizedAges];
    }
}
