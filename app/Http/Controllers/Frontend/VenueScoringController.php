<?php

namespace App\Http\Controllers\Frontend;

use App\Domain\Draws\Enums\FixtureState;
use App\Http\Controllers\Controller;
use App\Models\Draw;
use App\Models\DrawAuditLog;
use App\Models\Event;
use App\Models\Fixture;
use App\Models\OrderOfPlay;
use App\Models\TeamFixture;
use App\Models\Venue;
use App\Services\Scheduling\VenueMatchOrder;
use Carbon\CarbonInterface;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;

class VenueScoringController extends Controller
{
    public function __construct(private readonly VenueMatchOrder $venueMatchOrder)
    {
    }

    public function index(Request $request, Event $event): View
    {
        $this->authorize('event.score', $event);
        $request->validate([
            'schedule_source' => ['nullable', 'in:published,working'], 'date' => ['nullable', 'date_format:Y-m-d'],
            'queue' => ['nullable', 'in:uncompleted,unscheduled,completed,all'],
            'draw_ids' => ['sometimes', 'array', 'min:1', 'max:200'], 'draw_ids.*' => ['integer', 'distinct'],
        ]);
        $publishedSchedule = $request->input('schedule_source') === 'published';
        $publishedRows = $publishedSchedule
            ? app(\App\Services\Scheduling\SchedulePublicationService::class)->publishedRows($event)
            : collect();
        $user = $request->user();
        $restrictedVenueId = $user->is_event_score_keeper($event->id)
            ? $user->scoringVenueIdForEvent($event->id)
            : null;

        $unscheduledQueue = $request->input('queue') === 'unscheduled';
        abort_if($unscheduledQueue && ($publishedSchedule || $restrictedVenueId !== null), 403);

        $draws = $event->draws()
            ->with(['settings', 'flexibleMonrad', 'draw_types', 'categoryEvent.category'])
            ->withCount([
                'drawFixtures as progression_rr_total' => fn ($query) => $query->where('stage', 'RR'),
                'drawFixtures as progression_rr_completed' => fn ($query) => $query->where('stage', 'RR')->whereHas('fixtureResults'),
                'drawFixtures as progression_playoff_total' => fn ($query) => $query->where('stage', '!=', 'RR'),
                'drawFixtures as progression_pending_sources' => fn ($query) => $query->where('stage', '!=', 'RR')->where(fn ($slots) => $slots
                    ->where(fn ($slot) => $slot->whereNotNull('registration1_source_group_id')->whereNull('registration1_id'))
                    ->orWhere(fn ($slot) => $slot->whereNotNull('registration2_source_group_id')->whereNull('registration2_id'))),
            ])
            ->orderBy('drawName')
            ->get();
        $scheduleDrawIds = $request->input('draw_ids', []);
        if ($scheduleDrawIds) {
            abort_unless(count($scheduleDrawIds) === $draws->whereIn('id', $scheduleDrawIds)->count(), 404, 'A selected draw does not belong to this tournament.');
            $draws = $draws->whereIn('id', $scheduleDrawIds)->values();
        }
        $drawIds = $draws->pluck('id');
        // Automatic walkovers release working court bookings, but remain
        // reviewable in their original venue/date's completed list.
        $walkoverBookings = collect();
        $corrections = app(\App\Services\Draw\WalkoverResultCorrection::class);
        foreach ($draws as $recoveryDraw) {
            $record = $recoveryDraw->flexibleMonrad;
            foreach ($record?->graph['notification_pairs'] ?? [] as $key => $pair) {
                $fixtureId = (int) ($record->fixture_map[$key] ?? 0);
                if ($fixtureId && ($record->graph['automatic'][$key] ?? null) === 'walkover'
                    && ($booking = $corrections->originalBooking($recoveryDraw, $fixtureId))) $walkoverBookings->put($fixtureId, $booking);
            }
        }

        $venueIds = OrderOfPlay::query()
            ->whereIn('draw_id', $drawIds)
            ->whereNotNull('venue_id')
            ->pluck('venue_id')
            ->merge(TeamFixture::query()->whereIn('draw_id', $drawIds)->whereNotNull('venue_id')->pluck('venue_id'))
            ->merge($event->venues()->pluck('venues.id'))
            ->merge($publishedRows->pluck('venue_id'))->merge($walkoverBookings->pluck('venue_id'))
            ->unique()
            ->values();
        $venues = Venue::query()
            ->whereIn('id', $venueIds)
            ->when($restrictedVenueId !== null, fn ($query) => $query->whereKey($restrictedVenueId))
            ->orderBy('name')
            ->get();

        $selectedVenue = null;
        if ($request->filled('venue')) {
            abort_if($restrictedVenueId !== null && $request->integer('venue') !== $restrictedVenueId, 403);
            $selectedVenue = $venues->firstWhere('id', (int) $request->integer('venue'));
            abort_unless($selectedVenue, 404, 'This venue does not belong to the selected tournament.');
        } elseif ($restrictedVenueId !== null) {
            $selectedVenue = $venues->firstWhere('id', $restrictedVenueId);
            abort_unless($selectedVenue, 403, 'Your assigned scoring venue is unavailable. Contact the tournament organiser.');
        }
        if ($publishedSchedule && $selectedVenue) {
            $publishedRows = $publishedRows->where('venue_id', $selectedVenue->id)->values();
        }

        $selectedDraw = null;
        if ($request->filled('draw')) {
            $selectedDraw = $draws->firstWhere('id', (int) $request->integer('draw'));
            abort_unless($selectedDraw, 404, 'This draw does not belong to the selected tournament.');
        }

        $availableDates = $publishedSchedule
            ? $publishedRows->when($selectedDraw, fn ($rows) => $rows->where('draw_id', $selectedDraw->id))
                ->pluck('scheduled_at')->map(fn ($time) => substr($time, 0, 10))
            : OrderOfPlay::query()->whereIn('draw_id', $drawIds)->whereNotNull('time')
                ->when($selectedDraw, fn ($query) => $query->where('draw_id', $selectedDraw->id))
                ->when($selectedVenue, fn ($query) => $query->where('venue_id', $selectedVenue->id))
                ->selectRaw('DISTINCT DATE(time) AS schedule_date')->pluck('schedule_date')
                ->merge(TeamFixture::query()->whereIn('draw_id', $drawIds)->whereNotNull('scheduled_at')
                    ->when($selectedDraw, fn ($query) => $query->where('draw_id', $selectedDraw->id))
                    ->when($selectedVenue, fn ($query) => $query->where('venue_id', $selectedVenue->id))
                    ->selectRaw('DISTINCT DATE(scheduled_at) AS schedule_date')->pluck('schedule_date'));
        if (!$publishedSchedule) $availableDates = $availableDates->merge($walkoverBookings
            ->when($selectedDraw, fn ($rows) => $rows->where('draw_id', $selectedDraw->id))
            ->when($selectedVenue, fn ($rows) => $rows->where('venue_id', $selectedVenue->id))
            ->pluck('time')->map(fn ($time) => substr($time, 0, 10)));
        $availableDates = $availableDates->filter()->unique()->sort()->values();
        if ($publishedSchedule && $request->filled('date')) {
            $publishedRows = $publishedRows->filter(fn ($row) => substr($row['scheduled_at'], 0, 10) === $request->input('date'))->values();
        }

        $fixtures = Fixture::query()
            ->whereIn('draw_id', $drawIds)
            ->when(! $publishedSchedule && ! $unscheduledQueue && $request->filled('date'), fn ($query) => $query->where(fn ($dateScope) => $dateScope
                ->whereHas('orderOfPlay', fn ($schedule) => $schedule->whereDate('time', $request->input('date')))
                ->orWhere(fn ($closed) => $closed->whereDoesntHave('orderOfPlay')->whereIn('id', $walkoverBookings->filter(fn ($row) => substr($row['time'], 0, 10) === $request->input('date'))->keys()))))
            ->when($selectedDraw, fn ($query) => $query->where('draw_id', $selectedDraw->id))
            ->when($publishedSchedule, fn ($query) => $query->whereIn('id', $publishedRows->where('fixture_kind', 'individual')->pluck('fixture_id')))
            ->when($selectedVenue && ! $publishedSchedule, fn ($query) => $query->where(fn ($venueScope) => $venueScope
                ->whereHas('orderOfPlay', fn ($schedule) => $schedule->where('venue_id', $selectedVenue->id))
                ->orWhere(fn ($closed) => $closed->whereDoesntHave('orderOfPlay')->whereIn('id', $walkoverBookings->where('venue_id', $selectedVenue->id)->keys()))))
            ->when($unscheduledQueue, fn ($query) => $query->whereDoesntHave('orderOfPlay', fn ($schedule) => $schedule->whereNotNull('time')))
            ->with([
                'draw.settings',
                'draw.flexibleMonrad',
                'draw.categoryEvent.category',
                'registration1.players',
                'registration2.players',
                'fixtureResults',
                'orderOfPlay.venue',
            ])
            ->orderBy(OrderOfPlay::select('time')->whereColumn('fixture_id', 'fixtures.id')->limit(1))
            ->orderBy('draw_id')
            ->orderBy('round')
            ->orderBy('match_nr')
            ->when(! $publishedSchedule, fn ($query) => $query->limit(500))
            ->get();

        foreach ($fixtures as $fixture) {
            if (!$fixture->orderOfPlay && $walkoverBookings->has($fixture->id)) {
                $fixture->setAttribute('scoring_original_booking', $walkoverBookings->get($fixture->id));
            }
        }

        $teamFixtures = TeamFixture::query()
            ->whereIn('draw_id', $drawIds)
            ->when(! $publishedSchedule && ! $unscheduledQueue && $request->filled('date'), fn ($query) => $query->whereDate('scheduled_at', $request->input('date')))
            ->when($publishedSchedule, fn ($query) => $query->whereIn('id', $publishedRows->where('fixture_kind', 'team')->pluck('fixture_id')))
            ->whereHas('draw', fn ($query) => $query->where('event_id', $event->id))
            ->when($selectedDraw, fn ($query) => $query->where('draw_id', $selectedDraw->id))
            ->when($selectedVenue && ! $publishedSchedule, fn ($query) => $query->where('venue_id', $selectedVenue->id))
            ->when($unscheduledQueue, fn ($query) => $query->whereNull('scheduled_at'))
            ->with([
                'draw.settings',
                'draw.flexibleMonrad',
                'draw.categoryEvent.category',
                'fixturePlayers.player1',
                'fixturePlayers.player2',
                'fixtureResults',
                'venue',
                'homeTeam',
                'awayTeam',
                'region1Name',
                'region2Name',
            ])
            ->inPlayOrder()
            ->when(! $publishedSchedule, fn ($query) => $query->limit(500))
            ->get();

        app(\App\Services\TeamFixtureLineupPresenter::class)->prepare($teamFixtures);
        app(\App\Services\Scoring\FixtureParticipantLabels::class)->prepare($fixtures);

        $matches = $fixtures->concat($teamFixtures);
        if ($publishedSchedule) {
            foreach ($matches as $match) {
                $workingVenueId = $match instanceof Fixture ? $match->orderOfPlay?->venue_id : $match->venue_id;
                $match->setAttribute('scoring_venue_changed', $restrictedVenueId !== null && (int) $workingVenueId !== $restrictedVenueId);
            }
            app(\App\Services\Scheduling\SchedulePublicationService::class)->projectFixtures($matches);
            $matches = $matches->filter(fn ($match) => ! $selectedVenue || (int) $match->venue_id === (int) $selectedVenue->id);
        }
        $matches = $matches
            ->sort(fn ($left, $right): int => $this->venueMatchOrder->compare($left, $right))
            ->values();
        $unscheduledPrerequisites = !$publishedSchedule && $restrictedVenueId === null
            ? app(\App\Services\Scoring\UnscheduledScoringPrerequisites::class)->forVisibleFixtures($event, $fixtures, $user)
            : collect();

        $presentation = app(\App\Services\Scoring\ScoringMatchPresentation::class);
        $presentation->prepare($matches);
        $presentation->prepare($unscheduledPrerequisites);
        $unscheduledPrerequisites = $unscheduledPrerequisites->reject(fn ($match) => $match->scoring_resolved)->values();
        $completed = $matches->filter(fn ($match) => $match->scoring_resolved)->count();
        $ready = $matches->reject(fn ($match) => $match->scoring_resolved || $match->scoring_blocked)->filter(fn ($match) => $match instanceof Fixture
            ? app(\App\Services\Scoring\VenueQueueState::class)->hasKnownParticipants($match)
            : ($match->fixturePlayers->isNotEmpty() || ($match->homeTeam && $match->awayTeam)))->count();
        $nextMatches = $matches->filter(fn ($match) =>
            app(\App\Services\Scoring\VenueQueueState::class)->waiting($match)
        )->take(2)->values();

        $recentActivity = DrawAuditLog::query()
            ->whereIn('draw_id', $drawIds)
            ->whereIn('action', [
                'match_started', 'match_stopped',
                'score_saved', 'score_corrected', 'bracket_score_saved',
                'bracket_score_corrected', 'score_deleted', 'monrad_score_changed',
            ])
            ->with(['draw:id,drawName', 'user:id,name'])
            ->latest()
            ->limit(12)
            ->get();

        // Use the whole draw, including matches outside the visible venue/date.
        // Scoring permission alone never grants playoff progression permission.
        $visibleDrawIds = $matches->pluck('draw_id')->unique();
        $playoffProgression = $draws->filter(fn (Draw $draw) => $visibleDrawIds->contains($draw->id)
            && in_array($draw->settings?->workflow, ['round_robin_playoffs', 'round_robin_round_robin'], true)
            && ! $draw->isTeamDraw() && $user->can('progress', $draw))
            ->mapWithKeys(function (Draw $draw) {
              $completion = app(\App\Services\Draw\RoundRobinProgressReadiness::class)->forDraw($draw);
              return [$draw->id => [
                'drawName' => $draw->drawName,
                'total' => $completion['round_robin']['total'],
                'completed' => $completion['round_robin']['completed'],
                'ready' => $completion['ready'],
                'pending' => $completion['pending'],
                'kind' => $completion['kind'],
                'destination' => $completion['destination'],
                'message' => $completion['message'],
                'standingsUrl' => route('backend.draw.roundrobin.show', $draw).'#standings',
                'url' => route('backend.draw.progress', $draw),
                'reviewUrl' => route('backend.draw.progress-review', $draw),
              ]];
            });

        return view('frontend.scoring.workspace', [
            'event' => $event,
            'draws' => $draws,
            'venues' => $venues,
            'matches' => $matches,
            'selectedVenue' => $selectedVenue,
            'selectedDraw' => $selectedDraw,
            'completed' => $completed,
            'ready' => $ready,
            'nextMatches' => $nextMatches,
            'recentActivity' => $recentActivity,
            'operatorName' => (string) $request->session()->get('venue_scoring.operator', ''),
            'venueRestricted' => $restrictedVenueId !== null,
            'scheduleSource' => $publishedSchedule ? 'published' : 'working',
            'scheduleDate' => $unscheduledQueue ? null : $request->input('date'),
            'availableDates' => $availableDates,
            'scheduleDrawIds' => $scheduleDrawIds,
            'playoffProgression' => $playoffProgression,
            'unscheduledPrerequisites' => $unscheduledPrerequisites,
        ]);
    }

