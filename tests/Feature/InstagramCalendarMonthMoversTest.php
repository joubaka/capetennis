<?php

namespace Tests\Feature;

use App\Models\Event;
use App\Models\Player;
use App\Services\Marketing\InstagramRatingHighlights;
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
