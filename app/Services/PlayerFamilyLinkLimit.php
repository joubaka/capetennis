<?php

namespace App\Services;

use App\Models\{Player, PlayerFamilyRelationship, User};
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** Count real account links, not invitations or verification records. */
class PlayerFamilyLinkLimit
{
    public const MAX_PARENTS = 2;

    public function linkedAccountIds(Player $player, bool $lock = false): Collection
    {
        $legacyId = $lock ? DB::table('players')->where('id', $player->id)->lockForUpdate()->value('userId') : $player->userId;
        return DB::table('user_players')->where('player_id', $player->id)->when($lock, fn ($q) => $q->lockForUpdate())
            ->pluck('user_id')->push((int) $legacyId)->map(fn ($id) => (int) $id)->filter(fn ($id) => $id > 0)->unique()->values();
    }

    public function parentAccountIds(Player $player, bool $lock = false): Collection
    {
        $ids = $this->linkedAccountIds($player, $lock);
        $relationships = PlayerFamilyRelationship::where('player_id', $player->id)->whereIn('user_id', $ids)->whereNull('revoked_at')
            ->when($lock, fn ($q) => $q->lockForUpdate())->get()->keyBy('user_id');
        $existingUserIds = User::whereKey($ids)->when($lock, fn ($q) => $q->lockForUpdate())->pluck('id');
        $previewIds = $relationships->where('kind', 'staff_preview')->pluck('user_id');
        $technical = User::whereKey($previewIds)->whereHas('roles', fn ($q) => $q->whereIn('name', ['admin', 'super-user']))
            ->when($lock, fn ($q) => $q->lockForUpdate())->pluck('id');
        return $ids->reject(fn ($id) => ($relationships->get($id)?->kind === 'self' && $existingUserIds->contains($id)) || $technical->contains($id))->values();
    }

    /** Caller holds the player's row lock; locking reads avoid a stale transaction snapshot. */
    public function assertCanLink(Player $player, User $target, ?string $projectedKind = null): void
    {
        if (DB::transactionLevel() === 0) throw new \LogicException('Family link limits require the player transaction lock.');
        $parents = $this->parentAccountIds($player, true);
        if ($projectedKind === null) {
            $projectedKind = PlayerFamilyRelationship::where('player_id', $player->id)->where('user_id', $target->id)->whereNull('revoked_at')
                ->lockForUpdate()->value('kind');
        }
        if ($projectedKind === 'self' || ($projectedKind === 'staff_preview' && app(PlayerRelationshipAccess::class)->staff($target))) return;
        if (!$parents->contains((int) $target->id) && $parents->count() >= self::MAX_PARENTS) $this->full();
    }

    /** Both profiles are already locked by the duplicate workflow. Source classifications are not transferred. */
    public function assertMerge(Player $keep, Player $remove): void
    {
        if (DB::transactionLevel() === 0) throw new \LogicException('Family link limits require locked merge profiles.');
        if ($this->mergeExceedsLimit($keep, $remove, true)) $this->full();
    }

    public function mergeExceedsLimit(Player $keep, Player $remove, bool $lock = false): bool
    {
        $parents = $this->parentAccountIds($keep, $lock);
        $existing = $this->linkedAccountIds($keep, $lock);
        $newParents = $this->linkedAccountIds($remove, $lock)->diff($existing);
        return $newParents->isNotEmpty() && $parents->merge($newParents)->unique()->count() > self::MAX_PARENTS;
    }

    private function full(): never
    {
        throw ValidationException::withMessages(['player_id' => 'A player can have at most two parent or family accounts. Ask Cape Tennis support to review an existing link before adding another.']);
    }
}
