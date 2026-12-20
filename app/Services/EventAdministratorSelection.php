<?php

namespace App\Services;

use App\Models\Event;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Validation\ValidationException;

/** Shared eligibility and minimal projections for event-administrator selectors. */
final class EventAdministratorSelection
{
    public function query(?Event $event = null): Builder
    {
        $assignedIds = $event?->exists ? $event->admins()->pluck('users.id') : collect();

        return User::where(function ($users) use ($assignedIds) {
            $users->whereHas('roles', fn ($roles) => $roles->whereIn('name', ['admin', 'super-user']))
                ->orWhereIn('id', $assignedIds);
        });
    }

    public function candidates(?Event $event = null)
    {
        $columns = ['users.id', 'users.name'];
        $candidates = $this->query()->orderBy('name')->orderBy('id')->limit(200)->get($columns);
        $assigned = $event?->exists ? $event->admins()->get($columns) : collect();

        return $candidates->merge($assigned)->unique('id')->sortBy('name')->values();
    }

    public function validate(array $ids, ?Event $event = null): void
    {
        $ids = collect($ids)->map(fn ($id) => (int) $id)->unique()->values();
        if ($ids->isEmpty()) return;

        if ($this->query($event)->whereIn('id', $ids)->count() !== $ids->count()) {
            throw ValidationException::withMessages([
                'admins' => 'Choose an existing administrator or retain an account already assigned to this event.',
            ]);
        }
    }
}
