<?php

namespace App\Services;

use App\Domain\Draws\Services\StandingsService;
use App\Domain\Draws\Services\RoundRobinGenerationService;
use App\Domain\Draws\Services\ByeAdvancementService;
use App\Domain\Fixtures\Services\FixtureProgressionService;
use App\Domain\Engine\EngineRouter;
use App\Models\Draw;
use App\Models\DrawGroup;
use App\Models\Fixture;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * DrawService
 *
 * Legacy orchestrator — all draw/fixture operations are now routed through
 * EngineRouter which dispatches to canonical services according to the
 * configured engine mode (legacy / hybrid / canonical).
 *
 * Legacy methods remain intact as fallback targets.
 * Do NOT remove legacy methods until canonical parity is confirmed via tests.
 */
class DrawService
{
  private EngineRouter $engine;

  // Legacy canonical references kept for direct use inside legacy methods.
  private StandingsService            $canonicalStandings;
  private RoundRobinGenerationService $canonicalRR;
  private FixtureProgressionService   $canonicalProgression;
  private ByeAdvancementService       $canonicalByes;

  public function __construct()
  {
    $this->engine               = app(EngineRouter::class);
    $this->canonicalStandings   = app(StandingsService::class);
    $this->canonicalRR          = app(RoundRobinGenerationService::class);
    $this->canonicalProgression = app(FixtureProgressionService::class);
    $this->canonicalByes        = app(ByeAdvancementService::class);
  }
  // ============================================================
  // PUBLIC: ROUND ROBIN HUB (MATRIX + OOP + STANDINGS)
  // ============================================================
  public function loadRoundRobinHub(Draw $draw): array
  {
    Log::info("===============================================");
    Log::info("🎾 [RR HUB] Loading Round Robin Hub", [
      'draw_id' => $draw->id,
      'draw_name' => $draw->name,
    ]);

    // Load all relationships
    $draw->load([
      'groups.groupRegistrations.registration.players',
      'drawFixtures.registration1.players',
      'drawFixtures.registration2.players',
      'drawFixtures.fixtureResults',
      'drawFixtures.draw.settings',
      'drawFixtures.drawGroup',
      'drawFixtures.orderOfPlay.venue',     // FIX
      'drawFixtures.venue',                 // FIX (venues coming from fixtures)
    ]);

    Log::info("📦 [RR HUB] Relationships loaded", [
      'groups' => $draw->groups->count(),
      'fixtures' => $draw->drawFixtures->count(),
    ]);

    // If no RR fixtures: DO NOT generate — caller must invoke regenerateRoundRobinFixtures() explicitly
    if ($draw->drawFixtures->isEmpty()) {
      Log::warning("⚠️ [RR HUB] No fixtures found — returning empty hub. Call regenerateRoundRobinFixtures() first.");
      return [
        'rrFixtures' => [],
        'oops'       => collect(),
        'standings'  => [],
      ];
    }

    // ---------------------------------------------------------------------
    // RR FIXTURES MATRIX
    // ---------------------------------------------------------------------
    $rrFixtures = [];

    foreach (\App\Services\Draw\HybridRoundRobinService::effectiveFixtures($draw) as $fx) {

      // Build set strings
      $allSets = $fx->fixtureResults
        ->sortBy('set_nr')
        ->map(fn($r) => "{$r->registration1_score}-{$r->registration2_score}")
        ->toArray();

      // Extract last-set score for matrix
      $lastSet = $fx->fixtureResults->sortBy('set_nr')->last();
      $home_score = $lastSet?->registration1_score;
      $away_score = $lastSet?->registration2_score;

      // Determine draw group
      $gid = $fx->draw_group_id ?: $fx->drawGroup?->id;
      if (!$gid) {
        continue;
      }

      // FIX: Correct assignment (remove “[]= [] =”)
      $rrFixtures[$gid][] = [
        'carried' => $fx->isDirty('draw_group_id'),
        'voided' => $fx->isRoundRobinVoided(),
        'id' => $fx->id,
        'match_nr' => $fx->match_nr,
        'group_id' => $gid,
        'r1_id' => $fx->registration1_id,
        'r2_id' => $fx->registration2_id,

        'name1' => ($fx->registration1?->display_name ?? app(\App\Services\Scoring\FixtureParticipantLabels::class)->groupPositionLabel($fx, 1)) ?? 'TBD',
        'name2' => ($fx->registration2?->display_name ?? app(\App\Services\Scoring\FixtureParticipantLabels::class)->groupPositionLabel($fx, 2)) ?? 'TBD',

        'all_sets' => $allSets,
        'score' => $fx->isRetired() ? trim(implode(', ', $allSets).' RET') : implode(', ', $allSets),
        'retired' => $fx->isRetired(),

        'home_score' => $home_score,
        'away_score' => $away_score,

        // FIX: Winner must come from results, not score comparison
        'winner' => app(IndividualMatchOutcomeService::class)->winner($fx),

        // FIX: include time + venue
        'time' => optional($fx->orderOfPlay)->time,
        'venue_name' => optional(optional($fx->orderOfPlay)->venue)->name,
        'court' => optional($fx->orderOfPlay)->court,
      ];
    }

    // ---------------------------------------------------------------------
    // ORDER OF PLAY
    // ---------------------------------------------------------------------
    $allFixtures = $draw->drawFixtures()
      ->with(['registration1.players', 'registration2.players', 'fixtureResults', 'draw.settings', 'orderOfPlay.venue', 'drawGroup'])
      ->orderBy('round')
      ->orderBy('match_nr')
      ->get()
      ->sortBy(function ($fx) {
        $stageOrder = ['RR' => 0, 'MAIN' => 1, 'PLATE' => 2];
        return sprintf('%08d_%02d_%02d_%04d', $fx->play_order ?? 99999999, $stageOrder[$fx->stage] ?? 3, $fx->round, $fx->match_nr);
      })
      ->values();

    // Build feeder map: for each fixture, which match_nr feeds winner/loser into it
    // child.parent_fixture_id = parent.id  → child's WINNER goes to parent
    // child.loser_parent_fixture_id = target.id → child's LOSER goes to target
    $winnerFeeders = []; // target_id => [match_nr, match_nr]
    $loserFeeders  = []; // target_id => [match_nr, match_nr]
    foreach ($allFixtures as $fx) {
      if ($fx->parent_fixture_id) {
        $winnerFeeders[$fx->parent_fixture_id][] = $fx->match_nr;
      }
      if ($fx->loser_parent_fixture_id) {
        $loserFeeders[$fx->loser_parent_fixture_id][] = $fx->match_nr;
      }
    }

    $oops = $allFixtures->map(function ($fx) use ($winnerFeeders, $loserFeeders) {

        $sets = $fx->fixtureResults
          ->sortBy('set_nr')
          ->map(fn($r) => "{$r->registration1_score}-{$r->registration2_score}")
          ->implode(', ');

        $outcomes = app(IndividualMatchOutcomeService::class);
        $winner = $outcomes->winner($fx);

        // Build feeder labels (e.g. "W1001/W1002" or "L1005/L1006")
        $wFeed = $winnerFeeders[$fx->id] ?? [];
        $lFeed = $loserFeeders[$fx->id]  ?? [];
        sort($wFeed);
        sort($lFeed);

        return [
          'id' => $fx->id,
          'stage' => $fx->stage,
          'round' => $fx->round,
          'match_nr' => $fx->match_nr,
          'play_order' => $fx->play_order,
          'group_id' => $fx->draw_group_id,
          'voided' => $fx->isRoundRobinVoided(),
          'group_name' => $fx->drawGroup?->presentationName(),
          'round_robin_phase' => (int) ($fx->drawGroup?->round_robin_phase ?? 1),
          'stage_label' => $fx->stage === 'RR' && $fx->draw?->isTwoStageRoundRobin()
            ? $fx->drawGroup?->presentationName() : null,
          'playoff_type' => $fx->playoff_type,

          'home' => ($fx->registration1?->display_name ?? app(\App\Services\Scoring\FixtureParticipantLabels::class)->groupPositionLabel($fx, 1)) ?? 'TBD',
          'away' => ($fx->registration2?->display_name ?? app(\App\Services\Scoring\FixtureParticipantLabels::class)->groupPositionLabel($fx, 2)) ?? 'TBD',
          'r1_id' => $fx->registration1_id,
          'r2_id' => $fx->registration2_id,

          'time' => optional($fx->orderOfPlay)->time,
          'venue_name' => optional(optional($fx->orderOfPlay)->venue)->name,
          'court' => optional($fx->orderOfPlay)->court,

          'score' => \App\Services\Draw\InterproRoundRobinFormat::score($fx) ?? ($fx->isRetired() ? trim($sets.' RET') : $sets),
          'winner' => $winner,
          'completed' => $fx->isRoundRobinVoided()
            || (int) $fx->match_status === \App\Domain\Draws\Enums\FixtureState::STATUS_DOUBLE_BYE
            || ((int) $fx->match_status !== \App\Domain\Draws\Enums\FixtureState::STATUS_PARTIAL
              && ($winner !== null || $outcomes->isDraw($fx))),

          'winner_feeders' => $wFeed,
          'loser_feeders'  => $lFeed,
        ];
      });

    // ---------------------------------------------------------------------
    // STANDINGS
    // ---------------------------------------------------------------------
    // Presentation always uses the canonical read model, including points and drawn outcomes.
    $standings = app(\App\Services\Draw\RoundRobinGroupResultService::class)->annotate($draw, $this->canonicalStandings->forDraw($draw));

    Log::info("✅ [RR HUB] READY");

    return [
      'rrFixtures' => $rrFixtures,
      'oops' => $oops,
      'standings' => $standings,
    ];
  }

