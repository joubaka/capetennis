<?php

namespace Tests\Feature;

use App\Domain\Finance\Services\{DirectorPaymentClothingAllocationService, EventDirectorReconciliation, FinancialLedgerService};
use App\Models\{CategoryEvent, ClothingOrder, DirectorPaymentClothingAllocation, Event, EventConvenor, EventExpense, EventPayout, EventRegion, EventRegionManager, RegionalClothingSettlement, RegistrationManualReceipt, RegistrationOrder, Team, TeamRegion, User};
use App\Support\FinanceMutationScope;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\{DB, Http, Schema};
use Illuminate\Support\Str;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class DirectorPaymentClothingAllocationTest extends TestCase
{
    use RefreshDatabase;

    public static function historicalAccessWindows(): array
    {
        return [
            'expired direct recipient' => ['2026-10-18 23:59:59', null, false],
            'future direct recipient' => [null, '2026-10-23 00:00:00', false],
            'expired confirmed recipient link' => ['2026-10-18 23:59:59', null, true],
            'future confirmed recipient link' => [null, '2026-10-23 00:00:00', true],
        ];
    }

    private Event $event;
    private User $actor;
    private EventConvenor $director;
    private EventPayout $source;
    private EventRegion $scope;
    private ClothingOrder $order;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(\Carbon\CarbonImmutable::parse('2026-10-22 12:00:00'));
        Role::findOrCreate('super-user', 'web');
        $this->actor = User::factory()->create()->assignRole('super-user');
        $this->actingAs($this->actor);
        $this->event = Event::factory()->create(['cape_tennis_fee' => 0]);
        $this->director = EventConvenor::create(['event_id' => $this->event->id, 'user_id' => User::factory()->create()->id, 'role' => 'hoof', 'profit_share_pct' => 100]);
        $region = TeamRegion::create(['region_name' => 'Synthetic allocation region']);
        $this->scope = EventRegion::findOrFail(DB::table('event_regions')->insertGetId(['event_id' => $this->event->id, 'region_id' => $region->id]));
        EventRegionManager::create(['event_id' => $this->event->id, 'event_region_id' => $this->scope->id, 'region_id' => $region->id, 'user_id' => $this->director->user_id]);
        $team = Team::factory()->create(['category_event_id' => CategoryEvent::factory()->create(['event_id' => $this->event->id])->id, 'region_id' => $region->id]);
        $this->order = ClothingOrder::create(['event_id' => $this->event->id, 'team_id' => $team->id, 'user_id' => User::factory()->create()->id,
            'pay_status' => 1, 'status' => 'completed', 'total' => '31000.27', 'amount_paid' => '31000.27', 'payfast_fee' => 0, 'paid_at' => '2026-09-01 12:00:00']);
        $this->source = EventPayout::create(['event_id' => $this->event->id, 'convenor_id' => $this->director->id, 'recipient_user_id' => $this->director->user_id,
            'recipient_name' => $this->director->user->name, 'amount' => '95000.73', 'purpose' => 'director_payment', 'funding_source' => 'registration_entries',
            'payment_method' => 'recorded_payment', 'paid_at' => '2026-10-20', 'paid_by' => $this->actor->id, 'idempotency_key' => (string) Str::uuid()]);
        Http::fake();
    }

    private function preview(string $amount = '31000.27', ?string $date = null): array
    {
        return app(DirectorPaymentClothingAllocationService::class)->preview($this->event, $this->source, $this->actor,
            ['event_region_id' => $this->scope->id, 'amount' => $amount, 'actual_paid_on' => $date]);
    }

    private function record(array $review, array $extra = [])
    {
        return $this->post(route('admin.events.director-clothing-allocations.store', [$this->event, $this->source]),
            $extra + ['review_token' => $review['review_token'], 'confirmed' => 1]);
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('historicalAccessWindows')]
    public function test_historical_allocation_uses_financial_identity_without_changing_operational_access(?string $expiresAt, ?string $startsAt, bool $confirmedLink): void
    {
        \Illuminate\Support\Facades\Mail::fake();
        // Synthetic original evidence: an already-paid clothing-inclusive director payment.
        DB::table('event_payouts')->where('id', $this->source->id)->update(['amount' => '32868.44', 'reference' => 'SYNTHETIC-CLOTHING-PAYMENT']);
        $this->source->refresh();
        $this->order->update(['total' => '32868.44', 'amount_paid' => '32868.44']);
        if ($confirmedLink) {
            $manager = User::factory()->create(['name' => 'Separate synthetic regional account']);
            EventRegionManager::where('event_region_id', $this->scope->id)->update(['user_id' => $manager->id]);
            \App\Models\EventRegionFinancialRecipientLink::create([
                'event_id' => $this->event->id, 'event_region_id' => $this->scope->id, 'region_id' => $this->scope->region_id,
                'source_manager_user_id' => $manager->id, 'target_convenor_id' => $this->director->id, 'target_user_id' => $this->director->user_id,
                'source_name' => $manager->name, 'target_name' => $this->director->user->name,
                'confirmed_by' => $this->director->user_id, 'confirmed_by_name' => $this->director->user->name,
                'evidence' => 'Synthetic existing same-person confirmation for this exact event and region.',
                'request_token' => (string) Str::uuid(), 'request_fingerprint' => str_repeat('a', 64), 'confirmed_at' => now()->subDays(5),
            ]);
        }
        $this->director->update(['expires_at' => $expiresAt, 'starts_at' => $startsAt]);
        $sourceBefore = $this->source->fresh()->getAttributes();
        $directorBefore = $this->director->fresh()->getAttributes();
        $rolesBefore = DB::table(config('permission.table_names.model_has_roles'))->orderBy('model_id')->get()->toJson();
        $ledger = app(FinancialLedgerService::class);
        $before = $ledger->buildForEvent($this->event)['totals'];
        $review = $this->preview('32868.44');
        $this->assertSame(3286844, $review['remaining_cents']);
        $this->assertSame(3286844, $review['allocation_cents']);
        $this->assertDatabaseCount('event_payouts', 1);
        $this->assertDatabaseCount('director_payment_clothing_allocations', 0);
        $this->record($review)->assertRedirect()->assertSessionHasNoErrors();
        $this->record($review)->assertRedirect()->assertSessionHasNoErrors();
        $allocation = DirectorPaymentClothingAllocation::sole();
        $this->assertSame(3286844, $allocation->amount_cents);
        $this->assertSame('-32868.44', $allocation->adjustment->amount);
        $this->assertSame('32868.44', $allocation->clothing->amount);
        $this->assertSame($this->source->recipient_user_id, $allocation->recipient_user_id);
        $this->assertSame($sourceBefore, $this->source->fresh()->getAttributes());
        $this->assertSame($directorBefore, $this->director->fresh()->getAttributes());
        $this->assertSame($rolesBefore, DB::table(config('permission.table_names.model_has_roles'))->orderBy('model_id')->get()->toJson());
        $this->assertDatabaseCount('event_payouts', 2);
        $this->assertDatabaseCount('regional_clothing_settlements', 1);
        $this->assertDatabaseCount('director_payment_clothing_allocations', 1);
        $after = $ledger->buildForEvent($this->event)['totals'];
        foreach (['combined_paid_out', 'balance', 'registration_net', 'clothing_net'] as $key) $this->assertSame($before[$key], $after[$key], $key);
        $this->assertSame(0.0, $after['total_paid_out']);
        $this->assertSame(32868.44, $after['clothing_paid_out']);
        $this->assertSame(0.0, $after['clothing_balance']);
        $this->assertSame(1, DB::table('audit_events')->where('action', 'director_payment.clothing_allocated')->count());
        $this->assertDatabaseCount('wallet_transactions', 0);
        $this->assertDatabaseCount('transactions_pf', 0);
        Http::assertNothingSent();
        \Illuminate\Support\Facades\Mail::assertNothingOutgoing();
    }

    public function test_allocation_reclassifies_exact_cash_once_in_full_and_fy_ledgers_without_changing_profit_or_original(): void
    {
        $ledger = app(FinancialLedgerService::class);
        $before = $ledger->buildForEvent($this->event)['totals'];
        $fy = $ledger->buildFySummaryRow($this->event);
        $original = $this->source->fresh()->getAttributes();
        $review = $this->preview();
        $this->assertSame(9500073, $review['remaining_cents']);
        $this->assertSame(3100027, $review['allocation_cents']);
        $this->assertDatabaseCount('event_payouts', 1);
        $this->assertDatabaseCount('regional_clothing_settlements', 0);
        $this->record($review)->assertRedirect()->assertSessionHasNoErrors();
        $allocation = DirectorPaymentClothingAllocation::sole();
        $after = $ledger->buildForEvent($this->event)['totals'];
        $afterFy = $ledger->buildFySummaryRow($this->event);
        foreach (['combined_paid_out', 'balance', 'registration_net', 'clothing_net'] as $key) $this->assertSame($before[$key], $after[$key], $key);
        foreach (['combined_paid_out', 'balance', 'registration_net', 'clothing_net'] as $key) $this->assertSame($fy[$key], $afterFy[$key], 'FY '.$key);
        $this->assertSame(64000.46, $after['total_paid_out']);
        $this->assertSame(31000.27, $after['clothing_paid_out']);
        $this->assertSame(-64000.46, $after['registration_balance']);
        $this->assertSame(0.0, $after['clothing_balance']);
        $this->assertSame(-64000.46, $after['balance']);
        $this->assertSame($original, $this->source->fresh()->getAttributes());
        $this->assertSame('-31000.27', $allocation->adjustment->amount);
        $this->assertNull($allocation->adjustment->settlement_details);
        $this->assertNull($allocation->adjustment->reversal_of_id);
        $cards = $this->get(route('admin.events.finances', $this->event))->assertOk();
        $document = new \DOMDocument(); @$document->loadHTML($cards->getContent()); $xpath = new \DOMXPath($document);
        $paymentTable = $xpath->query('//*[@data-director-payment-preview]')->item(0);
        $this->assertSame(1, $xpath->query('//*[@data-director-payment-preview]/tbody/tr[@data-canonical-payment-group]')->length);
        $this->assertSame(1, $paymentTable->getElementsByTagName('tbody')->item(0)->getElementsByTagName('tr')->length);
        $this->assertStringContainsString('Allocation #'.$allocation->id.' · correction #'.$allocation->registration_adjustment_id, preg_replace('/\s+/', ' ', $paymentTable->textContent));
        $this->assertStringContainsString('Clothing: R 31,000.27', $paymentTable->textContent);
        $this->assertStringContainsString('Paid: R 95,000.73', $paymentTable->textContent);
        $this->assertStringContainsString('R 64,000.46', $paymentTable->getElementsByTagName('tfoot')->item(0)->textContent);
        if ($path = getenv('CT_DIRECTOR_BREAKDOWN_QA')) file_put_contents($path.'/allocation-cards.html', $cards->getContent());
        $detail = $this->get(route('admin.events.director-breakdown', [$this->event, $this->director]))->assertOk()
            ->assertSee('Verified clothing allocation correction (no new cash)')->assertSee('R -31,000.27');
        $this->assertSame(64000.46, $detail->viewData('row')['director_paid']);
        $this->assertTrue($allocation->clothing->hasDateOnlyEvidence());
        $this->assertNull($allocation->clothing->event_payout_id);
        $this->assertSame(0.0, $ledger->buildPayoutRows($this->event)->first(fn ($row) => $row->model->id === $allocation->registration_adjustment_id)->cash_net);
        $recon = EventDirectorReconciliation::build($this->event->convenors()->get(), collect(), EventDirectorReconciliation::paymentsForEvent($this->event), 0);
        $this->assertSame(-64000.46, $recon->first()['final_payout']);
        $this->travel(20)->minutes();
        $this->record($review, ['amount' => '99999999.99'])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertDatabaseCount('event_payouts', 2);
        $this->assertDatabaseCount('regional_clothing_settlements', 1);
        $this->assertDatabaseCount('director_payment_clothing_allocations', 1);
        $this->assertSame(1, DB::table('audit_events')->where('action', 'director_payment.clothing_allocated')->count());
        $this->assertDatabaseCount('wallet_transactions', 0);
        $this->assertDatabaseCount('transactions_pf', 0);
        Http::assertNothingSent();
    }

    public function test_historical_recipient_access_does_not_bypass_super_user_or_exact_identity_and_financial_role_guards(): void
    {
        $this->director->update(['expires_at' => now()->subDay()]);
        $url = route('admin.events.director-clothing-allocations.preview', [$this->event, $this->source]);
        $input = ['event_region_id' => $this->scope->id, 'amount' => '1.23'];
        $this->actingAs($this->director->user)->post($url, $input)->assertForbidden();
        DB::table('event_payouts')->where('id', $this->source->id)->update(['recipient_user_id' => User::factory()->create()->id]);
        $this->actingAs($this->actor)->post($url, $input)->assertSessionHasErrors('payment');
        DB::table('event_payouts')->where('id', $this->source->id)->update(['recipient_user_id' => $this->director->user_id]);
        DB::table('event_convenors')->where('id', $this->director->id)->update(['role' => 'score-keeper']);
        $this->post($url, $input)->assertSessionHasErrors('payment');
        $this->assertDatabaseCount('director_payment_clothing_allocations', 0);
        $this->assertDatabaseCount('event_payouts', 1);
        $this->assertDatabaseCount('regional_clothing_settlements', 0);
    }

    public function test_partial_allocations_reject_independent_stale_review_and_never_exceed_source_or_region(): void
    {
        $first = $this->preview('100.01'); $stale = $this->preview('100.01');
        $this->record($first)->assertSessionHasNoErrors();
        $this->from(route('admin.events.director-clothing-allocations.preview', [$this->event, $this->source]))->record($stale)
            ->assertRedirect(route('admin.events.director-clothing-allocations.show', [$this->event, $this->source]))->assertSessionHasErrors('review_token');
        $this->record($this->preview('200.02'))->assertSessionHasNoErrors();
        $this->assertSame(30003, (int) DirectorPaymentClothingAllocation::sum('amount_cents'));
        $this->post(route('admin.events.director-clothing-allocations.preview', [$this->event, $this->source]), ['event_region_id' => $this->scope->id, 'amount' => '30700.25'])->assertSessionHasErrors('amount');
        $this->assertDatabaseCount('event_payouts', 3);
        $this->assertDatabaseCount('regional_clothing_settlements', 2);
    }

    public function test_known_and_unknown_payment_dates_preserve_precision_and_never_use_recording_time(): void
    {
        $this->post(route('admin.events.director-clothing-allocations.preview', [$this->event, $this->source]), ['event_region_id' => $this->scope->id, 'amount' => '1.23', 'actual_paid_on' => '2026-10-19'])->assertSessionHasErrors('actual_paid_on');
        DB::table('event_payouts')->where('id', $this->source->id)->update(['paid_at' => null]);
        $this->source->refresh();
        $this->post(route('admin.events.director-clothing-allocations.preview', [$this->event, $this->source]), ['event_region_id' => $this->scope->id, 'amount' => '1.23'])->assertSessionHasErrors('actual_paid_on');
        $review = $this->preview('1.23', '2026-10-20');
        $this->record($review)->assertSessionHasNoErrors();
        $this->assertNull($this->source->fresh()->paid_at);
        $this->assertTrue(DirectorPaymentClothingAllocation::sole()->source_date_was_unknown);
        $this->assertTrue(RegionalClothingSettlement::sole()->hasDateOnlyEvidence());
    }

    public function test_audit_failure_rolls_back_both_legs_allocation_and_clothing_activity(): void
    {
        $review = $this->preview('1.23');
        $activity = DB::table('activity_log')->count();
        config(['audit.enabled' => false]);
        try {
            app(FinancialLedgerService::class)->allocateDirectorPaymentToClothing($this->event, $this->source, $this->actor, ['review_token' => $review['review_token'], 'confirmed' => 1]);
            $this->fail('Missing audit must fail closed.');
        } catch (\RuntimeException $exception) { $this->assertStringContainsString('audit evidence', $exception->getMessage()); }
        $this->assertDatabaseCount('event_payouts', 1);
        $this->assertDatabaseCount('regional_clothing_settlements', 0);
        $this->assertDatabaseCount('director_payment_clothing_allocations', 0);
        $this->assertSame($activity, DB::table('activity_log')->count());
    }

    public function test_missing_confirmation_expiry_foreign_actor_and_event_cannot_record(): void
    {
        $review = $this->preview('1.23');
        $url = route('admin.events.director-clothing-allocations.store', [$this->event, $this->source]);
        $this->post($url, ['review_token' => $review['review_token']])->assertSessionHasErrors('confirmed');
        $this->post($url, ['review_token' => 'forged', 'confirmed' => 1])->assertSessionHasErrors('review_token');
        $other = User::factory()->create()->assignRole('super-user');
        $this->actingAs($other)->record($review)->assertSessionHasErrors('review_token');
        $foreign = Event::factory()->create();
        $this->actingAs($this->actor)->post(route('admin.events.director-clothing-allocations.store', [$foreign, $this->source]), ['review_token' => $review['review_token'], 'confirmed' => 1])->assertSessionHasErrors('review_token');
        $this->travel(16)->minutes();
        $this->record($review)->assertSessionHasErrors('review_token');
        $this->actingAs(User::factory()->create())->get(route('admin.events.director-clothing-allocations.show', [$this->event, $this->source]))->assertForbidden();
        $this->assertDatabaseCount('event_payouts', 1);
        $this->assertDatabaseCount('director_payment_clothing_allocations', 0);
    }

    public function test_changed_mapping_recovers_to_finance_get_without_post_only_redirect_loop(): void
    {
        $review = $this->preview('1.23');
        EventRegionManager::where('event_region_id', $this->scope->id)->update(['user_id' => User::factory()->create()->id]);
        $response = $this->from(route('admin.events.director-clothing-allocations.preview', [$this->event, $this->source]))->record($review);
        $response->assertSessionHasErrors('review_token');
        $this->get($response->headers->get('Location'))->assertOk();
        $this->assertDatabaseCount('director_payment_clothing_allocations', 0);
    }

    public function test_undated_receipts_are_not_historical_funding_evidence(): void
    {
        DB::table('clothing_orders')->where('id', $this->order->id)->update(['paid_at' => null]);
        $state = app(DirectorPaymentClothingAllocationService::class)->reviewSource($this->event, $this->source, $this->actor);
        $this->assertSame([], $state['regions']);
        $this->post(route('admin.events.director-clothing-allocations.preview', [$this->event, $this->source]), ['event_region_id' => $this->scope->id, 'amount' => '1.23'])->assertSessionHasErrors('amount');
        $this->assertDatabaseCount('regional_clothing_settlements', 0);
    }

    public function test_corrupt_linked_request_identity_blocks_replay_and_further_allocations(): void
    {
        $review = $this->preview('1.23');
        $this->record($review)->assertSessionHasNoErrors();
        $allocation = DirectorPaymentClothingAllocation::sole();
        DB::table('regional_clothing_settlements')->where('id', $allocation->clothing_settlement_id)->update(['request_token' => (string) Str::uuid()]);
        $this->record($review)->assertSessionHasErrors('allocation');
        $this->get(route('admin.events.director-clothing-allocations.show', [$this->event, $this->source]))->assertRedirect(route('admin.events.finances', $this->event).'?tab=reconciliation');
        $this->assertDatabaseCount('director_payment_clothing_allocations', 1);
    }

    public function test_old_source_allocation_evidence_remains_after_twenty_five_newer_payments(): void
    {
        $this->record($this->preview('1.23'))->assertSessionHasNoErrors();
        foreach (range(1, 26) as $i) {
            EventPayout::create(array_replace(array_diff_key($this->source->getAttributes(), array_flip(['id', 'created_at', 'updated_at'])), ['idempotency_key' => (string) Str::uuid()]));
        }
        $totals = app(DirectorPaymentClothingAllocationService::class)->historyTotals($this->event, EventDirectorReconciliation::paymentsForEvent($this->event));
        $this->assertSame(123, (int) $totals[$this->source->id]);
    }

    public function test_canonical_fallback_mapping_is_supported_and_changed_admin_membership_stales_review(): void
    {
        EventRegionManager::where('event_region_id', $this->scope->id)->delete();
        DB::table('event_admins')->insert(['event_id' => $this->event->id, 'user_id' => $this->director->user_id]);
        $review = $this->preview('1.23');
        DB::table('event_admins')->insert(['event_id' => $this->event->id, 'user_id' => User::factory()->create()->id]);
        $this->record($review)->assertSessionHasErrors('review_token');
        $this->assertDatabaseCount('director_payment_clothing_allocations', 0);
    }

    public function test_preview_renders_confirmation_and_can_export_synthetic_browser_fixture(): void
    {
        $start = $this->get(route('admin.events.director-clothing-allocations.show', [$this->event, $this->source]));
        $start->assertOk()->assertSee('Preview allocation');
        $history = $this->get(route('admin.events.finances', ['event' => $this->event, 'tab' => 'reconciliation']));
        $history->assertOk()->assertSee('Allocate to outstanding clothing');
        $response = $this->post(route('admin.events.director-clothing-allocations.preview', [$this->event, $this->source]), ['event_region_id' => $this->scope->id, 'amount' => '123.45']);
        $response->assertOk()->assertSee('Confirm accounting allocation')->assertSee('no new payment')->assertSee('date only; time unknown');
        if ($directory = getenv('CT_ALLOCATION_QA_DIR')) {
            file_put_contents($directory.'/preview.html', $response->getContent());
            file_put_contents($directory.'/start.html', $start->getContent());
            file_put_contents($directory.'/history.html', $history->getContent());
        }
        $this->assertDatabaseCount('event_payouts', 1);
        $this->assertDatabaseCount('director_payment_clothing_allocations', 0);
    }

    public function test_real_manual_receipt_without_model_property_renders_and_date_change_invalidates_review(): void
    {
        $order = RegistrationOrder::create(['user_id' => $this->actor->id, 'total_fee' => '456.78', 'pay_status' => true]);
        $receipt = RegistrationManualReceipt::create(['order_id' => $order->id, 'event_id' => $this->event->id, 'amount' => '456.78', 'method' => 'eft',
            'reference' => 'FICTIONAL-RECEIPT', 'verified_by_user_id' => $this->actor->id, 'paid_at' => '2026-09-01 12:00:00']);
        $this->get(route('admin.events.finances', ['event' => $this->event, 'tab' => 'reconciliation']))->assertOk()->assertSee('Allocate to outstanding clothing');
        $review = $this->preview('1.23');
        DB::table('registration_manual_receipts')->where('id', $receipt->id)->update(['paid_at' => '2026-10-21 12:00:00']);
        $this->record($review)->assertSessionHasErrors('review_token');
        $this->assertDatabaseCount('director_payment_clothing_allocations', 0);
    }

    public function test_current_receipts_do_not_fund_an_earlier_original_payment(): void
    {
        DB::table('clothing_orders')->where('id', $this->order->id)->update(['paid_at' => '2026-10-21 12:00:00']);
        $this->record($this->preview('1.23'))->assertSessionHasErrors();
        $this->assertDatabaseCount('event_payouts', 1);
        $this->assertDatabaseCount('regional_clothing_settlements', 0);
        $this->assertDatabaseCount('director_payment_clothing_allocations', 0);
    }

    public function test_missing_allocation_schema_hides_action_and_preserves_existing_finance_page(): void
    {
        $builder = Schema::getFacadeRoot();
        Schema::partialMock()->shouldReceive('hasTable')->andReturnUsing(fn ($table) => $table === 'director_payment_clothing_allocations' ? false : $builder->hasTable($table));
            $this->assertSame([], app(DirectorPaymentClothingAllocationService::class)->actions($this->event, $this->actor, collect([$this->source])));
            $this->get(route('admin.events.finances', ['event' => $this->event, 'tab' => 'reconciliation']))->assertOk()->assertDontSee('Allocate to outstanding clothing');
            $this->get(route('admin.events.director-clothing-allocations.show', [$this->event, $this->source]))->assertStatus(503);
    }

    public function test_repeated_partial_allocations_cannot_exceed_smaller_original_payment(): void
    {
        DB::table('event_payouts')->where('id', $this->source->id)->update(['amount' => '10.03']);
        $this->source->refresh();
        $this->record($this->preview('4.01'))->assertSessionHasNoErrors();
        $this->record($this->preview('6.02'))->assertSessionHasNoErrors();
        $this->post(route('admin.events.director-clothing-allocations.preview', [$this->event, $this->source]), ['event_region_id' => $this->scope->id, 'amount' => '0.01'])->assertSessionHasErrors('amount');
        $this->assertSame(1003, (int) DirectorPaymentClothingAllocation::sum('amount_cents'));
        $this->assertDatabaseCount('event_payouts', 3);
        $this->assertDatabaseCount('regional_clothing_settlements', 2);
    }

    public function test_pending_clothing_refund_reserves_cannot_be_allocated(): void
    {
        FinanceMutationScope::run('refund_state_write', fn () => \App\Models\ClothingRefund::create([
            'event_id' => $this->event->id, 'clothing_order_id' => $this->order->id, 'payer_id' => $this->order->user_id,
            'requested_by' => $this->actor->id, 'requested_by_name' => 'Fictional refund actor', 'request_token' => (string) Str::uuid(),
            'request_fingerprint' => str_repeat('a', 64), 'refund_method' => 'payfast', 'refund_status' => 'pending',
            'refund_gross' => '30000.00', 'refund_fee' => '0.00', 'refund_net' => '30000.00', 'reason' => 'Synthetic pending liability',
        ]));
        $state = app(DirectorPaymentClothingAllocationService::class)->reviewSource($this->event, $this->source, $this->actor);
        $this->assertSame(100027, $state['regions'][$this->scope->id]['available_cents']);
        $this->post(route('admin.events.director-clothing-allocations.preview', [$this->event, $this->source]), ['event_region_id' => $this->scope->id, 'amount' => '1000.28'])->assertSessionHasErrors('amount');
        $this->assertDatabaseCount('director_payment_clothing_allocations', 0);
    }

    public function test_full_net_expense_and_foreign_region_sources_are_not_eligible(): void
    {
        foreach ([['purpose' => 'expense_reimbursement'], ['settlement_details' => json_encode(['cash_cents' => 123])], ['reversal_of_id' => $this->source->id]] as $change) {
            DB::table('event_payouts')->where('id', $this->source->id)->update($change);
            $this->get(route('admin.events.director-clothing-allocations.show', [$this->event, $this->source]))->assertRedirect();
            DB::table('event_payouts')->where('id', $this->source->id)->update(['purpose' => 'director_payment', 'settlement_details' => null, 'reversal_of_id' => null]);
        }
        $this->post(route('admin.events.director-clothing-allocations.preview', [$this->event, $this->source]), ['event_region_id' => $this->scope->id + 999, 'amount' => '1.23'])->assertSessionHasErrors('amount');
        $this->assertDatabaseCount('director_payment_clothing_allocations', 0);
    }

    public function test_malformed_fallback_ranking_source_event_tuple_is_rejected(): void
    {
        EventRegionManager::where('event_region_id', $this->scope->id)->delete();
        DB::table('event_admins')->insert(['event_id' => $this->event->id, 'user_id' => $this->director->user_id]);
        $foreign = Event::factory()->create();
        DB::table('event_region_ranking_sources')->insert(['event_id' => $foreign->id, 'event_region_id' => $this->scope->id, 'region_id' => $this->scope->region_id, 'series_id' => \App\Models\Series::factory()->create()->id]);
        $review = $this->preview('1.23');
        $this->record($review)->assertSessionHasErrors('review_token');
        $this->assertDatabaseCount('director_payment_clothing_allocations', 0);
    }
}
