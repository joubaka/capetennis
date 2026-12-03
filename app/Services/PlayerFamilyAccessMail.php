<?php

namespace App\Services;

use App\Mail\BulkEventMail;
use App\Models\{BulkEmailLog, PlayerAccessRequest, PlayerFamilyRelationship, User};

/** All family access mail uses the managed, throttled outbox and current-state authorization. */
class PlayerFamilyAccessMail
{
    public function queue(PlayerAccessRequest $access, string $token): void
    {
        $this->dispatch($access, $access->email, ['purpose' => 'proof', 'token' => $token]);
    }

    public function queueReview(PlayerAccessRequest $access): void
    {
        // Bounded independently from the account dashboard; no contact fields establish authority.
        $managers = PlayerFamilyRelationship::where('player_id', $access->player_id)->whereNull('revoked_at')->with('user')->limit(100)->get();
        foreach ($managers as $manager) {
            if ($manager->user && (int) $manager->user_id !== (int) $access->target_user_id
                && app(PlayerFamilyAccessService::class)->canShare($manager->user, $access->player)) {
                $this->dispatch($access, app(PlayerFamilyAccessService::class)->email($manager->user), ['purpose' => 'review', 'reviewer_id' => $manager->user_id]);
            }
        }
    }

    private function dispatch(PlayerAccessRequest $access, string $email, array $payload): void
    {
        $payload += ['created_by' => $access->created_by, 'campaign_key' => 'family-access:'.$access->reference,
            'recipient_kind' => $payload['purpose'], 'manual_retry_only' => true];
        $stats = app(BulkMailDispatcher::class)->dispatch('player_family_access', $access, [['email' => $email]], $payload, atomicDatabaseQueue: true);
        // Review confirmation can be retried without mailing the same approver twice.
        if ($stats['queued'] !== 1 && $stats['duplicate'] !== 1) throw new \RuntimeException('The access email could not be saved. Nothing was changed.');
    }

    public function authorizedMailable(BulkEmailLog $log): ?BulkEventMail
    {
        if ($log->mail_type !== 'player_family_access' || $log->related_type !== PlayerAccessRequest::class) return null;
        $access = PlayerAccessRequest::with('player', 'creator')->find($log->related_id);
        if (!$access || !$access->player || !$access->creator || $access->status !== 'pending' || !$access->expires_at->isFuture()) return null;
        $service = app(PlayerFamilyAccessService::class);
        if ($access->type === 'invite' && !$service->canShare($access->creator, $access->player)) return null;
        if ($access->type === 'request' && $service->email($access->creator) !== $access->email) return null;
        if (($log->payload['purpose'] ?? null) === 'proof') {
            $token = (string) ($log->payload['token'] ?? '');
            if ($access->email_confirmed_at || $log->recipient_email !== $access->email || !hash_equals($access->token_hash, hash('sha256', $token))) return null;
            $url = route('player-access.confirm', ['access' => $access, 'token' => $token]);
            $subject = $access->type === 'invite' ? 'Invitation to share player access' : 'Confirm your player access request';
            $body = '<p>'.($access->type === 'invite' ? e($access->creator->name).' has invited you to share access to ' : 'You requested access to ')
                .e($access->player->full_name).'.</p><p><a href="'.e($url).'">Review and confirm</a></p>'
                .'<p>Sign in or create an account using the email address receiving this message. This link expires in seven days. Opening the link does not change access.</p>'
                .'<p>Player linking is free. Any active Plus membership is shared for this player; billing stays with the payer. Ignore this message if you did not expect it.</p>';
        } elseif (($log->payload['purpose'] ?? null) === 'review') {
            $reviewer = User::find($log->payload['reviewer_id'] ?? 0);
            if ($access->type !== 'request' || !$access->email_confirmed_at || !$reviewer
                || $log->recipient_email !== $service->email($reviewer) || !$service->canShare($reviewer, $access->player)) return null;
            $subject = 'Player access request awaiting review';
            $body = '<p>'.e($access->creator->name).' ('.e($access->email).') requested family access to '.e($access->player->full_name).'. Approval grants access to this account.</p>'
                .'<p>Only approve a person whose relationship you know.</p><p><a href="'.e(route('player-access.index')).'">Review player access</a></p>';
        } else return null;
        return (new BulkEventMail($subject, $body, 'Cape Tennis', config('mail.from.address'), config('mail.from.address')))
            ->with('player_family_access_log_id', $log->id);
    }
}
