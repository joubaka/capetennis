<?php

namespace Tests\Feature;

use App\Models\{Player, User};
use App\Services\Performance\{PlayerAbilitySnapshotStore, PlayerPlusRecordService, PlayerRatingAccess, PlayerRatingHistoryService, PlayerRatingHistoryStore, PlayerSharedAbilityService};
use Illuminate\Http\Request;
use Mockery;
use Tests\TestCase;

class PlayerPlusRecordTest extends TestCase
{
    private function player(): Player
    {
        $player = new Player; $player->setRawAttributes(['id' => 42, 'name' => 'Example', 'surname' => 'Player']); return $player;
    }

    private function row(string $id = 'match:1', array $extra = []): array
    {
        return $extra + ['source_id' => $id, 'kind' => 'match', 'months' => 1, 'cohort' => 'overall', 'event_id' => 1,
            'event' => 'Example Open', 'date' => '2026-02-01', 'date_basis' => 'event start proxy', 'players' => [42, 43],
            'names' => ['Example Player', 'Example Opponent'], 'winner_side' => 1, 'score' => '6-3 6-4'];
    }

    private function record(array $rows, array $filters = [], bool $super = false): array
    {
        $history = Mockery::mock(PlayerRatingHistoryService::class);
        $history->shouldReceive('recordSource')->once()->andReturn(['reason' => null, 'as_of' => '2026-11-03', 'built_at' => '2026-11-03', 'evidence' => $rows]);
        return (new PlayerPlusRecordService($history))->forPlayer($this->player(), $filters, $super);
    }

    public function test_counts_are_deduplicated_scoped_and_exclude_finishes_future_and_restricted_sources(): void
    {
        $rows = [$this->row(), $this->row('match:1', ['cohort' => 'ball']),
            $this->row('match:2', ['players' => [43, 42], 'names' => ['Example Opponent', 'Example Player'], 'date' => '2026-03-01']),
            $this->row('match:3', ['players' => [44, 45]]), $this->row('finish:1', ['kind' => 'finish']),
            $this->row('match:4', ['date' => '2027-01-01']), $this->row('match:5', ['months' => 0]),
            $this->row('teamsheet:ts-challenge-1', ['event_id' => -1, 'event' => 'Restricted event'])];
        $record = $this->record($rows, ['opponent' => 43]);
        $this->assertSame(2, $record['played']); $this->assertSame(1, $record['wins']);
        $this->assertSame(1, $record['opponent_count']); $this->assertSame(2, $record['meetings']['total']);
        $this->assertSame('3-6 4-6', $record['results']['rows'][0]['score']);
        $this->assertStringNotContainsString('Restricted event', json_encode($record));
        $this->assertSame(3, $this->record($rows, [], true)['played']);
    }

    public function test_conflicting_duplicates_are_withheld_and_year_and_opponent_filters_cannot_expand_scope(): void
    {
        $record = $this->record([$this->row(), $this->row('match:1', ['winner_side' => 2]),
            $this->row('match:2', ['date' => '2025-01-01']), $this->row('match:3')], ['year' => 2025, 'opponent' => 999]);
        $this->assertSame(1, $record['played']); $this->assertSame('2025-01-01', $record['first']['date']);
        $this->assertNull($record['opponent']); $this->assertSame(0, $record['meetings']['total']);
        $this->assertCount(2, $record['seasons']);
    }

    public function test_results_and_opponents_are_paginated_and_unknown_year_is_empty(): void
    {
        $rows = []; for ($i = 1; $i <= 45; $i++) $rows[] = $this->row('match:'.$i, ['players' => [42, 100 + $i]]);
        $record = $this->record($rows, ['page' => 3, 'opponent_page' => 2]);
        $this->assertCount(5, $record['results']['rows']); $this->assertCount(20, $record['opponents']['rows']);
        $this->assertSame(45, $record['played']); $this->assertCount(5, $record['form']);
        $this->assertSame(0, $this->record($rows, ['year' => 2000])['played']);
    }

