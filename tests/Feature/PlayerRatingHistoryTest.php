<?php

namespace Tests\Feature;

use App\Models\{Player, User};
use App\Services\Performance\{PlayerRatingAccess, PlayerRatingHistoryService, PlayerRatingHistoryStore, PlayerSharedAbilityService};
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Mockery;
use Tests\TestCase;

class PlayerRatingHistoryTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        // Command-status regressions must not touch the application's host-local leases/markers.
        config(['cache.stores.file' => ['driver' => 'array']]);
    }

    protected function tearDown(): void
    {
        CarbonImmutable::setTestNow();
        parent::tearDown();
    }

    public function test_durable_store_roundtrip_retains_last_good_on_source_or_policy_mismatch(): void
    {
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-10-29', 'Africa/Johannesburg'));
        $path = storage_path('framework/testing/rating-history-'.bin2hex(random_bytes(8)).'.json');
        $store = new class($path) extends PlayerRatingHistoryStore {
            public function __construct(private string $testPath) {}
            public function path(): string { return $this->testPath; }
        };
        $months = [];
        for ($offset = 11; $offset >= 0; $offset--) {
            $date = $offset ? CarbonImmutable::today()->startOfMonth()->subMonths($offset)->endOfMonth() : CarbonImmutable::today();
            $months[] = ['date' => $date->toDateString(), 'cohorts' => []];
        }
        $saved = ['months' => $months, 'evidence' => [], 'as_of' => '2026-10-29', 'built_at' => '2026-10-29T03:00:00+02:00',
            'source_fingerprint' => str_repeat('a', 64), 'policy_hash' => $store->policyHash(), 'version' => PlayerRatingHistoryStore::VERSION];
        try {
            $this->assertNull($store->read());
            $this->assertSame(strlen(app(\App\Services\Performance\PlayerRatingHistoryStorageCodec::class)->encode($saved)), $store->checkReplacement($saved, str_repeat('a', 64)));
            $this->assertFileDoesNotExist($path);
            $store->replace($saved, str_repeat('a', 64));
            $this->assertSame($saved, $store->read());
            $original = file_get_contents($path);
            $store->checkReplacement($saved, str_repeat('a', 64));
            $this->assertSame($original, file_get_contents($path));
            foreach ([[$saved, str_repeat('b', 64)], [array_replace($saved, ['policy_hash' => 'old']), str_repeat('a', 64)],
                [array_replace($saved, ['oversize_test_payload' => str_repeat('x', PlayerRatingHistoryStore::MAX_BYTES)]), str_repeat('a', 64)],
                [array_replace($saved, ['evidence' => [['kind' => 'match', 'months' => 4096]]]), str_repeat('a', 64)]] as [$invalid, $fingerprint]) {
                try { $store->checkReplacement($invalid, $fingerprint); $this->fail('Invalid prospective history passed validation'); }
                catch (\RuntimeException) { $this->assertSame($original, file_get_contents($path)); }
                try { $store->replace($invalid, $fingerprint); $this->fail('Invalid history replaced last good data'); }
                catch (\RuntimeException) { $this->assertSame($saved, $store->read()); }
            }
        } finally { \Illuminate\Support\Facades\File::delete($path); }
    }

    public function test_nightly_pipeline_schedule_uses_0302_sast_background_and_overlap_protection(): void
    {
        $events = collect(app(\Illuminate\Console\Scheduling\Schedule::class)->events())
            ->filter(fn ($event) => str_contains($event->command ?? '', 'player-plus:refresh-derived --scheduled'));
        $this->assertCount(1, $events);
        $event = $events->first();
        $this->assertSame('2 3 * * *', $event->expression);
        $this->assertSame('Africa/Johannesburg', $event->timezone);
        $this->assertTrue($event->withoutOverlapping);
        $this->assertTrue($event->runInBackground);
    }

    public function test_background_calculates_twelve_month_cutoffs_and_page_only_reads_saved_results(): void
    {
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-10-29', 'Africa/Johannesburg'));
        Cache::store('array')->flush();
        $ability = Mockery::mock(PlayerSharedAbilityService::class);
        $ability->shouldReceive('fingerprint')->times(3)->andReturn(str_repeat('a', 64));
        $dates = [];
        $ability->shouldReceive('historySnapshot')->times(12)->andReturnUsing(function ($date, &$sources) use (&$dates) {
            $this->assertSame(count($dates), count($sources));
            $sources[] = ['matches' => [], 'ordinal' => []];
            $dates[] = $date->toDateString();
            return ['reason' => null, 'cohorts' => [\App\Services\Performance\AllAgeRatingModel::COHORT => [
                'ratings' => [42 => ['score' => count($dates) === 1 ? null : 50 + count($dates), 'component' => 'a']],
                'components' => ['a' => ['members' => [42, 43], 'converged' => true]],
            ]]];
        });
        $ability->shouldNotReceive('calculateSnapshot');
        $player = new Player; $player->id = 42;
        $store = Mockery::mock(PlayerRatingHistoryStore::class);
        $store->shouldReceive('policyHash')->once()->andReturn('policy');
        $service = new PlayerRatingHistoryService($ability, $store);
        $saved = $service->calculate(CarbonImmutable::today('Africa/Johannesburg'));
        $store->shouldReceive('readForPlayer')->once()->andReturn($saved);
        $history = $service->forPlayer($player);
        $this->assertCount(11, $history['series'][\App\Services\Performance\AllAgeRatingModel::COHORT]);
        $this->assertSame('2025-11-30', $dates[0]);
        $this->assertSame('2026-10-29', $dates[11]);
        $this->assertSame('2026-10-29', $history['series'][\App\Services\Performance\AllAgeRatingModel::COHORT][10]['date']);
        $this->assertSame(62, $history['series'][\App\Services\Performance\AllAgeRatingModel::COHORT][10]['score']);
    }

    public function test_monthly_materialization_keeps_only_consumed_projections_without_dropping_source_context(): void
    {
        $graph = ['ratings' => [42 => ['score' => 61.5, 'component' => 'a']],
            'components' => ['a' => ['members' => [42, 43], 'converged' => true]], 'history_evidence' => ['matches' => [], 'fields' => []]];
        $legacy = array_replace_recursive($graph, ['components' => ['a' => ['converged' => false]]]);
        $ability = Mockery::mock(PlayerSharedAbilityService::class);
        $ability->shouldReceive('fingerprint')->twice()->andReturn(str_repeat('a', 64));
        $ability->shouldReceive('historySnapshot')->times(12)->andReturn([
            'reason' => null, 'cohorts' => ['unused legacy age group' => $legacy],
            'all_age' => $graph, 'ball_ratings' => array_fill_keys(array_keys(\App\Services\Performance\BallRatingModel::COHORTS), $graph),
            'source_events' => [99], 'source_matches' => ['match:9'],
        ]);
        $snapshotStore = Mockery::mock(\App\Services\Performance\PlayerAbilitySnapshotStore::class);
        $snapshotStore->shouldReceive('manifest')->once()->withArgs(fn ($context) => $context === [
            'source_events' => [99], 'source_matches' => ['match:9'], 'all_age' => [],
        ])->andReturn(['retained_source_context' => true]);
        $this->app->instance(\App\Services\Performance\PlayerAbilitySnapshotStore::class, $snapshotStore);
        $store = Mockery::mock(PlayerRatingHistoryStore::class);
        $store->shouldReceive('policyHash')->once()->andReturn('policy');
        $saved = (new PlayerRatingHistoryService($ability, $store))->calculate(CarbonImmutable::parse('2026-11-01'));
        $this->assertCount(12, $saved['months']);
        foreach ($saved['months'] as $month) {
            $this->assertSame([\App\Services\Performance\AllAgeRatingModel::COHORT, ...array_values(\App\Services\Performance\BallRatingModel::COHORTS)], array_keys($month['cohorts']));
            foreach ($month['cohorts'] as $players) $this->assertSame(61.5, $players[42]['score']);
        }
        $this->assertSame(['retained_source_context' => true], $saved['publication_manifest']);
        $this->assertStringNotContainsString('unused legacy age group', json_encode($saved, JSON_THROW_ON_ERROR));
    }

    public function test_source_change_withholds_entire_history(): void
    {
        Cache::store('array')->flush();
        $ability = Mockery::mock(PlayerSharedAbilityService::class);
        $ability->shouldReceive('fingerprint')->once()->andReturn('after');
        $ability->shouldNotReceive('historySnapshot', 'validationSnapshot', 'calculateSnapshot');
        $store = Mockery::mock(PlayerRatingHistoryStore::class);
        $store->shouldReceive('readForPlayer')->once()->andReturn(['source_fingerprint' => 'before']);
        $history = (new PlayerRatingHistoryService($ability, $store))->forPlayer(new Player);
        $this->assertSame([], $history['series']);
        $this->assertStringContainsString('changed', $history['reason']);
    }

    public function test_missing_saved_history_never_calculates_or_requests_refresh(): void
    {
        $ability = Mockery::mock(PlayerSharedAbilityService::class);
        $ability->shouldNotReceive('fingerprint', 'historySnapshot', 'validationSnapshot', 'calculateSnapshot');
        $store = Mockery::mock(PlayerRatingHistoryStore::class);
        $store->shouldReceive('readForPlayer')->once()->andReturn(null);
        $history = (new PlayerRatingHistoryService($ability, $store))->forPlayer(new Player);
        $this->assertSame([], $history['series']);
        $this->assertStringContainsString('03:02 SAST', $history['reason']);
    }

    public function test_failed_background_calculation_does_not_replace_saved_history(): void
    {
        $history = Mockery::mock(PlayerRatingHistoryService::class);
        $history->shouldReceive('calculate')->once()->andThrow(new \RuntimeException('Withheld test calculation'));
        $this->app->instance(PlayerRatingHistoryService::class, $history);
        $store = Mockery::mock(PlayerRatingHistoryStore::class);
        $store->shouldNotReceive('replace');
        $this->app->instance(PlayerRatingHistoryStore::class, $store);
        $consistent = Mockery::mock(\App\Services\Performance\PlayerAbilityConsistentRead::class);
        $consistent->shouldReceive('run')->once()->andReturnUsing(fn ($read) => $read());
        $this->app->instance(\App\Services\Performance\PlayerAbilityConsistentRead::class, $consistent);
        $this->artisan('player-rating-history:refresh')->expectsOutput('Rating history refresh failed. The last successful build was retained.')->assertFailed();
    }

    public function test_super_admin_can_view_unlinked_player_without_feature_or_membership_lookup(): void
    {
        $user = Mockery::mock(User::class)->makePartial();
        $user->shouldReceive('hasRole')->with('super-user')->once()->andReturn(true);
        $user->shouldNotReceive('players');
        $this->assertTrue((new PlayerRatingAccess)->allows($user, new Player));
    }

    public function test_enabling_feature_does_not_grant_access_without_premium_and_cannot_bypass_player_link(): void
    {
        config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:']);
        \Illuminate\Support\Facades\DB::purge('sqlite');
        \Illuminate\Support\Facades\Schema::create('site_settings', function ($table) {
            $table->id(); $table->string('key'); $table->string('value'); $table->string('group')->nullable(); $table->timestamps();
        });
        \App\Models\SiteSetting::set(PlayerRatingAccess::SETTING, '1');
        $user = Mockery::mock(User::class)->makePartial();
        $user->id = 7;
        $user->shouldReceive('hasRole')->with('super-user')->andReturn(false);
        $user->shouldReceive('checkPermissionTo')->andReturn(false);
        $player = new Player; $player->id = 42; $player->userId = 7;
        $this->assertFalse((new PlayerRatingAccess)->allows($user, $player));
        \Illuminate\Support\Facades\Gate::define('player-premium-rating', fn () => true);
        $this->assertTrue((new PlayerRatingAccess)->allows($user, $player));
        $player->userId = 8;
        $user->shouldReceive('players->whereKey->exists')->andReturn(false);
        $this->assertFalse((new PlayerRatingAccess)->allows($user, $player));
        \App\Models\SiteSetting::set(PlayerRatingAccess::SETTING, '0');
        $player->userId = 7;
        $this->assertTrue((new PlayerRatingAccess)->allows($user, $player));
    }

    public function test_rating_endpoint_authorizes_before_calculating_any_history(): void
    {
        $access = Mockery::mock(PlayerRatingAccess::class);
        $access->shouldReceive('allows')->once()->andReturn(false);
        $this->app->instance(PlayerRatingAccess::class, $access);
        $history = Mockery::mock(PlayerRatingHistoryService::class);
        $this->mock(\App\Services\Performance\PlayerMatchProgress::class)->shouldNotReceive('forPlayer', 'build');
        $history->shouldNotReceive('forPlayer');
        $this->app->instance(PlayerRatingHistoryService::class, $history);
        $request = \Illuminate\Http\Request::create('/');
        $request->setUserResolver(fn () => new User);
        $this->expectException(\Symfony\Component\HttpKernel\Exception\HttpException::class);
        app(\App\Http\Controllers\Frontend\MyTennisController::class)->rating($request, new Player);
    }

    public function test_rating_endpoint_renders_graph_and_private_response_and_explains_pending_saved_state(): void
    {
        // The shared navigation's financial badge is unrelated to this isolated rating view fixture.
        $this->app->instance(\App\Services\Performance\PendingBankRefundCount::class, new class {
            public function count(): int { return 0; }
        });
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-11-01', 'Africa/Johannesburg'));
        $user = Mockery::mock(User::class)->makePartial();
        $user->shouldReceive('hasRole')->with('super-user')->andReturn(true);
        $user->shouldReceive('hasAnyRole')->andReturn(false);
        $this->actingAs($user);
        $request = \Illuminate\Http\Request::create('/', server: ['HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest']);
        $request->setUserResolver(fn () => $user);
        $player = new Player; $player->id = 42; $player->name = 'Rating'; $player->surname = 'Preview';
        $access = Mockery::mock(PlayerRatingAccess::class);
        $access->shouldReceive('allows')->twice()->andReturn(true);
        $access->shouldReceive('allowsDiscovery')->twice()->andReturn(false);
        $this->app->instance(PlayerRatingAccess::class, $access);
        $history = Mockery::mock(PlayerRatingHistoryService::class);
        $progressRows = [];
        foreach ([2.0, -1.0, 0.0, null] as $index => $delta) $progressRows[] = ['date' => '2026-10-20', 'time' => '2026-10-20 09:00:00', 'opponent' => 'Visible peer '.$index.' <script>private()</script>',
            'score' => '6-4', 'won' => $index !== 1, 'delta' => $delta, 'before_score' => $delta === null ? null : 50.0, 'after_score' => $delta === null ? null : 50.0 + $delta,
            'reason' => $delta === null ? 'A stable comparison scale is unavailable.' : null,
            'explanation' => $delta === null ? null : ['network_before' => 10, 'network_after' => 11, 'own_before' => 6, 'own_after' => 7, 'opponents_before' => 2, 'opponents_after' => 2],
            'used_matches' => [['date' => '2024-11-01', 'opponent' => 'Historical <peer>', 'score' => '1-6', 'won' => false, 'before' => true, 'after' => true, 'opponent_before' => 0.0, 'opponent_after' => 0.1],
                ['date' => '2026-10-20', 'opponent' => 'Target peer', 'score' => '6-4', 'won' => true, 'before' => false, 'after' => true]], 'hidden_matches' => 1];
        $this->mock(\App\Services\Performance\PlayerMatchProgress::class)->shouldReceive('forPlayer')->twice()
            ->andReturn(['reason' => null, 'as_of' => '2026-10-29', 'restricted' => 0, 'rows' => $progressRows]);
        $points = [
            ['date' => '2026-06-30', 'index' => 7, 'score' => 48, 'component' => 'a', 'group' => 'same'],
            ['date' => '2026-08-31', 'index' => 9, 'score' => 50, 'component' => 'a', 'group' => 'same'],
            ['date' => '2026-09-30', 'index' => 10, 'score' => 52, 'component' => 'a', 'group' => 'same'],
            ['date' => '2026-10-29', 'index' => 11, 'score' => 62, 'component' => 'b', 'group' => 'changed'],
        ];
        $months = [];
        for ($offset = 11; $offset >= 0; $offset--) $months[] = ['date' => ($offset ? CarbonImmutable::parse('2026-10-29')->startOfMonth()->subMonths($offset)->endOfMonth() : CarbonImmutable::parse('2026-10-29'))->toDateString()];
        $history->shouldReceive('forPlayer')->once()->andReturn(['reason' => null, 'as_of' => '2026-10-29', 'built_at' => '2026-10-29T03:00:00+02:00', 'stale' => true,
            'series' => ['u12 boys' => $points], 'cohort' => 'u12 boys', 'points' => $points, 'point' => $points[3], 'previous' => $points[2],
            'month' => 11, 'months' => $months, 'scope' => 'new', 'scale' => 'focused', 'axis' => \App\Services\Performance\PlayerRatingHistoryDisplay::axis($points, 'focused'),
            'evidence' => ['rows' => [], 'total' => 0, 'included' => 0, 'new' => 0, 'matches' => 0, 'wins' => 0, 'losses' => 0, 'finishes' => 0, 'page' => 1, 'pages' => 1]]);
        $history->shouldReceive('forPlayer')->once()->andReturn(['reason' => 'Awaiting nightly update at 03:00 SAST', 'series' => []]);
        $this->app->instance(PlayerRatingHistoryService::class, $history);
        $controller = app(\App\Http\Controllers\Frontend\MyTennisController::class);
        $response = $controller->rating($request, $player);
        $this->assertSame(200, $response->getStatusCode());
        $this->assertStringContainsString('no-store', $response->headers->get('Cache-Control'));
        $this->assertStringContainsString('<svg', $response->getContent());
        $this->assertStringContainsString('+2.0', $response->getContent());
        preg_match('/<svg viewBox="0 0 660 270".*?<\/svg>/s', $response->getContent(), $historyChart);
        $this->assertSame(2, substr_count($historyChart[0], 'stroke-width="3"'));
        $this->assertSame(1, substr_count($response->getContent(), 'stroke-dasharray="6 5"'));
        $this->assertStringContainsString('Cape Tennis Rating', $response->getContent());
        $this->assertStringNotContainsString('+10.0', $response->getContent());
        $this->assertStringContainsString('Rating Preview', $response->getContent());
        $this->assertMatchesRegularExpression('/x="45" y="250"[^>]*>Nov<\/text>/', $response->getContent());
        $this->assertStringContainsString('Saved through 2026-10-29', $response->getContent());
        $this->assertStringContainsString('data-rating-progress-explanation', $response->getContent());
        $this->assertStringContainsString('score margins, opponents’ playing strength', $response->getContent());
        $this->assertStringContainsString('There is no fixed number of CTR points for a win or loss.', $response->getContent());
        foreach (['Reconstructed CTR before/after match', 'Reconstructed using scheduled match order.', '+2.0 CTR', '-1.0 CTR', '+0.0 CTR', 'Reconstruction unavailable', 'No measurable change at this precision.', 'not archived ratings or verified match completion times', 'Gaps between matches are not connected'] as $copy) $this->assertStringContainsString($copy, $response->getContent());
        $this->assertStringNotContainsString('<script>private()</script>', $response->getContent());
        $dom = new \DOMDocument; @$dom->loadHTML($response->getContent()); $xpath = new \DOMXPath($dom);
        $this->assertSame(1, $xpath->query('//*[@data-match-progress-chart]//svg')->length);
        $this->assertSame(0, $xpath->query('//*[@data-match-progress-row]')->length, 'Match details belong in the shared grid only');
        $segments = $xpath->query('//*[@data-match-progress-segment]'); $this->assertSame(3, $segments->length);
        $this->assertSame('50', $segments->item(0)->getAttribute('data-before')); $this->assertSame('50', $segments->item(0)->getAttribute('data-after'));
        $this->assertSame(3, $xpath->query('//*[@data-match-progress-chart]/div/svg/line')->length, 'One common axis has only 0/50/100 grid lines; no cross-match connectors');
        $this->assertSame(4, $xpath->query('//*[@data-match-progress-chart]//*[@data-match-chart-opponent]')->length);
        $this->assertSame(4, $xpath->query('//*[@data-match-progress-chart]//*[@data-match-chart-result]')->length);
        $this->assertSame(4, $xpath->query('//button[@data-match-explanation-target and @aria-expanded="false"]')->length);
        $this->assertSame(4, $xpath->query('//*[@data-match-explanation and @hidden]')->length);
        foreach (['Eligible network matches', 'Your eligible matches', 'Your distinct opponents', '52.0 after', '50.0 before = +2.0 CTR', 'refit recalculates event budgets', 'not additive'] as $copy) $this->assertStringContainsString($copy, $response->getContent());
        foreach (['Your match evidence', 'Wider network matches', 'Historical &lt;peer&gt;', 'Lost 1-6', 'This match', 'Not included', 'own match details are not shown'] as $copy) $this->assertStringContainsString($copy, $response->getContent());
        foreach (['Opponent CTR before → after', '0.0 → 0.1', 'not at each listed result', 'current public comparison rules'] as $copy) $this->assertStringContainsString($copy, $response->getContent());
        $this->assertStringContainsString('Lost', $xpath->query('//*[@data-match-chart-result]')->item(2)->textContent);
        $this->assertStringContainsString('6-4', $xpath->query('//*[@data-match-chart-result]')->item(2)->textContent);
        foreach (['#087f5b', '#c2410c', '#004177'] as $color) $this->assertSame(1, $xpath->query('//*[@data-match-progress-segment]/line[@stroke="'.$color.'"]')->length);
        $this->assertSame('Visible peer 3 <script>private()</script>', $xpath->query('//*[@data-match-chart-opponent]')->item(0)->getAttribute('title'));
        foreach (['progress', 'compare', 'understand'] as $section) {
            $this->assertStringContainsString('id="ctr-tab-'.$section.'"', $response->getContent());
            $this->assertStringContainsString('id="ctr-panel-'.$section.'"', $response->getContent());
        }
        $this->assertLessThan(strpos($response->getContent(), 'id="ctr-panel-progress"'), strpos($response->getContent(), 'aria-label="Current rating summary"'));
        $pending = $controller->rating($request, $player);
        $this->assertSame(200, $pending->getStatusCode());
        $this->assertStringContainsString('Awaiting nightly update at 03:00 SAST', $pending->getContent());
        $this->assertStringNotContainsString('id="ctr-panel-next"', $pending->getContent());
        $this->assertStringContainsString('id="ctr-panel-understand"', $pending->getContent());
    }
}
