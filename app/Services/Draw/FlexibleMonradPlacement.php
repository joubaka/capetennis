<?php

namespace App\Services\Draw;

use App\Models\{Draw, EventNomination};
use App\Services\Performance\{BallRatingContext, PlayerAbilitySnapshotStore};

/** Private placement suggestions only; saving and generating use the existing draw services. */
class FlexibleMonradPlacement
{
    public function forDraw(Draw $draw, iterable $players): array
    {
        $ids = collect($players)->where('eligible', true)->where('withdrawn', false)->pluck('id');
        $registrations = app(FlexibleMonradService::class)->eligible($draw)->whereIn('registrations.id', $ids)->get();
        $nominations = EventNomination::where('event_id', $draw->event_id)
            ->where('category_event_id', $draw->category_event_id)
            ->whereIn('player_id', $registrations->flatMap(fn ($registration) => $registration->players->pluck('id'))->unique())
            ->unarchived()->get()
            ->sortBy(fn ($row) => [$row->roster_position ?? PHP_INT_MAX, $row->id])
            ->unique('player_id')->values();
        $nominationRanks = $nominations->pluck('player_id')->flip();
        $pool = app(BallRatingContext::class)->stage($draw);
        $canUseCtr = auth()->user()?->hasRole('super-user') ?? false;
        $snapshot = $canUseCtr ? app(PlayerAbilitySnapshotStore::class)->current() : [];
        $rows = $registrations->map(function ($registration) use ($nominationRanks, $snapshot, $pool) {
            $player = $registration->players->count() === 1 ? $registration->players->first() : null;
            $rating = $player && $pool !== null ? ($snapshot['ball_ratings'][$pool]['ratings'][$player->id] ?? []) : [];
            $valid = empty($snapshot['reason']) && empty($snapshot['snapshot_stale'])
                && is_numeric($rating['score'] ?? null) && is_finite((float) $rating['score'])
                && $rating['score'] >= 0 && $rating['score'] <= 100 && ($rating['comparable'] ?? false) === true
                && !empty($rating['component']) && empty($rating['snapshot_stale']);
            return ['id' => (int) $registration->id,
                'nomination' => $player ? $nominationRanks->get($player->id) : null,
                'score' => $valid ? (float) $rating['score'] : null,
                'component' => $valid ? (string) $rating['component'] : null];
        })->values();
        // Scores from distinct components cannot establish a shared seed order.
        if ($rows->pluck('component')->filter()->unique()->count() > 1) {
            $rows = $rows->map(fn ($row) => array_replace($row, ['score' => null]));
        }
        return ['pool' => $pool, 'canUseCtr' => $canUseCtr, 'players' => $rows->all()];
    }
}