    public function test_monthly_counts_use_the_full_eligible_record_and_month_only_filters_the_register(): void
    {
        $rows = [];
        for ($i = 0; $i < 22; $i++) $rows[] = $this->row('match:'.$i);
        $rows[] = $rows[0];
        $rows[] = $this->row('match:loss', ['date' => '2026-03-01', 'winner_side' => 2]);
        $rows[] = $this->row('match:prior', ['date' => '2025-12-01']);
        $rows[] = $this->row('teamsheet:restricted');
        $rows[] = $this->row('match:future', ['date' => '2026-12-01']);
        $record = $this->record($rows, ['year' => '2026', 'record_month' => '2026-03']);

        $this->assertCount(12, $record['monthly']);
        $this->assertSame(['label' => 'Feb 2026', 'wins' => 22, 'losses' => 0], $record['monthly']['2026-02']);
        $this->assertSame(['label' => 'Mar 2026', 'wins' => 0, 'losses' => 1], $record['monthly']['2026-03']);
        $this->assertSame(23, $record['played']);
        $this->assertSame(1, $record['results']['total']);
        $this->assertSame('match:loss', $record['results']['rows'][0]['id']);
    }

    public function test_season_comparison_uses_two_distinct_years_independent_of_match_register_scope(): void
    {
        $rows = [$this->row('match:1', ['date' => '2025-01-01']),
            $this->row('match:2', ['date' => '2025-02-01', 'winner_side' => 2]),
            $this->row('match:3', ['date' => '2026-01-01', 'event_id' => 2]),
            $this->row('match:4', ['date' => '2026-02-01', 'players' => [42, 44], 'event_id' => 3])];
        $record = $this->record($rows, ['year' => 2025]); $comparison = $record['comparison'];
        $this->assertSame('2025', $comparison['first_year']); $this->assertSame('2026', $comparison['second_year']);
        $this->assertSame(2, $record['played']); $this->assertSame(100.0, $comparison['second']['rate']);
        $this->assertEquals(50, $comparison['delta']['rate']); $this->assertEquals(1, $comparison['delta']['events']);
        $this->assertEquals(1, $comparison['delta']['opponents']); $this->assertEquals(-1, $comparison['delta']['losses']);
        $this->assertSame('2025-01-01', $comparison['first']['from']);
        $this->assertSame('2026-02-01', $comparison['second']['through']);
    }

    public function test_percentage_point_delta_rounds_once_from_actual_outcomes(): void
    {
        $rows = [];
        for ($i = 0; $i < 3; $i++) $rows[] = $this->row('match:old'.$i, ['date' => '2025-01-01', 'winner_side' => $i === 0 ? 1 : 2]);
        for ($i = 0; $i < 7; $i++) $rows[] = $this->row('match:new'.$i, ['winner_side' => $i < 2 ? 1 : 2]);
        $record = $this->record($rows);
        $this->assertSame(-4.8, $record['comparison']['delta']['rate']);
        $this->assertSame(33.3, $record['comparison']['first']['rate']);
        $this->assertSame(28.6, $record['comparison']['second']['rate']);
    }

    public function test_missing_identical_and_empty_comparison_seasons_have_no_delta(): void
    {
        foreach ([[], ['compare_first' => 2026, 'compare_second' => 2026], ['compare_first' => 2025, 'compare_second' => 2026]] as $filters) {
            $comparison = $this->record([$this->row()], $filters)['comparison'];
            $this->assertNotNull($comparison['reason']); $this->assertNull($comparison['delta']);
        }
        $comparison = $this->record([])['comparison'];
        $this->assertNull($comparison['first']['rate']); $this->assertNull($comparison['delta']);
        $comparison = $this->record([$this->row(), $this->row('match:old', ['date' => '2025-01-01'])], ['compare_first' => null, 'compare_second' => 2026])['comparison'];
        $this->assertSame('', $comparison['first_year']); $this->assertNull($comparison['delta']);
    }

