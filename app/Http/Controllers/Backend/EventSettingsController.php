<?php

namespace App\Http\Controllers\Backend;

use App\Http\Controllers\Controller;
use App\Models\CalendarRegion;
use App\Models\Event;
use App\Models\CategoryEvent;
use App\Models\EventConvenor;
use App\Models\User;
use App\Models\Venue;
use App\Services\Masters\MastersInvitationService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Spatie\Permission\Models\Role;

class EventSettingsController extends Controller
{
  /**
   * Display the event settings page
   */
  public function index(Event $event)
  {
    Gate::authorize('event.settings.manage', $event);

    $assignments = EventConvenor::where('event_id', $event->id)
      ->with(['user.roles', 'venue'])
      ->get();
    $scoringAccounts = $assignments->filter(
      fn (EventConvenor $assignment) => $assignment->role === 'score-keeper'
    );
    $convenors = $assignments->reject(
      fn (EventConvenor $assignment) => $scoringAccounts->contains('id', $assignment->id)
    );
    $selectedUserIds = $event->admins()->pluck('users.id')
      ->merge($assignments->pluck('user_id'))
      ->merge(DB::table('event_age_group_conveners')->where('event_id', $event->id)->pluck('user_id'))
      ->unique();
    $users = User::with('roles')
      ->whereIn('id', $selectedUserIds)
      ->orderBy('name')
      ->get();
    $scoringAccountIds = $scoringAccounts->pluck('user_id');
    $scoringUsers = $users->whereIn('id', $scoringAccountIds);
    $scoringVenues = Venue::query()
      ->whereIn('id', $this->scoringVenueIds($event))
      ->orderBy('name')
      ->get(['id', 'name']);

    return view('backend.event.settings', [
      'event' => $event,
      'pointSharingTeams' => $event->isTeam() ? \App\Models\Team::query()->without(['team_players', 'team_players_no_profile'])
        ->whereHas('category', fn ($query) => $query->where('event_id', $event->id))
        ->whereIn('region_id', $event->regions()->pluck('team_regions.id'))
        ->with(['regions', 'category.category'])->orderBy('name')->get() : collect(),
      'users' => $users,
      'adminUsers' => $event->admins()->orderBy('users.name')->get(['users.id', 'users.name']),
      'convenors' => $convenors,
      'scoringAccounts' => $scoringAccounts,
      'scoringUsers' => $scoringUsers,
      'scoringVenues' => $scoringVenues,
      'convenerAges' => app(\App\Services\AgeGroupConvenerStandingsService::class)->ages($event),
      'ageGroupConveners' => DB::table('event_age_group_conveners')->where('event_id', $event->id)->pluck('user_id', 'age_group'),
    ]);
  }

