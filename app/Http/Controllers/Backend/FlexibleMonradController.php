<?php

namespace App\Http\Controllers\Backend;

use App\Domain\Ranking\Enums\RankingStatus;
use App\Http\Controllers\Controller;
use App\Models\Draw;
use App\Models\Player;
use App\Models\RankingList;
use App\Models\SeriesRanking;
use App\Services\Draw\FlexibleMonradService;
use App\Services\PublicDrawScheduleVisibility;
use App\Services\PublicTournamentVisibility;
use Illuminate\Http\Request;

class FlexibleMonradController extends Controller
{
    public function __construct(private readonly FlexibleMonradService $monrad) {}

    public function show(Draw $draw)
    {
        $this->authorize('view', $draw);
        return redirect()->route('backend.draw.roundrobin.show', $draw);
    }

    public function workspace(Draw $draw)
    {
        $this->authorize('view', $draw);
        return $this->page($draw, false);
    }

    public function publicShow(Draw $draw)
    {
        app(PublicTournamentVisibility::class)->ensureDrawIsVisible($draw, auth()->user());
        if (! $draw->published && ! $draw->flexibleMonrad?->graph && (auth()->user()?->can('view', $draw) ?? false)) {
            return redirect()->route('backend.draw.roundrobin.show', $draw)
                ->header('Cache-Control', 'private, no-store, max-age=0');
        }
        abort_unless($draw->flexibleMonrad?->graph, 404);
        $response = response($this->page($draw, true));
        if (! $draw->published || auth()->user()?->hasAnyRole(['admin', 'super-user'])) {
            $response->headers->set('Cache-Control', 'private, no-store, max-age=0');
        }
        return $response;
    }

    public function liveState(Draw $draw)
    {
        $this->authorize('view', $draw);
        return response()->json($this->page($draw, false)->getData()['config'])
            ->header('Cache-Control', 'private, no-store, max-age=0');
    }

    public function publicLiveState(Draw $draw)
    {
        app(PublicTournamentVisibility::class)->ensureDrawIsVisible($draw, auth()->user());
        abort_unless($draw->flexibleMonrad?->graph, 404);
        // Use the same published-schedule and player projection as the public page.
        return response()->json($this->page($draw, true)->getData()['config'])
            ->header('Cache-Control', 'private, no-store, max-age=0');
    }

    public function demo()
    {
        $players = array_map(fn ($id) => ['id' => $id, 'name' => sprintf('Demo Player %02d', $id)], range(1, 22));
        return view('backend.draw.flexible-monrad', ['title' => 'Flexible Monrad demo', 'config' => [
            'demo' => true, 'readOnly' => false, 'canChooseSeedDisplay' => true, 'canEdit' => true, 'canScore' => true, 'canPublish' => false,
            'backUrl' => null, 'publicUrl' => null, 'urls' => ['generate' => route('flexible-monrad.demo-preview')],
            'state' => ['revision' => 0, 'draft' => ['size' => 32, 'slots' => (object) []],
                'players' => $players, 'matches' => (object) [], 'positions' => [], 'generated' => false, 'published' => false, 'locked' => false],
        ]]);
    }

    public function demoPreview(Request $request)
    {
        $data = $request->validate(['draft' => 'required|array', 'draft.size' => 'required|integer|in:4,8,16,32,64',
            'draft.slots' => 'present|array|max:64', 'draft.slots.*.type' => 'required|in:player,bye',
            'draft.slots.*.id' => 'nullable|integer|min:1|max:22']);
        $graph = app(\App\Services\Draw\FlexibleMonradCompiler::class)->compile($data['draft']);
        return response()->json($graph + ['fixture_order' => \App\Services\Draw\FlexibleMonradCompiler::fixtureOrder($graph)]);
    }

    public function save(Request $request, Draw $draw)
    {
        $this->authorize('update', $draw);
        $data = $request->validate(['revision' => 'required|integer|min:0', 'draft' => 'required|array']);
        $this->monrad->save($draw, $data['draft'], $data['revision']);
        return response()->json($this->monrad->state($draw->fresh()));
    }