    public function test_opponent_trend_and_recent_meetings_respect_year_player_and_source_scope(): void
    {
        $rows = [$this->row('match:1', ['date' => '2025-01-01']), $this->row('match:2'),
            $this->row('match:3', ['winner_side' => 2]), $this->row('match:4', ['players' => [42, 44]]),
            $this->row('teamsheet:ts-challenge-1'), $this->row('match:5', ['players' => [45, 43]])];
        $record = $this->record($rows, ['opponent' => 43]);
        $this->assertCount(2, $record['opponent_trend']); $this->assertCount(3, $record['opponent_recent']);
        $this->assertSame(['2025', '2026'], array_column($record['opponent_trend'], 'year'));
        $this->assertSame(50.0, $record['opponent_trend'][1]['rate']);
        $filtered = $this->record($rows, ['year' => 2025, 'opponent' => 43]);
        $this->assertCount(1, $filtered['opponent_trend']); $this->assertCount(1, $filtered['opponent_recent']);
        $this->assertSame(1, $filtered['meetings']['total']);
    }

    public function test_controller_denies_access_before_reading_any_results(): void
    {
        $access = Mockery::mock(PlayerRatingAccess::class); $access->shouldReceive('allows')->once()->andReturn(false);
        $this->app->instance(PlayerRatingAccess::class, $access);
        $record = Mockery::mock(PlayerPlusRecordService::class); $record->shouldNotReceive('forPlayer');
        $this->app->instance(PlayerPlusRecordService::class, $record);
        $this->mock(\App\Services\Performance\PlayerUpcomingMatchInsights::class)->shouldNotReceive('forPlayer');
        $request = Request::create('/'); $request->setUserResolver(fn () => new User);
        $this->expectException(\Symfony\Component\HttpKernel\Exception\HttpException::class);
        app(\App\Http\Controllers\Frontend\MyTennisController::class)->playingRecord($request, $this->player());
    }

    public function test_canonical_access_requires_both_player_relationship_and_entitlement(): void
    {
        $user = Mockery::mock(User::class)->makePartial(); $user->id = 7;
        $user->shouldReceive('hasRole')->with('super-user')->andReturn(false);
        $user->shouldReceive('checkPermissionTo')->andReturn(false);
        $user->shouldReceive('players->whereKey->exists')->andReturn(false);
        $player = $this->player(); $player->userId = 7;
        \Illuminate\Support\Facades\Gate::define('player-premium-rating', fn () => false);
        $this->assertFalse((new PlayerRatingAccess)->allows($user, $player));
        \Illuminate\Support\Facades\Gate::define('player-premium-rating', fn () => true);
        $this->assertTrue((new PlayerRatingAccess)->allows($user, $player));
        $player->userId = 8;
        $this->assertFalse((new PlayerRatingAccess)->allows($user, $player));
    }

    public function test_authorized_controller_response_is_private_and_uses_only_selected_player(): void
    {
        $player = $this->player(); $user = Mockery::mock(User::class)->makePartial();
        $user->shouldReceive('hasRole')->with('super-user')->once()->andReturn(false);
        $access = Mockery::mock(PlayerRatingAccess::class); $access->shouldReceive('allows')->once()->with($user, $player)->andReturn(true);
        $this->app->instance(PlayerRatingAccess::class, $access);
        $service = Mockery::mock(PlayerPlusRecordService::class);
        $service->shouldReceive('forPlayer')->once()->with($player, ['year' => 2026], false)->andReturn($this->record([$this->row()]));
        $this->app->instance(PlayerPlusRecordService::class, $service);
        $this->mock(\App\Services\Performance\PlayerLiveResults::class)->shouldReceive('forPlayer')
            ->once()->with($user, $player)->andReturn(collect());
        $this->mock(\App\Services\PlayerWorkspaceContext::class)->shouldReceive('forPlayer')->once()->with($user, $player)->andReturn([]);
        $this->mock(\App\Services\Performance\PlayerRatingTopTen::class)->shouldReceive('forMatchPlayers')->once()
            ->with($user, $player, [43])->andReturn([43 => ['score' => 62.4]]);
        $path = storage_path('framework/testing/record-layout-'.bin2hex(random_bytes(5)));
        \Illuminate\Support\Facades\File::ensureDirectoryExists($path.'/layouts');
        file_put_contents($path.'/layouts/contentNavbarLayout.blade.php', '@yield("content")');
        app('view')->getFinder()->prependLocation($path);
        $request = Request::create('/my-tennis/players/42/record', 'GET', ['year' => 2026]); $request->setUserResolver(fn () => $user);
        try {
            $response = app(\App\Http\Controllers\Frontend\MyTennisController::class)->playingRecord($request, $player);
            $this->assertSame('no-store, private', $response->headers->get('Cache-Control'));
            $this->assertStringContainsString('Latest results', $response->getContent());
            $this->assertStringContainsString('CTR 62.4', $response->getContent());
        } finally { \Illuminate\Support\Facades\File::deleteDirectory($path); }
    }

