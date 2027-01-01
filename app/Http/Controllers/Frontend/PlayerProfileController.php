<?php

namespace App\Http\Controllers\Frontend;

use App\Http\Controllers\Controller;
use App\Models\Player;
use App\Models\User;
use App\Services\PlayerIdentityService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Carbon\Carbon;

class PlayerProfileController extends Controller
{
    public function __construct(private readonly PlayerIdentityService $playerIdentity) {}

    /**
     * Show the form to create a new player profile.
     */
    public function create(Request $request)
    {
        $trialNomination = $this->trialNomination($request);

        return view('frontend.player.create-profile', compact('trialNomination'));
    }

    /**
     * Store a newly created player profile and attach it to the logged-in user.
     */
    public function storeNew(Request $request)
    {
        $validated = $request->validate([
            'name'        => 'required|string|max:255',
            'surname'     => 'required|string|max:255',
            'dateOfBirth' => 'required|date|before:today',
            'gender'      => 'required|in:1,2',
            'cellNr'      => 'nullable|string|max:50',
            'email'       => 'nullable|email|max:255',
            'email_2' => 'sometimes|nullable|email|max:255',
            'email_3' => 'sometimes|nullable|email|max:255',
        ], [
            'dateOfBirth.required' => 'Date of birth is required.',
            'dateOfBirth.before'   => 'Date of birth must be in the past.',
            'gender.required'      => 'Please select a gender.',
            'gender.in'            => 'Gender must be Male or Female.',
        ]);

        $user = auth()->user();

        $trialNomination = $this->trialNomination($request);
        if ($trialNomination) {
            $request->validate(['cellNr' => ['required', 'string', 'max:50']]);
            $result = app(\App\Services\InterprovincialTrials\NominationProfileService::class)->complete($trialNomination->id, $user, [
                'dateOfBirth' => $validated['dateOfBirth'], 'gender' => (int) $validated['gender'],
                'cellNr' => $validated['cellNr'] ?? null, 'email' => $validated['email'] ?? null,
                ...array_intersect_key($validated, array_flip(['email_2', 'email_3'])),
            ]);
            $request->session()->forget('trial_nomination_profile');

            $currentInvitation = \App\Models\InterprovincialTrialInvitation::where('event_id', $trialNomination->event_id)
                ->where('nomination_id', $trialNomination->id)->where('status', '!=', 'prepared')->latest('id')->first();
            if ($currentInvitation && in_array($currentInvitation->status, ['queued', 'sent'], true)) {
                return redirect(\Illuminate\Support\Facades\URL::temporarySignedRoute('interprovincial-trials.invitations.show', now()->addHours(1), $currentInvitation))
                    ->with('success', 'Player profile confirmed. You can now register the nominated player.');
            }

            return redirect(route('events.show', ['event' => $trialNomination->event_id, 'nomination' => $trialNomination->id,
                'player' => $result['player']->id]).'#trial-nomination-'.$trialNomination->id)
                ->with('success', 'Player profile confirmed. You can now register the nominated player.');
        }

        $name = trim($validated['name']);
        $surname = trim($validated['surname']);
        $dob = $validated['dateOfBirth'];
        $gender = (int) $validated['gender'];

        $result = DB::transaction(function () use ($user, $name, $surname, $dob, $gender, $validated) {
            User::where('id', $user->id)->lockForUpdate()->first();

            $result = $this->playerIdentity->findOrCreate([
                'name'        => $name,
                'surname'     => $surname,
                'dateOfBirth' => $dob,
                'gender'      => $gender,
                'cellNr'      => $validated['cellNr'] ?? null,
                'email'       => $validated['email'] ?? null,
                ...array_intersect_key($validated, array_flip(['email_2', 'email_3'])),
                'userId'      => $user->id,
            ]);
            if (!$result['created'] && !app(\App\Services\PlayerRelationshipAccess::class)->related($user, $result['player'])) {
                throw \Illuminate\Validation\ValidationException::withMessages(['name' => 'An existing player profile matches these details. Ask Cape Tennis support to review the relationship; it has not been linked to your account.']);
            }
            $user->players()->syncWithoutDetaching($result['player']->id);
            return $result;
        });

        $player = $result['player'];

        $requirement = app(\App\Services\PlayerNumberRequirement::class);
        if ($requirement->enabled() && $requirement->missingIds([$player->id])
            && !\App\Models\PlayerFamilyRelationship::where('player_id', $player->id)
                ->where('user_id', $user->id)->whereNull('revoked_at')->where('kind', 'staff_preview')->exists()) {
            return redirect()->route('my.tennis.player-number.show', $player);
        }

        return redirect()->route('backend.dashboard')
            ->with('success', $result['created']
                ? "Player profile for \"{$player->name} {$player->surname}\" created. Open the Profile tab in My Tennis to get a Cape Tennis number."
                : "The existing profile for \"{$player->name} {$player->surname}\" was linked to your account.");
    }

