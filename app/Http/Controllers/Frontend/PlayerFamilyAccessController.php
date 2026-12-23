<?php

namespace App\Http\Controllers\Frontend;

use App\Http\Controllers\Controller;
use App\Models\{Player, PlayerAccessRequest, PlayerFamilyRelationship, User};
use App\Services\{MyTennisService, PlayerFamilyAccessService, PlayerRelationshipAccess};
use App\Services\PlayerIdentityService;
use App\Services\PlayerNumberService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class PlayerFamilyAccessController extends Controller
{
    public function index(Request $request, PlayerFamilyAccessService $service)
    {
        $actor = $request->user();
        $staff = app(PlayerRelationshipAccess::class)->staff($actor);
        $players = app(MyTennisService::class)->playersFor($actor);
        $relationshipKinds = PlayerFamilyRelationship::where('user_id', $actor->id)->whereIn('player_id', $players->modelKeys())->whereNull('revoked_at')->pluck('kind', 'player_id')->all();
        $shareableIds = $players->filter(fn ($player) => $service->canShare($actor, $player))->modelKeys();
        $pending = PlayerAccessRequest::with(['player', 'creator'])->where('status', 'pending')->where('expires_at', '>', now())
            ->where(fn ($q) => $q->where('created_by', $actor->id)->orWhere('email', $service->email($actor)))
            ->latest('id')->paginate(20, ['*'], 'access_page');
        $reviews = PlayerAccessRequest::with(['player', 'creator'])->where('type', 'request')->where('status', 'pending')
            ->whereNotNull('email_confirmed_at')->where('expires_at', '>', now())
            ->when(!$staff, fn ($q) => $q->whereIn('player_id', $shareableIds)->where('created_by', '!=', $actor->id))
            ->latest('id')->paginate(20, ['*'], 'review_page');
        $selected = $request->integer('player') ? Player::select('id', 'name', 'surname')->find($request->integer('player')) : null;
        $plusIds = app(\App\Services\Performance\PlayerPlusEntitlement::class)->activePlayers()->whereIn('players.id', $players->modelKeys())->pluck('players.id')->all();
        return response()->view('frontend.my-tennis.player-access', compact('players', 'shareableIds', 'pending', 'reviews', 'selected', 'staff', 'plusIds', 'relationshipKinds'))
            ->header('Cache-Control', 'private, no-store')->header('Referrer-Policy', 'no-referrer');
    }

    public function store(Request $request, PlayerFamilyAccessService $service)
    {
        $data = $request->validate(['player_id' => ['required', 'integer', 'exists:players,id'], 'type' => ['required', 'in:invite,request'],
            'email' => ['nullable', 'required_if:type,invite', 'email:rfc', 'max:255']]);
        $service->create($request->user(), Player::findOrFail($data['player_id']), $data['type'], $data['email'] ?? null);
        if ($request->expectsJson()) return response()->json(['message' => 'Check your email to confirm the access request. No player access has been granted yet.']);
        return redirect()->route('player-access.index')->with('success', $data['type'] === 'invite'
            ? 'Invitation saved. The other parent must sign in with the invited email and confirm it.'
            : 'Request saved. Check your email to confirm it, then an approved guardian or Cape Tennis support can review it.');
    }

    public function requestByNumber(
        Request $request,
        PlayerNumberService $numbers,
        PlayerIdentityService $identities,
        PlayerFamilyAccessService $family,
        PlayerRelationshipAccess $relationships,
    ) {
        $data = $request->validateWithBag('playerNumberLookup', [
            'ct_number' => ['required', 'string', 'regex:/^CT-[0-9]{7}$/iD'],
            'ct_first_name' => ['required', 'string', 'max:255'],
            'ct_surname' => ['required', 'string', 'max:255'],
            'ct_birth_date' => ['required', 'date_format:Y-m-d'],
        ]);

        $actor = $request->user();
        $number = strtoupper($data['ct_number']);
        $linked = DB::transaction(function () use ($data, $number, $actor, $numbers, $identities, $family, $relationships) {
            $match = $numbers->findByNumber($number);
            $player = $match ? Player::whereKey($match->id)->lockForUpdate()->first() : null;
            if ($player && $relationships->related($actor, $player)) {
                return $player;
            }

            // Mailbox proof names the player, so an unlinked requester must already know their identity.
            if (! $player || ! $identities->matches($player, $data['ct_first_name'], $data['ct_surname'], $data['ct_birth_date'])) {
                throw ValidationException::withMessages([
                    'ct_number' => 'We could not match those details. Check the CT number, name and date of birth, or contact Cape Tennis support.',
                ])->errorBag('playerNumberLookup');
            }

            $family->create($actor, $player, 'request');

            return null;
        }, 3);

        if ($linked) {
            return redirect()->route('my.tennis.player-number.show', $linked);
        }

        return redirect()->route('player-access.index')->with('success', 'Check your email to confirm the access request. Cape Tennis or an authorized guardian then reviews it.');
    }

    public function showConfirmation(Request $request, PlayerAccessRequest $access, PlayerFamilyAccessService $service)
    {
        $token = (string) $request->query('token');
        $service->assertRecipient($request->user(), $access, $token);
        abort_unless($access->expires_at->isFuture() && in_array($access->status, ['pending', 'accepted'], true), 410, 'This access link is no longer available.');
        return response()->view('frontend.my-tennis.player-access-confirm', compact('access', 'token'))
            ->header('Cache-Control', 'private, no-store')->header('Referrer-Policy', 'no-referrer');
    }

    public function confirm(Request $request, PlayerAccessRequest $access, PlayerFamilyAccessService $service)
    {
        $data = $request->validate(['token' => ['required', 'string', 'size:64']]);
        $service->confirm($request->user(), $access, $data['token']);
        return redirect()->route('player-access.index')->with('success', $access->type === 'invite'
            ? 'Player linked. Any active Plus access for this player is now shared; billing stays with the payer.'
            : 'Email confirmed. Your request is awaiting guardian or support approval.');
    }

    public function decide(Request $request, PlayerAccessRequest $access, PlayerFamilyAccessService $service)
    {
        $data = $request->validate(['decision' => ['required', 'in:approve,decline'], 'kind' => ['nullable', 'in:guardian,self,family'], 'reason' => ['nullable', 'string', 'max:500']]);
        $service->decide($request->user(), $access, $data['decision'] === 'approve', $data['reason'] ?? null, $data['kind'] ?? null);
        return redirect()->route('player-access.index')->with('success', 'Access request '.($data['decision'] === 'approve' ? 'approved.' : 'declined.'));
    }

    public function verify(Request $request, PlayerFamilyAccessService $service)
    {
        abort_unless(app(PlayerRelationshipAccess::class)->staff($request->user()), 403);
        $data = $request->validate(['player_id' => ['required', 'integer', 'exists:players,id'], 'user_id' => ['required', 'integer', 'exists:users,id'],
            'kind' => ['required', 'in:guardian,self,family'], 'reason' => ['required', 'string', 'min:5', 'max:500']]);
        $service->verify($request->user(), Player::findOrFail($data['player_id']), User::findOrFail($data['user_id']), $data['kind'], $data['reason']);
        return redirect()->route('player-access.index')->with('success', 'Relationship verified. Guardian or player-self authority can now share this player.');
    }

    public function cancel(Request $request, PlayerAccessRequest $access, PlayerFamilyAccessService $service)
    {
        $service->cancel($request->user(), $access);
        return redirect()->route('player-access.index')->with('success', 'Pending access cancelled. You can create a fresh invitation or request.');
    }
}