    public function swapPlayers(Request $request, Draw $draw)
    {
        $this->authorize('replaceAlternate', $draw);
        $data = $request->validate(['first_registration_id' => 'required|integer|min:1',
            'second_registration_id' => 'required|integer|min:1|different:first_registration_id', 'revision' => 'required|integer|min:0']);
        app(\App\Services\Draw\AlternateReplacementService::class)->swapPositions($draw,
            $data['first_registration_id'], $data['second_registration_id'], $data['revision']);
        return response()->json($this->monrad->state($draw->fresh()));
    }

    public function searchPlayers(Request $request, Draw $draw)
    {
        $this->authorize('addSystemPlayer', $draw);
        $data = $request->validate(['q' => 'required|string|min:2|max:100']);
        $query = Player::query();
        foreach (preg_split('/\s+/', trim($data['q'])) as $word) {
            $query->where(fn ($q) => $q->where('name', 'like', '%'.$word.'%')->orWhere('surname', 'like', '%'.$word.'%'));
        }
        return response()->json(['players' => $query->orderBy('surname')->orderBy('name')->limit(20)
            ->get(['id', 'name', 'surname'])->map(fn ($player) => ['id' => $player->id, 'name' => trim($player->name.' '.$player->surname)])]);
    }

    public function addPlayer(Request $request, Draw $draw)
    {
        $this->authorize('addSystemPlayer', $draw);
        $data = $request->validate(['player_id' => 'required|integer|exists:players,id', 'revision' => 'required|integer|min:0', 'add_paid_entry' => 'sometimes|boolean']);
        $this->monrad->addSystemPlayer($draw, $data['player_id'], $data['revision'], $data['add_paid_entry'] ?? false);
        return response()->json($this->monrad->state($draw->fresh()));
    }

    public function generate(Request $request, Draw $draw)
    {
        $this->authorize('generateBrackets', $draw);
        $data = $request->validate(['revision' => 'required|integer|min:0']);
        $this->monrad->generate($draw, $data['revision']);
        return response()->json($this->monrad->state($draw->fresh()));
    }

    public function enableRollingChallenges(Request $request, Draw $draw)
    {
        $this->authorize('enableRollingChallenges', $draw);
        $data = $request->validate(['revision' => 'required|integer|min:0']);
        $this->monrad->enableRollingChallenges($draw, $data['revision']);
        return response()->json($this->monrad->state($draw->fresh()));
    }

    public function configureRollingChallenges(Request $request, Draw $draw)
    {
        $this->authorize('enableRollingChallenges', $draw);
        $data = $request->validate(['revision' => 'required|integer|min:0', 'stages' => 'present|array|max:33',
            'stages.*' => 'required|string|distinct',
            'schedule_confirmation' => 'nullable|string|size:64']);
        $this->monrad->configureRollingChallenges($draw, $data['revision'], $data['stages'], $data['schedule_confirmation'] ?? null);
        return response()->json($this->monrad->state($draw->fresh()));
    }

    public function publish(Request $request, Draw $draw)
    {
        $this->authorize('publish', $draw);
        $data = $request->validate(['revision' => 'required|integer|min:0', 'published' => 'required|boolean']);
        $this->monrad->publish($draw, $data['revision'], $data['published']);
        return response()->json($this->monrad->state($draw->fresh()));
    }

    public function seedVisibility(Request $request, Draw $draw)
    {
        $this->authorize('publish', $draw);
        $data = $request->validate(['revision' => 'required|integer|min:0', 'show_seeds_publicly' => 'required|boolean']);
        $this->monrad->showSeedsPublicly($draw, $data['revision'], $data['show_seeds_publicly']);
        return response()->json($this->monrad->state($draw->fresh()));
    }

    public function reopen(Request $request, Draw $draw)
    {
        $this->authorize('update', $draw);
        $data = $request->validate(['revision' => 'required|integer|min:0']);
        $confirmation = $request->validate(['schedule_confirmation' => 'nullable|string|size:64']);
        $this->monrad->reopen($draw, $data['revision'], $confirmation['schedule_confirmation'] ?? null);
        return response()->json($this->monrad->state($draw->fresh()));
    }