  // ============================================================
  // PUBLIC: SAVE SCORE (FROM 3-SET MODAL)
  // ============================================================
  /**
   * @param Fixture $fixture  RR fixture with registration1/2 loaded
   * @param array   $validSets  [[6,4],[3,6],[10,7]]...
   */
  public function saveScore(Fixture $fixture, array $sets): array
  {
    return $this->saveScoreRoundRobin($fixture, $sets);
  }


  // ============================================================
  // PUBLIC: MAIN BRACKET (TOP-OF-BOX PLAYOFF)
  // ============================================================
  public function buildMainSeedsFromRRStandings(Draw $draw): array
  {
    Log::info("🎯 [MainSeeds] START buildMainSeedsFromRRStandings", [
      'draw_id' => $draw->id,
      'group_count' => $draw->groups->count(),
    ]);

    // Delegate to canonical StandingsService so seeding always matches displayed standings.
    $sorted = $this->canonicalStandings->forDraw($draw);

    Log::info("📦 [MainSeeds] Canonical standings loaded", [
      'group_ids' => array_keys($sorted),
    ]);

    $groups     = $draw->groups->sortBy('name')->values();
    $groupCount = $groups->count();

    if ($groupCount === 4) {
      Log::info("  🎯 Mode: 4 groups (A, B, C, D)");

      $gA = $groups[0];
      $gB = $groups[1];
      $gC = $groups[2];
      $gD = $groups[3];

      $result = [
        'A1' => $sorted[$gA->id][0]['reg_id'] ?? null,
        'A2' => $sorted[$gA->id][1]['reg_id'] ?? null,
        'A3' => $sorted[$gA->id][2]['reg_id'] ?? null,
        'B1' => $sorted[$gB->id][0]['reg_id'] ?? null,
        'B2' => $sorted[$gB->id][1]['reg_id'] ?? null,
        'B3' => $sorted[$gB->id][2]['reg_id'] ?? null,
        'C1' => $sorted[$gC->id][0]['reg_id'] ?? null,
        'C2' => $sorted[$gC->id][1]['reg_id'] ?? null,
        'C3' => $sorted[$gC->id][2]['reg_id'] ?? null,
        'D1' => $sorted[$gD->id][0]['reg_id'] ?? null,
        'D2' => $sorted[$gD->id][1]['reg_id'] ?? null,
        'D3' => $sorted[$gD->id][2]['reg_id'] ?? null,
      ];

      Log::info("  ✔ FULL 12-SEED MAP", $result);
      return $result;
    }

    if ($groupCount === 2) {
      $gA = $groups[0];
      $gB = $groups[1];

      $result = [
        'A1' => $sorted[$gA->id][0]['reg_id'] ?? null,
        'A2' => $sorted[$gA->id][1]['reg_id'] ?? null,
        'B1' => $sorted[$gB->id][0]['reg_id'] ?? null,
        'B2' => $sorted[$gB->id][1]['reg_id'] ?? null,
      ];

      Log::info("  ✔ 2-GROUP SEED MAP", $result);
      return $result;
    }

    throw new \Exception("Main bracket currently supports only 2 or 4 groups.");
  }

  // ============================================================
  // PUBLIC: 2nd/3rd PLAYOFF SEEDING (PLATE)
  // ============================================================
  public function buildSecondThirdSeedsFromRRStandings(Draw $draw): array
  {
    Log::info("🎯 [PlateSeeds] START buildSecondThirdSeedsFromRRStandings", [
      'draw_id' => $draw->id,
      'group_count' => $draw->groups->count(),
    ]);

    // Delegate to canonical StandingsService so seeding always matches displayed standings.
    $sorted = $this->canonicalStandings->forDraw($draw);

    Log::info("📦 [PlateSeeds] Canonical standings loaded", [
      'group_ids' => array_keys($sorted),
    ]);

    $groups     = $draw->groups->sortBy('name')->values();
    $groupCount = $groups->count();

    if ($groupCount !== 4) {
      Log::error("❌ [PlateSeeds] Needs exactly 4 groups (A–D)", ['group_count' => $groupCount]);
      throw new \Exception("2nd/3rd playoff requires exactly 4 groups (A, B, C, D).");
    }

    $gA = $groups[0];
    $gB = $groups[1];
    $gC = $groups[2];
    $gD = $groups[3];

    foreach ([$gA, $gB, $gC, $gD] as $g) {
      if (!isset($sorted[$g->id]) || count($sorted[$g->id]) < 3) {
        throw new \Exception("Group {$g->name} needs at least 3 players for 2nd/3rd playoff.");
      }
    }

    $result = [
      'A2' => $sorted[$gA->id][1]['reg_id'],
      'A3' => $sorted[$gA->id][2]['reg_id'],
      'B2' => $sorted[$gB->id][1]['reg_id'],
      'B3' => $sorted[$gB->id][2]['reg_id'],
      'C2' => $sorted[$gC->id][1]['reg_id'],
      'C3' => $sorted[$gC->id][2]['reg_id'],
      'D2' => $sorted[$gD->id][1]['reg_id'],
      'D3' => $sorted[$gD->id][2]['reg_id'],
    ];

    Log::info("  ✔ [PlateSeeds] Seeds (2nd/3rd) built", $result);

    return $result;
  }

  // ============================================================
  // PUBLIC: CLEAR / CREATE MAIN & PLATE FIXTURES
  // ============================================================
  public function clearMainPlayoffFixtures(Draw $draw): void
  {
    abort_if(\App\Services\Draw\InterproRoundRobinFormat::selected($draw), 409, 'The selected Interpro format has a protected fixed playoff graph.');
    Log::info("🧹 [MainBracket] Clearing old MAIN fixtures", [
      'draw_id' => $draw->id,
    ]);

    Fixture::where('draw_id', $draw->id)
      ->where('stage', 'MAIN')
      ->delete();
  }

  public function clearSecondThirdPlayoffFixtures(Draw $draw): void
  {
    abort_if(\App\Services\Draw\InterproRoundRobinFormat::selected($draw), 409, 'The selected Interpro format has a protected fixed playoff graph.');
    Log::info("🧹 [PlateBracket] Clearing old PLATE fixtures", [
      'draw_id' => $draw->id,
    ]);

    Fixture::where('draw_id', $draw->id)
      ->where('stage', 'PLATE')
      ->delete();
  }

  public function createMainPlayoffFixtures(Draw $draw, array $s): array
  {
    Log::info("🎯 [MainBracket] Creating playoff fixtures", [
      'draw_id' => $draw->id,
      'seeds' => $s,
    ]);

    $final = Fixture::create([
      'draw_id' => $draw->id,
      'stage' => 'MAIN',
      'round' => 2,
      'match_nr' => 2003,
      'position' => 3,
    ]);

    $third = Fixture::create([
      'draw_id' => $draw->id,
      'stage' => 'MAIN',
      'round' => 2,
      'match_nr' => 2004,
      'position' => 4,
    ]);

    // 4-group mode
    if (isset($s['A1'], $s['B1'], $s['C1'], $s['D1'])) {
      Log::info("🏆 [MainBracket] Using 4-group seeding (A1,B1,C1,D1)");

      $sf1 = Fixture::create([
        'draw_id' => $draw->id,
        'stage' => 'MAIN',
        'round' => 1,
        'match_nr' => 2001,
        'position' => 1,
        'registration1_id' => $s['A1'],
        'registration2_id' => $s['D1'],
      ]);

      $sf2 = Fixture::create([
        'draw_id' => $draw->id,
        'stage' => 'MAIN',
        'round' => 1,
        'match_nr' => 2002,
        'position' => 2,
        'registration1_id' => $s['B1'],
        'registration2_id' => $s['C1'],
      ]);

      Log::info("✅ [MainBracket] 4-group SF fixtures created", [
        'sf1' => $sf1->id,
        'sf2' => $sf2->id,
      ]);

      return compact('sf1', 'sf2', 'final', 'third');
    }

    // 2-group mode
    if (isset($s['A1'], $s['A2'], $s['B1'], $s['B2'])) {
      Log::info("🏆 [MainBracket] Using 2-group seeding (A1,A2,B1,B2)");

      $sf1 = Fixture::create([
        'draw_id' => $draw->id,
        'stage' => 'MAIN',
        'round' => 1,
        'match_nr' => 2001,
        'position' => 1,
        'registration1_id' => $s['A1'],
        'registration2_id' => $s['B2'],
      ]);

      $sf2 = Fixture::create([
        'draw_id' => $draw->id,
        'stage' => 'MAIN',
        'round' => 1,
        'match_nr' => 2002,
        'position' => 2,
        'registration1_id' => $s['B1'],
        'registration2_id' => $s['A2'],
      ]);

      Log::info("✅ [MainBracket] 2-group SF fixtures created", [
        'sf1' => $sf1->id,
        'sf2' => $sf2->id,
      ]);

      return compact('sf1', 'sf2', 'final', 'third');
    }

    throw new \Exception("Invalid seeding structure for playoffs.");
  }

