<?php

namespace App\Services\Draw;

use App\Models\{Draw, EventNomination};
use App\Services\Performance\{BallRatingContext, PlayerAbilitySnapshotStore, SuggestedCtrPresentation};
use App\Support\EventTypePresentation;
use Illuminate\Support\Facades\DB;

/** Private placement suggestions only; saving and generating use the existing draw services. */
class FlexibleMonradPlacement
{
    public static function snapshotIssue(?string $reason): ?string
    {
        return match ($reason) {
            null, '' => null,
            'Ability update pending. A saved snapshot is not yet available.' => 'missing_snapshot',
            'Ability update pending: the saved calculation uses an earlier policy.' => 'policy_changed',
            'Ability update pending: the saved snapshot is unreadable.' => 'unreadable_snapshot',
            'Saved ability estimates are withheld because their source publication or context changed.' => 'publication_changed',
            'Player ratings are temporarily unavailable. Please try again later or contact Cape Tennis.' => 'read_budget',
            default => 'unavailable',
        };
    }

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
        $nominationPositions = $nominations->pluck('roster_position', 'player_id');
        $nominationSource = 'published_nominations';
        $actor = auth()->user();
        // The Cavaliers nominations workspace edits a private selected roster.
        // Only its own authorized readers may use that newer order before publication.
        if (EventTypePresentation::template($draw->event) === 'cavaliers_trials'
            && (int) $draw->categoryEvent?->event_id === (int) $draw->event_id
            && ($actor?->hasRole('super-user') || ($actor?->hasRole('admin') && $actor->is_event_admin($draw->event_id)))) {
            $roster = DB::table('cavaliers_trial_roster_drafts')->where('event_id', $draw->event_id)
                ->where('category_event_id', $draw->category_event_id)->first(['selected']);
            if ($roster) {
                $selected = collect(json_decode($roster->selected, true, flags: JSON_THROW_ON_ERROR));
                $nominationPositions = $selected->mapWithKeys(fn ($id, $index) => [(int) $id => $index + 1]);
                $eligiblePlayerIds = $registrations->filter(fn ($registration) => $registration->players->count() === 1)
                    ->map(fn ($registration) => (int) $registration->players->first()->id)->all();
                $nominationRanks = $selected->filter(fn ($id) => in_array((int) $id, $eligiblePlayerIds, true))
                    ->values()->flip();
                $nominationSource = 'saved_private_roster';
            }
        }
        $pool = app(BallRatingContext::class)->stage($draw);
        $canUseCtr = auth()->user()?->hasRole('super-user') ?? false;
        $snapshot = $canUseCtr ? app(PlayerAbilitySnapshotStore::class)->current() : [];
        $status = !$canUseCtr ? 'restricted' : ($pool === null ? 'pool_unknown'
            : (!empty($snapshot['reason']) ? 'snapshot_unavailable' : (!empty($snapshot['snapshot_stale']) ? 'saved_previous' : 'ready')));
        $rows = $registrations->map(function ($registration) use ($nominationRanks, $nominationPositions, $snapshot, $pool, $status) {
            $player = $registration->players->count() === 1 ? $registration->players->first() : null;
            $rating = $player && $pool !== null ? ($snapshot['ball_ratings'][$pool]['ratings'][$player->id] ?? []) : [];
            // current() already validates policy and publication. A previous-day
            // saved calculation remains usable here, matching normal CTR badges.
            $valid = empty($snapshot['reason'])
                && is_numeric($rating['score'] ?? null) && is_finite((float) $rating['score'])
                && $rating['score'] >= 0 && $rating['score'] <= 100 && ($rating['comparable'] ?? false) === true
                && !empty($rating['component']) && empty($rating['snapshot_stale']);
            return ['id' => (int) $registration->id,
                'nomination' => $player ? $nominationRanks->get($player->id) : null,
                'nomination_position' => $player && $nominationPositions->get($player->id) !== null ? (int) $nominationPositions->get($player->id) : null,
                'score' => $valid ? (float) $rating['score'] : null,
                'ctr_unavailable_reason' => $valid ? null : (!in_array($status, ['ready', 'saved_previous'], true) ? $status : (empty($rating) ? 'no_rating' : 'not_comparable')),
                'rating_label' => $valid ? (SuggestedCtrPresentation::isSuggested($rating) ? 'Suggested CTR' : 'CTR') : null,
                'rating_explanation' => $valid && SuggestedCtrPresentation::isSuggested($rating) ? SuggestedCtrPresentation::EXPLANATION : null,
                'component' => $valid ? (string) $rating['component'] : null];
        })->values();
        // Scores from distinct components cannot establish a shared seed order.
        if ($rows->pluck('component')->filter()->unique()->count() > 1) {
            $status = 'different_components';
            $rows = $rows->map(fn ($row) => array_replace($row, ['score' => null, 'rating_label' => null, 'rating_explanation' => null, 'ctr_unavailable_reason' => 'different_components']));
        }
        return ['pool' => $pool, 'canUseCtr' => $canUseCtr, 'ctr_status' => $status, 'nomination_source' => $nominationSource,
            'snapshot_issue' => $canUseCtr ? self::snapshotIssue($snapshot['reason'] ?? null) : null,
            'snapshot_as_of' => $canUseCtr ? ($snapshot['snapshot_as_of'] ?? null) : null,
            'using_saved_update' => $canUseCtr && empty($snapshot['reason']) && !empty($snapshot['snapshot_stale']),
            'players' => $rows->all()];
    }
}