    public function printVenue(Request $request, Event $event, Venue $venue): View|\Illuminate\Http\Response
    {
        $this->authorize('event.score', $event);
        $this->requireAssignedVenue($request, $event, (int) $venue->id);
        abort_unless($event->venues()->whereKey($venue->id)->exists()
            || $event->draws()->whereHas('venues', fn ($query) => $query->where('venues.id', $venue->id))->exists(), 404);
        $validated = $request->validate([
            'source' => ['nullable', 'in:published,working'],
            'date' => ['nullable', 'date_format:Y-m-d'],
            'download' => ['sometimes', 'boolean'],
        ]);
        // A venue sheet always prints the full venue, rather than a filtered scoring queue.
        $request->replace($validated);
        $renderer = app(\App\Http\Controllers\Backend\HeadOfficeController::class);
        if ((int) $event->eventType === 3) {
            return $renderer->renderVenueFixtures($request, $event, $venue);
        }
        $request->merge([
            'print_type' => 'venue', 'venue_id' => $venue->id,
            'include_standings' => false, 'download' => $request->boolean('download'),
            'schedule_source' => $validated['source'] ?? 'published',
        ]);

        return $renderer->renderDrawPack($request, $event);
    }

    public function emailOrderOfPlay(Request $request, Event $event, Venue $venue): \Illuminate\Http\Response
    {
        $data = $this->orderOfPlayData($request, $event, $venue);
        $delivery = app(\App\Services\Scoring\OrderOfPlayDelivery::class);

        return response()->view('frontend.scoring.email-order-of-play', $data + [
            'requestKey' => (string) \Illuminate\Support\Str::uuid(),
            'reviewToken' => $delivery->reviewToken($event, $request->user(), $venue, $data['scope'], $data['rows']),
        ])->header('Cache-Control', 'private, no-store');
    }

