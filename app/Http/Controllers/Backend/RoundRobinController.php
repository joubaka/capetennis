<?php

namespace App\Http\Controllers\Backend;

use App\Http\Controllers\Controller;
use App\Models\Draw;
use App\Models\DrawAuditLog;
use App\Models\DrawRecoveryCase;
use App\Models\Fixture;
use App\Models\CategoryEvent;
use Illuminate\Http\Request;
use App\Services\DrawService;
use App\Domain\Engine\EngineRouter;
use App\Domain\Draws\Guards\DrawGuard;
use App\Domain\Draws\Exceptions\DrawMutationException;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use App\Models\DrawSetting;
use App\Models\Venue;
use App\Services\Scheduling\RoundRobinPlayoffScheduleService;

class RoundRobinController extends Controller
{
  protected DrawService $builder;
  protected EngineRouter $engine;
  protected RoundRobinPlayoffScheduleService $playoffSchedules;

  public function __construct(DrawService $builder, EngineRouter $engine,
    RoundRobinPlayoffScheduleService $playoffSchedules)
  {
    $this->builder = $builder;
    $this->engine  = $engine;
    $this->playoffSchedules = $playoffSchedules;
  }

  // ============================================================
  // SHOW ROUND ROBIN HUB
  // ============================================================
  public function showd(Draw $draw)
  {
    $this->authorize('view', $draw);

    $engine = new \App\Services\BracketEngine($draw);
    $svgData = $engine->build();

    return view('backend.draw.roundrobin.draw-svg', [
      'draw' => $draw,
      'svg' => $svgData,
    ]);
  }

  public function show(Draw $draw)
  {
    $this->authorize('view', $draw);
    if ($draw->needsWorkflowChoice()) {
      return redirect()->route('draw.setup.show', $draw);
    }
    if ($draw->usesFlexibleMonrad()) {
      return app(FlexibleMonradController::class)->workspace($draw);
    }

    Log::info("🎾 [RoundRobinController@show] Entering method", [
      'draw_id' => $draw->id,
      'draw_name' => $draw->name,
      'event_id' => $draw->event_id,
      'category_event_id' => $draw->category_event_id,
      'eventType' => $draw->event->eventType ?? null,
    ]);

    // -------------------------------------------------------------
    // AUTOCREATE GROUPS IF MISSING
    // -------------------------------------------------------------


    Log::info("📥 Loading base groups + registrations + players");

    $draw->load([
      'settings',
      'groups.groupRegistrations.registration.players',
      'event.draws.groups'  // Load all draws in the event for the draw switcher
    ]);
    $recoveryCases = Schema::hasTable('draw_recovery_cases')
      ? DrawRecoveryCase::where('draw_id', $draw->id)->latest()->limit(10)->get()
      : collect();

    // -------------------------------------------------------------
    // CREATE RR FIXTURES IF NONE EXIST
    // -------------------------------------------------------------


    // -------------------------------------------------------------
    // ONLY FOR INTERPROVINCIAL TRIALS
    // -------------------------------------------------------------
    if ($draw->event->isInterprovincialTrials()) {

      Log::info("📥 Reloading ALL RR relationships (fixtures + groups + registrations + players)");

      $draw->load([
        'groups.registrations.players',
        'groups.groupRegistrations',
        'drawFixtures.registration1.players',
        'drawFixtures.registration2.players',
        'drawFixtures.fixtureResults',
        'drawFixtures.schedule',
        'drawFixtures.groupRegistration1',
        'drawFixtures.groupRegistration2',
      ]);

      $groups = $draw->groups()->orderBy('round_robin_phase')->orderBy('qualifying_position')->orderBy('name')->get();

      // ---------------------------------------------------------
      // DEEP FIXTURE DEBUG LOG
      // ---------------------------------------------------------
      Log::info("🔎 Deep logging: ALL fixtures with players & groups");

      foreach ($draw->drawFixtures as $fx) {

        $r1 = $fx->registration1;
        $r2 = $fx->registration2;

        $r1Players = $r1?->players?->pluck('full_name')->join(', ') ?? 'NONE';
        $r2Players = $r2?->players?->pluck('full_name')->join(', ') ?? 'NONE';

        Log::info("🧪 [FIXTURE-DEBUG]", [
          'fx_id' => $fx->id,
          'stage' => $fx->stage,
          'group_id' => $fx->draw_group_id,
          'round' => $fx->round,
          'match_nr' => $fx->match_nr,
          'registration1_id' => $fx->registration1_id,
          'registration1_players' => $r1Players,
          'registration2_id' => $fx->registration2_id,
          'registration2_players' => $r2Players,
          'fixture_results' => $fx->fixtureResults?->map(fn($r) => [
            "set_nr" => $r->set_nr,
            "p1" => $r->registration1_score,
            "p2" => $r->registration2_score
          ]),
          'schedule' => $fx->schedule ? [
            'venue_id' => $fx->schedule->venue_id,
            'court' => $fx->schedule->court ?? null,
            'time' => $fx->schedule->time ?? null
          ] : null
        ]);
      }

      Log::info("📦 [REL LOAD] Fixtures + Groups loaded", [
        'fixtures_count' => $draw->drawFixtures->count(),
        'groups_count' => $draw->groups->count()
      ]);

      // -------------------------------------------------------------
      // CHECK FOR FIXTURE REGEN
      // -------------------------------------------------------------


      // -------------------------------------------------------------
      // BUILD HUB
      // -------------------------------------------------------------
      Log::info("🔄 Loading RR Hub");
      $hub = $this->builder->loadRoundRobinHub($draw);

      // -------------------------------------------------------------
      // BRACKET ENGINE
      // -------------------------------------------------------------
      Log::info("🎾 BracketEngine: Building knockout stages...");
      $engine = new \App\Services\BracketEngine($draw);
      $svgData = $engine->build();

      // -------------------------------------------------------------
      // CATEGORY EVENTS
      // -------------------------------------------------------------
      Log::info("📥 Loading ALL Category Events for EVENT {$draw->event_id}");

      $categoryEvents = CategoryEvent::where('event_id', $draw->event_id)
        ->with(['registrations', 'registrations.players', 'categoryEventRegistrations', 'categoryEventRegistrations.payfastTransaction'])
        ->get();

      Log::info("📦 CategoryEvents Loaded", [
        'categoryEvents_count' => $categoryEvents->count(),
        'sample' => $categoryEvents->take(3)->map(function ($ce) {
          return [
            'ce_id' => $ce->id,
            'category_name' => $ce->category->name ?? 'N/A',
            'registrations' => $ce->registrations->count()
          ];
        }),
      ]);

      // -------------------------------------------------------------
      // BUILD GROUP JSON & LOG DEEP
      // -------------------------------------------------------------
      Log::info("📦 Building Groups JSON (deep log)");

      $groupsJson = $groups->map(function ($g) {
        Log::info("🔘 Group {$g->name} (ID {$g->id})", [
          "registrations_count" => $g->groupRegistrations->count()
        ]);

        return [
          'id' => $g->id,
          'name' => $g->presentationName(),
          'round_robin_phase' => $g->round_robin_phase,
          'qualifying_position' => $g->qualifying_position,
          'registrations' => $g->groupRegistrations->map(function ($gr) {
            $reg = $gr->registration;
            $player = $reg?->players?->first();

            Log::info("➡️ GroupReg ID {$gr->id}", [
              'seed' => $gr->seed,
              'reg_id' => $reg?->id,
              'player' => $player?->full_name ?? 'UNKNOWN'
            ]);

            return [
              'id' => $reg?->id,
              'display_name' => $player?->full_name ?? 'Unknown',
              'seed' => $gr->seed ?? 9999,
            ];
          })->values(),
        ];
      });

      Log::info("📤 Returning Round Robin View");

      return view('backend.draw.roundrobin.show', [
        'draw' => $draw,
        'svg' => $svgData,

        // JS-friendly version for RR matrix
        'groupsJs' => $draw->groups->values()->toArray(),

        // Blade-friendly original version
        'groups' => $draw->groups,

        'groupsjson' => \App\Services\Draw\QualificationDrawService::projectGroups($draw, $groupsJson),
        'fixtures' => $draw->drawFixtures,
        'categoryEvents' => $categoryEvents,
        'rrFixtures' => $hub['rrFixtures'],
        'oops' => $hub['oops'],
        'standings' => $hub['standings'],
        'readiness' => app(\App\Domain\Draws\Services\DrawReadinessService::class)->for($draw),
        'venues' => Venue::orderBy('name')->get(),
        'recoveryCases' => $recoveryCases,
      ]);

    }

    // -------------------------------------------------------------
    // NOT INTERPRO — Render same round-robin view with minimal hub data
    // -------------------------------------------------------------
    Log::warning("⚠️ Draw {$draw->id} is NOT Interpro — rendering default RR view");

    // Ensure relations required by the view are loaded
    $draw->load([
      'settings',
      'groups.groupRegistrations.registration.players',
      'drawFixtures.registration1.players',
      'drawFixtures.registration2.players',
      'drawFixtures.fixtureResults',
      'drawFixtures.schedule',
    ]);

    // Build a lightweight hub for non-interpro draws
    $hub = $this->builder->loadRoundRobinHub($draw);

    // Bracket svg (may be empty for simple draws)
    $engine = new \App\Services\BracketEngine($draw);
    $svgData = $engine->build();

    $groups = $draw->groups()->orderBy('round_robin_phase')->orderBy('qualifying_position')->orderBy('name')->get();

    $groupsJson = $groups->map(function ($g) {
      return [
        'id' => $g->id,
        'name' => $g->presentationName(),
          'round_robin_phase' => $g->round_robin_phase,
          'qualifying_position' => $g->qualifying_position,
        'registrations' => $g->groupRegistrations->map(function ($gr) {
          $reg = $gr->registration;
          $player = $reg?->players?->first();
          return [
            'id' => $reg?->id,
            'display_name' => $player?->full_name ?? 'Unknown',
            'seed' => $gr->seed ?? 9999,
          ];
        })->values(),
      ];
    });

    $categoryEvents = CategoryEvent::where('event_id', $draw->event_id)
      ->with(['registrations', 'registrations.players', 'categoryEventRegistrations', 'categoryEventRegistrations.payfastTransaction'])
      ->get();

    return view('backend.draw.roundrobin.show', [
      'draw' => $draw,
      'svg' => $svgData,
      'groupsJs' => $groups->values()->toArray(),
      'groups' => $groups,
      'groupsjson' => \App\Services\Draw\QualificationDrawService::projectGroups($draw, $groupsJson),
      'fixtures' => $draw->drawFixtures,
      'categoryEvents' => $categoryEvents,
      'rrFixtures' => $hub['rrFixtures'] ?? [],
      'oops' => $hub['oops'] ?? [],
      'standings' => $hub['standings'] ?? [],
      'readiness' => app(\App\Domain\Draws\Services\DrawReadinessService::class)->for($draw),
      'venues' => Venue::orderBy('name')->get(),
      'recoveryCases' => $recoveryCases,
    ]);
  }

