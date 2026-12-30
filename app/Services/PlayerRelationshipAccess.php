<?php

namespace App\Services;

use App\Models\{Player, User};
use App\Support\Audit\AuditWriter;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** Existing relationships are retained; a registration or purchase never establishes one. */
class PlayerRelationshipAccess
{
    public function related(?User $user, Player $player): bool
    {
        return $user && ((int) $player->userId === (int) $user->id || $user->players()->whereKey($player->id)->exists());
    }

    public function staff(?User $user): bool
    {
        return $user?->hasAnyRole(['super-user', 'admin']) === true;
    }

    public function canShareAchievements(?User $user, Player $player): bool
    {
        return $this->related($user, $player)
            && ! \App\Models\PlayerFamilyRelationship::where('player_id', $player->id)
                ->where('user_id', $user->id)->where('kind', 'staff_preview')->whereNull('revoked_at')->exists();
    }

    public function canView(?User $user, Player $player): bool
    {
        return $this->related($user, $player) || $this->staff($user);
    }

    public function link(User $actor, User $target, Player $player, ?string $reason = null, bool $technicalPreview = false): bool
    {
        abort_unless((int) $actor->id === (int) $target->id || $this->staff($actor), 403);
        abort_if($technicalPreview && (!$this->staff($actor) || (int) $actor->id !== (int) $target->id), 403);
        return DB::transaction(function () use ($actor, $target, $player, $reason, $technicalPreview): bool {
            $player = Player::whereKey($player->id)->lockForUpdate()->firstOrFail();
            User::whereKey($target->id)->lockForUpdate()->firstOrFail();
            $linked = DB::table('user_players')->where('player_id', $player->id)->where('user_id', $target->id)->lockForUpdate()->exists();
            if ($linked) return false;
            $legacy = (int) $player->userId === (int) $target->id;
            if (!$legacy) {
                abort_unless($this->staff($actor), 403, 'This player is not linked to your account. Ask Cape Tennis support to review the relationship.');
                if (mb_strlen(trim((string) $reason)) < 5) throw ValidationException::withMessages(['reason' => 'Explain the verified player relationship before linking this account.']);
            }
            $relationship = \App\Models\PlayerFamilyRelationship::where('player_id', $player->id)->where('user_id', $target->id)->whereNull('revoked_at')->lockForUpdate()->first();
            // Explicit family/self classifications must never become technical previews implicitly.
            $preview = $technicalPreview && !$relationship && !$legacy;
            app(PlayerFamilyLinkLimit::class)->assertCanLink($player, $target, $preview ? 'staff_preview' : null);
            $target->players()->syncWithoutDetaching([$player->id]);
            if ($preview) \App\Models\PlayerFamilyRelationship::updateOrCreate(['player_id' => $player->id, 'user_id' => $target->id],
                ['kind' => 'staff_preview', 'basis' => 'staff_preview', 'verified_by' => $actor->id, 'guardian_until' => null, 'revoked_at' => null]);
            $audit = app(AuditWriter::class)->record(['category' => 'authorization', 'action' => 'player.account-linked',
                'actor' => $actor, 'subject' => $player, 'metadata' => ['target_user_id' => $target->id,
                    'relationship_basis' => $preview ? 'staff_preview' : ($legacy ? 'existing_legacy_owner' : 'staff_review'), 'reason' => $legacy ? null : trim($reason)]], true);
            if (!$audit) throw new \RuntimeException('The player relationship audit could not be saved. No link was changed.');
            return true;
        }, 3);
    }
}
