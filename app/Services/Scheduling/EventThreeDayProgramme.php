<?php

namespace App\Services\Scheduling;

use App\Models\Event;
use Illuminate\Support\Collection;

/** Expand independent draw/division court pools through the canonical round allocator. */
final class EventThreeDayProgramme
{
    public function courtSetups(Event $event, Collection $draws, array $drawCourts): array
    {
        $provided = collect($drawCourts)->keyBy('draw_id');
        $ids = $draws->pluck('id');
        if ($provided->count() !== count($drawCourts) || $provided->keys()->diff($ids)->isNotEmpty()
            || $ids->diff($provided->keys())->isNotEmpty()) {
            throw new \InvalidArgumentException('Choose venues and courts exactly once for every draw/division in the complete event.');
        }
        $available = app(EventVenueScheduleService::class)->availableDrawRounds($draws, true);
        $rows = [];
        foreach ($draws as $draw) {
            $courts = $provided[$draw->id]['court_allocations'] ?? [];
            if (! $courts) throw new \InvalidArgumentException('Choose at least one physical court for '.$draw->drawName.'.');
            foreach ($available[$draw->id] ?? [] as $round) {
                $rows[] = ['draw_id' => (int) $draw->id, 'round' => $round,
                    'venue_ids' => array_column($courts, 'venue_id'), 'court_allocations' => $courts, 'rank_venue_preferences' => []];
            }
        }
        $rows = array_values(app(RoundVenueSetup::class)->normalize($event, $rows));
        $normalizedDraws = $draws->map(fn ($draw) => ['draw_id' => (int) $draw->id,
            'court_allocations' => collect($rows)->firstWhere('draw_id', $draw->id)['court_allocations']])->values()->all();
        return ['rounds' => $rows, 'draws' => $normalizedDraws];
    }
}
