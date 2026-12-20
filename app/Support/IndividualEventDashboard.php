<?php

namespace App\Support;

use App\Models\Event;

/** Aggregate saved competition state without preparing draws, bookings or publication. */
final class IndividualEventDashboard
{
    public function forEvent(Event $event, array $operations): array
    {
        $fixtures = $event->fixtures();
        $matches = (clone $fixtures)->count();
        $scheduled = (clone $fixtures)->whereHas('orderOfPlay', fn ($query) => $query->whereNotNull('time'))->count();
        $played = (clone $fixtures)->whereNotNull('winner_registration')->count();
        $draws = $event->draws()->count();
        $generated = $event->draws()->whereHas('drawFixtures')->count();
        $visible = $event->draws()->where('published', true)->count();

        return [
            'checklist' => app(IndividualEventChecklist::class)->forEvent($event),
            'categories' => $event->categories()->count(),
            'entries' => (int) ($operations['counts']['entries'] ?? 0),
            'draws' => $draws,
            'generated_draws' => $generated,
            'visible_draws' => $visible,
            'matches' => $matches,
            'scheduled_matches' => $scheduled,
            'played_matches' => $played,
            'results_public' => (bool) $event->results_published,
            'next' => match (true) {
                $draws === 0 => 'draws',
                $generated < $draws => 'draws',
                // The remaining cards are manual reviews, not readiness checks:
                // automatic byes and carried outcomes may correctly have no time.
                default => null,
            },
        ];
    }
}
