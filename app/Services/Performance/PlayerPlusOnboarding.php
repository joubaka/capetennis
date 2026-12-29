<?php

namespace App\Services\Performance;

use App\Models\PlayerPlusOrder;

class PlayerPlusOnboarding
{
    public function eligible(PlayerPlusOrder $order): bool
    {
        if ($order->subscription_order_id || $order->super_user_test || $order->reconciliation_reason
            || ! $order->term_starts_at?->lte(now()) || ! $order->term_ends_at?->isFuture()
            || ! $order->user || ! $order->player || ! $order->hasVerifiedSettlement()
            || ! $order->currentMembership()->where('player_id', $order->player_id)
                ->where('starts_at', '<=', now())->where('ends_at', $order->term_ends_at)->exists()
            || ! app(PlayerPlusEntitlement::class)->forPlayer($order->user, $order->player)
            || ! app(PlayerRatingAccess::class)->allows($order->user, $order->player)) {
            return false;
        }

        if ($order->isRecurring() && ! $order->subscription()->where('status', 'active')
            ->whereNull('cancellation_requested_at')->whereNull('cancelled_at')->exists()) {
            return false;
        }

        // A new checkout after a lapse is still a returning payer for this player.
        return ! PlayerPlusOrder::verifiedSettlement()->where('player_id', $order->player_id)
            ->where('user_id', $order->user_id)->where('super_user_test', false)
            ->whereKeyNot($order->id)->where('activated_at', '<=', $order->activated_at)->exists();
    }

    public function acceptedWelcome($logs)
    {
        return $logs->whereIn('mail_type', ['player_plus_activation', 'player_plus_welcome'])
            ->where('payload->onboarding', true)->where('status', 'sent')
            ->where('evidence_status', 'server_accepted')->whereNotNull('accepted_at');
    }

    public function content(PlayerPlusOrder $order, string $kind): ?array
    {
        if (! $this->eligible($order)) {
            return null;
        }
        $email = mb_strtolower(trim((string) $order->user->email));
        if (! filter_var($email, FILTER_VALIDATE_EMAIL)) {
            return null;
        }
        if ($kind === 'welcome') {
            // Historical orders require an accepted ordinary receipt to this same account.
            $receipt = $order->mailLogs()->where('mail_type', 'player_plus_activation')
                ->where('status', 'sent')->where('evidence_status', 'server_accepted')
                ->whereNotNull('accepted_at')->where('recipient_email', $email)->first();
            if (! $receipt || ($receipt->payload['onboarding'] ?? false)) {
                return null;
            }
        } elseif ($kind === 'follow_up') {
            if (! config('plus_onboarding.enabled') || ! $this->acceptedWelcome($order->mailLogs())
                ->where('recipient_email', $email)->where('accepted_at', '<=', now()->subHours(72))->exists()) {
                return null;
            }
        } elseif ($kind !== 'activation' || ! config('plus_onboarding.enabled')) {
            return null;
        }

        $name = $order->user->name;
        $revision = $order->term_ends_at->toIso8601String();
        $subject = match ($kind) {
            'activation' => 'Welcome to Cape Tennis Plus · Payment confirmed · P'.$order->id,
            'welcome' => 'Welcome to Cape Tennis Plus · Your first steps',
            'follow_up' => 'How to read your Cape Tennis Rating',
        };
        $body = view('emails.player-plus-onboarding', compact('order', 'kind'))->render();
        $content = compact('name', 'email', 'revision', 'subject', 'body');
        $content['fingerprint'] = hash('sha256', json_encode([$order->id, $order->user_id, $order->player_id, $kind, $content], JSON_THROW_ON_ERROR));
        $content['onboarding'] = true;

        return $content;
    }
}
