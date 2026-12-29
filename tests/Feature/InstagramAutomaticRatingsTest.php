<?php

namespace Tests\Feature;

use App\Models\Event;
use App\Models\Player;
use App\Services\Marketing\InstagramRatingHighlights;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class InstagramAutomaticRatingsTest extends TestCase
{
    use RefreshDatabase;

    protected function beforeRefreshingDatabase(): void
    {
        $this->assertTrue(
            DB::getDriverName() === 'sqlite' && DB::connection()->getDatabaseName() === ':memory:'
            || DB::getDriverName() === 'mysql' && DB::connection()->getDatabaseName() === 'ct_testing'
        );
    }

    public function test_automatic_carousel_uses_one_eligible_saved_build_with_ranked_players_first(): void
    {
        $week = CarbonImmutable::parse('2026-12-21', 'Africa/Johannesburg');
        $event = Event::factory()->ctrApproved()->create(['published' => true, 'results_published' => true]);
        $older = $this->build('2026-12-13', $event);
        $this->score($older, 'red', 'Older ranked player', 100);
        $service = app(InstagramRatingHighlights::class);
        $this->assertSame([], $service->automaticSections($week));

        $build = $this->build('2026-12-18', $event);
        foreach ([61, 99, 97, 96, 95, 94] as $index => $value) {
            $this->score($build, 'red', 'Red player '.$index, $value, estimate: $index !== 0);
        }
        $this->score($build, 'orange', 'Orange estimate', 88, estimate: true);
        $this->score($build, 'standard', 'Green ranked', 51);
        $this->score($build, 'standard', 'Green estimate', 90, estimate: true);
        $this->score($build, 'standard', 'A different age', 59, born: '2015-05-01');
        $this->score($build, 'mixed', 'Mixed pool', 100);
        $future = $this->build('2026-12-21', $event);
        $this->score($future, 'red', 'Next week', 90);

        $carousel = $service->automaticSections($week);
        $this->assertSame(['Red ball top 5', 'Orange ball top 5', 'Green/Yellow CTR U10', 'Green/Yellow CTR U11'], array_column($carousel['ratings'], 'label'));
        $this->assertSame(['2026-12-18'], array_values(array_unique(array_column($carousel['ratings'], 'date'))));
        $red = $carousel['review_layout']['Red ball top 5']['Boys'];
        $this->assertSame(['61.00', '99.00', '97.00', '96.00', '95.00'], array_column($red, 'score'));
        $this->assertSame([false, true, true, true, true], array_column($red, 'low'));
        $this->assertSame(['Red player 0'], array_column($carousel['ratings'][0]['players'], 'name'));
        $this->assertSame([], $carousel['ratings'][1]['players']);
        $this->assertSame([['name' => 'Orange estimate', 'score' => '88.00', 'low' => true]], $carousel['review_layout']['Orange ball top 5']['Boys']);
        $this->assertSame(['Green ranked', 'Green estimate'], array_column($carousel['review_layout']['Green/Yellow CTR U10']['Boys'], 'name'));
        $this->assertArrayNotHasKey('Green/Yellow CTR U11', $carousel['review_layout']);

        $unpublishedEvent = Event::factory()->ctrApproved()->create(['published' => true, 'results_published' => false]);
        $revoked = $this->build('2026-12-20', $unpublishedEvent);
        $this->score($revoked, 'red', 'Revoked evidence', 99);
        $this->assertSame([], $service->automaticSections($week));
    }

    private function build(string $date, Event $event): int
    {
        return DB::table('player_rating_builds')->insertGetId([
            'build_key' => hash('sha256', $date),
            'captured_on' => $date,
            'as_of' => $date,
            'built_at' => $date.' 03:00:00',
            'model_version' => 1,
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

    private function score(int $build, string $pool, string $name, int $score, bool $estimate = false, string $born = '2016-05-01'): void
    {
        [$first, $last] = explode(' ', $name, 2);
        $player = Player::factory()->create(['name' => $first, 'surname' => $last, 'gender' => 1, 'dateOfBirth' => $born]);
        DB::table('player_rating_build_scores')->insert([
            'build_id' => $build,
            'player_id' => $player->id,
            'ball_pool' => $pool,
            'score' => $score,
            'comparable' => ! $estimate,
            'confidence_label' => $estimate ? 'Low' : 'High',
            'suggested' => $estimate,
        ]);
    }
}
