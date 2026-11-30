<?php

namespace Tests\Feature;

use App\Mail\WalletRefundConfirmationMail;
use App\Models\{Category, CategoryEvent, CategoryEventRegistration, Event, EventNomination, Player, Registration, RegistrationOrder, RegistrationOrderItems, Transaction, User, WalletTransaction};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\{DB, Mail};
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class CavaliersNominationWalletRefundTest extends TestCase
{
    use RefreshDatabase;

    private function scenario(): array
    {
        Mail::fake();
        $actor = User::factory()->create()->assignRole(Role::findOrCreate('super-user', 'web'));
        $payer = User::factory()->create();
        $event = Event::factory()->create(['eventType' => 5]);
        $event->admins()->attach($actor);
        $division = CategoryEvent::factory()->create(['event_id' => $event->id,
            'category_id' => Category::factory()->create(['name' => 'U13 Boys'])->id, 'nominations_published' => true]);
        [$player, $remaining] = Player::factory()->count(2)->create()->all();
        $registration = Registration::create([]);
        $registration->players()->attach($player);
        $order = RegistrationOrder::create(['user_id' => $payer->id, 'total_fee' => 450, 'wallet_reserved' => 0,
            'payfast_amount_due' => 450, 'payfast_paid' => true, 'payfast_pf_payment_id' => 'PF-FICTIONAL-REFUND',
            'wallet_debited' => false, 'pay_status' => true, 'status' => 'completed']);
        (new RegistrationOrderItems())->forceFill(['order_id' => $order->id, 'registration_id' => $registration->id,
            'category_event_id' => $division->id, 'player_id' => $player->id, 'user_id' => $payer->id, 'item_price' => 450])->save();
        $entry = CategoryEventRegistration::create(['registration_id' => $registration->id, 'category_event_id' => $division->id,
            'user_id' => $payer->id, 'status' => 'active', 'payment_status_id' => 1, 'payment_method' => 'payfast',
            'pf_transaction_id' => $order->payfast_pf_payment_id]);
        (new Transaction())->forceFill(['pf_payment_id' => $order->payfast_pf_payment_id, 'event_id' => $event->id,
            'category_event_id' => $division->id, 'player_id' => $player->id, 'registration_id' => $registration->id,
            'custom_int5' => $order->id, 'amount_gross' => 450, 'payment_status' => 'COMPLETE'])->save();
        $this->actingAs($actor)->putJson(route('backend.cavaliers-roster.update', [$event, $division]), [
            'revision' => null, 'selected' => [$player->id, $remaining->id], 'reserves' => [],
        ])->assertOk();
        foreach ([$player, $remaining] as $index => $nominee) (new EventNomination())->forceFill([
            'event_id' => $event->id, 'category_event_id' => $division->id, 'player_id' => $nominee->id, 'roster_position' => $index + 1])->save();
        return compact('actor', 'payer', 'event', 'division', 'player', 'remaining', 'entry', 'order');
    }

    private function preview(array $s): array
    {
        $state = $this->getJson(route('backend.cavaliers-roster.show', [$s['event'], $s['division']]))->assertOk()->json();
        return $this->postJson(route('backend.cavaliers-roster.wallet-refund.preview', [$s['event'], $s['division'], $s['player']]), [
            'reason' => 'Player no longer participating', 'revision' => $state['revision'], 'fingerprint' => $state['publication']['fingerprint'],
        ])->assertOk()->json();
    }

    private function confirm(array $s, array $preview, array $overrides = [])
    {
        return $this->postJson(route('backend.cavaliers-roster.wallet-refund.confirm', [$s['event'], $s['division'], $s['player']]),
            $overrides + ['reason' => $preview['reason'], 'preview_token' => $preview['token'], 'confirmed' => true]);
    }

    public function test_preview_is_read_only_and_full_wallet_refund_declines_only_this_player_once(): void
    {
        $s = $this->scenario();
        if ($output = getenv('CT_CAVALIERS_REFUND_QA_OUTPUT')) {
            if (! is_dir($output)) mkdir($output, 0777, true);
            $event = $s['event']->load('eventCategories.category');
            file_put_contents($output.'/roster.html', view('backend.nominations.cavaliers-roster', compact('event'))->render());
        }
        $history = [$s['order']->fresh()->getRawOriginal(), Transaction::first()->getRawOriginal()];
        $preview = $this->preview($s);
        $this->assertEquals(450, $preview['net']);
        $this->assertEquals(0, $preview['fee']);
        $this->assertSame($s['payer']->email, $preview['to']);
        $this->assertTrue($preview['removes_public_nomination']);
        $this->assertDatabaseCount('wallet_transactions', 0);
        $this->assertSame('active', $s['entry']->fresh()->status);
        Mail::assertNothingQueued();
        $this->confirm($s, $preview, ['amount' => 9999, 'user_id' => $s['actor']->id, 'method' => 'bank'])->assertOk()->assertJsonPath('mail_queued', true);
        $entry = $s['entry']->fresh();
        $this->assertSame('withdrawn', $entry->status);
        $this->assertSame('completed', $entry->refund_status);
        $this->assertEquals(450, $entry->refund_net);
        $this->assertEquals(0, $entry->refund_fee);
        $this->assertTrue($entry->is_paid);
        $this->assertSame($history, [$s['order']->fresh()->getRawOriginal(), Transaction::first()->getRawOriginal()]);
        $this->assertEquals(450, $s['payer']->fresh()->wallet->balance);
        $this->assertDatabaseCount('wallet_transactions', 1);
        $this->assertDatabaseCount('event_nominations', 1);
        $this->assertDatabaseHas('event_nominations', ['player_id' => $s['remaining']->id, 'roster_position' => 2]);
        $state = $this->getJson(route('backend.cavaliers-roster.show', [$s['event'], $s['division']]))->assertOk();
        $state->assertJsonPath('selected.0.id', $s['remaining']->id)->assertJsonPath('declined.0.id', $s['player']->id);
        Mail::assertQueued(WalletRefundConfirmationMail::class, fn ($mail) => $mail->hasTo($s['payer']->email));
        Mail::assertQueuedCount(1);
        $this->confirm($s, $preview)->assertStatus(422);
        $this->assertDatabaseCount('wallet_transactions', 1);
        Mail::assertQueuedCount(1);
        $this->assertDatabaseHas('activity_log', ['description' => 'Cavaliers nomination refunded and declined', 'causer_id' => $s['actor']->id]);
    }

    public function test_other_checkout_rolls_back_credit_withdrawal_roster_and_mail(): void
    {
        $s = $this->scenario();
        $preview = $this->preview($s);
        $order = RegistrationOrder::create(['user_id' => $s['payer']->id, 'status' => 'pending', 'pay_status' => false, 'total_fee' => 450]);
        (new RegistrationOrderItems())->forceFill(['order_id' => $order->id, 'player_id' => $s['player']->id,
            'category_event_id' => $s['division']->id, 'registration_id' => $s['entry']->registration_id, 'item_price' => 450])->save();
        $this->confirm($s, $preview)->assertUnprocessable();
        $this->assertDatabaseCount('wallet_transactions', 0);
        $this->assertDatabaseCount('event_nominations', 2);
        $this->assertSame('active', $s['entry']->fresh()->status);
        $this->assertNull($s['entry']->fresh()->withdrawn_at);
        Mail::assertNothingQueued();
    }

    public function test_actor_event_division_player_and_confirmation_are_enforced(): void
    {
        $s = $this->scenario();
        $preview = $this->preview($s);
        $this->confirm($s, $preview, ['confirmed' => false])->assertUnprocessable();
        $otherActor = User::factory()->create()->assignRole('super-user');
        $this->actingAs($otherActor);
        $this->confirm($s, $preview)->assertConflict();
        $this->actingAs($s['actor']);
        $this->confirm([...$s, 'player' => $s['remaining']], $preview)->assertConflict();
        $otherEvent = Event::factory()->create(['eventType' => 5]);
        $this->confirm([...$s, 'event' => $otherEvent], $preview)->assertConflict();
        $otherDivision = CategoryEvent::factory()->create(['event_id' => $otherEvent->id]);
        $this->confirm([...$s, 'division' => $otherDivision], $preview)->assertConflict();
        $this->actingAs(User::factory()->create()->assignRole(Role::findOrCreate('admin', 'web')));
        $this->confirm($s, $preview)->assertForbidden();
        $this->assertDatabaseCount('wallet_transactions', 0);
        Mail::assertNothingQueued();
    }

    public function test_stale_reason_recipient_amount_roster_publication_and_expiry_reject_without_effect(): void
    {
        $s = $this->scenario();
        $preview = $this->preview($s);
        $this->confirm($s, $preview, ['reason' => 'Different reason'])->assertConflict();
        $email = $s['payer']->email;
        $s['payer']->update(['email' => 'changed@example.test']);
        $this->confirm($s, $preview)->assertUnprocessable();
        $s['payer']->update(['email' => $email]);
        $s['order']->update(['total_fee' => 999]);
        $this->confirm($s, $preview)->assertUnprocessable();
        $s['order']->update(['total_fee' => 450]);
        $s['division']->update(['nominations_published' => false]);
        $this->confirm($s, $preview)->assertConflict();
        $s['division']->update(['nominations_published' => true]);
        DB::table('cavaliers_trial_roster_drafts')->where('category_event_id', $s['division']->id)->update(['revision' => (string) \Illuminate\Support\Str::uuid()]);
        $this->confirm($s, $preview)->assertConflict();
        $preview = $this->preview($s);
        $this->travel(16)->minutes();
        $this->confirm($s, $preview)->assertConflict();
        $this->travelBack();
        $this->assertDatabaseCount('wallet_transactions', 0);
        $this->assertDatabaseCount('event_nominations', 2);
        $this->assertSame('active', $s['entry']->fresh()->status);
        Mail::assertNothingQueued();
    }
}
