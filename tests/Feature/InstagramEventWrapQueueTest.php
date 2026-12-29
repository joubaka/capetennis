<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\CategoryEvent;
use App\Models\CategoryEventRegistration;
use App\Models\CategoryResult;
use App\Models\Event;
use App\Models\EventType;
use App\Models\InstagramEventWrap;
use App\Models\Player;
use App\Models\Registration;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class InstagramEventWrapQueueTest extends TestCase
{
    use RefreshDatabase;

    protected function beforeRefreshingDatabase(): void
    {
        $this->assertTrue(DB::getDriverName() === 'sqlite' && DB::connection()->getDatabaseName() === ':memory:'
            || DB::getDriverName() === 'mysql' && DB::connection()->getDatabaseName() === 'ct_testing');
    }

    public function test_day_two_queue_waits_for_official_results_and_then_renders_one_private_draft(): void
    {
        Http::fake();
        $type = DB::table('eventtypes')->insertGetId(['type' => EventType::INDIVIDUAL, 'name' => 'Queue singles']);
        $event = Event::factory()->create([
            'eventType' => $type, 'name' => 'Queue Open', 'start_date' => '2026-12-17', 'end_date' => '2026-12-18',
            'published' => true, 'results_published' => false,
        ]);
        $division = CategoryEvent::factory()->create(['event_id' => $event->id, 'category_id' => Category::factory()->create(['name' => 'U12'])->id]);
        $registration = Registration::factory()->create();
        $registration->players()->attach(Player::factory()->create(['name' => 'Example', 'surname' => 'Winner']));
        CategoryEventRegistration::factory()->create(['category_event_id' => $division->id, 'registration_id' => $registration->id]);
        CategoryResult::create(['event_id' => $event->id, 'category_id' => $division->category_id, 'registration_id' => $registration->id, 'position' => 1]);

        $command = 'marketing:instagram:event-reviews';
        $this->travelTo(CarbonImmutable::parse('2026-12-19 08:02', 'Africa/Johannesburg'));
        $this->artisan($command)->assertSuccessful();
        $this->assertSame(0, InstagramEventWrap::count());
        $this->travelTo(CarbonImmutable::parse('2026-12-20 08:02', 'Africa/Johannesburg'));
        $this->artisan($command)->assertSuccessful();
        $draft = InstagramEventWrap::sole();
        $this->assertNull($draft->content);

        $event->update(['results_published' => true]);
        $this->travelTo(CarbonImmutable::parse('2026-12-21 08:02', 'Africa/Johannesburg'));
        $this->artisan($command)->assertSuccessful();
        $this->artisan($command)->assertSuccessful();
        $this->assertSame(1, InstagramEventWrap::count());
        $this->assertSame('Example Winner', $draft->refresh()->content['divisions'][0]['rows'][0]['name']);

        $url = route('superadmin.marketing.instagram-event-wraps.index', ['draft' => $draft->id]);
        $this->actingAs(User::factory()->create())->get($url)->assertForbidden();
        Role::findOrCreate('super-user', 'web');
        $this->actingAs(User::factory()->create()->assignRole('super-user'))->get($url)
            ->assertOk()->assertSee('Unpublished draft')->assertSee('Example Winner')->assertDontSee('Approve and publish')
            ->assertSee('Slide 1 of 1')->assertSee('Instagram caption')->assertSee('Official podium results in each division.')
            ->assertHeader('Cache-Control', 'no-store, private');
        $this->get(route('superadmin.marketing.instagram.events'))->assertOk()
            ->assertSee('Monday Wrap')->assertSee('Friday Entry Deadlines')->assertSee('Monthly Biggest Movers')
            ->assertSee('Event Wrap-Ups')->assertSee('Example Winner');
        $event->update(['results_published' => false]);
        $this->get($url)->assertOk()->assertDontSee('Example Winner')->assertSee('Official results are currently unavailable');
        Http::assertNothingSent();
    }
}
