<?php

namespace App\Http\Controllers\Api;

use App\Domain\Draws\Exceptions\DrawMutationException;
use App\Domain\Draws\Guards\DrawGuard;
use App\Domain\Draws\Services\BracketRenderService;
use App\Domain\Engine\EngineRouter;
use App\Http\Controllers\Controller;
use App\Models\Draw;
use App\Models\DrawAuditLog;
use App\Models\Fixture;
use App\Services\DrawService;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class DrawApiController extends Controller
{
    public function __construct(
        protected DrawService         $service,
        protected EngineRouter        $engine,
        protected BracketRenderService $bracketRenderer,
    ) {}

    // ─────────────────────────────────────────────
    // GET /api/draws/{draw}/hub
    // ─────────────────────────────────────────────
    public function hub(Draw $draw)
    {
        $this->authorize('view', $draw);

        $hub = $this->service->loadRoundRobinHub($draw);
        $groups = $draw->groups()->with('groupRegistrations.registration.players')
            ->orderBy('round_robin_phase')->orderBy('qualifying_position')->orderBy('name')->get();
        $draw->setRelation('groups', $groups);

        return response()->json([
            'success'    => true,
            'locked'     => (bool) $draw->locked,
            'published'  => (bool) $draw->published,
            'engineMode' => $draw->engine_mode ?? 'legacy',
            'scoreRevisions' => app(\App\Services\Draw\IndividualScoreRevision::class)->forDraw($draw),
            'standings'  => $hub['standings'] ?? [],
            'rrFixtures' => $hub['rrFixtures'] ?? [],
            'oops'       => $hub['oops'] ?? [],
            'groups'     => $groups->map(fn ($group) => [
                'id' => $group->id, 'name' => $group->presentationName(),
                'round_robin_phase' => $group->round_robin_phase, 'qualifying_position' => $group->qualifying_position,
                'registrations' => $group->groupRegistrations->map(fn ($member) => [
                    'id' => $member->registration_id, 'display_name' => $member->registration?->display_name ?? 'Unknown',
                    'seed' => $member->seed ?? 9999,
                ])->values(),
            ])->values(),
            'can_assign' => request()->user()->can('modifyGroups', $draw)
                && \App\Services\Draw\DrawMutationPolicy::for($draw)->canEditAssignments(),
            'can_generate' => request()->user()->can('generateFixtures', $draw)
                && \App\Services\Draw\DrawMutationPolicy::for($draw)->canGenerateFixtures(),
            'progression_html' => view('backend.draw.roundrobin.progression-status', ['draw' => $draw])->render(),
        ]);
    }

    // ─────────────────────────────────────────────
    // POST /api/draws/{draw}/fixtures/{fixture}/score
    // ─────────────────────────────────────────────
    public function storeScore(Request $request, Draw $draw, Fixture $fixture)
    {
        $this->authorize('saveScore', $draw);
        return app(\App\Services\Draw\IndividualScoreRevision::class)->locked($draw, $fixture,
            fn ($currentDraw, $currentFixture) => $this->storeScoreLocked($request, $currentDraw, $currentFixture));
    }

    private function storeScoreLocked(Request $request, Draw $draw, Fixture $fixture)
    {
        $this->authorize('saveScore', $draw);
        if ($request->user()->is_event_score_keeper($draw->event_id)) {
            $venueId = $fixture->orderOfPlay?->venue_id;
            abort_unless($request->user()->canScoreVenue($draw->event_id, $venueId === null ? null : (int) $venueId), 403);
        }

        // Published draws remain scoreable; locking is the operational stop.
        if ($draw->locked) {
            return response()->json(['success' => false, 'message' => 'Draw is locked.'], 403);
        }

        // Guard: fixture must belong to this draw
        if ((int) $fixture->draw_id !== (int) $draw->id) {
            return response()->json(['success' => false, 'message' => 'Fixture does not belong to this draw.'], 422);
        }

        // Guard: fixture must be scoreable (not verified)
        try {
            DrawGuard::requireScoreable($fixture);
        } catch (DrawMutationException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 403);
        }

        app(\App\Services\Draw\IndividualScoreRevision::class)->assertCurrent($fixture, $request->input('score_revision'));

        abort_if($request->filled('walkover_reason'), 422, 'Medical walkovers are supported in Cavaliers Flexible Monrad scoring only.');
        if ($request->filled('walkover_winner_id')) {
            $data = $request->validate(['walkover_winner_id' => 'required|integer|min:1', 'sets' => 'prohibited',
                'deciding_point_winner_id' => 'prohibited', 'retired_registration_id' => 'prohibited']);
            $this->service->saveWalkover($fixture, (int) $data['walkover_winner_id']);
            return response()->json(['success' => true, 'result' => 'W/O']);
        }

        $validated = $request->validate([
            'sets'   => $fixture->stage === 'RR' && $request->filled('retired_registration_id') ? 'sometimes|array' : 'required|array|min:1',
            'sets.*' => ['required', 'string', 'regex:/^\d+-\d+$/'],
            'retired_registration_id' => 'nullable|integer|min:1',
        ]);

        $validSets = array_map(function ($set) {
            [$a, $b] = array_map('intval', explode('-', $set));
            return [$a, $b];
        }, $validated['sets'] ?? []);
        if (isset($validated['retired_registration_id'])) {
            $request->validate(['deciding_point_winner_id' => 'prohibited', 'walkover_winner_id' => 'prohibited']);
            $this->service->saveRetirement($fixture, $validSets, (int) $validated['retired_registration_id']);
            return response()->json(['success' => true, 'result' => 'RET']);
        }
        $previousWalkover = $fixture->isWalkover();
        $previousRetiredRegistrationId = $fixture->retiredRegistrationId();
        $previousWinner = $fixture->winner_registration;
        $previousSets = $fixture->fixtureResults()->orderBy('set_nr')->get()->map(fn ($result) => [
            (int) $result->registration1_score,
            (int) $result->registration2_score,
        ])->values()->all();

        $decision = $request->validate(['deciding_point_winner_id' => 'nullable|integer|min:1']);
        $decidingPointWinnerId = isset($decision['deciding_point_winner_id']) ? (int) $decision['deciding_point_winner_id'] : null;
        $scoreValidation = app(\App\Domain\Draws\Services\ScoreValidationService::class)
            ->validate($fixture, $validSets, $decidingPointWinnerId);
        if (! $scoreValidation['valid']) {
            return response()->json(['success' => false, 'message' => $scoreValidation['message']], 422);
        }
        $wins1 = count(array_filter($validSets, fn ($set) => $set[0] > $set[1]));
        $wins2 = count(array_filter($validSets, fn ($set) => $set[1] > $set[0]));
        $newWinner = app(\App\Services\IndividualMatchOutcomeService::class)->winnerFromSets($fixture, $validSets, $decidingPointWinnerId);
        $normalized = app(\App\Services\Draw\TimedRoundRobinCompletionService::class)->finalizeIdentical($fixture, $validSets, $decidingPointWinnerId);
        if ($normalized !== null) return response()->json($normalized);
        if (($fixture->stage === 'RR' && ($fixture->isWalkover() || $fixture->isRetired())) || (($previousSets !== [] || $fixture->isWalkover()) && (int) $fixture->winner_registration !== (int) $newWinner)) {
            app(\App\Services\Draw\DrawRecoveryImpactService::class)->assertSafeOrdinaryCorrection($fixture);
        }

        $response = DB::transaction(function () use ($draw, $fixture, $validSets, $decidingPointWinnerId) {
            if ($fixture->stage === 'RR') {
                $resp = $this->service->saveScore($fixture, $validSets);
                $hub  = $this->service->loadRoundRobinHub($draw);
                $resp['standings']  = $hub['standings'] ?? [];
                $resp['rrFixtures'] = $hub['rrFixtures'] ?? [];
                $resp['oops']       = $hub['oops'] ?? [];
                return $resp;
            }

            // Bracket stages — route through the service (which uses EngineRouter internally)
            return $this->service->saveBracketScore($fixture, $validSets, $decidingPointWinnerId);
        });

        DrawAuditLog::record($draw->id, $previousSets ? 'score_corrected' : 'score_saved', $fixture->id, [
            'stage' => $fixture->stage,
            'previous_sets' => $previousSets,
            'previous_walkover' => $previousWalkover, 'previous_winner' => $previousWinner, 'previous_retired_registration_id' => $previousRetiredRegistrationId,
            'sets'  => $validSets,
          'deciding_point_winner_id' => $decidingPointWinnerId,
        ]);

        return response()->json(['success' => true] + $response);
    }

    // ─────────────────────────────────────────────
    // DELETE /api/draws/{draw}/fixtures/{fixture}/score
    // ─────────────────────────────────────────────
    public function deleteScore(Request $request, Draw $draw, Fixture $fixture)
    {
        $this->authorize('deleteScore', $draw);
        return app(\App\Services\Draw\IndividualScoreRevision::class)->locked($draw, $fixture,
            fn ($currentDraw, $currentFixture) => $this->deleteScoreLocked($request, $currentDraw, $currentFixture));
    }

    private function deleteScoreLocked(Request $request, Draw $draw, Fixture $fixture)
    {
        abort_if($fixture->isRoundRobinVoided(), 409, 'This match is void. Preserve its original result history.');
        // Guard before authorize so JSON body is preserved for locked/published draws
        if ($draw->locked) {
            return response()->json(['success' => false, 'message' => 'Draw is locked.'], 403);
        }

        $this->authorize('deleteScore', $draw);
        if (auth()->user()->is_event_score_keeper($draw->event_id)) {
            $venueId = $fixture->orderOfPlay?->venue_id;
            abort_unless(auth()->user()->canScoreVenue($draw->event_id, $venueId === null ? null : (int) $venueId), 403);
        }

        // Guard: fixture must belong to this draw
        if ((int) $fixture->draw_id !== (int) $draw->id) {
            return response()->json(['success' => false, 'message' => 'Fixture does not belong to this draw.'], 422);
        }

        app(\App\Services\Draw\IndividualScoreRevision::class)->assertCurrent($fixture, $request->input('score_revision'));

        // Load results before the transaction clears them
        $fixture->loadMissing('fixtureResults');
        $previousWalkover = $fixture->isWalkover();
        $previousRetiredRegistrationId = $fixture->retiredRegistrationId();
        $previousWinner = $fixture->winner_registration;
        $previousSets = $fixture->fixtureResults->sortBy('set_nr')->map(fn ($result) => [
            (int) $result->registration1_score,
            (int) $result->registration2_score,
        ])->values()->all();
        app(\App\Services\Draw\DrawRecoveryImpactService::class)->assertSafeOrdinaryCorrection($fixture);

        DB::transaction(function () use ($draw, $fixture) {
            // Route rollback through EngineRouter (canonical or legacy depending on draw mode)
            $this->engine->forDraw($draw)->rollbackFixture(
                $fixture,
                fn(Fixture $fx) => $this->_legacyRollback($fx)
            );
        });

        DrawAuditLog::record($draw->id, 'score_deleted', $fixture->id, [
            'stage' => $fixture->stage,
            'previous_sets' => $previousSets,
            'previous_walkover' => $previousWalkover, 'previous_winner' => $previousWinner, 'previous_retired_registration_id' => $previousRetiredRegistrationId,
        ]);

        // Return fresh hub data so RR state updates correctly
        $hub = $this->service->loadRoundRobinHub($draw);

        return response()->json([
            'success'    => true,
            'message'    => 'Score deleted',
            'standings'  => $hub['standings'] ?? [],
            'rrFixtures' => $hub['rrFixtures'] ?? [],
            'oops'       => $hub['oops'] ?? [],
        ]);
    }

    // ─────────────────────────────────────────────
    // GET /api/draws/{draw}/brackets
    // ─────────────────────────────────────────────
    public function brackets(Draw $draw)
    {
        $this->authorize('view', $draw);

        $stages = array_values(array_filter(
            ['MAIN', 'PLATE', 'CONS', 'BOWL', 'SHIELD', 'SPOON'],
            fn($s) => $draw->drawFixtures()->where('stage', $s)->exists()
        ));

        if (empty($stages)) {
            return response()->json([
                'success' => true,
                'stages'  => [],
                'message' => 'No bracket fixtures generated yet.',
            ]);
        }

        $data = $this->bracketRenderer->buildBracketData($draw, $stages);

        return response()->json([
            'success'    => true,
            'locked'     => (bool) $draw->locked,
            'published'  => (bool) $draw->published,
            'engineMode' => $draw->engine_mode ?? 'legacy',
            'stages'     => $data['stages'],
        ]);
    }

    // ─────────────────────────────────────────────
    // POST /api/draws/{draw}/brackets/generate
    // ─────────────────────────────────────────────
    public function generateBrackets(Request $request, Draw $draw)
    {
        $this->authorize('generateBrackets', $draw);

        if ($draw->locked) {
            return response()->json(['success' => false, 'message' => 'Draw is locked.'], 403);
        }
        if ($draw->published) {
            return response()->json(['success' => false, 'message' => 'Draw is published.'], 403);
        }

        // Delegate to the web controller which contains the full generation logic.
        // This keeps a single code path during the transition period.
        return app(\App\Http\Controllers\Backend\RoundRobinController::class)
            ->generateMainBracket($request, $draw);
    }

    // ─────────────────────────────────────────────
    // POST /api/draws/{draw}/groups
    // ─────────────────────────────────────────────
    public function saveGroups(Request $request, Draw $draw)
    {
        $this->authorize('modifyGroups', $draw);

        return response()->json(app(\App\Services\Draw\GroupAssignmentService::class)->save($draw, $request->all()));
    }

    // ─────────────────────────────────────────────
    // POST /api/draws/{draw}/schedule
    // ─────────────────────────────────────────────
    public function saveSchedule(Request $request, Draw $draw)
    {
        $this->authorize('modifySchedule', $draw);
        abort_if(\App\Services\Draw\InterproRoundRobinFormat::selected($draw->fresh()), 409,
            'Use the shared event scheduler for Interpro trials so carried results and feed-in dependencies stay protected.');

        $validated = $request->validate([
            'items'                => 'required|array',
            'items.*.fixture_id'   => 'required|integer|exists:fixtures,id',
            'items.*.court'        => 'nullable|string|max:50',
            'items.*.venue_id'     => 'nullable|integer|exists:venues,id',
            'items.*.start_time'   => 'nullable|string|max:50',
            'items.*.duration_minutes' => 'nullable|integer|min:1|max:300',
            'items.*.round'        => 'nullable|string|max:50',
        ]);

        $venueId = $draw->venues->first()->id ?? 1;

        $slots = [];
        $intervals = [];
        $fixturesById = $draw->drawFixtures()
            ->whereIn('id', collect($validated['items'])->pluck('fixture_id'))
            ->get()
            ->keyBy('id');
        foreach ($validated['items'] as $item) {
            $rawTime = $item['start_time'] ?? null;
            if (! $rawTime || empty($item['court'])) {
                continue;
            }

            $timeValue = (strlen($rawTime) <= 8)
                ? now()->toDateString() . ' ' . $rawTime
                : $rawTime;
            $itemVenueId = $item['venue_id'] ?? $venueId;
            if ($draw->venues->isNotEmpty() && ! $draw->venues->contains('id', $itemVenueId)) {
                return response()->json(['success' => false, 'message' => 'The selected venue is not assigned to this draw.'], 422);
            }
            $slotKey = $itemVenueId . '|' . $item['court'] . '|' . $timeValue;
            if (isset($slots[$slotKey])) {
                return response()->json([
                    'success' => false,
                    'message' => 'Schedule conflict: two matches use the same venue, court and start time.',
                    'conflict' => ['fixture_ids' => [$slots[$slotKey], $item['fixture_id']]],
                ], 422);
            }
            $slots[$slotKey] = $item['fixture_id'];

            $start = Carbon::parse($timeValue);
            $end = $start->copy()->addMinutes((int) ($item['duration_minutes'] ?? 75));
            foreach ($intervals as $interval) {
                if ($interval['venue_id'] === $itemVenueId && $interval['court'] === $item['court']
                    && $start->lt($interval['end'] ?? $interval['start'])
                    && $end->gt($interval['start'])) {
                    return response()->json([
                        'success' => false,
                        'message' => 'Schedule conflict: match times overlap on the same court.',
                        'conflict' => ['fixture_ids' => [$interval['fixture_id'], $item['fixture_id']]],
                    ], 422);
                }
                $currentFixture = $fixturesById->get($item['fixture_id']);
                $previousFixture = $fixturesById->get($interval['fixture_id']);
                $currentPlayers = collect([$currentFixture?->registration1_id, $currentFixture?->registration2_id])->filter();
                $previousPlayers = collect([$previousFixture?->registration1_id, $previousFixture?->registration2_id])->filter();
                if ($start->lt($interval['end']) && $end->gt($interval['start'])
                    && $currentPlayers->intersect($previousPlayers)->isNotEmpty()) {
                    return response()->json([
                        'success' => false,
                        'message' => 'Schedule conflict: a participant is scheduled in overlapping matches.',
                        'conflict' => ['fixture_ids' => [$interval['fixture_id'], $item['fixture_id']]],
                    ], 422);
                }
            }
            $intervals[] = ['fixture_id' => $item['fixture_id'], 'venue_id' => $itemVenueId, 'court' => $item['court'], 'start' => $start, 'end' => $end];
        }

        DB::transaction(function () use ($draw, $validated, $venueId) {
                DB::table('venues')->orderBy('id')->limit(1)->lockForUpdate()->get();
                if ($draw->isTwoStageRoundRobin()) Draw::whereKey($draw->id)->lockForUpdate()->firstOrFail();
                DB::table('events')->where('id', $draw->event_id)->lockForUpdate()->get();
                $ownIds = $draw->drawFixtures()->whereIn('id', collect($validated['items'])->pluck('fixture_id'))->pluck('id');
                $dailyLimit = \App\Services\Scheduling\DailyMatchLimit::configured($draw->event,
                    $ownIds->map(fn ($id) => 'individual:'.$id)->all());
                if ($dailyLimit) foreach ($validated['items'] as $item) {
                    if (! $ownIds->contains($item['fixture_id']) || empty($item['start_time'])) continue;
                    $date = strlen($item['start_time']) <= 8 ? now()->toDateString() : Carbon::parse($item['start_time'])->toDateString();
                    if ($error = $dailyLimit->error('individual:'.$item['fixture_id'], $date)) throw \Illuminate\Validation\ValidationException::withMessages(['items' => $error]);
                    $dailyLimit->reserve('individual:'.$item['fixture_id'], $date);
                }
                foreach ($validated['items'] as $item) {
                    $fixture = $draw->drawFixtures()->find($item['fixture_id']);
                    if (!$fixture) continue;

                    $rawTime = $item['start_time'] ?? null;
                    $timeValue = null;
                    if ($rawTime) {
                        // Accept either full datetime or time-only (HH:MM or HH:MM:SS)
                        $timeValue = (strlen($rawTime) <= 8)
                            ? now()->toDateString() . ' ' . $rawTime
                            : $rawTime;
                    }

                    if ($draw->isTwoStageRoundRobin()) {
                        $existing = $fixture->orderOfPlay;
                        $itemVenue = (int) ($item['venue_id'] ?? $venueId);
                        $itemCourt = (string) ($item['court'] ?? '');
                        if ($fixture->fixtureResults()->exists()) {
                            abort_unless($existing && (int) $existing->venue_id === $itemVenue
                                && (string) $existing->court === $itemCourt
                                && (string) $existing->time === ($timeValue ? Carbon::parse($timeValue)->format('Y-m-d H:i:s') : ''), 409,
                                'Played first-stage matches must retain their saved assignments.');
                            continue;
                        }
                        try {
                            app(\App\Services\ScheduleEngine::class)->saveFixture($draw, $fixture->id, $timeValue,
                                $itemVenue, $itemCourt, (int) ($item['duration_minutes'] ?? $existing?->duration_minutes ?? 75));
                        } catch (\InvalidArgumentException $exception) {
                            throw \Illuminate\Validation\ValidationException::withMessages(['items' => $exception->getMessage()]);
                        }
                        continue;
                    }

                    \App\Models\OrderOfPlay::updateOrCreate(
                        ['fixture_id' => $fixture->id],
                        [
                            'draw_id'  => $draw->id,
                            'court'    => $item['court'] ?? null,
                            'time'     => $timeValue,
                            'venue_id' => $item['venue_id'] ?? $venueId,
                        ]
                    );
                }
            });

        DrawAuditLog::record($draw->id, 'schedule_saved', null, [
            'item_count' => count($validated['items']),
        ]);

        return response()->json([
            'success' => true,
            'message' => 'Schedule saved',
        ]);
    }

    // ─────────────────────────────────────────────
    // GET /api/draws/{draw}/schedule/summary
    // ─────────────────────────────────────────────
    public function scheduleSummary(Draw $draw)
    {
        $this->authorize('view', $draw);

        $schedule = \App\Models\OrderOfPlay::with([
                'fixture.registration1.players',
                'fixture.registration2.players',
            ])
            ->whereHas('fixture', fn ($q) => $q->where('draw_id', $draw->id))
            ->orderBy('time')
            ->orderBy('court')
            ->get()
            ->map(fn ($oop) => [
                'fixture_id' => $oop->fixture_id,
                'stage'      => optional($oop->fixture)->stage,
                'round'      => optional($oop->fixture)->round,
                'match_nr'   => optional($oop->fixture)->match_nr,
                'court'      => $oop->court,
                'start_time' => $oop->time,
                'home'       => optional(optional($oop->fixture)->registration1)->display_name ?? '',
                'away'       => optional(optional($oop->fixture)->registration2)->display_name ?? '',
            ]);

        return response()->json([
            'success'  => true,
            'schedule' => $schedule,
        ]);
    }

    // ─────────────────────────────────────────────
    // PRIVATE: legacy rollback closure
    // Aligned with FixtureProgressionService::rollback() logic.
    // ─────────────────────────────────────────────
    private function _legacyRollback(Fixture $fx): void
    {
        // Winner slot rollback
        if ($fx->parent_fixture_id) {
            $parent = Fixture::find($fx->parent_fixture_id);
            if ($parent) {
                $siblings  = Fixture::where('parent_fixture_id', $parent->id)->orderBy('match_nr')->pluck('id');
                $slotIndex = $siblings->search($fx->id);
                $field     = ($slotIndex === false || $slotIndex === 0) ? 'registration1_id' : 'registration2_id';

                if ($parent->{$field} === $fx->winner_registration) {
                    $parent->{$field} = null;
                }
                if ($parent->winner_registration === $fx->winner_registration) {
                    $parent->winner_registration = null;
                    $parent->match_status        = 0;
                }
                $parent->save();
            }
        }

        // Loser slot rollback
        if ($fx->loser_parent_fixture_id) {
            $loserParent = Fixture::find($fx->loser_parent_fixture_id);
            if ($loserParent) {
                $loserId  = $fx->winner_registration === $fx->registration1_id
                    ? $fx->registration2_id
                    : $fx->registration1_id;

                $siblings  = Fixture::where('loser_parent_fixture_id', $loserParent->id)->orderBy('match_nr')->pluck('id');
                $slotIndex = $siblings->search($fx->id);
                $field     = ($slotIndex === false || $slotIndex === 0) ? 'registration1_id' : 'registration2_id';

                if ($loserId && $loserParent->{$field} === $loserId) {
                    $loserParent->{$field} = null;
                }
                if ($loserParent->winner_registration === $loserId) {
                    $loserParent->winner_registration = null;
                    $loserParent->match_status        = 0;
                }
                $loserParent->save();
            }
        }

        // Clear this fixture's result
        $fx->fixtureResults()->delete();
        $fx->winner_registration = null;
        $fx->match_status        = 0;
        $fx->save();
    }
}
