<?php

namespace Tests\Feature;

use App\Models\{Event, EventType, User};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class EventAdminPickerPrivacyTest extends TestCase
{
    use RefreshDatabase;

    private function admin(): User
    {
        Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);
        return User::factory()->create(['name' => 'AAAA organiser'])->assignRole('admin');
    }

    private function event(User $admin): Event
    {
        if (!EventType::find(1)) EventType::forceCreate(['id' => 1, 'name' => 'Individual', 'type' => EventType::INDIVIDUAL]);
        $event = Event::factory()->create(['eventType' => 1]);
        $event->admins()->attach($admin->id);
        return $event;
    }

    public function test_create_picker_shows_administrators_without_exposing_parent_directory_or_contact_emails(): void
    {
        $admin = $this->admin();
        $otherAdmin = $this->admin();
        $parent = User::factory()->create(['name' => 'Synthetic private parent', 'email' => 'private-parent@example.test']);
        $this->actingAs($admin);
        $response = $this->get(route('backend.events.create'))->assertOk();
        $candidates = $response->viewData('users');
        $this->assertTrue($candidates->contains('id', $otherAdmin->id));
        $this->assertFalse($candidates->contains('id', $parent->id));
        foreach ($candidates as $candidate) $this->assertArrayNotHasKey('email', $candidate->getAttributes());
        $response->assertDontSee($parent->name)->assertDontSee($parent->email)->assertDontSee($otherAdmin->email);
    }

    public function test_edit_picker_is_bounded_and_keeps_existing_legacy_assignments_without_role_grants(): void
    {
        $admin = $this->admin(); $event = $this->event($admin);
        $legacy = User::factory()->create(['name' => 'ZZZ retained legacy organiser']);
        $unrelated = User::factory()->create(['name' => 'Unrelated parent', 'email' => 'unrelated-parent@example.test']);
        $event->admins()->attach($legacy->id);
        User::factory()->count(205)->create()->each(fn ($user) => $user->assignRole('admin'));
        $this->actingAs($admin);
        $response = $this->get(route('backend.events.edit', $event))->assertOk();
        $candidates = $response->viewData('users');
        $this->assertLessThanOrEqual(201, $candidates->count());
        $this->assertTrue($candidates->contains('id', $legacy->id));
        $this->assertFalse($candidates->contains('id', $unrelated->id));
        $response->assertDontSee($unrelated->name)->assertDontSee($unrelated->email)->assertDontSee($legacy->email);
        $this->patchJson(route('backend.events.update', $event), [
            'name' => $event->name, 'eventType' => 1, 'entryFee' => 0, 'deadline' => 7,
            'admins' => [$admin->id, $legacy->id],
        ])->assertOk();
        $this->assertTrue($event->admins()->where('users.id', $legacy->id)->exists());
        $this->assertFalse($legacy->hasRole('admin'));
    }

    public function test_tampered_assignment_of_unrelated_nonadministrator_is_rejected_before_event_mutation(): void
    {
        $admin = $this->admin(); $event = $this->event($admin); $parent = User::factory()->create();
        $this->actingAs($admin);
        $before = $event->fresh()->getAttributes();
        $this->patchJson(route('backend.events.update', $event), [
            'name' => 'Rejected edit', 'eventType' => 1, 'entryFee' => 0, 'deadline' => 7,
            'admins' => [$admin->id, $parent->id],
        ])->assertUnprocessable()->assertJsonValidationErrors('admins');
        $this->assertSame($before, $event->fresh()->getAttributes());
        $this->post(route('backend.events.store'), [
            'name' => 'Rejected new event', 'eventType' => 1, 'entryFee' => 0, 'deadline' => 7,
            'admins' => [$parent->id],
        ])->assertSessionHasErrors('admins');
        $this->assertDatabaseCount('events', 1);
        $this->assertDatabaseCount('event_admins', 1);
        $this->assertFalse($parent->hasRole('admin'));
    }

    public function test_super_user_copy_picker_preserves_source_assignment_without_exposing_unrelated_accounts(): void
    {
        Role::firstOrCreate(['name' => 'super-user', 'guard_name' => 'web']);
        $super = User::factory()->create()->assignRole('super-user');
        $legacy = User::factory()->create(['name' => 'Assigned legacy organiser']);
        $source = $this->event($legacy);
        $parent = User::factory()->create(['name' => 'Private unrelated account']);
        $response = $this->actingAs($super)->get(route('admin.events.copy', $source))->assertOk();
        $this->assertTrue($response->viewData('users')->contains('id', $legacy->id));
        $this->assertFalse($response->viewData('users')->contains('id', $parent->id));
        $response->assertDontSee($parent->name)->assertDontSee($parent->email);
        $this->post(route('backend.events.store'), [
            'source_event_id' => $source->id, 'name' => 'Private copied event', 'eventType' => 1,
            'entryFee' => 0, 'deadline' => 7, 'admins' => [$legacy->id],
        ])->assertRedirect();
        $copy = Event::where('name', 'Private copied event')->sole();
        $this->assertTrue($copy->admins()->where('users.id', $legacy->id)->exists());
        $this->assertFalse($legacy->hasRole('admin'));
    }

    public function test_canonical_administrator_search_is_minimal_bounded_and_event_authorized(): void
    {
        $admin = $this->admin(); $event = $this->event($admin);
        $legacy = User::factory()->create(['name' => 'Legacy assigned account']);
        $parent = User::factory()->create(['name' => 'Unrelated private parent', 'email' => 'parent-private@example.test']);
        $event->admins()->attach($legacy->id);
        User::factory()->count(22)->create()->each(fn ($user) => $user->assignRole('admin'));
        $this->actingAs($admin);
        $response = $this->getJson(route('admin.events.settings.users', ['event' => $event, 'scope' => 'administrators']))
            ->assertOk()->assertJsonCount(20, 'results');
        foreach ($response->json('results') as $row) $this->assertSame(['id', 'text'], array_keys($row));
        $response->assertDontSee($parent->email)->assertDontSee($parent->name);
        $this->getJson(route('admin.events.settings.users', ['event' => $event, 'scope' => 'administrators', 'q' => 'Legacy assigned']))
            ->assertOk()->assertExactJson(['results' => [['id' => $legacy->id, 'text' => "{$legacy->name} (#{$legacy->id})"]]]);
        $this->getJson(route('admin.events.settings.users', ['event' => $event, 'scope' => 'administrators', 'q' => $parent->email]))
            ->assertOk()->assertExactJson(['results' => []]);
        $outsider = $this->admin();
        $this->actingAs($outsider)->getJson(route('admin.events.settings.users', ['event' => $event, 'scope' => 'administrators']))->assertForbidden();
    }

    public function test_canonical_admin_initial_options_exclude_director_and_scorer_accounts_and_their_emails(): void
    {
        $admin = $this->admin(); $event = $this->event($admin);
        $legacy = User::factory()->create(['name' => 'Retained administrator']);
        $director = User::factory()->create(['name' => 'Assigned director']);
        $scorer = User::factory()->create(['name' => 'Assigned scorer']);
        $event->admins()->attach($legacy->id);
        foreach ([[$director, 'hoof'], [$scorer, 'score-keeper']] as [$user, $role]) {
            DB::table('event_convenors')->insert(['event_id' => $event->id, 'user_id' => $user->id, 'role' => $role, 'created_at' => now(), 'updated_at' => now()]);
        }
        $response = $this->actingAs($admin)->get(route('admin.events.settings', $event))->assertOk();
        $document = new \DOMDocument;
        @$document->loadHTML($response->getContent());
        $xpath = new \DOMXPath($document);
        $options = $xpath->query('//select[@id="event-admins"]/option');
        $this->assertSame(2, $options->length);
        foreach ($options as $option) {
            $this->assertContains((int) $option->getAttribute('value'), [$admin->id, $legacy->id]);
            $this->assertStringNotContainsString('@', $option->textContent);
        }
        $this->assertCount(2, $response->viewData('adminUsers'));
        $response->assertSee("scope: 'administrators'", false);
    }

    public function test_canonical_forged_admin_assignment_is_rejected_before_any_event_or_staff_mutation(): void
    {
        $admin = $this->admin(); $event = $this->event($admin); $parent = User::factory()->create();
        $this->actingAs($admin);
        $beforeEvent = $event->fresh()->getAttributes();
        $beforeStaff = DB::table('event_convenors')->get()->toJson();
        $beforeAdmins = DB::table('event_admins')->get()->toJson();
        $this->patchJson(route('admin.events.settings.update', $event), [
            'name' => 'Rejected canonical mutation', 'admins' => [$parent->id], 'convenors' => [$parent->id], 'published' => false,
        ])->assertUnprocessable()->assertJsonValidationErrors('admins');
        $this->assertSame($beforeEvent, $event->fresh()->getAttributes());
        $this->assertSame($beforeStaff, DB::table('event_convenors')->get()->toJson());
        $this->assertSame($beforeAdmins, DB::table('event_admins')->get()->toJson());
        $this->assertFalse($parent->hasRole('admin'));
    }

    public function test_canonical_legacy_admin_retention_and_director_search_keep_existing_behavior(): void
    {
        $admin = $this->admin(); $event = $this->event($admin);
        $legacy = User::factory()->create(['name' => 'Legacy retained administrator']);
        $director = User::factory()->create(['name' => 'New director candidate', 'email' => 'director-candidate@example.test']);
        $event->admins()->attach($legacy->id);
        $this->actingAs($admin);
        $this->patchJson(route('admin.events.settings.update', $event), ['admins' => [$admin->id, $legacy->id]])->assertOk();
        $this->assertTrue($event->admins()->where('users.id', $legacy->id)->exists());
        $this->assertFalse($legacy->hasRole('admin'));
        $this->getJson(route('admin.events.settings.users', ['event' => $event, 'scope' => 'management', 'q' => $director->email]))
            ->assertOk()->assertExactJson(['results' => [['id' => $director->id, 'text' => "{$director->name} ({$director->email})"]]]);
    }
}
