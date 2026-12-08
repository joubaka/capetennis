<?php

namespace App\Http\Controllers\Frontend;

use App\Http\Controllers\Controller;
use App\Models\Category;
use App\Models\CategoryEvent;
use App\Models\CategoryEventRegistration;
use App\Models\ClothingItemType;
use App\Models\Draw;
use App\Models\Event;
use App\Models\EventAdmin;
use App\Models\EventRegion;
use App\Models\EventType;
use App\Models\SellProduct;
use App\Models\TeamFixture;
use App\Models\Fixture;
use App\Models\OrderOfPlay;
use App\Models\TeamFixtureResult;
use App\Models\TeamPaymentOrder;
use App\Models\TeamRegion;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Maatwebsite\Excel\Concerns\ToArray;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Facades\DB;
use App\Models\ClothingOrder;
use App\Models\CategoryResult;
use App\Services\PublicTournamentVisibility;
use App\Services\TeamSelection\RegionManagerAccessService;
use Illuminate\Support\Facades\Log;
use Spatie\Permission\Models\Role;



class EventController extends Controller
{
    /**
     * Display a listing of the resource.
     *
     * @return \Illuminate\Http\Response
     */
    public function index()
    {
        return redirect()->route('home');
    }

    /**
     * Show the form for creating a new resource.
     *
     * @return \Illuminate\Http\Response
     */
    public function create()
    {
        abort(404);
    }

    /**
     * Store a newly created resource in storage.
     *
     * @param  \Illuminate\Http\Request  $request
     * @return \Illuminate\Http\Response
     */
    public function store(Request $request)
    {
        $this->authorize('event.create');

        //return $request;
        $event = new Event();
        $event->name = $request->name;
        $event->start_date = $request->start_date;
        $event->endDate = $request->endDate;
        $event->information = $request->info;
        $event->entryFee = $request->entry_fee;
        $event->logo = $request->logo;
        $event->venues = $request->venues;
        $event->eventType = $request->event_type;
        $event->deadline = $request->deadline;
        if ($request->published == 'on') {
            $event->published = 'published';
        }
        //$event->published = $request->published;
        $event->organizer = $request->organizer;
        $event->email = $request->email;
        if ($request->signUP == 'on') {
            $event->signup = 1;
        }
        //$event->signup = $request->signUP;
        //$event->status = $request->published;
        $event->results_published = $request->results_published;

        $event->admin = $request->admins;
        $event->eventGroup = $request->eventGroup;
        $event->name = $request->name;

        $event->save();
        $notification = array(
            'message' => 'Event added succesfully',
            'alert-type' => 'info'
        );
        return $notification;
    }

    /**
     * Display the specified resource.
     *
     * @param  int  $id
     * @return \Illuminate\Http\Response
     */