  public function createSecondThirdPlayoffFixtures(Draw $draw, array $s): array
  {
    Log::info("🎯 [PlateBracket] Creating 2nd/3rd playoff fixtures", [
      'draw_id' => $draw->id,
      'seeds' => $s,
    ]);

    // -------------------------------
    // QUARTERFINALS
    // -------------------------------
    $qf1 = Fixture::create([
      'draw_id' => $draw->id,
      'stage' => 'PLATE',
      'round' => 1,
      'match_nr' => 3001,
      'position' => 1,
      'registration1_id' => $s['A2'],
      'registration2_id' => $s['D3'],
    ]);

    $qf2 = Fixture::create([
      'draw_id' => $draw->id,
      'stage' => 'PLATE',
      'round' => 1,
      'match_nr' => 3002,
      'position' => 2,
      'registration1_id' => $s['B2'],
      'registration2_id' => $s['C3'],
    ]);

    $qf3 = Fixture::create([
      'draw_id' => $draw->id,
      'stage' => 'PLATE',
      'round' => 1,
      'match_nr' => 3003,
      'position' => 3,
      'registration1_id' => $s['C2'],
      'registration2_id' => $s['B3'],
    ]);

    $qf4 = Fixture::create([
      'draw_id' => $draw->id,
      'stage' => 'PLATE',
      'round' => 1,
      'match_nr' => 3004,
      'position' => 4,
      'registration1_id' => $s['D2'],
      'registration2_id' => $s['A3'],
    ]);


    // -------------------------------
    // SEMIFINALS (NOW CORRECTLY LINKED)
    // -------------------------------
    $sf1 = Fixture::create([
      'draw_id' => $draw->id,
      'stage' => 'PLATE',
      'round' => 2,
      'match_nr' => 3005,
      'position' => 5,
      'parent_fixture_id' => $qf1->id,
      'loser_parent_fixture_id' => $qf2->id,
    ]);

    $sf2 = Fixture::create([
      'draw_id' => $draw->id,
      'stage' => 'PLATE',
      'round' => 2,
      'match_nr' => 3006,
      'position' => 6,
      'parent_fixture_id' => $qf3->id,
      'loser_parent_fixture_id' => $qf4->id,
    ]);


    // -------------------------------
    // FINAL + 3rd/4th
    // -------------------------------
    $final = Fixture::create([
      'draw_id' => $draw->id,
      'stage' => 'PLATE',
      'round' => 3,
      'match_nr' => 3007,
      'position' => 7,
      'parent_fixture_id' => $sf1->id,
      'loser_parent_fixture_id' => $sf2->id,
    ]);

    $third = Fixture::create([
      'draw_id' => $draw->id,
      'stage' => 'PLATE',
      'round' => 3,
      'match_nr' => 3008,
      'position' => 8,
      'parent_fixture_id' => $sf2->id,
      'loser_parent_fixture_id' => $sf1->id,
    ]);


    Log::info("✅ [PlateBracket] Fixtures created", [
      'qf1' => $qf1->id,
      'qf2' => $qf2->id,
      'qf3' => $qf3->id,
      'qf4' => $qf4->id,
      'sf1' => $sf1->id,
      'sf2' => $sf2->id,
      'final' => $final->id,
      'third' => $third->id,
    ]);

    return compact('qf1', 'qf2', 'qf3', 'qf4', 'sf1', 'sf2', 'final', 'third');
  }

  // ============================================================
  // PRIVATE: RR FIXTURE GENERATOR (CIRCLE METHOD)
  // ============================================================
  private function generateRoundRobinFixtures(Draw $draw): void
  {
    app(\App\Domain\Draws\Services\RoundRobinGenerationService::class)->generate($draw);
  }

  // ============================================================
  // PRIVATE: FULL STANDINGS — delegates to canonical StandingsService
  // ============================================================
  private function buildStandingsFromFixtures(Draw $draw): array
  {
    if ($draw->isTwoStageRoundRobin()) return $this->canonicalStandings->forDraw($draw);
    return $this->engine->forDraw($draw)->standings(
      $draw,
      fn(Draw $d) => $this->buildStandingsFromFixturesLegacy($d)
    );
  }

  // ============================================================
  // PRIVATE: LEGACY STANDINGS IMPLEMENTATION (fallback only)
  // ============================================================
  private function buildStandingsFromFixturesLegacy(Draw $draw): array
  {
    if ($draw->settings?->score_format === \App\Domain\Draws\Services\TennisScoreFormat::TIMED) {
      return $this->canonicalStandings->forDraw($draw);
    }
    $standings = [];

    // ============================================================
    // 1) INIT STANDINGS PER GROUP
    // ============================================================
    foreach ($draw->groups as $group) {
      foreach ($group->groupRegistrations as $gr) {
        $reg = $gr->registration;
        if (!$reg) continue;

        $standings[$group->id][$reg->id] = [
          'reg_id' => $reg->id,
          'player' => $reg->display_name,
          'box' => $group->name,
          'wins' => 0,
          'losses' => 0,
          'sets_won' => 0,
          'sets_lost' => 0,
          'games_won' => 0,
          'games_lost' => 0,
          'tiebreak' => '',
        ];
      }
    }

    // ============================================================
    // 2) PROCESS ONLY RR FIXTURES
    // ============================================================
    foreach ($draw->drawFixtures as $fx) {
      if ($fx->stage !== 'RR') continue;
      if (empty($fx->draw_group_id)) continue;

      $box = $fx->draw_group_id;
      if (!isset($standings[$box])) continue;

      // Use fixture-level match winner (set during score save)
      $winner = app(IndividualMatchOutcomeService::class)->winner($fx);
      if (!$winner || ($fx->fixtureResults->isEmpty() && !$fx->isWalkover())) continue;

      $home = $fx->registration1_id;
      $away = $fx->registration2_id;
      if (!isset($standings[$box][$home]) || !isset($standings[$box][$away])) continue;

      // Count sets and games from individual set results
      $homeSets = 0;
      $awaySets = 0;
      $homeGames = 0;
      $awayGames = 0;

      foreach ($fx->fixtureResults as $set) {
        $homeGames += (int) $set->registration1_score;
        $awayGames += (int) $set->registration2_score;
        if ($fx->isRetired() && !$set->winner_registration) continue;
        if ($set->registration1_score > $set->registration2_score) {
          $homeSets++;
        } else {
          $awaySets++;
        }
      }

      $standings[$box][$home]['sets_won'] += $homeSets;
      $standings[$box][$home]['sets_lost'] += $awaySets;
      $standings[$box][$away]['sets_won'] += $awaySets;
      $standings[$box][$away]['sets_lost'] += $homeSets;

      $standings[$box][$home]['games_won'] += $homeGames;
      $standings[$box][$home]['games_lost'] += $awayGames;
      $standings[$box][$away]['games_won'] += $awayGames;
      $standings[$box][$away]['games_lost'] += $homeGames;

      if ($winner == $home) {
        $standings[$box][$home]['wins']++;
        $standings[$box][$away]['losses']++;
      } else {
        $standings[$box][$away]['wins']++;
        $standings[$box][$home]['losses']++;
      }
    }

    // ============================================================
    // 3) HEAD-TO-HEAD — uses fixture-level match winner
    // ============================================================
    $headToHead = function ($regA, $regB) use ($draw) {
      foreach ($draw->drawFixtures as $fx) {
        if ($fx->stage !== 'RR') continue;
        if (!$fx->draw_group_id) continue;
        if (
          ($fx->registration1_id == $regA && $fx->registration2_id == $regB) ||
          ($fx->registration1_id == $regB && $fx->registration2_id == $regA)
        ) {
          return app(IndividualMatchOutcomeService::class)->winner($fx);
        }
      }
      return null;
    };

    // ============================================================
    // Helper: compute sets% and games%
    // ============================================================
    $setsPct = function ($r) {
      $t = $r['sets_won'] + $r['sets_lost'];
      return $t > 0 ? $r['sets_won'] / $t : 0;
    };
    $gamesPct = function ($r) {
      $t = $r['games_won'] + $r['games_lost'];
      return $t > 0 ? $r['games_won'] / $t : 0;
    };

    // ============================================================
    // 4) SORT EACH GROUP
    //    Tiebreak cascade:
    //      1. Matches won
    //      2. Sets won %
    //      3. Games won %
    //      4. Head-to-head (only when exactly 2 players tied)
    // ============================================================
    foreach ($standings as $gid => $rows) {
      $rows = array_values($rows);

      usort($rows, function ($a, $b) use ($headToHead, $setsPct, $gamesPct) {
        if ($a['wins'] !== $b['wins']) return $b['wins'] <=> $a['wins'];

        $aSP = $setsPct($a); $bSP = $setsPct($b);
        if (abs($aSP - $bSP) > 0.0001) return $bSP <=> $aSP;

        $aGP = $gamesPct($a); $bGP = $gamesPct($b);
        if (abs($aGP - $bGP) > 0.0001) return $bGP <=> $aGP;

        $hh = $headToHead($a['reg_id'], $b['reg_id']);
        if ($hh) return $hh == $a['reg_id'] ? -1 : 1;

        return 0;
      });

      // --------------------------------------------------------
      // 5) TAG TIEBREAK INDICATORS
      //    Compare each player to the one directly above.
      //    If they share the same wins, mark which criterion
      //    resolved their relative ranking.
      // --------------------------------------------------------
      for ($i = 0; $i < count($rows); $i++) {
        $rows[$i]['tiebreak'] = '';
        if ($i === 0) continue;

        $above = $rows[$i - 1];
        $curr  = $rows[$i];

        if ($above['wins'] !== $curr['wins']) continue;

        $aboveSP = $setsPct($above); $currSP = $setsPct($curr);
        if (abs($aboveSP - $currSP) > 0.0001) {
          $rows[$i]['tiebreak'] = 'Sets %';
          if ($rows[$i - 1]['tiebreak'] === '') $rows[$i - 1]['tiebreak'] = 'Sets %';
          continue;
        }

        $aboveGP = $gamesPct($above); $currGP = $gamesPct($curr);
        if (abs($aboveGP - $currGP) > 0.0001) {
          $rows[$i]['tiebreak'] = 'Games %';
          if ($rows[$i - 1]['tiebreak'] === '') $rows[$i - 1]['tiebreak'] = 'Games %';
          continue;
        }

        $hh = $headToHead($above['reg_id'], $curr['reg_id']);
        if ($hh) {
          $rows[$i]['tiebreak'] = 'H2H';
          if ($rows[$i - 1]['tiebreak'] === '') $rows[$i - 1]['tiebreak'] = 'H2H';
        } else {
          $rows[$i]['tiebreak'] = '=';
          if ($rows[$i - 1]['tiebreak'] === '') $rows[$i - 1]['tiebreak'] = '=';
        }
      }

      $standings[$gid] = $rows;
    }

    return $standings;
  }