    public function previewOrderOfPlayEmail(Request $request, Event $event, Venue $venue): \Illuminate\Http\Response
    {
        $data = $this->orderOfPlayData($request, $event, $venue);
        $token = $request->validate(['review_token' => ['required', 'string', 'size:64']])['review_token'];
        $delivery = app(\App\Services\Scoring\OrderOfPlayDelivery::class);
        abort_unless(hash_equals($delivery->reviewToken($event, $request->user(), $venue, $data['scope'], $data['rows']), $token), 409,
            'The order of play changed. Open Email order of play again to review the current copy.');

        return response($delivery->pdf($event, $venue, $data['scope'], $data['rows']))
            ->header('Content-Type', 'application/pdf')->header('Content-Disposition', 'inline; filename="order-of-play.pdf"')
            ->header('Cache-Control', 'private, no-store');
    }

    public function sendOrderOfPlayEmail(Request $request, Event $event, Venue $venue): RedirectResponse|JsonResponse
    {
        $data = $this->orderOfPlayData($request, $event, $venue);
        $input = $request->validate(['recipient' => ['required', 'string', 'email:rfc', 'max:254'],
            'request_key' => ['required', 'uuid'], 'review_token' => ['required', 'string', 'size:64']]);
        $result = app(\App\Services\Scoring\OrderOfPlayDelivery::class)->queue($event, $request->user(), $venue,
            $data['scope'], $data['rows'], $input['recipient'], $input['request_key'], $input['review_token']);
        if ($request->expectsJson()) return response()->json($result, $result['failed'] ? 422 : 200);

        return redirect()->route('frontend.scoring.workspace', ['event' => $event, 'venue' => $venue,
            'schedule_source' => $data['scope']['source'], 'date' => $data['scope']['date'], 'draw_ids' => $data['scope']['draw_ids']])
            ->with($result['failed'] ? 'error' : 'success', $result['message']);
    }