    /**
     * Show all pending player profiles that need updating.
     */
    private function trialNomination(Request $request): ?\App\Models\EventNomination
    {
        if (! $request->filled('trial_nomination')) {
            return null;
        }
        $context = $request->session()->get('trial_nomination_profile');
        abort_unless(is_array($context)
            && (int) ($context['user_id'] ?? 0) === (int) $request->user()->id
            && (int) ($context['nomination_id'] ?? 0) === $request->integer('trial_nomination'), 403);
        $nomination = \App\Models\EventNomination::findOrFail($context['nomination_id']);
        app(\App\Services\InterprovincialTrials\NominationProfileService::class)->authorize($nomination, $request->user());

        return $nomination;
    }

    public function pending()
    {
        $user = auth()->user();
        $players = $user->players;

        // Get players needing update with their status
        $playersData = $players->map(function ($player) {
            return [
                'id' => $player->id,
                'name' => $player->name,
                'surname' => $player->surname,
                'full_name' => $player->name . ' ' . $player->surname,
                'email' => $player->email,
                'email_2' => $player->email_2,
                'email_3' => $player->email_3,
                'cellNr' => $player->cellNr,
                'dateOfBirth' => $player->dateOfBirth ? Carbon::parse($player->dateOfBirth)->format('Y-m-d') : '',
                'gender' => $player->gender == 1 ? 'Male' : ($player->gender == 2 ? 'Female' : ''),
                'age' => $player->dateOfBirth ? Carbon::parse($player->dateOfBirth)->age : null,
                'is_minor' => $player->isMinor(),
                'needs_update' => $player->needsProfileUpdate() || !$player->isProfileComplete(),
                'status' => $player->getProfileStatus(),
                'profile_updated_at' => $player->profile_updated_at?->format('d M Y'),
            ];
        });

        $pendingCount = $playersData->where('needs_update', true)->count();

        // Get intended URL but DON'T remove it from session yet
        $intendedUrl = session('url.intended', route('home'));

        return view('frontend.player.profiles-pending', compact('playersData', 'pendingCount', 'intendedUrl'));
    }

    /**
     * Show the player profile edit form.
     */
    public function edit(Player $player)
    {
        // Ensure user owns this player
        $user = auth()->user();
        if (!app(\App\Services\PlayerRelationshipAccess::class)->related($user, $player)) {
            abort(403, 'You do not have permission to edit this player.');
        }

        $profileStatus = $player->getProfileStatus();

        $birthDateLocked = app(\App\Services\PlayerNumberService::class)->activeNumber($player) !== null;

        return view('frontend.player.profile-update', compact('player', 'profileStatus', 'birthDateLocked'));
    }

