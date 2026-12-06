<?php

namespace App\Policies;

use App\Models\{Event, EventPositionRanking, User};
use Illuminate\Support\Facades\Gate;

class EventPositionRankingPolicy
{
    public function create(User $user, Event $event): bool { return Gate::forUser($user)->allows('event.manage', $event); }
    public function update(User $user, EventPositionRanking $ranking): bool { return $this->create($user, $ranking->event); }
    public function view(User $user, EventPositionRanking $ranking): bool { return $this->update($user, $ranking); }
    public function publish(User $user, EventPositionRanking $ranking): bool { return $this->update($user, $ranking); }
}
