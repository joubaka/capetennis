<?php

namespace Tests\Feature;

use App\Http\Controllers\Frontend\PlayerPlusController;
use App\Models\{AuditEvent, Player, PlayerPlusMembership, PlayerPlusOrder, SiteSetting, User};
use App\Services\Performance\{PlayerPlusService, PlayerRatingAccess};
use App\Support\Audit\AuditWriter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\{Bus, DB, Http, Mail};
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class PlayerPlusSuperUserTestCheckoutTest extends TestCase
{
    use RefreshDatabase;

    private User $payer;
    private User $authorizer;
    private Player $player;

    protected function setUp(): void
    {
        parent::setUp(); Mail::fake(); Bus::fake(); Http::preventStrayRequests();
        Role::findOrCreate('super-user', 'web');
        $this->authorizer = User::factory()->create(['email' => 'super-user-checkout@example.test'])->assignRole('super-user');
        $this->payer = User::factory()->create(['email' => 'payer-checkout@example.test']);
        $this->player = Player::factory()->create(['name' => 'Fictional', 'surname' => 'Test Player', 'userId' => 0]);
        SiteSetting::set(PlayerRatingAccess::SETTING, '0');
        SiteSetting::set(PlayerPlusService::PRICE_SETTING, '69900');
        config(['services.payfast.sandbox' => true, 'services.payfast.sandbox_id' => 'synthetic-merchant',
            'services.payfast.sandbox_key' => 'synthetic-key', 'services.payfast.passphrase_sandbox' => 'synthetic-passphrase']);
        $this->withoutMiddleware([\App\Http\Middleware\EnsureAgreementAccepted::class, \App\Http\Middleware\EnsurePlayerProfileUpdated::class]);
    }

    private function data(): array
    {
        return ['request_token' => (string) Str::uuid(), 'confirm' => '1', 'terms_version' => PlayerPlusController::TERMS_VERSION, 'payer_id' => $this->payer->id];
    }

    private function start(?string $token = null): PlayerPlusOrder
    {
        return app(PlayerPlusService::class)->startSuperUserTest($this->player, $this->authorizer, $this->payer, $token ?? (string) Str::uuid(), PlayerPlusController::TERMS_VERSION);
    }

    private function purchaseConsent(): array
    {
        return ['confirm' => '1', 'terms_version' => PlayerPlusController::TERMS_VERSION];
    }

    private function itn(PlayerPlusOrder $order): array
    {
        return ['custom_str5' => 'PlayerPlus', 'custom_int2' => $order->player_id, 'custom_int4' => $order->user_id,
            'custom_int5' => $order->id, 'payment_status' => 'COMPLETE', 'amount_gross' => '20.00', 'pf_payment_id' => 'synthetic-test-payment',
            'item_name' => 'Player Plus - 12 months'];
    }

    public function test_review_is_read_only_and_creation_is_fixed_audited_idempotent_and_payer_owned(): void
    {
        $review = $this->actingAs($this->authorizer)->get(route('superadmin.player-plus.test-checkout.show', ['player' => $this->player, 'payer' => $this->payer->id]))
            ->assertOk()->assertSee('R20.00')->assertSee('No automatic renewal')->assertSee($this->payer->email);
        if (getenv('CT_PLUS_TEST_CHECKOUT_QA_HTML') === '1') {
            \Illuminate\Support\Facades\File::ensureDirectoryExists(storage_path('framework/testing'));
            \Illuminate\Support\Facades\File::put(storage_path('framework/testing/plus-test-checkout-review.html'), $review->getContent());
        }
        $this->assertDatabaseCount('player_plus_orders', 0);
        $data = $this->data();
        $response = $this->post(route('superadmin.player-plus.test-checkout.store', $this->player), $data);
        $order = PlayerPlusOrder::sole();
        $response->assertOk()->assertSee(route('player-plus.orders.show', $order));
        $this->post(route('superadmin.player-plus.test-checkout.store', $this->player), $data)->assertOk();
        $this->assertDatabaseCount('player_plus_orders', 1);
        $this->assertSame(2000, $order->price_cents); $this->assertTrue($order->super_user_test);
        $this->assertSame('annual', $order->plan); $this->assertNull($order->recurring_consented_at);
        $this->assertNull($order->payfast_handed_off_at); $this->assertEquals(0, $order->wallet_reserved);
        $this->assertSame($this->payer->id, $order->user_id); $this->assertSame($this->player->id, $order->player_id);
        $this->assertDatabaseCount('player_plus_memberships', 0); $this->assertDatabaseCount('wallet_transactions', 0); $this->assertDatabaseCount('user_players', 0);
        $audit = AuditEvent::where('action', 'player-plus.super-user-test-created')->sole();
        $this->assertSame(2000, $audit->metadata['price_cents']); $this->assertSame($this->authorizer->id, $audit->actor_id);
        $this->assertSame(PlayerPlusController::TERMS_VERSION, $audit->metadata['terms_version']);
        $this->assertSame(69900, PlayerPlusService::priceCents()); $this->assertFalse(PlayerPlusService::salesEnabled());
        $payerReview = $this->actingAs($this->payer)->get(route('player-plus.orders.show', $order))->assertOk()->assertSee('Pay R20.00 with PayFast');
        if (getenv('CT_PLUS_TEST_CHECKOUT_QA_HTML') === '1') {
            \Illuminate\Support\Facades\File::put(storage_path('framework/testing/plus-test-checkout-payer.html'), $payerReview->getContent());
        }
        $this->assertFalse($this->payer->hasRole('super-user'));
        $this->assertSame($this->authorizer->id, $order->test_authorized_by);
        $this->assertDatabaseMissing('audit_events', ['action' => 'player-plus.test-purchase-accepted', 'subject_id' => (string) $order->id]);
        $this->postJson(route('player-plus.orders.pay', $order))->assertUnprocessable();
        $this->assertNull($order->fresh()->payfast_handed_off_at);
        try { app(PlayerPlusService::class)->handoff($order, $this->payer); $this->fail('Handoff bypassed payer consent'); }
        catch (\Symfony\Component\HttpKernel\Exception\HttpException $exception) { $this->assertSame(403, $exception->getStatusCode()); }
        $this->actingAs($this->authorizer)->get(route('player-plus.orders.show', $order))->assertForbidden();
        $other = User::factory()->create()->assignRole('super-user');
        $this->actingAs($other)->get(route('player-plus.orders.show', $order))->assertForbidden();
        $this->post(route('player-plus.orders.pay', $order), $this->purchaseConsent())->assertForbidden();
    }

    public function test_non_super_users_and_submitted_price_plan_payer_or_payment_options_are_rejected(): void
    {
        $this->withoutMiddleware(\Illuminate\Routing\Middleware\ThrottleRequests::class);
        $this->actingAs(User::factory()->create())->get(route('superadmin.player-plus.test-checkout.show', $this->player))->assertForbidden();
        $this->post(route('superadmin.player-plus.test-checkout.store', $this->player), $this->data())->assertForbidden();
        $this->actingAs($this->authorizer);
        foreach (['price_cents' => 1, 'quoted_price_cents' => 2000, 'plan' => 'monthly', 'payment_method' => 'wallet', 'super_user_test' => true,
            'recurring_consent' => 1, 'wallet_consent' => 1, 'user_id' => 999, 'player_id' => 999] as $field => $value) {
            $this->postJson(route('superadmin.player-plus.test-checkout.store', $this->player), $this->data() + [$field => $value])->assertUnprocessable();
        }
        $this->postJson(route('superadmin.player-plus.test-checkout.store', $this->player), ['request_token' => (string) Str::uuid(), 'terms_version' => PlayerPlusController::TERMS_VERSION])->assertUnprocessable();
        $this->assertDatabaseCount('player_plus_orders', 0); $this->assertDatabaseCount('transactions_pf', 0);
    }

    public function test_handoff_has_exact_twenty_rand_and_verified_payment_alone_activates_once_without_link_or_wallet_changes(): void
    {
        $order = $this->start();
        $this->actingAs($this->payer)->post(route('player-plus.orders.pay', $order), $this->purchaseConsent())->assertOk()
            ->assertSee('name="amount" value="20.00"', false)->assertDontSee('name="subscription_type"', false);
        $this->assertDatabaseCount('player_plus_memberships', 0);
        $service = app(PlayerPlusService::class);
        foreach (['19.99', '699.00'] as $wrong) {
            try { $service->receive(array_replace($this->itn($order), ['amount_gross' => $wrong])); $this->fail('Incorrect amount accepted'); }
            catch (ValidationException) {}
        }
        $service->receive(array_replace($this->itn($order), ['payment_status' => 'PENDING']));
        $this->assertDatabaseCount('transactions_pf', 0);
        $this->authorizer->removeRole('super-user'); // A later role change cannot discard a genuine verified provider payment.
        $service->receive($this->itn($order)); $service->receive($this->itn($order));
        $this->assertDatabaseCount('player_plus_memberships', 1); $this->assertDatabaseCount('transactions_pf', 1);
        $this->assertDatabaseCount('wallet_transactions', 0); $this->assertDatabaseCount('user_players', 0);
        $membership = PlayerPlusMembership::sole();
        $this->assertTrue($membership->starts_at->copy()->addYearNoOverflow()->equalTo($membership->ends_at));
        $this->assertTrue($order->fresh()->hasVerifiedSettlement());
        $this->assertDatabaseCount('player_plus_subscriptions', 0);
        $this->authorizer->assignRole('super-user');
        $replayed = $this->start($order->request_token);
        $this->assertSame($order->id, $replayed->id); $this->assertSame('completed', $replayed->status);
        try { $this->start(); $this->fail('Active membership was not protected'); } catch (ValidationException) {}
        $this->assertDatabaseCount('player_plus_orders', 1);
    }

    public function test_test_provenance_is_immutable_and_audit_failure_rolls_back_order_creation(): void
    {
        $this->mock(AuditWriter::class)->shouldReceive('record')->once()->andReturn(false);
        try { $this->start(); $this->fail('Unaudited checkout created'); } catch (\RuntimeException) {}
        $this->assertDatabaseCount('player_plus_orders', 0);
    }

    public function test_normal_and_test_requests_do_not_reuse_or_reprice_each_others_pending_orders(): void
    {
        SiteSetting::set(PlayerRatingAccess::SETTING, '1');
        $service = app(PlayerPlusService::class); $token = (string) Str::uuid();
        $normal = $service->start($this->player, $this->payer, $token);
        foreach ([$token, (string) Str::uuid()] as $requestToken) {
            try { $this->start($requestToken); $this->fail('Normal checkout reused as test'); } catch (ValidationException) {}
            catch (\Symfony\Component\HttpKernel\Exception\HttpException $exception) { $this->assertSame(409, $exception->getStatusCode()); }
        }
        $this->assertSame(69900, $normal->fresh()->price_cents); $this->assertFalse($normal->fresh()->super_user_test);
        $service->cancel($normal, $this->payer); $test = $this->start();
        foreach ([$test->request_token, (string) Str::uuid()] as $requestToken) {
            try { $service->start($this->player, $this->payer, $requestToken); $this->fail('Test checkout reused as normal'); } catch (ValidationException) {}
        }
        $this->assertSame(2000, $test->fresh()->price_cents); $this->assertDatabaseCount('player_plus_orders', 2);
        try { $test->update(['super_user_test' => false]); $this->fail('Immutable test flag changed'); } catch (\LogicException) {}
        $this->assertTrue($test->fresh()->super_user_test);
    }

    public function test_test_request_tokens_remain_bound_to_exact_player_and_payer(): void
    {
        $order = $this->start(); $service = app(PlayerPlusService::class);
        foreach ([[Player::factory()->create(), $this->payer], [$this->player, User::factory()->create()->assignRole('super-user')]] as [$player, $payer]) {
            try { $service->startSuperUserTest($player, $this->authorizer, $payer, $order->request_token, PlayerPlusController::TERMS_VERSION); $this->fail('Request token crossed payer or player'); }
            catch (\Symfony\Component\HttpKernel\Exception\HttpException $exception) { $this->assertSame(409, $exception->getStatusCode()); }
        }
        try { $service->startSuperUserTest($this->player, User::factory()->create()->assignRole('super-user'), $this->payer, $order->request_token, PlayerPlusController::TERMS_VERSION); $this->fail('Request token crossed authorizer'); }
        catch (\Symfony\Component\HttpKernel\Exception\HttpException $exception) { $this->assertSame(409, $exception->getStatusCode()); }
        $this->assertDatabaseCount('player_plus_orders', 1); $this->assertDatabaseCount('player_plus_memberships', 0);
    }

    public function test_missing_audit_blocks_handoff_and_verified_payment_is_retained_for_reconciliation(): void
    {
        $service = app(PlayerPlusService::class); $order = $this->start();
        AuditEvent::where('action', 'player-plus.super-user-test-created')->where('subject_id', (string) $order->id)->delete();
        $this->actingAs($this->payer)->post(route('player-plus.orders.pay', $order), $this->purchaseConsent())->assertForbidden();
        $this->assertNull($order->fresh()->payfast_handed_off_at);
        $paidOrder = $service->startSuperUserTest(Player::factory()->create(), $this->authorizer, $this->payer, (string) Str::uuid(), PlayerPlusController::TERMS_VERSION);
        $service->acceptSuperUserTestAndHandoff($paidOrder, $this->payer, PlayerPlusController::TERMS_VERSION, true);
        AuditEvent::where('action', 'player-plus.super-user-test-created')->where('subject_id', (string) $paidOrder->id)->delete();
        $service->receive($this->itn($paidOrder));
        $this->assertSame('reconciliation_required', $paidOrder->fresh()->status);
        $this->assertDatabaseCount('transactions_pf', 1); $this->assertDatabaseCount('player_plus_memberships', 0);
        $this->assertDatabaseCount('wallet_transactions', 0);
    }

    public function test_role_revocation_blocks_handoff_and_late_verified_payment_reconciles_without_membership(): void
    {
        $service = app(PlayerPlusService::class); $order = $this->start();
        $this->authorizer->removeRole('super-user');
        $this->actingAs($this->payer)->post(route('player-plus.orders.pay', $order), $this->purchaseConsent())->assertForbidden();
        $this->authorizer->assignRole('super-user'); $service->acceptSuperUserTestAndHandoff($order, $this->payer, PlayerPlusController::TERMS_VERSION, true);
        $handoff = $order->fresh()->payfast_handed_off_at;
        $this->travel(6)->minutes(); $this->assertTrue($service->expireUnpaid($order));
        $service->receive($this->itn($order));
        $this->assertSame('reconciliation_required', $order->fresh()->status);
        $this->assertEquals($handoff, $order->fresh()->payfast_handed_off_at);
        $this->assertDatabaseCount('player_plus_memberships', 0); $this->assertDatabaseCount('wallet_transactions', 0);
        $this->assertDatabaseCount('transactions_pf', 1);
    }
}
