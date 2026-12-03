<?php

namespace Tests\Feature;

use App\Domain\Entries\Services\EntryService;
use App\Domain\Payments\Services\RegistrationPaymentService;
use App\Models\{CategoryEvent, CategoryEventRegistration, Event, Player, Registration, RegistrationOrder, RegistrationOrderItems, User};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class RegistrationCheckoutCancellationTest extends TestCase
{
    use RefreshDatabase;

    public function test_payer_cancellation_releases_exact_reservation_and_only_its_entry_once(): void
    {
        [$order, $entry] = $this->checkout();
        [$other, $otherEntry] = $this->checkout();
        $item = $order->items()->sole();
        $this->actingAs(User::factory()->create())->get(route('registration.hybrid.cancel', $order->id))->assertForbidden();
        $this->assertNull($entry->fresh()->deleted_at);
        $this->assertSame(25.13, $order->fresh()->wallet_reserved);
        $this->actingAs($order->user)->get(route('registration.hybrid.cancel', $order->id))
            ->assertRedirect(route('events.show', $entry->categoryEvent->event_id));
        $this->get(route('registration.hybrid.cancel', $order->id))->assertRedirect();
        $this->assertSoftDeleted('category_event_registrations', ['id' => $entry->id]);
        $this->assertNull($otherEntry->fresh()->deleted_at);
        $this->assertSame('pending', $other->fresh()->status);
        $this->assertSame(0.0, $order->fresh()->wallet_reserved);
        $this->assertSame(0.0, $order->fresh()->payfast_amount_due);
        $this->assertSame(100.37, $order->fresh()->total_fee);
        $this->assertSame($item->getAttributes(), $item->fresh()->getAttributes());
        $this->assertDatabaseCount('registration_orders', 2);
        $this->assertDatabaseCount('registration_order_items', 2);
        $this->assertDatabaseCount('registrations', 2);
        $this->assertDatabaseCount('category_event_registrations', 2);
        $this->assertDatabaseCount('transactions_pf', 0);
        $this->assertDatabaseCount('wallet_transactions', 0);
        $this->assertSame(1, DB::table('activity_log')->where('description', 'Unpaid registration checkout cancelled; reservation and entry drafts released')->count());
    }

    public function test_cancellation_preserves_settlement_proofs_refunds_and_inflight_handoff(): void
    {
        foreach (['pay_status', 'payfast_paid', 'wallet_debited', 'wallet_transaction_id', 'payfast_pf_payment_id',
            'receipt', 'wallet_ledger', 'proof_pending', 'proof_verified', 'manual_receipt', 'entry_paid',
            'entry_private_paid', 'entry_refund', 'entry_withdrawn', 'handoff'] as $evidence) {
            [$order, $entry] = $this->checkout();
            if (in_array($evidence, ['pay_status', 'payfast_paid', 'wallet_debited'], true)) $order->forceFill([$evidence => true])->save();
            if ($evidence === 'wallet_transaction_id') $order->forceFill(['wallet_transaction_id' => 321])->save();
            if ($evidence === 'payfast_pf_payment_id') $order->forceFill(['payfast_pf_payment_id' => 'PF-TEST'])->save();
            if ($evidence === 'handoff') $order->forceFill(['payfast_handed_off_at' => now()])->save();
            if ($evidence === 'receipt') DB::table('transactions_pf')->insert(['custom_int5' => $order->id, 'amount_gross' => 100.37]);
            if ($evidence === 'wallet_ledger') {
                $wallet = \App\Models\Wallet::factory()->forUser($order->user)->create();
                \App\Models\WalletTransaction::create(['wallet_id' => $wallet->id, 'type' => 'debit', 'amount' => 25.13,
                    'source_type' => 'event_registration_wallet_payment', 'source_id' => $order->id, 'meta' => []]);
            }
            if (str_starts_with($evidence, 'proof_')) \App\Models\TrialPaymentProof::create([
                'order_id' => $order->id, 'event_id' => $entry->categoryEvent->event_id, 'payer_id' => $order->user_id,
                'path' => 'fictional-proof.pdf', 'mime_type' => 'application/pdf', 'size' => 10,
                'status' => substr($evidence, 6),
            ]);
            if ($evidence === 'manual_receipt') \App\Models\RegistrationManualReceipt::create([
                'order_id' => $order->id, 'event_id' => $entry->categoryEvent->event_id, 'amount' => 100.37,
                'method' => 'manual', 'reference' => 'TEST-RECEIPT', 'verified_by_user_id' => $order->user_id, 'paid_at' => now(),
            ]);
            if ($evidence === 'entry_paid') $entry->forceFill(['payment_status_id' => 1])->save();
            if ($evidence === 'entry_private_paid') $entry->forceFill(['admin_payment_status' => 'paid'])->save();
            if ($evidence === 'entry_refund') $entry->forceFill(['refund_status' => 'requested'])->save();
            if ($evidence === 'entry_withdrawn') $entry->forceFill(['withdrawn_at' => now(), 'status' => 'withdrawn'])->save();
            $before = $order->fresh()->getAttributes();
            $entryBefore = $entry->fresh()->getAttributes();
            $this->assertRejected(fn () => app(RegistrationPaymentService::class)->cancelCheckout($order, $order->user), $evidence);
            $this->assertSame($before, $order->fresh()->getAttributes(), $evidence);
            $this->assertSame($entryBefore, $entry->fresh()->getAttributes(), $evidence);
        }
        $this->assertDatabaseCount('wallet_transactions', 1);
        $this->assertDatabaseCount('transactions_pf', 1);
    }

    public function test_inconsistent_basket_ownership_identity_event_and_amounts_are_rejected_atomically(): void
    {
        foreach (['item_payer', 'entry_payer', 'item_player', 'item_amount', 'reservation_amount', 'competing_checkout', 'cross_event', 'draw', 'fixture_hint', 'fixture_winner'] as $case) {
            [$order, $entry] = $this->checkout();
            $item = $order->items()->sole();
            if ($case === 'item_payer') $item->forceFill(['user_id' => User::factory()->create()->id])->save();
            if ($case === 'entry_payer') $entry->forceFill(['user_id' => User::factory()->create()->id])->save();
            if ($case === 'item_player') $item->forceFill(['player_id' => Player::factory()->create()->id])->save();
            if ($case === 'item_amount') $item->forceFill(['item_price' => 100.38])->save();
            if ($case === 'reservation_amount') $order->forceFill(['wallet_reserved' => 25.14])->save();
            if ($case === 'competing_checkout') {
                $other = $order->replicate(); $other->save();
                $copy = $item->replicate(); $copy->order_id = $other->id; $copy->save();
            }
            if ($case === 'cross_event') {
                [$other, $otherEntry] = $this->checkout($order->user);
                $otherItem = $other->items()->sole();
                $copy = $otherItem->replicate(); $copy->order_id = $order->id; $copy->save();
                $otherItem->delete(); $other->delete();
                $order->forceFill(['total_fee' => 200.74, 'payfast_amount_due' => 175.61])->save();
            }
            if ($case === 'draw') {
                $draw = \App\Models\Draw::factory()->create(['event_id' => $entry->categoryEvent->event_id, 'category_event_id' => $entry->category_event_id]);
                $entry->registration->draws()->attach($draw);
            }
            if (str_starts_with($case, 'fixture_')) {
                if ($case === 'fixture_hint' && !\Illuminate\Support\Facades\Schema::hasColumn('fixtures', 'hint_registration1_id')) {
                    \Illuminate\Support\Facades\Schema::table('fixtures', fn ($table) => $table->unsignedBigInteger('hint_registration1_id')->nullable());
                }
                \App\Models\Fixture::factory()->create([$case === 'fixture_hint' ? 'hint_registration1_id' : 'winner_registration' => $entry->registration_id]);
            }
            $before = $order->fresh()->getAttributes();
            $this->assertRejected(fn () => app(RegistrationPaymentService::class)->cancelCheckout($order, $order->user), $case);
            $this->assertSame($before, $order->fresh()->getAttributes(), $case);
            $this->assertNull($entry->fresh()->deleted_at, $case);
        }
        $this->assertDatabaseCount('wallet_transactions', 0);
        $this->assertDatabaseCount('transactions_pf', 0);
    }

    public function test_entry_cleanup_failure_rolls_back_cancellation_reservation_and_audit(): void
    {
        [$order, $entry] = $this->checkout();
        $this->mock(EntryService::class, function ($mock): void {
            $mock->shouldReceive('removeUnpaidCheckoutEntries')->once()->andThrow(new \RuntimeException('Cleanup failed'));
        });
        $before = $order->fresh()->getAttributes();
        try {
            app(RegistrationPaymentService::class)->cancelCheckout($order, $order->user);
            $this->fail('Expected cleanup failure.');
        } catch (\RuntimeException $exception) {
            $this->assertSame('Cleanup failed', $exception->getMessage());
        }
        $this->assertSame($before, $order->fresh()->getAttributes());
        $this->assertNull($entry->fresh()->deleted_at);
        $this->assertDatabaseMissing('activity_log', ['description' => 'Unpaid registration checkout cancelled; reservation and entry drafts released']);
        $this->assertDatabaseCount('wallet_transactions', 0);
    }

    public function test_same_event_basket_cancellation_removes_all_its_entries_without_changing_other_orders(): void
    {
        [$order, $entry] = $this->checkout();
        [$merged, $secondEntry] = $this->checkout($order->user);
        $secondEntry->categoryEvent->update(['event_id' => $entry->categoryEvent->event_id]);
        $merged->items()->sole()->forceFill(['order_id' => $order->id])->save();
        $merged->delete();
        [$other, $otherEntry] = $this->checkout();
        $order->forceFill(['total_fee' => 200.74, 'payfast_amount_due' => 175.61])->save();
        $history = $order->items()->orderBy('id')->get()->map->getAttributes()->all();
        app(RegistrationPaymentService::class)->cancelCheckout($order, $order->user);
        app(RegistrationPaymentService::class)->cancelCheckout($order, $order->user);
        foreach ([$entry, $secondEntry] as $closed) $this->assertSoftDeleted('category_event_registrations', ['id' => $closed->id]);
        $this->assertNull($otherEntry->fresh()->deleted_at);
        $this->assertSame('pending', $other->fresh()->status);
        $this->assertSame(200.74, $order->fresh()->total_fee);
        $this->assertSame(0.0, $order->fresh()->wallet_reserved);
        $this->assertSame(0.0, $order->fresh()->payfast_amount_due);
        $this->assertSame($history, $order->items()->orderBy('id')->get()->map->getAttributes()->all());
        $this->assertDatabaseCount('registration_orders', 2);
        $this->assertDatabaseCount('registration_order_items', 3);
        $this->assertDatabaseCount('category_event_registrations', 3);
        $this->assertDatabaseCount('wallet_transactions', 0);
        $this->assertDatabaseCount('transactions_pf', 0);
    }

    public function test_masters_reset_records_actual_operator_and_rejects_ambiguous_invitation_links(): void
    {
        $role = \Spatie\Permission\Models\Role::firstOrCreate(['name' => 'super-user', 'guard_name' => 'web']);
        $operator = User::factory()->create()->assignRole($role);
        [$order, $entry] = $this->checkout();
        $invitation = $this->mastersInvitation($order, $entry, 'one');
        app(RegistrationPaymentService::class)->cancelCheckout($order, $order->user, $operator);
        $this->assertSame('invited', $invitation->fresh()->status);
        $this->assertSoftDeleted('category_event_registrations', ['id' => $entry->id]);
        $this->assertDatabaseHas('activity_log', ['subject_id' => $invitation->id, 'subject_type' => get_class($invitation),
            'causer_id' => $operator->id, 'description' => 'cancelled PayFast payment and returned invitation to register']);

        [$ambiguous, $remaining] = $this->checkout();
        $first = $this->mastersInvitation($ambiguous, $remaining, 'two');
        $second = $this->mastersInvitation($ambiguous, $remaining, 'three');
        $this->assertRejected(fn () => app(RegistrationPaymentService::class)->cancelCheckout($ambiguous, $ambiguous->user), 'multiple invitation links');
        $this->assertSame('pending', $ambiguous->fresh()->status);
        $this->assertNull($remaining->fresh()->deleted_at);
        foreach ([$first, $second] as $unchanged) $this->assertSame('accepted_pending_payment', $unchanged->fresh()->status);
        $this->assertDatabaseCount('wallet_transactions', 0);
    }

    public function test_historical_cancelled_order_with_surviving_entry_stays_for_review(): void
    {
        [$order, $entry] = $this->checkout();
        $order->forceFill(['status' => 'cancelled', 'wallet_reserved' => 0, 'payfast_amount_due' => 0])->save();
        $before = $order->fresh()->getAttributes();
        $this->assertRejected(fn () => app(RegistrationPaymentService::class)->cancelCheckout($order, $order->user), 'historic cancelled entry');
        $this->assertSame($before, $order->fresh()->getAttributes());
        $this->assertNull($entry->fresh()->deleted_at);
        $this->assertDatabaseCount('wallet_transactions', 0);
    }

    private function assertRejected(callable $action, string $case): void
    {
        try {
            $action();
            $this->fail('Expected cancellation rejection: '.$case);
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('payment', $exception->errors(), $case);
        }
    }

    private function mastersInvitation(RegistrationOrder $order, CategoryEventRegistration $entry, string $run): \App\Models\MastersInvitation
    {
        $batch = \App\Models\MastersInvitationBatch::create(['event_id' => $entry->categoryEvent->event_id,
            'series_id' => 1, 'ranking_run_id' => 'cancel-test-'.$run, 'status' => 'sent']);
        return \App\Models\MastersInvitation::create(['batch_id' => $batch->id, 'event_id' => $entry->categoryEvent->event_id,
            'category_event_id' => $entry->category_event_id, 'player_id' => $order->items()->sole()->player_id,
            'registration_id' => $entry->registration_id, 'order_id' => $order->id, 'ranking_position' => 1,
            'queue_position' => 1, 'status' => 'accepted_pending_payment']);
    }

    private function checkout(?User $payer = null): array
    {
        $payer ??= User::factory()->create();
        $category = CategoryEvent::factory()->create(['event_id' => Event::factory()->create()->id]);
        $player = Player::factory()->create();
        $registration = Registration::create([]);
        $registration->players()->attach($player);
        $entry = CategoryEventRegistration::create(['registration_id' => $registration->id, 'category_event_id' => $category->id,
            'user_id' => $payer->id, 'payment_status_id' => 0, 'status' => 'active']);
        $order = RegistrationOrder::create(['user_id' => $payer->id, 'total_fee' => 100.37, 'wallet_reserved' => 25.13,
            'payfast_amount_due' => 75.24, 'wallet_debited' => false, 'payfast_paid' => false, 'pay_status' => false, 'status' => 'pending']);
        (new RegistrationOrderItems())->forceFill(['order_id' => $order->id, 'registration_id' => $registration->id,
            'category_event_id' => $category->id, 'player_id' => $player->id, 'user_id' => $payer->id, 'item_price' => 100.37])->save();
        return [$order, $entry];
    }
}