    public function test_opponent_rating_lookup_uses_resolved_record_ids_instead_of_requested_id(): void
    {
        $player = $this->player();
        $user = Mockery::mock(User::class)->makePartial();
        $user->shouldReceive('hasRole')->with('super-user')->once()->andReturn(false);
        $this->mock(PlayerRatingAccess::class)->shouldReceive('allows')->once()->with($user, $player)->andReturn(true);
        $filters = ['opponent' => 999];
        $record = $this->record([$this->row()], $filters);
        $this->mock(PlayerPlusRecordService::class)->shouldReceive('forPlayer')->once()
            ->with($player, $filters, false)->andReturn($record);
        $this->mock(\App\Services\Performance\PlayerUpcomingMatchInsights::class)->shouldReceive('forPlayer')
            ->once()->with($user, $player, 1)->andReturn(['rows' => [], 'ratings' => [], 'page' => 1, 'pages' => 1]);
        $this->mock(\App\Services\PlayerWorkspaceContext::class)->shouldReceive('forPlayer')->once()->with($user, $player)->andReturn([]);
        $this->mock(\App\Services\Performance\PlayerRatingTopTen::class)->shouldReceive('forMatchPlayers')->once()
            ->with($user, $player, [43])->andReturn([43 => ['score' => 71.4]]);

        $path = storage_path('framework/testing/record-layout-'.bin2hex(random_bytes(5)));
        \Illuminate\Support\Facades\File::ensureDirectoryExists($path.'/layouts');
        file_put_contents($path.'/layouts/contentNavbarLayout.blade.php', '@yield("content")');
        app('view')->getFinder()->prependLocation($path);
        $request = Request::create('/my-tennis/players/42/record/opponents', 'GET', $filters);
        $request->setUserResolver(fn () => $user);
        try {
            $response = app(\App\Http\Controllers\Frontend\MyTennisController::class)->playingRecord($request, $player, 'opponents');
            $this->assertNull($response->original->getData()['record']['opponent']);
            $this->assertSame([43 => ['score' => 71.4]], $response->original->getData()['pastRatings']);
        } finally { \Illuminate\Support\Facades\File::deleteDirectory($path); }
    }

    public function test_stale_teamsheet_context_is_withheld_before_any_record_projection(): void
    {
        $ability = Mockery::mock(PlayerSharedAbilityService::class); $ability->shouldNotReceive('fingerprint');
        $store = Mockery::mock(PlayerRatingHistoryStore::class);
        $store->shouldReceive('read')->once()->andReturn(['publication_manifest' => ['teamsheet_context' => ['version' => 'old']]]);
        $teamsheet = Mockery::mock(\App\Services\Performance\TeamSheetTennisEvidence::class);
        $teamsheet->shouldReceive('published')->once()->andReturn(false);
        $this->app->instance(\App\Services\Performance\TeamSheetTennisEvidence::class, $teamsheet);
        $this->assertArrayNotHasKey('evidence', (new PlayerRatingHistoryService($ability, $store))->recordSource());
    }

    public function test_changed_publication_withholds_saved_evidence_and_missing_build_is_safe(): void
    {
        $ability = Mockery::mock(PlayerSharedAbilityService::class); $ability->shouldReceive('fingerprint')->once()->andReturn('changed');
        $store = Mockery::mock(PlayerRatingHistoryStore::class); $store->shouldReceive('read')->once()->andReturn(['source_fingerprint' => 'old', 'publication_manifest' => ['events' => []]]);
        $snapshots = Mockery::mock(PlayerAbilitySnapshotStore::class); $snapshots->shouldReceive('published')->once()->andReturn(false);
        $this->app->instance(PlayerAbilitySnapshotStore::class, $snapshots);
        $this->assertArrayNotHasKey('evidence', (new PlayerRatingHistoryService($ability, $store))->recordSource());
        $store = Mockery::mock(PlayerRatingHistoryStore::class); $store->shouldReceive('readForPlayer')->once()->andReturn(null);
        $result = (new PlayerPlusRecordService(new PlayerRatingHistoryService($ability, $store)))->forPlayer($this->player());
        $this->assertNotNull($result['reason']); $this->assertSame(0, $result['played']);
    }