  /**
   * Update event settings (AJAX, partial-safe)
   */
  public function update(Request $request, Event $event, MastersInvitationService $mastersInvitationService)
  {
    Gate::authorize('event.settings.manage', $event);

    Log::info('🛠 Event settings update START', [
      'event_id' => $event->id,
      'user_id' => auth()->id(),
    ]);

    // ✅ PARTIAL-SAFE VALIDATION
    $data = $request->validate([
      'shares' => 'prohibited',
      'share_snapshot' => 'prohibited',
      'name' => 'sometimes|required|string|max:255',
      'status' => 'sometimes|nullable|string',
      'start_date' => 'sometimes|nullable|date',
      'end_date' => 'sometimes|nullable|date|after_or_equal:start_date',
      'information' => 'sometimes|nullable|string',
      'venue_notes' => 'sometimes|nullable|string',
      'calendar_region' => ['sometimes', 'nullable', 'string', Rule::in(array_keys(CalendarRegion::activeOptions()))],
      'entryFee' => 'sometimes|nullable|integer',
      'deadline' => 'sometimes|nullable|integer|min:0',
      'withdrawal_deadline' => 'sometimes|nullable|date',
      'eventType' => 'sometimes|required|integer|exists:eventtypes,id',
      'email' => 'sometimes|nullable|email',
      'published' => 'sometimes|boolean',
      'result_notifications_enabled' => 'sometimes|boolean',
      'result_auto_refresh_enabled' => 'sometimes|boolean',
      'signUp' => 'sometimes|boolean',
      'registration_open' => 'sometimes|boolean',
      'applications_open' => 'sometimes|boolean',
      'organizer' => 'sometimes|nullable|string|max:191',

      'logo_existing' => [
        'sometimes',
        'nullable',
        'string',
        'max:255',
        function (string $attribute, mixed $value, \Closure $fail): void {
          if ($value !== null && ! is_file(public_path('assets/img/logos/'.basename($value)))) {
            $fail('The selected event logo is no longer available.');
          }
        },
      ],
      'logo_upload' => 'sometimes|image|max:2048',

      'admins' => 'sometimes|array',
      'admins.*' => 'integer|exists:users,id',
      'convenors' => 'sometimes|array',
      'convenors.*' => 'integer|exists:users,id',
      'age_group_conveners' => 'sometimes|array',
      'age_group_conveners.*' => 'nullable|integer|exists:users,id',
      'convenor_starts_at' => 'sometimes|nullable|date',
      'convenor_expires_at' => 'sometimes|nullable|date|after:convenor_starts_at',
      'scoring_accounts' => 'sometimes|array',
      'scoring_accounts.*' => [
        'integer',
        'distinct',
        'exists:users,id',
        function (string $attribute, mixed $value, \Closure $fail): void {
          $account = User::with('roles')->find($value);
          if ($account?->hasAnyRole(['super-user', 'admin'])) {
            $fail('Scoring access must be assigned to a dedicated non-administrator account.');
          }
        },
      ],
      'scoring_venues' => 'sometimes|array',
      'scoring_venues.*' => 'nullable|integer|exists:venues,id',
      'scoring_starts_at' => 'sometimes|nullable|date',
      'scoring_expires_at' => 'sometimes|nullable|date|after:scoring_starts_at',
    ]);

    if (array_key_exists('admins', $data)) {
      app(\App\Services\EventAdministratorSelection::class)->validate($data['admins'], $event);
    }

    if (array_key_exists('eventType', $data)) {
      app(\App\Services\EventFormatTransition::class)->assertAllowed($event, (int) $data['eventType']);
    }

    // Leaving the deadline blank preserves the previously stored number of days.
    if (array_key_exists('deadline', $data) && $data['deadline'] === null) {
      unset($data['deadline']);
    }

    if (array_key_exists('age_group_conveners', $data)) {
      $allowedAges = app(\App\Services\AgeGroupConvenerStandingsService::class)->ages($event);
      if (!$event->isTeam() || array_diff(array_keys($data['age_group_conveners']), $allowedAges)) {
        throw ValidationException::withMessages(['age_group_conveners' => 'Choose an age group belonging to this team event.']);
      }
    }

    $scoringIds = collect($data['scoring_accounts'] ?? [])->map(fn ($id) => (int) $id);
    $scoringVenueAssignments = collect($data['scoring_venues'] ?? [])
      ->mapWithKeys(fn ($venueId, $userId) => [(int) $userId => $venueId === null ? null : (int) $venueId]);
    if ($scoringVenueAssignments->keys()->diff($scoringIds)->isNotEmpty()) {
      throw ValidationException::withMessages([
        'scoring_venues' => 'A venue can only be assigned to a selected scoring account.',
      ]);
    }
    $allowedVenueIds = $this->scoringVenueIds($event);
    if ($scoringVenueAssignments->filter()->diff($allowedVenueIds)->isNotEmpty()) {
      throw ValidationException::withMessages([
        'scoring_venues' => 'The selected venue does not belong to this event.',
      ]);
    }
    $managementIds = collect($data['admins'] ?? [])
      ->merge($data['convenors'] ?? [])
      ->map(fn ($id) => (int) $id);
    if ($scoringIds->intersect($managementIds)->isNotEmpty()) {
      throw ValidationException::withMessages([
        'scoring_accounts' => 'Use separate accounts for scoring and event management.',
      ]);
    }

    Log::debug('📥 Validated data', $data);

    /**
     * LOGO HANDLING
     */
    if ($request->hasFile('logo_upload')) {
      $file = $request->file('logo_upload');

      $filename = Str::slug(
        pathinfo($file->getClientOriginalName(), PATHINFO_FILENAME)
      ) . '-' . Str::uuid() . '.' . $file->extension();

      $file->move(public_path('assets/img/logos'), $filename);
      $event->logo = $filename;

      Log::info('🖼 Logo uploaded', ['logo' => $filename]);
    } elseif ($request->has('logo_existing')) {
      $event->logo = empty($data['logo_existing']) ? null : basename($data['logo_existing']);
    }

    // Event directors and scoring accounts share the existing event-scoped
    // assignment table. The row role keeps dedicated scorers out of the
    // operational/finance director list while the global role admits them to
    // the scorer routes.
    if ($request->hasAny([
      'convenors', 'convenor_starts_at', 'convenor_expires_at',
      'scoring_accounts', 'scoring_starts_at', 'scoring_expires_at',
    ])) {
      Log::info('👥 Syncing convenors', [
        'event_id' => $event->id,
        'convenors' => $request->input('convenors'),
        'scoring_accounts' => $request->input('scoring_accounts'),
      ]);

      $directorStartsAt = $request->input('convenor_starts_at') ?: $event->start_date?->format('Y-m-d H:i:s');
      $directorExpiresAt = $request->input('convenor_expires_at') ?: $event->end_date?->format('Y-m-d H:i:s');
      $scoringStartsAt = $request->input('scoring_starts_at') ?: $event->start_date?->format('Y-m-d H:i:s');
      $scoringExpiresAt = $request->input('scoring_expires_at') ?: $event->end_date?->format('Y-m-d H:i:s');

      DB::transaction(function () use (
        $request, $event, $directorStartsAt, $directorExpiresAt,
        $scoringStartsAt, $scoringExpiresAt, $scoringVenueAssignments
      ): void {
        Event::whereKey($event->id)->lockForUpdate()->firstOrFail();
        EventConvenor::where('event_id', $event->id)->lockForUpdate()->get();
        $shareService = app(\App\Domain\Finance\Services\EventDirectorProfitShares::class);
        $shareService->requireTransactionalTables($request->has('scoring_accounts'));
        $sharesBefore = $shareService->state($event);
        $removedScoringIds = collect();

        if ($request->has('scoring_accounts')) {
          Role::firstOrCreate(['name' => 'score-keeper', 'guard_name' => 'web']);
          $scoringIds = collect($request->input('scoring_accounts', []))->map(fn ($id) => (int) $id)->unique();
          $previousScoringIds = EventConvenor::where('event_id', $event->id)
            ->where('role', 'score-keeper')
            ->pluck('user_id');
          $removedScoringIds = $previousScoringIds->diff($scoringIds);

          // Remove old scoring assignments first. If an account is being moved
          // to Event directors, the director sync below recreates it safely.
          EventConvenor::where('event_id', $event->id)
            ->whereIn('user_id', $removedScoringIds)
            ->get()->each->delete();
        }

        if ($request->has('convenors')) {
          $directorIds = collect($request->input('convenors', []))->map(fn ($id) => (int) $id)->unique();
          EventConvenor::where('event_id', $event->id)
            ->where('role', '!=', 'score-keeper')
            ->whereNotIn('user_id', $directorIds)
            ->get()->each->delete();

          foreach ($directorIds as $userId) {
            $existingDirector = EventConvenor::where('event_id', $event->id)->where('user_id', $userId)->first();
            EventConvenor::updateOrCreate(
              ['event_id' => $event->id, 'user_id' => $userId],
              ['role' => $existingDirector && $existingDirector->role !== 'score-keeper' ? $existingDirector->role : 'hoof', 'starts_at' => $directorStartsAt, 'expires_at' => $directorExpiresAt]
            );
          }
        } elseif ($request->has('convenor_starts_at') || $request->has('convenor_expires_at')) {
          EventConvenor::where('event_id', $event->id)
            ->where('role', '!=', 'score-keeper')
            ->update(['starts_at' => $directorStartsAt, 'expires_at' => $directorExpiresAt]);
        }

        if ($request->has('scoring_accounts')) {
          EventConvenor::where('event_id', $event->id)
            ->where('role', 'score-keeper')
            ->whereNotIn('user_id', $scoringIds)
            ->get()->each->delete();

          foreach (User::whereIn('id', $scoringIds)->get() as $account) {
            $account->assignRole('score-keeper');
            EventConvenor::updateOrCreate(
              ['event_id' => $event->id, 'user_id' => $account->id],
              [
                'role' => 'score-keeper',
                'venue_id' => $scoringVenueAssignments->get($account->id),
                'starts_at' => $scoringStartsAt,
                'expires_at' => $scoringExpiresAt,
              ]
            );
          }

          foreach (User::whereIn('id', $removedScoringIds)->get() as $account) {
            if (! EventConvenor::where('user_id', $account->id)->where('role', 'score-keeper')->exists()) {
              $account->removeRole('score-keeper');
            }
          }
        } elseif ($request->has('scoring_starts_at') || $request->has('scoring_expires_at')) {
          EventConvenor::where('event_id', $event->id)
            ->where('role', 'score-keeper')
            ->update(['starts_at' => $scoringStartsAt, 'expires_at' => $scoringExpiresAt]);
        }
        $shareService->auditChange($event, $request->user(), $sharesBefore);
      });
    }

    /**
     * UPDATE EVENT FIELDS
     */
    $updateData = collect($data)
      ->except([
        'admins', 'convenors', 'convenor_starts_at', 'convenor_expires_at',
        'scoring_accounts', 'scoring_venues', 'scoring_starts_at', 'scoring_expires_at',
        'logo_upload', 'logo_existing',
        'registration_open', 'applications_open',
        'age_group_conveners',
      ])
      ->toArray();

    // Boolean safety
    if ($request->has('registration_open')) {
      $updateData['signUp'] = $request->boolean('registration_open');
    } elseif ($request->has('applications_open')) {
      // Backwards compatibility for older settings pages. Registration is
      // independent from publication and the event lifecycle status.
      $updateData['signUp'] = $request->boolean('applications_open');
    }
    if ($request->has('published')) {
      $updateData['published'] = $request->boolean('published');
    }
    if (! $request->hasAny(['registration_open', 'applications_open']) && $request->has('signUp')) {
      $updateData['signUp'] = $request->boolean('signUp');
    }

    Log::debug('🔁 Mapped data', $updateData);

    DB::transaction(function () use ($event, $mastersInvitationService, $request, $updateData): void {
      // Masters registration is displayed from the invitation batch. Use its
      // canonical service so prerequisites and the activity audit remain intact.
      if (($request->hasAny(['registration_open', 'applications_open', 'signUp'])) && $event->isMasters()) {
        $mastersBatch = \App\Models\MastersInvitationBatch::where('event_id', $event->id)
          ->latest('id')
          ->first();

        if ($mastersBatch) {
          $mastersInvitationService->setRegistrationOpen(
            $mastersBatch,
            (bool) ($updateData['signUp'] ?? $event->signUp),
            $request->user()
          );
        }
      }

      app(\App\Services\EventFormatTransition::class)->update($event, $updateData);
      foreach ($request->input('age_group_conveners', []) as $age => $userId) {
        $assignment = DB::table('event_age_group_conveners')->where('event_id', $event->id)->where('age_group', $age);
        if ($userId === null) {
          $assignment->delete();
        } else {
          DB::table('event_age_group_conveners')->updateOrInsert(
            ['event_id' => $event->id, 'age_group' => $age],
            ['user_id' => (int) $userId, 'created_at' => now(), 'updated_at' => now()]
          );
        }
      }
      if ($request->has('result_notifications_enabled') && ! $request->boolean('result_notifications_enabled')) {
        app(\App\Services\MatchResultNotificationService::class)->invalidateEvent($event);
      }
    });

    /**
     * ADMINS
     */
    if ($request->has('admins')) {
      Log::info('👥 Syncing admins', [
        'event_id' => $event->id,
        'admins' => $request->input('admins'),
      ]);

      $event->admins()->sync($request->input('admins', []));
    }

    Log::info('✅ Event settings update COMPLETE', [
      'event_id' => $event->id,
    ]);

    if (! $request->expectsJson()) {
      return back()->with('success', 'Event settings saved.');
    }

    return response()->json([
      'success' => true,
      'message' => 'Event settings saved.',
      'saved_at' => now()->toIso8601String(),
      'logo' => $event->logo,
      'logo_url' => $event->logo
        ? asset('assets/img/logos/'.$event->logo)
        : asset('assets/img/placeholder-logo.png'),
    ]);
  }

