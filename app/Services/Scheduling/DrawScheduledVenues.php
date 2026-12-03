<?php

namespace App\Services\Scheduling;

use App\Models\Event;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/** Current working-schedule venues for the authorised individual draw overview. */
final class DrawScheduledVenues
{
    public function forEvent(Event $event): Collection
    {
        return DB::table('order_of_plays')
            ->join('fixtures', 'fixtures.id', '=', 'order_of_plays.fixture_id')
            ->join('draws', 'draws.id', '=', 'fixtures.draw_id')
            ->join('venues', 'venues.id', '=', 'order_of_plays.venue_id')
            ->where('draws.event_id', $event->id)
            ->whereNotNull('order_of_plays.time')
            ->select('draws.id as draw_id', 'venues.id as venue_id', 'venues.name')
            ->distinct()->orderBy('venues.name')->orderBy('venues.id')->get()
            ->groupBy('draw_id')->map(fn (Collection $rows) => $rows->pluck('name')->unique()->values());
    }
}
