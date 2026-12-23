<?php

namespace Tests\Feature;

use App\Models\Event;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class DefaultExistingEventCalendarRegionsTest extends TestCase
{
    use RefreshDatabase;

    public function test_backfill_assigns_all_existing_events_without_a_calendar_region(): void
    {
        $future = Event::factory()->create(['start_date' => today()->addDays(7), 'end_date' => today()->addDays(8)]);
        $past = Event::factory()->create(['start_date' => today()->subDays(8), 'end_date' => today()->subDays(7)]);
        $undated = Event::factory()->unpublished()->create(['start_date' => null, 'end_date' => null]);
        $classified = Event::factory()->create(['calendar_region' => 'metropole']);

        $migration = require database_path('migrations/2026_12_23_130000_default_existing_event_calendar_regions_to_winelands.php');
        $migration->up();

        foreach ([$future, $past, $undated] as $event) {
            $this->assertSame('winelands', $event->fresh()->calendar_region);
        }
        $this->assertSame('metropole', $classified->fresh()->calendar_region);
        $this->assertFalse($undated->fresh()->published);
        $this->assertNull(Event::factory()->create()->fresh()->calendar_region);
    }
}
