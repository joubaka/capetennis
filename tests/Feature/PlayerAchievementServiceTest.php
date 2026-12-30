<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\CategoryEvent;
use App\Models\CategoryEventRegistration;
use App\Models\CategoryResult;
use App\Models\Draw;
use App\Models\DrawSetting;
use App\Models\Event;
use App\Models\EventType;
use App\Models\Fixture;
use App\Models\FixtureResult;
use App\Models\Player;
use App\Models\Registration;
use App\Services\PlayerAchievementService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class PlayerAchievementServiceTest extends TestCase
{
    use RefreshDatabase;

    private function setupDivision(): array
    {
        $type = DB::table('eventtypes')->insertGetId(['type' => EventType::INDIVIDUAL, 'name' => 'Singles']);
        $event = Event::factory()->create(['name' => 'Open', 'eventType' => $type, 'published' => true,
            'results_published' => true, 'start_date' => '2025-10-01', 'end_date' => '2025-10-02']);
        $division = CategoryEvent::factory()->create(['event_id' => $event->id,
            'category_id' => Category::factory()->create(['name' => 'U13 Boys'])->id]);
        $player = Player::factory()->create();
        $registration = $this->enter($division, $player);

        return [$event, $division, $player, $registration];
    }

    private function enter(CategoryEvent $division, Player $player): Registration
    {
        $registration = Registration::factory()->create();
        $registration->players()->attach($player);
        CategoryEventRegistration::factory()->create(['category_event_id' => $division->id, 'registration_id' => $registration->id]);

        return $registration;
    }

    public function test_public_finish_is_bound_to_the_exact_entry_and_current_publication(): void
    {
        [$event, $division, $player, $registration] = $this->setupDivision();
        $service = app(PlayerAchievementService::class);
        $attributes = ['event_id' => $event->id, 'category_id' => $division->category_id, 'registration_id' => $registration->id];
        $place = CategoryResult::create($attributes + ['position' => 1]);
        $cards = $service->forPlayer($player);
        $this->assertSame(['Tournament champion'], array_column($cards, 'title'));
        $this->assertSame('Open · U13 Boys', $cards[0]['detail']);
        $this->assertSame('2025-10-02', $cards[0]['date']);
        $this->assertSame([], $service->forPlayer(Player::factory()->create()));
        $place->update(['position' => 2]);
        $this->assertSame('Runner-up', $service->forPlayer($player)[0]['title']);
        $team = DB::table('eventtypes')->insertGetId(['type' => EventType::TEAM, 'name' => 'Teams']);
        $type = $event->eventType;
        $event->update(['eventType' => $team]);
        $this->assertSame([], $service->forPlayer($player));
        $event->update(['eventType' => $type]);
        $event->update(['results_published' => false]);
        $this->assertSame([], $service->forPlayer($player));
        $event->update(['results_published' => true, 'published' => false]);
        $this->assertSame([], $service->forPlayer($player));
        $event->update(['published' => true]);
        $place->update(['event_id' => Event::factory()->create()->id]);
        $this->assertSame([], $service->forPlayer($player));
        $place->update(['event_id' => $event->id]);
        CategoryResult::create($attributes + ['position' => 4]);
        $this->assertSame([], $service->forPlayer($player));
    }

    public function test_career_milestones_survive_both_gallery_limits_and_recompute_from_current_results(): void
    {
        [$event, $division, $player, $registration] = $this->setupDivision();
        $opponent = $this->enter($division, Player::factory()->create());
        $draw = Draw::factory()->create(['event_id' => $event->id, 'category_event_id' => $division->id, 'published' => true]);
        DrawSetting::create(['draw_id' => $draw->id, 'workflow' => 'round_robin', 'score_format' => 'one_full_set', 'num_sets' => 1]);
        $fixtures = Fixture::factory()->count(100)->create([
            'draw_id' => $draw->id, 'registration1_id' => $registration->id, 'registration2_id' => $opponent->id,
            'match_status' => 1, 'winner_registration' => $registration->id,
        ]);
        FixtureResult::insert($fixtures->map(fn ($fixture) => [
            'fixture_id' => $fixture->id, 'set_nr' => 1, 'registration1_score' => 6, 'registration2_score' => 2,
        ])->all());
        $service = app(PlayerAchievementService::class);
        $cards = $service->forPlayer($player);
        $this->assertSame([100, 50, 25, 10], array_column($cards, 'milestone'));
        $this->assertSame('100 career singles wins', $cards[0]['title']);
        $this->assertSame('Verified Cape Tennis results', $cards[0]['detail']);
        $this->assertNull($cards[0]['date']);
        $this->assertSame('100 singles wins', $cards[4]['title']);
        $this->assertCount(5, array_unique(array_column($cards, 'key')));

        // Push all wins past both the recent gallery and the first history batch.
        $draw->update(['category_event_id' => null]);
        for ($i = 1; $i <= 40; $i++) {
            $field = CategoryEvent::factory()->create(['event_id' => $event->id, 'category_id' => Category::factory()->create()->id]);
            $this->enter($field, $player);
        }
        $this->assertSame(array_slice($cards, 0, 4), $service->forPlayer($player));
        $event->update(['results_published' => false]);
        $this->assertSame([], $service->forPlayer($player));
        $event->update(['results_published' => true]);
        foreach ([99 => [50, 25, 10], 50 => [50, 25, 10], 49 => [25, 10], 25 => [25, 10], 24 => [10], 10 => [10], 9 => []] as $wins => $expected) {
            Fixture::whereKey($fixtures->slice($wins)->modelKeys())->update(['match_status' => 3]);
            $this->assertSame($expected, array_column($service->forPlayer($player), 'milestone'));
        }
    }

    public function test_legacy_draw_needs_one_shared_division_in_its_own_event(): void
    {
        [$event, $division, $player, $registration] = $this->setupDivision();
        $opponent = $this->enter($division, Player::factory()->create());
        $draw = Draw::factory()->create(['event_id' => $event->id, 'category_event_id' => null, 'published' => true]);
        DrawSetting::create(['draw_id' => $draw->id, 'workflow' => 'round_robin', 'score_format' => 'one_full_set', 'num_sets' => 1]);
        $fixture = Fixture::factory()->create(['draw_id' => $draw->id, 'registration1_id' => $registration->id,
            'registration2_id' => $opponent->id, 'match_status' => 1, 'winner_registration' => $registration->id]);
        FixtureResult::create(['fixture_id' => $fixture->id, 'set_nr' => 1, 'registration1_score' => 6, 'registration2_score' => 2]);
        $service = app(PlayerAchievementService::class);
        $this->assertSame(['Singles win'], array_column($service->forPlayer($player), 'title'));
        $draw->update(['event_id' => Event::factory()->create()->id]);
        $this->assertSame([], $service->forPlayer($player));
        $other = CategoryEvent::factory()->create(['event_id' => $event->id, 'category_id' => Category::factory()->create()->id]);
        $draw->update(['event_id' => $event->id, 'category_event_id' => $other->id]);
        CategoryEventRegistration::factory()->create(['category_event_id' => $other->id, 'registration_id' => $registration->id]);
        $this->assertSame([], $service->forPlayer($player));
        $draw->update(['category_event_id' => null]);
        $this->assertSame(['Singles win'], array_column($service->forPlayer($player), 'title'));
        CategoryEventRegistration::factory()->create(['category_event_id' => $other->id, 'registration_id' => $opponent->id]);
        $this->assertSame([], $service->forPlayer($player));
        $draw->update(['category_event_id' => $division->id]);
        $this->assertSame(['Singles win'], array_column($service->forPlayer($player), 'title'));
    }

    public function test_only_verified_singles_scores_in_the_exact_published_draw_count(): void
    {
        [$event, $division, $player, $registration] = $this->setupDivision();
        $opponent = $this->enter($division, Player::factory()->create());
        $draw = Draw::factory()->create(['event_id' => $event->id, 'category_event_id' => $division->id, 'published' => true]);
        DrawSetting::create(['draw_id' => $draw->id, 'workflow' => 'round_robin', 'score_format' => 'one_full_set', 'num_sets' => 1]);
        $fixture = Fixture::factory()->create(['draw_id' => $draw->id, 'registration1_id' => $registration->id,
            'registration2_id' => $opponent->id, 'match_status' => 1, 'winner_registration' => $registration->id]);
        $score = FixtureResult::create(['fixture_id' => $fixture->id, 'set_nr' => 1, 'registration1_score' => 6, 'registration2_score' => 2]);
        $service = app(PlayerAchievementService::class);
        $this->assertSame(['Singles win'], array_column($service->forPlayer($player), 'title'));
        $this->assertSame([], $service->forPlayer($opponent->players->first()));
        CategoryEventRegistration::where('registration_id', $opponent->id)->update(['withdrawn_at' => now()]);
        $this->assertSame(['Singles win'], array_column($service->forPlayer($player), 'title'));
        $draw->update(['published' => false]);
        $this->assertSame([], $service->forPlayer($player));
        $draw->update(['published' => true]);
        $fixture->update(['match_status' => 3]);
        $this->assertSame([], $service->forPlayer($player));
        $fixture->update(['match_status' => 1]);
        $score->update(['registration1_score' => 1, 'registration2_score' => 6]);
        $this->assertSame([], $service->forPlayer($player));
        $score->update(['registration1_score' => 6, 'registration2_score' => 2]);
        $this->assertCount(1, $service->forPlayer($player));
        $draw->update(['event_id' => Event::factory()->create()->id]);
        $this->assertSame([], $service->forPlayer($player));
        $draw->update(['event_id' => $event->id]);
        $this->assertCount(1, $service->forPlayer($player));
        $opponent->players()->attach(Player::factory()->create());
        $this->assertSame([], $service->forPlayer($player));
    }
}
