<?php

namespace Tests\Feature;

use App\Models\CalendarRegion;
use App\Models\Event;
use App\Models\EventAdmin;
use App\Models\Series;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class TournamentListVisibilityTest extends TestCase
{
    use RefreshDatabase;

    public function test_home_only_renders_published_series_and_accessible_event_controls(): void
    {
        $published = Series::factory()->create([
            'name' => 'Published Cape Series',
            'leaderboard_published' => true,
        ]);
        $draft = Series::factory()->create([
            'name' => 'Private Draft Series',
            'leaderboard_published' => false,
        ]);

        $this->get(route('home'))
            ->assertOk()
            ->assertSee('Upcoming events')
            ->assertSee('Event period')
            ->assertSee('All regions')
            ->assertSee('Winelands')
            ->assertSee('Metropole')
            ->assertSee('Northern Cape')
            ->assertSee('Eden')
            ->assertDontSee('Rwanda')
            ->assertSee('Published Cape Series')
            ->assertDontSee('Private Draft Series')
            ->assertViewHas('rankingLinks', fn ($links) => $links->pluck('name')->all() === [$published->name]);
    }

    public function test_region_filters_compose_with_visibility_period_and_search(): void
    {
        $attributes = ['start_date' => today()->addWeek(), 'end_date' => today()->addWeek()];
        $eden = Event::factory()->create($attributes + ['name' => 'Open Eden', 'calendar_region' => 'eden']);
        $metropole = Event::factory()->create($attributes + ['name' => 'Open Metropole', 'calendar_region' => 'metropole']);
        $unassigned = Event::factory()->create($attributes + ['name' => 'Open Unassigned']);
        $draft = Event::factory()->unpublished()->create($attributes + ['name' => 'Open Draft', 'calendar_region' => 'eden']);
        Event::factory()->create($attributes + ['name' => 'Invitational Eden', 'calendar_region' => 'eden']);
        Event::factory()->create([
            'name' => 'Open Eden Past',
            'calendar_region' => 'eden',
            'start_date' => today()->subWeek(),
            'end_date' => today()->subWeek(),
        ]);

        $filters = ['period' => 'upcoming', 'search' => 'Open'];

        $this->getJson(route('home.events.get', $filters + ['region' => 'eden']))
            ->assertOk()
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('data.0.id', $eden->id)
            ->assertJsonPath('data.0.calendar_region_label', 'Eden');

        $this->getJson(route('home.events.get', $filters))
            ->assertOk()
            ->assertJsonPath('meta.total', 3)
            ->assertJsonFragment(['id' => $metropole->id])
            ->assertJsonFragment(['id' => $unassigned->id]);

        $admin = User::factory()->create();
        EventAdmin::create(['event_id' => $draft->id, 'user_id' => $admin->id]);

        $this->actingAs($admin)->getJson(route('home.events.get', $filters + ['region' => 'eden']))
            ->assertOk()
            ->assertJsonPath('meta.total', 2)
            ->assertJsonFragment(['id' => $draft->id]);
    }

    public function test_calendar_reads_added_renamed_and_inactive_regions_from_the_directory(): void
    {
        $region = CalendarRegion::query()->create([
            'slug' => 'garden-route',
            'name' => 'Garden Route',
            'is_active' => true,
        ]);
        $event = Event::factory()->create(['calendar_region' => $region->slug]);
        Event::factory()->create(['calendar_region' => 'eden']);
        $filter = ['region' => $region->slug, 'period' => 'all'];

        $this->get(route('home'))->assertOk()->assertSee('Garden Route');
        $region->update(['name' => 'Garden Route Tennis']);

        $this->getJson(route('home.events.get', $filter))
            ->assertOk()
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('data.0.id', $event->id)
            ->assertJsonPath('data.0.calendar_region_label', 'Garden Route Tennis');

        $region->update(['is_active' => false]);

        $this->get(route('home'))->assertOk()->assertDontSee('Garden Route Tennis');
        $this->getJson(route('home.events.get', $filter))
            ->assertOk()
            ->assertJsonPath('meta.total', 2)
            ->assertJsonFragment(['id' => $event->id]);
        $this->assertSame('garden-route', $event->fresh()->calendar_region);
    }

    public function test_guest_only_sees_published_tournaments_on_the_front_page_list(): void
    {
        $published = Event::factory()->create(['name' => 'Published Tournament']);
        $draft = Event::factory()->unpublished()->create(['name' => 'Private Draft Tournament']);

        $response = $this->getJson(route('home.events.get', ['period' => 'all']));

        $response->assertOk()
            ->assertJsonFragment(['id' => $published->id])
            ->assertJsonMissing(['id' => $draft->id])
            ->assertJsonPath('meta.total', 1)
            ->assertJsonMissingPath('data.0.signUp')
            ->assertJsonMissingPath('data.0.published')
            ->assertJsonMissingPath('data.0.status');

        $this->assertArrayNotHasKey('admin_status', $response->json('data.0'));
    }

    public function test_legacy_home_event_route_returns_the_public_paginated_feed(): void
    {
        Event::factory()->count(21)->create(['name' => 'Matching Tournament']);
        $draft = Event::factory()->unpublished()->create(['name' => 'Matching Private Draft']);
        $other = Event::factory()->create(['name' => 'Unrelated Tournament']);
        $query = ['period' => 'all', 'search' => 'Matching', 'page' => 2];

        $this->assertSame('/events/ajax/home', route('events.ajax.home', [], false));
        $canonical = $this->getJson(route('home.events.get', $query))->assertOk();

        $this->getJson(route('events.ajax.home', $query))
            ->assertOk()
            ->assertExactJson($canonical->json())
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('meta.current_page', 2)
            ->assertJsonPath('meta.total', 21)
            ->assertJsonMissing(['id' => $draft->id])
            ->assertJsonMissing(['id' => $other->id])
            ->assertJsonMissingPath('data.0.admin_status');
    }

    public function test_event_feed_is_paginated_and_reports_exact_totals(): void
    {
        Event::factory()->count(25)->create();

        $firstPage = $this->getJson(route('home.events.get', ['period' => 'all']));
        $firstPage->assertOk()
            ->assertJsonCount(20, 'data')
            ->assertJsonPath('meta.current_page', 1)
            ->assertJsonPath('meta.last_page', 2)
            ->assertJsonPath('meta.total', 25);

        $this->getJson(route('home.events.get', ['period' => 'all', 'page' => 2]))
            ->assertOk()
            ->assertJsonCount(5, 'data')
            ->assertJsonPath('meta.current_page', 2)
            ->assertJsonPath('meta.total', 25);
    }

    public function test_event_remains_upcoming_until_its_end_date_has_passed(): void
    {
        $ongoing = Event::factory()->create([
            'name' => 'Ongoing Week Tournament',
            'start_date' => today()->subDays(3),
            'end_date' => today()->addDays(4),
        ]);
        $ended = Event::factory()->create([
            'name' => 'Ended Tournament',
            'start_date' => today()->subDays(8),
            'end_date' => today()->subDay(),
        ]);

        $this->getJson(route('home.events.get', ['period' => 'upcoming']))
            ->assertOk()
            ->assertJsonFragment(['id' => $ongoing->id])
            ->assertJsonMissing(['id' => $ended->id]);

        $this->getJson(route('home.events.get', ['period' => 'past']))
            ->assertOk()
            ->assertJsonFragment(['id' => $ended->id])
            ->assertJsonMissing(['id' => $ongoing->id]);
    }

    public function test_assigned_admin_sees_their_draft_but_not_another_tournament_draft(): void
    {
        $admin = User::factory()->create();
        $assignedDraft = Event::factory()->unpublished()->create([
            'name' => 'Assigned Draft',
            'start_date' => now()->addMonth(),
            'deadline' => 0,
        ]);
        $otherDraft = Event::factory()->unpublished()->create(['name' => 'Other Draft']);
        EventAdmin::create(['event_id' => $assignedDraft->id, 'user_id' => $admin->id]);

        $response = $this->actingAs($admin)
            ->getJson(route('home.events.get', ['period' => 'all']));

        $response->assertOk()
            ->assertJsonFragment(['id' => $assignedDraft->id])
            ->assertJsonMissing(['id' => $otherDraft->id])
            ->assertJsonMissing(['publication' => 'Unpublished'])
            ->assertJsonMissing(['entries' => 'Sign-up open'])
            ->assertJsonMissingPath('data.0.admin_status');
    }

    public function test_super_user_sees_all_draft_tournaments(): void
    {
        Role::findOrCreate('super-user');
        $superUser = User::factory()->create()->assignRole('super-user');
        $firstDraft = Event::factory()->unpublished()->create([
            'start_date' => now()->addMonth(),
            'deadline' => 0,
        ]);
        $secondDraft = Event::factory()->unpublished()->create([
            'start_date' => now()->addMonth(),
            'deadline' => 0,
        ]);

        $response = $this->actingAs($superUser)
            ->getJson(route('home.events.get', ['period' => 'all']));

        $response->assertOk()
            ->assertJsonFragment(['id' => $firstDraft->id])
            ->assertJsonFragment(['id' => $secondDraft->id])
            ->assertJsonMissing(['publication' => 'Unpublished'])
            ->assertJsonMissing(['entries' => 'Sign-up open'])
            ->assertJsonMissingPath('data.0.admin_status');
    }

    public function test_admin_sees_publication_status_on_visible_tournaments(): void
    {
        Role::findOrCreate('admin');
        $admin = User::factory()->create()->assignRole('admin');
        $published = Event::factory()->create([
            'name' => 'Admin Visible Tournament',
            'start_date' => now()->addMonth(),
            'deadline' => 0,
        ]);

        $response = $this->actingAs($admin)
            ->getJson(route('home.events.get', ['period' => 'all']));

        $response->assertOk()
            ->assertJsonFragment(['id' => $published->id])
            ->assertJsonMissing(['publication' => 'Published'])
            ->assertJsonMissing(['entries' => 'Sign-up open'])
            ->assertJsonMissingPath('data.0.admin_status');
    }

    public function test_unassigned_admin_cannot_open_an_unpublished_tournament_directly(): void
    {
        Role::findOrCreate('admin');
        $admin = User::factory()->create()->assignRole('admin');
        $draft = Event::factory()->unpublished()->create();

        $this->actingAs($admin)
            ->get(route('events.show', $draft))
            ->assertNotFound();
    }
}
