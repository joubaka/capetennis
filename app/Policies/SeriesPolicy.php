<?php

namespace App\Policies;

use App\Models\Series;
use App\Models\User;

final class SeriesPolicy
{
    public function create(User $user): bool
    {
        return $user->hasRole('admin');
    }

    public function view(User $user, Series $series): bool
    {
        return $this->isCoordinator($user, $series) || $this->managesAnySeriesEvent($user, $series);
    }

    public function update(User $user, Series $series): bool
    {
        // Historical ranking access changes only after an explicit ownership review.
        return $series->ownership_configured_at
            ? $this->isCoordinator($user, $series)
            : $this->managesAnySeriesEvent($user, $series);
    }

    public function manageEvents(User $user, Series $series): bool
    {
        if ($series->ownership_configured_at) return $this->isCoordinator($user, $series);
        if (! $user->hasRole('admin')) return false;
        $events = $series->events()->pluck('id');

        return $events->isNotEmpty() && $events->every(fn ($id) => $user->is_event_admin($id));
    }

    public function manageCoordinators(User $user, Series $series): bool
    {
        return $this->manageEvents($user, $series);
    }

    public function delete(User $user, Series $series): bool
    {
        return false; // Series destruction remains a Super User operation.
    }

    private function isCoordinator(User $user, Series $series): bool
    {
        return $user->hasRole('admin') && $series->ownership_configured_at
            && $series->coordinators()->where('users.id', $user->id)->exists();
    }

    private function managesAnySeriesEvent(User $user, Series $series): bool
    {
        if (! $user->hasAnyRole(['admin', 'convenor'])) {
            return false;
        }

        return $series->events()
            ->pluck('id')
            ->contains(fn ($eventId) => $user->is_event_admin($eventId) || $user->is_convenor($eventId));
    }
}