    private function orderOfPlayData(Request $request, Event $event, Venue $venue): array
    {
        $this->authorize('event.score', $event);
        $this->requireAssignedVenue($request, $event, $venue->id);
        $input = $request->validate(['source' => ['required', 'in:published,working'], 'date' => ['nullable', 'date_format:Y-m-d'],
            'draw' => ['nullable', 'integer'], 'draw_ids' => ['sometimes', 'array', 'min:1', 'max:200'],
            'draw_ids.*' => ['required', 'integer', 'distinct']]);
        // Reuse the scoring queue's authorized filters and published projection. The print options
        // endpoint deliberately prints a full venue and must not silently widen this email scope.
        $query = ['venue' => $venue->id, 'schedule_source' => $input['source'], 'date' => $input['date'] ?? null];
        foreach (['draw', 'draw_ids'] as $key) if (isset($input[$key])) $query[$key] = $input[$key];
        $scopedRequest = $request->duplicate($query, []);
        $scopedRequest->setMethod('GET');
        $data = $this->index($scopedRequest, $event)->getData();
        abort_if($data['matches']->count() >= 500, 422, 'Select a day or draw with fewer than 500 matches before emailing.');
        $ids = $data['selectedDraw'] ? [$data['selectedDraw']->id] : $data['draws']->pluck('id')->map(fn ($id) => (int) $id)->all();
        sort($ids);
        $scope = ['source' => $input['source'], 'date' => $input['date'] ?? null, 'draw_ids' => $ids];
        $delivery = app(\App\Services\Scoring\OrderOfPlayDelivery::class);
        abort_unless($delivery->allowed($event, $request->user(), $venue->id, $ids), 403);

        return ['event' => $event, 'venue' => $venue, 'scope' => $scope,
            'rows' => $delivery->rows($data['matches']),
            'drawNames' => $data['draws']->whereIn('id', $ids)->pluck('drawName')->all()];
    }

