<?php

namespace App\Http\Controllers\Frontend;

use App\Http\Controllers\Controller;
use App\Models\{Player, PlayerFamilyRelationship};
use App\Services\{PlayerFamilyAccessService, PlayerNumberService, PlayerRelationshipAccess};
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class PlayerNumberController extends Controller
{
    public function show(Request $request, Player $player, PlayerNumberService $numbers, PlayerFamilyAccessService $family)
    {
        abort_unless(app(PlayerRelationshipAccess::class)->related($request->user(), $player), 403);
        abort_if(PlayerFamilyRelationship::where('player_id', $player->id)
            ->where('user_id', $request->user()->id)->whereNull('revoked_at')->where('kind', 'staff_preview')->exists(), 403);
        $canConfirm = $family->canShare($request->user(), $player);
        $number = $numbers->activeNumber($player);
        $pending = DB::table('player_number_reviews')->where('player_id', $player->id)->exists();
        $snapshot = $numbers->snapshot($player);
        $registration = $request->boolean('registration');

        return response()->view('frontend.my-tennis.player-number', compact('player', 'number', 'pending', 'canConfirm', 'snapshot', 'registration'))
            ->header('Cache-Control', 'private, no-store');
    }

    public function store(Request $request, Player $player, PlayerNumberService $numbers)
    {
        $data = $request->validate([
            'snapshot' => ['required', 'string', 'size:64'],
            'action' => ['required', 'in:confirm,correction'],
        ]);
        $numbers->submit($player, $request->user(), $data['snapshot'], $data['action'] === 'correction');

        return redirect()->route('my.tennis.player-number.show', [
            'player' => $player,
            'registration' => $request->boolean('registration') ? 1 : null,
        ]);
    }
}
