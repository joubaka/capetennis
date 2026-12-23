<?php

namespace Tests\Feature;

use App\Models\CalendarRegion;
use App\Models\Event;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class CalendarRegionAdministrationTest extends TestCase
{
    use RefreshDatabase;

    public function test_calendar_region_management_requires_super_admin_access(): void
    {
        Role::findOrCreate('admin');
        $admin = User::factory()->create()->assignRole('admin');
        $region = CalendarRegion::query()->where('slug', 'eden')->firstOrFail();

        $this->getJson(route('superadmin.calendar-regions.index'))->assertUnauthorized();
        $this->actingAs($admin)->get(route('superadmin.calendar-regions.index'))->assertForbidden();
        $this->postJson(route('superadmin.calendar-regions.store'), ['name' => 'Central Cape'])->assertForbidden();
        $this->patchJson(route('superadmin.calendar-regions.update', $region), [
            'name' => 'Renamed Eden',
            'is_active' => false,
        ])->assertForbidden();

        $this->assertDatabaseMissing('calendar_regions', ['slug' => 'central-cape']);
        $this->assertDatabaseHas('calendar_regions', ['slug' => 'eden', 'name' => 'Eden', 'is_active' => true]);
    }

    public function test_super_admin_can_add_rename_deactivate_and_reactivate_a_region_with_a_stable_link(): void
    {
        Role::findOrCreate('super-user');
        $this->actingAs(User::factory()->create()->assignRole('super-user'));

        $this->assertSame([
            'winelands' => 'Winelands',
            'metropole' => 'Metropole',
            'northern-cape' => 'Northern Cape',
            'eden' => 'Eden',
        ], CalendarRegion::activeOptions());

        $index = route('superadmin.calendar-regions.index');
        $store = route('superadmin.calendar-regions.store');
        $this->get($index)->assertOk()->assertSee('Add a region')->assertSee('Northern Cape');

        $this->from($index)->post($store, ['name' => 'Central Cape'])->assertRedirect($index)->assertSessionHasNoErrors();
        $region = CalendarRegion::query()->where('slug', 'central-cape')->firstOrFail();
        $this->assertSame('Central Cape', CalendarRegion::activeOptions()['central-cape']);
        $event = Event::factory()->create(['calendar_region' => $region->slug]);

        $update = route('superadmin.calendar-regions.update', $region);
        $this->from($index)->patch($update, [
            'slug' => 'changed-by-request',
            'name' => 'Central District',
            'is_active' => '0',
        ])->assertRedirect($index)->assertSessionHasNoErrors();
        $this->assertDatabaseHas('calendar_regions', ['slug' => 'central-cape', 'name' => 'Central District', 'is_active' => false]);
        $this->assertArrayNotHasKey('central-cape', CalendarRegion::activeOptions());
        $this->assertSame('central-cape', $event->fresh()->calendar_region);

        $this->from($index)->patch($update, [
            'name' => 'Central District',
            'is_active' => '1',
        ])->assertRedirect($index)->assertSessionHasNoErrors();
        $this->assertSame('Central District', CalendarRegion::activeOptions()['central-cape']);
    }

    public function test_super_admin_cannot_create_a_duplicate_or_reserved_calendar_link(): void
    {
        Role::findOrCreate('super-user');
        $this->actingAs(User::factory()->create()->assignRole('super-user'));

        $store = route('superadmin.calendar-regions.store');
        $this->postJson($store, ['name' => 'All'])->assertUnprocessable()->assertJsonValidationErrors('slug');
        $this->postJson($store, ['name' => 'Northern-Cape'])->assertUnprocessable()->assertJsonValidationErrors('slug');
        $this->assertDatabaseCount('calendar_regions', 4);
    }
}