  // ============================================================
  // PRIVATE: GAMES-BASED STANDINGS — deprecated, use buildStandingsFromFixtures()
  // Kept for backwards-compatibility but now delegates to canonical method.
  // ============================================================
  private function calculateStandings(int $groupId): array
  {
    // Locate the draw that owns this group
    $group = \App\Models\DrawGroup::with(['draw.groups.groupRegistrations.registration', 'draw.drawFixtures.fixtureResults'])->find($groupId);
    if (!$group || !$group->draw) {
      return [];
    }
    $fullStandings = $this->buildStandingsFromFixtures($group->draw);
    return $fullStandings[$groupId] ?? [];
  }
  public function getMainAndPlateFixtures(Draw $draw): array
  {
    // MAIN FIXTURES
    $fixturesMain = Fixture::where('draw_id', $draw->id)
      ->where('stage', 'MAIN')
      ->orderBy('match_nr')
      ->get();

    $sf_main = $fixturesMain->where('round', 1)->sortBy('match_nr')->values();
    $final_main = $fixturesMain->firstWhere('position', 3);
    $third_main = $fixturesMain->firstWhere('position', 4);

    // PLATE FIXTURES (2nd/3rd)
    $fixturesPlate = Fixture::where('draw_id', $draw->id)
      ->where('stage', 'PLATE')
      ->orderBy('match_nr')
      ->get();

    $qf_plate = $fixturesPlate->where('round', 1)->sortBy('match_nr')->values();
    $sf_plate = $fixturesPlate->where('round', 2)->sortBy('match_nr')->values();
    $final_plate = $fixturesPlate->firstWhere('position', 7);
    $third_plate = $fixturesPlate->firstWhere('position', 8);

    return [
      'sf_main' => $sf_main,
      'final_main' => $final_main,
      'third_main' => $third_main,

      'qf_plate' => $qf_plate,
      'sf_plate' => $sf_plate,
      'final_plate' => $final_plate,
      'third_plate' => $third_plate,
    ];
  }
  public function renderMainBracket(Draw $draw): array
  {
    // Fixtures
    $sf1 = $draw->drawFixtures->where('stage', 'MAIN')->where('round', 2)->first();
    $sf2 = $draw->drawFixtures->where('stage', 'MAIN')->where('round', 2)->skip(1)->first();
    $final = $draw->drawFixtures->where('stage', 'MAIN')->where('round', 3)->first();

    // Helper closures
    $name = function ($fx, $slot) {
      if (!$fx)
        return '---';
      $reg = $slot === 1 ? $fx->registration1 : $fx->registration2;
      if (!$reg)
        return '---';
      return $reg->players->pluck('full_name')->join(' / ');
    };

    $score = function ($fx) {
      if ($fx?->isWalkover()) return 'W/O';
      if (!$fx || !$fx->fixtureResults->count())
        return '';
      return $fx->fixtureResults->pluck('score_line')->join(', ') . ($fx->isRetired() ? ' RET' : '');
    };

    return [
      'sf1' => [
        'p1' => $name($sf1, 1),
        'p2' => $name($sf1, 2),
        'score' => $score($sf1),
      ],
      'sf2' => [
        'p1' => $name($sf2, 1),
        'p2' => $name($sf2, 2),
        'score' => $score($sf2),
      ],
      'final' => [
        'p1' => $name($final, 1),
        'p2' => $name($final, 2),
        'score' => $score($final),
        'winner' => $final?->winner?->players?->pluck('full_name')->join(' / ') ?? '',
      ],
    ];
  }
  public function generateFullBracketFixtures(Draw $draw, $seeds)
  {
    abort_if(\App\Services\Draw\InterproRoundRobinFormat::selected($draw), 409, 'Use the reviewed Interpro trial progression workflow.');
    \Log::info("🧬 [FullBracket] START with incoming seeds", $seeds);

    $result = [];

    DB::transaction(function () use ($draw, $seeds, &$result) {

      // ============================================================
      // CLEAR OLD MAIN / PLATE / CONS
      // ============================================================
      Fixture::where('draw_id', $draw->id)
        ->whereIn('stage', ['MAIN', 'PLATE', 'CONS'])
        ->delete();


      // ============================================================
      // =========================== MAIN ============================
      // ============================================================
      $sf1 = $this->make($draw, 'MAIN', 1, 2001);
      $sf2 = $this->make($draw, 'MAIN', 1, 2002);
      $final = $this->make($draw, 'MAIN', 2, 2003);

      // Link MAIN → Final
      $sf1->parent_fixture_id = $final->id;
      $sf2->parent_fixture_id = $final->id;
      $sf1->save();
      $sf2->save();

      // Seed MAIN
      if (isset($seeds['A1'], $seeds['B1'], $seeds['C1'], $seeds['D1'])) {
        $sf1->registration1_id = $seeds['A1'];
        $sf1->registration2_id = $seeds['D1'];
        $sf1->save();

        $sf2->registration1_id = $seeds['B1'];
        $sf2->registration2_id = $seeds['C1'];
        $sf2->save();
      }


      $result['main_sf'] = [$sf1, $sf2];
      $result['sf1'] = $sf1;
      $result['sf2'] = $sf2;
      $result['final'] = $final;



      // ============================================================
      // ===================== PLATE ROUND 1 (QF) ====================
      // ============================================================
      $qf1 = $this->make($draw, 'PLATE', 1, 3001);
      $qf2 = $this->make($draw, 'PLATE', 1, 3002);
      $qf3 = $this->make($draw, 'PLATE', 1, 3003);
      $qf4 = $this->make($draw, 'PLATE', 1, 3004);


      // Seed PLATE QF
      if (
        isset(
        $seeds['A2'],
        $seeds['A3'],
        $seeds['B2'],
        $seeds['B3'],
        $seeds['C2'],
        $seeds['C3'],
        $seeds['D2'],
        $seeds['D3']
      )
      ) {

        $qf1->registration1_id = $seeds['A2'];
        $qf1->registration2_id = $seeds['D3'];

        $qf2->registration1_id = $seeds['B2'];
        $qf2->registration2_id = $seeds['C3'];

        $qf3->registration1_id = $seeds['C2'];
        $qf3->registration2_id = $seeds['B3'];

        $qf4->registration1_id = $seeds['D2'];
        $qf4->registration2_id = $seeds['A3'];

        $qf1->save();
        $qf2->save();
        $qf3->save();
        $qf4->save();
      }



      // ============================================================
      // ===================== CONSOLATION BRACKET ==================
      // ============================================================
      $c1 = $this->make($draw, 'CONS', 1, 4001);
      $c2 = $this->make($draw, 'CONS', 1, 4002);

      $cfinal = $this->make($draw, 'CONS', 2, 4003);
      $c34 = $this->make($draw, 'CONS', 2, 4004);

      // Winners → cons final
      $c1->parent_fixture_id = $cfinal->id;
      $c2->parent_fixture_id = $cfinal->id;

      // Losers → cons 3/4
      $c1->loser_parent_fixture_id = $c34->id;
      $c2->loser_parent_fixture_id = $c34->id;

      $c1->save();
      $c2->save();

      // QF losers to CONS
      $qf1->loser_parent_fixture_id = $c1->id;
      $qf2->loser_parent_fixture_id = $c1->id;
      $qf3->loser_parent_fixture_id = $c2->id;
      $qf4->loser_parent_fixture_id = $c2->id;

      $qf1->save();
      $qf2->save();
      $qf3->save();
      $qf4->save();



      // ============================================================
      // ===================== PLATE ROUND 2 (SF) ====================
      // ============================================================
      $sf_p1 = $this->make($draw, 'PLATE', 2, 3005);
      $sf_p2 = $this->make($draw, 'PLATE', 2, 3006);

      // QF winners → SF
      $qf1->parent_fixture_id = $sf_p1->id;
      $qf2->parent_fixture_id = $sf_p1->id;

      $qf3->parent_fixture_id = $sf_p2->id;
      $qf4->parent_fixture_id = $sf_p2->id;

      $qf1->save();
      $qf2->save();
      $qf3->save();
      $qf4->save();



      // ============================================================
      // ===================== PLATE ROUND 3 (FEED) =================
      // ============================================================
      $p7 = $this->make($draw, 'PLATE', 3, 3007); // TOP
      $p8 = $this->make($draw, 'PLATE', 3, 3008); // BOTTOM

      // MAIN SF LOSERS → FEED MATCHES (CORRECT)
      $sf1->loser_parent_fixture_id = $p8->id; // SF1 loser → 3008
      $sf2->loser_parent_fixture_id = $p7->id; // SF2 loser → 3007

      $sf1->save();
      $sf2->save();

      // PLATE SF WINNERS → FEED MATCHES (CORRECT)
      $sf_p1->parent_fixture_id = $p7->id; // 3005 winner → 3007
      $sf_p2->parent_fixture_id = $p8->id; // 3006 winner → 3008

      $sf_p1->save();
      $sf_p2->save();



      // ============================================================
      // ===================== PLATE ROUND 4 (FINAL) ================
      // ============================================================
      $p9 = $this->make($draw, 'PLATE', 4, 3009);

      // winners of feed matches → final
      $p7->parent_fixture_id = $p9->id;
      $p8->parent_fixture_id = $p9->id;
      $p7->save();
      $p8->save();



      // ============================================================
      // ===================== PLATE ROUND 4 (3/4) ==================
      // ============================================================
      $p10 = $this->make($draw, 'PLATE', 4, 3010);

      $sf_p1->loser_parent_fixture_id = $p10->id;
      $sf_p2->loser_parent_fixture_id = $p10->id;

      $sf_p1->save();
      $sf_p2->save();



      // ============================================================
      // ===================== PLATE ROUND 4 (7/8) ==================
      // ============================================================
      // ------------------ PLATE ROUND 4 (7/8) -------------------
      $p11 = $this->make($draw, 'PLATE', 4, 3011);

      // Losers of feed matches → 7/8 playoff
// Losers of feed matches → 3rd/4th playoff (correct)
      $p7->loser_parent_fixture_id = $p10->id;   // 3007 loser → 3010
      $p8->loser_parent_fixture_id = $p10->id;   // 3008 loser → 3010

      $p7->save();
      $p8->save();



      $result['plate'] = [
        'qf1' => $qf1,
        'qf2' => $qf2,
        'qf3' => $qf3,
        'qf4' => $qf4,
        'sf1' => $sf_p1,
        'sf2' => $sf_p2,
        'feed1' => $p7,
        'feed2' => $p8,
        'final' => $p9,
        'third' => $p10,
        'seventh' => $p11,
      ];
    });

    return $result;
  }

