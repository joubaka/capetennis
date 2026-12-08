<?php

namespace Tests\Feature;

use App\Models\RegistrationOrder;
use App\Models\RegistrationOrderItems;
use App\Models\Registration;
use App\Models\Player;
use App\Models\CategoryEvent;
use App\Models\Event;
use App\Models\User;
use App\Models\Wallet;
use App\Models\WalletTransaction;
use App\Http\Middleware\EnsureAgreementAccepted;
use App\Http\Middleware\EnsurePlayerProfileUpdated;
use App\Domain\Payments\Services\RegistrationPaymentService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class RegistrationWalletCheckoutTest extends TestCase
{
    use RefreshDatabase;

    public function test_applying_wallet_reduces_existing_orders_payfast_amount_without_creating_an_order(): void
    {
        config()->set('services.payfast.merchant_id', 'test-merchant');
        config()->set('services.payfast.merchant_key', 'test-key');

        $user = User::factory()->create();
        $wallet = Wallet::factory()->forUser($user)->create();
        WalletTransaction::create([
            'wallet_id' => $wallet->id,
            'type' => 'credit',
            'amount' => 259.38,
            'source_type' => 'test_seed',
            'source_id' => 0,
            'meta' => [],
        ]);

        $order = RegistrationOrder::create([
            'user_id' => $user->id,
            'wallet_reserved' => 0,
            'wallet_debited' => false,
            'payfast_paid' => false,
            'payfast_amount_due' => 570,
            'total_fee' => 570,
            'pay_status' => false,
        ]);
        $item = new RegistrationOrderItems();
        $item->forceFill(['order_id' => $order->id, 'item_price' => 570])->save();

        $response = $this->actingAs($user)->postJson(route('registration.hybrid.apply-wallet'), [
            'order_id' => $order->id,
        ]);

        $response->assertOk()->assertJson([
            'success' => true,
            'wallet_applied' => 259.38,
            'payfast_due' => 310.62,
            'wallet_covers_all' => false,
        ]);
        $this->assertDatabaseCount('registration_orders', 1);
        $this->assertDatabaseHas('registration_orders', [
            'id' => $order->id,
            'wallet_reserved' => 259.38,
            'payfast_amount_due' => 310.62,
        ]);

        $checkout = $this->withoutMiddleware([
            EnsureAgreementAccepted::class,
            EnsurePlayerProfileUpdated::class,
        ])->actingAs($user)->get(
            route('registration.checkout', ['order' => $order->id])
        );

        $checkout->assertOk()
            ->assertSee('Registration, withdrawals and refunds')
            ->assertSee('name="terms_accepted" value="1"', false)
            ->assertSee('Pay R 310.62 with PayFast', false)
            ->assertSee('action="'.route('registration.hybrid.pay').'"', false)
            ->assertSee('name="custom_int5" value="'.$order->id.'"', false)
            ->assertDontSee('name="amount"', false)
            ->assertSee('href="'.route('registration.hybrid.cancel', ['orderId' => $order->id]).'"', false)
            ->assertDontSee('href="'.route('pay.now.payfast').'"', false);
        $this->assertDatabaseCount('registration_orders', 1);
    }

    public function test_existing_order_checkout_rejects_another_user(): void
    {
        $owner = User::factory()->create();
        $otherUser = User::factory()->create();
        $order = RegistrationOrder::create([
            'user_id' => $owner->id,
            'payfast_amount_due' => 570,
            'pay_status' => false,
        ]);

        $this->withoutMiddleware([
            EnsureAgreementAccepted::class,
            EnsurePlayerProfileUpdated::class,
        ])->actingAs($otherUser)
            ->get(route('registration.checkout', ['order' => $order->id]))
            ->assertForbidden();
    }

    public function test_wallet_completion_rejects_an_order_with_a_payfast_remainder(): void
    {
        $user = User::factory()->create();
        $wallet = Wallet::factory()->forUser($user)->create();
        WalletTransaction::create([
            'wallet_id' => $wallet->id,
            'type' => 'credit',
            'amount' => 50,
            'source_type' => 'test_seed',
            'source_id' => 91,
            'meta' => [],
        ]);
        $order = RegistrationOrder::create([
            'user_id' => $user->id,
            'wallet_reserved' => 50,
            'payfast_amount_due' => 50,
            'wallet_debited' => false,
            'payfast_paid' => false,
            'pay_status' => false,
        ]);
        (new RegistrationOrderItems())->forceFill([
            'order_id' => $order->id,
            'item_price' => 100,
        ])->save();

        $this->actingAs($user)
            ->post(route('registration.hybrid.complete', ['orderId' => $order->id]), ['terms_accepted' => '1'])
            ->assertRedirect(route('registration.checkout', $order));

        $this->assertFalse((bool) $order->fresh()->pay_status);
        $this->assertFalse((bool) $order->fresh()->wallet_debited);
        $this->assertDatabaseCount('wallet_transactions', 1);
    }

    public function test_wallet_completion_is_idempotent_and_debits_exactly_once(): void
    {
        $user = User::factory()->create();
        $wallet = Wallet::factory()->forUser($user)->create();
        WalletTransaction::create([
            'wallet_id' => $wallet->id,
            'type' => 'credit',
            'amount' => 100,
            'source_type' => 'test_seed',
            'source_id' => 92,
            'meta' => [],
        ]);
        $order = RegistrationOrder::create([
            'user_id' => $user->id,
            'wallet_reserved' => 100,
            'payfast_amount_due' => 0,
            'wallet_debited' => false,
            'payfast_paid' => false,
            'pay_status' => false,
        ]);
        (new RegistrationOrderItems())->forceFill([
            'order_id' => $order->id,
            'item_price' => 100,
        ])->save();

        $this->actingAs($user)->postJson(route('registration.hybrid.complete', ['orderId' => $order->id]))
            ->assertUnprocessable()->assertJsonValidationErrors('terms_accepted');
        $this->assertFalse((bool) $order->fresh()->pay_status);
        $this->assertFalse((bool) $order->fresh()->wallet_debited);
        $this->assertDatabaseCount('wallet_transactions', 1);

        // The initial registration has already explicitly accepted these exact terms.
        $consentRequest = \Illuminate\Http\Request::create('/registration', 'POST', ['terms_accepted' => '1']);
        $consentRequest->setUserResolver(fn () => $user);
        $consentRequest->setLaravelSession(app('session.store'));
        app(\App\Services\RegistrationTermsConsent::class)->remember($consentRequest, $order);
        $this->withSession($consentRequest->session()->all());

        $this->withoutMiddleware([EnsureAgreementAccepted::class, EnsurePlayerProfileUpdated::class])
            ->get(route('registration.checkout', $order))
            ->assertOk()
            ->assertSee('View terms and conditions')
            ->assertSee('Terms and conditions accepted for this registration.')
            ->assertDontSee('name="terms_accepted"', false);

        $this->actingAs($user)
            ->post(route('registration.hybrid.complete', ['orderId' => $order->id]))
            ->assertRedirect();
        $this->post(route('registration.hybrid.complete', ['orderId' => $order->id]))
            ->assertRedirect();

        $this->assertTrue((bool) $order->fresh()->pay_status);
        $this->assertTrue((bool) $order->fresh()->wallet_debited);
        $this->assertFalse((bool) $order->fresh()->payfast_paid);
        $this->assertSame('wallet', $order->fresh()->payment_method);
        $this->assertDatabaseCount('wallet_transactions', 2);
        $this->assertEquals(0.0, $wallet->fresh()->balance);
    }

    public function test_payfast_handoff_requires_explicit_acceptance_before_changing_order_state(): void
    {
        $this->withoutMiddleware([EnsureAgreementAccepted::class, EnsurePlayerProfileUpdated::class]);
        $user = User::factory()->create();
        $order = RegistrationOrder::create([
            'user_id' => $user->id, 'pay_status' => false, 'payfast_paid' => false,
            'wallet_reserved' => 0, 'payfast_amount_due' => 100,
        ]);
        (new RegistrationOrderItems())->forceFill(['order_id' => $order->id, 'item_price' => 100])->save();

        foreach ([null, '0', 'false'] as $acceptance) {
            $this->actingAs($user)->postJson(route('registration.hybrid.pay'), [
                'custom_int5' => $order->id, 'terms_accepted' => $acceptance,
            ])->assertUnprocessable()->assertJsonValidationErrors('terms_accepted');
        }
        $this->assertNull($order->fresh()->payfast_handed_off_at);
        $this->assertFalse((bool) $order->fresh()->pay_status);
        $this->assertDatabaseCount('transactions_pf', 0);
        $this->assertDatabaseCount('wallet_transactions', 0);
    }

    public function test_paid_wallet_order_metadata_is_copied_to_the_category_entry(): void
    {
        $user = User::factory()->create();
        $event = Event::factory()->create();
        $categoryEvent = CategoryEvent::factory()->for($event)->create();
        $player = Player::factory()->create();
        $registration = Registration::create([]);
        $registration->players()->sync([$player->id]);
        $walletTransaction = WalletTransaction::create([
            'wallet_id' => Wallet::factory()->forUser($user)->create()->id,
            'type' => 'debit',
            'amount' => 285,
            'source_type' => 'event_registration_wallet_payment',
            'source_id' => 123,
            'meta' => [],
        ]);
        $registration->categoryEvents()->attach($categoryEvent->id, [
            'user_id' => $user->id,
            'status' => 'active',
            'payment_status_id' => 0,
        ]);
        $order = RegistrationOrder::create([
            'user_id' => $user->id,
            'pay_status' => true,
            'status' => 'completed',
            'payment_method' => 'wallet',
            'wallet_transaction_id' => $walletTransaction->id,
        ]);
        (new RegistrationOrderItems())->forceFill([
            'order_id' => $order->id,
            'registration_id' => $registration->id,
            'player_id' => $player->id,
            'category_event_id' => $categoryEvent->id,
            'item_price' => 285,
        ])->save();

        app(RegistrationPaymentService::class)->markOrderRegistrationsPaid($order, null, $user->id);

        $this->assertDatabaseHas('category_event_registrations', [
            'registration_id' => $registration->id,
            'category_event_id' => $categoryEvent->id,
            'payment_status_id' => 1,
            'payment_method' => 'wallet',
            'wallet_transaction_id' => $walletTransaction->id,
        ]);
    }

    public function test_registration_success_rejects_another_users_order(): void
    {
        $owner = User::factory()->create();
        $other = User::factory()->create();
        $order = RegistrationOrder::create(['user_id' => $owner->id, 'pay_status' => true]);

        $this->actingAs($other)
            ->get(route('frontend.registration.success', ['order' => $order->id]))
            ->assertForbidden();
    }

    public function test_payfast_finalization_recovers_missing_legacy_due_from_locked_item_totals(): void
    {
        $user = User::factory()->create();
        $order = RegistrationOrder::create([
            'user_id' => $user->id,
            'wallet_reserved' => 0,
            'payfast_amount_due' => 0,
            'wallet_debited' => false,
            'payfast_paid' => false,
            'pay_status' => false,
        ]);
        (new RegistrationOrderItems())->forceFill([
            'order_id' => $order->id,
            'item_price' => 100,
        ])->save();

        $finalized = app(RegistrationPaymentService::class)->finalizePayfastPayment($order, 100, [
            'pf_payment_id' => 'PF-LEGACY-DUE',
            'payment_method' => 'payfast',
        ]);

        $this->assertTrue((bool) $finalized->pay_status);
        $this->assertTrue((bool) $finalized->payfast_paid);
        $this->assertSame(100.0, (float) $finalized->payfast_amount_due);
        $this->assertSame('PF-LEGACY-DUE', $finalized->payfast_pf_payment_id);
    }

    public function test_legacy_due_recovery_still_rejects_an_amount_not_supported_by_item_totals(): void
    {
        $user = User::factory()->create();
        $order = RegistrationOrder::create([
            'user_id' => $user->id,
            'wallet_reserved' => 0,
            'payfast_amount_due' => 0,
            'wallet_debited' => false,
            'payfast_paid' => false,
            'pay_status' => false,
        ]);
        (new RegistrationOrderItems())->forceFill([
            'order_id' => $order->id,
            'item_price' => 100,
        ])->save();

        try {
            app(RegistrationPaymentService::class)->finalizePayfastPayment($order, 90, [
                'pf_payment_id' => 'PF-WRONG-AMOUNT',
                'payment_method' => 'payfast',
            ]);
            $this->fail('An amount not supported by the order item totals must be rejected.');
        } catch (\RuntimeException $exception) {
            $this->assertStringContainsString('Payment amount mismatch', $exception->getMessage());
        }

        $this->assertFalse((bool) $order->fresh()->pay_status);
        $this->assertFalse((bool) $order->fresh()->payfast_paid);
        $this->assertSame(0.0, (float) $order->fresh()->payfast_amount_due);
    }

    public function test_checkout_cancel_returns_to_the_orders_event_and_releases_reservation(): void
    {
        $user = User::factory()->create();
        $event = Event::factory()->create();
        $categoryEvent = CategoryEvent::factory()->for($event)->create();
        $order = RegistrationOrder::create([
            'user_id' => $user->id,
            'wallet_reserved' => 125,
            'payfast_amount_due' => 25,
            'total_fee' => 150,
            'pay_status' => false,
            'payfast_paid' => false,
            'wallet_debited' => false,
        ]);
        $player = Player::factory()->create();
        $registration = Registration::create([]);
        $registration->players()->attach($player);
        $entry = \App\Models\CategoryEventRegistration::create(['registration_id' => $registration->id,
            'category_event_id' => $categoryEvent->id, 'user_id' => $user->id, 'payment_status_id' => 0, 'status' => 'active']);
        $item = new RegistrationOrderItems();
        $item->forceFill([
            'order_id' => $order->id,
            'category_event_id' => $categoryEvent->id,
            'registration_id' => $registration->id, 'player_id' => $player->id, 'user_id' => $user->id,
            'item_price' => 150,
        ])->save();

        $this->actingAs($user)
            ->get(route('registration.hybrid.cancel', ['orderId' => $order->id]))
            ->assertRedirect(route('events.show', ['event' => $event->id]));

        $this->assertDatabaseHas('registration_orders', [
            'id' => $order->id,
            'wallet_reserved' => 0,
            'payfast_amount_due' => 0,
        ]);
        $this->assertSoftDeleted('category_event_registrations', ['id' => $entry->id]);
    }

    public function test_events_index_redirects_to_the_working_home_page(): void
    {
        $this->get(route('events.index'))
            ->assertRedirect(route('home'));
    }
}
