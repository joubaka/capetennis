<?php

namespace Tests\Feature;

use App\Models\Event;
use App\Models\EventType;
use App\Models\HostEventApplication;
use App\Models\PlatformAuditLog;
use App\Models\RankType;
use App\Models\Series;
use App\Models\User;
use App\Services\Draw\CtrCertificationStatus;
use App\Services\Draw\CtrPublicApproval;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class PublicCtrApprovedBadgeTest extends TestCase
{
    use RefreshDatabase;

    public function test_overview_and_bulk_rating_ids_follow_exclusions_even_for_certified_events(): void
    {
        DB::table('eventtypes')->updateOrInsert(['id' => 1], ['name' => 'Individual tournament', 'type' => EventType::INDIVIDUAL]);
        $event = Event::factory()->create(['name' => 'Regional Trials']);
        $past = Event::factory()->create(['name' => 'Older Trials', 'start_date' => today()->subDays(3), 'end_date' => today()->subDay()]);
        $draft = Event::factory()->unpublished()->create(['name' => 'Draft Trials']);
        // Before exclusions existed, removing approval stored false.
        $event->ctrPublicApproval()->forceCreate(['approved' => false, 'updated_by' => 1]);
        $url = route('backend.events.ctr-public-approval', $event);
        $overview = route('backend.events.ctr-approvals');
        Role::findOrCreate('admin', 'web');
        $this->actingAs(User::factory()->create()->assignRole('admin'))->get($overview)->assertForbidden();
        Role::findOrCreate('super-user', 'web');
        $this->actingAs(User::factory()->create()->assignRole('super-user'));
        $this->get($overview)->assertOk()->assertSee($event->name)->assertSee('Not CTR Approved')
            ->assertSee('Counts for CTR')->assertSee('Unpublished · excluded')->assertDontSee($past->name);
        $this->get($overview.'?period=all&search=Older')->assertOk()->assertSee($past->name)->assertDontSee($event->name);
        $status = app(CtrCertificationStatus::class);
        $ids = [$event->id, $past->id, $draft->id];
        $this->assertSame([$event->id, $past->id], $status->approvedEventIds($ids));
        $this->post(route('backend.ctr-planner.certify', $event), ['certified' => true])->assertRedirect();
        $this->putJson($url, ['mode' => 'excluded', 'expected' => 'automatic'])->assertOk()
            ->assertJsonPath('mode', 'excluded')->assertJsonPath('approved', false);
        $this->putJson($url, ['mode' => 'approved', 'expected' => 'automatic'])->assertConflict();
        $this->assertTrue($event->fresh()->isCtrCertified());
        $this->assertSame([$past->id], $status->approvedEventIds($ids));
        $this->get(route('events.show', $event))->assertOk()->assertDontSee('aria-label="CTR Approved"', false);
        $this->putJson($url, ['mode' => 'automatic', 'expected' => 'excluded'])->assertOk()->assertJsonPath('approved', true);
        $this->assertSame([$event->id], $status->approvedEventIds([$event->id]));
    }

    public function test_super_user_can_approve_a_team_event_without_certifying_the_planner(): void
    {
        DB::table('eventtypes')->updateOrInsert(['id' => 2], ['name' => 'Team', 'type' => EventType::TEAM]);
        $event = Event::factory()->create(['name' => 'Team Academy Open', 'eventType' => 2, 'published' => true]);
        $other = Event::factory()->create(['name' => 'Second Academy Open', 'eventType' => 2, 'published' => true]);
        $url = route('backend.events.ctr-public-approval', $event);
        $this->putJson($url, ['mode' => 'approved', 'expected' => 'automatic'])->assertUnauthorized();
        Role::findOrCreate('admin', 'web');
        $admin = User::factory()->create()->assignRole('admin');
        $event->admins()->attach($admin);
        $this->actingAs($admin)->putJson($url, ['mode' => 'approved', 'expected' => 'automatic'])->assertForbidden();
        $this->get(route('backend.events.edit', $event))->assertOk()->assertDontSee('Not CTR Approved');

        Role::findOrCreate('super-user', 'web');
        $actor = User::factory()->create()->assignRole('super-user');
        $this->actingAs($actor)->get(route('backend.events.edit', $event))->assertOk()
            ->assertSee('Not CTR Approved')->assertSee($url);
        $this->putJson($url, ['mode' => 'approved', 'expected' => 'automatic', 'event_id' => $other->id])->assertUnprocessable();
        $this->putJson($url, ['mode' => 'yes', 'expected' => 'automatic'])->assertUnprocessable();
        $this->putJson($url, ['mode' => 'automatic', 'expected' => 'automatic'])->assertOk();
        $this->assertDatabaseCount('ctr_public_approvals', 0);
        $this->putJson($url, ['mode' => 'approved', 'expected' => 'automatic'])->assertOk()->assertJsonPath('approved', true);
        $this->putJson($url, ['mode' => 'approved', 'expected' => 'automatic'])->assertOk();
        $this->assertDatabaseCount('ctr_public_approvals', 1);
        $this->assertDatabaseMissing('ctr_event_certifications', ['event_id' => $event->id]);
        $this->assertFalse($event->isCtrCertified());
        $audit = PlatformAuditLog::forAction('event.ctr_public_approval_changed')->forSubject('Event', $event->id);
        $change = (clone $audit)->sole();
        $this->assertEquals($actor->id, $change->user_id);
        $this->assertSame(['mode' => 'automatic'], $change->before);
        $this->assertSame(['mode' => 'approved'], $change->after);
        $this->assertSame('event_settings', $change->metadata['source']);
        $data = collect($this->getJson(route('home.events.get', ['period' => 'all']))->assertOk()->json('data'))->keyBy('id');
        $this->assertTrue($data[$event->id]['ctr_approved']);
        $this->assertFalse($data[$other->id]['ctr_approved']);
        $this->putJson($url, ['mode' => 'automatic', 'expected' => 'approved'])->assertOk();
        $this->assertSame(2, $audit->count());
        $this->assertFalse(app(CtrCertificationStatus::class)->approvedForPublic($event));
    }

    public function test_manual_approval_respects_publication_and_removal_preserves_automatic_approval(): void
    {
        DB::table('eventtypes')->updateOrInsert(['id' => 1], ['name' => 'Individual tournament', 'type' => EventType::INDIVIDUAL]);
        $event = Event::factory()->create(['name' => 'Regional Trials', 'eventType' => 1, 'published' => false]);
        Role::findOrCreate('super-user', 'web');
        $actor = User::factory()->create()->assignRole('super-user');
        $approval = app(CtrPublicApproval::class);
        $status = app(CtrCertificationStatus::class);
        $this->assertTrue($approval->set($event, $actor, 'approved', 'automatic'));
        $this->assertTrue($status->explicitlyApproved($event));
        $this->assertFalse($status->approvedForPublic($event));
        $event->update(['published' => true]);
        $this->assertTrue($approval->set($event, $actor, 'automatic', 'approved'));
        $this->assertFalse($status->explicitlyApproved($event));
        $this->assertTrue($status->approvedForPublic($event));
        $this->assertFalse($event->isCtrCertified());
        $actor->removeRole('super-user');
        $this->expectException(\Symfony\Component\HttpKernel\Exception\HttpException::class);
        $approval->set($event, $actor, 'approved', 'automatic');
    }

    public function test_approval_is_rolled_back_if_audit_is_rejected(): void
    {
        $event = Event::factory()->create(['name' => 'Academy Open', 'published' => true]);
        Role::findOrCreate('super-user', 'web');
        $actor = User::factory()->create()->assignRole('super-user');
        PlatformAuditLog::creating(fn (PlatformAuditLog $audit) => $audit->action !== 'event.ctr_public_approval_changed');

        $this->actingAs($actor)->putJson(route('backend.events.ctr-public-approval', $event), ['mode' => 'approved', 'expected' => 'automatic'])
            ->assertStatus(409);
        $this->assertDatabaseMissing('ctr_public_approvals', ['event_id' => $event->id]);
    }

    public function test_public_event_cards_and_information_show_the_same_approval_status(): void
    {
        DB::table('eventtypes')->updateOrInsert(['id' => 1], ['name' => 'Individual tournament', 'type' => EventType::INDIVIDUAL]);
        $trials = Event::factory()->create([
            'name' => 'West Coast Primary Schools Trials', 'eventType' => 1, 'published' => true,
        ]);
        DB::table('eventtypes')->insert(['id' => 123, 'name' => 'Another individual type', 'type' => EventType::INDIVIDUAL]);
        $regional = Event::factory()->create([
            'name' => 'Regional Junior Proewe', 'eventType' => 123, 'published' => true,
        ]);
        $type = RankType::create(['type' => RankType::WILSON_SERIES, 'name' => 'Wilson Series']);
        $series = Series::factory()->create(['name' => 'Junior Circuit', 'rank_type' => $type->id]);
        $wilson = Event::factory()->create([
            'name' => 'Junior Circuit Leg 1', 'eventType' => 1, 'series_id' => $series->id, 'published' => true,
        ]);
        $general = Event::factory()->create([
            'name' => 'Junior tournament with Wilson Series in the title', 'eventType' => 1, 'published' => true,
        ]);
        $hidden = Event::factory()->create([
            'name' => 'Unpublished Regional Trials', 'eventType' => 1, 'published' => false,
        ]);

        $data = collect($this->getJson(route('home.events.get', ['period' => 'all']))->assertOk()->json('data'))->keyBy('id');
        $this->assertTrue($data[$trials->id]['ctr_approved']);
        $this->assertTrue($data[$regional->id]['ctr_approved']);
        $this->assertTrue($data[$wilson->id]['ctr_approved']);
        $this->assertFalse($data[$general->id]['ctr_approved']);
        $this->assertFalse($data->has($hidden->id));
        $this->view('templates.homeEventTemplate')
            ->assertSee('event-ctr-approved flex-shrink-0 d-none', false)
            ->assertSee('aria-label="CTR Approved"', false);
        $this->get(route('events.show', $trials))->assertOk()
            ->assertSee('aria-label="CTR Approved"', false)
            ->assertDontSee('event-ctr-approved flex-shrink-0 d-none', false);
        $this->get(route('events.show', $general))->assertOk()->assertDontSee('CTR Approved');
        $this->assertFalse($trials->isCtrCertified());
        $this->assertFalse($wilson->isCtrCertified());

        Role::findOrCreate('super-user', 'web');
        $this->actingAs(User::factory()->create()->assignRole('super-user'));
        $this->getJson(route('home.events.get', ['period' => 'all', 'search' => $hidden->name]))
            ->assertOk()->assertJsonPath('data.0.ctr_approved', false);
    }

    public function test_a_linked_academy_event_requires_its_own_review_even_with_a_trial_title(): void
    {
        DB::table('eventtypes')->updateOrInsert(['id' => 1], ['name' => 'Individual tournament', 'type' => EventType::INDIVIDUAL]);
        $academy = Event::factory()->create([
            'name' => 'Junior Trials', 'eventType' => 1, 'published' => true,
        ]);
        $reviewer = User::factory()->create();
        HostEventApplication::create([
            'user_id' => $reviewer->id, 'submission_token' => (string) Str::uuid(), 'event_name' => 'Junior Trials',
            'academy' => 'Fictional Tennis School', 'contact_name' => 'Example Coach', 'email' => 'coach@example.test',
            'phone' => '0000000000', 'town' => 'Example Town', 'venue' => 'Example Courts',
            'start_date' => '2027-01-10', 'end_date' => '2027-01-10', 'courts' => 2, 'requested_categories' => [],
            'status' => 'approved', 'reviewed_by' => $reviewer->id, 'reviewed_at' => now(), 'event_id' => $academy->id,
        ]);

        $route = route('home.events.get', ['period' => 'all', 'search' => 'Junior Trials']);
        $this->getJson($route)->assertOk()->assertJsonPath('data.0.ctr_approved', false);
        $this->get(route('events.show', $academy))->assertOk()->assertDontSee('CTR Approved');

        Role::findOrCreate('super-user', 'web');
        $this->actingAs($reviewer->assignRole('super-user'))
            ->post(route('backend.ctr-planner.certify', $academy), ['certified' => true])->assertRedirect();
        $this->getJson($route)->assertOk()->assertJsonPath('data.0.ctr_approved', true);
        $this->get(route('events.show', $academy))->assertOk()->assertSee('CTR Approved');
    }
}
