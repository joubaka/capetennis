<?php
namespace Tests\Feature;

use App\Domain\Finance\Services\{ClothingSupplierCosts, FinancialLedgerService};
use App\Models\{ClothingSupplierInvoice, ClothingSupplierPayment, Event, EventRegion, TeamRegion, User};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\{DB, Schema};
use Illuminate\Support\Str;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class ClothingSupplierCostsTest extends TestCase
{
    use RefreshDatabase;
    private Event $event;
    private EventRegion $region;
    private User $actor;

    protected function setUp(): void
    {
        parent::setUp();
        Role::findOrCreate('super-user', 'web');
        $this->actor = User::factory()->create()->assignRole('super-user');
        $type = \App\Models\EventType::unguarded(fn () => \App\Models\EventType::create(['name' => 'Supplier Team Event', 'type' => 2]));
        $this->event = Event::factory()->create(['eventType' => $type->id]);
        $region = TeamRegion::create(['region_name' => 'Synthetic Clothing Region', 'clothing_order' => false]);
        $id = DB::table('event_regions')->insertGetId(['event_id' => $this->event->id, 'region_id' => $region->id]);
        $this->region = EventRegion::findOrFail($id);
    }
    private function input(array $changes = []): array
    {
        return array_replace(['event_region_id' => $this->region->id, 'supplier' => 'Synthetic Supplier', 'reference' => 'INV-001',
            'invoice_on' => '2026-01-01', 'amount' => '301.03', 'request_token' => (string) Str::uuid()], $changes);
    }
    private function record(array $input)
    {
        return $this->actingAs($this->actor)->post(route('admin.events.clothing-suppliers.store', $this->event), $input);
    }

    public function test_paid_supplier_costs_are_exact_audited_idempotent_and_never_debit_central_or_tournament_ledgers(): void
    {
        $before = app(FinancialLedgerService::class)->buildForEvent($this->event)['totals'];
        $input = $this->input(['already_paid' => 1, 'paid_on' => '2026-01-02', 'payment_reference' => 'SUPPLIER-EFT']);
        $this->record($input)->assertRedirect()->assertSessionHasNoErrors();
        $this->record($input)->assertRedirect()->assertSessionHasNoErrors();
        $this->assertDatabaseCount('clothing_supplier_invoices', 1);
        $this->assertDatabaseCount('clothing_supplier_payments', 1);
        $this->assertDatabaseHas('clothing_supplier_payments', ['amount_cents' => 30103, 'recorded_by' => $this->actor->id]);
        $this->assertSame(2, DB::table('audit_events')->where('action', 'like', 'clothing_supplier.%')->count());
        $this->assertSame($before, app(FinancialLedgerService::class)->buildForEvent($this->event)['totals']);
        $this->assertDatabaseCount('event_expenses', 0);
        $this->assertDatabaseCount('event_payouts', 0);
        $this->assertDatabaseCount('wallet_transactions', 0);
        $report = app(ClothingSupplierCosts::class)->report($this->event)['regions'][$this->region->id];
        $this->assertSame(30103, $report['cost_cents']);
        $this->assertSame(30103, $report['paid_cents']);
        $this->assertSame(0, $report['outstanding_cents']);
        $page = $this->get(route('admin.events.finances', ['event' => $this->event, 'tab' => 'clothing']))->assertOk()
            ->assertSee('Synthetic Supplier')->assertSee('Funding / remittance reconciliation required');
        $pdf = $this->get(route('admin.events.finances.report.pdf', $this->event))->assertOk()->assertHeader('content-type', 'application/pdf');
        if ($path = getenv('CT_SUPPLIER_PROFIT_QA')) { file_put_contents($path.'/supplier.html', $page->getContent()); file_put_contents($path.'/supplier.pdf', $pdf->getContent()); }
        $this->record(array_replace($input, ['amount' => '301.04']))->assertSessionHasErrors('request_token');
        $this->record($this->input())->assertSessionHasErrors('reference');
    }

    public function test_unpaid_invoice_can_record_only_one_confirmed_full_payment_with_replay_protection(): void
    {
        $this->record($this->input())->assertSessionHasNoErrors();
        $invoice = ClothingSupplierInvoice::sole();
        $input = ['paid_on' => '2026-01-03', 'reference' => 'PAY-001', 'confirmed' => 1, 'request_token' => (string) Str::uuid()];
        $url = route('admin.events.clothing-suppliers.pay', [$this->event, $invoice]);
        $this->post($url, array_diff_key($input, ['confirmed' => true]))->assertSessionHasErrors('confirmed');
        $this->post($url, $input)->assertSessionHasNoErrors();
        $this->post($url, $input)->assertSessionHasNoErrors();
        $this->post($url, array_replace($input, ['reference' => 'TAMPERED']))->assertSessionHasErrors('request_token');
        $this->post($url, array_replace($input, ['request_token' => (string) Str::uuid()]))->assertSessionHasErrors('invoice');
        $this->assertDatabaseCount('clothing_supplier_payments', 1);
        $this->assertSame(0, app(ClothingSupplierCosts::class)->report($this->event)['regions'][$this->region->id]['outstanding_cents']);
    }

    public function test_reversal_retains_payment_evidence_and_allows_corrected_invoice_without_duplicate_active_cost(): void
    {
        $this->record($this->input(['already_paid' => 1, 'paid_on' => '2026-01-02', 'payment_reference' => 'ORIGINAL-PAID']))->assertSessionHasNoErrors();
        $invoice = ClothingSupplierInvoice::sole();
        $original = $invoice->toArray();
        $input = ['reason' => 'Corrected supplier invoice total', 'confirmed' => 1, 'request_token' => (string) Str::uuid()];
        $url = route('admin.events.clothing-suppliers.reverse', [$this->event, $invoice]);
        $this->post($url, $input)->assertSessionHasNoErrors();
        $this->post($url, $input)->assertSessionHasNoErrors();
        $this->assertSame($original, $invoice->fresh()->toArray());
        $this->record($this->input(['amount' => '100.01']))->assertSessionHasNoErrors();
        $this->record($this->input(['amount' => '100.01']))->assertSessionHasErrors('reference');
        $row = app(ClothingSupplierCosts::class)->report($this->event)['regions'][$this->region->id];
        $this->assertSame(10001, $row['cost_cents']);
        $this->assertSame(10001, $row['outstanding_cents']);
        $this->assertSame(30103, $row['paid_cents']);
        $this->assertSame(30103, $row['reversed_invoice_paid_cents']);
        $this->assertDatabaseCount('clothing_supplier_invoices', 3);
        $this->assertDatabaseCount('clothing_supplier_payments', 1);
        $page = $this->get(route('admin.events.finances', ['event' => $this->event, 'tab' => 'clothing']))->assertOk()
            ->assertSee('remains unreconciled')->assertSee('Margin is provisional');
        if ($path = getenv('CT_SUPPLIER_PROFIT_QA')) file_put_contents($path.'/supplier-correction.html', $page->getContent());
        foreach ([$invoice, ClothingSupplierPayment::sole()] as $evidence) {
            try { $evidence->delete(); $this->fail('Immutable evidence must remain.'); } catch (\Illuminate\Validation\ValidationException) {}
        }
    }

    public function test_roles_event_region_validation_precision_and_missing_schema_fail_closed(): void
    {
        $url = route('admin.events.clothing-suppliers.store', $this->event);
        $this->post($url, $this->input())->assertRedirect('login');
        $ordinary = User::factory()->create();
        \App\Models\EventAdmin::create(['event_id' => $this->event->id, 'user_id' => $ordinary->id]);
        $this->actingAs($ordinary)->post($url, $this->input())->assertForbidden();
        $this->get(route('admin.events.finances', ['event' => $this->event, 'tab' => 'clothing']))->assertOk()->assertDontSee('Record supplier invoice');
        $foreignEvent = Event::factory()->create();
        $foreign = EventRegion::findOrFail(DB::table('event_regions')->insertGetId(['event_id' => $foreignEvent->id, 'region_id' => $this->region->region_id]));
        $this->record($this->input(['event_region_id' => $foreign->id]))->assertSessionHasErrors('event_region_id');
        $this->record($this->input(['amount' => '1.001']))->assertSessionHasErrors('amount');
        $this->record($this->input(['already_paid' => 1]))->assertSessionHasErrors('paid_on');
        $this->partialMock(ClothingSupplierCosts::class)->shouldReceive('available')->andReturnFalse();
        $this->get(route('admin.events.finances', ['event' => $this->event, 'tab' => 'clothing']))->assertOk()->assertSee('reviewed database migration')->assertDontSee('Record supplier invoice');
        $this->record($this->input())->assertStatus(503);
    }

    public function test_critical_audit_failure_rolls_back_invoice_and_atomic_payment(): void
    {
        config(['audit.enabled' => false]);
        try {
            app(ClothingSupplierCosts::class)->invoice($this->event, $this->actor, $this->input(['already_paid' => true, 'paid_on' => '2026-01-02', 'payment_reference' => 'PAID']));
            $this->fail('Audit failure must roll back.');
        } catch (\RuntimeException $e) { $this->assertStringContainsString('audit evidence', $e->getMessage()); }
        $this->assertDatabaseCount('clothing_supplier_invoices', 0);
        $this->assertDatabaseCount('clothing_supplier_payments', 0);
    }

    public function test_rejected_invoice_preserves_exact_region_confirmation_and_visible_validation_error(): void
    {
        $otherRegion = TeamRegion::create(['region_name' => 'Second Region', 'clothing_order' => false]);
        $scope = DB::table('event_regions')->insertGetId(['event_id' => $this->event->id, 'region_id' => $otherRegion->id]);
        $pageUrl = route('admin.events.finances', ['event' => $this->event, 'tab' => 'clothing']);
        $this->actingAs($this->actor)->from($pageUrl)->post(route('admin.events.clothing-suppliers.store', $this->event), $this->input(['event_region_id' => $scope, 'already_paid' => 1]))->assertSessionHasErrors('paid_on');
        $page = $this->get($pageUrl)->assertOk()->assertSee('Record the actual supplier payment date and payment reference.');
        $document = new \DOMDocument(); @$document->loadHTML($page->getContent());
        $selected = (new \DOMXPath($document))->query('//*[@id="supplier-event_region_id"]/option[@selected]')->item(0);
        $this->assertSame((string) $scope, $selected->getAttribute('value'));
        $this->assertTrue((new \DOMXPath($document))->query('//input[@name="already_paid"]')->item(0)->hasAttribute('checked'));
    }

    public function test_supplier_history_stays_accessible_if_event_is_later_reclassified_without_clothing_orders(): void
    {
        $this->record($this->input())->assertSessionHasNoErrors();
        $type = \App\Models\EventType::unguarded(fn () => \App\Models\EventType::create(['name' => 'Reclassified Individual', 'type' => 1]));
        $this->event->update(['eventType' => $type->id]);
        $this->get(route('admin.events.finances', ['event' => $this->event, 'tab' => 'clothing']))->assertOk()->assertSee('Synthetic Supplier');
    }

    public function test_history_is_bounded_but_region_totals_include_all_invoices_and_page_two_is_event_scoped(): void
    {
        $service = app(ClothingSupplierCosts::class);
        foreach (range(1, 51) as $n) $service->invoice($this->event, $this->actor, $this->input(['reference' => 'PAGE-'.$n, 'amount' => '1.01']));
        $row = $service->report($this->event)['regions'][$this->region->id];
        $this->assertCount(50, $row['invoices']); $this->assertSame(51, $row['history_count']);
        $this->assertSame(5151, $row['cost_cents']); $this->assertSame(5151, $row['outstanding_cents']);
        $url = route('admin.events.clothing-suppliers.history', [$this->event, $this->region]);
        $this->actingAs($this->actor)->get($url.'?page=2')->assertOk()->assertViewHas('invoices', fn ($page) => $page->total() === 51 && $page->count() === 1);
        $this->get(route('admin.events.clothing-suppliers.history', [Event::factory()->create(), $this->region]))->assertNotFound();
    }
}