  public function adminScoresPage(Draw $draw)
  {
    $this->authorize('view', $draw);

    $fixtures = Fixture::where('draw_id', $draw->id)
      //->where('stage', 'RR')
      ->with([
        'registration1.players',
        'registration2.players',
        'fixtureResults'          // ← THIS IS REQUIRED
      ])
      ->orderBy('id')
      ->get();


    return view('backend.draw.roundrobin.admin-scores', [
      'draw' => $draw,
      'fixtures' => $fixtures,
      'rr' => $fixtures,   // same data
    ]);
  }



  // ============================================================
  // SAVE ORDER OF PLAY
  // ============================================================
  public function voidRetiredPlayer(Request $request, Draw $draw, Fixture $fixture)
  {
    $this->authorize('voidRoundRobin', $draw);
    abort_unless((int) $fixture->draw_id === (int) $draw->id, 422, 'Fixture does not belong to this draw.');
    $input = $request->validate(['confirm_void' => 'required|accepted', 'revision' => 'required|string|size:64']);
    $count = app(\App\Services\Draw\RoundRobinWithdrawalService::class)->withdraw($draw, $fixture, $input['revision']);
    if ($request->expectsJson()) return response()->json(['success' => true, 'voided' => $count]);
    return back()->with('success', 'Player withdrawn from this round-robin group. Their matches are void and excluded from standings.');
  }

  public function savePlayOrder(Request $request, Draw $draw)
  {
    $this->authorize('modifySchedule', $draw);
    $data = $request->validate(['order' => 'required|array|min:1', 'order.*' => 'required|integer|distinct']);
    DB::transaction(function () use ($draw, $data) {
      $fresh = Draw::query()->lockForUpdate()->findOrFail($draw->id);
      abort_if($fresh->locked, 403);
      $ids = $fresh->drawFixtures()->pluck('id');
      if ($ids->count() !== count($data['order']) || $ids->diff($data['order'])->isNotEmpty()) {
        throw \Illuminate\Validation\ValidationException::withMessages(['order' => 'Include every fixture in this draw exactly once. Refresh before saving.']);
      }
      foreach ($data['order'] as $index => $id) {
        $fixture = $fresh->drawFixtures()->findOrFail($id);
        $fixture->play_order = $index + 1;
        $fixture->save();
      }
      DrawAuditLog::record($draw->id, 'play_order_saved', null, ['fixture_count' => count($data['order'])]);
    });
    return response()->json(['success' => true]);
  }

  public function storeOrderOfPlay(Request $request, Draw $draw)
  {
    $this->authorize('modifySchedule', $draw);
    abort_if(\App\Services\Draw\InterproRoundRobinFormat::selected($draw->fresh()), 409,
        'Use the shared event scheduler for Interpro trials so carried results and feed-in dependencies stay protected.');

    $data = $request->validate([
      'items' => 'required|array',
      'items.*.fixture_id' => 'required|integer',
      'items.*.court' => 'nullable|string|max:50',
      'items.*.start_time' => 'nullable|string|max:50',
      'items.*.venue_id' => 'nullable|integer|exists:venues,id',
      'items.*.round' => 'nullable|string|max:50',
    ]);

    foreach ($data['items'] as $item) {
      $fixture = $draw->drawFixtures()->find($item['fixture_id']);
      if (!$fixture)
        continue;

      $fixture->round = $item['round'] ?? $fixture->round;
      $fixture->save();

      \App\Models\OrderOfPlay::updateOrCreate(
        ['fixture_id' => $fixture->id],
        [
          'draw_id' => $draw->id,
          'venue_id' => $item['venue_id'] ?? $fixture->orderOfPlay?->venue_id,
          'court' => $item['court'] ?? null,
          'time' => $item['start_time'] ?? null,
          'round_number' => $fixture->round,
        ]
      );
    }

    return response()->json([
      'status' => 'ok',
      'message' => 'Order of play updated',
    ]);
  }

  // ============================================================
  // SAVE SCORE (AUTO-DETECT RR vs BRACKET)
  // ============================================================
    public function saveScore(Request $request, $id)
    {
      $fixture = Fixture::findOrFail($id);
      return app(\App\Services\Draw\IndividualScoreRevision::class)->locked($fixture->draw, $fixture,
        fn ($draw) => $this->withScoreRevisions($this->saveScoreLocked($request, $id), $draw, $id));
    }

    private function withScoreRevisions($response, Draw $draw, $id)
    {
      if ($response->isSuccessful()) $response->setData($response->getData(true) + [
        'scoreRevisions' => [$id => app(\App\Services\Draw\IndividualScoreRevision::class)->forFixture(Fixture::findOrFail($id))],
      ]);
      return $response;
    }

    private function saveScoreLocked(Request $request, $id)
    {
      $fixture = Fixture::with(['registration1', 'registration2'])
        ->findOrFail($id);

      $draw = \App\Models\Draw::findOrFail($fixture->draw_id);

      // Guard before authorize so JSON body is preserved for locked/published draws
      try {
        \App\Domain\Draws\Guards\DrawGuard::requireScoreable($fixture);
      } catch (DrawMutationException $e) {
        return response()->json(['success' => false, 'message' => $e->getMessage()], 403);
      }

      $this->authorize('saveScore', $draw);
      if (auth()->user()->is_event_score_keeper($draw->event_id)) {
        $venueId = $fixture->orderOfPlay?->venue_id;
        abort_unless(auth()->user()->canScoreVenue($draw->event_id, $venueId === null ? null : (int) $venueId), 403);
      }

      // Guard: fixture belongs to this draw
      if ((int) $fixture->draw_id !== (int) $draw->id) {
        return response()->json(['success' => false, 'message' => 'Fixture does not belong to this draw.'], 422);
      }

      app(\App\Services\Draw\IndividualScoreRevision::class)->assertCurrent($fixture, $request->input('score_revision'));

      // ------------------------
      // PARSE SETS
      // ------------------------
      $sets = $request->input('sets', []);
      $validSets = [];
      $hadExistingResult = $fixture->fixtureResults()->exists();
      $previousSets = $fixture->fixtureResults()
        ->orderBy('set_nr')
        ->get()
        ->map(fn ($result) => [$result->registration1_score, $result->registration2_score])
        ->values()
        ->all();

      foreach ($sets as $set) {
        $set = trim($set);

        if ($set !== '' && preg_match('/^\d+\s*-\s*\d+$/', $set)) {
          [$a, $b] = array_map('intval', preg_split('/\s*-\s*/', $set));
          $validSets[] = [$a, $b];
        }
      }

      if (empty($validSets)) {
        return response()->json([
          'message' => 'Please enter at least one valid set (e.g., 6-4)',
        ], 422);
      }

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
      if ($hadExistingResult && (int) $fixture->winner_registration !== (int) $newWinner) {
        app(\App\Services\Draw\DrawRecoveryImpactService::class)->assertSafeOrdinaryCorrection($fixture);
      }

      // ------------------------
      // SELECT MODE (RR / BRACKET)
      // ------------------------
      if ($fixture->stage === 'RR') {
        $response = DB::transaction(function () use ($fixture, $validSets, $draw) {
          $resp = $this->builder->saveScore($fixture, $validSets);
          $hub  = $this->builder->loadRoundRobinHub($draw);
          $this->playoffSchedules->prepare($draw);
          $this->playoffSchedules->resolveFromStandings($draw, $hub['standings'] ?? []);
            $resp['oop']        = $hub['oops'] ?? [];
          $resp['rrFixtures'] = $hub['rrFixtures'] ?? [];
          $resp['standings']  = $hub['standings'] ?? [];
          return $resp;
        });

        DrawAuditLog::record($draw->id, $hadExistingResult ? 'score_corrected' : 'score_saved', $fixture->id, [
          'stage' => $fixture->stage,
          'previous_sets' => $previousSets,
          'sets'  => $validSets,
          'deciding_point_winner_id' => $decidingPointWinnerId,
        ]);

        return response()->json($response);
      }

      // BRACKET MODE
      $response = DB::transaction(fn () => $this->builder->saveBracketScore($fixture, $validSets, $decidingPointWinnerId));

      DrawAuditLog::record($draw->id, $hadExistingResult ? 'bracket_score_corrected' : 'bracket_score_saved', $fixture->id, [
        'stage' => $fixture->stage,
        'previous_sets' => $previousSets,
        'sets'  => $validSets,
          'deciding_point_winner_id' => $decidingPointWinnerId,
      ]);

      return response()->json($response);
    }

  // ============================================================
  // DELETE SCORE
  // ============================================================
  public function deleteScore(Request $request, $id)
  {
    $fixture = Fixture::findOrFail($id);
    return app(\App\Services\Draw\IndividualScoreRevision::class)->locked($fixture->draw, $fixture,
      fn ($draw) => $this->withScoreRevisions($this->deleteScoreLocked($request, $id), $draw, $id));
  }

