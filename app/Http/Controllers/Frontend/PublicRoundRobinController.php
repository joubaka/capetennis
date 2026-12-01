<?php

namespace App\Http\Controllers\Frontend;

use App\Models\Draw;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use App\Services\DrawService;
use App\Models\CategoryEvent;
use App\Http\Controllers\Controller;
use App\Services\PublicDrawScheduleVisibility;
use App\Services\PublicTournamentVisibility;

class PublicRoundRobinController extends Controller
{
  protected DrawService $builder;

  public function __construct(DrawService $builder)
  {
    $this->builder = $builder;
  }

  // =============================================================
  // PUBLIC SHOW
  // =============================================================
  public function show(Draw $draw)
  {
    app(PublicTournamentVisibility::class)->ensureDrawIsVisible($draw, auth()->user());
    if ($draw->usesFlexibleMonrad()) {
      return redirect()->route('public.flexible-monrad.show', $draw);
    }
    Log::info("🌍 [PUBLIC RR] Loading draw {$draw->id}", [
      'event_id' => $draw->event_id,
      'type' => $draw->event->eventType ?? null
    ]);

    // Minimal load
    $draw->load([
      'event',
      'categoryEvent.category',
     
      'groups.groupRegistrations.registration.players',
      'drawFixtures.registration1.players',
      'drawFixtures.registration2.players',
      'drawFixtures.fixtureResults',
      'drawFixtures.schedule',
    ]);

    // Public reads must never create or regenerate tournament state.
    if ($draw->drawFixtures->isEmpty()) {
      Log::warning("🌍 [PUBLIC RR] Published draw has no fixtures", [
        'draw_id' => $draw->id,
      ]);
    }

    // Hub (RR fixtures, OOP, standings)
    $hub = $this->builder->loadRoundRobinHub($draw);
    $hub = app(PublicDrawScheduleVisibility::class)->restrictRoundRobinHub($draw, $hub);

    // Round-robin-only draws do not have a playoff bracket.
    $svgData = null;
    if (! $draw->isRoundRobinOnly()) {
      $engine = new \App\Services\BracketEngine($draw);
      $svgData = $engine->build();
    }

    // Prepare JSON data for JS
    $groupsJson = $draw->groups->map(function ($g) {
      return [
        'id' => $g->id,
        'name' => $g->presentationName(),
          'round_robin_phase' => $g->round_robin_phase,
          'qualifying_position' => $g->qualifying_position,
        'registrations' => $g->groupRegistrations->map(function ($gr) {
          $reg = $gr->registration;
          $player = $reg?->players?->first();

          return [
            'id' => $reg->id ?? null,
            'display_name' => $player?->full_name ?? 'Unknown',
            'seed' => $gr->seed ?? 9999
          ];
        })->values()
      ];
    });
  
    return response()->view('frontend.roundrobin.show', [
      'draw' => $draw,
      'defaultDrawTab' => ! $draw->isRoundRobinOnly() && $draw->drawFixtures->contains(
        fn ($fixture) => filled($fixture->stage) && $fixture->stage !== 'RR'
          && ((int) $fixture->registration1_id > 0 || (int) $fixture->registration2_id > 0)
      ) ? 'playoffs' : 'standings',
      'svg' => $svgData,
      'groupsJson' => \App\Services\Draw\QualificationDrawService::projectGroups($draw, $groupsJson),
      'rrFixtures' => $hub['rrFixtures'],
      'oops' => $hub['oops'],
      'standings' => $hub['standings'],
      'liveResultsRevision' => $draw->published && ! (auth()->user()?->can('view', $draw) ?? false)
        && ($draw->event->result_auto_refresh_enabled ?? true)
        ? app(\App\Services\Draw\PublicDrawResultsRevision::class)->forDraw($draw, false) : null,
    ])->withHeaders($this->freshDrawHeaders());
  }

  // =============================================================
  // PUBLIC BRACKET (AJAX - no auth required)
  // =============================================================
  public function mainBracket(Draw $draw)
  {
    abort_if($draw->isRoundRobinOnly(), 404);
    app(PublicTournamentVisibility::class)->ensureDrawIsVisible($draw, auth()->user());

    $isEmpty = request()->boolean('empty');
    if (\App\Services\Draw\InterproRoundRobinFormat::selected($draw)) {
      return response()->view('backend.draw.roundrobin.interpro-feed-in', ['draw' => $draw, 'emptyBracket' => $isEmpty])->withHeaders($this->freshDrawHeaders());
    }

    if ($draw->event?->isInterprovincialTrials()) {
      $engine = new \App\Services\BracketEngine($draw);
      $svgData = $engine->build();

      return response()->view('backend.draw.roundrobin.draw-svg', [
        'draw' => $draw,
        'svg' => $svgData,
      ])->withHeaders($this->freshDrawHeaders());
    }

    $engine = new \App\Services\DynamicBracketEngine($draw);
    $svgData = $engine->build();

    return response()->view('backend.draw.roundrobin.dynamic-bracket-svg', [
      'draw' => $draw,
      'svgData' => $svgData,
      'emptyBracket' => $isEmpty,
    ])->withHeaders($this->freshDrawHeaders());
  }

  /**
   * Public tournament state changes during the event, so browsers and proxies
   * must revalidate the page and its asynchronously loaded playoff bracket.
   */
  private function freshDrawHeaders(): array
  {
    return [
      'Cache-Control' => 'private, no-store, no-cache, must-revalidate, max-age=0',
      'Vary' => 'Cookie, Authorization',
      'Pragma' => 'no-cache',
      'Expires' => '0',
    ];
  }
}