    public function prepareWithdrawalRedraw(Request $request, Draw $draw)
    {
        $this->authorize('prepareWithdrawalRedraw', $draw);
        $data = $request->validate(['revision' => 'required|integer|min:0']);
        $result = $this->monrad->prepareWithdrawalRedraw($draw, $data['revision']);

        return response()->json($this->monrad->state($draw->fresh()) + [
            'redraw_prepared' => true,
            'preserved_schedule_count' => $result['schedule_count'],
        ]);
    }

    public function score(Request $request, Draw $draw, int $fixture)
    {
      $this->authorize($request->input('sets') === null && !$request->filled('walkover_winner_id') && !$request->filled('retired_registration_id') ? 'deleteScore' : 'saveScore', $draw);
      if ($request->user()->is_event_score_keeper($draw->event_id)) {
        $scheduledFixture = $draw->drawFixtures()->with('orderOfPlay')->findOrFail($fixture);
        $venueId = $scheduledFixture->orderOfPlay?->venue_id;
        if ($venueId === null && $request->boolean('clear_walkover')) {
            $venueId = app(\App\Services\Draw\WalkoverResultCorrection::class)->challengeDeclineBooking($draw, $scheduledFixture)['venue_id'] ?? null;
        }
        abort_unless($request->user()->canScoreVenue($draw->event_id, $venueId === null ? null : (int) $venueId), 403);
      }
      $data = $request->validate(['revision' => 'required|integer|min:0', 'sets' => ($request->filled('walkover_winner_id') ? 'sometimes' : 'present').'|nullable|array|min:1|max:5', 'walkover_winner_id' => 'nullable|integer|min:1',
            'deciding_point_winner_id' => 'nullable|integer|min:1', 'retired_registration_id' => 'nullable|integer|min:1', 'absence_scope' => 'sometimes|in:match,event', 'walkover_reason' => 'nullable|in:medical',
            'sets.*' => 'array|size:2', 'sets.*.*' => 'required|integer|min:0|max:'.\App\Domain\Draws\Services\ScoreValidationService::MAX_STORED_SCORE, 'reset_dependents' => 'sometimes|boolean', 'clear_walkover' => 'sometimes|boolean']);
        if ($request->boolean('clear_walkover')) {
            abort_if(($data['sets'] ?? null) !== null || $request->filled('walkover_winner_id') || $request->filled('retired_registration_id'), 422);
            app(\App\Services\Draw\WalkoverResultCorrection::class)->clear($draw, $fixture, $data['revision']);
            return response()->json($this->monrad->state($draw->fresh()));
        }
        $this->monrad->score($draw, $fixture, $data['sets'] ?? null, $data['revision'], $data['reset_dependents'] ?? false, $data['deciding_point_winner_id'] ?? null, $data['walkover_winner_id'] ?? null, $data['retired_registration_id'] ?? null, $data['absence_scope'] ?? 'match', $data['walkover_reason'] ?? null, array_key_exists('walkover_reason', $data));
        return response()->json($this->monrad->state($draw->fresh()));
    }

    public function reconcileWithdrawals(Request $request, Draw $draw)
    {
        $this->authorize('saveScore', $draw);
        $data = $request->validate(['revision' => 'required|integer|min:0']);
        $this->monrad->reconcileWithdrawals($draw, $data['revision']);
        return response()->json($this->monrad->state($draw->fresh()));
    }