  private function deleteScoreLocked(Request $request, $id)
  {
    $fixture = Fixture::with(['fixtureResults'])->findOrFail($id);
    abort_if($fixture->isRoundRobinVoided(), 409, 'This match is void. Preserve its original result history.');

    $draw = \App\Models\Draw::findOrFail($fixture->draw_id);

    // Guard before authorize so JSON body is preserved
    if ($draw->locked) {
      return response()->json(['success' => false, 'message' => 'Draw is locked.'], 403);
    }

    // Allow deleting scores on published draws for round robin fixtures
    $isRoundRobin = $fixture->stage === 'RR';
    if ($draw->published && !$isRoundRobin) {
      return response()->json(['success' => false, 'message' => 'Draw is published.'], 403);
    }

    $this->authorize('deleteScore', $draw);
    \App\Services\Draw\InterproRoundRobinFormat::assertScoreMutable($fixture);
    if (auth()->user()->is_event_score_keeper($draw->event_id)) {
      $venueId = $fixture->orderOfPlay?->venue_id;
      abort_unless(auth()->user()->canScoreVenue($draw->event_id, $venueId === null ? null : (int) $venueId), 403);
    }

    app(\App\Services\Draw\IndividualScoreRevision::class)->assertCurrent($fixture, $request->input('score_revision'));

    app(\App\Services\Draw\DrawRecoveryImpactService::class)->assertSafeOrdinaryCorrection($fixture);

    // Route rollback through EngineRouter wrapped in a transaction
    DB::transaction(function () use ($draw, $fixture) {
      $this->engine->forDraw($draw)->rollbackFixture($fixture, function (Fixture $fx) {
      // ---- LEGACY ROLLBACK IMPLEMENTATION ----

      // Roll back winner/loser progression in the parent fixture caused by this score
      if ($fx->parent_fixture_id) {
        $parent = Fixture::find($fx->parent_fixture_id);
        if ($parent) {
          $siblings     = Fixture::where('parent_fixture_id', $parent->id)->orderBy('match_nr')->get();
          $siblingCount = $siblings->count();
          $slotIndex    = $siblings->search(fn($s) => $s->id === $fx->id);

          if ($slotIndex === 0 || $siblingCount < 2) {
            $parent->registration1_id = null;
          } elseif ($slotIndex === 1) {
            $parent->registration2_id = null;
          }
          if ($parent->winner_registration === $fx->winner_registration) {
            $parent->winner_registration = null;
            $parent->match_status        = 0;
          }
          $parent->save();
        }
      }

      // Roll back loser progression in the loser-parent fixture
      if ($fx->loser_parent_fixture_id) {
        $loserParent = Fixture::find($fx->loser_parent_fixture_id);
        if ($loserParent) {
          $loserSiblings = Fixture::where('loser_parent_fixture_id', $loserParent->id)->orderBy('match_nr')->get();
          $loserId = ($fx->winner_registration === $fx->registration1_id)
            ? $fx->registration2_id
            : $fx->registration1_id;
          if ($loserSiblings->count() === 2 && $loserSiblings[0]->id === $fx->id) {
            if ($loserParent->registration1_id === $loserId) $loserParent->registration1_id = null;
          } elseif ($loserSiblings->count() === 2 && $loserSiblings[1]->id === $fx->id) {
            if ($loserParent->registration2_id === $loserId) $loserParent->registration2_id = null;
          }
          if ($loserParent->winner_registration === $loserId) {
            $loserParent->winner_registration = null;
            $loserParent->match_status        = 0;
          }
          $loserParent->save();
        }
      }

      $fx->fixtureResults()->delete();
      $fx->winner_registration = null;
      $fx->match_status        = 0;
      $fx->save();
    });
    });

    DrawAuditLog::record($draw->id, 'score_deleted', $fixture->id, [
      'stage' => $fixture->stage,
      'previous_sets' => $fixture->fixtureResults->sortBy('set_nr')->map(fn ($result) => [
        (int) $result->registration1_score,
        (int) $result->registration2_score,
      ])->values()->all(),
    ]);

    // Reload full OOP for the draw so the front-end table refreshes
    $draw->refresh();
    $hub  = $this->builder->loadRoundRobinHub($draw);
    $this->playoffSchedules->prepare($draw);
    $this->playoffSchedules->resolveFromStandings($draw, $hub['standings'] ?? []);

    return response()->json([
      'success'    => true,
      'message'    => 'Score deleted',
      'oop'        => $hub['oops'] ?? [],
      'rrFixtures' => $hub['rrFixtures'] ?? [],
      'standings'  => $hub['standings'] ?? [],
    ]);
  }

  // ============================================================
  // GENERATE MAIN BRACKET (CALLED VIA AJAX)
  // ============================================================
  public function generateMainBracket(Request $request, Draw $draw)
  {
    // Guard before authorize so JSON body is preserved (policy would return plain 403)
    if ($draw->locked) {
      return response()->json(['success' => false, 'message' => 'Draw is locked.'], 403);
    }
    if ($draw->published) {
      return response()->json(['success' => false, 'message' => 'Draw is published.'], 403);
    }

    $this->authorize('generateBrackets', $draw);
    \App\Services\Draw\FourthPlacePlayoutService::assertIndependent($draw);
    abort_if($draw->hasHybridRoundRobin() || $draw->hasTopBottomRoundRobin(), 409, 'Preserve this selected second-stage programme.');
    abort_if($draw->isRoundRobinOnly(), 422, 'Playoffs are not available for a round-robin-only draw.');
    if ($draw->drawFixtures()->where('stage', '!=', 'RR')->whereHas('fixtureResults')->exists()) {
      return response()->json(['success' => false, 'message' => 'Playoff fixtures with recorded scores cannot be regenerated.'], 422);
    }

    \Log::info("===============================================");
    \Log::info("🎾 [MainBracket] START GENERATION", [
      'draw_id' => $draw->id,
      'event_type' => $draw->event->eventType ?? null,
    ]);

    try {
      // ============================================================
      // INTERPROVINCIAL TRIALS - Use InterproDrawBuilder
      // ============================================================
      if ($draw->event?->isInterprovincialTrials() && !\App\Services\Draw\InterproRoundRobinFormat::selected($draw)) {
        $fixtures = DB::transaction(function () use ($draw) {
          $seeds = $this->builder->buildMainSeedsFromRRStandings($draw);
          \Log::info("🧬 [MainBracket] SEEDS BUILT", $seeds);
          $this->builder->clearMainPlayoffFixtures($draw);
          return $this->builder->generateFullBracketFixtures($draw, $seeds);
        });

        DrawAuditLog::record($draw->id, 'bracket_generated', null, ['type' => 'main_interpro']);

        $plateFixtures = $fixtures['plate'] ?? [];
        \Log::info("🏁 [MainBracket] MAIN fixtures created", [
          'sf1_id' => optional($fixtures['sf1'])->id,
          'sf2_id' => optional($fixtures['sf2'])->id,
          'final_id' => optional($fixtures['final'])->id,
        ]);
        \Log::info("🏁 [PlateBracket] FULL PLATE CREATED", $plateFixtures);

        return response()->json([
          'success' => true,
          'message' => 'Main playoff bracket created.',
          'fixtures' => $fixtures,
          'plateFixtures' => $plateFixtures,
        ]);
      }

      // ============================================================
      // INDIVIDUAL DRAWS - Use DynamicBracketGenerator
      // ============================================================
      \Log::info("🎾 [MainBracket] Using Dynamic generator for individual draw");

      // Get playoff config from draw settings
      $playoffConfig = optional($draw->settings)->playoff_config 
        ?? \App\Models\DrawSetting::defaultPlayoffConfig(
            optional($draw->settings)->boxes ?? $draw->groups()->count() ?? 4
          );

      // Build seeds from RR standings using loadRoundRobinHub
      $hub = $this->builder->loadRoundRobinHub($draw);
      $standings = $hub['standings'] ?? [];

      // Direct finishing-position matches are prepared before scheduling and
      // resolved in place once the relevant round-robin group is complete.
      // Preserve their fixture IDs and existing court bookings.
      if ($this->playoffSchedules->supportsEntireConfiguration($draw)) {
        $created = $this->playoffSchedules->prepare($draw);
        $resolved = $this->playoffSchedules->resolveFromStandings($draw, $standings);
        DrawAuditLog::record($draw->id, 'bracket_generated', null, [
          'type' => 'position_sources', 'fixture_count' => $draw->drawFixtures()->where('stage', '!=', 'RR')->count(),
          'created' => $created->count(), 'resolved' => $resolved,
        ]);

        return response()->json([
          'success' => true,
          'message' => 'Playoff fixtures are prepared and will use the final round-robin positions.',
          'fixtures' => $draw->drawFixtures()->where('stage', '!=', 'RR')->get(),
        ]);
      }
      $seeds = $this->buildDynamicSeeds($draw, $standings, $playoffConfig);

      \Log::info("🧬 [MainBracket] Dynamic seeds built", $seeds);

      $allFixtures = DB::transaction(function () use ($draw, $playoffConfig, $seeds) {
        // Clear existing playoff fixtures (include custom stages from config)
        $allStages = collect(['MAIN', 'PLATE', 'CONS', 'BOWL', 'SHIELD', 'SPOON'])
          ->merge(collect($playoffConfig)->pluck('slug')->map(fn($s) => strtoupper($s)))
          ->unique()->values()->all();
        Fixture::where('draw_id', $draw->id)
          ->whereIn('stage', $allStages)
          ->delete();

        return $this->generateDynamicPlayoffFixtures($draw, $playoffConfig, $seeds);
      });

      DrawAuditLog::record($draw->id, 'bracket_generated', null, ['type' => 'dynamic', 'fixture_count' => count($allFixtures)]);

      \Log::info("🏁 [MainBracket] Dynamic fixtures created", [
        'total_fixtures' => count($allFixtures),
      ]);

      return response()->json([
        'success' => true,
        'message' => 'Playoff brackets created successfully.',
        'fixtures' => $allFixtures,
      ]);

    } catch (\Throwable $e) {

      \Log::error('[MainBracket] ERROR', [
        'draw_id' => $draw->id,
        'error' => $e->getMessage(),
        'trace' => $e->getTraceAsString(),
      ]);

      return response()->json([
        'success' => false,
        'message' => $e->getMessage(),
      ], 422);
    }
  }

