<?php

namespace App\Services;

use App\Domain\Payments\Services\CheckoutExpiryPolicy;
use App\Models\{CategoryAdjustment, ClothingOrder, PayfastOnsiteAttempt, PlayerPlusOrder, RegistrationOrder, TeamPaymentOrder};
use Illuminate\Support\Facades\{DB, Http};
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class PayfastOnsiteService
{
    public function form(array $fields, string $mode): string
    {
        abort_unless(auth()->check(), 403);
        $token = Str::random(48);
        $attempts = array_slice(session('payfast_onsite', []), -19, null, true);
        $attempts[$token] = ['fields' => $fields, 'mode' => $mode, 'payer' => auth()->id(), 'issued' => now()->timestamp];
        session(['payfast_onsite' => $attempts]);

        return '<form id="payfastForm" method="post" action="'.e(route('payfast.onsite')).'">'.csrf_field()
            .'<input type="hidden" name="checkout_token" value="'.e($token).'"></form>';
    }

    public function start(string $token): array
    {
        $attempt = session('payfast_onsite.'.$token);
        abort_unless(is_array($attempt) && $attempt['payer'] === auth()->id(), 403);
        abort_unless($attempt['issued'] > now()->subMinutes(30)->timestamp, 409, 'This payment link has expired. Check your order before trying again.');
        $fields = $attempt['fields'];
        abort_unless(in_array($attempt['mode'], ['live', 'sandbox'], true), 409);
        $fields['email_address'] = trim((string) auth()->user()->email);
        if (! filter_var($fields['email_address'], FILTER_VALIDATE_EMAIL) || blank($fields['merchant_id'] ?? null)
            || blank($fields['merchant_key'] ?? null)) $this->unavailable();
        abort_unless((int) ($fields['custom_int4'] ?? 0) === auth()->id(), 409);
        $class = match ($fields['custom_str5'] ?? '') {
            'TeamOrder' => TeamPaymentOrder::class,
            'PlayerPlus' => PlayerPlusOrder::class,
            'ClothingOrder' => ClothingOrder::class,
            'CategoryAdjustment' => CategoryAdjustment::class,
            '', null => RegistrationOrder::class,
            default => abort(409),
        };

        $claim = DB::transaction(function () use ($class, $fields, $attempt) {
            $order = $class::lockForUpdate()->findOrFail($fields['custom_int5'] ?? 0);
            abort_unless((int) $order->user_id === auth()->id(), 403);
            abort_if($order->pay_status || $order->payfast_paid || $order->wallet_debited || $order->payfast_pf_payment_id || $order->withdrawn_at
                || in_array($order->status, ['cancelled', 'expired', 'completed', 'reconciliation_required'], true)
                || in_array($order->collection_status, ['cancelled', 'expired', 'paid_privately'], true), 409);
            if ($order instanceof PlayerPlusOrder || $order instanceof CategoryAdjustment) {
                abort_unless($order->status === 'pending' && $order->expires_at?->isFuture() && $order->payfast_handed_off_at, 409);
                if ($order instanceof PlayerPlusOrder && $order->isRecurring()) {
                    abort_unless($order->recurring_consented_at && (int) ($fields['subscription_type'] ?? 0) === 1, 409);
                }
            } elseif (! $order instanceof ClothingOrder) {
                abort_unless($order->payfast_handed_off_at && ! CheckoutExpiryPolicy::isExpired($order), 409);
            } else {
                abort_unless($order->status === 'pending' && $order->created_at->gt(now()->subMinutes(30)), 409);
            }
            $due = $order instanceof PlayerPlusOrder ? $order->price_cents / 100 : $order->payfast_amount_due;
            if ($order instanceof CategoryAdjustment) abort_unless((float) $order->difference === (float) $due, 409);
            abort_unless(number_format((float) $due, 2, '.', '') === (string) $fields['amount'] && $due > 0, 409);
            if (! $order instanceof RegistrationOrder && ! $order instanceof PlayerPlusOrder) {
                abort_unless((int) ($fields['custom_int3'] ?? 0) === (int) $order->event_id, 409);
            }
            if ($order instanceof RegistrationOrder) {
                $first = $order->items()->with('category_event')->first();
                abort_unless($first && (int) ($fields['custom_int3'] ?? 0) === (int) $first->category_event?->event_id
                    && (int) ($fields['custom_int2'] ?? 0) === (int) $first->player_id, 409);
                abort_unless(number_format($order->items()->sum('item_price') - $order->wallet_reserved, 2, '.', '') === (string) $fields['amount'], 409);
            } else {
                $playerId = $order instanceof TeamPaymentOrder ? $order->effective_player_id : $order->player_id;
                abort_unless((int) ($fields['custom_int2'] ?? 0) === (int) $playerId, 409);
            }

            // One provider request per immutable handoff, across tabs and sessions.
            // Keep uncertain attempts blocked: a timeout is not proof of rejection.
            $clock = $order->payfast_handed_off_at ?? $order->created_at;
            $key = hash('sha256', $class.':'.$order->id.':'.$clock?->format('c').':'.$attempt['mode']);
            $existing = PayfastOnsiteAttempt::where('handoff_key', $key)->first();
            if ($existing) {
                if ($existing->result) return ['result' => $existing->result];
                $this->unavailable();
            }
            return ['record' => PayfastOnsiteAttempt::create(['handoff_key' => $key])];
        });
        if (isset($claim['result'])) return $claim['result'];
        $record = $claim['record'];

        $ordered = [];
        foreach (['merchant_id', 'merchant_key', 'return_url', 'cancel_url', 'notify_url', 'email_address', 'amount', 'item_name',
            'custom_int1', 'custom_int2', 'custom_int3', 'custom_int4', 'custom_int5',
            'custom_str1', 'custom_str2', 'custom_str3', 'custom_str4', 'custom_str5',
            'subscription_type', 'billing_date', 'recurring_amount', 'frequency', 'cycles'] as $name) {
            if (array_key_exists($name, $fields)) $ordered[$name] = $fields[$name];
        }
        $fields = $ordered;
        $fields = array_filter($fields, fn ($value) => $value !== null && $value !== '');
        // Onsite uses checkout field order, not alphabetically sorted API headers.
        $passphrase = $attempt['mode'] === 'sandbox'
            ? (config('services.payfast.passphrase_sandbox') ?: config('services.payfast.passphrase'))
            : (config('services.payfast.passphrase_live') ?: config('services.payfast.passphrase'));
        $signed = $fields;
        if (filled($passphrase)) $signed['passphrase'] = trim($passphrase);
        $fields['signature'] = md5(http_build_query($signed));
        $host = $attempt['mode'] === 'sandbox' ? 'sandbox.payfast.co.za' : 'www.payfast.co.za';
        try {
            $response = Http::asForm()->connectTimeout(5)->timeout(15)->withOptions(['allow_redirects' => false])
                ->post('https://'.$host.'/onsite/process', $fields);
            $uuid = $response->json('uuid');
            if (! $response->successful() || ! is_string($uuid) || ! preg_match('/\A[a-zA-Z0-9-]{1,100}\z/', $uuid)) $this->unavailable();
        } catch (\Throwable) {
            $this->unavailable();
        }
        $result = ['uuid' => $uuid, 'engine' => 'https://'.$host.'/onsite/engine.js',
            'return_url' => $fields['return_url'], 'cancel_url' => $fields['cancel_url']];
        $record->update(['result' => $result]);
        return $result;
    }

    private function unavailable(): never
    {
        throw ValidationException::withMessages(['payment' => 'PayFast could not be opened safely. Check your order and payment status before trying another payment.']);
    }
}
