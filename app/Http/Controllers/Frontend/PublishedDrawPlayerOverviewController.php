<?php

namespace App\Http\Controllers\Frontend;

use App\Http\Controllers\Controller;
use App\Models\Draw;
use App\Services\Performance\{PlayerRatingReadScope, PublishedDrawPlayerOverview};
use Illuminate\Http\Request;

class PublishedDrawPlayerOverviewController extends Controller
{
    public function context(Request $request, int $draw, PublishedDrawPlayerOverview $overview)
    {
        $remembered = filter_var($request->session()->get('my_tennis.selected_player'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) ?: null;
        return response()->json($overview->context($request->user(), Draw::query()->findOrFail($draw), $remembered));
    }

    public function show(Request $request, int $draw, int $player, PublishedDrawPlayerOverview $overview)
    {
        $request->validate(['selected_player' => 'nullable|integer|min:1', 'preview' => 'nullable|boolean',
            'slot' => ['nullable', 'string', 'max:80', 'regex:/^[1-9][0-9]*:(home|away):[0-9]+$/D'], 'registration' => 'nullable|integer|min:1']);
        return app(PlayerRatingReadScope::class)->run($request, function () use ($request, $draw, $player, $overview) {
            $card = $overview->card($request->user(), Draw::query()->findOrFail($draw), $player, $request->filled('selected_player') ? $request->integer('selected_player') : null, $request->boolean('preview'),
                $request->filled('slot') ? $request->string('slot')->toString() : null, $request->filled('registration') ? $request->integer('registration') : null);
            return response()->json(['html' => view('frontend.draw.partials.player-overview-card', compact('card'))->render()]);
        });
    }
}