  /**
   * Return the canonical, completed group standings that must be confirmed
   * before a round-robin draw can be progressed into its playoffs.
   */
  public function progressReview(Draw $draw)
  {
    if ($draw->locked) {
      return response()->json(['success' => false, 'message' => 'Unlock this draw before progressing it.'], 403);
    }

    $this->authorize('progress', $draw);
    $draw->loadMissing(['settings', 'groups', 'event']);

    $refresh = app(\App\Services\Draw\InterproPlayoffRefreshService::class);
    if ($refresh->available($draw)) {
      return response()->json(['success' => true, 'draw' => ['id' => $draw->id, 'name' => $draw->drawName],
        'review' => $refresh->review($draw)]);
    }

    if ($draw->isTwoStageRoundRobin()) {
      $completion = app(\App\Services\Draw\RoundRobinProgressReadiness::class)->forDraw($draw);
      if (!$completion['ready']) return response()->json(['success' => false] + $completion, 422);
      return response()->json(['success' => true, 'draw' => ['id' => $draw->id, 'name' => $draw->drawName],
        'review' => app(\App\Services\Draw\TwoStageRoundRobinService::class)->review($draw)]);
    }

    if ($draw->settings?->workflow !== 'round_robin_playoffs') {
      return response()->json([
        'success' => false,
        'message' => 'Progress is only available for round robin to playoffs draws.',
      ], 422);
    }

    $readiness = $this->roundRobinProgressReadiness($draw);
    if (! $readiness['ready']) {
      return response()->json([
        'success' => false,
        'message' => $readiness['message'],
        'round_robin' => $readiness['round_robin'],
      ], 422);
    }

    return response()->json([
      'success' => true,
      'draw' => ['id' => $draw->id, 'name' => $draw->drawName],
      'review' => $this->roundRobinProgressReview($draw),
    ]);
  }

  /**
   * Idempotently move a completed round robin into its configured playoffs.
   *
   * This is deliberately separate from destructive bracket regeneration: it
   * is safe on a published tournament-day draw, preserves existing fixtures
   * and bookings, and only creates a bracket when none exists yet.
   */
  public function progress(Request $request, Draw $draw)
  {
    if ($draw->locked) {
      return response()->json(['success' => false, 'message' => 'Unlock this draw before progressing it.'], 403);
    }

    $this->authorize('progress', $draw);
    $draw->loadMissing(['settings', 'groups', 'event']);

    if ($request->input('action') === 'refresh') {
      $data = $request->validate(['revision' => ['required', 'string', 'size:64']]);
      $result = app(\App\Services\Draw\InterproPlayoffRefreshService::class)->refresh($draw, $data['revision'], $request->user());
      return response()->json(['success' => true, 'progress' => $result,
        'message' => $result['resolved'] > 0 ? 'Available playoff names updated. Confirmed round-robin positions were retained.'
          : 'Playoff names are already up to date. Confirmed round-robin positions were retained.']);
    }

    if ($draw->isTwoStageRoundRobin()) {
      $result = app(\App\Services\Draw\TwoStageRoundRobinService::class)->progress($draw, $request->all());
      return response()->json(['success' => true, 'progress' => $result,
        'message' => $result['already_progressed'] ? 'Second-stage progression is already confirmed.'
            : 'Second-stage qualifiers confirmed. Saved match times and courts have been preserved.']);
    }

    if ($draw->settings?->workflow !== 'round_robin_playoffs') {
      return response()->json([
        'success' => false,
        'message' => 'Progress is only available for round robin to playoffs draws.',
      ], 422);
    }

    $readiness = $this->roundRobinProgressReadiness($draw);
    if (! $readiness['ready']) {
      return response()->json([
        'success' => false,
        'message' => $readiness['message'],
        'round_robin' => $readiness['round_robin'],
      ], 422);
    }

    $review = $this->roundRobinProgressReview($draw);
    $confirmedGroupIds = collect($request->input('confirmed_group_ids', []))
      ->map(fn ($id) => (int) $id)->unique()->sort()->values()->all();
    $requiredGroupIds = collect($review['groups'])->pluck('id')->sort()->values()->all();

    if ($confirmedGroupIds !== $requiredGroupIds) {
      return response()->json([
        'success' => false,
        'message' => 'Review and confirm every round-robin group before progressing to the playoffs.',
      ], 422);
    }

    $submittedSnapshot = (string) $request->input('standings_snapshot', '');
    if ($submittedSnapshot === '' || ! hash_equals($review['snapshot'], $submittedSnapshot)) {
      return response()->json([
        'success' => false,
        'message' => 'The round-robin standings changed during review. Please review every group again.',
      ], 409);
    }

    try {
      $result = DB::transaction(function () use ($draw, $confirmedGroupIds, $submittedSnapshot) {
        $draw = Draw::whereKey($draw->id)->lockForUpdate()->firstOrFail();
        $draw->load(['settings', 'groups', 'event']);
        if ($draw->locked || $draw->settings?->workflow !== 'round_robin_playoffs') {
          throw new \Illuminate\Http\Exceptions\HttpResponseException(response()->json([
            'success' => false,
            'message' => 'The draw configuration changed during review. Please review the draw again.',
          ], 409));
        }
        $lockedReadiness = $this->roundRobinProgressReadiness($draw);
        $hub = $this->builder->loadRoundRobinHub($draw);
        $lockedReview = $this->roundRobinProgressReview($draw, $hub);
        $lockedGroupIds = collect($lockedReview['groups'])->pluck('id')->sort()->values()->all();
        if (! $lockedReadiness['ready'] || $confirmedGroupIds !== $lockedGroupIds
            || ! hash_equals($lockedReview['snapshot'], $submittedSnapshot)) {
          throw new \Illuminate\Http\Exceptions\HttpResponseException(response()->json([
            'success' => false,
            'message' => 'The round-robin standings changed during review. Please review every group again.',
          ], 409));
        }
        ['total' => $total, 'completed' => $completed] = $lockedReadiness['round_robin'];
        $standings = $hub['standings'] ?? [];
        $existingBefore = $draw->drawFixtures()->where('stage', '!=', 'RR')->count();
        $created = 0;
        $resolved = 0;

        if ($this->playoffSchedules->supportsEntireConfiguration($draw)) {
          $created = $this->playoffSchedules->prepare($draw)->count();
        } elseif ($existingBefore === 0) {
          $playoffConfig = $draw->settings?->playoff_config
            ?? DrawSetting::defaultPlayoffConfig($draw->groups->count());
          $seeds = $this->buildDynamicSeeds($draw, $standings, $playoffConfig);
          $this->generateDynamicPlayoffFixtures($draw, $playoffConfig, $seeds);
          $created = $draw->drawFixtures()->where('stage', '!=', 'RR')->count();
        }

        // Scheduled knockout brackets also carry group-position sources.
        // Resolve those slots in place, retaining fixture IDs and bookings.
        $resolved = $this->playoffSchedules->resolveFromStandings($draw, $standings, true);

        // Reconcile winners from completed playoff fixtures. Normal score save
        // already does this; the explicit Progress action also repairs a missed
        // or interrupted handoff without replacing an occupied target slot.
        $fixtures = $draw->drawFixtures()->where('stage', '!=', 'RR')
          ->with('fixtureResults')->orderBy('round')->orderBy('match_nr')->get();
        $beforeSlots = $fixtures->mapWithKeys(fn ($fixture) => [$fixture->id => [
          $fixture->registration1_id, $fixture->registration2_id,
        ]]);

        $progression = app(\App\Domain\Fixtures\Services\FixtureProgressionService::class);
        foreach ($fixtures as $fixture) {
          if (\App\Services\Draw\InterproRoundRobinFormat::selected($draw)) continue;
          if (($fixture->fixtureResults->isEmpty() && !$fixture->isWalkover()) || ! $fixture->winner_registration
              || ! $fixture->registration1_id || ! $fixture->registration2_id) {
            continue;
          }

          $loser = (int) $fixture->winner_registration === (int) $fixture->registration1_id
            ? (int) $fixture->registration2_id
            : (int) $fixture->registration1_id;
          $progression->advance($fixture, (int) $fixture->winner_registration, $loser);
        }

        if (!\App\Services\Draw\InterproRoundRobinFormat::selected($draw)) $this->autoAdvanceByes($draw);
        $fixturesAfter = $draw->drawFixtures()->where('stage', '!=', 'RR')->get();
        $advancedSlots = $fixturesAfter->sum(function ($fixture) use ($beforeSlots) {
          $before = $beforeSlots->get($fixture->id, [null, null]);
          return (int) ($before[0] === null && $fixture->registration1_id !== null)
            + (int) ($before[1] === null && $fixture->registration2_id !== null);
        });
        $playoffCount = $fixturesAfter->count();
        $unscheduled = $draw->drawFixtures()->where('stage', '!=', 'RR')
          ->whereDoesntHave('orderOfPlay')->count();

        return compact(
          'total', 'completed', 'existingBefore', 'created', 'resolved',
          'advancedSlots', 'playoffCount', 'unscheduled'
        );
      });

      DrawAuditLog::record($draw->id, 'bracket_progressed', null, $result);

      $message = $result['created'] > 0
        ? "Created {$result['created']} playoff fixtures from the final round-robin standings."
        : ($result['resolved'] > 0 || $result['advancedSlots'] > 0
          ? 'Progressed the qualified players and completed-match winners into their playoff fixtures.'
          : 'The playoff fixtures are already up to date.');
      if ($result['unscheduled'] > 0) {
        $message .= " {$result['unscheduled']} playoff fixtures still need to be scheduled.";
      }

      return response()->json([
        'success' => true,
        'message' => $message,
        'progress' => $result,
      ]);
    } catch (\Illuminate\Http\Exceptions\HttpResponseException $exception) {
      return $exception->getResponse();
    } catch (\Throwable $exception) {
      Log::error('[RoundRobinProgress] Failed', [
        'draw_id' => $draw->id,
        'error' => $exception->getMessage(),
      ]);

      return response()->json([
        'success' => false,
        'message' => 'The draw could not be progressed: '.$exception->getMessage(),
      ], 422);
    }
  }

  private function roundRobinProgressReadiness(Draw $draw): array
  {
    return app(\App\Services\Draw\RoundRobinProgressReadiness::class)->forDraw($draw);
  }

