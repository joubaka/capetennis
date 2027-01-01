<?php

namespace Tests\Feature;

use App\Domain\Payments\Services\RegistrationPaymentService;
use App\Http\Middleware\{EnsureAgreementAccepted, EnsurePlayerProfileUpdated};
use App\Models\{CampConfiguration, CampNominee, CategoryEvent, Event, Player, PracticeCampPlan, RegistrationOrder, User};
use App\Services\Camps\{CampAdmission, CampInvitations, CampWorkflow};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\{DB, Mail};
use Illuminate\Support\Str;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class CampCheckoutTest extends TestCase
{
    use RefreshDatabase;

    protected function beforeRefreshingDatabase(): void
    {
        $this->assertTrue((DB::connection()->getDriverName() === 'mysql' && DB::connection()->getDatabaseName() === 'ct_testing')
            || (DB::connection()->getDriverName() === 'sqlite' && DB::connection()->getDatabaseName() === ':memory:'), 'Camp checkout tests require an isolated testing database.');
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(\Carbon\Carbon::parse('2026-11-20 10:00:00'));
        Mail::fake();
        DB::table('eventtypes')->insertOrIgnore(['id' => 2, 'name' => 'Camp', 'type' => 3]);
        $this->withoutMiddleware([EnsureAgreementAccepted::class, EnsurePlayerProfileUpdated::class]);
        config(['services.payfast.sandbox' => false, 'services.payfast.merchant_id' => 'test-merchant', 'services.payfast.passphrase_live' => 'test-passphrase', 'services.payment_failure_alert.enabled' => false]);
    }

    private function scenario(string $method, float $fee = 200.25, int $capacity = 10): array
    {
        Role::findOrCreate('super-user', 'web');
        $admin = User::factory()->create()->assignRole('super-user');
        $payer = User::factory()->create();
        $event = Event::factory()->create(['eventType' => 2, 'name' => 'Fictional Camp', 'start_date' => '2027-01-07', 'end_date' => '2027-01-09', 'deadline' => 0, 'entryFee' => $fee, 'published' => true, 'signUp' => true]);
        $division = CategoryEvent::factory()->create(['event_id' => $event->id, 'entry_fee' => $fee]);
        $player = Player::factory()->create(['name' => 'Fictional', 'surname' => 'Child', 'dateOfBirth' => '2018-04-05', 'gender' => 1]);
        $plan = PracticeCampPlan::create(['camp_key' => 'fictional-'.$event->id, 'event_id' => $event->id, 'created_by' => $admin->id, 'updated_by' => $admin->id, 'revision' => (string) Str::uuid(), 'candidates' => []]);
        CampConfiguration::create(['event_id' => $event->id, 'method' => $method, 'capacity' => $capacity, 'divisions' => [$division->id => ['min_age' => 9, 'max_age' => 10, 'gender' => 0]], 'revision' => (string) Str::uuid(), 'updated_by' => $admin->id]);
        return [$admin, $payer, $event, $division, $player, $plan];
    }

    private function checkout(User $payer, CategoryEvent $division, Player $player)
    {
        return $this->actingAs($payer)->post(route('pay.now.payfast'), ['terms_accepted' => '1', 'player' => [$player->id], 'category' => [$division->id]]);
    }

    private function packages(Event $event): void
    {
        CampConfiguration::where('event_id', $event->id)->firstOrFail()->update([
            'participation_fees' => ['camp' => 45000, 'capping' => 25000, 'both' => 70000],
            'programme' => ['morning_start' => '09:00', 'morning_end' => '12:00', 'afternoon_start' => '13:30', 'afternoon_end' => '16:00', 'capping_start' => '17:00'],
        ]);
    }

    public function test_ct_number_gate_requires_the_entire_sponsored_cart_before_creating_an_order(): void
    {
        [$admin, $payer, $event, $division, $player] = $this->scenario('open');
        $other = Player::factory()->create(['name' => 'Second', 'surname' => 'Camper', 'dateOfBirth' => '2018-05-05', 'gender' => 1]);
        app(\App\Services\PlayerNumberRequirement::class)->change($admin, true, 'initial');
        $numbers = app(\App\Services\PlayerNumberService::class);
        $issued = $numbers->submit($player, $admin, $numbers->snapshot($player), false, 'Staff verified the profile');
        $this->assertNotNull($issued);
        $cart = ['terms_accepted' => 1, 'player' => [$player->id, $other->id], 'category' => [$division->id, $division->id],
            'player_number' => [$issued, $issued]];
        $this->actingAs($payer)->post(route('pay.now.payfast'), $cart)->assertSessionHasErrors('player_number');
        $this->assertDatabaseCount('registration_orders', 0);
        $this->assertDatabaseCount('registrations', 0);
        $this->assertDatabaseCount('category_event_registrations', 0);
        $this->assertDatabaseCount('wallet_transactions', 0);
        $this->checkout($payer, $division, $player)->assertOk();
        $order = RegistrationOrder::sole();
        $this->assertSame($payer->id, $order->user_id);
        $this->assertSame(200.25, (float) $order->total_fee);
        $this->assertSame($player->id, (int) $order->items()->sole()->player_id);
        $this->assertDatabaseMissing('user_players', ['user_id' => $payer->id, 'player_id' => $player->id]);
    }

    public function test_participation_choices_use_exact_server_prices_and_preserve_sponsored_checkout(): void
    {
        foreach (['camp' => 450, 'capping' => 250, 'both' => 700] as $choice => $fee) {
            [$admin, $payer, $event, $division, $player, $plan] = $this->scenario('invitation_only');
            $this->packages($event);
            $nominee = app(CampWorkflow::class)->approve($admin, $plan, $player->id, $division->id, 'Reviewed ranking');
            $payment = $this->actingAs($payer)->post(route('pay.now.payfast'), ['terms_accepted' => 1, 'player' => [$player->id], 'category' => [$division->id],
                'camp_option' => [$choice], 'amount' => '0.01', 'item_price' => '0.01'])->assertOk()->assertSee(\App\Services\Camps\CampParticipation::LABELS[$choice]);
            $order = RegistrationOrder::where('user_id', $payer->id)->sole();
            $this->assertSame((float) $fee, (float) $order->total_fee);
            $item = $order->items()->sole();
            $this->assertSame($fee * 100, $item->camp_participation['fee_cents']);
            $this->assertSame($choice, $item->camp_participation['option']);
            $this->assertSame('17:00', $item->camp_participation['programme']['capping_start']);
            if ($choice === 'both' && getenv('CAMP_RENDER_FIXTURE')) {
                @mkdir(storage_path('framework/testing'), 0777, true);
                $registration = $this->get(route('register.register', [$event->id, 'camp_nominee' => $nominee->id]))->assertOk();
                file_put_contents(storage_path('framework/testing/camp-package-checkout.html'), $registration->getContent());
                file_put_contents(storage_path('framework/testing/camp-package-payment.html'), $payment->getContent());
            }
            $otherPayer = User::factory()->create();
            $this->actingAs($otherPayer)->post(route('pay.now.payfast'), ['terms_accepted' => 1, 'player' => [$player->id], 'category' => [$division->id], 'camp_option' => ['both']])->assertSessionHasErrors('camp_option');
            $this->assertSame(1, RegistrationOrder::where('user_id', $payer->id)->count());
        }
        $this->assertDatabaseCount('registration_orders', 3);
        $this->assertDatabaseCount('registration_order_items', 3);
        $this->assertDatabaseCount('user_players', 0);
    }

    public function test_choice_is_required_and_ordinary_events_reject_forged_options_and_admin_bypass(): void
    {
        [$admin, $payer, $event, $division, $player] = $this->scenario('open');
        $this->packages($event);
        $this->checkout($payer, $division, $player)->assertSessionHasErrors('camp_option');
        $this->assertDatabaseCount('registration_orders', 0);
        try { app(\App\Domain\Entries\Services\EntryService::class)->addPlayerAsAdmin($division, $player->id, $admin); $this->fail('Unpriced admin registration accepted'); }
        catch (\RuntimeException $exception) { $this->assertStringContainsString('attendance', $exception->getMessage()); }
        [, $otherPayer, , $ordinary, $otherPlayer] = $this->scenario('open');
        $this->actingAs($otherPayer)->post(route('pay.now.payfast'), ['terms_accepted' => 1, 'player' => [$otherPlayer->id], 'category' => [$ordinary->id], 'camp_option' => ['capping']])->assertSessionHasErrors('camp_option');
        $this->assertDatabaseCount('registration_orders', 0);
        $this->assertDatabaseCount('category_event_registrations', 0);
    }

    public function test_package_wallet_settlement_is_idempotent_attendance_is_separate_and_withdrawal_removes_it(): void
    {
        foreach (['camp' => 450, 'capping' => 250, 'both' => 700] as $choice => $fee) {
            [, $payer, $event, $division, $player] = $this->scenario('open'); $this->packages($event);
            $payer->wallet()->create()->transactions()->create(['type' => 'credit', 'amount' => $fee, 'source_type' => 'test']);
            $this->actingAs($payer)->post(route('pay.now.payfast'), ['terms_accepted' => 1, 'player' => [$player->id], 'category' => [$division->id], 'camp_option' => [$choice]])->assertOk();
            $order = RegistrationOrder::where('user_id', $payer->id)->sole();
            $payments = app(RegistrationPaymentService::class);
            $payments->reservePayment($order, $fee, 0); $payments->finalizeWalletPayment($order->fresh(), ['user_id' => $payer->id]);
            $payments->finalizeWalletPayment($order->fresh(), ['user_id' => $payer->id]);
            $attendance = app(\App\Services\Camps\CampParticipation::class);
            $this->assertSame($choice === 'capping' ? 0 : 1, $attendance->attendance($event->id, 'camp')->total());
            $this->assertSame($choice === 'camp' ? 0 : 1, $attendance->attendance($event->id, 'capping')->total());
            DB::table('category_event_registrations')->where('category_event_id', $division->id)->update(['status' => 'withdrawn', 'withdrawn_at' => now()]);
            $this->assertSame(0, $attendance->attendance($event->id, 'camp')->total());
            $this->assertSame(0, $attendance->attendance($event->id, 'capping')->total());
        }
        $this->assertDatabaseCount('wallet_transactions', 6);
        $this->assertDatabaseCount('registration_orders', 3);
    }

    public function test_package_payfast_settlement_retains_choice_and_amount_after_repricing_and_rejects_wrong_amount(): void
    {
        [$admin, $payer, $event, $division, $player] = $this->scenario('open'); $this->packages($event);
        $this->actingAs($payer)->post(route('pay.now.payfast'), ['terms_accepted' => 1, 'player' => [$player->id], 'category' => [$division->id], 'camp_option' => ['both']])->assertOk();
        $order = RegistrationOrder::where('user_id', $payer->id)->sole();
        app(RegistrationPaymentService::class)->preparePayfastHandoff($order, $payer, 0, 700);
        // Activating after handoff must never obstruct settlement of the existing order.
        app(\App\Services\PlayerNumberRequirement::class)->change($admin, true, 'initial');
        CampConfiguration::where('event_id', $event->id)->first()->update(['participation_fees' => ['camp' => 50000, 'capping' => 30000, 'both' => 80000]]);
        $payload = ['merchant_id' => 'test-merchant', 'payment_status' => 'COMPLETE', 'pf_payment_id' => 'PF-CAMP-PACKAGE', 'amount_gross' => '700.00',
            'custom_int5' => $order->id, 'custom_int4' => $payer->id, 'custom_int3' => $event->id, 'custom_int2' => $player->id, 'custom_int1' => $division->id];
        $send = function (array $fields) { $fields['signature'] = md5(http_build_query($fields).'&passphrase=test-passphrase'); return $this->call('POST', route('notify'), $fields, [], [], ['CONTENT_TYPE' => 'application/x-www-form-urlencoded'], http_build_query($fields)); };
        $send([...$payload, 'amount_gross' => '699.99'])->assertStatus(400);
        $send($payload)->assertOk(); $send($payload)->assertOk();
        $this->assertSame(70000, $order->items()->sole()->camp_participation['fee_cents']);
        $this->assertDatabaseCount('transactions_pf', 1); $this->assertDatabaseCount('category_event_registrations', 1);
    }

    public function test_package_purchase_cannot_move_division_or_replace_immutable_choice(): void
    {
        [$admin, $payer, $event, $division, $player] = $this->scenario('open'); $this->packages($event);
        $this->actingAs($payer)->post(route('pay.now.payfast'), ['terms_accepted' => 1, 'player' => [$player->id], 'category' => [$division->id], 'camp_option' => ['both']])->assertOk();
        $order = RegistrationOrder::where('user_id', $payer->id)->sole(); $item = $order->items()->sole();
        $snapshot = $item->camp_participation;
        try { $item->forceFill(['camp_participation' => [...$snapshot, 'option' => 'capping']])->save(); $this->fail('Saved attendance changed'); }
        catch (\RuntimeException $exception) { $this->assertStringContainsString('snapshot', $exception->getMessage()); }
        $item->refresh();
        $target = CategoryEvent::factory()->create(['event_id' => $event->id, 'entry_fee' => 100]);
        $entry = \App\Models\CategoryEventRegistration::where('registration_id', $item->registration_id)->sole();
        try { app(\App\Domain\Entries\Services\EntryService::class)->transferEntry($entry, $target, $admin, true); $this->fail('Package transferred'); }
        catch (\Illuminate\Validation\ValidationException $exception) { $this->assertStringContainsString('attendance option', $exception->getMessage()); }
        try { app(\App\Domain\Entries\Services\CategoryAdjustmentService::class)->quote($entry, $target, $payer); $this->fail('Package repriced as ordinary category'); }
        catch (\Illuminate\Validation\ValidationException $exception) { $this->assertStringContainsString('attendance option', $exception->getMessage()); }
        $this->assertSame($snapshot, $item->fresh()->camp_participation);
        $this->assertSame($division->id, $entry->fresh()->category_event_id);
        $this->assertDatabaseCount('registration_order_items', 1); $this->assertDatabaseCount('category_adjustments', 0);
    }

    public function test_ct_number_gate_applies_to_free_entries_and_switching_off_restores_registration(): void
    {
        [$admin, $payer, , $division, $player] = $this->scenario('open', 0);
        $gate = app(\App\Services\PlayerNumberRequirement::class);
        $gate->change($admin, true, 'initial');
        $this->checkout($payer, $division, $player)->assertSessionHasErrors('player_number');
        $this->assertDatabaseCount('registration_orders', 0);
        $this->assertDatabaseCount('category_event_registrations', 0);
        $gate->change($admin, false, $gate->state()['revision']);
        $this->checkout($payer, $division, $player)->assertRedirect();
        $this->assertTrue(RegistrationOrder::sole()->pay_status);
        $this->assertDatabaseCount('category_event_registrations', 1);
    }

    public function test_open_and_open_with_invitations_allow_unlinked_sponsor_free_checkout_and_replay_does_not_duplicate(): void
    {
        foreach (['open', 'open_with_invitations'] as $method) {
            [, $payer, $event, $division, $player] = $this->scenario($method, 0);
            $this->checkout($payer, $division, $player)->assertRedirect();
            $order = RegistrationOrder::where('user_id', $payer->id)->sole();
            $this->assertTrue($order->pay_status); $this->assertSame(0.0, (float) $order->total_fee);
            $this->assertDatabaseHas('category_event_registrations', ['category_event_id' => $division->id, 'payment_status_id' => 1, 'user_id' => $payer->id]);
            $this->checkout($payer, $division, $player)->assertSessionHasErrors();
            $this->assertSame(1, RegistrationOrder::where('user_id', $payer->id)->count());
        }
        $this->assertDatabaseCount('user_players', 0);
    }

    public function test_invitation_only_exact_division_gate_rejects_forgery_and_capacity_holds_release_only_on_canonical_cancellation(): void
    {
        [$admin, $payer, $event, $division, $player, $plan] = $this->scenario('invitation_only', 200.25, 1);
        $this->checkout($payer, $division, $player)->assertSessionHasErrors();
        $this->assertDatabaseCount('registration_orders', 0);
        app(CampWorkflow::class)->approve($admin, $plan, $player->id, $division->id, 'Reviewed');
        $foreign = CategoryEvent::factory()->create(['event_id' => $event->id]);
        $config = CampConfiguration::where('event_id', $event->id)->first();
        $config->update(['divisions' => array_replace($config->divisions, [$foreign->id => ['min_age' => 9, 'max_age' => 10, 'gender' => 0]])]);
        $this->checkout($payer, $foreign, $player)->assertSessionHasErrors();
        $this->checkout($payer, $division, $player)->assertOk();
        $order = RegistrationOrder::where('user_id', $payer->id)->sole();
        $this->assertSame(200.25, (float) $order->total_fee);
        $second = Player::factory()->create(['dateOfBirth' => '2018-05-01', 'gender' => 1]);
        app(CampWorkflow::class)->approve($admin, $plan, $second->id, $division->id, 'Reviewed');
        $secondPayer = User::factory()->create();
        $this->checkout($secondPayer, $division, $second)->assertSessionHasErrors('camp');
        $this->assertDatabaseCount('registration_orders', 1);
        app(RegistrationPaymentService::class)->cancelPayment($order);
        $this->assertSame([], app(CampAdmission::class)->occupied($event->id));
        $this->checkout($secondPayer, $division, $second)->assertOk();
        $this->assertDatabaseCount('registration_orders', 2); $this->assertDatabaseCount('user_players', 0);
    }

    public function test_wallet_camp_checkout_finalizes_once_and_tracks_paid_without_nominee_financial_writes(): void
    {
        [$admin, $payer, $event, $division, $player, $plan] = $this->scenario('invitation_only');
        $configuration = CampConfiguration::where('event_id', $event->id)->firstOrFail();
        $configuration->update(['registration_closes_at' => '2027-01-02 17:00:00']);
        $deadlineLabel = $configuration->fresh()->registration_closes_at->copy()->timezone('Africa/Johannesburg')->format('D d M Y H:i').' SAST';
        $this->get(route('events.show', $event))->assertOk()->assertSee($deadlineLabel);
        $nominee = app(CampWorkflow::class)->approve($admin, $plan, $player->id, $division->id, 'Reviewed');
        $this->actingAs($payer)->get(route('register.register', [$event->id, 'camp_nominee' => $nominee->id]))
            ->assertOk()->assertSee('>'.$player->full_name.'</option>', false);
        $payer->wallet()->create()->transactions()->create(['type' => 'credit', 'amount' => 200.25, 'source_type' => 'test']);
        $this->checkout($payer, $division, $player)->assertOk();
        $order = RegistrationOrder::where('user_id', $payer->id)->sole();
        $payments = app(RegistrationPaymentService::class);
        $payments->reservePayment($order, 200.25, 0);
        $payments->finalizeWalletPayment($order->fresh(), ['user_id' => $payer->id]);
        $payments->finalizeWalletPayment($order->fresh(), ['user_id' => $payer->id]);
        $this->assertSame('paid', app(CampInvitations::class)->participation($nominee));
        $this->assertDatabaseCount('wallet_transactions', 2);
        $this->assertDatabaseHas('wallet_transactions', ['type' => 'debit', 'amount' => 200.25]);
        $this->assertDatabaseCount('registration_orders', 1); $this->assertDatabaseCount('category_event_registrations', 1); $this->assertDatabaseCount('user_players', 0);
    }

    public function test_verified_camp_payfast_exact_amount_replay_preserves_original_admitted_checkout_after_settings_change(): void
    {
        [$admin, $payer, $event, $division, $player, $plan] = $this->scenario('invitation_only');
        $nominee = app(CampWorkflow::class)->approve($admin, $plan, $player->id, $division->id, 'Reviewed');
        $this->checkout($payer, $division, $player)->assertOk();
        $order = RegistrationOrder::where('user_id', $payer->id)->sole();
        app(RegistrationPaymentService::class)->preparePayfastHandoff($order, $payer, 0, 200.25);
        CampConfiguration::where('event_id', $event->id)->update(['registration_closes_at' => now()->subMinute()]);
        $event->update(['entryFee' => 999]); $division->update(['entry_fee' => 999]);
        $payload = ['merchant_id' => 'test-merchant', 'payment_status' => 'COMPLETE', 'pf_payment_id' => 'PF-CAMP-TEST', 'amount_gross' => '200.25',
            'custom_int5' => $order->id, 'custom_int4' => $payer->id, 'custom_int3' => $event->id, 'custom_int2' => $player->id, 'custom_int1' => $division->id];
        $send = function (array $fields) { $fields['signature'] = md5(http_build_query($fields).'&passphrase=test-passphrase'); return $this->call('POST', route('notify'), $fields, [], [], ['CONTENT_TYPE' => 'application/x-www-form-urlencoded'], http_build_query($fields)); };
        $send([...$payload, 'amount_gross' => '200.24'])->assertStatus(400);
        $send($payload)->assertOk(); $send($payload)->assertOk();
        $this->assertTrue($order->fresh()->pay_status);
        $this->assertSame('paid', app(CampInvitations::class)->participation($nominee));
        $this->assertDatabaseCount('transactions_pf', 1); $this->assertDatabaseCount('registration_orders', 1); $this->assertDatabaseCount('category_event_registrations', 1);
        $this->assertDatabaseHas('transactions_pf', ['pf_payment_id' => 'PF-CAMP-TEST', 'amount_gross' => 200.25]);
        $this->assertDatabaseCount('user_players', 0);
    }
}