    private function page(Draw $draw, bool $public)
    {
        $state = $this->monrad->state($draw);
        $workflow = $draw->settings?->workflow ?? 'custom_monrad';
        $label = DrawSetupController::OPTIONS[$workflow][0] ?? 'Custom Monrad';
        if ($public) {
            unset($state['draft']['placement_sources']);
            if (! ($state['draft']['show_seeds_publicly'] ?? false) && ! (auth()->user()?->hasAnyRole(['admin', 'super-user']) ?? false)) {
                unset($state['draft']['seeds']);
            }
            $draftPreview = ! $draw->published && (auth()->user()?->can('view', $draw) ?? false);
            $ids = $draw->flexibleMonrad->graph['players'];
            if (isset($state['draft']['seeds'])) {
                $state['draft']['seeds'] = array_intersect_key($state['draft']['seeds'], array_fill_keys($ids, true));
            }
            $state['players'] = $state['players']->whereIn('id', $ids)->values();
            unset($state['revision'], $state['reopen_blocker'], $state['reopen_has_schedule']);
            $fixtures = $draw->drawFixtures()->with('orderOfPlay.venue')->get();
            $workingSchedules = auth()->user()?->hasRole('super-user')
                ? $fixtures->mapWithKeys(function ($fixture) use ($draw) {
                    $slot = $fixture->orderOfPlay;
                    return $slot?->time && (int) $slot->draw_id === (int) $draw->id
                        ? [$fixture->id => ['schedule' => ['time' => $slot->time, 'court' => $slot->court, 'venue' => $slot->venue?->name],
                            'venue_id' => (int) $slot->venue_id]]
                        : [];
                }) : collect();
            if (! $draftPreview) app(\App\Services\Scheduling\SchedulePublicationService::class)->projectFixtures($fixtures);
            $fixtures = $fixtures->keyBy('id');
            foreach ($state['matches'] as &$match) {
                $schedule = $fixtures->get((int) $match['id'])?->orderOfPlay;
                if ($schedule?->time) {
                    $match['schedule'] = ['time' => $schedule->time, 'court' => $schedule->court,
                        'venue' => $schedule->venue?->name];
                } else {
                    $match['schedule_hidden'] = true;
                    unset($match['schedule']);
                }
            }
            unset($match);
            if (! $draw->oop_published) {
                foreach ($state['matches'] as &$match) unset($match['schedule']);
                unset($match);
            } elseif (! $draftPreview) {
                $visibleFixtureIds = app(PublicDrawScheduleVisibility::class)->visibleFixtureIds($draw);
                if ($visibleFixtureIds !== null) {
                    foreach ($state['matches'] as &$match) {
                        if (! $visibleFixtureIds->contains((int) $match['id'])) {
                            $match['schedule_hidden'] = true;
                            unset($match['schedule']);
                        }
                    }
                    unset($match);
                }
            }
            // Overlay working times only for super-admins, after the ordinary public projection.
            // Comparing with that projection also labels times hidden by public visibility rules.
            foreach ($state['matches'] as &$match) {
                $working = $workingSchedules->get((int) $match['id']);
                if ($working) {
                    $published = $match['schedule'] ?? null;
                    $publishedVenueId = (int) $fixtures->get((int) $match['id'])?->orderOfPlay?->venue_id;
                    $match['schedule'] = $working['schedule'];
                    $match['schedule_hidden'] = false;
                    if ($draftPreview || $published !== $working['schedule'] || $publishedVenueId !== $working['venue_id']) {
                        $match['schedule']['preview'] = true;
                    }
                }
            }
            unset($match);
        }
        if (! $public) $draw->loadMissing('event.draws', 'event.series', 'categoryEvent.category');
        if ($public) foreach ($state['matches'] as &$match) {
            unset($match['challenge_declined_players'], $match['challenge_decline_registration_ids'], $match['declined_registration_id']);
        }
        unset($match);
        return view($public ? 'backend.draw.flexible-monrad' : 'backend.draw.flexible-workspace', [
            'draw' => $draw,
            'title' => $draw->drawName.' — '.$label,
            'rankingReference' => $public ? null : $this->rankingReference($draw),
            'config' => [
            'drawId' => $draw->id,
            'workflow' => $workflow,
            'placement' => $public ? null : app(\App\Services\Draw\FlexibleMonradPlacement::class)->forDraw($draw, $state['players']),
            'refreshUrl' => route($public ? 'public.flexible-monrad.live' : 'flexible-monrad.live', $draw),
            'notes' => $draw->settings?->notes ?? [],
            'setupUrl' => $public ? null : route('draw.setup.show', $draw),
            'demo' => false, 'readOnly' => $public,
            'canChooseSeedDisplay' => ! $public || (auth()->user()?->hasAnyRole(['admin', 'super-user']) ?? false),
            'canPreviewSchedule' => $public && (auth()->user()?->hasRole('super-user') ?? false),
            'canEdit' => ! $public && auth()->user()->can('view', $draw),
            'canAddPlayer' => ! $public && (auth()->user()->hasRole('super-user') || auth()->user()->is_event_admin($draw->event_id)),
            'paidEntryRequired' => ! $public && $draw->event->isInterprovincialTrials(),
            'canScore' => ! $public && auth()->user()->can('saveScore', $draw),
            ...(!$public && auth()->user()->can('saveScore', $draw) ? [
                'medicalSupported' => app(\App\Services\Draw\MedicalWalkover::class)->supported($draw),
                'medicalWalkovers' => app(\App\Services\Draw\MedicalWalkover::class)->visibleFixtureIds($draw),
            ] : []),
            'canSwap' => ! $public && auth()->user()->can('replaceAlternate', $draw),
            'canPublish' => ! $public && auth()->user()->can('publish', $draw),
            'canConfigureSeedVisibility' => ! $public && auth()->user()->can('publish', $draw),
            'canPrepareWithdrawalRedraw' => ! $public && auth()->user()->can('prepareWithdrawalRedraw', $draw),
            'backUrl' => $public ? null : route('backend.draw.roundrobin.show', $draw),
            'publicUrl' => route('public.flexible-monrad.show', $draw),
            'urls' => $public ? [] : [
                'save' => route('flexible-monrad.save', $draw), 'generate' => route('flexible-monrad.generate', $draw),
                'swapPlayers' => route('flexible-monrad.players.swap', $draw),
                'searchPlayers' => route('flexible-monrad.players.search', $draw),
                'addPlayer' => route('flexible-monrad.players.add', $draw),
                'publish' => route('flexible-monrad.publish', $draw),
                'seedVisibility' => route('flexible-monrad.seed-visibility', $draw),
                'rollingChallenges' => route('flexible-monrad.rolling-challenges', $draw),
                'configureRollingChallenges' => route('flexible-monrad.rolling-challenges.configure', $draw),
                'reopen' => route('flexible-monrad.reopen', $draw),
                'prepareWithdrawalRedraw' => route('flexible-monrad.withdrawal-redraw', $draw),
                'withdrawals' => route('flexible-monrad.withdrawals', $draw),
                'score' => route('flexible-monrad.score', [$draw, '__FIXTURE__']),
            ], 'state' => $state,
        ]]);
    }

