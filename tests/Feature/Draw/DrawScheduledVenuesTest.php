<?php

namespace Tests\Feature\Draw;

use App\Models\{Draw, Event, Fixture, OrderOfPlay, Venue};
use App\Services\Scheduling\DrawScheduledVenues;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class DrawScheduledVenuesTest extends TestCase
{
    use RefreshDatabase;

    public function test_working_schedule_venues_are_deduplicated_and_isolated_by_event_and_draw(): void
    {
        $event = Event::factory()->create();
        $first = Draw::factory()->create(['event_id' => $event->id]);
        $second = Draw::factory()->create(['event_id' => $event->id]);
        $foreign = Draw::factory()->create(['event_id' => Event::factory()->create()->id]);
        $alpha = Venue::forceCreate(['name' => 'Alpha courts']);
        $beta = Venue::forceCreate(['name' => 'Beta courts']);
        $other = Venue::forceCreate(['name' => 'Foreign courts']);
        foreach ([[$first, $beta], [$first, $alpha], [$first, $alpha], [$second, $beta], [$foreign, $other]] as [$draw, $venue]) {
            $fixture = Fixture::factory()->create(['draw_id' => $draw->id]);
            OrderOfPlay::create(['draw_id' => $draw->id, 'fixture_id' => $fixture->id, 'venue_id' => $venue->id,
                'court' => '1', 'time' => '2026-12-01 09:00:00', 'duration_minutes' => 60]);
        }
        $unscheduled = Fixture::factory()->create(['draw_id' => $first->id]);
        OrderOfPlay::create(['draw_id' => $first->id, 'fixture_id' => $unscheduled->id, 'venue_id' => $other->id, 'court' => '1']);

        $summary = app(DrawScheduledVenues::class)->forEvent($event);

        $this->assertSame(['Alpha courts', 'Beta courts'], $summary[$first->id]->all());
        $this->assertSame(['Beta courts'], $summary[$second->id]->all());
        $this->assertFalse($summary->has($foreign->id));
        $this->assertSame(0, $first->venues()->count());
    }
}
