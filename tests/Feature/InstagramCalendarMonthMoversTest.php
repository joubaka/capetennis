<?php

namespace Tests\Feature;

use App\Models\Event;
use App\Models\Player;
use App\Services\Marketing\InstagramRatingHighlights;
use App\Services\Marketing\WeeklyInstagramWrap;
use App\Services\Performance\PlayerAbilitySnapshotStore;
use App\Services\Performance\PlayerRatingReconstruction;
use App\Services\Performance\PlayerSharedAbilityService;
use App\Models\InstagramMonthlyMoversPost;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\URL;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class InstagramCalendarMonthMoversTest extends TestCase
{
    use RefreshDatabase;

    protected function beforeRefreshingDatabase(): void
    {
        $this->assertTrue(
            DB::getDriverName() === 'sqlite' && DB::connection()->getDatabaseName() === ':memory:'
            || DB::getDriverName() === 'mysql' && DB::connection()->getDatabaseName() === 'ct_testing'
        );
    }

    public function test_monthly_carousel_uses_distinct_eligible_saved_dates_and_five_per_group(): void
    {
        $service = app(InstagramRatingHighlights::class);
        $month = CarbonImmutable::parse('2027-02-17', 'Africa/Johannesburg');
        $public = Event::factory()->ctrApproved()->create(['published' => true, 'results_published' => true]);
        $private = Event::factory()->ctrApproved()->create(['published' => true, 'results_published' => false]);
        $prior = $this->build('2027-01-31', $public);
        $this->build('2027-02-01', $public, model: 2);
        $start = $this->build('2027-02-03', $public);
        $this->assertSame([], $service->calendarMonthMovers($month));

        $end = $this->build('2027-02-25', $public);
        $revoked = $this->build('2027-02-28', $private);
        $future = $this->build('2027-03-01', $public);

        foreach (range(1, 7) as $gain) {
            $player = $this->player('Boy '.$gain, gender: 1);
            $this->score($start, $player, 'red', 45);
            $this->score($end, $player, 'red', 45 + $gain);
            $this->score($prior, $player, 'red', 5);
            $this->score($revoked, $player, 'red', 100);
            $this->score($future, $player, 'red', 100);
        }
        $girl = $this->player('Girl One', gender: 2);
        $this->score($start, $girl, 'orange', 55);
        $this->score($end, $girl, 'orange', 59);

        $low = $this->player('Low Confidence', gender: 1);
        $this->score($start, $low, 'red', 20, confidence: 'Low');
        $this->score($end, $low, 'red', 95);
        $suggested = $this->player('Suggested Rating', gender: 1);
        $this->score($start, $suggested, 'red', 30);
        $this->score($end, $suggested, 'red', 99, suggested: true);
        $switched = $this->player('Switched Pool', gender: 1);
        $this->score($start, $switched, 'orange', 20);
        $this->score($end, $switched, 'red', 100);
        $cohort = $this->player('Changed Cohort', gender: 1);
        $this->score($start, $cohort, 'red', 25);
        $this->score($end, $cohort, 'red', 99, reference: 'different');
        $decline = $this->player('Losing Points', gender: 1);
        $this->score($start, $decline, 'standard', 90);
        $this->score($end, $decline, 'standard', 80);

        $sections = $service->calendarMonthMovers($month);
        $this->assertSame(['Red Ball', 'Orange Ball', 'Green/Yellow CTR'], array_column($sections, 'label'));
        $this->assertSame(['2027-02-03'], array_values(array_unique(array_column($sections, 'comparison_start'))));
        $this->assertSame(['2027-02-25'], array_values(array_unique(array_column($sections, 'date'))));
        $this->assertSame(['Boy 7', 'Boy 6', 'Boy 5', 'Boy 4', 'Boy 3'], array_column($sections[0]['players'], 'name'));
        $this->assertSame(['+7.0000', '+6.0000', '+5.0000', '+4.0000', '+3.0000'], array_column($sections[0]['players'], 'value'));
        $this->assertSame([['name' => 'Girl One', 'value' => '+4.0000', 'gender' => 'Girls']], $sections[1]['players']);
        $this->assertSame([], $sections[2]['players']);
        $this->assertNull(app(WeeklyInstagramWrap::class)->monthlyContent($month), 'Partial saved dates cannot substitute for a full month.');

        $junior = $this->player('Junior Mover', gender: 1);
        $junior->update(['dateOfBirth' => '2016-07-10']);
        $adult = $this->player('Adult Mover', gender: 1);
        $adult->update(['dateOfBirth' => '1990-07-10']);
        $this->score($start, $junior, 'standard', 50);
        $this->score($end, $junior, 'standard', 55);
        $this->score($start, $adult, 'standard', 70);
        $this->score($end, $adult, 'standard', 72);
        $this->assertSame(['Junior Mover', 'Adult Mover'], array_column($service->calendarMonthMovers($month)[2]['players'], 'name'));

        $public->update(['results_published' => false]);
        $this->assertSame([], $service->calendarMonthMovers($month));
    }

    public function test_january_uses_only_verified_reconstructions_and_withholds_revoked_graphics(): void
    {
        $this->travelTo(CarbonImmutable::parse('2027-01-01 08:05', 'Africa/Johannesburg'));
        $event = Event::factory()->ctrApproved()->create(['published' => true, 'results_published' => true]);
        $player = $this->player('Example Girl', 2);
        $other = $this->player('Other Boy', 1);
        $root = storage_path();
        $temp = storage_path('framework/testing/ig-'.bin2hex(random_bytes(6)));
        $pair = ['start' => '2026-11-30', 'end' => '2026-12-31', 'batch' => 'full-month-test'];
        config(['instagram.monthly_reconstructions.2026-12' => $pair]);
        $this->assertSame('2026-11-30', $pair['start']);
        $this->assertSame('2026-12-31', $pair['end']);
        $store = app(PlayerRatingReconstruction::class);
        $month = CarbonImmutable::parse('2026-12-01', 'Africa/Johannesburg');
        $service = app(WeeklyInstagramWrap::class);
        try {
            $this->app->useStoragePath($temp);
            $this->assertNull($service->monthlyContent($month));
            $this->app->useStoragePath($temp.'/app/private/'.$pair['batch']);
            foreach ([$pair['start'] => 51, $pair['end'] => 52.1] as $date => $score) {
                $empty = ['ratings' => []];
                $rating = ['score' => $score, 'comparable' => true, 'component' => 1, 'confidence_label' => 'High', 'confidence_index' => 85];
                $path = $store->path($date);
                $store->save([
                    'as_of' => $date, 'kind' => 'retrospective_reconstruction', 'version' => PlayerRatingReconstruction::VERSION,
                    'policy_hash' => app(PlayerAbilitySnapshotStore::class)->policyHash(), 'model_version' => PlayerSharedAbilityService::VERSION,
                    'publication_guard' => ['events' => [['id' => $event->id, 'published' => true, 'results_published' => true]], 'draws' => [], 'archived_format_contexts' => []],
                    'pools' => ['red' => $empty, 'orange' => $empty, 'standard' => ['recent_backbone' => ['component' => 1],
                        'ratings' => [$player->id => $rating, $other->id => ['historical_connection' => true] + $rating]]],
                ]);
            }
            $this->app->useStoragePath($temp);
            $this->travelTo(CarbonImmutable::parse('2026-12-31 23:59', 'Africa/Johannesburg'));
            $this->assertNull($service->monthlyContent($month));
            $this->travelTo(CarbonImmutable::parse('2027-01-01 08:05', 'Africa/Johannesburg'));
            $content = $service->monthlyContent($month);
            $this->assertSame('2026-11-30', $content['ratings'][0]['baseline']);
            $this->assertSame('2026-12-01', $content['ratings'][0]['comparison_start']);
            $this->assertSame('Recalculated CTR gains  /  1-31 December 2026', $content['ratings'][0]['recalculated']);
            $this->assertCount(1, $content['ratings']);
            $this->assertSame([['name' => 'Example Girl', 'value' => '+1.1000', 'gender' => 'Girls']], $content['ratings'][0]['players']);
            $this->assertCount(2, $content['ratings'][0]['reconstruction_keys']);
            $post = InstagramMonthlyMoversPost::create(['month_of' => '2026-12-01', 'status' => 'publishing', 'approved_at' => now(), 'content' => $content]);
            $this->assertSame($content, $service->approvalContent($post));
            $this->assertStringContainsString('Recalculated CTR gains from 1 Dec 2026 to 31 Dec 2026', $service->caption($post));
            $url = URL::temporarySignedRoute('instagram-movers.image', now()->addHour(), ['wrap' => $post, 'slide' => 1]);
            if (function_exists('imagejpeg')) {
                $this->get($url)->assertOk();
            }
            $original = file_get_contents($path);
            file_put_contents($path, str_replace('52.1', '59.1', $original));
            $this->assertNull($service->monthlyContent($month));
            foreach (['model_version' => -1, 'policy_hash' => str_repeat('0', 64)] as $field => $value) {
                $artifact = json_decode($original, true, flags: JSON_THROW_ON_ERROR);
                unset($artifact['reconstruction_key']);
                $artifact[$field] = $value;
                $artifact['reconstruction_key'] = hash('sha256', json_encode($artifact, JSON_THROW_ON_ERROR));
                file_put_contents($path, json_encode($artifact, JSON_THROW_ON_ERROR));
                $this->assertNotNull($store->loadBatch($pair['batch'], $pair['end']));
                $this->assertNull($service->monthlyContent($month));
            }
            file_put_contents($path, $original);
            $event->ctrPublicApproval()->update(['approved' => false, 'excluded' => true]);
            $this->assertNull($service->approvalContent($post));
            $this->get($url)->assertNotFound();
            $event->ctrPublicApproval()->update(['approved' => true, 'excluded' => false]);
            $this->assertNotNull($service->approvalContent($post));
            $event->update(['results_published' => false]);
            $this->assertNull($service->approvalContent($post));
            $this->get($url)->assertNotFound();
            $this->assertDatabaseCount('player_rating_builds', 0);
        } finally {
            $this->app->useStoragePath($root);
            File::deleteDirectory($temp);
        }
    }

    public function test_scheduled_reconstructions_use_exact_month_closes_and_reuse_verified_artifacts(): void
    {
        $service = app(\App\Services\Marketing\InstagramReconstructedMovers::class);
        $store = $this->mock(PlayerRatingReconstruction::class);
        $month = CarbonImmutable::parse('2028-02-01', WeeklyInstagramWrap::TIMEZONE);
        $batch = 'instagram-movers-2028-02';
        $this->assertSame(['batch' => $batch, 'start' => '2028-01-31', 'end' => '2028-02-29'], $service->pair($month));
        $this->assertSame('2027-12-31', $service->pair($month->subMonth())['start']);
        $this->travelTo($month->endOfMonth());
        $service->prepare($month);
        $this->travelTo($month->addMonth()->setTime(8, 0));
        foreach (['2028-01-31', '2028-02-29'] as $date) {
            $artifact = ['as_of' => $date, 'source_fingerprint' => 'same'];
            $store->shouldReceive('loadBatch')->twice()->with($batch, $date)->andReturn(null, $artifact);
            $store->shouldReceive('calculate')->once()->with($date)->andReturn($artifact);
            $store->shouldReceive('save')->once()->with($artifact, $batch)->andReturn($artifact);
        }
        $service->prepare($month);
        $service->prepare($month);
    }

    public function test_monthly_build_with_changed_sources_saves_neither_snapshot(): void
    {
        $this->travelTo(CarbonImmutable::parse('2027-02-01 08:00', WeeklyInstagramWrap::TIMEZONE));
        $store = $this->mock(PlayerRatingReconstruction::class);
        $store->shouldReceive('loadBatch')->twice()->andReturnNull();
        $store->shouldReceive('calculate')->twice()->andReturn(['source_fingerprint' => 'a'], ['source_fingerprint' => 'b']);
        $store->shouldNotReceive('save');
        $this->expectExceptionMessage('Rating sources changed during monthly preparation.');
        app(\App\Services\Marketing\InstagramReconstructedMovers::class)->prepare(CarbonImmutable::parse('2027-01-01', WeeklyInstagramWrap::TIMEZONE));
    }

    public function test_changed_groups_use_only_a_continuing_same_pool_reference_and_ignore_uniform_shifts(): void
    {
        config(['instagram.monthly_reconstructions.2026-12' => ['start' => '2026-11-30', 'end' => '2026-12-31', 'batch' => 'full-month-test']]);
        $this->travelTo(CarbonImmutable::parse('2027-01-01 08:05', 'Africa/Johannesburg'));
        $month = CarbonImmutable::parse('2026-12-01', 'Africa/Johannesburg');
        $player = $this->player('Continuing Girl', 2);
        $ids = range($player->id, $player->id + 9);
        $makePool = static function (string $component, array $members, float $strength): array {
            return [
                'recent_backbone' => ['component' => 'recent-'.$component, 'members' => $members],
                'components' => [$component => ['converged' => true, 'trial_anchored' => false, 'members' => $members]],
                'ratings' => array_fill_keys($members, [
                    'component' => $component, 'strength' => $strength, 'score' => round(100 / (1 + exp(-$strength)), 1),
                    'comparable' => true, 'confidence_label' => 'High', 'confidence_index' => 85,
                ]),
            ];
        };
        $before = $makePool('before', [...$ids, $player->id + 10], 0);
        $after = $makePool('after', [...$ids, $player->id + 11], 1);
        $snapshots = [];
        foreach (['2026-11-30' => $before, '2026-12-31' => $after] as $date => $pool) {
            $snapshots[$date] = [
                'policy_hash' => app(PlayerAbilitySnapshotStore::class)->policyHash(),
                'model_version' => PlayerSharedAbilityService::VERSION,
                'reconstruction_key' => $date,
                'pools' => ['standard' => $pool, 'orange' => ['ratings' => []], 'red' => ['ratings' => []]],
            ];
        }
        $this->mock(PlayerRatingReconstruction::class)->shouldReceive('loadBatch')
            ->andReturnUsing(static function ($batch, $date) use (&$snapshots) {
                return $snapshots[$date];
            });
        $service = app(WeeklyInstagramWrap::class);
        $this->assertNull($service->monthlyContent($month), 'A uniform shift does not create any movers.');

        $closing = &$snapshots['2026-12-31']['pools']['standard'];
        $closing['ratings'][$player->id]['strength'] = 1.2;
        $closing['ratings'][$player->id]['score'] = 76.9;
        $section = $service->monthlyContent($month)['ratings'][0];
        $this->assertTrue($section['reference_adjusted']);
        $this->assertSame('Reference-adjusted CTR gains  /  1-31 December 2026', $section['recalculated']);
        $this->assertSame([['name' => 'Continuing Girl', 'value' => '+4.5000', 'gender' => 'Girls']], $section['players']);

        $valid = $closing;
        foreach (['historical_connection' => true, 'confidence_label' => 'Low', 'comparable' => false,
            'strength' => null, 'component' => 'disconnected'] as $field => $value) {
            $closing['ratings'][$ids[1]][$field] = $value;
            $this->assertNull($service->monthlyContent($month), $field);
            $closing = $valid;
        }
        $closing['components']['after']['trial_anchored'] = true;
        $this->assertNull($service->monthlyContent($month));
        $closing = $valid;
        $closing['components']['after']['converged'] = false;
        $this->assertNull($service->monthlyContent($month));
        $closing = $valid;
        foreach (range($player->id + 12, $player->id + 20) as $id) {
            $closing['recent_backbone']['members'][] = $id;
            $closing['ratings'][$id] = $closing['ratings'][$ids[1]];
        }
        $this->assertNull($service->monthlyContent($month), 'Exactly half in common is insufficient.');
        $snapshots['2026-12-31']['pools']['orange'] = $valid;
        $closing = ['ratings' => []];
        $this->assertNull($service->monthlyContent($month), 'Different pools cannot establish continuity.');
    }

    private function build(string $date, Event $event, int $model = 1): int
    {
        return DB::table('player_rating_builds')->insertGetId([
            'build_key' => hash('sha256', $date),
            'captured_on' => $date,
            'as_of' => $date,
            'built_at' => $date.' 03:00:00',
            'model_version' => $model,
            'policy_hash' => str_repeat('a', 64),
            'source_fingerprint' => 'fixture',
            'publication_fingerprint' => str_repeat('b', 64),
            'publication_guard' => json_encode([
                'events' => [['id' => $event->id, 'published' => true, 'results_published' => true]],
                'draws' => [],
                'archived_format_contexts' => [],
            ], JSON_THROW_ON_ERROR),
            'rating_count' => 1,
        ]);
    }

    private function player(string $name, int $gender): Player
    {
        [$first, $last] = explode(' ', $name, 2);

        return Player::factory()->create(['name' => $first, 'surname' => $last, 'gender' => $gender]);
    }

    private function score(int $build, Player $player, string $pool, int $score, string $confidence = 'High', bool $suggested = false, string $reference = 'reference'): void
    {
        DB::table('player_rating_build_scores')->insert([
            'build_id' => $build,
            'player_id' => $player->id,
            'ball_pool' => $pool,
            'score' => $score,
            'comparable' => true,
            'confidence_label' => $confidence,
            'suggested' => $suggested,
            'comparison_group' => 'comparison',
            'reference_group' => $reference,
        ]);
    }
}