    public function operator(Request $request, Event $event): RedirectResponse
    {
        $this->authorize('event.score', $event);
        $validated = $request->validate([
            'operator' => ['required', 'string', 'max:80'],
        ]);

        $request->session()->put('venue_scoring.operator', trim($validated['operator']));

        return back()->with('success', 'Scoring operator saved for this telephone.');
    }

    public function setChallengeDeclined(Request $request, Event $event, Fixture $fixture): JsonResponse
    {
        $this->authorize('event.score', $event);
        abort_unless((int) $fixture->draw?->event_id === (int) $event->id, 404);
        $data = $request->validate(['revision' => ['required', 'integer', 'min:0'],
            'registration_id' => ['required', 'integer', 'min:1'], 'declined' => ['required', 'boolean']]);
        app(\App\Services\Draw\FlexibleMonradService::class)->challengeDecline($fixture->draw, (int) $fixture->id,
            (int) $data['registration_id'], (int) $data['revision'], (bool) $data['declined'], $request->user());
        return response()->json(['success' => true, 'message' => $data['declined']
            ? 'Challenge declined for this player. It becomes a walkover when both players qualify.'
            : 'Pending challenge declaration cancelled.']);
    }

    public function setFixturePlaying(Request $request, Event $event, Fixture $fixture): JsonResponse
    {
        $this->authorize('event.score', $event);
        $validated = $request->validate(['playing' => ['sometimes', 'boolean'], 'participant_revision' => ['nullable', 'string', 'size:64']]);
        $playing = array_key_exists('playing', $validated) ? (bool) $validated['playing'] : true;

        return DB::transaction(function () use ($request, $event, $fixture, $playing): JsonResponse {
            Event::whereKey($event->id)->lockForUpdate()->firstOrFail();
            $draw = Draw::whereKey($fixture->draw_id)->lockForUpdate()->firstOrFail();
            abort_unless((int) $draw->event_id === (int) $event->id, 404);
            $record = \App\Models\FlexibleMonradDraw::where('draw_id', $draw->id)->lockForUpdate()->first();
            $fixtures = Fixture::query()->where('draw_id', $draw->id)
                ->when(!$record?->graph, fn ($query) => $query->whereKey($fixture->id))
                ->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            $fixture = $fixtures->get($fixture->id);
            abort_unless($fixture && (int) $fixture->draw_id === (int) $draw->id, 409, 'Fixture relationships changed. Reload the court list.');
            $results = \App\Models\FixtureResult::whereIn('fixture_id', $fixtures->keys())->orderBy('fixture_id')->orderBy('id')->lockForUpdate()->get()->groupBy('fixture_id');
            foreach ($fixtures as $row) $row->setRelation('fixtureResults', $results->get($row->id, collect()));
            $fixture->setRelation('draw', $draw);
            $draw->setRelation('flexibleMonrad', $record);
            $fixture->setRelation('orderOfPlay', OrderOfPlay::where('fixture_id', $fixture->id)->lockForUpdate()->first());

            abort_unless((int) $fixture->draw?->event_id === (int) $event->id, 404);
            abort_if($fixture->draw->locked, 403, 'Draw is locked.');
            $presentation = clone $fixture;
            app(\App\Services\Scoring\ScoringMatchPresentation::class)->prepare(collect([$presentation]));
            if ($presentation->scoring_requires_participant_revision || $request->filled('participant_revision')) {
                abort_unless(is_string($presentation->scoring_participant_revision)
                    && is_string($request->input('participant_revision'))
                    && hash_equals($presentation->scoring_participant_revision, $request->input('participant_revision')),
                    409, 'The players or earlier results changed. Reload the court list before calling this match.');
            }
            abort_if($presentation->scoring_no_match_required || $presentation->scoring_blocked, 422,
                $presentation->scoring_outcome_label ?? 'This match does not require play.');
            abort_if($presentation->scoring_automatic_walkover || $presentation->scoring_resolved || $fixture->isResolvedForScoring(), 422, 'A completed match cannot be moved on or off court.');
            if ($playing) {
                abort_unless(app(\App\Services\Scoring\VenueQueueState::class)->hasKnownParticipants($presentation), 422, 'Both players must be known before the match can start.');
            }

            $venueId = $fixture->orderOfPlay?->venue_id;
            $this->requireAssignedVenue($request, $event, $venueId === null ? null : (int) $venueId);

            $status = $playing ? FixtureState::STATUS_PARTIAL : FixtureState::STATUS_PENDING;
            $assigningPair = $playing && $presentation->scoring_requires_participant_revision
                && [(int) $fixture->registration1_id, (int) $fixture->registration2_id] !== $presentation->scoring_assigned_pair;
            if ((int) $fixture->match_status !== $status || $assigningPair) {
                $updates = ['match_status' => $status];
                if ($playing && $presentation->scoring_requires_participant_revision) {
                    [$updates['registration1_id'], $updates['registration2_id']] = $presentation->scoring_assigned_pair;
                }
                $fixture->update($updates);
                DrawAuditLog::record($fixture->draw_id, $playing ? 'match_started' : 'match_stopped', $fixture->id, [
                    'fixture_type' => 'individual',
                    'venue_id' => $venueId,
                    'participant_ids' => [(int) $fixture->registration1_id, (int) $fixture->registration2_id],
                ]);
            }

            return response()->json([
                'success' => true,
                'status' => $playing ? 'playing' : 'outstanding',
                'message' => $playing ? 'Players are now marked on court.' : 'Players are now marked off court.',
            ]);
        });
    }