  /**
   * Search assignable users without exposing the full user directory in HTML.
   */
  public function searchUsers(Request $request, Event $event)
  {
    Gate::authorize('event.settings.manage', $event);

    $data = $request->validate([
      'q' => 'sometimes|nullable|string|max:100',
      'scope' => 'sometimes|in:administrators,management,scoring',
    ]);
    $query = trim($data['q'] ?? '');

    if (($data['scope'] ?? 'management') === 'administrators') {
      $users = app(\App\Services\EventAdministratorSelection::class)->query($event)
        ->when($query !== '', fn ($users) => $users->where('name', 'like', "%{$query}%"))
        ->orderBy('name')->orderBy('id')->limit(20)->get(['users.id', 'users.name']);

      return response()->json(['results' => $users->map(fn (User $user) => [
        'id' => $user->id,
        'text' => "{$user->name} (#{$user->id})",
      ])->values()]);
    }

    $users = User::query()
      ->with('roles:id,name')
      ->when(($data['scope'] ?? 'management') === 'scoring', function ($builder) {
        $builder->whereDoesntHave('roles', fn ($roleQuery) => $roleQuery->whereIn('name', ['super-user', 'admin']));
      })
      ->when($query !== '', function ($builder) use ($query) {
        $builder->where(function ($userQuery) use ($query) {
          $userQuery->where('name', 'like', "%{$query}%")
            ->orWhere('email', 'like', "%{$query}%");
        });
      })
      ->orderBy('name')
      ->limit(20)
      ->get(['id', 'name', 'email']);

    return response()->json([
      'results' => $users->map(fn (User $user) => [
        'id' => $user->id,
        'text' => "{$user->name} ({$user->email})",
      ])->values(),
    ]);
  }