  public function show($id, RegionManagerAccessService $regionManagerAccess)
  {
    $t0 = microtime(true);

    Log::debug('EVENT SHOW: start', [
      'event_id' => $id,
      'user_id' => Auth::id(),
      'url' => request()->fullUrl(),
    ]);

    // ---------------------------------------------------------
    // LOAD EVENT + RELATIONSHIPS
    // ---------------------------------------------------------
    $event = Event::with([
      'regions',
      'announcements',
      'files',
      'eventCategories.category',
      'draws.draw_types',
      'draws.venues',
      'draws.settings',
      'draws.settings.drawFormat',
      'draws.flexibleMonrad',
      'series',
      'eventTypeModel',
    ])->findOrFail($id);

    $interprovincialTrialCategories = collect();
    if ($event->isInterprovincialTrials()) {
      $interprovincialTrialCategories = CategoryEvent::query()
        ->with(['category', 'nominations' => fn ($query) => $query->unarchived()
          // Only the latest invitation for this exact nominee can hide a public row.
          // Older declines must not hide a subsequent valid registration.
          ->whereNotExists(function ($hidden) {
            $hidden->selectRaw('1')->from('interprovincial_trial_invitations as hidden_invitation')
              ->whereColumn('hidden_invitation.nomination_id', 'event_nominations.id')
              ->whereColumn('hidden_invitation.event_id', 'event_nominations.event_id')
              ->whereColumn('hidden_invitation.category_event_id', 'event_nominations.category_event_id')
              ->where(fn ($player) => $player->whereColumn('hidden_invitation.player_id', 'event_nominations.player_id')
                ->orWhere(fn ($profileless) => $profileless->whereNull('hidden_invitation.player_id')->whereNull('event_nominations.player_id')))
              ->whereIn('hidden_invitation.status', ['withdrawn', 'declined', 'admin_declined'])
              ->whereNotExists(function ($newer) {
                $newer->selectRaw('1')->from('interprovincial_trial_invitations as newer_invitation')
                  ->whereColumn('newer_invitation.nomination_id', 'hidden_invitation.nomination_id')
                  ->whereColumn('newer_invitation.event_id', 'hidden_invitation.event_id')
                  ->whereColumn('newer_invitation.category_event_id', 'hidden_invitation.category_event_id')
                  ->where(fn ($player) => $player->whereColumn('newer_invitation.player_id', 'hidden_invitation.player_id')
                    ->orWhere(fn ($profileless) => $profileless->whereNull('newer_invitation.player_id')->whereNull('hidden_invitation.player_id')))
                  ->whereColumn('newer_invitation.id', '>', 'hidden_invitation.id')
                  ->whereIn('newer_invitation.status', ['queued', 'sent', 'open_registration', 'accepted_pending_payment', 'paid_confirmed', 'declined', 'admin_declined', 'withdrawn']);
              });
          })
          ->with(['player:id,name,surname', 'actionableInvitation.order'])->orderBy('id')->limit(500)])
        ->where('event_id', $event->id)
        ->where('nominations_published', true)
        ->orderBy('ordering')->orderBy('id')->limit(100)->get();
    } else {
      $event->loadMissing('eventCategories.nominations.player');
    }

    $mastersInvitations = collect();
    $mastersRegistrationOpen = false;
    $mastersBatch = null;
    if ($event->isMasters()) {
      $mastersBatch = \App\Models\MastersInvitationBatch::where('event_id', $event->id)->where('public_list_published', true)->latest('id')->first();
      $mastersInvitations = $mastersBatch
        ? $mastersBatch->invitations()->with(['player', 'categoryEvent.category'])->whereIn('status', [\App\Models\MastersInvitation::INVITED, \App\Models\MastersInvitation::ACCEPTED_PENDING_PAYMENT, \App\Models\MastersInvitation::PAID_CONFIRMED])->orderBy('category_event_id')->orderBy('ranking_position')->get()
        : collect();
      $mastersRegistrationOpen = $event->published && $event->registrationIsOpen();
    }

    Log::debug('EVENT LOADED', [
      'regions' => $event->regions->count(),
      'categories' => $event->eventCategories->count(),
      'draws' => $event->draws->count(),
      'series_id' => $event->series_id,
    ]);

    // Draft events are limited to their assigned admins and super users.
    $user = Auth::user();
    $canManageRegionalTeamSelection = $user && $event->isTeam()
      ? EventRegion::query()
        ->with('events')
        ->where('event_id', $event->id)
        ->get()
        ->contains(fn (EventRegion $eventRegion) => $regionManagerAccess->canManageRoster($user, $eventRegion))
      : false;
    $isEventWideAdministrator = $user && (
      $user->hasRole('super-user') || $user->is_event_admin($event->id)
    );
    $canViewEvent = Event::query()
      ->visibleTo($user)
      ->whereKey($event->getKey())
      ->exists() || $canManageRegionalTeamSelection;

    if (!$canViewEvent) {
        return response()->view('frontend.event.unavailable', ['event' => $event], 404);
    }

    $eventView = \App\Support\EventTypePresentation::template($event);
    if (in_array($eventView, ['individual', 'cavaliers_trials', 'parentChildDoubles'], true)) {
      $event->loadMissing('eventCategories.categoryEventRegistrations.registration.players');
    }

    $regions = $event->regions;
    $pageData = app(\App\Services\EventPageDataService::class);
    $pageData->prepareRegions($event);

    // ---------------------------------------------------------
// DEADLINE LOGIC (INT DEADLINE = DAYS BEFORE START)
// ---------------------------------------------------------

    $startDate = Carbon::parse($event->start_date)->startOfDay();

    /**
     * ENTRY DEADLINE
     * deadline = number of days BEFORE start_date
     * closes at end of day (23:59:59)
     */
    $entryCloseAt = $event->registrationClosesAt();

    /**
     * WITHDRAWAL DEADLINE
     */
    if (!empty($event->withdrawal_deadline)) {
      $withdrawalCloseAt = Carbon::parse($event->withdrawal_deadline);
    } else {
      $withdrawalCloseAt = $entryCloseAt?->copy() ?? $startDate->copy()->endOfDay();
    }


    // FLAGS
    $signUp = $event->registrationIsOpen() ? 'open' : 'closed';
    $canEnter = $event->registrationIsOpen();
    $canWithdraw = now()->lte($withdrawalCloseAt) && $event->allowsWithdrawalBy(auth()->user());

    // FORMATTED OUTPUT
    $sDate = $this->convertDate($startDate);
    $eDate = $this->convertDate(Carbon::parse($event->end_date));

    $formatEntryLine = $entryCloseAt ? $this->convertDate($entryCloseAt) : 'No closing date set';
    $formatWithdrawalLine = $this->convertDate($withdrawalCloseAt);

    Log::debug('DEADLINES (FINAL)', [
      'start_date' => $startDate->toDateTimeString(),
      'entry_close_at' => $entryCloseAt?->toDateTimeString(),
      'withdrawal_close_at' => $withdrawalCloseAt->toDateTimeString(),
      'now' => now()->toDateTimeString(),
      'can_enter' => $canEnter,
      'can_withdraw' => $canWithdraw,
      'signup' => $signUp,
      'source' => [
        'entry_deadline' => $event->entry_deadline,
        'withdrawal_deadline' => $event->withdrawal_deadline,
        'numeric_deadline' => $event->deadline,
      ],
    ]);

    // ---------------------------------------------------------
    // STATIC TABLES (CACHED)
    // ---------------------------------------------------------
    $eventTypes = cache()->remember('event_types', 3600, fn() => EventType::all());
    $categories = cache()->remember('categories_all', 3600, fn() => Category::all());
    $clothingItems = cache()->remember('clothing_items', 3600, fn() => ClothingItemType::all());

    // Clothing (example region)
    $clothings = ClothingItemType::where('region_id', 52)
      ->orderBy('ordering')
      ->get();

    // ---------------------------------------------------------
    // EVENT CATEGORIES
    // ---------------------------------------------------------
    $eventCats = $event->eventCategories
      ->sortBy(fn($ec) => $ec->category->name)
      ->values();

    // ---------------------------------------------------------
    // ADMINS
    // ---------------------------------------------------------
    $administrators = EventAdmin::where('event_id', $event->id)->get();

    // ---------------------------------------------------------
    // USER REGISTRATIONS
    // ---------------------------------------------------------
    $userRegistrations = Auth::check()
      ? CategoryEventRegistration::with('registration.players', 'categoryEvent.category')
        ->where('user_id', Auth::id())
        ->whereHas('categoryEvent', fn($q) => $q->where('event_id', $event->id))
        ->where(function ($q) {
          $q->where('payment_status_id', 1)       // paid
            ->orWhere('status', 'withdrawn');        // or withdrawn (show refund status)
        })
        ->get()
      : collect();

    // ---------------------------------------------------------
    // PRODUCTS
    // ---------------------------------------------------------
    $products = SellProduct::where('event_id', $event->id)->get();

    // Team/category rows describe the event structure. Only completed player
    // payments (or paid individual registrations) are confirmed entries.
    $entryCount = $event->confirmedEntryCount();

    // ---------------------------------------------------------
    // SORT DRAWS
    // ---------------------------------------------------------
    $event->draws->loadCount([
      'fixtures as team_match_count',
      'fixtures as scheduled_team_match_count' => fn ($query) => $query->whereNotNull('scheduled_at'),
      'drawFixtures as individual_match_count',
      'drawFixtures as scheduled_individual_match_count' => fn ($query) => $query->whereHas('orderOfPlay', fn ($schedule) => $schedule->whereNotNull('time')),
    ]);
    $allEventDraws = $event->draws->sort(function ($a, $b) {
      return [
        $b->published <=> $a->published,
        ($a->draw_types->drawTypeName ?? $a->drawType_id)
        <=>
        ($b->draw_types->drawTypeName ?? $b->drawType_id),
        $a->drawName <=> $b->drawName,
      ];
    })->values();

    $canViewDrawById = $pageData->drawViewPermissions($user, $allEventDraws);
    $canPreviewUnpublishedDraws = $canViewDrawById->contains(true);
    $canScoreEvent = (bool) $user?->can('event.score', $event);
    $canViewPrivateStandings = $event->isTeam() && !$event->standings_published
      && $user?->can('event-standings.viewPrivateOnFrontPage', $event);
    $pageData->prepareScheduleExistence($event, $allEventDraws);
    $eventDraws = ($canPreviewUnpublishedDraws
      ? $allEventDraws
      : $allEventDraws->where('published', true))
      ->values();
    // Cavaliers may announce draw titles before releasing any draw content.
    // Keep public placeholders separate from the authorized private models.
    $unpublishedDrawPlaceholders = \App\Support\EventTypePresentation::template($event) === 'cavaliers_trials'
      ? $allEventDraws->where('published', false)->reject(fn ($draw) => $user?->hasAnyRole(['admin', 'super-user'])
          && (bool) $canViewDrawById->get($draw->id, false))
          ->map(fn ($draw) => ['name' => (string) $draw->drawName, 'status' => 'Not published'])->values()
      : collect();

    $drawPublicationSummary = [
      'total' => $allEventDraws->count(),
      'published' => $allEventDraws->where('published', true)->count(),
      'schedule_published' => $allEventDraws->filter(fn ($draw) => $draw->scheduleIsPublished())->count(),
      'last_updated_at' => $allEventDraws->max('updated_at'),
    ];

    $drawIds = $eventDraws->pluck('id');
    $matchProgress = app(\App\Services\EventMatchProgressService::class)->forEvent($event);

    $publication = app(\App\Services\Scheduling\SchedulePublicationService::class);
    $scheduleRows = $eventDraws->isEmpty() ? collect() : $publication->publishedRows($event, includeParticipants: false);
    $firstIndividualSchedules = $scheduleRows->where('fixture_kind', 'individual')
      ->groupBy('draw_id')->map(fn ($rows) => $rows->min('scheduled_at'));
    foreach ($eventDraws as $draw) {
      $firstTime = $firstIndividualSchedules->get($draw->id);
      $draw->setRelation('order_of_play', $firstTime === null ? collect() : collect([
        new \App\Models\OrderOfPlay(['time' => $firstTime]),
      ]));
    }
    // Private scoring shortcuts remain available when public times are hidden.
    $scoringVenues = collect();
    if ($canScoreEvent) {
      $restrictedScoringVenueId = $user->is_event_score_keeper($event->id)
        ? $user->scoringVenueIdForEvent($event->id)
        : null;
      $scoringVenues = app(\App\Services\Scoring\VenueScoringProgress::class)->venues(
        $event,
        $restrictedScoringVenueId,
        todayOnly: false,
      );
    }

    // ---------------------------------------------------------
    // FIXTURES PER VENUE
    // ---------------------------------------------------------
    $venueFixtureKind = \App\Support\EventTypePresentation::venueFixtureKind($event);
    if ($venueFixtureKind === 'team') {
      $fixturesPerVenue = TeamFixture::query()->without(['teamResults', 'fixturePlayers', 'draw'])
        ->whereIn('draw_id', $drawIds)
        ->when(! $canPreviewUnpublishedDraws, fn ($query) => $query->publicDrawFixtures())
        ->get(['id', 'draw_id', 'home_rank_nr', 'rank_nr', 'away_rank_nr', 'round_nr', 'tie_nr', 'rubber_sequence', 'match_nr']);
    } elseif ($venueFixtureKind === 'individual') {
      $fixturesPerVenue = Fixture::query()
        ->whereIn('draw_id', $drawIds)
        ->get(['id', 'draw_id', 'play_order', 'round', 'match_nr']);
    } else {
      $fixturesPerVenue = collect();
    }

    // Venue/date links only need timing and ordering data.
    $pageData->attachDraws($fixturesPerVenue, $allEventDraws);
    $publication->projectFixtures($fixturesPerVenue, $scheduleRows);
    $venueOrder = app(\App\Services\Scheduling\VenueMatchOrder::class);
    $fixturesPerVenue = $fixturesPerVenue->sort($venueOrder->compare(...))->values();
    $fixturesPerVenueGrouped = $fixturesPerVenue
      ->groupBy(fn($fx) => $fx instanceof TeamFixture
        ? ($fx->venue?->name ?? 'Unassigned')
        : ($fx->venue?->name ?? $fx->orderOfPlay?->venue?->name ?? 'Unassigned'));
    $fixturesByDay = $venueFixtureKind === 'team'
      ? $fixturesPerVenue->filter(fn ($fixture) => $fixture->scheduled_at)
        ->groupBy(fn ($fixture) => $fixture->scheduled_at->toDateString())
      : collect();

    // ---------------------------------------------------------
    // USER CLOTHING ORDERS
    // ---------------------------------------------------------
    $myClothingOrders = collect();
    $myPaidClothingOrdersByPlayer = collect();
    $myPaidTeamOrdersByPlayer = collect();
    // Publish only a neutral roster state, never payer or receipt details.
    $teamPaymentsUnderReview = TeamPaymentOrder::query()
      ->where('event_id', $event->id)
      ->where('collection_status', 'reconciliation_required')
      ->where('pay_status', false)
      ->selectRaw('DISTINCT team_id, COALESCE(beneficiary_player_id, player_id) AS review_player_id')
      ->get()
      ->mapWithKeys(fn ($order) => [$order->team_id.'-'.$order->review_player_id => true]);

    if (Auth::check()) {
      $regionIds = $regions->pluck('id');

      $myClothingOrders = ClothingOrder::with([
        'items.itemType',
        'items.size',
        'player',
        'team.regions',
      ])
        ->where('user_id', Auth::id())
        ->where('event_id', $event->id)
        ->whereHas('team', fn($q) => $q->whereIn('region_id', $regionIds))
        ->latest()
        ->get();

      $myPaidClothingOrdersByPlayer = $myClothingOrders
        ->where('pay_status', 1)
        ->groupBy(fn (ClothingOrder $order) => $order->team_id.'-'.$order->player_id);

      $myPaidTeamOrdersByPlayer = TeamPaymentOrder::query()
        ->where('user_id', Auth::id())
        ->where('event_id', $event->id)
        ->where('pay_status', true)
        ->get()
        ->keyBy(fn (TeamPaymentOrder $order) => $order->team_id.'-'.$order->effective_player_id);
    }

    // ---------------------------------------------------------
    // NOMINATION LOOKUP
    // ---------------------------------------------------------
    $nomRegisteredLookup = $eventView === 'cavaliers_trials' ? \App\Models\CategoryEventRegistration::query()
      ->whereHas('categoryEvent', fn ($query) => $query->where('event_id', $event->id))
      ->where('payment_status_id', 1)->whereNull('withdrawn_at')
      ->where(fn ($query) => $query->whereNull('status')->orWhereNotIn('status', ['withdrawn', 'withdrawn_pending_refund', 'withdrawn_refunded', 'cancelled']))
      ->with('registration.players:id,name,surname')->get()->flatMap(fn ($entry) => $entry->registration?->players
        ->map(fn ($player) => $player->id.'-'.$entry->category_event_id) ?? [])->flip()->all() : [];
    $cavaliersRegistrationOpen = $eventView === 'cavaliers_trials' && app(\App\Services\CavaliersNominationEligibility::class)->applies($event)
      && $event->published && $event->registrationIsOpen() && \App\Models\SiteSetting::get('registration_open', '1') === '1';
    $cavaliersDeclinePlayerIds = $cavaliersRegistrationOpen && auth()->check() ? auth()->user()->ownedPlayerIds() : [];
    $cavaliersCanManageNominations = $cavaliersRegistrationOpen && auth()->check()
      && (auth()->user()->hasRole('super-user') || auth()->user()->can('event.manage', $event));

    $nominationProvenance = $eventView === 'cavaliers_trials' && (auth()->user()?->hasAnyRole(['admin', 'super-user']) ?? false)
      ? app(\App\Services\PublicCavaliersNominationProvenance::class)->forEvent($event) : [];

    Log::debug('EVENT SHOW: completed', [
      'event_id' => $event->id,
      'execution_ms' => round((microtime(true) - $t0) * 1000, 2),
    ]);

    // ---------------------------------------------------------
    // VIEW
    // ---------------------------------------------------------
    // In your controller


    // ---------------------------------------------------------
    // CATEGORY RESULTS (new system)
    // ---------------------------------------------------------
    $categoryResults = collect();
    if ($event->results_published == 1) {
      $categoryResults = CategoryResult::where('event_id', $event->id)
        ->with('registration.players')
        ->orderBy('category_id')
        ->orderBy('position')
        ->get()
        ->groupBy('category_id');
    }

    if ($user) {
      app(\App\Services\PlusMorningDigestService::class)->markEventSeen($user, $event);
    }

    $privateRegistrationLinks = app(\App\Domain\Entries\Services\PrivateRegistrationLinkService::class)->forEvent($event, $user);
    $campNominees = $event->isCamp() ? app(\App\Services\Camps\CampNominationAccess::class)->listing($event, $user) : null;

return view('frontend.event.show', compact(
      'campNominees',
      'privateRegistrationLinks',
      'matchProgress',
      'fixturesPerVenueGrouped',
      'fixturesByDay',
      'regions',
      'eventDraws',
      'clothings',
      'clothingItems',
      'products',
      'administrators',
      'userRegistrations',
      'eventCats',
      'categories',
      'event',
      'user',
      'signUp',
      'eventTypes', 'mastersInvitations', 'mastersRegistrationOpen', 'mastersBatch', 'interprovincialTrialCategories',
      'eDate',
      'sDate',
      'formatEntryLine',
      'formatWithdrawalLine',
      'myClothingOrders',
      'myPaidClothingOrdersByPlayer',
      'myPaidTeamOrdersByPlayer',
      'teamPaymentsUnderReview',
      'nomRegisteredLookup',
      'nominationProvenance',
      'cavaliersRegistrationOpen', 'cavaliersDeclinePlayerIds', 'cavaliersCanManageNominations',
      'canEnter',
      'canWithdraw',
      'entryCloseAt',
      'scoringVenues',
      'categoryResults',
      'entryCount',
      'drawPublicationSummary',
      'scheduleRows',
      'canPreviewUnpublishedDraws',
      'unpublishedDrawPlaceholders',
      'canManageRegionalTeamSelection',
      'isEventWideAdministrator',
      'canScoreEvent',
      'canViewPrivateStandings',
      'canViewDrawById'
    ));
  }