    private function renderResultsOverview(array $record, array $live = [], string $section = 'record'): string
    {
        $template = preg_replace('/@extends\([^\n]+\)\r?\n/', '', file_get_contents(resource_path('views/frontend/my-tennis/playing-record.blade.php')));
        return \Illuminate\Support\Facades\Blade::render($template.'@yield("content")', [
            'recordPlayer' => $this->player(), 'recordSection' => $section, 'record' => $record,
            'liveResults' => collect($live), 'pastRatings' => [], 'workspace' => ['canViewRating' => true],
        ]);
    }

    public function test_results_overview_precedes_recent_and_history_and_keeps_saved_scope_and_month_links(): void
    {
        $this->app->instance('request', Request::create('/my-tennis/players/42/record', 'GET', ['year' => 2026, 'record_month' => '2026-02', 'compare_first' => 2025, 'compare_second' => 2026]));
        $rows = [];
        for ($i = 0; $i < 124; $i++) $rows[] = $this->row('match:'.$i, [
            'date' => '2026-'.str_pad((string) (1 + $i % 11), 2, '0', STR_PAD_LEFT).'-01',
            'event_id' => 1 + $i % 6, 'players' => [42, 43 + $i % 20],
            'winner_side' => $i % 4 === 0 ? 2 : 1,
        ]);
        $rows[] = $this->row('match:old', ['date' => '2025-02-01']);
        $record = $this->record($rows, ['year' => 2026, 'record_month' => '2026-02', 'compare_first' => 2025, 'compare_second' => 2026]);
        $record['stale'] = true;
        $live = [];
        for ($i = 0; $i < 6; $i++) $live[] = ['recorded_at' => '2026-11-14 10:00:00', 'opponents' => 'Recent Opponent '.$i,
            'opponent_players' => [], 'event' => 'Recent Event '.$i, 'draw' => 'Singles', 'url' => '/events/'.(100 + $i), 'outcome' => $i % 2 ? 'Loss' : 'Win', 'score' => '6-3 6-4'];
        $html = $this->renderResultsOverview($record, $live);
        $dom = new \DOMDocument; @$dom->loadHTML($html); $xp = new \DOMXPath($dom);
        foreach (['played' => '124', 'wins' => '93', 'losses' => '31', 'rate' => '75%'] as $key => $expected) {
            $this->assertSame($expected, trim($xp->evaluate('string(//*[@data-results-stat="'.$key.'"])')));
        }
        $this->assertLessThan(strpos($html, 'data-my-tennis-live-results='), strpos($html, 'data-results-overview'));
        $this->assertLessThan(strpos($html, 'id="match-results"'), strpos($html, 'data-my-tennis-live-results='));
        $this->assertSame(1, substr_count($html, 'data-match-activity'));
        $this->assertSame(5, $xp->query('//*[@data-results-form]/*[@data-result]')->length);
        $this->assertSame(12, $xp->query('//*[@data-match-activity]//ul/li')->length);
        $this->assertSame(3, $xp->query('//*[@data-my-tennis-live-results]/*[@data-recent-results-row]')->length);
        $this->assertSame(3, $xp->query('//details[@data-recent-results-more]/*[@data-recent-results-row]')->length);
        $this->assertSame(0, $xp->query('//details[@data-recent-results-more][@open]')->length);
        $this->assertStringContainsString('Show all recent results', $html);
        $this->assertStringContainsString('Update pending', $html);
        $this->assertStringContainsString('Wins and losses · 2026', $html);
        $this->assertStringContainsString('compare_first=2025', $html);
        $this->assertStringContainsString('record_month=2026-02', $html);
        $this->assertStringContainsString('Match list filtered to February 2026', $html);
        $this->assertStringContainsString('Season totals are unchanged.', $html);
        $this->assertStringContainsString('data-results-retry', $html);
        $this->assertStringContainsString('Monthly counts and match links', $html);
        $this->assertStringContainsString('separate from your saved season totals', $html);
        if (getenv('CT_RESULTS_QA_HTML') === '1') {
            $this->writeResultsArtifact('results-overview-qa.html', $html);
            $this->app->instance('request', Request::create('/my-tennis/players/42/record'));
            $all = $this->record($rows);
            $this->writeResultsArtifact('results-overview-all-qa.html', $this->renderResultsOverview($all, $live));
            $this->app->instance('request', Request::create('/my-tennis/players/42/record', 'GET', ['year' => 2026]));
            $extremeRows = array_map(fn ($row) => array_replace($row, ['winner_side' => 1]), $rows);
            $this->writeResultsArtifact('results-overview-extreme-qa.html', $this->renderResultsOverview($this->record($extremeRows, ['year' => 2026]), $live));
        }
    }