  /**
   * Update category fee override (AJAX)
   */
  public function updateCategoryFee(Request $request, CategoryEvent $categoryEvent)
  {
    Gate::authorize('event.settings.manage', $categoryEvent->event);
    $data = $request->validate([
      'entry_fee' => 'nullable|integer|min:0',
      'enabled' => 'nullable|boolean',
    ]);

    if (array_key_exists('enabled', $data) && !$data['enabled']) {
      $data['entry_fee'] = null;
    }

    if ($categoryEvent->event->isInterprovincialTrials() && isset($data['entry_fee'])) {
      throw ValidationException::withMessages(['entry_fee' => 'Trials use the event fee for every category.']);
    }

    unset($data['enabled']);

    $categoryEvent->update($data);

    return response()->json(['success' => true]);
  }

  private function scoringVenueIds(Event $event)
  {
    $drawIds = $event->draws()->pluck('id');

    return $event->venues()->pluck('venues.id')
      ->merge(DB::table('draw_venues')->whereIn('draw_id', $drawIds)->pluck('venue_id'))
      ->merge(DB::table('order_of_plays')->whereIn('draw_id', $drawIds)->whereNotNull('venue_id')->pluck('venue_id'))
      ->merge(DB::table('team_fixtures')->whereIn('draw_id', $drawIds)->whereNotNull('venue_id')->pluck('venue_id'))
      ->map(fn ($id) => (int) $id)
      ->unique()
      ->values();
  }
}