  private function make(
    Draw $draw,
    string $stage,
    int $round,
    int $match_nr,
    $parent = null,
    $losersTo = null
  ) {
    return Fixture::create([
      'draw_id' => $draw->id,
      'stage' => $stage,
      'round' => $round,
      'match_nr' => $match_nr,
      'parent_fixture_id' => $parent,
      'loser_parent_fixture_id' => $losersTo,
    ]);
  }

  public function regenerateRoundRobinFixtures(Draw $draw): void
  {
    DB::transaction(function () use ($draw) {
      $this->engine->forDraw($draw)->generateRoundRobin(
        $draw,
        fn(Draw $d) => $this->generateRoundRobinFixtures($d)
      );
      app(\App\Services\Draw\AutomaticPlayoffPreparationService::class)->prepare($draw);
    });
  }

  public function saveRetirement(Fixture $fixture, array $sets, int $retiredRegistrationId): void
  {
    DB::transaction(function () use ($fixture, $sets, $retiredRegistrationId) {
      $draw = Draw::whereKey($fixture->draw_id)->lockForUpdate()->firstOrFail();
      $fixture = Fixture::with('fixtureResults')->lockForUpdate()->findOrFail($fixture->id);
      $fixture->setRelation('draw', $draw);
      \App\Domain\Draws\Guards\DrawGuard::requireScoreable($fixture);
      abort_if($fixture->stage === 'FM', 409, 'Use Flexible Monrad to record this result.');
      abort_unless($fixture->registration1_id && $fixture->registration2_id
        && (int) $fixture->registration1_id !== (int) $fixture->registration2_id
        && in_array($retiredRegistrationId, [(int) $fixture->registration1_id, (int) $fixture->registration2_id], true), 422,
        'Choose one of the two current players as the retired player.');
      $validator = app(\App\Domain\Draws\Services\ScoreValidationService::class);
      $validation = $validator->validateRetirement($fixture, $sets);
      abort_unless($validation['valid'], 422, $validation['message']);
      abort_if($sets === [] && $fixture->fixtureResults->isNotEmpty(), 422,
        'Keep the score already recorded when retiring this player.');
      $sets = array_map(fn ($set) => array_map('intval', $set), $sets);
      $winner = $retiredRegistrationId === (int) $fixture->registration1_id ? (int) $fixture->registration2_id : (int) $fixture->registration1_id;
      $before = ['winner' => $fixture->winner_registration, 'walkover' => $fixture->isWalkover(), 'retired_registration_id' => $fixture->retiredRegistrationId(),
        'sets' => $fixture->fixtureResults->sortBy('set_nr')->map(fn ($set) => [(int) $set->registration1_score, (int) $set->registration2_score])->values()->all()];
      if ($fixture->isRetired() && (int) $fixture->winner_registration === $winner && $before['sets'] === $sets) return;
      if ($fixture->stage === 'RR' && ($before['sets'] !== [] || $fixture->isWalkover())) $this->assertDownstreamFixturesAreUnscored($fixture);
      if ($fixture->winner_registration && (int) $fixture->winner_registration !== $winner) {
        $this->assertDownstreamFixturesAreUnscored($fixture);
        if ($fixture->stage !== 'RR') $this->engine->forDraw($draw)->rollbackFixture(
          $fixture, fn (Fixture $fx) => $this->canonicalProgression->rollback($fx));
      }
      $fixture->fixtureResults()->delete();
      foreach ($sets as $index => [$home, $away]) {
        $complete = $validator->retirementSetComplete($fixture, $index, $home, $away, count($sets));
        $fixture->fixtureResults()->create(['set_nr' => $index + 1, 'registration1_score' => $home, 'registration2_score' => $away,
          'winner_registration' => $complete ? ($home > $away ? $fixture->registration1_id : $fixture->registration2_id) : null,
          'loser_registration' => $complete ? ($home > $away ? $fixture->registration2_id : $fixture->registration1_id) : null]);
      }
      $fixture->unsetRelation('fixtureResults');
      $fixture->update(['winner_registration' => $winner, 'match_status' => \App\Domain\Draws\Enums\FixtureState::STATUS_RETIRED]);
      if ($fixture->stage !== 'RR') {
        $this->engine->forDraw($draw)->advanceFixture($fixture, $winner, $retiredRegistrationId,
          fn (Fixture $fx, int $w, int $l) => $this->autoAdvanceBracket($fx, $w, $l));
        $this->engine->forDraw($draw)->advanceByes($draw, fn (Draw $d) => $this->canonicalByes->advance($d));
      }
      \App\Models\DrawAuditLog::record($draw->id, 'retirement_saved', $fixture->id,
        ['before' => $before, 'sets' => $sets, 'retired_registration_id' => $retiredRegistrationId, 'winner' => $winner]);
      app(\App\Services\Draw\PositionChallengeService::class)->resolve($draw->fresh());
      app(MatchResultNotificationService::class)->record($fixture);
    });
  }