    /**
     * Update the player profile.
     */
    public function update(Request $request, Player $player)
    {
        // Ensure user owns this player
        $user = auth()->user();
        if (!app(\App\Services\PlayerRelationshipAccess::class)->related($user, $player)) {
            abort(403, 'You do not have permission to edit this player.');
        }

        $validated = $request->validate([
            'name' => 'required|string|max:255',
            'surname' => 'required|string|max:255',
            'email' => 'nullable|email|max:255',
            'email_2' => 'sometimes|nullable|email|max:255',
            'email_3' => 'sometimes|nullable|email|max:255',
            'cellNr' => 'required|string|max:50',
            'dateOfBirth' => 'required|date|before:today',
            'gender' => 'required|in:Male,Female',
        ], [
            'dateOfBirth.required' => 'Date of birth is required.',
            'dateOfBirth.date' => 'Please enter a valid date of birth.',
            'dateOfBirth.before' => 'Date of birth must be before today.',
            'name.required' => 'First name is required.',
            'surname.required' => 'Surname is required.',
            'cellNr.required' => 'Cell number is required.',
            'gender.required' => 'Please select a gender.',
            'gender.in' => 'Gender must be Male or Female.',
        ]);

        // Convert gender string to database integer (1 = Male, 2 = Female)
        $validated['gender'] = $validated['gender'] === 'Male' ? 1 : 2;

        $player = DB::transaction(function () use ($player, $user, $validated) {
            $current = Player::lockForUpdate()->findOrFail($player->id);
            abort_unless(app(\App\Services\PlayerRelationshipAccess::class)->related($user, $current), 403);
            app(\App\Services\PlayerNumberRequirement::class)->checkBirthDate($current, $validated['dateOfBirth']);
            $this->playerIdentity->ensureAvailable(
                $validated['name'], $validated['surname'], $validated['dateOfBirth'], $current->id
            );
            $current->update($validated);
            $current->markProfileUpdated();

            return $current;
        });

        if ($request->expectsJson()) {
            $status = $player->getProfileStatus();
            return response()->json([
                'success' => true,
                'message' => "Profile for \"{$player->name} {$player->surname}\" updated successfully.",
                'player' => [
                    'id' => $player->id,
                    'name' => $player->name,
                    'surname' => $player->surname,
                    'full_name' => $player->name . ' ' . $player->surname,
                    'status' => $status,
                    'needs_update' => false,
                ],
            ]);
        }

        // Redirect to intended URL or home
        $intended = $request->input('from') === 'my-tennis'
            ? route('my.tennis', ['player' => $player->id])
            : session()->pull('url.intended', route('home'));

        return redirect($intended)
            ->with('success', 'Player profile for "' . $player->full_name . '" has been updated successfully.');
    }

    /**
     * Check profile status for a player (AJAX).
     */
    public function status(Player $player)
    {
        $user = auth()->user();
        if (!app(\App\Services\PlayerRelationshipAccess::class)->related($user, $player)) {
            return response()->json(['error' => 'Unauthorized'], 403);
        }

        return response()->json([
            'player_id' => $player->id,
            'needs_update' => $player->needsProfileUpdate(),
            'is_complete' => $player->isProfileComplete(),
            'status' => $player->getProfileStatus(),
            'last_updated' => $player->profile_updated_at?->format('d M Y H:i'),
        ]);
    }

    /**
     * Confirm profile is current without changes (just mark as reviewed).
     */
    public function confirm(Request $request, Player $player)
    {
        $user = auth()->user();
        if (!app(\App\Services\PlayerRelationshipAccess::class)->related($user, $player)) {
            abort(403);
        }

        // Only allow confirm if profile is complete
        if (!$player->isProfileComplete()) {
            if ($request->expectsJson()) {
                return response()->json([
                    'success' => false,
                    'message' => 'Profile is incomplete. Please fill in all required fields.',
                ], 422);
            }
            return redirect()->route('player.profile.edit', $player)
                ->with('error', 'Profile is incomplete. Please fill in all required fields.');
        }

        $player->markProfileUpdated();

        if ($request->expectsJson()) {
            $status = $player->getProfileStatus();
            return response()->json([
                'success' => true,
                'message' => "Profile for \"{$player->name} {$player->surname}\" confirmed as current.",
                'player' => [
                    'id' => $player->id,
                    'name' => $player->name,
                    'surname' => $player->surname,
                    'full_name' => $player->name . ' ' . $player->surname,
                    'status' => $status,
                    'needs_update' => false,
                ],
            ]);
        }

        $intended = session()->pull('url.intended', route('home'));

        return redirect($intended)
            ->with('success', 'Profile confirmed as current.');
    }

    /**
     * Remove player from user's account.
     */
    public function remove(Request $request, Player $player)
    {
        $user = auth()->user();

        // Ensure user owns this player
        if (!app(\App\Services\PlayerRelationshipAccess::class)->related($user, $player)) {
            abort(403, 'You do not have permission to remove this player.');
        }

        $playerName = $player->name . ' ' . $player->surname;

        // Detach player from user (doesn't delete the player record)
        app(\App\Http\Controllers\Backend\UserPlayerController::class)->destroy($user, $player);

        if ($request->expectsJson()) {
            return response()->json([
                'success' => true,
                'message' => "Player \"{$playerName}\" has been removed from your account.",
            ]);
        }

        return redirect()->route('home')
            ->with('success', "Player \"{$playerName}\" has been removed from your account. If this was a mistake, please contact support@capetennis.co.za");
    }
}
