<?php

namespace Tests\Feature;

use App\Models\Event;
use App\Models\EventType;
use App\Models\HostEventApplication;
use App\Models\RankType;
use App\Models\Series;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class PublicCtrApprovedBadgeTest extends TestCase
{
    use RefreshDatabase;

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
