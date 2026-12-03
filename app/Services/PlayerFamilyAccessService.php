<?php

namespace App\Services;

use App\Models\{Player, PlayerAccessRequest, PlayerFamilyRelationship, User};
use App\Support\Audit\AuditWriter;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/** Family access is free; this service never changes purchases, wallets or entitlements. */
class PlayerFamilyAccessService
{
    public function email(User $user): string
    {
        return mb_strtolower(trim($user->email));
    }

    public function canShare(User $actor, Player $player): bool
    {
        if (!app(PlayerRelationshipAccess::class)->related($actor, $player)) return false;
        $relationship = PlayerFamilyRelationship::where('player_id', $player->id)->where('user_id', $actor->id)->whereNull('revoked_at')->first();
        if (!$relationship) return false;
        // Profile contacts and historic links cannot prove adult self identity.
        return $relationship->kind === 'self' || ($relationship->kind === 'guardian' && $this->minor($player) && $relationship->guardian_until?->isFuture());
    }

    public function minor(Player $player): bool
    {
        try {
            return filled($player->dateOfBirth) && \Carbon\CarbonImmutable::parse($player->dateOfBirth)->isPast()
                && \Carbon\CarbonImmutable::parse($player->dateOfBirth)->age < 18;
        } catch (\Throwable) {
            return false;
        }
    }

    public function create(User $actor, Player $player, string $type, ?string $email = null): PlayerAccessRequest
    {
        abort_unless(in_array($type, ['invite', 'request'], true), 422);
        return DB::transaction(function () use ($actor, $player, $type, $email) {
            $player = Player::whereKey($player->id)->lockForUpdate()->firstOrFail();
            if ($type === 'invite') abort_unless($this->canShare($actor, $player), 403, 'Ask support to verify your relationship before sharing access.');
            $recipient = $type === 'request' ? $this->email($actor) : mb_strtolower(trim((string) $email));
            if (!filter_var($recipient, FILTER_VALIDATE_EMAIL)) throw ValidationException::withMessages(['email' => 'Enter a valid account email address.']);
            if ($type === 'invite' && $recipient === $this->email($actor)) throw ValidationException::withMessages(['email' => 'Invite the other parent using their own email address.']);
            $existing = PlayerAccessRequest::where('player_id', $player->id)->where('created_by', $actor->id)->where('type', $type)
                ->where('email', $recipient)->where('status', 'pending')->where('expires_at', '>', now())->first();
            if ($existing) return $existing;
            $token = Str::random(64);
            $targetId = $type === 'request' ? $actor->id : User::whereRaw('LOWER(TRIM(email)) = ?', [$recipient])->value('id');
            $access = PlayerAccessRequest::create(['reference' => (string) Str::uuid(), 'player_id' => $player->id, 'created_by' => $actor->id,
                'target_user_id' => $targetId, 'email' => $recipient, 'type' => $type,
                'token_hash' => hash('sha256', $token), 'expires_at' => now()->addDays(7)]);
            $this->audit($actor, $player, 'player.access-'.$type.'-created', ['access_reference' => $access->reference]);
            app(PlayerFamilyAccessMail::class)->queue($access, $token);
            return $access;
        }, 3);
    }

    public function assertRecipient(User $actor, PlayerAccessRequest $access, string $token): void
    {
        abort_unless(hash_equals($access->token_hash, hash('sha256', $token)) && $this->email($actor) === $access->email, 403,
            'Sign in with the email address that received this access link.');
        abort_unless(!$access->target_user_id || (int) $access->target_user_id === (int) $actor->id, 403);
    }

