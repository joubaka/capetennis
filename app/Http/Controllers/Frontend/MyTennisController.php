<?php

namespace App\Http\Controllers\Frontend;

use App\Http\Controllers\Controller;
use App\Models\Player;
use App\Services\MyTennisService;
use App\Services\PlayerRelationshipAccess;
use Illuminate\Http\Request;

class MyTennisController extends Controller
{
    public function __construct(private readonly MyTennisService $myTennis)
    {
        $this->middleware('auth');
        $this->middleware(function (Request $request, \Closure $next) {
            return app(\App\Services\Performance\PlayerRatingReadScope::class)->run($request, fn () => $next($request));
        });
    }

    public function index(Request $request)
    {
        $user = $request->user();
        $explicitPlayerId = $request->integer('player') ?: null;
        $playerId = $explicitPlayerId;
        $remembered = $request->session()->get('my_tennis.selected_player');
        if (!$playerId && $remembered) {
            $rememberedPlayer = Player::find($remembered);
            if ($rememberedPlayer && app(PlayerRelationshipAccess::class)->related($user, $rememberedPlayer)) {
                $playerId = $rememberedPlayer->id;
            }
        }
        $tab = $request->query('tab');
        if ($tab === 'activity') $tab = 'matches'; // Retain schedule and entry bookmarks.
        if (!in_array($tab, ['overview', 'matches', 'profile', 'manage', 'rating', 'tournaments'], true)) {
            $tab = match (true) {
                $request->hasAny(['matches_page', 'entries_page']) => 'matches',
                $request->hasAny(['feature', 'preview_non_plus']) => 'rating',
                default => 'overview',
            };
        }
        // Overview summaries always refer to the first upcoming match and latest entry.
        // Legacy pagination continues to apply on Matches, never to these summaries.
        if ($tab === 'overview') {
            $request->query->remove('matches_page');
            $request->query->remove('entries_page');
        }
        $data = $this->myTennis->dashboard(
            $user,
            $playerId,
            includeActivity: in_array($tab, ['overview', 'matches'], true),
            selectUpcoming: false,
        );
        $data['workspaceTab'] = $tab;
        $data['nextMatch'] = $tab === 'overview' && $data['selectedPlayer']
            ? $data['upcomingMatches']->first()
            : null;
        if ($data['selectedPlayer'] && !$request->prefetch()) {
            $request->session()->put('my_tennis.selected_player', $data['selectedPlayer']->id);
        }
        // A super admin may preview another player's rating without granting ownership.
        if (!$data['selectedPlayer'] && $user->hasRole('super-user') && $explicitPlayerId) {
            $data['ratingPreviewPlayer'] = Player::findOrFail($explicitPlayerId);
        }
        $ratingPlayer = $data['ratingPreviewPlayer'] ?? $data['selectedPlayer'];
        $data['ratingPlayer'] = $ratingPlayer;
        $data['canPreviewNonPlus'] = $request->user()->hasRole('super-user');
        $data['previewNonPlus'] = $data['canPreviewNonPlus'] && $request->boolean('preview_non_plus');
        $data['canViewRating'] = !$data['previewNonPlus'] && $ratingPlayer && app(\App\Services\Performance\PlayerRatingAccess::class)->allows($request->user(), $ratingPlayer);
        if ($tab === 'tournaments' && $ratingPlayer) {
            return $data['canViewRating'] ? $this->pathway($request, $ratingPlayer) : $this->featurePreview($request, $ratingPlayer, 'pathway');
        }
        $data['overviewPathway'] = null;
        $data['ratingSnapshot'] = null;
        if ($ratingPlayer && $data['canViewRating']) {
            $filters = $tab === 'rating' ? $this->ratingFilters($request) : [];
            $history = app(\App\Services\Performance\PlayerRatingHistoryService::class)
                ->forPlayer($ratingPlayer, $filters, summaryOnly: $tab !== 'rating');
            $data['ratingSnapshot'] = \App\Services\Performance\PlayerRatingHistoryDisplay::snapshot($history);
            if ($tab === 'rating') {
                $data += $this->ratingViewData($request, $ratingPlayer, $history, $filters);
            }
        }
        $data['overviewRecord'] = null;
        $data['profileMatchProgress'] = null;
        if ($tab === 'overview' && $data['selectedPlayer'] && $data['canViewRating']) {
            $data['overviewRecord'] = app(\App\Services\Performance\PlayerPlusRecordService::class)->forPlayer(
                $data['selectedPlayer'], ['year' => now('Africa/Johannesburg')->format('Y'), 'record_month' => now('Africa/Johannesburg')->format('Y-m')],
                $user->hasRole('super-user'),
            );
        }
        return response()->view('frontend.my-tennis.index', $data)->header('Cache-Control', 'private, no-store');
    }