  public function saveWalkover(Fixture $fixture, int $winner): void
  {
    DB::transaction(function () use ($fixture, $winner) {
      $draw = Draw::whereKey($fixture->draw_id)->lockForUpdate()->firstOrFail();
      $fixture = Fixture::with('fixtureResults')->lockForUpdate()->findOrFail($fixture->id);
      $fixture->setRelation('draw', $draw);
      \App\Domain\Draws\Guards\DrawGuard::requireScoreable($fixture);
      abort_if($fixture->stage === 'FM', 409, 'Use Flexible Monrad to record this result.');
      abort_unless($fixture->registration1_id && $fixture->registration2_id
        && (int) $fixture->registration1_id !== (int) $fixture->registration2_id
        && in_array($winner, [(int) $fixture->registration1_id, (int) $fixture->registration2_id], true), 422,
        'Choose one of the two qualified players as the walkover winner.');
      if ($fixture->isWalkover() && (int) $fixture->winner_registration === $winner) return;
      if ($fixture->stage === 'RR' && ($fixture->fixtureResults->isNotEmpty() || $fixture->isWalkover())) {
        $this->assertDownstreamFixturesAreUnscored($fixture);
      }
      $before = ['winner' => $fixture->winner_registration, 'walkover' => $fixture->isWalkover(), 'retired_registration_id' => $fixture->retiredRegistrationId(),
        'sets' => $fixture->fixtureResults->map(fn ($set) => [$set->registration1_score, $set->registration2_score])->all()];
      if ($fixture->winner_registration && (int) $fixture->winner_registration !== $winner) {
        $this->assertDownstreamFixturesAreUnscored($fixture);
        if ($fixture->stage !== 'RR') $this->engine->forDraw($draw)->rollbackFixture(
          $fixture, fn (Fixture $fx) => $this->canonicalProgression->rollback($fx));
      }
      $fixture->fixtureResults()->delete();
      $fixture->unsetRelation('fixtureResults');
      $fixture->update(['winner_registration' => $winner, 'match_status' => 3]);
      $loser = $winner === (int) $fixture->registration1_id ? (int) $fixture->registration2_id : (int) $fixture->registration1_id;
      if ($fixture->stage !== 'RR') {
        $this->engine->forDraw($draw)->advanceFixture($fixture, $winner, $loser,
          fn (Fixture $fx, int $w, int $l) => $this->autoAdvanceBracket($fx, $w, $l));
        $this->engine->forDraw($draw)->advanceByes($draw, fn (Draw $d) => $this->canonicalByes->advance($d));
      }
      \App\Models\DrawAuditLog::record($draw->id, 'walkover_saved', $fixture->id,
        ['before' => $before, 'winner' => $winner]);
      app(\App\Services\Draw\PositionChallengeService::class)->resolve($draw->fresh());
      app(MatchResultNotificationService::class)->record($fixture);
    });
  }

  public function saveBracketScore(Fixture $fixture, array $sets, ?int $decidingPointWinnerId = null): array
  {
    \App\Services\Draw\PositionChallengeService::assertScoreMutable($fixture);
    \App\Services\Draw\QualificationDrawService::assertScoreMutable($fixture);
    \App\Services\Draw\InterproRoundRobinFormat::assertScoreMutable($fixture);
    abort_if($fixture->stage === 'FM', 409, 'Use the Flexible Monrad editor to score this match.');
    if ($fixture->draw?->hasHybridRoundRobin()) \App\Domain\Draws\Guards\DrawGuard::requireScoreable($fixture);
    Log::info("🎾 [BracketScore] Saving score for fixture {$fixture->id}", [
      'fixture_id' => $fixture->id,
      'stage' => $fixture->stage,
      'r1' => $fixture->registration1_id,
      'r2' => $fixture->registration2_id,
      'incoming_sets' => $sets
    ]);

    DB::transaction(function () use ($fixture, $sets, $decidingPointWinnerId) {
      $fixture = Fixture::query()
        ->with(['draw', 'fixtureResults'])
        ->lockForUpdate()
        ->findOrFail($fixture->id);
      abort_if($fixture->isRoundRobinVoided(), 409, 'This match is void. Preserve its original result history.');
      \App\Services\Draw\PositionChallengeService::assertScoreMutable($fixture);
      \App\Services\Draw\InterproRoundRobinFormat::assertScoreMutable($fixture);

      if ($fixture->draw?->settings?->scoreFormatForStage($fixture->stage) === \App\Domain\Draws\Services\TennisScoreFormat::TIMED) {
        $validation = app(\App\Domain\Draws\Services\ScoreValidationService::class)->validate($fixture, $sets, $decidingPointWinnerId);
        abort_unless($validation['valid'], 422, $validation['message']);
      }

      $wins1 = 0;
      $wins2 = 0;

      foreach ($sets as [$s1, $s2]) {
        if ($s1 > $s2) $wins1++;
        if ($s2 > $s1) $wins2++;
      }

      $winner = app(IndividualMatchOutcomeService::class)->winnerFromSets($fixture, $sets, $decidingPointWinnerId);

      $loser = $winner ? (($winner === $fixture->registration1_id)
        ? $fixture->registration2_id
        : $fixture->registration1_id) : null;

      $winnerChanged = $fixture->winner_registration !== null
        && (int) $fixture->winner_registration !== (int) $winner;

      if ($winnerChanged) {
        $this->assertDownstreamFixturesAreUnscored($fixture);

        // Remove the old winner and loser from their downstream slots before
        // applying the corrected result. Advancement is deliberately
        // idempotent and will not overwrite a different occupied player.
        $this->engine->forDraw($fixture->draw)->rollbackFixture(
          $fixture,
          fn(Fixture $fx) => $this->canonicalProgression->rollback($fx)
        );

        $fixture->refresh();
      }

      // DELETE OLD RESULTS
      Log::info("🧹 [BracketScore] Clearing old fixtureResults for fixture {$fixture->id}");
      $fixture->fixtureResults()->delete();

      foreach ($sets as $i => [$s1, $s2]) {

        $setWinner = (int) $s1 === (int) $s2 ? null : ($s1 > $s2
          ? $fixture->registration1_id
          : $fixture->registration2_id);

        $setLoser = (int) $s1 === (int) $s2 ? null : ($s1 > $s2
          ? $fixture->registration2_id
          : $fixture->registration1_id);

        Log::info("➕ [BracketScore] Add Set", [
          'fixture_id' => $fixture->id,
          'set_nr' => $i + 1,
          'p1_score' => $s1,
          'p2_score' => $s2,
          'winner_of_set' => $setWinner,
          'loser_of_set' => $setLoser,
        ]);

        $fixture->fixtureResults()->create([
          'set_nr' => $i + 1,
          'registration1_score' => $s1,
          'registration2_score' => $s2,
          'winner_registration' => $setWinner,
          'loser_registration' => $setLoser,
        ]);

      }

      Log::info("🏆 [BracketScore] Fixture Winner Calculated", [
        'fixture_id' => $fixture->id,
        'winner' => $winner,
        'loser' => $loser,
      ]);

      $fixture->winner_registration = $winner;
      $fixture->match_status = $winner ? 1 : 2;
      $fixture->save();

      // AUTO ADVANCE — route through EngineRouter (use per-draw mode)
      // Only advance if both winner and loser are resolved (non-null) players
      if ($winner && $loser) {
        $fixture->loadMissing('fixtureResults', 'draw');
        $this->engine->forDraw($fixture->draw)->advanceFixture(
          $fixture,
          $winner,
          $loser,
          fn(Fixture $f, int $w, int $l) => $this->autoAdvanceBracket($f, $w, $l)
        );

        // A loser may complete a placing match whose other feeder was a BYE.
        // Re-run BYE resolution now that the downstream slot is populated.
        $this->engine->forDraw($fixture->draw)->advanceByes(
          $fixture->draw,
          fn(Draw $draw) => $this->canonicalByes->advance($draw)
        );
      }
      app(\App\Services\Draw\PositionChallengeService::class)->resolve($fixture->draw->fresh());
      app(MatchResultNotificationService::class)->record($fixture);
    });
    // Rebuild updated OOP
    $draw = $fixture->draw()->with([
      'drawFixtures.registration1.players',
      'drawFixtures.registration2.players',
      'drawFixtures.fixtureResults',
      'drawFixtures.draw.settings',
    ])->first();

    $oop = $draw->drawFixtures
      ->sortBy(fn($fx) => sprintf(
        "%02d_%02d_%04d",
        $fx->stage === 'RR' ? 0 : ($fx->stage === 'MAIN' ? 1 : ($fx->stage === 'PLATE' ? 2 : 3)),
        $fx->round,
        $fx->match_nr
      ))
      ->map(function ($fx) {

        $sets = $fx->fixtureResults
          ->sortBy('set_nr')
          ->map(fn($r) => "{$r->registration1_score}-{$r->registration2_score}")
          ->implode(', ');

        return [
          'id' => $fx->id,
          'stage' => $fx->stage,
          'round' => $fx->round,
          'match_nr' => $fx->match_nr,

          'home' => $fx->registration1?->display_name ?? '',
          'away' => $fx->registration2?->display_name ?? '',
          'r1_id' => $fx->registration1_id,
          'r2_id' => $fx->registration2_id,

          'time' => optional($fx->orderOfPlay)->time ?? '',
          'score' => \App\Services\Draw\InterproRoundRobinFormat::score($fx) ?? ($fx->isRetired() ? trim($sets.' RET') : $sets),
          'winner' => app(IndividualMatchOutcomeService::class)->winner($fx),
        ];
      })
      ->values();


    return [
      'success' => true,
      'mode' => 'BRACKET',    // ⭐ REQUIRED
      'fixture_id' => $fixture->id,
      'oop' => $oop,
    ];


  }