  private function roundRobinProgressReview(Draw $draw, ?array $hub = null): array
  {
    $hub ??= $this->builder->loadRoundRobinHub($draw);
    $standings = $hub['standings'] ?? [];
    $groups = $draw->groups
      ->sort(fn ($left, $right) => strnatcasecmp((string) $left->name, (string) $right->name))
      ->values()
      ->map(function ($group) use ($standings) {
        $rows = collect($standings[$group->id] ?? [])->values()->map(function ($row, $index) {
          return [
            'position' => $index + 1,
            'registration_id' => (int) $row['reg_id'],
            'player' => (string) $row['player'],
            'played' => (int) $row['wins'] + (int) ($row['draws'] ?? 0) + (int) $row['losses'],
            'wins' => (int) $row['wins'],
            'draws' => (int) ($row['draws'] ?? 0),
            'points' => (int) ($row['points'] ?? 0),
            'losses' => (int) $row['losses'],
            'sets_won' => (int) $row['sets_won'],
            'sets_lost' => (int) $row['sets_lost'],
            'games_won' => (int) $row['games_won'],
            'games_lost' => (int) $row['games_lost'],
            'tiebreak' => (string) ($row['tiebreak'] ?? ''),
          ];
        })->all();

        return [
          'id' => (int) $group->id,
          'name' => (string) $group->name,
          'standings' => $rows,
        ];
      })->all();

    $snapshot = hash('sha256', json_encode($groups, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));

    return compact('groups', 'snapshot');
  }

  /**
   * Build seeds from RR standings for dynamic playoff config
   */
  protected function buildDynamicSeeds(Draw $draw, array $standings, array $playoffConfig): array
  {
    $seeds = [];
    $groups = $draw->groups;
    
    foreach ($groups as $group) {
      $groupStandings = $standings[$group->id] ?? [];
      
      // Standings are already sorted from loadRoundRobinHub
      // Convert to array if it's an object/collection
      if (is_object($groupStandings)) {
        $groupStandings = collect($groupStandings)->values()->all();
      } else {
        $groupStandings = array_values($groupStandings);
      }
      
      // Assign positions
      foreach ($groupStandings as $pos => $player) {
        $position = $pos + 1; // 1-based position
        $key = $group->name . $position; // e.g., "A1", "A2", "B1", etc.
        
        // Handle different data formats
        $regId = $player['registration_id'] ?? $player['reg_id'] ?? null;
        $seeds[$key] = $regId;
        
        \Log::info("🔑 [buildDynamicSeeds] Seed assigned", [
          'key' => $key,
          'registration_id' => $regId,
          'player' => $player['player'] ?? 'unknown',
        ]);
      }
    }
    
    \Log::info("🧬 [buildDynamicSeeds] Final seeds map", $seeds);
    
    return $seeds;
  }

  /**
   * Generate playoff fixtures based on playoff_config
   * Includes position playoffs (3rd/4th, 5th/6th, etc.)
   */
  public function prepareSchedulePlayoffs(Draw $draw): int
  {
    if (\App\Services\Draw\InterproRoundRobinFormat::selected($draw)) {
      return app(\App\Services\Draw\InterproRoundRobinFormat::class)->prepare($draw)->count();
    }
    return DB::transaction(function () use ($draw) {
      $draw = Draw::whereKey($draw->id)->lockForUpdate()->firstOrFail();
      $draw->load(['settings', 'groups.groupRegistrations']);
      if ($draw->locked || $draw->published) {
        throw new \InvalidArgumentException('Unpublish and unlock the draw before preparing its playoff fixtures.');
      }
      if ($draw->settings?->workflow !== 'round_robin_playoffs'
          || ! $draw->drawFixtures()->where('stage', 'RR')->exists()) {
        throw new \InvalidArgumentException('Choose a round-robin playoff draw with generated group matches.');
      }
      // Preparation never replaces existing results, bookings or bracket identities.
      if ($draw->drawFixtures()->where('stage', '!=', 'RR')->exists()) return 0;
      $config = collect($draw->settings->playoff_config ?? [])->where('enabled', true)
        ->reject(fn ($entry) => app(\App\Services\Draw\PlayoffParticipationService::class)->isDormant($draw, $entry))->values()->all();
      if (! $config) throw new \InvalidArgumentException('Configure playoff stages in the draw first.');
      $sources = [];
      $stages = [];
      $usedSources = [];
      foreach ($config as $entry) {
        $size = (int) ($entry['size'] ?? 0);
        $positions = $entry['positions'] ?? [];
        $stage = strtoupper((string) ($entry['slug'] ?? 'MAIN'));
        $groupOrder = $entry['group_order'] ?? [];
        if (! preg_match('/^[A-Z][A-Z0-9_-]{0,29}$/', $stage) || $stage === 'RR' || in_array($stage, $stages, true)
            || ! is_array($positions) || count($positions) !== count(array_unique($positions))
            || collect($positions)->contains(fn ($position) => filter_var($position, FILTER_VALIDATE_INT) === false)
            || ! is_array($groupOrder) || count($groupOrder) !== count(array_unique($groupOrder))
            || array_diff($groupOrder, $draw->groups->pluck('name')->all())) {
          throw new \InvalidArgumentException('Choose distinct playoff stages, valid group positions and group order in draw setup.');
        }
        $stages[] = $stage;
        if (! in_array($size, [2, 4, 8, 16, 32], true) || count($positions) * $draw->groups->count() !== $size) {
          throw new \InvalidArgumentException('Complete the playoff positions and bracket sizes in draw setup first.');
        }
        foreach ($positions as $position) foreach ($draw->groups as $group) {
          if ((int) $position < 1) throw new \InvalidArgumentException('Choose positive playoff group positions.');
          $sourceKey = $group->id.':'.(int) $position;
          if (isset($usedSources[$sourceKey])) throw new \InvalidArgumentException('A group position may qualify for only one playoff stage.');
          $usedSources[$sourceKey] = true;
          $sources[$group->name.$position] = \App\Services\Draw\QualificationDrawService::groupSize($draw, $group) >= (int) $position
            ? ['group_id' => $group->id, 'position' => (int) $position] : null;
        }
      }
      $this->generateDynamicPlayoffFixtures($draw, $config, $sources, true);
      app(\App\Services\Draw\RoundRobinPlayoffByePreparation::class)->collapse($draw);
      $count = $draw->drawFixtures()->where('stage', '!=', 'RR')->count();
      DrawAuditLog::record($draw->id, 'bracket_prepared_for_schedule', null, ['fixture_count' => $count]);
      return $count;
    });
  }

  protected function generateDynamicPlayoffFixtures(Draw $draw, array $playoffConfig, array $seeds, bool $sourcePositions = false): array
  {
    $allFixtures = [];
    $groups = $draw->groups;
    $numGroups = $groups->count();
    $matchNr = 1000; // Starting match number
    $overallPosition = 0; // Running position offset across brackets

    foreach ($playoffConfig as $config) {
      if (!($config['enabled'] ?? false)) {
        continue;
      }

      if (app(\App\Services\Draw\PlayoffParticipationService::class)->isDormant($draw, $config)) {
        continue;
      }

      $stage = strtoupper($config['slug'] ?? 'MAIN');
      $size = $config['size'] ?? 4;
      $positions = $config['positions'] ?? [];
      
      \Log::info("🎾 [GenerateDynamic] Creating bracket", [
        'stage' => $stage,
        'size' => $size,
        'positions' => $positions,
      ]);

      // Collect players for this bracket based on positions
      $players = [];
      
      // If positions array is empty or missing, auto-populate based on bracket size and number of groups
      if (empty($positions)) {
        \Log::warning("🚨 [GenerateDynamic] Empty positions array, calculating automatically", [
          'stage' => $stage,
          'size' => $size,
          'num_groups' => $numGroups,
        ]);
        
        // Calculate how many positions needed per group to fill the bracket
        $positionsPerGroup = (int) ceil($size / $numGroups);
        $positions = range(1, $positionsPerGroup);
        
        \Log::info("🔧 [GenerateDynamic] Auto-calculated positions", [
          'positions' => $positions,
          'positions_per_group' => $positionsPerGroup,
        ]);
      }
      
      // Collect players: iterate POSITIONS first, then GROUPS.
      // Standard bracket seeding ([1,N],[2,N-1],...) naturally pairs
      // Group A with Group D and Group B with Group C when groups are
      // listed in straight alphabetical order.  For EVEN group counts
      // (2,4,6,8) we keep offset=0 so this cross-group pairing works.
      // For ODD group counts (3,5,7) we rotate by floor(N/2) per
      // position to avoid same-group R1 clashes.
      // IMPORTANT: Always push a value (null for missing) to preserve seed
      // slot positions — skipping would collapse the array and shift players
      // into wrong bracket halves.
      // A 'group_order' key on the config entry overrides the default A→Z order
      // for a specific bracket (e.g. to avoid Round-2 rematches after BYEs).
      $sortedGroups = $groups->sortBy('name')->values();
      $halfOffset = (int) floor($numGroups / 2);

      // Build the ordered group list for this bracket
      if (!empty($config['group_order'])) {
        $groupOrderMap = collect($sortedGroups)->keyBy(fn($g) => $g->name);
        $orderedGroups = collect($config['group_order'])
          ->map(fn($name) => $groupOrderMap->get($name))
          ->filter()
          ->values();
        // Fall back to default sort for any groups not listed in group_order
        $listedNames = collect($config['group_order']);
        $remainder = $sortedGroups->filter(fn($g) => !$listedNames->contains($g->name))->values();
        $orderedGroups = $orderedGroups->merge($remainder)->values();
      } else {
        $orderedGroups = $sortedGroups;
      }

      foreach ($positions as $posIdx => $pos) {
        // Rotate only for odd group counts; even groups get straight order
        $offset = ($numGroups >= 3 && $numGroups % 2 !== 0) ? ($posIdx * $halfOffset) % $numGroups : 0;

        for ($g = 0; $g < $numGroups; $g++) {
          $group = $orderedGroups[($g + $offset) % $numGroups];
          $key = $group->name . $pos;
          $players[] = $seeds[$key] ?? null;
        }
      }

      \Log::info("🎾 [GenerateDynamic] Players for bracket (seeded order)", [
        'stage' => $stage,
        'player_count' => count($players),
        'player_ids' => $players,
      ]);

      // Generate bracket fixtures
      $numRounds = (int) ceil(log(max($size, 2), 2));
      $fixtures = [];
      $positionPlayoffs = [];
      
      // Round 1 fixtures — use standard bracket seeding matchups
      $bracketMatchups = $this->getStandardBracketMatchups($size);

      \Log::info("🎾 [GenerateDynamic] MATCHUPS for stage={$stage} size={$size}", [
        'matchups' => $bracketMatchups,
        'players'  => $players,
        'file_mtime' => filemtime(__FILE__),
        'file' => __FILE__,
      ]);

      foreach ($bracketMatchups as $i => $matchup) {
        $p1 = $players[$matchup[0] - 1] ?? null; // seeds are 1-indexed
        $p2 = $players[$matchup[1] - 1] ?? null;

        if (! $sourcePositions) \Log::info("  Match {$i}: seed{$matchup[0]}(reg={$p1}) vs seed{$matchup[1]}(reg={$p2})");
        
        $fx = Fixture::create([
          'draw_id' => $draw->id,
          'stage' => $stage,
          'round' => 1,
          'match_nr' => $matchNr++,
          'position' => null,
          'registration1_id' => $sourcePositions ? null : $p1,
          'registration2_id' => $sourcePositions ? null : $p2,
          ...($sourcePositions ? [
            'registration1_source_group_id' => $p1['group_id'] ?? null,
            'registration1_source_position' => $p1['position'] ?? null,
            'registration2_source_group_id' => $p2['group_id'] ?? null,
            'registration2_source_position' => $p2['position'] ?? null,
          ] : []),
        ]);
        
        $fixtures[1][] = $fx;
      }

      // Subsequent rounds (empty, will be filled as winners advance)
      for ($round = 2; $round <= $numRounds; $round++) {
        $matchesInRound = pow(2, $numRounds - $round);
        $prevRound = $fixtures[$round - 1] ?? [];
        
        for ($i = 0; $i < $matchesInRound; $i++) {
          $isFinal = ($round == $numRounds && $matchesInRound == 1);
          
          $fx = Fixture::create([
            'draw_id' => $draw->id,
            'stage' => $stage,
            'round' => $round,
            'match_nr' => $matchNr++,
            'position' => $isFinal ? 1 : null, // Final determines 1st/2nd
          ]);

          // Link parent fixtures (winners advance)
          $parent1Idx = $i * 2;
          $parent2Idx = $i * 2 + 1;
          
          if (isset($prevRound[$parent1Idx])) {
            $prevRound[$parent1Idx]->parent_fixture_id = $fx->id;
            $prevRound[$parent1Idx]->save();
          }
          if (isset($prevRound[$parent2Idx])) {
            $prevRound[$parent2Idx]->parent_fixture_id = $fx->id;
            $prevRound[$parent2Idx]->save();
          }

          $fixtures[$round][] = $fx;
        }

        // Create position playoff for losers of this round
        $positionPlayoff = $this->createPositionPlayoff(
          $draw, 
          $stage, 
          $round, 
          $numRounds, 
          $prevRound, 
          $matchNr,
          $overallPosition
        );
        
        if ($positionPlayoff) {
          $positionPlayoffs = array_merge($positionPlayoffs, $positionPlayoff['fixtures']);
          $matchNr = $positionPlayoff['nextMatchNr'];
        }
      }

      $allFixtures[$stage] = [
        'main' => $fixtures,
        'playoffs' => $positionPlayoffs,
      ];

      $overallPosition += $size;
    }

    // Auto-advance all byes in the brackets
    if (! $sourcePositions) $this->autoAdvanceByes($draw);

    return $allFixtures;
  }