    public function test_results_overview_distinguishes_zero_matches_unavailable_record_and_opponents_without_fake_totals(): void
    {
        $record = $this->record([], ['year' => 2026]);
        $zero = $this->renderResultsOverview($record);
        $this->assertStringContainsString('data-results-stat="played">0</dd>', $zero);
        $this->assertStringContainsString('value="2026" selected>2026 · no saved results', $zero);
        $this->assertStringContainsString('data-results-stat="rate">—</dd>', $zero);
        $this->assertStringContainsString('No saved match activity in this chart’s time window.', $zero);
        $this->assertStringNotContainsString('data-recent-results-more', $zero);
        $record['reason'] = 'Saved match record unavailable.';
        $unavailable = $this->renderResultsOverview($record);
        $this->assertStringContainsString('Saved match record unavailable.', $unavailable);
        $this->assertStringNotContainsString('data-results-stat=', $unavailable);
        $opponents = $this->renderResultsOverview($record, [], 'opponents');
        $this->assertStringNotContainsString('data-results-overview', $opponents);
        $this->assertStringNotContainsString('data-my-tennis-live-results=', $opponents);
        if (getenv('CT_RESULTS_QA_HTML') === '1') {
            $this->writeResultsArtifact('results-overview-zero-qa.html', $zero);
            $this->writeResultsArtifact('results-overview-unavailable-qa.html', $unavailable);
        }
    }

    private function writeResultsArtifact(string $name, string $body): void
    {
        \Illuminate\Support\Facades\File::ensureDirectoryExists(storage_path('framework/testing'));
        $head = '<!DOCTYPE html><html lang="en" class="light-style"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>Results overview · fictional QA</title>';
        foreach (['assets/vendor/css/rtl/core.css', 'assets/vendor/css/rtl/theme-default.css', 'assets/css/demo.css', 'assets/css/my-tennis-profile.css', 'assets/css/player-workspace.css'] as $css) {
            if (is_file(public_path($css))) $head .= '<link rel="stylesheet" href="/'.$css.'">';
        }
        file_put_contents(storage_path('framework/testing/'.$name), $head.'</head><body style="background:#f4f6fa">'.$body.'</body></html>');
    }

