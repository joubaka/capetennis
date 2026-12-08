<?php

namespace App\Services;

use App\Models\RegistrationOrder;
use Illuminate\Http\Request;

class RegistrationTermsConsent
{
    private const SESSION_KEY = 'registration_terms_consents';

    public function accepted(Request $request, RegistrationOrder $order): bool
    {
        if (! $request->hasSession() || ! $request->user() || (int) $request->user()->id !== (int) $order->user_id) {
            return false;
        }

        $consent = $request->session()->get(self::SESSION_KEY.'.'.$order->id);

        return is_array($consent)
            && ($consent['expires_at'] ?? 0) > now()->timestamp
            && hash_equals($this->fingerprint($order), (string) ($consent['fingerprint'] ?? ''));
    }

    public function remember(Request $request, RegistrationOrder $order): void
    {
        abort_unless($request->user() && (int) $request->user()->id === (int) $order->user_id, 403);
        $request->validate(['terms_accepted' => ['required', 'accepted']]);
        $consents = array_filter($request->session()->get(self::SESSION_KEY, []), fn ($consent) => ($consent['expires_at'] ?? 0) > now()->timestamp);
        $consents[$order->id] = [
            'fingerprint' => $this->fingerprint($order),
            'expires_at' => now()->addMinutes(30)->timestamp,
        ];
        $request->session()->put(self::SESSION_KEY, array_slice($consents, -20, null, true));
    }

    public function validate(Request $request, RegistrationOrder $order): void
    {
        if (! $this->accepted($request, $order)) {
            $request->validate(['terms_accepted' => ['required', 'accepted']]);
            $this->remember($request, $order);
        }
    }

    private function fingerprint(RegistrationOrder $order): string
    {
        $order->loadMissing('items.category_event.event');
        $items = $order->items->sortBy('id')->map(fn ($item) => [
            $item->id, $item->registration_id, $item->player_id, $item->category_event_id,
            number_format((float) $item->item_price, 2, '.', ''),
        ])->values()->all();
        $terms = $order->items->map(fn ($item) => view('frontend.partials.registration-terms', [
            'refundTermsEvent' => $item->category_event?->event,
        ])->render())->unique()->values()->all();

        return hash('sha256', json_encode([$order->id, $order->user_id, $items, $terms], JSON_THROW_ON_ERROR));
    }
}