  /**
   * A winner-changing correction may replace players in the immediately
   * following fixtures, but it must never invalidate a result already entered
   * for one of those fixtures.
   */
  private function assertDownstreamFixturesAreUnscored(Fixture $fixture): void
  {
    app(\App\Services\Draw\DrawRecoveryImpactService::class)->assertSafeOrdinaryCorrection($fixture);
  }




  private function autoAdvanceBracket(Fixture $fixture, int $winner, int $loser): void
  {
    if (\App\Services\Draw\PositionChallengeService::metadata($fixture->draw)
        && Fixture::whereIn('id', array_filter([$fixture->parent_fixture_id, $fixture->loser_parent_fixture_id]))->whereIn('stage', ['PC2', 'PC4'])->exists()) {
      app(\App\Services\Draw\PositionChallengeService::class)->resolve($fixture->draw->fresh());
      return;
    }
    if (\App\Services\Draw\InterproRoundRobinFormat::selected($fixture->draw)) {
      app(\App\Services\Draw\InterproRoundRobinFormat::class)->resolve($fixture->draw, notifyResults: true);
      return;
    }
    Log::info("➡ [Advance] Starting auto-advance for fixture {$fixture->id}", [
      'winner' => $winner,
      'loser' => $loser,
      'parent_fixture_id' => $fixture->parent_fixture_id,
      'loser_parent_fixture_id' => $fixture->loser_parent_fixture_id,
    ]);

    if ($fixture->fixtureResults->count() == 0 && !$fixture->isWalkover()) {
      Log::warning("❗ [Advance] Fixture {$fixture->id} has no results — SKIPPING loser feed");
      return;
    }


    // ============================================================
    // WINNER → PARENT FIXTURE
    // ============================================================
    if ($fixture->parent_fixture_id) {

      $next = Fixture::find($fixture->parent_fixture_id);

      if (!$next) {
        Log::warning("❗ [Advance] Parent fixture {$fixture->parent_fixture_id} NOT FOUND");
      } else {

        Log::info("➡ [Advance:W] Insert winner into parent fixture {$next->id}", [
          'r1' => $next->registration1_id,
          'r2' => $next->registration2_id,
        ]);


        // ============================================================
        // SPECIAL RULE: Plate feed matches (3007, 3008)
        // Winner must always be put in BOTTOM slot (registration2)
        // ============================================================
        if (in_array($next->match_nr, [3007, 3008])) {

          // Check origin fixture (3003 or 3004)
          if ($fixture->match_nr == 3003) {
            // 3003 winner → BOTTOM (registration2)
            if (!$next->registration2_id) {
              $next->registration2_id = $winner;
            } else {
              $next->registration1_id = $winner; // fallback
            }

          } elseif ($fixture->match_nr == 3004) {
            // 3004 winner → TOP (registration1)
            if (!$next->registration1_id) {
              $next->registration1_id = $winner;
            } else {
              $next->registration2_id = $winner; // fallback
            }

          } else {
            // all other feed matches keep existing behaviour
            if (!$next->registration2_id) {
              $next->registration2_id = $winner;
            } elseif (!$next->registration1_id) {
              $next->registration1_id = $winner;
            }
          }

          $next->save();
          
        } else {
          // Normal behavior: use child ordering to determine slot.
          // First child (lower match_nr) → slot 1, second child → slot 2.
          $childIds = Fixture::where('parent_fixture_id', $next->id)
            ->orderBy('match_nr')
            ->pluck('id');
          $childIndex = $childIds->search($fixture->id);
          $slot = ($childIndex === 0) ? 1 : 2;

          // Idempotency: only write if the slot is empty or already holds this winner
          if ($slot === 1) {
            if (is_null($next->registration1_id) || $next->registration1_id === $winner) {
              $next->registration1_id = $winner;
              Log::info("   ✔ Winner placed into registration1 (child index {$childIndex})");
            } else {
              Log::warning("   ⚠ registration1 already occupied by a different player — skipping duplicate progression", [
                'fixture_id' => $fixture->id,
                'parent_id' => $next->id,
                'existing' => $next->registration1_id,
                'attempted' => $winner,
              ]);
            }
          } else {
            if (is_null($next->registration2_id) || $next->registration2_id === $winner) {
              $next->registration2_id = $winner;
              Log::info("   ✔ Winner placed into registration2 (child index {$childIndex})");
            } else {
              Log::warning("   ⚠ registration2 already occupied by a different player — skipping duplicate progression", [
                'fixture_id' => $fixture->id,
                'parent_id' => $next->id,
                'existing' => $next->registration2_id,
                'attempted' => $winner,
              ]);
            }
          }
        }


        $next->save();
      }
    }



    // ============================================================
    // LOSER → LOSER BRACKET
    // ============================================================
    if ($fixture->loser_parent_fixture_id) {

      $next = Fixture::find($fixture->loser_parent_fixture_id);

      if (!$next) {
        Log::warning("❗ [Advance] Loser-parent fixture {$fixture->loser_parent_fixture_id} NOT FOUND");
      } else {

        Log::info("➡ [Advance:L] Insert loser into loser fixture {$next->id}", [
          'r1' => $next->registration1_id,
          'r2' => $next->registration2_id,
        ]);

        // Use child ordering: first child (lower match_nr) → slot 1, second → slot 2.
        $childIds = Fixture::where('loser_parent_fixture_id', $next->id)
          ->orderBy('match_nr')
          ->pluck('id');
        $childIndex = $childIds->search($fixture->id);
        $slot = ($childIndex === 0) ? 1 : 2;

        // Idempotency: only write if the slot is empty or already holds this loser
        if ($slot === 1) {
          if (is_null($next->registration1_id) || $next->registration1_id === $loser) {
            $next->registration1_id = $loser;
            Log::info("   ✔ Loser placed into registration1 (child index {$childIndex})");
          } else {
            Log::warning("   ⚠ Loser registration1 already occupied — skipping duplicate progression", [
              'fixture_id' => $fixture->id,
              'parent_id' => $next->id,
              'existing' => $next->registration1_id,
              'attempted' => $loser,
            ]);
          }
        } else {
          if (is_null($next->registration2_id) || $next->registration2_id === $loser) {
            $next->registration2_id = $loser;
            Log::info("   ✔ Loser placed into registration2 (child index {$childIndex})");
          } else {
            Log::warning("   ⚠ Loser registration2 already occupied — skipping duplicate progression", [
              'fixture_id' => $fixture->id,
              'parent_id' => $next->id,
              'existing' => $next->registration2_id,
              'attempted' => $loser,
            ]);
          }
        }

        $next->save();

        // Check if the other feeder was a bye → walkover for the lone player
        $allFeeders = Fixture::where('loser_parent_fixture_id', $next->id)->get();
        $allResolved = $allFeeders->every(fn($f) => !is_null($f->winner_registration));

        if ($allResolved && is_null($next->winner_registration)) {
          $hasReg1 = !is_null($next->registration1_id);
          $hasReg2 = !is_null($next->registration2_id);

          if ($hasReg1 xor $hasReg2) {
            // One slot is empty because the other feeder was a bye (no real loser)
            $walkover = $hasReg1 ? $next->registration1_id : $next->registration2_id;
            $next->winner_registration = $walkover;
            $next->save();

            Log::info("🎯 [Advance:L] Consolation walkover — other feeder was bye", [
              'cons_fixture' => $next->id,
              'winner' => $walkover,
            ]);

            // Cascade: advance walkover winner to cons parent
            if ($next->parent_fixture_id) {
              $consParent = Fixture::find($next->parent_fixture_id);
              if ($consParent) {
                $consChildIds = Fixture::where('parent_fixture_id', $consParent->id)
                  ->orderBy('match_nr')
                  ->pluck('id');
                $consChildIndex = $consChildIds->search($next->id);
                if ($consChildIndex === 0) {
                  $consParent->registration1_id = $walkover;
                } else {
                  $consParent->registration2_id = $walkover;
                }
                $consParent->save();
                Log::info("   ✔ Walkover winner cascaded to parent {$consParent->id}");
              }
            }

            // Cascade: loser side of cons fixture (nobody) → e.g. 7th/8th
            // The loser_parent stays empty, which is correct
          }
        }
      }
    }

    Log::info("✅ [Advance] Completed auto-advance for fixture {$fixture->id}");
  }

