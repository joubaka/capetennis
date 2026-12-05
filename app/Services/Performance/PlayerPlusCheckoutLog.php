<?php

namespace App\Services\Performance;

use App\Models\PlayerPlusOrder;
use Illuminate\Support\Facades\Log;
use Throwable;

/** Diagnostic observations only: neither browser navigation nor file logs prove payment. */
class PlayerPlusCheckoutLog
{
    public function order(string $stage, PlayerPlusOrder $order, bool $afterCommit = false): void
    {
        if (! in_array($stage, ['checkout_created', 'handoff_prepared', 'launch_response_prepared',
            'browser_cancel_return', 'browser_success_return', 'checkout_expired', 'checkout_cancelled',
            'membership_activated', 'payment_reconciliation_required'], true)) return;

        try {
            // Capture primitive values now: later changes must not rewrite an earlier stage.
            $context = ['order_id' => (int) $order->id, 'player_id' => (int) $order->player_id,
                'payer_id' => (int) $order->user_id, 'price_cents' => (int) $order->price_cents,
                'observed_at' => now()->toIso8601String(),
                'plan' => in_array($order->plan, ['annual', 'monthly', 'annual_recurring'], true) ? $order->plan : null,
                'status' => in_array($order->status, ['pending', 'completed', 'cancelled', 'expired', 'reconciliation_required'], true) ? $order->status : null,
                'handoff_prepared_at' => $order->payfast_handed_off_at?->toIso8601String(),
                'expires_at' => $order->expires_at?->toIso8601String(),
                'observation' => str_starts_with($stage, 'browser_') ? 'unverified_browser_navigation' : 'server_state'];
            if ($afterCommit) {
                $order->getConnection()->afterCommit(function () use ($stage, $context, $order): void {
                    try {
                        // Canonical expiry first cancels reservations, then saves expired in
                        // the same transaction. Do not report its intermediate cancelled state.
                        if (in_array($stage, ['checkout_cancelled', 'checkout_expired'], true)
                            && $order->newQuery()->whereKey($context['order_id'])->value('status') !== $context['status']) return;
                        $this->write($stage, $context);
                    } catch (Throwable) {
                        // Final-state lookup is diagnostic only and must also fail open.
                    }
                });
            } else {
                $this->write($stage, $context);
            }
        } catch (Throwable) {
            // A diagnostics failure cannot affect checkout, settlement, or rollback.
        }
    }

    /** Receives only the early middleware's bounded, explicitly unverified identifiers. */
    public function callback(string $stage, array $context): void
    {
        if (! in_array($stage, ['callback_ingress', 'callback_outcome'], true)) return;
        $safe = ['observation' => 'unverified_callback_transport'];
        foreach (['correlation_id', 'endpoint', 'unverified_order_id', 'unverified_provider_reference'] as $key) {
            $value = $context[$key] ?? null;
            $safe[$key] = is_string($value) && preg_match('/\A[A-Za-z0-9_-]{1,64}\z/D', $value) ? $value : null;
        }
        foreach (['http_status', 'inferred_http_status'] as $key) {
            if (isset($context[$key]) && is_int($context[$key])) $safe[$key] = $context[$key];
        }
        // Exception messages, request bodies, signatures, tokens and contacts are never copied.
        $this->write($stage, $safe);
    }

    public function request(string $stage, array $context): void
    {
        if (! in_array($stage, ['request_ingress', 'request_outcome'], true)) return;
        $safe = ['observation' => 'unverified_checkout_request'];
        foreach (['correlation_id', 'operation', 'unverified_order_id', 'unverified_player_id'] as $key) {
            $value = $context[$key] ?? null;
            $safe[$key] = is_string($value) && preg_match('/\A[A-Za-z0-9_-]{1,64}\z/D', $value) ? $value : null;
        }
        foreach (['http_status', 'inferred_http_status'] as $key) {
            if (isset($context[$key]) && is_int($context[$key])) $safe[$key] = $context[$key];
        }
        $class = $context['exception_class'] ?? null;
        if (is_string($class) && preg_match('/\A[A-Za-z0-9_\\\\]{1,180}\z/D', $class)) $safe['exception_class'] = $class;
        $this->write($stage, $safe);
    }

    protected function write(string $stage, array $context): void
    {
        try {
            Log::build(['driver' => 'daily', 'days' => 30, 'path' => storage_path('logs/player-plus-checkouts.log')])
                ->info('player-plus.checkout.'.$stage, $context);
        } catch (Throwable) {
            // File-only, best-effort diagnostics: never use a database or mail fallback.
        }
    }
}
