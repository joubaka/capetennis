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
        $this->assertSame(['Red Ball', 'Orange Ball'], array_column(app(WeeklyInstagramWrap::class)->monthlyContent($month)['ratings'], 'label'));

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
        $pair = config('instagram.monthly_reconstructions.2026-12');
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
            $content = $service->monthlyContent($month);
            $this->assertCount(1, $content['ratings']);
            $this->assertSame([['name' => 'Example Girl', 'value' => '+1.1000', 'gender' => 'Girls']], $content['ratings'][0]['players']);
            $this->assertCount(2, $content['ratings'][0]['reconstruction_keys']);
            $post = InstagramMonthlyMoversPost::create(['month_of' => '2026-12-01', 'status' => 'publishing', 'approved_at' => now(), 'content' => $content]);
            $this->assertSame($content, $service->approvalContent($post));
            $this->assertStringContainsString('Recalculated ratings compared 6 Dec 2026 to 29 Dec 2026', $service->caption($post));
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
