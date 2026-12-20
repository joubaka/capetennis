<?php

namespace Tests\Feature;

use App\Models\{CategoryEvent, CategoryEventRegistration, Event, EventType, Player, Registration, User};
use App\Support\IndividualEventChecklist;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\{DB, Mail, Queue};
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class WilsonEventAssistanceTest extends TestCase
{
    use RefreshDatabase;

    private function scenario(): array
    {
        Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);
        $admin = User::factory()->create()->assignRole('admin');
        $type = EventType::forceCreate(['id' => 203, 'name' => 'Wilson', 'type' => EventType::INDIVIDUAL]);
        $event = Event::factory()->create(['eventType' => $type->id]);
        $event->admins()->attach($admin);
        $this->actingAs($admin);

        return [$event, $admin];
    }

    private function entry(Event $event, string $status = 'active', int $paid = 0): CategoryEventRegistration
    {
        $category = CategoryEvent::factory()->for($event)->create();
        $registration = Registration::factory()->create();
        $player = Player::factory()->create(['name' => 'Synthetic', 'surname' => 'Assistance', 'email' => 'private-contact@example.test']);
        DB::table('player_registrations')->insert(['registration_id' => $registration->id, 'player_id' => $player->id]);

        return CategoryEventRegistration::factory()->create([
            'registration_id' => $registration->id, 'category_event_id' => $category->id,
            'status' => $status, 'payment_status_id' => $paid,
        ]);
    }

    public function test_exact_event_lookup_is_read_only_and_returns_minimal_status_without_checkout_or_contact_data(): void
    {
        [$event] = $this->scenario();
        Mail::fake(); Queue::fake();
        $entry = $this->entry($event);
        $confirmed = $this->entry($event, paid: 1);
        $foreign = $this->entry(Event::factory()->create(['eventType' => $event->eventType]));
        $before = $entry->fresh()->getAttributes();
        $url = route('admin.events.registration-assistance', $event);
        $this->get($url)->assertOk()->assertDontSee('Registration not confirmed');
        $response = $this->get($url.'?name=Synthetic&surname=Assistance')->assertOk()
            ->assertSee('Registration not confirmed')->assertSee('Confirmed entry')
            ->assertSee($entry->categoryEvent->category->name)->assertSee($confirmed->categoryEvent->category->name)
            ->assertDontSee($foreign->categoryEvent->category->name)
            ->assertDontSee('private-contact@example.test')->assertDontSee('payfast_pf_payment_id')
            ->assertDontSee('wallet_transaction_id')->assertDontSee('data-pending-checkout-id');
        $this->assertStringContainsString('no-store', $response->headers->get('Cache-Control'));
        $this->get($url.'?name=Syn&surname=Assistance')->assertOk()->assertSee('No registration found');
        $this->getJson($url.'?name=Synthetic')->assertUnprocessable();
        $this->assertSame($before, $entry->fresh()->getAttributes());
        $this->assertDatabaseCount('category_event_registrations', 3);
        Mail::assertNothingSent(); Queue::assertNothingPushed();
        if ($directory = getenv('WILSON_QA_HTML_DIR')) file_put_contents($directory.'/registration-assistance.html', $response->getContent());
    }

    public function test_unrelated_admin_guest_and_non_admin_assignment_cannot_lookup(): void
    {
        [$event] = $this->scenario();
        $url = route('admin.events.registration-assistance', $event);
        $this->actingAs(User::factory()->create()->assignRole('admin'))->get($url)->assertForbidden();
        $ordinary = User::factory()->create();
        $event->admins()->attach($ordinary);
        $this->actingAs($ordinary)->get($url)->assertForbidden();
        auth()->logout();
        $this->get($url)->assertRedirect();
    }

    public function test_closeout_identifies_missing_divisions_without_changing_results_or_publication(): void
    {
        [$event] = $this->scenario();
        $entry = $this->entry($event, paid: 1);
        $this->entry($event, paid: 1);
        DB::table('category_results')->insert([
            'event_id' => $event->id, 'category_id' => $entry->categoryEvent->category_id,
            'registration_id' => $entry->registration_id, 'position' => 1,
        ]);
        $foreign = $this->entry(Event::factory()->create(['eventType' => $event->eventType]), paid: 1);
        $before = $event->fresh()->getAttributes();
        $checklist = app(IndividualEventChecklist::class)->forEvent($event);
        $this->assertCount(2, $checklist['categories']);
        $this->assertSame([1, 0], array_column($checklist['categories'], 'positions'));
        $html = view('backend.event.individual.checklist', compact('event', 'checklist'))->render();
        $this->assertStringContainsString('No final positions saved.', $html);
        $this->assertStringNotContainsString($foreign->categoryEvent->category->name, $html);
        $this->assertSame($before, $event->fresh()->getAttributes());
        $this->assertDatabaseCount('category_results', 1);
        $response = $this->get(route('admin.events.overview', $event))->assertOk()->assertSee('data-event-checklist', false);
        if ($directory = getenv('WILSON_QA_HTML_DIR')) file_put_contents($directory.'/event-overview.html', $response->getContent());
    }

    public function test_withdrawal_and_pending_checkout_are_never_presented_as_confirmed_even_when_payment_is_retained(): void
    {
        [$event] = $this->scenario();
        $this->entry($event, 'withdrawn', 1);
        $this->entry($event, 'pending_checkout', 1);
        $this->get(route('admin.events.registration-assistance', [$event, 'name' => 'Synthetic', 'surname' => 'Assistance']))
            ->assertOk()->assertSee('Withdrawn')->assertSee('Registration not confirmed')->assertDontSee('Confirmed entry');
    }

    public function test_managed_selection_events_keep_their_separate_support_workflows(): void
    {
        [$event] = $this->scenario();
        $type = EventType::forceCreate(['id' => 204, 'name' => 'Interprovincial Trials', 'type' => EventType::INDIVIDUAL, 'code' => EventType::INTERPROVINCIAL_TRIALS_CODE]);
        $event->update(['eventType' => $type->id]);
        $this->get(route('admin.events.registration-assistance', $event))->assertForbidden();
    }
}