  private function saveScoreRoundRobin(Fixture $fixture, array $sets): array
  {
    Log::info("🎾 [RR Save] Saving RR score for fixture {$fixture->id}");

    DB::transaction(function () use ($fixture, $sets) {
      $lockedDraw = \App\Models\Draw::whereKey($fixture->draw_id)->lockForUpdate()->firstOrFail();
      $fixture->setRelation('draw', $lockedDraw);
      \App\Services\Draw\PositionChallengeService::assertScoreMutable($fixture);
      \App\Services\Draw\QualificationDrawService::assertScoreMutable($fixture);
      \App\Services\Draw\InterproRoundRobinFormat::assertScoreMutable($fixture);
      if ($lockedDraw->isTwoStageRoundRobin()) \App\Domain\Draws\Guards\DrawGuard::requireScoreable($fixture);
      \App\Services\Draw\TwoStageRoundRobinService::assertScoreMutable($fixture);
      Fixture::whereKey($fixture->id)->lockForUpdate()->firstOrFail();
      $fixture->refresh();
      abort_if($fixture->isRoundRobinVoided(), 409, 'This match is void. Preserve its original result history.');
      if ($fixture->draw?->settings?->scoreFormatForStage($fixture->stage) === \App\Domain\Draws\Services\TennisScoreFormat::TIMED) {
        $validation = app(\App\Domain\Draws\Services\ScoreValidationService::class)->validate($fixture, $sets);
        abort_unless($validation['valid'], 422, $validation['message']);
        $nextWinner = app(IndividualMatchOutcomeService::class)->winnerFromSets($fixture, $sets);
        if ($fixture->fixtureResults()->exists() && (int) $fixture->winner_registration !== (int) $nextWinner) {
          app(\App\Services\Draw\DrawRecoveryImpactService::class)->assertSafeOrdinaryCorrection($fixture);
        }
      }

      // CLEAR OLD RESULTS
      $fixture->fixtureResults()->delete();
      $wins1 = 0;
      $wins2 = 0;

      foreach ($sets as $i => [$s1, $s2]) {

        $winner = (int) $s1 === (int) $s2 ? null : ($s1 > $s2
          ? $fixture->registration1_id
          : $fixture->registration2_id);

        $loser = $winner === null ? null : (($winner === $fixture->registration1_id)
          ? $fixture->registration2_id
          : $fixture->registration1_id);

        $fixture->fixtureResults()->create([
          'set_nr' => $i + 1,
          'registration1_score' => $s1,
          'registration2_score' => $s2,
          'winner_registration' => $winner,
          'loser_registration' => $loser,
        ]);

        if ($s1 > $s2)
          $wins1++;
        if ($s2 > $s1)
          $wins2++;
      }

      // SAVE MATCH WINNER
      $fixture->winner_registration = app(IndividualMatchOutcomeService::class)->winnerFromSets($fixture, $sets);

      // A submitted, validated timed total is final even when the round-robin result is a draw.
      $fixture->match_status = $fixture->draw?->settings?->scoreFormatForStage($fixture->stage) === \App\Domain\Draws\Services\TennisScoreFormat::TIMED
        || $fixture->winner_registration ? 1 : 2;
      $fixture->save();
      app(MatchResultNotificationService::class)->record($fixture);
    });

    // === REFRESH FIXTURE DATA ONLY (fast) ===
    $fixture->load([
      'registration1.players',
      'registration2.players',
      'fixtureResults',
    ]);

    $allSets = $fixture->fixtureResults
      ->sortBy('set_nr')
      ->map(fn($r) => "{$r->registration1_score}-{$r->registration2_score}")
      ->toArray();

    $scoreString = implode(', ', $allSets);

    $updatedFixture = [
      'id' => $fixture->id,
      'draw_group_id' => $fixture->draw_group_id,
      'r1_id' => $fixture->registration1_id,
      'r2_id' => $fixture->registration2_id,

      'home' => $fixture->registration1?->display_name ?? '',
      'away' => $fixture->registration2?->display_name ?? '',

      'score' => $scoreString,
      'all_sets' => $allSets,
      'winner_registration' => $fixture->winner_registration,

      'home_score' => $fixture->fixtureResults->last()->registration1_score ?? null,
      'away_score' => $fixture->fixtureResults->last()->registration2_score ?? null,
    ];

    return [
      'success' => true,
      'mode' => 'RR',
      'fixture' => $updatedFixture,
      // Don't reload full hub data - let client refresh if needed
    ];

  }



  public function saveAnyScore(Fixture $fixture, array $sets): array
  {
    if ($fixture->stage === 'RR') {
      // Round Robin logic
      return $this->saveScore($fixture, $sets);
    }

    // Bracket match logic
    return $this->saveBracketScore($fixture, $sets);
  }
  private function deepLogDrawStructure(Draw $draw, string $context = 'INIT'): void
  {
    Log::info("🔎 [DEEP-LOG:$context] Draw Structure Start", [
      'draw_id' => $draw->id,
      'groups' => $draw->groups->count(),
      'fixtures' => $draw->drawFixtures->count(),
    ]);

    // -------------------------------------------------------------
    // GROUPS
    // -------------------------------------------------------------
    foreach ($draw->groups as $g) {
      Log::info("🔵 GROUP {$g->name} (#{$g->id})", [
        'registrations_count' => $g->groupRegistrations->count()
      ]);

      foreach ($g->groupRegistrations as $gr) {
        $reg = $gr->registration;
        $playerNames = $reg?->players?->pluck('full_name')->join(', ') ?? 'NONE';

        Log::info("   ↳ GR #{$gr->id}", [
          'registration_id' => $gr->registration_id,
          'seed' => $gr->seed,
          'reg_found' => (bool) $reg,
          'players' => $playerNames
        ]);
      }
    }

    // -------------------------------------------------------------
    // FIXTURES
    // -------------------------------------------------------------
    foreach ($draw->drawFixtures as $fx) {
      Log::info("🟣 FIXTURE {$fx->id}", [
        'stage' => $fx->stage,
        'round' => $fx->round,
        'match_nr' => $fx->match_nr,
        'group_id' => $fx->draw_group_id,
        'reg1_id' => $fx->registration1_id,
        'reg2_id' => $fx->registration2_id,
      ]);

      // REGISTRATION 1
      $r1 = $fx->registration1;
      $r1Names = $r1?->players?->pluck('full_name')->join(', ') ?? 'NONE';

      Log::info("     • R1", [
        'exists' => (bool) $r1,
        'players' => $r1Names
      ]);

      // REGISTRATION 2
      $r2 = $fx->registration2;
      $r2Names = $r2?->players?->pluck('full_name')->join(', ') ?? 'NONE';

      Log::info("     • R2", [
        'exists' => (bool) $r2,
        'players' => $r2Names
      ]);

      // RESULTS
      foreach ($fx->fixtureResults as $res) {
        Log::info("     ✔ Result Set {$res->set_nr}", [
          'p1' => $res->registration1_score,
          'p2' => $res->registration2_score,
          'winner' => $res->winner_registration,
        ]);
      }
    }

    Log::info("🔎 [DEEP-LOG:$context] Draw Structure END");
  }

}
