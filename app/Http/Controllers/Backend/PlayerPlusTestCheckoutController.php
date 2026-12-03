<?php

namespace App\Http\Controllers\Backend;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Frontend\PlayerPlusController;
use App\Models\{Player, User};
use App\Services\Performance\PlayerPlusService;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

class PlayerPlusTestCheckoutController extends Controller
{
    public function show(Request $request, Player $player)
    {
        abort_unless($request->user()->hasRole('super-user'), 403);
        abort_unless(PlayerPlusService::superUserTestsReady(), 404);
        $data = $request->validate(['payer' => ['nullable', 'integer', 'exists:users,id']]);
        $payer = User::findOrFail($data['payer'] ?? $request->user()->id);
        return response()->view('frontend.player-plus.test-checkout', ['player' => $player, 'payer' => $payer,
            'token' => (string) Str::uuid(), 'termsVersion' => PlayerPlusController::TERMS_VERSION,
            'priceCents' => PlayerPlusService::SUPER_USER_TEST_PRICE_CENTS])->header('Cache-Control', 'private, no-store');
    }

    public function store(Request $request, Player $player, PlayerPlusService $service)
    {
        abort_unless($request->user()->hasRole('super-user'), 403);
        $data = $request->validate(['request_token' => ['required', 'uuid'], 'confirm' => ['required', 'accepted'],
            'payer_id' => ['required', 'integer', 'exists:users,id'],
            'terms_version' => ['required', \Illuminate\Validation\Rule::in([PlayerPlusController::TERMS_VERSION])],
            'price' => ['prohibited'], 'price_cents' => ['prohibited'], 'quoted_price_cents' => ['prohibited'],
            'plan' => ['prohibited'], 'payment_method' => ['prohibited'], 'super_user_test' => ['prohibited'],
            'recurring_consent' => ['prohibited'], 'wallet_consent' => ['prohibited'], 'user_id' => ['prohibited'], 'player_id' => ['prohibited']]);
        $payer = User::findOrFail($data['payer_id']);
        $order = $service->startSuperUserTest($player, $request->user(), $payer, $data['request_token'], $data['terms_version']);
        return response()->view('frontend.player-plus.test-checkout-created', compact('order', 'player', 'payer'))->header('Cache-Control', 'private, no-store');
    }
}
