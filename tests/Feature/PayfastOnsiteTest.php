<?php

namespace Tests\Feature;

use App\Models\{CategoryAdjustment, CategoryEvent, ClothingOrder, Event, PayfastOnsiteAttempt, Player, PlayerPlusOrder, RegistrationOrder, RegistrationOrderItems, TeamPaymentOrder, User};
use App\Services\Payfast;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\{Cache, Http};
use Illuminate\Support\Str;
use Tests\TestCase;

class PayfastOnsiteTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.payfast.onsite_enabled' => true, 'services.payfast.sandbox_id' => 'synthetic-merchant',
            'services.payfast.sandbox_key' => 'synthetic-key', 'services.payfast.passphrase_sandbox' => 'synthetic-passphrase']);
        $this->withoutMiddleware([\App\Http\Middleware\EnsureAgreementAccepted::class, \App\Http\Middleware\EnsurePlayerProfileUpdated::class]);
        Http::preventStrayRequests();
    }

    private function checkout(): array
    {
        $payer = User::factory()->create();
        $event = Event::factory()->create();
        $category = CategoryEvent::factory()->create(['event_id' => $event->id]);
        $player = Player::factory()->create();
        $order = RegistrationOrder::create(['user_id' => $payer->id, 'total_fee' => 100, 'wallet_reserved' => 25,
            'payfast_amount_due' => 75, 'status' => 'pending', 'payfast_handed_off_at' => now()]);
        (new RegistrationOrderItems)->forceFill(['order_id' => $order->id, 'category_event_id' => $category->id,
            'player_id' => $player->id, 'user_id' => $payer->id, 'item_price' => 100])->save();
        $this->actingAs($payer);
        $payfast = new Payfast;
        $payfast->setMode(0);
        $payfast->setOrder($order);
        $payfast->setEvent($event);
        $payfast->setPlayerInfo($player);
        $payfast->custom_int4 = $payer->id;
        $payfast->setAmount(75);
        $payfast->setReturnUrl('https://localhost/registration/success');
        $payfast->setCancelUrl('https://localhost/checkout');
        return [$order, $payfast];
    }

    private function token(Payfast $payfast): string
    {
        $html = $payfast->getForm();
        $this->assertStringNotContainsString('synthetic-key', $html);
        $this->assertStringNotContainsString('name="amount"', $html);
        preg_match('/name="checkout_token" value="([^"]+)"/', $html, $match);
        return $match[1];
    }

    private function start(string $token)
    {
        return $this->post('https://localhost/payments/payfast/onsite', ['checkout_token' => $token]);
    }

    public function test_identifier_is_server_signed_exactly_priced_and_reused_after_cache_loss(): void
    {
        [$order, $payfast] = $this->checkout();
        Http::fake(['sandbox.payfast.co.za/onsite/process' => Http::response(['uuid' => 'synthetic-uuid'])]);
        $token = $this->token($payfast);
        $this->start($token)->assertOk()->assertSee('synthetic-uuid')->assertDontSee('synthetic-key');
        Cache::flush();
        $this->start($this->token($payfast))->assertOk();
        Http::assertSentCount(1);
        Http::assertSent(function ($request) use ($order) {
            $fields = $request->data();
            $signature = $fields['signature'];
            unset($fields['signature']);
            $fields['passphrase'] = 'synthetic-passphrase';
            return $request->url() === 'https://sandbox.payfast.co.za/onsite/process'
                && $request['amount'] === '75.00' && $request['custom_int5'] === $order->id
                && $request['email_address'] === auth()->user()->email && $signature === md5(http_build_query($fields));
        });
        $this->assertDatabaseCount('payfast_onsite_attempts', 1);
        $this->assertDatabaseCount('wallet_transactions', 0);
        $this->assertFalse($order->fresh()->pay_status);
        $this->assertSame(25.0, $order->fresh()->wallet_reserved);
        $this->assertStringNotContainsString('synthetic-uuid', PayfastOnsiteAttempt::sole()->getRawOriginal('result'));
    }

    public function test_uncertain_provider_result_is_durable_and_cannot_be_retried(): void
    {
        [, $payfast] = $this->checkout();
        Http::fake(['*' => Http::response(['error' => 'synthetic private error'], 500)]);
        $token = $this->token($payfast);
        $this->start($token)->assertRedirect()->assertSessionHasErrors('payment');
        Cache::flush();
        $this->start($this->token($payfast))->assertRedirect()->assertSessionHasErrors('payment');
        Http::assertSentCount(1);
        $this->assertDatabaseCount('payfast_onsite_attempts', 1);
        $this->assertNull(PayfastOnsiteAttempt::sole()->result);
    }

    public function test_session_payer_http_and_feature_gates_prevent_provider_calls(): void
    {
        [, $payfast] = $this->checkout();
        $token = $this->token($payfast);
        $this->post('http://localhost/payments/payfast/onsite', ['checkout_token' => $token])->assertStatus(409);
        $this->actingAs(User::factory()->create());
        $this->start($token)->assertForbidden();
        $this->start(str_repeat('a', 48))->assertForbidden();
        config(['services.payfast.onsite_enabled' => false]);
        $this->start($token)->assertNotFound();
        Http::assertNothingSent();
    }

    public function test_stale_amount_player_paid_cancelled_and_expired_orders_cannot_start(): void
    {
        foreach (['amount', 'player', 'paid', 'cancelled', 'expired', 'payer'] as $case) {
            [$order, $payfast] = $this->checkout();
            $token = $this->token($payfast);
            match ($case) {
                'amount' => $order->update(['payfast_amount_due' => 76]),
                'player' => $order->items()->update(['player_id' => Player::factory()->create()->id]),
                'paid' => $order->update(['payfast_paid' => true]),
                'cancelled' => $order->update(['status' => 'cancelled']),
                'expired' => $order->update(['payfast_handed_off_at' => now()->subMinutes(30)]),
                'payer' => $order->update(['user_id' => User::factory()->create()->id]),
            };
            $this->start($token)->assertStatus($case === 'payer' ? 403 : 409);
        }
        Http::assertNothingSent();
        $this->assertDatabaseCount('payfast_onsite_attempts', 0);
        $this->assertDatabaseCount('wallet_transactions', 0);
    }

    public function test_plus_subscription_fields_and_distinct_order_scope_are_preserved(): void
    {
        [$ordinary, $payfast] = $this->checkout();
        $plus = PlayerPlusOrder::create(['player_id' => $ordinary->items()->first()->player_id, 'user_id' => auth()->id(),
            'request_token' => (string) Str::uuid(), 'price_cents' => 6900, 'payfast_amount_due' => 69,
            'status' => 'pending', 'plan' => 'monthly', 'recurring_consented_at' => now(),
            'payfast_handed_off_at' => now(), 'expires_at' => now()->addMinutes(5)]);
        $payfast->custom_str5 = 'PlayerPlus';
        $payfast->custom_int5 = $plus->id;
        $payfast->setAmount(69);
        $payfast->setMonthlySubscription(now()->addMonth()->toDateString());
        Http::fake(['*' => Http::response(['uuid' => 'plus-uuid'])]);
        $this->start($this->token($payfast))->assertOk();
        Http::assertSent(fn ($request) => $request['subscription_type'] === 1 && $request['frequency'] === 3
            && $request['cycles'] === 0 && $request['amount'] === '69.00' && $request['custom_str5'] === 'PlayerPlus');
        $this->assertFalse($ordinary->fresh()->pay_status);
        $this->assertFalse($plus->fresh()->pay_status);
        $this->assertDatabaseCount('player_plus_memberships', 0);
    }

    public function test_team_clothing_and_adjustment_adapters_preserve_exact_identity_and_notification(): void
    {
        Http::fake(['*' => Http::response(['uuid' => 'adapter-uuid'])]);
        foreach (['TeamOrder', 'ClothingOrder', 'CategoryAdjustment'] as $type) {
            [$ordinary, $payfast] = $this->checkout();
            $item = $ordinary->items()->with('category_event')->first();
            $common = ['user_id' => auth()->id(), 'player_id' => $item->player_id, 'event_id' => $item->category_event->event_id,
                'payfast_amount_due' => 75];
            $order = match ($type) {
                'TeamOrder' => TeamPaymentOrder::create($common + ['total_amount' => 100, 'wallet_reserved' => 25, 'payfast_handed_off_at' => now()]),
                'ClothingOrder' => ClothingOrder::create($common + ['total' => 75, 'subtotal' => 75, 'status' => 'pending']),
                'CategoryAdjustment' => CategoryAdjustment::create($common + ['actor_id' => auth()->id(), 'entry_id' => 1,
                    'source_category_id' => $item->category_event_id, 'target_category_id' => $item->category_event_id,
                    'request_token' => (string) Str::uuid(), 'payment_before' => [], 'target_fee' => 175, 'difference' => 75,
                    'status' => 'pending', 'expires_at' => now()->addMinutes(5), 'payfast_handed_off_at' => now()]),
            };
            $payfast->custom_str5 = $type;
            $payfast->custom_int5 = $order->id;
            $this->start($this->token($payfast))->assertOk();
            $expectedNotify = $type === 'TeamOrder' ? $payfast->notify_url_team : $payfast->notify_url;
            Http::assertSent(fn ($request) => $request['custom_str5'] === $type && $request['custom_int5'] === $order->id
                && $request['custom_int2'] === $item->player_id && $request['custom_int3'] === $item->category_event->event_id
                && $request['notify_url'] === $expectedNotify && $request['amount'] === '75.00');
            $payfast->custom_int3 = Event::factory()->create()->id;
            $this->start($this->token($payfast))->assertStatus(409);
        }
        Http::assertSentCount(3);
        $this->assertDatabaseCount('payfast_onsite_attempts', 3);
        $this->assertDatabaseCount('wallet_transactions', 0);
    }

    public function test_hosted_checkout_remains_the_default_and_has_no_onsite_provider_attempt(): void
    {
        [, $payfast] = $this->checkout();
        config(['services.payfast.onsite_enabled' => false]);
        $html = $payfast->getForm();
        $this->assertStringContainsString('https://sandbox.payfast.co.za/eng/process', $html);
        $this->assertStringContainsString('name="amount" value="75.00"', $html);
        $this->assertStringNotContainsString('checkout_token', $html);
        Http::assertNothingSent();
        $this->assertDatabaseCount('payfast_onsite_attempts', 0);
    }
}