  /**
   * Standard bracket seeding matchups (seed1 vs seed2 per match).
   * Ensures top seeds don't meet until later rounds.
   */
  protected function getStandardBracketMatchups(int $size): array
  {
    return match($size) {
      2  => [[1, 2]],
      4  => [[1, 4], [2, 3]],
      8  => [[1, 8], [5, 4], [2, 7], [6, 3]],
      16 => [[1, 16], [2, 15], [3, 14], [4, 13], [5, 12], [6, 11], [7, 10], [8, 9]],
      32 => [
        [1, 32], [16, 17], [8, 25], [9, 24],
        [4, 29], [13, 20], [5, 28], [12, 21],
        [2, 31], [15, 18], [7, 26], [10, 23],
        [3, 30], [14, 19], [6, 27], [11, 22],
      ],
      default => collect(range(1, $size / 2))->map(fn($i) => [$i * 2 - 1, $i * 2])->toArray(),
    };
  }

  protected function autoAdvanceByes(Draw $draw): void
  {
    \Log::info("🚀 [AutoAdvance] Starting bye advancement", ['draw_id' => $draw->id]);
    
    // Load all bracket fixtures into a single in-memory collection.
    // Object references stay in sync when we mutate + save.
    // Include custom stages from playoff config
    $playoffConfig = optional($draw->settings)->playoff_config ?? [];
    $allStages = collect(['MAIN', 'PLATE', 'CONS', 'BOWL', 'SHIELD', 'SPOON'])
      ->merge(collect($playoffConfig)->pluck('slug')->map(fn($s) => strtoupper($s)))
      ->unique()->values()->all();
    $fixtures = \App\Models\Fixture::where('draw_id', $draw->id)
      ->whereIn('stage', $allStages)
      ->orderBy('round')
      ->orderBy('match_nr')
      ->get();
    
    $maxRound = $fixtures->max('round') ?? 0;
    $totalAdvanced = 0;
    
    // Process round by round (R1 → R2 → R3 …).
    // By the time we reach round N, all round N-1 matches are already resolved.
    for ($round = 1; $round <= $maxRound; $round++) {
      $roundFixtures = $fixtures->where('round', $round);
      
      foreach ($roundFixtures as $fx) {
        $hasReg1 = !is_null($fx->registration1_id);
        $hasReg2 = !is_null($fx->registration2_id);
        
        // Both players present → real match, nothing to do
        if ($hasReg1 && $hasReg2) {
          continue;
        }
        
        // Both empty → double-bye, no one to advance. Skip.
        // (Parent will see this child as "done" because both slots are null.)
        if (!$hasReg1 && !$hasReg2) {
          continue;
        }
        
        // Exactly one player. Before treating as a bye, for R2+ we must
        // verify the empty side is truly unresolvable (child is done).
        if ($round > 1) {
          $children = $fixtures->where('parent_fixture_id', $fx->id);
          
          // Both children must be "done":
          //   - has a winner_registration (resolved normally or via bye), OR
          //   - both slots empty (double-bye — nobody can ever come from it)
          $allChildrenDone = $children->count() >= 2 && $children->every(function ($c) {
            if (!is_null($c->winner_registration)) return true;                              // resolved
            if (is_null($c->registration1_id) && is_null($c->registration2_id)) return true; // double-bye
            return false;                                                                     // still pending
          });
          
          if (!$allChildrenDone) {
            // The other feeder match is a real match that still needs to be played.
            continue;
          }
        }
        
        // This is a genuine bye — advance the lone player
        $winnerId = $hasReg1 ? $fx->registration1_id : $fx->registration2_id;
        $fx->winner_registration = $winnerId;
        $fx->save();
        
        \Log::info("🎯 [AutoAdvance] Bye in R{$round}", [
          'fixture_id' => $fx->id,
          'match_nr'   => $fx->match_nr,
          'winner_id'  => $winnerId,
        ]);
        
        // Place winner into the parent fixture
        if ($fx->parent_fixture_id) {
          $parent = $fixtures->firstWhere('id', $fx->parent_fixture_id);

          if ($parent) {
            $childIndex = $fixtures
              ->where('parent_fixture_id', $parent->id)
              ->sortBy('match_nr')
              ->values()
              ->search(fn ($c) => $c->id === $fx->id);

            if ($childIndex === 0) {
              // Idempotency: only write if slot is empty or already holds this winner
              if (is_null($parent->registration1_id) || $parent->registration1_id === $winnerId) {
                $parent->registration1_id = $winnerId;
              } else {
                \Log::warning("🚫 [AutoAdvance] BYE: registration1 slot already occupied — skipping", [
                  'parent_id' => $parent->id, 'existing' => $parent->registration1_id, 'attempted' => $winnerId,
                ]);
              }
            } else {
              if (is_null($parent->registration2_id) || $parent->registration2_id === $winnerId) {
                $parent->registration2_id = $winnerId;
              } else {
                \Log::warning("🚫 [AutoAdvance] BYE: registration2 slot already occupied — skipping", [
                  'parent_id' => $parent->id, 'existing' => $parent->registration2_id, 'attempted' => $winnerId,
                ]);
              }
            }
            $parent->save();
            $totalAdvanced++;
          }
        }
        
        // Handle loser side → consolation / position playoff fixtures.
        // A bye has no real loser, so we must tell the consolation fixture
        // that nobody is coming from this side.  We do that by marking
        // the loser-parent fixture's slot as "resolved bye":
        //   - leave registration null (no player)
        //   - set winner_registration on the consolation fixture if the
        //     OTHER slot already has a player (that player gets a walkover)
        if ($fx->loser_parent_fixture_id) {
          $loserDest = $fixtures->firstWhere('id', $fx->loser_parent_fixture_id)
                    ?? \App\Models\Fixture::find($fx->loser_parent_fixture_id);
          
          if ($loserDest) {
            \Log::info("🔀 [AutoAdvance] Bye loser feed → consolation fixture", [
              'from_fixture' => $fx->id,
              'cons_fixture' => $loserDest->id,
            ]);
            
            // The bye side sends nobody. Check if the consolation fixture
            // now has exactly one player — if so, auto-advance that player.
            $consHasReg1 = !is_null($loserDest->registration1_id);
            $consHasReg2 = !is_null($loserDest->registration2_id);
            
            if (($consHasReg1 xor $consHasReg2) && is_null($loserDest->winner_registration)) {
              $consWinner = $consHasReg1 ? $loserDest->registration1_id : $loserDest->registration2_id;
              $loserDest->winner_registration = $consWinner;
              $loserDest->save();
              
              \Log::info("🎯 [AutoAdvance] Consolation bye walkover", [
                'cons_fixture' => $loserDest->id,
                'winner'       => $consWinner,
              ]);
              
              // Cascade: advance consolation winner to its parent
              if ($loserDest->parent_fixture_id) {
                $consParent = $fixtures->firstWhere('id', $loserDest->parent_fixture_id)
                           ?? \App\Models\Fixture::find($loserDest->parent_fixture_id);
                if ($consParent) {
                  if (is_null($consParent->registration1_id)) {
                    $consParent->registration1_id = $consWinner;
                  } elseif (is_null($consParent->registration2_id)) {
                    $consParent->registration2_id = $consWinner;
                  }
                  $consParent->save();
                }
              }
              
              // Cascade: if consolation fixture has a loser_parent (e.g. 7th/8th),
              // nobody goes there from this side either
              if ($loserDest->loser_parent_fixture_id) {
                \Log::info("🔀 [AutoAdvance] Consolation bye also feeds loser bracket (no player)", [
                  'cons_fixture'    => $loserDest->id,
                  'loser_dest'      => $loserDest->loser_parent_fixture_id,
                ]);
              }
            }
          }
        }
      }
    }
    
    \Log::info("🏁 [AutoAdvance] Complete", ['total_advanced' => $totalAdvanced]);
  }

