<?php

namespace App\Http\Controllers\Frontend;

use App\Http\Controllers\Controller;
use App\Models\Draw;
use App\Services\Performance\{PlayerRatingReadScope, PublishedDrawPlayerOverview};
use Illuminate\Http\Request;

class PublishedDrawPlayerOverviewController extends Controller
{
    public function context(Request $request, Draw $draw, PublishedDrawPlayerOverview $overview)
    {
        return response()->json($overview->context($request->user(), $draw));
    }

    public function show(Request $request, Draw $draw, int $player, PublishedDrawPlayerOverview $overview)
    {
        $request->validate(['selected_player' => 'nullable|integer|min:1', 'preview' => 'nullable|boolean']);
        return app(PlayerRatingReadScope::class)->run($request, function () use ($request, $draw, $player, $overview) {
            $card = $overview->card($request->user(), $draw, $player, $request->filled('selected_player') ? $request->integer('selected_player') : null, $request->boolean('preview'));
            return response()->json(['html' => view('frontend.draw.partials.player-overview-card', compact('card'))->render()]);
        });
    }
}