    public function test_blade_sections_render_escaped_results_and_do_not_link_private_opponent_profiles(): void
    {
        // Render content against an isolated layout: no shared navbar/database side effects.
        $compiler = app('blade.compiler');
        $template = file_get_contents(resource_path('views/frontend/my-tennis/playing-record.blade.php'));
        $template = preg_replace('/@extends\([^\n]+\)\r?\n/', '', $template);
        $record = $this->record([$this->row('match:1', ['names' => ['Example Player', '<script>unsafe</script>']])], ['opponent' => 43]);
        foreach (['record', 'opponents'] as $section) {
            $html = \Illuminate\Support\Facades\Blade::render($template.'@yield("content")', ['recordPlayer' => $this->player(), 'recordSection' => $section, 'record' => $record]);
            $this->assertStringContainsString('&lt;script&gt;unsafe&lt;/script&gt;', $html);
            $this->assertStringNotContainsString('<script>unsafe</script>', $html);
            $this->assertStringContainsString('Estimated date', $html);
            $this->assertStringContainsString('Some matches may be missing', $html);
            $this->assertStringContainsString('name="opponent" value="43"', $html);
            if ($section === 'opponents') {
                $this->assertStringContainsString('Across seasons', $html);
                $this->assertStringContainsString('Estimated match dates use the event start date.', $html);
            } else {
                $this->assertStringContainsString('Compare seasons', $html);
                $this->assertLessThan(strpos($html, 'id="season-compare-heading"'), strpos($html, 'class="record-row"'));
                $this->assertStringContainsString('Win-rate change is shown in percentage points (pp).', $html);
            }
        }
        foreach (['playing-record', 'record-matches', 'record-pagination', 'record-comparison', 'record-opponent-trend', 'index'] as $view) {
            $this->assertNotEmpty(token_get_all($compiler->compileString(file_get_contents(resource_path('views/frontend/my-tennis/'.$view.'.blade.php'))), TOKEN_PARSE));
        }
    }

    public function test_selected_matchup_is_before_the_list_with_one_match_register_and_anchored_navigation(): void
    {
        $rows = [];
        for ($i = 1; $i <= 25; $i++) $rows[] = $this->row('match:'.$i);
        $this->app->instance('request', Request::create('/my-tennis/players/42/record/opponents', 'GET', [
            'year' => 2026, 'opponent' => 43, 'opponent_page' => 2, 'compare_first' => 2025, 'compare_second' => 2026]));
        $record = $this->record($rows, ['year' => 2026, 'opponent' => 43]);
        $template = preg_replace('/@extends\([^\n]+\)\r?\n/', '', file_get_contents(resource_path('views/frontend/my-tennis/playing-record.blade.php')));
        $html = \Illuminate\Support\Facades\Blade::render($template.'@yield("content")', ['recordPlayer' => $this->player(), 'recordSection' => 'opponents', 'record' => $record]);
        $this->assertMatchesRegularExpression('/id="matchup-heading"[^>]*>.*Example Player.*<span>vs<\/span>.*Example Opponent.*<\/h2>/sU', $html);
        $this->assertLessThan(strpos($html, 'class="record-opponent text-decoration-none"'), strpos($html, 'id="opponent-meetings"'));
        $this->assertStringNotContainsString('Recent meetings in this selection', $html);
        $this->assertSame(20, substr_count($html, 'class="record-row"'));
        $this->assertStringContainsString('aria-label="View matchup: Example Player vs Example Opponent"', $html);
        $this->assertStringContainsString('meeting_page=2#opponent-meetings', $html);
        $this->assertStringContainsString('opponent_page=2', $html);
        $this->assertStringContainsString('compare_first=2025', $html);
        $this->assertStringContainsString('year=2026', $html);
    }

    public function test_past_opponents_render_only_available_badges_with_distinct_rating_scales(): void
    {
        $record = $this->record([$this->row(), $this->row('match:2', [
            'players' => [42, 44], 'names' => ['Example Player', 'Unrated Opponent'],
        ])], ['opponent' => 43]);
        $template = preg_replace('/@extends\([^\n]+\)\r?\n/', '', file_get_contents(resource_path('views/frontend/my-tennis/playing-record.blade.php')));
        $html = \Illuminate\Support\Facades\Blade::render($template.'@yield("content")', [
            'recordPlayer' => $this->player(), 'recordSection' => 'opponents', 'record' => $record,
            'workspace' => ['canViewRating' => true, 'snapshot' => [
                'stage' => 'standard', 'label' => 'Green/Yellow ball', 'points' => [['score' => 87.6, 'date' => '2026-11-03']],
            ]],
            'pastRatings' => [43 => ['score' => 71.4]],
        ]);

        $this->assertMatchesRegularExpression('/id="matchup-heading"[^>]*>(?:(?!<\/h2>).)*aria-label="Suggested CTR 87.6 · Green\/Yellow ball"/s', $html);
        $this->assertSame(3, substr_count($html, 'aria-label="Suggested CTR 71.4 · CTR · Green/Yellow · all ages"'));
        $this->assertStringContainsString('aria-label="View matchup: Example Player vs Example Opponent, CTR 71.4"', $html);
        $this->assertStringNotContainsString('all ball levels', $html);
        $this->assertMatchesRegularExpression('/<strong>Unrated Opponent<\/strong>\s*<\/span>/', $html);
    }

