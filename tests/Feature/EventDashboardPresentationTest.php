<?php

namespace Tests\Feature;

use App\Models\{Draw, Event, EventType, Fixture, OrderOfPlay, Registration, User, Venue};
use App\Support\IndividualEventDashboard;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\{DB, Gate, Mail, Queue};
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class EventDashboardPresentationTest extends TestCase
{
    use RefreshDatabase;

    public function test_undated_private_draft_is_not_labelled_in_progress_on_admin_home(): void
    {
        [$event] = $this->scenario();
        $event->update(['start_date' => null, 'end_date' => null, 'published' => false, 'signUp' => false, 'status' => 'draft']);
        $this->get(route('backend.dashboard'))->assertOk()->assertSee('Dates not set')->assertDontSee('In progress');
        $this->assertFalse($event->fresh()->published);
        $this->assertNull($event->fresh()->start_date);
    }

    private function scenario(): array
    {
        Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);
        $actor = User::factory()->create()->assignRole('admin');
        $type = EventType::forceCreate(['id' => 203, 'name' => 'Individual', 'type' => EventType::INDIVIDUAL]);
        $event = Event::factory()->create(['eventType' => $type->id, 'results_published' => false, 'published' => false]);
        DB::table('event_admins')->insert(['event_id' => $event->id, 'user_id' => $actor->id]);
        $this->actingAs($actor);

        return [$event, $actor];
    }

    public function test_individual_dashboard_is_event_scoped_read_only_and_preserves_existing_actions(): void
    {
        [$event] = $this->scenario();
        Mail::fake(); Queue::fake();
        $draw = Draw::factory()->create(['event_id' => $event->id, 'published' => false]);
        Draw::factory()->create(['event_id' => $event->id, 'published' => false]);
        $fixture = Fixture::factory()->create(['draw_id' => $draw->id, 'winner_registration' => null]);
        Fixture::factory()->create(['draw_id' => $draw->id, 'winner_registration' => null]);
        $venue = Venue::forceCreate(['name' => 'Synthetic dashboard courts']);
        OrderOfPlay::create(['draw_id' => $draw->id, 'fixture_id' => $fixture->id, 'venue_id' => $venue->id, 'court' => '1', 'time' => '2026-12-12 08:00:00']);
        $foreign = Draw::factory()->create(['event_id' => Event::factory()->create(['eventType' => $event->eventType])->id]);
        Fixture::factory()->create(['draw_id' => $foreign->id]);
        $before = $event->fresh()->getAttributes();
        $bookings = DB::table('order_of_plays')->get()->toJson();
        $response = $this->get(route('admin.events.overview', $event))->assertOk();
        if ($directory = getenv('EVENT_DASHBOARD_SNAPSHOT_DIR')) file_put_contents($directory.'/individual-overview.html', $response->getContent());
        $response->assertSee('data-event-dashboard-profile="individual"', false)
            ->assertSee('1 of 2 draws have fixtures')
            ->assertSee('1 saved match time · 2 fixtures in total')
            ->assertSee('0 draws marked published')
            ->assertSee('Final positions: private')
            ->assertSee('action="'.route('result.publish', $event).'"', false)
            ->assertDontSee('Nominations &amp; invitations', false)
            ->assertDontSee('Clothing setup');
        foreach (['admin.events.entries.new', 'headOffice.show', 'backend.event-venue-schedule.index', 'admin.events.results.individual'] as $route) {
            $response->assertSee(route($route, $event), false);
        }
        $this->assertLessThan(strpos($response->getContent(), 'id="individual-tournament-progress"'), strpos($response->getContent(), 'Needs attention'));
        $this->assertSame($before, $event->fresh()->getAttributes());
        $this->assertSame($bookings, DB::table('order_of_plays')->get()->toJson());
        $this->assertDatabaseCount('fixtures', 3);
        $this->assertDatabaseCount('fixture_results', 0);
        Mail::assertNothingSent(); Queue::assertNothingPushed();
        $this->get(route('admin.events.overview', $foreign->event))->assertForbidden();
    }

    public function test_null_time_and_automatic_bye_do_not_claim_saved_times_or_scheduling_completion(): void
    {
        [$event] = $this->scenario();
        $draw = Draw::factory()->create(['event_id' => $event->id]);
        $registration = Registration::factory()->create();
        $bye = Fixture::factory()->create(['draw_id' => $draw->id, 'stage' => 'MAIN', 'registration1_id' => $registration->id, 'registration2_id' => null, 'winner_registration' => $registration->id]);
        $venue = Venue::forceCreate(['name' => 'Synthetic bye court']);
        OrderOfPlay::create(['draw_id' => $draw->id, 'fixture_id' => $bye->id, 'venue_id' => $venue->id, 'court' => '1', 'time' => null]);
        $data = app(IndividualEventDashboard::class)->forEvent($event, ['counts' => ['entries' => 1]]);
        $this->assertSame(0, $data['scheduled_matches']);
        $this->assertSame(1, $data['matches']);
        $this->assertNull($data['next']);
        $this->get(route('admin.events.overview', $event))->assertOk()
            ->assertSee('0 saved match times · 1 fixture in total')
            ->assertSee('Automatic byes need no court time.')
            ->assertDontSee('Schedule complete');
    }

    public function test_progress_shortcuts_keep_the_existing_separate_view_and_management_gates(): void
    {
        [$event] = $this->scenario();
        $data = app(IndividualEventDashboard::class)->forEvent($event, ['counts' => []]);
        Gate::define('event-draw.view', fn () => true);
        Gate::define('event.manage', fn () => false);
        $html = view('backend.event.individual.progress', ['event' => $event, 'dashboard' => $data])->render();
        $this->assertStringContainsString(route('headOffice.show', $event), $html);
        $this->assertStringNotContainsString(route('backend.event-venue-schedule.index', $event), $html);
        Gate::define('event-draw.view', fn () => false);
        Gate::define('event.manage', fn () => true);
        $html = view('backend.event.individual.progress', ['event' => $event, 'dashboard' => $data])->render();
        $this->assertStringNotContainsString(route('headOffice.show', $event), $html);
        $this->assertStringContainsString(route('backend.event-venue-schedule.index', $event), $html);
    }

    public function test_legacy_compatibility_navigation_remains_available_and_keeps_existing_permission_gates(): void
    {
        [$event] = $this->scenario();
        foreach ([10, 11, 12] as $legacy) {
            $event->eventType = $legacy;
            $event->setRelation('eventTypeModel', null);
            $html = view('backend.event.partials.workspace-nav', ['event' => $event])->render();
            $this->assertStringContainsString(route('eventAdmin.show', $event), $html);
            $this->assertStringContainsString('Existing tournament tools', $html);
            $this->assertStringContainsString('Administration', $html);
        }
        $this->actingAs(User::factory()->create());
        $html = view('backend.event.partials.workspace-nav', ['event' => $event])->render();
        $this->assertStringNotContainsString(route('eventAdmin.show', $event), $html);
    }
}
