<?php

namespace Tests\Feature;

use App\Models\CalendarRegion;
use App\Models\Event;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class EventCalendarRegionSettingsTest extends TestCase
{
    use RefreshDatabase;

    public function test_an_assigned_admin_can_set_and_clear_only_their_events_calendar_region(): void
    {
        Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);
        $admin = User::factory()->create()->assignRole('admin');
        $event = Event::factory()->unpublished()->closedSignUp()->create(['calendar_region' => 'eden']);
        $unassignedEvent = Event::factory()->create(['calendar_region' => 'winelands']);
        $event->admins()->attach($admin);

        $this->actingAs($admin)
            ->patchJson(route('admin.events.settings.update', $unassignedEvent), ['calendar_region' => 'metropole'])
            ->assertForbidden();
        $this->assertSame('winelands', $unassignedEvent->fresh()->calendar_region);

        $updateUrl = route('admin.events.settings.update', $event);
        $this->patchJson($updateUrl, ['calendar_region' => 'rwanda'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('calendar_region');
        $this->patchJson($updateUrl, ['calendar_region' => 'METROPOLE'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('calendar_region');
        $this->assertSame('eden', $event->fresh()->calendar_region);

        $this->patchJson($updateUrl, ['calendar_region' => 'metropole'])->assertOk();
        $this->assertSame('metropole', $event->fresh()->calendar_region);

        CalendarRegion::query()->where('slug', 'metropole')->update(['is_active' => false]);
        $this->patchJson($updateUrl, ['name' => 'Updated event'])->assertOk();
        $this->assertSame('metropole', $event->fresh()->calendar_region);

        $this->patchJson($updateUrl, ['calendar_region' => null])->assertOk();
        $event->refresh();
        $this->assertNull($event->calendar_region);
        $this->assertFalse($event->published);
        $this->assertFalse($event->signUp);
        $this->assertSame([$admin->id], $event->admins()->pluck('users.id')->all());

        $this->patchJson($updateUrl, ['calendar_region' => 'metropole'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('calendar_region');
        $this->assertNull($event->fresh()->calendar_region);
    }
}
