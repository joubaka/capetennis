<?php

namespace App\Http\Controllers\Frontend;

use App\Http\Controllers\Controller;
use App\Models\Player;
use App\Services\PlayerAchievementService;
use App\Services\PlayerRelationshipAccess;
use Illuminate\Http\Request;

class PlayerAchievementController extends Controller
{
    public function __invoke(Request $request, Player $player, PlayerRelationshipAccess $access, PlayerAchievementService $service)
    {
        abort_unless($access->canShareAchievements($request->user(), $player), 403);

        $cards = $service->forPlayer($player);
        $cards[] = [
            'key' => 'player',
            'title' => 'Cape Tennis player',
            'detail' => 'Proud to play tennis in the Cape',
            'date' => null,
        ];

        return response()->view('frontend.my-tennis.achievements', compact('player', 'cards'))
            ->header('Cache-Control', 'private, no-store')
            ->header('X-Robots-Tag', 'noindex, nofollow');
    }
}