  /**
   * Public results page for an individual event.
   */
  public function results($id)
  {
    $event = Event::with(['eventCategories.category'])->findOrFail($id);

    if ($event->results_published != 1) {
      abort(404);
    }

    $categories = $event->eventCategories
      ->sortBy(fn($ec) => $ec->category->name)
      ->values();

    $categoryResults = CategoryResult::where('event_id', $event->id)
      ->with('registration.players')
      ->orderBy('category_id')
      ->orderBy('position')
      ->get()
      ->groupBy('category_id');

    return view('frontend.event.results.show', compact('event', 'categories', 'categoryResults'));
  }



  /**
   * Show the form for editing the specified resource.
   *
   * @param  int  $id
   * @return \Illuminate\Http\Response
   */
  public function edit($id)
  {
    $event = Event::with([
      'regions',
      'admins',
      'eventCategories.category',
      'draws.draw_types',
      'draws.venues',
    ])->findOrFail($id);

    $this->authorize('event.manage', $event);

    // Optional safety: prevent editing events not assigned to a series
    // (enable if you want strict series control)
    /*
    if (request()->has('series_id')) {
      abort_unless((int)$event->series_id === (int)request('series_id'), 403);
    }
    */

    // Static lookup tables (same pattern as show)
    $eventTypes = cache()->remember('event_types', 3600, fn() => EventType::all());
    $users = cache()->remember('users_all', 3600, fn() => User::all());
    $categories = cache()->remember('categories_all', 3600, fn() => Category::all());

    return view('frontend.event.edit', compact(
      'event',
      'eventTypes',
      'users',
      'categories'
    ));
  }



