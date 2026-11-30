<?php

namespace Tests\Feature;

use App\Models\CategoryEvent;
use App\Models\CategoryEventRegistration;
use App\Models\Event;
use App\Models\User;
use App\Services\EventOperationsService;
use App\Services\EventWithdrawalReviewService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class EventWithdrawalReviewTest extends TestCase
{
    use RefreshDatabase;

    private function admin(Event $event): User
    {
        Role::findOrCreate('admin', 'web');
        $user = User::factory()->create()->assignRole('admin');
        DB::table('event_admins')->insert(['event_id' => $event->id, 'user_id' => $user->id]);
        return $user;
    }

    private function withdrawn(Event $event, array $attributes = []): CategoryEventRegistration
    {
        return CategoryEventRegistration::factory()->withdrawn()->paid()->create([
            'category_event_id' => CategoryEvent::factory()->create(['event_id' => $event->id])->id,
            ...$attributes,
        ]);
    }

    public function test_review_acknowledges_only_displayed_records_for_this_administrator_and_keeps_refunds(): void
    {
        $event = Event::factory()->create();
        $admin = $this->admin($event);
        $otherAdmin = $this->admin($event);
        $first = $this->withdrawn($event, ['refund_status' => 'pending']);
        $this->actingAs($admin);
        $review = $this->get(route('admin.events.withdrawal-review', $event))->assertOk()
            ->assertSee('1 new')->assertSee('Mark 1 withdrawal as seen');
        $snapshot = $review->viewData('snapshot');
        $this->exportHtml('new', $review->getContent());
        $second = $this->withdrawn($event);
        $before = $first->fresh()->getAttributes();
        $this->post(route('admin.events.withdrawal-review.acknowledge', $event), ['snapshot' => $snapshot])->assertRedirect(route('admin.events.overview', $event));
        $this->post(route('admin.events.withdrawal-review.acknowledge', $event), ['snapshot' => $snapshot])->assertRedirect();
        $service = app(EventWithdrawalReviewService::class);
        $this->assertSame(['total' => 2, 'new' => 1], $service->counts($event, $admin));
        $this->assertSame(['total' => 2, 'new' => 2], $service->counts($event, $otherAdmin));
        $this->assertDatabaseCount('event_withdrawal_acknowledgements', 1);
        $this->assertSame($before, $first->fresh()->getAttributes());
        $operations = app(EventOperationsService::class)->for($event);
        $this->assertSame(2, $operations['counts']['withdrawals']);
        $this->assertSame(1, $operations['warnings']->firstWhere('key', 'withdrawals')['count']);
        $this->assertSame(1, $operations['warnings']->firstWhere('key', 'pending_refunds')['count']);
        $this->get(route('admin.events.overview', $event))->assertOk()
            ->assertSee('1 new withdrawal · 2 total')
            ->assertSee('href="'.route('admin.events.withdrawal-review', $event).'"', false);
        $next = $service->review($event, $admin, false);
        $this->assertSame([$second->id], $next['withdrawals']->pluck('id')->all());
        $service->acknowledge($event, $admin, $next['snapshot']);
        $this->assertNull(app(EventOperationsService::class)->for($event)['warnings']->firstWhere('key', 'withdrawals'));
        $this->get(route('admin.events.overview', $event))->assertOk()
            ->assertDontSee('new withdrawal')
            ->assertSee('View all withdrawals (2)')
            ->assertSee('Pending refunds');
        $empty = $this->get(route('admin.events.withdrawal-review', $event))->assertSee('You have seen all current withdrawals.');
        $this->exportHtml('empty', $empty->getContent());
        $history = $this->get(route('admin.events.withdrawal-review', ['event' => $event, 'history' => 1]))->assertOk()->assertViewHas('withdrawals', fn ($rows) => $rows->total() === 2);
        $this->exportHtml('history', $history->getContent());
    }

    private function exportHtml(string $name, string $html): void
    {
        if (!$directory = getenv('CT_WITHDRAWAL_QA_DIR')) return;
        if (!is_dir($directory)) mkdir($directory, 0777, true);
        file_put_contents($directory.'/'.$name.'.html', $html);
    }

    public function test_super_user_can_review_without_event_assignment(): void
    {
        Role::findOrCreate('super-user', 'web');
        $user = User::factory()->create()->assignRole('super-user');
        $event = Event::factory()->create();
        $this->withdrawn($event);
        $review = $this->actingAs($user)->get(route('admin.events.withdrawal-review', $event))->assertOk();
        $this->post(route('admin.events.withdrawal-review.acknowledge', $event), ['snapshot' => $review->viewData('snapshot')])->assertRedirect();
        $this->assertDatabaseCount('event_withdrawal_acknowledgements', 1);
    }

    public function test_snapshot_is_actor_event_bound_tamper_resistant_and_expires(): void
    {
        $event = Event::factory()->create();
        $other = Event::factory()->create();
        $admin = $this->admin($event);
        DB::table('event_admins')->insert(['event_id' => $other->id, 'user_id' => $admin->id]);
        $secondAdmin = $this->admin($event);
        $this->withdrawn($event);
        $token = app(EventWithdrawalReviewService::class)->review($event, $admin, false)['snapshot'];
        $this->actingAs($admin)->post(route('admin.events.withdrawal-review.acknowledge', $other), ['snapshot' => $token])->assertSessionHasErrors('snapshot');
        $this->actingAs($secondAdmin)->post(route('admin.events.withdrawal-review.acknowledge', $event), ['snapshot' => $token])->assertSessionHasErrors('snapshot');
        $this->actingAs($admin)->post(route('admin.events.withdrawal-review.acknowledge', $event), ['snapshot' => 'tampered'])->assertSessionHasErrors('snapshot');
        $this->travel(3)->hours();
        $this->post(route('admin.events.withdrawal-review.acknowledge', $event), ['snapshot' => $token])->assertSessionHasErrors('snapshot');
        $this->assertDatabaseCount('event_withdrawal_acknowledgements', 0);
    }

    public function test_unrelated_admin_and_scorekeeper_cannot_review_or_acknowledge(): void
    {
        $event = Event::factory()->create();
        $foreignAdmin = $this->admin(Event::factory()->create());
        $this->actingAs($foreignAdmin)->get(route('admin.events.withdrawal-review', $event))->assertForbidden();
        $this->post(route('admin.events.withdrawal-review.acknowledge', $event), ['snapshot' => 'x'])->assertForbidden();
        Role::findOrCreate('score-keeper', 'web');
        $scorer = User::factory()->create()->assignRole('score-keeper');
        $this->actingAs($scorer)->get(route('admin.events.withdrawal-review', $event))->assertForbidden();
        $this->post(route('admin.events.withdrawal-review.acknowledge', $event), ['snapshot' => 'x'])->assertForbidden();
        $this->assertFalse(app(EventWithdrawalReviewService::class)->canReview($scorer, $event));
        $this->assertDatabaseCount('event_withdrawal_acknowledgements', 0);
    }

    public function test_pagination_and_later_withdrawal_of_existing_entry_are_not_silently_cleared(): void
    {
        $event = Event::factory()->create();
        $admin = $this->admin($event);
        $older = $this->withdrawn($event, ['withdrawn_at' => now()->subDay()]);
        for ($i = 0; $i < 25; $i++) $this->withdrawn($event);
        $service = app(EventWithdrawalReviewService::class);
        $review = $service->review($event, $admin, false);
        $this->assertCount(25, $review['withdrawals']);
        $service->acknowledge($event, $admin, $review['snapshot']);
        $this->assertSame(['total' => 26, 'new' => 1], $service->counts($event, $admin));
        $stale = $service->review($event, $admin, false);
        // Simulate an authorized historical correction without the model's actor guard.
        DB::table('category_event_registrations')->where('id', $older->id)
            ->update(['withdrawn_at' => now()->addMinute()->format('Y-m-d H:i:s')]);
        $service->acknowledge($event, $admin, $stale['snapshot']);
        $this->assertSame(['total' => 26, 'new' => 1], $service->counts($event, $admin));
        $this->assertDatabaseCount('event_withdrawal_acknowledgements', 25);
    }

    public function test_team_review_excludes_unpaid_cancellation_and_cross_event_team_reference(): void
    {
        $type = \App\Models\EventType::unguarded(fn () => \App\Models\EventType::create(['name' => 'Review teams', 'type' => \App\Models\EventType::TEAM]));
        $event = Event::factory()->create(['eventType' => $type->id]);
        $foreign = Event::factory()->create(['eventType' => $type->id]);
        $admin = $this->admin($event);
        $team = \App\Models\Team::factory()->create(['category_event_id' => CategoryEvent::factory()->create(['event_id' => $event->id])->id]);
        $base = ['event_id' => $event->id, 'team_id' => $team->id, 'player_id' => \App\Models\Player::factory()->create()->id, 'user_id' => $admin->id, 'total_amount' => 100, 'pay_status' => true, 'withdrawn_at' => now()];
        $real = \App\Models\TeamPaymentOrder::create($base);
        \App\Models\TeamPaymentOrder::create([...$base, 'pay_status' => false]);
        \App\Models\TeamPaymentOrder::create([...$base, 'event_id' => $foreign->id]);
        $service = app(EventWithdrawalReviewService::class);
        $this->assertSame(['total' => 1, 'new' => 1], $service->counts($event, $admin));
        $review = $service->review($event, $admin, false);
        $this->assertSame([$real->id], $review['withdrawals']->pluck('id')->all());
        $service->acknowledge($event, $admin, $review['snapshot']);
        $this->assertSame(['total' => 1, 'new' => 0], $service->counts($event, $admin));
    }
}