    public function confirm(User $actor, PlayerAccessRequest $access, string $token): void
    {
        DB::transaction(function () use ($actor, $access, $token) {
            $player = Player::whereKey($access->player_id)->lockForUpdate()->firstOrFail();
            $access = PlayerAccessRequest::whereKey($access->id)->lockForUpdate()->firstOrFail();
            $this->assertRecipient($actor, $access, $token);
            if ($access->status === 'accepted' && (int) $access->target_user_id === (int) $actor->id) return;
            $this->assertPending($access);
            if ($access->type === 'request' && $access->email_confirmed_at) return;
            if ($access->type === 'invite') {
                $sender = User::find($access->created_by);
                abort_unless($sender && $this->canShare($sender, $player), 409, 'The sender can no longer share this player. Request staff review.');
            }
            $access->update(['target_user_id' => $actor->id, 'email_confirmed_at' => now()]);
            $this->audit($actor, $player, 'player.access-email-confirmed', ['access_reference' => $access->reference]);
            if ($access->type === 'invite') {
                $this->grant($sender, $player, $actor, $this->delegatedKind($sender, $player), 'guardian_invitation');
                $access->update(['status' => 'accepted', 'decided_by' => $actor->id, 'decided_at' => now()]);
            } else {
                app(PlayerFamilyAccessMail::class)->queueReview($access);
            }
        }, 3);
    }

    public function decide(User $actor, PlayerAccessRequest $access, bool $approve, ?string $reason = null, ?string $kind = null): void
    {
        DB::transaction(function () use ($actor, $access, $approve, $reason, $kind) {
            $player = Player::whereKey($access->player_id)->lockForUpdate()->firstOrFail();
            $access = PlayerAccessRequest::whereKey($access->id)->lockForUpdate()->firstOrFail();
            $staff = app(PlayerRelationshipAccess::class)->staff($actor);
            abort_unless($access->type === 'request' && ($staff || ($this->canShare($actor, $player) && (int) $actor->id !== (int) $access->created_by)), 403);
            $this->assertPending($access);
            $target = User::findOrFail($access->target_user_id);
            abort_unless($access->email_confirmed_at && $this->email($target) === $access->email, 409, 'The requester must confirm their current email address first.');
            if ($staff) $this->assertReason($reason);
            if ($approve) {
                $kind = $staff ? $kind : $this->delegatedKind($actor, $player);
                $this->assertKind($player, $kind);
                $this->grant($actor, $player, $target, $kind, $staff ? 'staff_review' : 'guardian_approval');
            }
            $access->update(['status' => $approve ? 'accepted' : 'declined', 'decided_by' => $actor->id, 'decided_at' => now()]);
            $this->audit($actor, $player, 'player.access-request-'.($approve ? 'approved' : 'declined'), ['access_reference' => $access->reference, 'reason' => $staff ? trim($reason) : null]);
        }, 3);
    }

    public function verify(User $actor, Player $player, User $target, string $kind, string $reason): void
    {
        abort_unless(app(PlayerRelationshipAccess::class)->staff($actor), 403);
        $this->assertReason($reason);
        DB::transaction(function () use ($actor, $player, $target, $kind, $reason) {
            $player = Player::whereKey($player->id)->lockForUpdate()->firstOrFail();
            $this->assertKind($player, $kind);
            // This explicit staff review is the bootstrap path; no old link is silently promoted.
            $this->grant($actor, $player, $target, $kind, 'staff_review');
            $this->audit($actor, $player, 'player.family-relationship-verified', ['target_user_id' => $target->id, 'kind' => $kind, 'reason' => trim($reason)]);
        }, 3);
    }

