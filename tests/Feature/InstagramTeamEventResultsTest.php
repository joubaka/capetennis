<?php

namespace Tests\Feature;

use App\Models\{Category, CategoryEvent, Draw, Event, EventType, Team, TeamFixture, TeamRegion, TeamTie};
use App\Services\Marketing\InstagramTeamEventResults;
use App\Services\{TeamEventRulesService, TeamFixtureScoreService};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class InstagramTeamEventResultsTest extends TestCase
{
    use RefreshDatabase;

    protected function beforeRefreshingDatabase(): void
    {
        $this->assertTrue(
            DB::getDriverName() === 'sqlite' && DB::connection()->getDatabaseName() === ':memory:'
            || DB::getDriverName() === 'mysql' && DB::connection()->getDatabaseName() === 'ct_testing'
        );
    }

    public function test_team_wrap_up_uses_only_public_combined_places_and_official_total_points(): void
    {
        DB::table('eventtypes')->insertOrIgnore(['id' => 3, 'name' => 'Team', 'type' => EventType::TEAM]);
        $event = Event::factory()->create(['eventType' => 3, 'published' => true, 'standings_published' => true]);
        $regions = collect(['Oak School', 'Pine School'])->map(fn (string $name) => TeamRegion::create([
            'region_name' => $name,
            'short_name' => $name,
        ]));
        $event->regions()->attach($regions->pluck('id'));
        $ruleService = app(TeamEventRulesService::class);
        $default = $ruleService->defaults();
        $scored = $default;
        $scored['tie_win'] = 4;
        $scored['tie_loss'] = 1;
        $different = $default;
        $different['rubbers']['singles']['straight_win'] = 5;

        $this->draw($event, 'U9 Boys', $regions->pluck('id')->all(), $default);
        $this->draw($event, 'U9 Girls', $regions->pluck('id')->all(), $default, away: true);
        $this->draw($event, 'U10 Boys', $regions->pluck('id')->all(), $scored);
        $this->draw($event, 'U10 Girls', $regions->pluck('id')->all(), $scored, published: false);
        $this->draw($event, 'U11 Boys', $regions->pluck('id')->all(), $default);
        $this->draw($event, 'U11 Girls', $regions->pluck('id')->all(), $different);
        $this->draw($event, 'U12 Boys', $regions->pluck('id')->all(), $default);
        $this->draw($event, 'U12 Girls', $regions->pluck('id')->all(), $default, scored: false);

        $results = app(InstagramTeamEventResults::class);
        $this->assertSame([
            ['name' => 'U9 standings', 'points_label' => 'Total points', 'rows' => [
                ['place' => 1, 'name' => 'Oak School', 'points' => 3],
                ['place' => 1, 'name' => 'Pine School', 'points' => 3],
            ]],
            ['name' => 'U10 standings', 'points_label' => 'Total points', 'rows' => [
                ['place' => 1, 'name' => 'Oak School', 'points' => 7],
                ['place' => 2, 'name' => 'Pine School', 'points' => 1],
            ]],
        ], $results->divisions($event));

        $event->update(['published' => false]);
        $this->assertSame([], $results->divisions($event));
        $event->forceFill(['published' => true, 'standings_published' => false])->save();
        $this->assertSame([], $results->divisions($event));
    }

    private function draw(Event $event, string $name, array $regionIds, array $rules, bool $away = false, bool $published = true, bool $scored = true): void
    {
        $category = CategoryEvent::factory()->create([
            'event_id' => $event->id,
            'category_id' => Category::factory()->create(['name' => $name])->id,
        ]);
        $teams = array_map(fn (int $regionId) => Team::factory()->create([
            'category_event_id' => $category->id,
            'region_id' => $regionId,
        ]), $regionIds);
        $draw = Draw::factory()->create([
            'event_id' => $event->id,
            'published' => $published,
            'drawName' => $name,
            'category_event_id' => $category->id,
            'team_scoring_rules' => $rules,
        ]);
        $tie = TeamTie::create([
            'draw_id' => $draw->id,
            'home_team_id' => $teams[0]->id,
            'away_team_id' => $teams[1]->id,
            'round_nr' => 1,
            'tie_nr' => 1,
            'published_at' => now(),
            'status' => TeamTie::STATUS_PUBLISHED,
        ]);
        $fixture = TeamFixture::create([
            'draw_id' => $draw->id,
            'team_tie_id' => $tie->id,
            'fixture_type' => 1,
            'rubber_code' => 'singles',
            'rubber_sequence' => 1,
            'round_nr' => 1,
            'match_nr' => 1,
        ]);
        if ($scored) {
            $scoring = app(TeamFixtureScoreService::class);
            $scoring->save($fixture, ['score_revision' => $scoring->revision($fixture->fresh())] + ($away
                ? ['set1_home' => 2, 'set1_away' => 6, 'set2_home' => 3, 'set2_away' => 6]
                : ['set1_home' => 6, 'set1_away' => 2, 'set2_home' => 6, 'set2_away' => 3]));
        }
    }
}