    public function featurePreview(Request $request, \App\Models\Player $player, string $feature)
    {
        abort_unless(in_array($feature, ['record', 'opponents', 'pathway', 'events', 'rating'], true), 404);
        abort_unless($request->user()->hasRole('super-user') || app(\App\Services\PlayerRelationshipAccess::class)->related($request->user(), $player), 403);

        // Marketing only: do not load private rating, match or pathway evidence.
        return response()->view('frontend.my-tennis.feature-preview-page', [
            'ratingPlayer' => $player, 'previewFeature' => $feature,
            'workspace' => app(\App\Services\PlayerWorkspaceContext::class)->forPlayer($request->user(), $player, []),
        ])->header('Cache-Control', 'private, no-store');
    }

    public function rating(Request $request, \App\Models\Player $player)
    {
        abort_unless(app(\App\Services\Performance\PlayerRatingAccess::class)->allows($request->user(), $player), 403);
        $filters = $this->ratingFilters($request);
        // Direct links and workspace navigation retain the complete authorized page.
        // Only the rating panel's own AJAX requests receive the small fragment.
        if (!$request->ajax() || $request->header('X-My-Tennis-Navigation') === '1') {
            $request->query->add(['player' => $player->id, 'tab' => 'rating']);
            return $this->index($request);
        }
        $history = app(\App\Services\Performance\PlayerRatingHistoryService::class)->forPlayer($player, $filters);
        return response()->view('frontend.my-tennis.rating', $this->ratingViewData($request, $player, $history, $filters))
            ->header('Cache-Control', 'private, no-store');
    }

    private function ratingFilters(Request $request): array
    {
        return $request->validate(['cohort' => 'nullable|string|max:255', 'month' => 'nullable|integer|min:0|max:11',
            'scope' => 'nullable|in:new,all', 'page' => 'nullable|integer|min:1|max:2500', 'scale' => 'nullable|in:focused,full',
            'rating_section' => 'nullable|in:history,method,overview',
            'rating_age' => 'nullable|in:u7,u8,u9,u10,u11,u12,u13,u18,other,unknown',
            'rating_gender' => 'nullable|in:boys,girls,unknown', 'rating_level' => 'nullable|in:red,orange,overall,standard',
            'rating_page' => 'nullable|integer|min:1|max:200', 'rating_per_page' => 'nullable|integer|in:25,50,100,500',
            'rating_hide_suggested' => 'nullable|boolean']);
    }

    private function ratingViewData(Request $request, Player $player, array $history, array $filters): array
    {
        return [
            'ratingPlayer' => $player,
            'ratingHistory' => $history,
            'matchProgress' => app(\App\Services\Performance\PlayerMatchProgress::class)->forPlayer($request->user(), $player),
            'ratingTopTen' => app(\App\Services\Performance\PlayerRatingTopTen::class)->build($request->user(), $player,
                array_map(fn ($value) => $value ?? '', array_intersect_key($filters, array_flip(['rating_age', 'rating_gender', 'rating_level', 'rating_page', 'rating_per_page', 'rating_hide_suggested'])))),
        ];
    }

    public function pathway(Request $request, \App\Models\Player $player)
    {
        abort_unless(app(\App\Services\Performance\PlayerRatingAccess::class)->allows($request->user(), $player), 403);
        $history = app(\App\Services\Performance\PlayerRatingHistoryService::class)->forPlayer($player);
        $pathway = app(\App\Services\Performance\PlayerPathwayService::class)->summary($player, $history);
        return response()->view('frontend.my-tennis.pathway-page', [
            'showPlusWelcome' => app(\App\Services\Performance\PlayerPlusEntitlement::class)->forPlayer($request->user(), $player),
            'workspace' => app(\App\Services\PlayerWorkspaceContext::class)->forPlayer($request->user(), $player, $history),
            'ratingPlayer' => $player,
            'pathway' => $pathway,
            'pathwayEvents' => app(\App\Services\Performance\PlayerPathwayEvents::class)->forPlayer($player, $pathway),
        ])->header('Cache-Control', 'private, no-store');
    }