    private function grant(User $actor, Player $player, User $target, string $kind, string $basis): void
    {
        $existing = PlayerFamilyRelationship::where('player_id', $player->id)->where('user_id', $target->id)->lockForUpdate()->first();
        $effectiveKind = $basis !== 'staff_review' && $existing && !$existing->revoked_at && $existing->kind === 'self' ? 'self' : $kind;
        app(PlayerFamilyLinkLimit::class)->assertCanLink($player, $target, $effectiveKind);
        $target->players()->syncWithoutDetaching([$player->id]);
        $until = in_array($kind, ['guardian', 'self'], true) && $this->minor($player)
            ? \Carbon\CarbonImmutable::parse($player->dateOfBirth)->addYears(18)->startOfDay() : null;
        if ($basis !== 'staff_review' && $until) {
            $source = PlayerFamilyRelationship::where('player_id', $player->id)->where('user_id', $actor->id)->whereNull('revoked_at')->first();
            foreach ([$source?->guardian_until, $existing?->guardian_until] as $cutoff) {
                if ($cutoff && $cutoff->lessThan($until)) $until = $cutoff;
            }
        }
        // A family invitation must not downgrade an already verified self relationship.
        if ($basis === 'staff_review' || !$existing || $existing->revoked_at || $existing->kind !== 'self') {
            PlayerFamilyRelationship::updateOrCreate(['player_id' => $player->id, 'user_id' => $target->id],
                ['kind' => $kind, 'verified_by' => $actor->id, 'basis' => $basis, 'revoked_at' => null,
                    'guardian_until' => $until]);
        }
        $this->audit($actor, $player, 'player.family-access-granted', ['target_user_id' => $target->id, 'kind' => $kind, 'basis' => $basis]);
    }

    private function delegatedKind(User $actor, Player $player): string
    {
        // A mutable DOB cannot turn an adult self-approved profile into delegating guardian authority.
        $kind = PlayerFamilyRelationship::where('player_id', $player->id)->where('user_id', $actor->id)->whereNull('revoked_at')->value('kind');
        return $kind === 'guardian' && $this->minor($player) ? 'guardian' : 'family';
    }

    /** Called inside the canonical unlink transaction, after locking this player. */
    public function revokeMetadata(User $actor, User $target, Player $player): void
    {
        PlayerFamilyRelationship::where('player_id', $player->id)->where('user_id', $target->id)->whereNull('revoked_at')->update(['revoked_at' => now()]);
        PlayerAccessRequest::where('player_id', $player->id)->where('status', 'pending')
            ->where(fn ($q) => $q->where('created_by', $target->id)->orWhere('target_user_id', $target->id)->orWhere('email', $this->email($target)))
            ->update(['status' => 'cancelled', 'decided_by' => $actor->id, 'decided_at' => now()]);
        $this->audit($actor, $player, 'player.family-access-revoked', ['target_user_id' => $target->id]);
    }

    public function cancel(User $actor, PlayerAccessRequest $access): void
    {
        DB::transaction(function () use ($actor, $access) {
            $player = Player::whereKey($access->player_id)->lockForUpdate()->firstOrFail();
            $access = PlayerAccessRequest::whereKey($access->id)->lockForUpdate()->firstOrFail();
            abort_unless((int) $access->created_by === (int) $actor->id || app(PlayerRelationshipAccess::class)->staff($actor), 403);
            if ($access->status !== 'pending') return;
            $access->update(['status' => 'cancelled', 'decided_by' => $actor->id, 'decided_at' => now()]);
            $this->audit($actor, $player, 'player.access-cancelled', ['access_reference' => $access->reference]);
        }, 3);
    }

    private function assertPending(PlayerAccessRequest $access): void
    {
        abort_unless($access->status === 'pending' && $access->expires_at->isFuture(), 409, 'This access link has expired or is no longer pending.');
    }

    private function assertKind(Player $player, ?string $kind): void
    {
        if (!in_array($kind, ['guardian', 'self', 'family'], true) || ($kind === 'guardian' && !$this->minor($player))) {
            throw ValidationException::withMessages(['kind' => 'Choose the verified relationship. Adult or unknown-age profiles require self or family access.']);
        }
    }

    private function assertReason(?string $reason): void
    {
        if (mb_strlen(trim((string) $reason)) < 5) throw ValidationException::withMessages(['reason' => 'Record how the relationship and authority were verified.']);
    }

    private function audit(User $actor, Player $player, string $action, array $metadata): void
    {
        if (!app(AuditWriter::class)->record(['category' => 'authorization', 'action' => $action, 'actor' => $actor, 'subject' => $player, 'metadata' => $metadata], true)) {
            throw new \RuntimeException('The access audit could not be saved. No access was changed.');
        }
    }
}