  /**
   * Create position playoff matches (3rd/4th, 5th/6th, etc.)
   */
  protected function createPositionPlayoff(
    Draw $draw, 
    string $stage, 
    int $currentRound, 
    int $totalRounds, 
    array $prevRoundFixtures,
    int $matchNr,
    int $positionOffset = 0
  ): ?array {
    $roundsFromFinal = $totalRounds - $currentRound;
    $fixtures = [];
    
    if ($roundsFromFinal == 0) {
      $position = 3 + $positionOffset;
      $positionLabel = $this->ordinalRange($position);
      
      $fx = Fixture::create([
        'draw_id' => $draw->id,
        'stage' => $stage,
        'round' => $currentRound,
        'match_nr' => $matchNr++,
        'position' => $position,
        'playoff_type' => $positionLabel,
      ]);
      
      // Link SF fixtures to feed losers to this playoff
      foreach ($prevRoundFixtures as $sfFx) {
        $sfFx->loser_parent_fixture_id = $fx->id;
        $sfFx->save();
      }
      
      $fixtures[] = $fx;
      
      \Log::info("🏆 [PositionPlayoff] Created $positionLabel playoff", [
        'fixture_id' => $fx->id,
        'match_nr' => $fx->match_nr,
      ]);
      
    } elseif ($roundsFromFinal == 1 && count($prevRoundFixtures) >= 4) {
      // QF round - create consolation SF and position playoffs
      $pos5 = 5 + $positionOffset;
      $pos7 = 7 + $positionOffset;

      $consSF1 = Fixture::create([
        'draw_id' => $draw->id,
        'stage' => $stage,
        'round' => $currentRound,
        'match_nr' => $matchNr++,
        'playoff_type' => 'cons_sf1',
      ]);
      
      $consSF2 = Fixture::create([
        'draw_id' => $draw->id,
        'stage' => $stage,
        'round' => $currentRound,
        'match_nr' => $matchNr++,
        'playoff_type' => 'cons_sf2',
      ]);
      
      // Link QF losers to consolation SF
      if (isset($prevRoundFixtures[0])) {
        $prevRoundFixtures[0]->loser_parent_fixture_id = $consSF1->id;
        $prevRoundFixtures[0]->save();
      }
      if (isset($prevRoundFixtures[1])) {
        $prevRoundFixtures[1]->loser_parent_fixture_id = $consSF1->id;
        $prevRoundFixtures[1]->save();
      }
      if (isset($prevRoundFixtures[2])) {
        $prevRoundFixtures[2]->loser_parent_fixture_id = $consSF2->id;
        $prevRoundFixtures[2]->save();
      }
      if (isset($prevRoundFixtures[3])) {
        $prevRoundFixtures[3]->loser_parent_fixture_id = $consSF2->id;
        $prevRoundFixtures[3]->save();
      }
      
      $playoff56 = Fixture::create([
        'draw_id' => $draw->id,
        'stage' => $stage,
        'round' => $currentRound + 1,
        'match_nr' => $matchNr++,
        'position' => $pos5,
        'playoff_type' => $this->ordinalRange($pos5),
      ]);
      
      $playoff78 = Fixture::create([
        'draw_id' => $draw->id,
        'stage' => $stage,
        'round' => $currentRound + 1,
        'match_nr' => $matchNr++,
        'position' => $pos7,
        'playoff_type' => $this->ordinalRange($pos7),
      ]);
      
      // Link cons SF to playoffs
      $consSF1->parent_fixture_id = $playoff56->id;
      $consSF1->loser_parent_fixture_id = $playoff78->id;
      $consSF1->save();
      
      $consSF2->parent_fixture_id = $playoff56->id;
      $consSF2->loser_parent_fixture_id = $playoff78->id;
      $consSF2->save();
      
      $fixtures = [$consSF1, $consSF2, $playoff56, $playoff78];
      
      \Log::info("🏆 [PositionPlayoff] Created 5th-8th playoffs", [
        'cons_sf1' => $consSF1->id,
        'cons_sf2' => $consSF2->id,
        'playoff_56' => $playoff56->id,
        'playoff_78' => $playoff78->id,
      ]);
    }
    
    if (empty($fixtures)) {
      return null;
    }
    
    return [
      'fixtures' => $fixtures,
      'nextMatchNr' => $matchNr,
    ];
  }

  /**
   * Generate ordinal position range label from a position number.
   * e.g. 3 → "3rd/4th", 5 → "5th/6th", 11 → "11th/12th"
   */
  protected function ordinalRange(int $pos): string
  {
    $next = $pos + 1;
    return $this->ordinal($pos) . '/' . $this->ordinal($next);
  }

  protected function ordinal(int $n): string
  {
    $s = ['th','st','nd','rd'];
    $v = $n % 100;
    return $n . ($s[($v - 20) % 10] ?? $s[$v] ?? $s[0]);
  }



  // ============================================================
  // GENERATE 2nd/3rd PLAYOFF BRACKET (8-player, PLATE)
  // ============================================================
  public function generateSecondThirdBracket(Request $request, Draw $draw)
  {
    // Guard before authorize so JSON body is preserved
    if ($draw->locked) {
      return response()->json(['success' => false, 'message' => 'Draw is locked.'], 403);
    }
    if ($draw->published) {
      return response()->json(['success' => false, 'message' => 'Draw is published.'], 403);
    }

    $this->authorize('generateBrackets', $draw);
    \App\Services\Draw\FourthPlacePlayoutService::assertIndependent($draw);
    abort_if($draw->hasHybridRoundRobin() || $draw->hasTopBottomRoundRobin(), 409, 'Preserve this selected second-stage programme.');
    abort_if($draw->isRoundRobinOnly(), 422, 'Playoffs are not available for a round-robin-only draw.');

    \Log::info("===============================================");
    abort_if(\App\Services\Draw\InterproRoundRobinFormat::selected($draw->fresh()), 409,
        'Interpro trials use one fixed feed-in playoff. The separate legacy plate generator cannot replace it.');
    \Log::info("🎾 [PlateBracket] START GENERATION", [
      'draw_id' => $draw->id
    ]);

    try {
      $fixtures = DB::transaction(function () use ($draw) {
        $seeds = $this->builder->buildSecondThirdSeedsFromRRStandings($draw);
        \Log::info("🧬 [PlateBracket] SEEDS BUILT", $seeds);
        $this->builder->clearSecondThirdPlayoffFixtures($draw);
        return $this->builder->createSecondThirdPlayoffFixtures($draw, $seeds);
      });

      DrawAuditLog::record($draw->id, 'bracket_generated', null, ['type' => 'plate']);

      \Log::info("🏁 [PlateBracket] DONE – Fixtures Created", [
        'qf1' => optional($fixtures['qf1'])->id,
        'qf2' => optional($fixtures['qf2'])->id,
        'qf3' => optional($fixtures['qf3'])->id,
        'qf4' => optional($fixtures['qf4'])->id,
        'sf1' => optional($fixtures['sf1'])->id,
        'sf2' => optional($fixtures['sf2'])->id,
        'final' => optional($fixtures['final'])->id,
        'third' => optional($fixtures['third'])->id,
      ]);

      return response()->json([
        'success' => true,
        'message' => '2nd/3rd playoff bracket (PLATE) created.',
        'fixtures' => $fixtures,
      ]);

    } catch (\Throwable $e) {

      \Log::error('[PlateBracket] ERROR', [
        'draw_id' => $draw->id,
        'error' => $e->getMessage(),
      ]);

      return response()->json([
        'success' => false,
        'message' => $e->getMessage(),
      ], 422);
    }
  }
  // ============================================================
// PLATE BRACKET VIEW (2nd/3rd Playoff)
// ============================================================



