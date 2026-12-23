<?php

namespace App\Http\Controllers\Backend;

use App\Http\Controllers\Controller;
use App\Models\Player;
use App\Services\{PlayerDuplicateService, PlayerNumberService};
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class PlayerNumberReviewController extends Controller
{
    public function index(Request $request, PlayerNumberService $numbers, PlayerDuplicateService $duplicates)
    {
        $lookup = strtoupper(trim($request->string('number')->toString()));
        $match = $lookup === '' ? null : $numbers->findByNumber($lookup);
        $reviews = DB::table('player_number_reviews as reviews')
            ->join('players', 'players.id', '=', 'reviews.player_id')
            ->select('reviews.*', 'players.name', 'players.surname', 'players.dateOfBirth')
            ->oldest('requested_at')->orderBy('player_id')->paginate(20);

        $selected = $match ?? Player::find($request->integer('player'));
        $pairs = $selected ? $duplicates->unresolvedForPlayer($selected) : collect();
        $number = $selected ? $numbers->activeNumber($selected) : null;

        return response()->view('backend.superadmin.player-number-reviews', [
            'reviews' => $reviews, 'selected' => $selected, 'pairs' => $pairs, 'lookup' => $lookup, 'match' => $match,
            'snapshot' => $selected ? $numbers->snapshot($selected) : null,
            'number' => $number,
            'replacementSnapshot' => $selected ? $numbers->replacementSnapshot($selected, $number) : null,
        ])->header('Cache-Control', 'private, no-store');
    }

    public function replace(Request $request, Player $player, PlayerNumberService $numbers)
    {
        $data = $request->validate([
            'replacement_snapshot' => ['required', 'string', 'size:64'],
            'replacement_reason' => ['required', 'string', 'min:5', 'max:500'],
        ]);
        $number = $numbers->replaceAfterBirthYearCorrection($player, $request->user(), $data['replacement_snapshot'], $data['replacement_reason']);

        return redirect()->route('superadmin.player-numbers.index', ['player' => $player->id])
            ->with('status', "The current Cape Tennis number is {$number}.");
    }

    public function confirm(Request $request, Player $player, PlayerNumberService $numbers)
    {
        $data = $request->validate([
            'snapshot' => ['required', 'string', 'size:64'],
            'reason' => ['required', 'string', 'min:5', 'max:500'],
        ]);
        $number = $numbers->submit($player, $request->user(), $data['snapshot'], staffReason: $data['reason']);

        return redirect()->route('superadmin.player-numbers.index', ['player' => $player->id])
            ->with('status', $number ? 'Player profile confirmed.' : 'The profile still requires review.');
    }
}
