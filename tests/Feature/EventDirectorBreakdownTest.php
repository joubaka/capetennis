<?php
namespace Tests\Feature;

use App\Domain\Finance\Services\{ClothingSupplierCosts, EventDirectorReconciliation};
use App\Models\{CategoryEvent, ClothingOrder, Event, EventAdmin, EventConvenor, EventExpense, EventPayout, EventRegion, EventRegionManager, RegistrationManualReceipt, RegistrationOrder, Team, TeamRegion, User};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class EventDirectorBreakdownTest extends TestCase
{
    use RefreshDatabase;
    private Event $event;
    private User $actor;
    private EventConvenor $director;
    private EventConvenor $other;

    protected function setUp(): void
    {
        parent::setUp();
        \Spatie\Permission\Models\Role::findOrCreate('admin', 'web');
        $this->actor = User::factory()->create()->assignRole('admin');
        $this->event = Event::factory()->create(['cape_tennis_fee' => 0]);
        EventAdmin::create(['event_id' => $this->event->id, 'user_id' => $this->actor->id]);
        $this->director = EventConvenor::create(['event_id' => $this->event->id, 'user_id' => User::factory()->create(['name' => 'Synthetic Director'])->id, 'role' => 'hoof']);
        $this->other = EventConvenor::create(['event_id' => $this->event->id, 'user_id' => User::factory()->create()->id, 'role' => 'hulp']);
        $order = RegistrationOrder::create(['user_id' => $this->actor->id, 'total_fee' => '1000.01', 'pay_status' => true]);
        RegistrationManualReceipt::create(['order_id' => $order->id, 'event_id' => $this->event->id, 'amount' => '1000.01', 'method' => 'eft', 'reference' => 'SYNTHETIC-INCOME', 'verified_by_user_id' => $this->actor->id, 'paid_at' => now()]);
        EventExpense::create(['event_id' => $this->event->id, 'paid_by_convenor_id' => $this->director->id, 'expense_type' => 'balls', 'amount' => '999', 'quantity' => '1.50', 'unit_price' => '20.02', 'description' => 'Calculated line cost']);
        EventExpense::create(['event_id' => $this->event->id, 'paid_by_convenor_id' => $this->director->id, 'expense_type' => 'venue', 'amount' => '10.00', 'reimbursed_at' => now(), 'description' => 'Legacy reimbursed cost']);
        EventExpense::create(['event_id' => $this->event->id, 'paid_by_convenor_id' => $this->other->id, 'expense_type' => 'venue', 'amount' => '100.00', 'description' => 'Other director expense']);
        $this->payment('100.00');
        $this->payment('5.01', ['purpose' => 'expense_reimbursement']);
        $this->payment('-10.00', ['purpose' => 'payout_reversal']);
        $this->payment('-20.00', ['purpose' => 'clothing_allocation_adjustment']);
    }
    private function payment(string $amount, array $changes = []): EventPayout
    {
        return EventPayout::create(array_replace(['event_id' => $this->event->id, 'convenor_id' => $this->director->id, 'recipient_user_id' => $this->director->user_id,
            'recipient_name' => $this->director->user->name, 'amount' => $amount, 'purpose' => 'director_payment', 'reference' => 'SOURCE-'.Str::random(8), 'paid_by' => $this->actor->id], $changes));
    }
    private function url(): string { return route('admin.events.director-breakdown', [$this->event, $this->director]); }
    private function snapshot(): array
    {
        return collect(['event_expenses', 'event_payouts', 'regional_clothing_settlements', 'clothing_supplier_invoices', 'clothing_supplier_payments', 'wallet_transactions'])
            ->mapWithKeys(fn ($table) => [$table => DB::table($table)->orderBy('id')->get()->toJson()])->all();
    }
    private function region(string $name, ?User $manager = null): EventRegion
    {
        $region = TeamRegion::create(['region_name' => $name, 'clothing_order' => false]);
        $scope = EventRegion::findOrFail(DB::table('event_regions')->insertGetId(['event_id' => $this->event->id, 'region_id' => $region->id]));
        EventRegionManager::create(['event_id' => $this->event->id, 'event_region_id' => $scope->id, 'region_id' => $region->id, 'user_id' => ($manager ?? $this->director->user)->id]);
        $team = Team::factory()->create(['category_event_id' => CategoryEvent::factory()->create(['event_id' => $this->event->id])->id, 'region_id' => $region->id]);
        ClothingOrder::create(['event_id' => $this->event->id, 'team_id' => $team->id, 'user_id' => $this->actor->id, 'pay_status' => 1, 'status' => 'completed', 'total' => '100.03', 'amount_paid' => '100.03', 'payfast_fee' => 0, 'paid_at' => now()]);
        return $scope;
    }

    public function test_sources_reconcile_exactly_with_signed_payments_legacy_reimbursements_and_profit_without_get_mutations(): void
    {
        EventExpense::create(['event_id' => $this->event->id, 'expense_type' => 'payfast', 'amount' => '999']); // Must not be synchronized on this GET.
        $before = $this->snapshot();
        $response = $this->actingAs($this->actor)->get($this->url())->assertOk()->assertHeader('cache-control', 'max-age=0, no-store, private')
            ->assertSee('Default 50/50')->assertSee('Calculated line cost')->assertDontSee('Other director expense')->assertSee('R 30.03')->assertSee('Accounting correction (no transfer)');
        $row = $response->viewData('row');
        foreach (['total_paid' => 40.03, 'reimbursed' => 15.01, 'profit_share_amount' => 429.99, 'director_paid' => 70.0, 'final_payout' => 385.01] as $key => $amount) $this->assertSame($amount, $row[$key], $key);
        $this->assertSame(2, $response->viewData('expenseHistory')->total());
        $this->assertSame(4, $response->viewData('paymentHistory')->total());
        $this->get($this->url())->assertOk();
        $this->assertSame($before, $this->snapshot());
        $this->director->update(['profit_share_pct' => 0]);
        $this->get($this->url())->assertOk()->assertViewHas('row', fn ($row) => $row['profit_share_source'] === 'Configured' && $row['profit_share_pct'] === 0.0 && $row['profit_share_amount'] === 0.0);
    }

    public function test_access_is_private_event_and_director_scoped_and_unsafe_pages_are_rejected(): void
    {
        $this->get($this->url())->assertRedirect('login');
        $this->actingAs(User::factory()->create())->get($this->url())->assertForbidden();
        $foreign = EventConvenor::create(['event_id' => Event::factory()->create()->id, 'user_id' => User::factory()->create()->id, 'role' => 'hoof']);
        $this->actingAs($this->actor)->get(route('admin.events.director-breakdown', [$this->event, $foreign]))->assertNotFound();
        $scorer = EventConvenor::create(['event_id' => $this->event->id, 'user_id' => User::factory()->create()->id, 'role' => 'score-keeper']);
        $this->get(route('admin.events.director-breakdown', [$this->event, $scorer]))->assertNotFound();
        foreach (['payment_page='.PHP_INT_MAX, 'expense_page[]=1', 'clothing_page=-1'] as $query) $this->getJson($this->url().'?'.$query)->assertUnprocessable();
    }

    public function test_attribution_keeps_conflicting_assigned_records_provisional_and_never_guesses_names_or_duplicate_accounts(): void
    {
        $conflict = $this->payment('2.00', ['recipient_user_id' => $this->other->user_id, 'recipient_name' => 'Conflicting recorded recipient']);
        $unbound = $this->payment('999.00', ['convenor_id' => null, 'recipient_user_id' => null, 'reference' => 'UNATTRIBUTED-NAME-ONLY']);
        $page = $this->actingAs($this->actor)->get($this->url())->assertOk()->assertSee('Recipient identity conflict')->assertSee('Conflicting recorded recipient')->assertDontSee('UNATTRIBUTED-NAME-ONLY');
        $this->assertTrue($page->viewData('row')['payment_resolution_required']);
        $this->assertSame(383.01, $page->viewData('row')['final_payout']);
        $this->assertSame(5, $page->viewData('paymentHistory')->total());
        // The current schema prevents duplicates; the canonical matcher must also
        // fail closed for an ambiguous historical/imported director collection.
        $duplicate = $this->director->replicate(); $duplicate->id = 999999;
        $legacy = $this->payment('888.00', ['convenor_id' => null, 'reference' => 'AMBIGUOUS-SAME-ACCOUNT']);
        $matches = EventDirectorReconciliation::paymentsForDirector($this->event->convenors()->get()->push($duplicate), EventDirectorReconciliation::paymentsForEvent($this->event), $this->director);
        $this->assertFalse($matches->contains('id', $legacy->id));
        $this->assertSame(5, $matches->count());
    }

    public function test_card_previews_are_bounded_full_histories_paginate_and_financial_sections_precede_entry_statistics(): void
    {
        foreach (range(1, 12) as $n) {
            EventExpense::create(['event_id' => $this->event->id, 'paid_by_convenor_id' => $this->director->id, 'expense_type' => 'balls', 'amount' => '1.00', 'description' => 'Paged expense '.$n]);
            $this->payment('1.00');
        }
        $this->region('Separate Clothing Region');
        $page = $this->actingAs($this->actor)->get(route('admin.events.finances', $this->event))->assertOk();
        $doc = new \DOMDocument(); @$doc->loadHTML($page->getContent()); $xpath = new \DOMXPath($doc);
        $cards = $doc->getElementById('finance-convenor-payouts');
        $this->assertStringNotContainsString('Separate Clothing Region', $cards->textContent);
        $this->assertSame(5, $xpath->query('(//*[@data-director-card-breakdown])[1]//table[@data-director-expense-preview]/tbody/tr')->length);
        $this->assertSame(5, $xpath->query('(//*[@data-director-card-breakdown])[1]//table[@data-director-payment-preview]/tbody/tr')->length);
        $this->assertSame(1, $xpath->query('//*[@id="finance-panel-breakdown"]//*[@id="finance-convenor-payouts"]')->length);
        $content = $page->getContent();
        $this->assertLessThan(strpos($content, 'Entry and withdrawal summary'), strpos($content, 'id="finance-convenor-payouts"'));
        $this->assertLessThan(strpos($content, 'Entry and withdrawal summary'), strpos($content, 'id="finance-regional-clothing-summary"'));
        $detail = $this->get($this->url())->assertOk();
        $this->assertSame(14, $detail->viewData('expenseHistory')->total()); $this->assertCount(10, $detail->viewData('expenseHistory'));
        $this->assertSame(16, $detail->viewData('paymentHistory')->total()); $this->assertCount(10, $detail->viewData('paymentHistory'));
        $paginationDocument = new \DOMDocument(); @$paginationDocument->loadHTML($detail->getContent());
        $paginationXpath = new \DOMXPath($paginationDocument);
        foreach (['director-expense-history', 'director-payment-history'] as $section) {
            $this->assertGreaterThan(0, $paginationXpath->query('//*[@id="'.$section.'"]//ul[contains(concat(" ", normalize-space(@class), " "), " pagination ")]')->length);
            $this->assertSame(0, $paginationXpath->query('//*[@id="'.$section.'"]//svg')->length);
        }
        $this->assertStringContainsString('expense_page=2#director-expense-history', $detail->getContent());
        $this->assertStringContainsString('payment_page=2#director-payment-history', $detail->getContent());
        $second = $this->get($this->url().'?expense_page=2&payment_page=2')->assertOk();
        $this->assertCount(4, $second->viewData('expenseHistory')); $this->assertCount(6, $second->viewData('paymentHistory'));
        $this->assertSame($detail->viewData('row')['final_payout'], $second->viewData('row')['final_payout']);
        $this->get($this->url().'?expense_page=999999')->assertOk()->assertViewHas('expenseHistory', fn ($page) => $page->currentPage() === 2);
        $expense = $detail->viewData('expenseHistory')->first();
        $expenses = $this->get(route('admin.events.finances', ['event' => $this->event, 'tab' => 'expenses']))->assertOk();
        $doc = new \DOMDocument(); @$doc->loadHTML($expenses->getContent()); $this->assertNotNull($doc->getElementById('director-expense-'.$expense->id));
        if ($path = getenv('CT_DIRECTOR_BREAKDOWN_QA')) { file_put_contents($path.'/cards.html', $page->getContent()); file_put_contents($path.'/detail.html', $detail->getContent()); file_put_contents($path.'/page2.html', $second->getContent()); }
    }

    public function test_clothing_is_separate_exactly_linked_and_reversed_supplier_payments_do_not_become_another_tournament_debit(): void
    {
        $scope = $this->region('Matched Clothing Region');
        $this->region('Unmatched Different Account', User::factory()->create(['name' => $this->director->user->name]));
        \Spatie\Permission\Models\Role::findOrCreate('super-user', 'web');
        $super = User::factory()->create()->assignRole('super-user');
        $costs = app(ClothingSupplierCosts::class);
        $invoice = $costs->invoice($this->event, $super, ['event_region_id' => $scope->id, 'supplier' => 'Synthetic Supplier', 'reference' => 'SUPPLIER-001', 'amount' => '20.01', 'invoice_on' => '2026-01-01', 'already_paid' => 1, 'paid_on' => '2026-01-02', 'payment_reference' => 'ALREADY-PAID', 'request_token' => (string) Str::uuid()]);
        $costs->reverse($this->event, $invoice, $super, ['reason' => 'Invoice needs corrected supplier total', 'confirmed' => 1, 'request_token' => (string) Str::uuid()]);
        $before = $this->snapshot();
        $page = $this->actingAs($this->actor)->get($this->url())->assertOk()->assertSee('Matched Clothing Region')->assertDontSee('Unmatched Different Account')->assertSee('Payments on reversed supplier invoices remain unreconciled: R 20.01');
        $this->assertSame(385.01, $page->viewData('row')['final_payout']);
        $this->assertCount(1, $page->viewData('regionalReports'));
        $this->assertSame($before, $this->snapshot());
    }

    public function test_clothing_history_paginates_and_supplier_only_unattributed_region_stays_in_its_own_global_breakdown(): void
    {
        $scope = $this->region('Paged Clothing Region');
        foreach (range(1, 12) as $n) \App\Models\RegionalClothingSettlement::create([
            'event_id' => $this->event->id, 'event_region_id' => $scope->id, 'region_id' => $scope->region_id, 'region_name' => 'Paged Clothing Region',
            'kind' => 'payout', 'amount' => '1.00', 'recipient_name' => $this->director->user->name, 'occurred_at' => now(), 'reference' => 'CLOTHING-'.$n,
            'evidence' => 'Synthetic recorded evidence', 'recorded_by' => $this->actor->id, 'recorded_by_name' => $this->actor->name,
            'request_token' => (string) Str::uuid(), 'request_fingerprint' => str_repeat('a', 64),
        ]);
        $region = TeamRegion::create(['region_name' => 'Supplier-only Independent Region', 'clothing_order' => false]);
        $supplierScope = EventRegion::findOrFail(DB::table('event_regions')->insertGetId(['event_id' => $this->event->id, 'region_id' => $region->id]));
        \Spatie\Permission\Models\Role::findOrCreate('super-user', 'web');
        $super = User::factory()->create()->assignRole('super-user');
        app(ClothingSupplierCosts::class)->invoice($this->event, $super, ['event_region_id' => $supplierScope->id, 'supplier' => 'Separate Supplier', 'reference' => 'ONLY-INVOICE', 'amount' => '20.01', 'invoice_on' => '2026-01-01', 'request_token' => (string) Str::uuid()]);
        $page = $this->actingAs($this->actor)->get(route('admin.events.finances', $this->event))->assertOk()->assertSee('Supplier-only Independent Region')->assertSee('Supplier costs');
        $doc = new \DOMDocument(); @$doc->loadHTML($page->getContent());
        $this->assertStringNotContainsString('Supplier-only Independent Region', $doc->getElementById('finance-convenor-payouts')->textContent);
        $detail = $this->get($this->url())->assertOk()->assertDontSee('Supplier-only Independent Region');
        $this->assertSame(12, $detail->viewData('clothingHistory')->total()); $this->assertCount(10, $detail->viewData('clothingHistory'));
        $this->get($this->url().'?clothing_page=2')->assertOk()->assertViewHas('clothingHistory', fn ($page) => $page->count() === 2 && $page->total() === 12);
        $this->assertSame(385.01, $detail->viewData('row')['final_payout']);
    }

    public function test_compact_tables_hide_only_regions_without_activity_and_keep_settled_or_reversed_zero_histories(): void
    {
        $empty = TeamRegion::create(['region_name' => 'Empty No Transactions', 'clothing_order' => false]);
        DB::table('event_regions')->insert(['event_id' => $this->event->id, 'region_id' => $empty->id]);
        $settled = $this->region('Settled Zero Balance');
        \App\Models\RegionalClothingSettlement::create(['event_id' => $this->event->id, 'event_region_id' => $settled->id, 'region_id' => $settled->region_id,
            'region_name' => 'Settled Zero Balance', 'kind' => 'payout', 'amount' => '100.03', 'recipient_name' => 'Synthetic Director', 'occurred_at' => now(), 'reference' => 'SETTLED',
            'evidence' => 'Synthetic complete remittance evidence', 'recorded_by' => $this->actor->id, 'recorded_by_name' => $this->actor->name, 'request_token' => (string) Str::uuid(), 'request_fingerprint' => str_repeat('b', 64)]);
        $refunded = $this->region('Fully Refunded Zero Balance');
        $order = ClothingOrder::where('event_id', $this->event->id)->whereHas('team', fn ($query) => $query->where('region_id', $refunded->region_id))->firstOrFail();
        \App\Support\FinanceMutationScope::run('refund_state_write', fn () => \App\Models\ClothingRefund::create([
            'event_id' => $this->event->id, 'clothing_order_id' => $order->id, 'payer_id' => $order->user_id, 'requested_by' => $this->actor->id,
            'refund_method' => 'payfast', 'refund_status' => 'completed', 'refund_gross' => '100.03', 'refund_fee' => 0, 'refund_net' => '100.03',
            'refunded_at' => now(), 'reason' => 'Synthetic full refund', 'request_token' => (string) Str::uuid(), 'request_fingerprint' => str_repeat('c', 64),
        ]));
        $offsetRegion = TeamRegion::create(['region_name' => 'Offset History Net Zero', 'clothing_order' => false]);
        $offsetScope = EventRegion::findOrFail(DB::table('event_regions')->insertGetId(['event_id' => $this->event->id, 'region_id' => $offsetRegion->id]));
        foreach (['offset_in', 'offset_out'] as $kind) \App\Models\RegionalClothingSettlement::create([
            'event_id' => $this->event->id, 'event_region_id' => $offsetScope->id, 'region_id' => $offsetScope->region_id, 'region_name' => 'Offset History Net Zero',
            'kind' => $kind, 'amount' => '1.00', 'recipient_name' => 'Synthetic regional account', 'occurred_at' => now(), 'reference' => 'HISTORICAL-OFFSET',
            'evidence' => 'Synthetic historical agreed offset evidence', 'counterparty_event_region_id' => $settled->id, 'offset_agreement_confirmed' => true,
            'recorded_by' => $this->actor->id, 'recorded_by_name' => $this->actor->name, 'request_token' => (string) Str::uuid(), 'request_fingerprint' => str_repeat('d', 64),
        ]);
        $supplierRegion = TeamRegion::create(['region_name' => 'Reversed Supplier Zero Cost', 'clothing_order' => false]);
        $scope = EventRegion::findOrFail(DB::table('event_regions')->insertGetId(['event_id' => $this->event->id, 'region_id' => $supplierRegion->id]));
        \Spatie\Permission\Models\Role::findOrCreate('super-user', 'web'); $super = User::factory()->create()->assignRole('super-user');
        $costs = app(ClothingSupplierCosts::class);
        $invoice = $costs->invoice($this->event, $super, ['event_region_id' => $scope->id, 'supplier' => 'Synthetic supplier', 'reference' => 'ZERO-HISTORY', 'amount' => '1.01', 'invoice_on' => '2026-01-01', 'request_token' => (string) Str::uuid()]);
        $costs->reverse($this->event, $invoice, $super, ['reason' => 'Synthetic duplicate invoice correction', 'confirmed' => 1, 'request_token' => (string) Str::uuid()]);
        $page = $this->actingAs($this->actor)->get(route('admin.events.finances', $this->event))->assertOk();
        $doc = new \DOMDocument(); @$doc->loadHTML($page->getContent()); $xpath = new \DOMXPath($doc);
        $clothing = $doc->getElementById('finance-regional-clothing-summary');
        $this->assertStringNotContainsString('Empty No Transactions', $clothing->textContent);
        $this->assertStringContainsString('Settled Zero Balance', $clothing->textContent);
        $this->assertStringContainsString('Reversed Supplier Zero Cost', $clothing->textContent);
        $this->assertStringContainsString('Fully Refunded Zero Balance', $clothing->textContent);
        $this->assertStringContainsString('Offset History Net Zero', $clothing->textContent);
        $this->assertSame(4, $xpath->query('//*[@id="finance-regional-clothing-summary"]//*[@data-clothing-breakdown-region]')->length);
        $this->assertSame(4, $xpath->query('//*[@id="finance-regional-clothing-summary"]//table[@aria-label="Regional clothing figures"]')->length);
        $this->assertSame(1, $xpath->query('//table[@aria-label="Tournament income summary"]')->length);
        $this->assertStringContainsString('Pending registration refunds (liability)', $page->getContent());
        if ($path = getenv('CT_DIRECTOR_BREAKDOWN_QA')) file_put_contents($path.'/visibility.html', $page->getContent());
    }
}