 // ============================================================
  // MAIN BRACKET VIEW (SVG)
  // Uses BracketEngine for Interpro, DynamicBracketEngine for others
  // ============================================================
  public function mainBracket(Draw $draw)
  {
    $this->authorize('view', $draw);
    if (\App\Services\Draw\InterproRoundRobinFormat::selected($draw)) {
      return response()->view('backend.draw.roundrobin.interpro-feed-in', ['draw' => $draw, 'emptyBracket' => request()->boolean('empty')])
        ->withHeaders(['Cache-Control'=>'private, no-store, no-cache, must-revalidate, max-age=0','Vary'=>'Cookie, Authorization']);
    }

    $isEmpty = request()->boolean('empty');

    // A planning preview must never create fixtures or resolve real qualifiers.
    if (!$draw->isTeamDraw() && !$draw->drawFixtures()->where('stage', '!=', 'RR')->exists()) {
      $groups = $draw->groups()->orderBy('round_robin_phase')->orderBy('qualifying_position')->orderBy('name')->get();
      if ($draw->isRoundRobinOnly()) {
        return response()->view('backend.draw.roundrobin.bracket-planning', [
          'draw' => $draw, 'svgData' => null,
          'previewMessage' => 'Round robin only uses group standings. No playoff bracket is needed.',
          'previewTarget' => 'standings', 'previewAction' => 'Open standings',
        ])->withHeaders(['Cache-Control' => 'private, no-store, no-cache, must-revalidate, max-age=0', 'Vary' => 'Cookie, Authorization']);
      }
      $config = collect($draw->settings?->playoff_config ?? [])->filter(fn ($item) => is_array($item) && ($item['enabled'] ?? false));
      $configured = $config->isNotEmpty() && $config->every(function ($item) use ($groups) {
        $size = filter_var($item['size'] ?? null, FILTER_VALIDATE_INT);
        $positions = $item['positions'] ?? null;
        $order = $item['group_order'] ?? [];
        return (in_array($size, [2, 4, 8, 16, 32, 64], true)
            || ($size === 3 && ($item['odd_tail'] ?? false) && $groups->count() === 1))
          && is_string($item['slug'] ?? null) && is_string($item['name'] ?? null)
          && is_array($positions) && array_is_list($positions) && count($positions) > 0
          && count(array_unique($positions, SORT_REGULAR)) === count($positions)
          && collect($positions)->every(fn ($position) => filter_var($position, FILTER_VALIDATE_INT) !== false && (int) $position > 0)
          && count($positions) * $groups->count() <= $size
          && is_array($order) && array_is_list($order)
          && collect($order)->every(fn ($name) => is_string($name) && $groups->contains('name', $name));
      });
      if ($groups->isEmpty() || !$configured) {
        return response()->view('backend.draw.roundrobin.bracket-planning', [
          'draw' => $draw, 'svgData' => null,
          'previewMessage' => $groups->isEmpty() ? 'Create groups before previewing the playoffs.' : 'Choose and save the playoff format and qualifying positions before previewing the bracket.',
        ])->withHeaders(['Cache-Control' => 'private, no-store, no-cache, must-revalidate, max-age=0', 'Vary' => 'Cookie, Authorization']);
      }
      $svgData = (new \App\Services\DynamicBracketEngine($draw))->build();
      $previewWidth = 0;
      $svgData['roundGap'] = 280;
      foreach ($svgData['brackets'] as &$bracket) {
        $sourceLabels = [];
        foreach ($groups as $group) {
          foreach ($bracket['positions'] as $position) {
            $sourceLabels[$group->name.$position][] = match ((int) $position) {
              1 => 'Winner Group '.$group->name,
              2 => 'Runner-up Group '.$group->name,
              default => 'Group '.$group->name.' position '.$position,
            };
          }
        }
        foreach ($bracket['rounds'] as &$matches) {
          foreach ($matches as &$match) {
            // Give full qualifying and progression labels space without abbreviating them.
            $match['x'] = 60 + ($match['x'] - 60) * 1.4;
            $match['width'] *= 1.4;
            // Final winner lines extend 120px beyond the match box.
            // Leave a further 40px gutter instead of cropping that exit line.
            $previewWidth = max($previewWidth, $match['x'] + $match['width'] + 160);
            foreach (['feederLabel1', 'feederLabel2'] as $label) {
              if (preg_match('/^([WL])(\d+)$/', $match[$label] ?? '', $feeder)) {
                $match[$label] = ($feeder[1] === 'W' ? 'Winner' : 'Loser').' match '.$feeder[2];
              }
            }
            foreach (['seedLabel1', 'seedLabel2'] as $label) {
              if ($match[$label] !== null) {
                $sources = $sourceLabels[$match[$label]] ?? [];
                $match[$label] = count($sources) === 1 ? $sources[0] : 'Qualifier to confirm';
              }
            }
          }
          unset($match);
        }
        unset($matches);
        foreach ($bracket['positionPlayoffs'] as &$placement) {
          $placement['x'] = 60 + ($placement['x'] - 60) * 1.4;
          $placement['width'] *= 1.4;
          $previewWidth = max($previewWidth, $placement['x'] + $placement['width'] + 140);
          foreach (['feederLabel1', 'feederLabel2'] as $label) {
            if (preg_match('/^([WL])(\d+)$/', $placement[$label] ?? '', $feeder)) {
              $placement[$label] = ($feeder[1] === 'W' ? 'Winner' : 'Loser').' match '.$feeder[2];
            }
          }
        }
        unset($placement);
      }
      unset($bracket);
      $svgData['totalWidth'] = max(330, $previewWidth);
      return response()->view('backend.draw.roundrobin.bracket-planning', compact('draw', 'svgData'))->withHeaders(['Cache-Control' => 'private, no-store, max-age=0', 'Vary' => 'Cookie, Authorization']);
    }

    // Use original BracketEngine for Interprovincial Trials.
    if ($draw->event?->isInterprovincialTrials()) {
      $engine = new \App\Services\BracketEngine($draw);
      $svgData = $engine->build();

      return response()->view('backend.draw.roundrobin.draw-svg', [
        'draw' => $draw,
        'svg' => $svgData,
      ])->withHeaders(['Cache-Control' => 'private, no-store, no-cache, must-revalidate, max-age=0', 'Vary' => 'Cookie, Authorization']);
    }

    // Use DynamicBracketEngine for all other event types (individual draws)
    $engine = new \App\Services\DynamicBracketEngine($draw);
    $svgData = $engine->build();

    return response()->view('backend.draw.roundrobin.dynamic-bracket-svg', [
      'draw' => $draw,
      'svgData' => $svgData,
      'emptyBracket' => $isEmpty,
    ])->withHeaders(['Cache-Control' => 'private, no-store, no-cache, must-revalidate, max-age=0', 'Vary' => 'Cookie, Authorization']);
  }



  public function plateBracket(Draw $draw)
  {
    $this->authorize('view', $draw);

    $data = $this->builder->getMainAndPlateFixtures($draw);

    return response()->view('backend.draw.roundrobin.plate-bracket', [
      'draw' => $draw,
      'qf_plate' => $data['qf_plate'] ?? [],
      'sf_plate' => $data['sf_plate'] ?? [],
      'final_plate' => $data['final_plate'] ?? null,
    ])->withHeaders(['Cache-Control' => 'private, no-store, no-cache, must-revalidate, max-age=0', 'Vary' => 'Cookie, Authorization']);
    }
  
    public function toggleLock(Request $request, Draw $draw)
    {
      $this->authorize('lockToggle', $draw);

      $draw->locked = !$draw->locked;
      $draw->save();

      DrawAuditLog::record($draw->id, 'lock_toggled', null, ['locked' => $draw->locked]);

      Log::info("🔒 [toggleLock] Draw lock toggled", [
        'draw_id' => $draw->id,
        'locked' => $draw->locked,
      ]);

      return response()->json([
        'success'     => true,
        'locked'      => (bool) $draw->locked,
        'permissions' => \App\Services\Draw\DrawMutationPolicy::for($draw)->toArray(),
        'message'     => $draw->locked ? 'Draw has been locked.' : 'Draw has been unlocked.',
      ]);
    }

    public function regenerateRR(Request $request, Draw $draw)
    {
      $this->authorize('generateFixtures', $draw);

      $scoredFixtures = $draw->drawFixtures()
        ->withRecordedResult()
        ->count();

      if ($scoredFixtures > 0) {
        return response()->json([
          'success' => false,
          'message' => 'Fixtures with recorded scores cannot be regenerated. Clear or formally roll back the results first.',
          'scored_fixtures' => $scoredFixtures,
        ], 422);
      }

      Log::info("🔄 [regenerateRR] Starting fixture regeneration", [
        'draw_id' => $draw->id,
        'draw_name' => $draw->name,
      ]);

      try {
        $draw = app(\App\Services\Draw\RoundRobinRebuildService::class)->rebuild(
          $draw, $request->input('revision'), $request->input('rebuild_revision')
        );

        // Reload to get count
        $draw->load('drawFixtures');
      
        Log::info("✅ [regenerateRR] Fixtures regenerated successfully", [
          'new_fixture_count' => $draw->drawFixtures->count(),
        ]);

        // Return JSON for AJAX requests
        if ($request->ajax() || $request->wantsJson()) {
          return response()->json([
            'success' => true,
            'message' => 'Round robin fixtures regenerated successfully.',
            'fixture_count' => $draw->drawFixtures->count(),
            'rebuild_revision' => app(\App\Services\Draw\RoundRobinRebuildService::class)->revision($draw),
          ]);
        }

        return back()->with('success', 'Round robin fixtures regenerated.');
      
      } catch (\Throwable $e) {
        Log::error("❌ [regenerateRR] Error", [
          'draw_id' => $draw->id,
          'error' => $e->getMessage(),
        ]);

        if ($request->ajax() || $request->wantsJson()) {
          return response()->json([
            'success' => false,
            'message' => $e->getMessage(),
          ], $e instanceof \Symfony\Component\HttpKernel\Exception\HttpExceptionInterface ? $e->getStatusCode() : 422);
        }

        return back()->with('error', 'Failed to regenerate fixtures: ' . $e->getMessage());
      }
    }
  
    public function saveGroups(Request $request, Draw $draw)
    {
        $this->authorize('modifyGroups', $draw);
        return response()->json(app(\App\Services\Draw\GroupAssignmentService::class)->save($draw, $request->all()));
    }

  /**
   * Return fresh groups + players JSON for AJAX DOM refresh.
   */
  public function groupsData(Draw $draw)
  {
    $this->authorize('view', $draw);

    $groups = $draw->groups()->where('round_robin_phase', 1)
      ->with(['registrations.players'])
      ->orderBy('name')
      ->get()
      ->map(fn($g) => [
        'id'      => $g->id,
        'name'    => $g->name,
        'players' => $g->registrations->map(fn($r) => [
          'id'   => $r->id,
          'name' => optional($r->players->first())->full_name ?? 'Unknown',
        ])->values(),
      ]);

    $assignments = app(\App\Services\Draw\GroupAssignmentService::class);
    return response()->json(['groups' => $groups, 'revision' => $assignments->revision($draw),
      'needs_selection_confirmation' => $assignments->selectionNeedsConfirmation($draw),
      'rebuild_revision' => app(\App\Services\Draw\RoundRobinRebuildService::class)->revision($draw)]);
  }

  /**
   * Return available (unassigned, paid, not withdrawn) players per category for AJAX refresh.
   */
  public function availablePlayersData(Draw $draw)
  {
    $this->authorize('view', $draw);

    $assignedRegIds = $draw->groups()
      ->with('registrations')
      ->get()
      ->flatMap(fn($g) => $g->registrations->pluck('id'))
      ->unique();

    $eligible = app(\App\Services\Draw\GroupAssignmentService::class)->assignable($draw)
      ->with(['categoryEvent.category', 'registration.players'])->get();
    $result = $eligible->groupBy('category_event_id')->map(function ($rows, $categoryId) use ($assignedRegIds) {
      $players = $rows->whereNotIn('registration_id', $assignedRegIds)->unique('registration_id')->map(fn ($row) => [
        'id' => $row->registration_id,
        'name' => $row->registration->display_name,
        'category_id' => $categoryId,
      ])->values();
      return ['id' => $categoryId, 'category' => $rows->first()->categoryEvent->category?->name ?? 'Players',
        'players' => $players, 'count' => $players->count()];
    })->values();
    return response()->json(['categories' => $result]);
  }
}