    /**
     * Backward compatibility for route caches created before the action was renamed.
     */
    public function startFixture(Request $request, Event $event, Fixture $fixture): JsonResponse
    {
        return $this->setFixturePlaying($request, $event, $fixture);
    }

    public function setTeamFixturePlaying(Request $request, Event $event, TeamFixture $fixture): JsonResponse
    {
        $this->authorize('event.score', $event);
        $validated = $request->validate(['playing' => ['sometimes', 'boolean'], 'participant_revision' => ['nullable', 'string', 'size:64']]);
        $playing = array_key_exists('playing', $validated) ? (bool) $validated['playing'] : true;

        return DB::transaction(function () use ($request, $event, $fixture, $playing): JsonResponse {
            \App\Models\Event::whereKey($event->id)->lockForUpdate()->firstOrFail();
            $draw = \App\Models\Draw::whereKey($fixture->draw_id)->lockForUpdate()->firstOrFail();
            $tie = $fixture->team_tie_id ? \App\Models\TeamTie::whereKey($fixture->team_tie_id)->lockForUpdate()->firstOrFail() : null;
            $fixture = TeamFixture::query()->lockForUpdate()->findOrFail($fixture->id);
            abort_if($fixture->draw_id !== $draw->id || $fixture->team_tie_id !== $tie?->id || ($tie && $tie->draw_id !== $draw->id), 409, 'Fixture relationships changed.');
            $fixture->setRelation('draw', $draw);
            $fixture->setRelation('fixtureResults', $fixture->fixtureResults()->lockForUpdate()->get());
            app(\App\Services\TeamParticipantHistoryService::class)->assertRevision($fixture, (int) $draw->event_id, $request->input('participant_revision'));

            abort_unless((int) $fixture->draw?->event_id === (int) $event->id, 404);
            $this->authorize('team-fixture.saveScore', $fixture);
            abort_if($fixture->draw->locked, 403, 'Draw is locked.');
            abort_if($playing && app(\App\Services\TeamDrawScoringPublicationService::class)->blocksScoring($draw, $tie, locked: true),
                409, 'Validate and publish the tie before starting play.');
            abort_if($fixture->fixtureResults->isNotEmpty(), 422, 'A completed match cannot be moved on or off court.');

            $this->requireAssignedVenue($request, $event, $fixture->venue_id === null ? null : (int) $fixture->venue_id);

            $status = $playing ? FixtureState::STATUS_PARTIAL : FixtureState::STATUS_PENDING;
            if ((int) $fixture->match_status !== $status) {
                $fixture->update(['match_status' => $status]);
                DrawAuditLog::record($fixture->draw_id, $playing ? 'match_started' : 'match_stopped', $fixture->id, [
                    'fixture_type' => 'team',
                    'venue_id' => $fixture->venue_id,
                ]);
            }

            return response()->json([
                'success' => true,
                'status' => $playing ? 'playing' : 'outstanding',
                'message' => $playing ? 'Players are now marked on court.' : 'Players are now marked off court.',
            ]);
        });
    }

    /**
     * Backward compatibility for route caches created before the action was renamed.
     */
    public function startTeamFixture(Request $request, Event $event, TeamFixture $fixture): JsonResponse
    {
        return $this->setTeamFixturePlaying($request, $event, $fixture);
    }

    private function requireAssignedVenue(Request $request, Event $event, ?int $venueId): void
    {
        if ($request->user()->is_event_score_keeper($event->id)) {
            abort_unless($request->user()->canScoreVenue($event->id, $venueId), 403);
        }
    }

    private function scheduledTime(Fixture|TeamFixture $match): int
    {
        $time = $match instanceof Fixture ? $match->orderOfPlay?->time : $match->scheduled_at;

        if ($time instanceof CarbonInterface) {
            return $time->getTimestamp();
        }

        return $time ? strtotime((string) $time) : PHP_INT_MAX;
    }

    private function hasKnownParticipants(Fixture|TeamFixture $match): bool
    {
        return $match instanceof Fixture
            ? (bool) ($match->registration1_id && $match->registration2_id)
            : (bool) ($match->fixturePlayers->isNotEmpty() || ($match->homeTeam && $match->awayTeam));
    }

}