    public function playingRecord(Request $request, \App\Models\Player $player, string $section = 'record')
    {
        abort_unless(app(\App\Services\Performance\PlayerRatingAccess::class)->allows($request->user(), $player), 403);
        $filters = $request->validate(['year' => 'nullable|integer|min:1900|max:2100', 'compare_first' => 'nullable|integer|min:1900|max:2100',
            'record_month' => 'nullable|date_format:Y-m',
            'compare_second' => 'nullable|integer|min:1900|max:2100', 'opponent' => 'nullable|integer|min:1',
            'page' => 'nullable|integer|min:1|max:2500', 'upcoming_page' => 'nullable|integer|min:1|max:2500', 'opponent_page' => 'nullable|integer|min:1|max:2500', 'meeting_page' => 'nullable|integer|min:1|max:2500']);
        $upcoming = $section === 'opponents' ? app(\App\Services\Performance\PlayerUpcomingMatchInsights::class)
            ->forPlayer($request->user(), $player, (int) ($filters['upcoming_page'] ?? 1)) : null;
        $record = app(\App\Services\Performance\PlayerPlusRecordService::class)->forPlayer($player, $filters, $request->user()->hasRole('super-user'));
        $liveResultsPrefetch = $section === 'record' && $request->prefetch();
        $liveResults = null;
        if ($section === 'record') {
            $liveResults = $liveResultsPrefetch ? collect()
                : app(\App\Services\Performance\PlayerLiveResults::class)->forPlayer($request->user(), $player);
        }
        $opponentIds = collect($record['results']['rows'] ?? [])->pluck('opponent_id')
            ->merge($this->liveOpponentIds($liveResults ?? collect()));
        if ($section === 'opponents') {
            $opponentIds = collect($record['opponents']['rows'] ?? [])->pluck('id')
                ->push($record['opponent']['id'] ?? null);
        }
        $pastRatings = $this->matchRatings($request, $player, $opponentIds);
        return response()->view('frontend.my-tennis.playing-record', ['recordPlayer' => $player, 'recordSection' => $section,
            'upcoming' => $upcoming, 'pastRatings' => $pastRatings, 'liveResults' => $liveResults,
            'liveResultsPrefetch' => $liveResultsPrefetch,
            'workspace' => app(\App\Services\PlayerWorkspaceContext::class)->forPlayer($request->user(), $player),
            'record' => $record])
            ->header('Cache-Control', 'private, no-store');
    }

    public function liveResults(Request $request, \App\Models\Player $player)
    {
        abort_unless(app(\App\Services\Performance\PlayerRatingAccess::class)->allows($request->user(), $player), 403);

        $liveResults = app(\App\Services\Performance\PlayerLiveResults::class)->forPlayer($request->user(), $player);
        return response()->view('frontend.my-tennis.record-live-results', [
            'recordPlayer' => $player,
            'liveResults' => $liveResults,
            'pastRatings' => $this->matchRatings($request, $player, $this->liveOpponentIds($liveResults)),
        ])->header('Cache-Control', 'private, no-store');
    }

    private function liveOpponentIds(\Illuminate\Support\Collection $results): \Illuminate\Support\Collection
    {
        return $results->flatMap(fn ($result) => collect($result['opponent_players'] ?? [])->pluck('player_id'));
    }

    private function matchRatings(Request $request, Player $player, \Illuminate\Support\Collection $ids): array
    {
        $opponentIds = $ids->filter()->unique()->values()->all();

        return $opponentIds ? app(\App\Services\Performance\PlayerRatingTopTen::class)
            ->forMatchPlayers($request->user(), $player, $opponentIds) : [];
    }

    public function pathwayInfo(Request $request, \App\Models\Player $player, string $stage)
    {
        abort_unless(app(\App\Services\Performance\PlayerRatingAccess::class)->allows($request->user(), $player), 403);
        abort_unless(in_array($stage, ['red', 'orange', 'wilson-b', 'wilson-a', 'tsa'], true), 404);
        $history = app(\App\Services\Performance\PlayerRatingHistoryService::class)->forPlayer($player);
        return response()->view('frontend.my-tennis.pathway-info', [
            'ratingPlayer' => $player, 'infoStage' => $stage,
            'pathway' => app(\App\Services\Performance\PlayerPathwayService::class)->summary($player, $history),
        ])->header('Cache-Control', 'private, no-store');
    }

    public function players(Request $request)
    {
        $page = $this->myTennis->playerPage($request->user(), $request->integer('page', 1));
        $linkedIds = $request->user()->players()->whereIn('players.id', collect($page->items())->pluck('id'))
            ->pluck('players.id')->map(fn ($id) => (int) $id)->all();

        return response()->json([
            'data' => collect($page->items())->map(fn ($player) => [
                'id' => $player->id,
                'name' => $player->full_name,
                'legacy' => (int) $player->userId === (int) $request->user()->id,
                'linked' => in_array((int) $player->id, $linkedIds, true),
            ])->values(),
            'meta' => [
                'current_page' => $page->currentPage(),
                'last_page' => $page->lastPage(),
                'total' => $page->total(),
            ],
        ]);
    }
}