  public function update(Request $request, $id)
  {
    $event = Event::findOrFail($id);
    $this->authorize('event.manage', $event);

    // Accept serialized "data=" or normal form data
    $payload = $request->has('data')
      ? tap([], fn(&$arr) => parse_str($request->input('data', ''), $arr))
      : $request->all();

    // Validate (trim to what you need)
    $validator = Validator::make($payload, [
      'name' => 'required|string|max:255',
      'start_date' => 'nullable|date',
      'endDate' => 'nullable|date|after_or_equal:start_date',
      'deadline' => 'nullable|string',
      'information' => 'nullable|string',
      'organizer' => 'nullable|string|max:255',
      'email' => 'nullable|email',
      'entry_fee' => 'nullable|numeric',
      'logo' => 'nullable|string|max:255',
      'venues' => 'nullable|string',
      'event_type' => 'required|integer|exists:eventtypes,id',
      'published' => 'nullable',
      'signUP' => 'nullable',
      'admins' => 'array',
      'admins.*' => 'integer|exists:users,id',
      'categories' => 'array',
      'categories.*' => 'integer|exists:categories,id',
    ]);
    if ($validator->fails()) {
      return response()->json(['status' => 'error', 'errors' => $validator->errors()], 422);
    }

    $get = fn($k, $d = null) => Arr::get($payload, $k, $d);
    $toYmd = function ($v) {
      if (!$v)
        return null;
      try {
        return Carbon::parse($v)->format('Y-m-d'); } catch (\Throwable) {
        return null; } };
    $toBool = fn($v) => in_array((string) $v, ['1', 'true', 'on'], true);

    $adminIds = collect((array) $get('admins', []))
      ->filter(fn($v) => $v !== null && $v !== '')
      ->map(fn($id) => (int) $id)->unique()->values()->all();

    $categoryIds = collect((array) $get('categories', []))
      ->filter(fn($v) => $v !== null && $v !== '')
      ->map(fn($id) => (int) $id)->unique()->values()->all();

    DB::transaction(function () use ($event, $get, $toYmd, $toBool, $adminIds, $categoryIds) {
      // Scalars
      $event->name = $get('name');
      $event->start_date = $toYmd($get('start_date'));
      $event->endDate = $toYmd($get('endDate'));
      $event->deadline = $get('deadline');          // keep TEXT
      $event->information = $get('information');
      $event->organizer = $get('organizer');
      $event->email = $get('email');
      $event->entryFee = $get('entry_fee');
      $event->logo = $get('logo');
      $event->venues = $get('venues');
      $event->eventType = $get('event_type');

      // Toggles
      $event->published = $toBool($get('published')) ? 'published' : 0;
      $event->signUp = $toBool($get('signUP')) ? 1 : 0;

      // Optional: keep first as "primary" admin in scalar column
      $event->admin = $adminIds[0] ?? null;

      app(\App\Services\EventFormatTransition::class)->update($event, $event->getDirty());
     
      // Save ALL admins & categories
     
     
        $event->admins()->sync($adminIds);
      
      if (method_exists($event, 'categories')) {
        $event->categories()->sync($categoryIds);
      }
    });

    return response()->json([
      'status' => 'ok',
      'message' => 'Event updated successfully',
      'id' => $event->id,
      'saved' => ['admins' => $adminIds, 'categories' => $categoryIds],
    ]);
  }

