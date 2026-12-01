<?php

namespace Tests\Feature\Draw;

use App\Models\{Draw, DrawGroup, DrawSetting, Event, Fixture, Registration};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PublicDrawDefaultTabTest extends TestCase
{
    use RefreshDatabase;

    public function test_view_draw_follows_populated_playoffs_without_counting_placeholders_or_other_draws(): void
    {
        $event = Event::factory()->create();
        $draw = Draw::factory()->create(['event_id' => $event->id, 'published' => true]);
        DrawSetting::create(['draw_id' => $draw->id, 'workflow' => 'round_robin_playoffs']);
        $player = Registration::factory()->create();
        Fixture::factory()->create(['draw_id' => $draw->id, 'stage' => 'RR', 'registration1_id' => $player->id]);
        $group = DrawGroup::create(['draw_id' => $draw->id, 'name' => 'A']);
        $placeholder = Fixture::factory()->create(['draw_id' => $draw->id, 'stage' => 'MAIN',
            'registration1_source_group_id' => $group->id, 'registration1_source_position' => 1]);
        $other = Draw::factory()->create(['event_id' => $event->id, 'published' => true]);
        Fixture::factory()->create(['draw_id' => $other->id, 'stage' => 'MAIN', 'registration1_id' => $player->id]);

        $url = route('frontend.fixtures.index', $draw);
        $this->get($url)->assertOk()->assertViewHas('defaultDrawTab', 'standings')
            ->assertSee('data-default-tab="standings"', false);

        // Qualification has assigned an actual player; play need not have started.
        $placeholder->update(['registration1_id' => $player->id]);
        $before = $draw->drawFixtures()->orderBy('id')->get()->toJson();
        foreach (['frontend.fixtures.index', 'public.roundrobin.show'] as $route) {
            $this->get(route($route, $draw))->assertOk()->assertViewHas('defaultDrawTab', 'playoffs')
                ->assertSee('data-default-tab="playoffs"', false)
                ->assertSee('class="tab-pane fade show active" id="main-bracket-pane"', false);
        }
        $this->assertSame($before, $draw->drawFixtures()->orderBy('id')->get()->toJson());

        $draw->settings()->update(['workflow' => 'round_robin']);
        $this->get($url)->assertOk()->assertViewHas('defaultDrawTab', 'standings')
            ->assertDontSee('id="main-bracket-tab"', false);

        $draw->update(['published' => false]);
        $this->get($url)->assertForbidden();
    }
}
