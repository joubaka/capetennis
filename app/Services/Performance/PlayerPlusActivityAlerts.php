<?php

namespace App\Services\Performance;

use App\Mail\BulkEventMail;
use App\Models\BulkEmailLog;
use App\Models\PlayerPlusOrder;
use App\Models\User;
use App\Services\BulkMailDispatcher;
use Illuminate\Support\Facades\DB;

/** Live checkout transitions only. Historical receipt repairs must never notify staff. */
final class PlayerPlusActivityAlerts
{
    public static function afterCommit(PlayerPlusOrder $order, string $kind): void
    {
        if ($order->super_user_test || $order->subscription_order_id) {
            return;
        }

        $id = $order->id;
        DB::afterCommit(static function () use ($id, $kind) {
            try {
                app(self::class)->queue($id, $kind);
            } catch (\Throwable $error) {
                logger()->warning('CTR activity alert unavailable', ['order' => $id, 'kind' => $kind, 'exception' => $error::class]);
            }
        });
    }

    private function recipients()
    {
        return User::whereHas('roles', fn ($roles) => $roles->where('name', 'super-user')->where('guard_name', 'web'))
            ->pluck('email')->map(fn ($email) => mb_strtolower(trim((string) $email)))
            ->filter(fn ($email) => filter_var($email, FILTER_VALIDATE_EMAIL))->unique()->values();
    }

    private function queue(int $id, string $kind): void
    {
        $recipients = $this->recipients();
        if ($recipients->isEmpty()) {
            return;
        }

        DB::transaction(function () use ($id, $kind, $recipients) {
            $order = PlayerPlusOrder::lockForUpdate()->find($id);
            $type = 'player_plus_'.$kind;
            if (! $order || $order->mailLogs()->where('mail_type', $type)->exists() || ! ($content = $this->content($order, $kind))) {
                return;
            }
            app(BulkMailDispatcher::class)->dispatch($type, $order,
                $recipients->map(fn ($email) => ['email' => $email, 'name' => 'Cape Tennis Super User']),
                ['system_initiated' => true, 'manual_retry_only' => true, 'kind' => $kind,
                    'campaign_key' => $type.':'.$id, 'content_fingerprint' => $content['fingerprint']]);
        });
    }

    public function authorizedMailable(BulkEmailLog $log): ?BulkEventMail
    {
        $kind = $log->payload['kind'] ?? '';
        if (! in_array($kind, ['signup', 'incomplete'], true) || $log->mail_type !== 'player_plus_'.$kind
            || $log->related_type !== PlayerPlusOrder::class || ! $this->recipients()->containsStrict($log->recipient_email)) {
            return null;
        }
        $order = PlayerPlusOrder::find($log->related_id);
        if (! $order || ! ($content = $this->content($order, $kind))
            || ! hash_equals($content['fingerprint'], $log->payload['content_fingerprint'] ?? '')) {
            return null;
        }

        return (new BulkEventMail($content['subject'], $content['body'], config('mail.from.name', 'Cape Tennis'), 'support@capetennis.co.za'))
            ->with('player_plus_notification_log_id', $log->id);
    }

    private function content(PlayerPlusOrder $order, string $kind): ?array
    {
        if ($order->super_user_test || $order->subscription_order_id || filled($order->reconciliation_reason)
            || ! $order->user || ! $order->player) {
            return null;
        }
        if ($kind === 'signup') {
            if (! $order->hasVerifiedSettlement() || ! $order->term_ends_at) {
                return null;
            }
            $title = 'CTR activated';
        } elseif ($kind === 'incomplete') {
            if (! in_array($order->status, ['cancelled', 'expired'], true) || $order->activated_at || $order->pay_status
                || $order->payfast_paid || $order->wallet_debited || $order->payfast_pf_payment_id || $order->term_starts_at || $order->term_ends_at
                || \App\Models\Transaction::where('custom_str5', 'PlayerPlus')->where('custom_int5', $order->id)->exists()
                || DB::table('wallet_transactions')->where('source_type', PlayerPlusOrder::WALLET_SOURCE)->where('source_id', $order->id)->exists()
                || PlayerPlusOrder::where('player_id', $order->player_id)->where('id', '>', $order->id)->verifiedSettlement()->exists()) {
                return null;
            }
            $title = 'CTR checkout '.$order->status.' without activation';
        } else {
            return null;
        }

        $subject = $title.' · P'.$order->id;
        $body = '<p>'.e($order->user->name).' (account #'.e($order->user_id).') · '.e($order->player->full_name)
            .' (player #'.e($order->player_id).')</p><p>'.e($title).' · '.e(str_replace('_', ' ', $order->plan ?? 'annual')).'</p>'
            .'<p><a href="'.e(route('superadmin.player-plus.show', $order)).'">Review Player Plus order P'.e($order->id).'</a></p>';
        $fingerprint = hash('sha256', $subject.$body);

        return compact('subject', 'body', 'fingerprint');
    }
}
