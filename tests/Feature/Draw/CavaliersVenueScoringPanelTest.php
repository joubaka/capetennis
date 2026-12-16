<?php

namespace Tests\Feature\Draw;

use App\Models\{Draw, Event, EventConvenor, EventType, Fixture, OrderOfPlay, User, Venue};
use App\Services\Scheduling\SchedulePublicationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class CavaliersVenueScoringPanelTest extends TestCase
{
    use RefreshDatabase;

    protected function beforeRefreshingDatabase(): void
    {
        $this->assertSame('testing', app()->environment());
        $driver = DB::connection()->getDriverName();
        $this->assertContains($driver, ['mysql', 'sqlite']);
        $this->assertSame($driver === 'sqlite' ? ':memory:' : 'ct_testing', DB::connection()->getDatabaseName());
    }

    public function test_cavaliers_shares_coloured_draw_rows_and_six_venue_links_with_scorer_scope(): void
    {
        $this->travelTo(now()->setDate(2026, 12, 3)->startOfDay());
        DB::table('eventtypes')->updateOrInsert(['id' => 5], ['name' => 'Cavaliers Trials', 'type' => EventType::INDIVIDUAL, 'code' => null]);
        $event = Event::factory()->create(['eventType' => 5, 'start_date' => '2026-12-04', 'end_date' => '2026-12-06']);
        $boys = Draw::factory()->create(['event_id' => $event->id, 'drawName' => 'U/13 Boys Draw', 'published' => true]);
        $girls = Draw::factory()->create(['event_id' => $event->id, 'drawName' => 'U/13 Girls Draw', 'published' => true]);
        $venues = collect();
        for ($index = 1; $index <= 6; $index++) {
            $venue = Venue::forceCreate(['name' => 'Synthetic venue '.$index]);
            $venues->push($venue);
            $draw = $index % 2 ? $boys : $girls;
            $fixture = Fixture::factory()->create(['draw_id' => $draw->id]);
            OrderOfPlay::create(['fixture_id' => $fixture->id, 'draw_id' => $draw->id, 'venue_id' => $venue->id, 'court' => '1', 'time' => '2026-12-04 09:00:00']);
        }
        $foreignDraw = Draw::factory()->create(['published' => true]);
        $foreignVenue = Venue::forceCreate(['name' => 'Foreign scoring venue']);
        $foreignFixture = Fixture::factory()->create(['draw_id' => $foreignDraw->id]);
        OrderOfPlay::create(['fixture_id' => $foreignFixture->id, 'draw_id' => $foreignDraw->id, 'venue_id' => $foreignVenue->id, 'court' => '1', 'time' => '2026-12-04 09:00:00']);
        app(SchedulePublicationService::class)->publish($event, []);
        $scorer = User::factory()->create()->assignRole(Role::findOrCreate('score-keeper', 'web'));
        $assignment = EventConvenor::create(['event_id' => $event->id, 'user_id' => $scorer->id, 'role' => 'score-keeper']);

        $page = $this->actingAs($scorer)->get(route('events.show', $event))->assertOk()
            ->assertSeeInOrder(['Score fixtures by venue', 'Published draws'])
            ->assertSee('draw-cobalt is-scheduled', false)->assertSee('draw-plum is-scheduled', false)
            ->assertSee('Friday from 09:00')->assertDontSee($foreignVenue->name);
        $this->assertCount(6, $page->viewData('scoringVenues'));
        foreach ($venues as $venue) {
            $page->assertSee(e(route('frontend.scoring.workspace', ['event' => $event, 'schedule_source' => 'working', 'venue' => $venue->id])), false);
        }
        foreach ([$boys, $girls] as $draw) {
            $page->assertSee(route('public.roundrobin.show', $draw), false)
                ->assertSee(e(route('frontend.scoring.workspace', ['event' => $event, 'draw' => $draw->id])), false);
        }

        $assignment->update(['venue_id' => $venues->first()->id]);
        $restricted = $this->get(route('events.show', $event))->assertOk();
        $this->assertSame([$venues->first()->id], $restricted->viewData('scoringVenues')->pluck('id')->all());
        $restricted->assertDontSee($venues->last()->name);
        $this->get(route('frontend.scoring.workspace', ['event' => $event, 'venue' => $venues->last()->id]))->assertForbidden();

        auth()->forgetGuards();
        $this->get(route('events.show', $event))->assertOk()->assertDontSee('Score fixtures by venue')
            ->assertDontSee('event-draw-score"', false)->assertDontSee($venues->first()->name)
            ->assertSee('draw-cobalt is-scheduled', false)->assertSee('draw-plum is-scheduled', false);
        $this->assertDatabaseCount('order_of_plays', 7);
        $this->assertDatabaseCount('fixture_results', 0);
    }
}
