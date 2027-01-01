<?php

namespace App\Http\Controllers\Backend;

use App\Http\Controllers\Controller;
use App\Models\Player;
use App\Services\{PlayerDuplicateService, PlayerNumberRequirement, PlayerNumberService};
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class PlayerNumberReviewController extends Controller
{
    public function requirement(Request $request, PlayerNumberRequirement $requirement)
    {
        $data = $request->validate([
            'enabled' => ['required', 'boolean'],
            'revision' => ['required', 'string', 'max:36'],
        ]);
        $requirement->change($request->user(), (bool) $data['enabled'], $data['revision']);

        return redirect()->route('superadmin.player-numbers.index')
            ->with('status', $data['enabled'] ? 'CT numbers are now required for new entries.' : 'CT numbers are now optional.');
    }

    public function index(Request $request, PlayerNumberService $numbers, PlayerDuplicateService $duplicates, PlayerNumberRequirement $requirement)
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

        $missing = DB::table('players as p')->whereNotExists(fn ($q) => $q->selectRaw('1')
            ->from('player_numbers')->whereColumn('active_player_id', 'p.id'));
        // Same current relationship, minority and expiry checks as PlayerFamilyAccessService::canShare.
        $needsAccess = (clone $missing)->whereNotExists(fn ($q) => $q->selectRaw('1')
            ->from('player_family_relationships as f')->join('users as u', 'u.id', '=', 'f.user_id')
            ->whereColumn('f.player_id', 'p.id')->whereNull('f.revoked_at')
            ->where(fn ($q) => $q->whereColumn('f.user_id', 'p.userId')
                ->orWhereExists(fn ($q) => $q->selectRaw('1')->from('user_players')
                    ->whereColumn('user_id', 'f.user_id')->whereColumn('player_id', 'p.id')))
            ->where(fn ($q) => $q->where('f.kind', 'self')
                ->orWhere(fn ($q) => $q->where('f.kind', 'guardian')->where('f.guardian_until', '>', now())
                    ->where('p.dateOfBirth', '>', today()->subYearsNoOverflow(18)->toDateString())
                    ->where('p.dateOfBirth', '<', today()->toDateString()))));
        $list = match ($request->query('list')) {
            'access' => clone $needsAccess,
            'missing' => clone $missing,
            default => null,
        };

        return response()->view('backend.superadmin.player-number-reviews', [
            'requirement' => $requirement->state(),
            'total' => Player::count(), 'missing' => $missing->count(), 'needsAccess' => $needsAccess->count(),
            'profiles' => $list?->orderBy('p.surname')->orderBy('p.name')->orderBy('p.id')
                ->paginate(20, ['p.id', 'p.name', 'p.surname'], 'profiles')->appends(['list' => $request->query('list')]),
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