    public function test_upcoming_matches_precede_unavailable_history_and_names_open_comparison_details(): void
    {
        $record = $this->record([]); $record['reason'] = 'History unavailable';
        $upcoming = ['rows' => [['date' => '2026-11-05 09:00:00', 'event' => 'Upcoming Open', 'draw' => 'Singles',
            'venue' => 'Example courts', 'court' => '2', 'team' => null,
            'opponents' => [['id' => 43, 'name' => '<script>Opponent</script>']], 'url' => '/published-draw']],
            'ratings' => [43 => ['score' => 75.0, 'stage' => 'standard', 'confidence_label' => 'Medium']],
            'total' => 1, 'page' => 1, 'pages' => 1];
        $template = preg_replace('/@extends\([^\n]+\)\r?\n/', '', file_get_contents(resource_path('views/frontend/my-tennis/playing-record.blade.php')));
        $html = \Illuminate\Support\Facades\Blade::render($template.'@yield("content")', ['recordPlayer' => $this->player(), 'recordSection' => 'opponents', 'record' => $record, 'upcoming' => $upcoming]);
        $this->assertLessThan(strpos($html, 'History unavailable'), strpos($html, 'id="upcoming-heading"'));
        $this->assertStringContainsString('<details', $html);
        $this->assertStringContainsString('CTR 75.0 · Green/Yellow ball', $html);
        $this->assertStringContainsString('Medium confidence', $html);
        $this->assertStringNotContainsString('Overall CTR', $html);
        $this->assertStringContainsString('Court 2', $html);
        $this->assertStringContainsString('href="/published-draw" class="record-fixture-link">View draw', $html);
        $this->assertStringContainsString('&lt;script&gt;Opponent&lt;/script&gt;', $html);
        $this->assertStringNotContainsString('<script>Opponent</script>', $html);
        $this->assertStringContainsString('opponent=43#opponent-meetings', $html);
    }

    public function test_upcoming_match_displays_the_profile_ball_badge_and_available_opponent_badge(): void
    {
        $upcoming = ['rows' => [['date' => '2026-11-05 09:00:00', 'event' => 'Upcoming Open', 'draw' => 'Singles',
            'venue' => 'Example courts', 'court' => '2', 'team' => null,
            'opponents' => [['id' => 43, 'name' => 'Opponent']], 'url' => '/published-draw']],
            'ratings' => [], 'total' => 1, 'page' => 1, 'pages' => 1];
        $data = [
            'recordPlayer' => $this->player(), 'record' => $this->record([]), 'upcoming' => $upcoming,
            'workspace' => ['canViewRating' => true, 'snapshot' => [
                'stage' => 'standard', 'label' => 'Green/Yellow ball', 'points' => [['score' => 87.6]],
            ]],
        ];
        $template = file_get_contents(resource_path('views/frontend/my-tennis/record-upcoming.blade.php'));
        $html = \Illuminate\Support\Facades\Blade::render($template, $data);
        $this->assertStringContainsString('CTR 87.6 · Green/Yellow ball', $html);
        $this->assertStringContainsString('Ball rating unavailable', $html);
        $this->assertStringNotContainsString('Overall CTR', $html);

        $data['upcoming']['ratings'][43] = ['score' => 75.0, 'stage' => 'orange', 'confidence_label' => 'Medium'];
        $html = \Illuminate\Support\Facades\Blade::render($template, $data);
        $this->assertStringContainsString('CTR 75.0 · Orange ball', $html);
        $this->assertStringNotContainsString('Ball rating unavailable', $html);

        $data['workspace']['canViewRating'] = false;
        $html = \Illuminate\Support\Facades\Blade::render($template, $data);
        $this->assertStringNotContainsString('87.6', $html);
    }
}