  public function destroy($id)
    {
      $event = Event::findOrFail($id);
      $this->authorize('event.manage', $event);
    }

    public function success($id)
    {
        $event = Event::find($id);
        return view('frontend.event.confirmation', compact('event'));
    }

    public function cancel()
    {

        return view('frontend.event.cancel');
    }

    public function convertDate($date)
    {
        $formatDate = $date->format('D d M Y');
        return $formatDate;
    }

    public function showDraw($id, PublicTournamentVisibility $visibility){
        $data['draw'] = Draw::with('event')->findOrFail($id);
        $visibility->ensureDrawIsVisible($data['draw'], auth()->user());
        return view('frontend.draw.show',$data);
    }

    public function getWinner($fixture)
    {

        $lastset = $fixture->teamResults->sortBy('set_nr')->last();
        if (isset($lastset)) {
            if ($lastset->team1_score > $lastset->team2_score) {
                return $fixture->region1;
            } else {
                return $fixture->region2;
            }
        }
    }
    public function getLoser($fixture)
    {

        $lastset = $fixture->teamResults->sortBy('set_nr')->last();
        if (isset($lastset)) {
            if ($lastset->team1_score > $lastset->team2_score) {
                return $fixture->region2;
            } else {
                return $fixture->region1;
            }
        }
    }