    private function rankingReference(Draw $draw): ?array
    {
        $series = $draw->event?->series;
        $category = $draw->categoryEvent?->category;

        if (! $series || ! $category) {
            return null;
        }

        $activeRun = SeriesRanking::query()
            ->where('series_id', $series->id)
            ->whereIn('status', [
                RankingStatus::Calculated->value,
                RankingStatus::Reviewed->value,
                RankingStatus::Published->value,
            ])
            ->whereNotNull('run_id')
            ->latest('updated_at')
            ->first(['run_id', 'status']);

        $rankingList = RankingList::query()
            ->where('series_id', $series->id)
            ->where(function ($query) use ($draw, $category) {
                $query->where('category_id', $category->id)
                    ->orWhereHas('rank_cats', fn ($rankCategories) => $rankCategories
                        ->where('category_event_id', $draw->category_event_id));
            })
            ->first();

        $rows = collect();
        if ($activeRun) {
            $rows = SeriesRanking::query()
                ->with('player:id,name,surname')
                ->where('series_id', $series->id)
                ->where('run_id', $activeRun->run_id)
                ->where(function ($query) use ($rankingList, $category) {
                    $query->where('category_id', $category->id);
                    if ($rankingList) {
                        $query->orWhere('ranking_list_id', $rankingList->id);
                    }
                })
                ->orderBy('rank_position')
                ->orderByDesc('total_points')
                ->get();
        }

        return [
            'series' => $series,
            'category' => $category,
            'status' => $activeRun?->status,
            'rows' => $rows,
            'url' => route('ranking.series.list', $series),
        ];
    }
}