    public static function teamScore($team, $regions)
    {
        foreach ($regions as $region) {
            $scoreboard[$region->id] = $region;
            $scoreboard[$region->id]['score'] = 0;
        }
        //dd($scoreboard);

        $count = 0;
        //under 10

        $fixtures = TeamFixture::whereIn('draw_id', $team->pluck('id'))

            ->get();

        foreach ($fixtures as $fixture) {
            $result = TeamFixtureResult::where('team_fixture_id', $fixture->id)->orderBy('id', 'desc')->first();

            if (isset($result->team1_score) and isset($result->team2_score)) {

                if ($result->team1_score > $result->team2_score) {
                    $winreg = $result->fixtures->region1;
                    $scoreboard[$winreg]['score'] = $scoreboard[$winreg]['score'] + 1;
                    $count++;
                } else {
                    $count++;
                    $winreg = $result->fixtures->region2;
                    $scoreboard[$winreg]['score'] = $scoreboard[$winreg]['score'] + 1;
                    $count++;
                }
            } else {
                $data['notset'][] = $fixture;
            }
        }
        return $scoreboard;
       
    }

    public function getScoreWinner($drawtype, $fixture)
    {
        $results = $fixture->teamResults;
        // dd($results);
        switch ($drawtype) {
            case '1':
                if ($results->count() == 2) {
                    return 3;
                } else {
                    return 2;
                }

                break;

            default:
            $lastresult = $results->last();

            if ($lastresult->team1_score > $lastresult->team2_score) {
                if ($lastresult->team1_score == 7 && $lastresult->team2_score == 6) {
                    return 2;
                } else {
                    return 3;
                }
            } else {
                if ($lastresult->team2_score == 7 && $lastresult->team1_score == 6) {
                    return 2;
                } else {
                    return 3;
                }
            }
                break;
        }
        return 1;
    }
    public function getScoreLoser($drawtype, $fixture)
    {
        $results = $fixture->teamResults;

        switch ($drawtype) {
            case '1':
                if ($results->count() == 2) {
                    return 0;
                } else {
                    return 1;
                }

                break;

            default:
                $lastresult = $results->last();

                if ($lastresult->team1_score > $lastresult->team2_score) {
                    if ($lastresult->team2_score == 6 && $lastresult->team1_score == 7) {
                        return 1;
                    } else {
                        return 0;
                    }
                } else {
                    if ($lastresult->team1_score == 6  && $lastresult->team2_score == 7) {
                        return 1;
                    } else {
                        return 0;
                    }
                }
                return 0;
                break;
        }
        return;
    }
}
