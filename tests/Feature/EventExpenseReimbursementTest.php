<?php

namespace Tests\Feature;

use App\Domain\Finance\Services\EventExpenseBatchService;
use App\Domain\Finance\Services\EventExpenseFinalizationService;
use App\Domain\Finance\Services\EventProfitAllocation;
use App\Domain\Finance\Services\FinancialLedgerService;
use App\Models\Event;
use App\Models\EventAdmin;
use App\Models\EventConvenor;
use App\Models\EventExpense;
use App\Models\EventPayout;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class EventExpenseReimbursementTest extends TestCase
{
    use RefreshDatabase;

    private Event $event;
    private User $admin;
    private EventConvenor $director;
    private EventExpense $expense;

    protected function setUp(): void
    {
        parent::setUp();
        $this->event = Event::factory()->create();
        Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);
        $this->admin = User::factory()->create();
        $this->admin->assignRole('admin');
        EventAdmin::create(['event_id' => $this->event->id, 'user_id' => $this->admin->id]);
        $this->director = EventConvenor::create(['event_id' => $this->event->id, 'user_id' => User::factory()->create()->id, 'role' => 'hulp', 'profit_share_pct' => 50]);
        $this->expense = EventExpense::create(['event_id' => $this->event->id, 'paid_by_convenor_id' => $this->director->id, 'expense_type' => 'balls', 'amount' => '63630.00', 'date' => '2026-10-20']);
    }

    private function data(array $changes = []): array
    {
        return array_replace(['convenor_id' => $this->director->id, 'amount' => '60000.00', 'idempotency_key' => (string) Str::uuid(), 'description' => 'Already paid from entries'], $changes);
    }

    private function record(array $data)
    {
        return $this->actingAs($this->admin)->post(route('admin.events.expense-reimbursements.store', $this->event), $data);
    }

    public function test_submitted_expense_can_be_reimbursed_without_approval_and_retries_are_harmless(): void
    {
        $url = route('admin.events.finances.expense.reimburse', $this->expense);
        $this->post($url)->assertRedirect('login');
        $this->actingAs(User::factory()->create())->post($url)->assertForbidden();
        $this->actingAs($this->admin)->post($url)->assertRedirect();
        $completedAt = $this->expense->fresh()->reimbursed_at;
        $this->assertNotNull($completedAt);
        $this->assertNull($this->expense->fresh()->approved_at);
        $this->assertSame($this->admin->id, $this->expense->fresh()->reimbursed_by);
        $this->post($url)->assertRedirect();
        $this->assertTrue($completedAt->equalTo($this->expense->fresh()->reimbursed_at));
        $this->assertDatabaseCount('event_expenses', 1);
        $this->assertDatabaseCount('event_payouts', 0);
    }

    public function test_partial_reimbursement_exact_amount_is_audited_and_idempotent(): void
    {
        $data = $this->data();
        $this->record($data)->assertRedirect(route('admin.events.finances', $this->event));
        $this->record($data)->assertRedirect();
        $this->assertDatabaseCount('event_payouts', 1);
        $this->assertDatabaseHas('event_payouts', ['amount' => '60000.00', 'purpose' => 'director_payment', 'funding_source' => 'registration_entries', 'paid_by' => $this->admin->id, 'recorded_by_name' => $this->admin->name, 'recipient_user_id' => $this->director->user_id, 'paid_at' => null]);
        $this->assertNull($this->expense->fresh()->approved_at);
        $this->assertNull($this->expense->fresh()->reimbursed_at);
        $type = new \App\Models\EventType;
        $type->forceFill(['name' => 'Team reimbursement test', 'type' => \App\Models\EventType::TEAM])->save();
        $this->event->update(['eventType' => $type->id]);
        $this->get(route('admin.events.overview', $this->event))->assertOk()->assertSee('Record payment to director')->assertViewHas('reimbursementPayments');
        $this->record(array_replace($data, ['amount' => '1']))->assertSessionHasErrors('amount');
        $response = $this->get(route('admin.events.finances', $this->event))->assertOk()->assertViewHas('totalExpenses', 63630.0);
        $row = $response->viewData('recon')->first();
        $this->assertSame(3630.0, $row['final_payout']);
        $this->assertSame(0.0, $row['reimbursed']);
        $this->assertSame(60000.0, $row['director_paid']);
        $this->assertSame(-63630.0, $response->viewData('netProfit'));
    }

    public function test_dated_retry_preserves_original_actor_and_record_count(): void
    {
        $data = $this->data(['paid_at' => '2026-01-01', 'amount' => '0.01']);
        $this->record($data)->assertRedirect();
        $original = EventPayout::first()->toArray();
        $this->record($data)->assertRedirect();
        $this->assertSame($original, EventPayout::first()->toArray());
        $this->assertDatabaseCount('event_payouts', 1);
        try { $this->director->user->delete(); $this->fail('Must retain director account'); } catch (\Illuminate\Validation\ValidationException) {}
        $this->assertDatabaseHas('event_convenors', ['id' => $this->director->id, 'user_id' => $this->director->user_id]);
    }

    public function test_authorization_cross_event_and_precision_reject_without_records(): void
    {
        $url = route('admin.events.expense-reimbursements.store', $this->event);
        $this->post($url, $this->data())->assertRedirect('login');
        $this->actingAs(User::factory()->create())->post($url, $this->data())->assertForbidden();
        $foreign = EventConvenor::create(['event_id' => Event::factory()->create()->id, 'user_id' => User::factory()->create()->id, 'role' => 'hulp']);
        $this->record($this->data(['convenor_id' => $foreign->id]))->assertSessionHasErrors('convenor_id');
        $this->record($this->data(['amount' => '1.001']))->assertSessionHasErrors('amount');
        $this->record($this->data(['amount' => '63630.01']))->assertSessionHasErrors('amount');
        $this->assertDatabaseCount('event_payouts', 0);
    }

    public function test_existing_legacy_reimbursements_reduce_available_amount_and_cannot_double_count(): void
    {
        EventExpense::create(['event_id' => $this->event->id, 'paid_by_convenor_id' => $this->director->id, 'expense_type' => 'venue', 'amount' => '100', 'reimbursed_at' => now(), 'approved_at' => now()]);
        $this->record($this->data(['amount' => '63630.01']))->assertSessionHasErrors('amount');
        $this->record($this->data())->assertRedirect();
        $this->expense->update(['approved_at' => now()]);
        $this->actingAs($this->admin)->post(route('admin.events.finances.expense.reimburse', $this->expense))->assertSessionHasErrors('expense');
        $this->assertNull($this->expense->fresh()->reimbursed_at);
        $this->record($this->data(['amount' => '3630.00']))->assertRedirect();
        $this->record($this->data(['amount' => '0.01']))->assertSessionHasErrors('amount');
        $this->assertDatabaseCount('event_payouts', 2);
    }

    public function test_interim_payment_allows_expense_corrections_without_rewriting_the_payment(): void
    {
        $this->record($this->data())->assertRedirect();
        $payout = EventPayout::firstOrFail()->getRawOriginal();
        $this->patchJson(route('admin.events.finances.expense.update', $this->expense), [
            'expense_type' => 'balls', 'amount' => '63620.01',
        ])->assertOk();
        $this->assertSame('63620.01', $this->expense->fresh()->amount);
        $this->deleteJson(route('admin.events.finances.expense.destroy', $this->expense))->assertOk();
        $this->assertDatabaseCount('event_expenses', 0);
        $this->assertDatabaseCount('event_payouts', 1);
        $this->assertSame($payout, EventPayout::firstOrFail()->getRawOriginal());
        $this->delete(route('admin.events.finances.convenor.destroy', $this->director))->assertSessionHasErrors('convenor');
    }

    public function test_finalization_is_explicit_stale_safe_event_scoped_and_idempotent(): void
    {
        $route = route('admin.events.expenses.finalize', $this->event);
        $super = User::factory()->create();
        $super->assignRole(Role::firstOrCreate(['name' => 'super-user', 'guard_name' => 'web']));
        $data = ['confirmed' => 1, 'version' => EventExpenseFinalizationService::version($this->event)];
        $this->actingAs($this->admin)->postJson($route, $data)->assertForbidden();
        $this->actingAs($super)->postJson($route, ['version' => $data['version']])->assertUnprocessable()->assertJsonValidationErrors('confirmed');
        $this->record($this->data())->assertRedirect();
        $this->actingAs($super)->postJson($route, $data)->assertUnprocessable()->assertJsonValidationErrors('expense');
        $this->assertNull($this->event->fresh()->expenses_finalized_at);

        $page = route('admin.events.finances', ['event' => $this->event, 'tab' => 'expenses']);
        $data['version'] = $this->get($page)->assertOk()->assertSee('Confirm payouts complete')->viewData('expenseVersion');
        $this->postJson($route, $data)->assertUnprocessable()
            ->assertJsonPath('message', 'Resolve outstanding tournament director payouts in Registration reconciliation before locking expenses.');
        $this->record($this->data(['amount' => '3630.00']))->assertRedirect();
        $data['version'] = $this->actingAs($super)->get($page)->assertOk()->viewData('expenseVersion');
        $other = Event::factory()->create();
        $this->postJson(route('admin.events.expenses.finalize', $other), $data)->assertUnprocessable();
        $this->post($route, $data)->assertRedirect($page);
        $finalized = $this->event->fresh()->getRawOriginal('expenses_finalized_at');
        $this->assertNotNull($finalized);
        $this->post($route, $data)->assertRedirect($page);
        $this->assertSame($finalized, $this->event->fresh()->getRawOriginal('expenses_finalized_at'));
        $this->assertNull($other->fresh()->expenses_finalized_at);
        $this->assertSame(1, DB::table('audit_events')->where('event_id', $this->event->id)->where('action', 'event_expenses.finalized')->count());
        $this->get($page)->assertOk()->assertSee('Tournament expenses are locked.')
            ->assertDontSee('aria-label="Delete expense"', false)->assertDontSee('Confirm payouts complete');
        $this->get(route('admin.events.expenses.edit', $this->event))->assertRedirect($page);
        $update = ['expense_type' => 'balls', 'amount' => '1.01'];
        $this->postJson(route('admin.events.finances.expense.store', $this->event), $update)->assertUnprocessable()->assertJsonValidationErrors('expense');
        $this->patchJson(route('admin.events.finances.expense.update', $this->expense), $update)->assertUnprocessable()->assertJsonValidationErrors('expense');
        $this->deleteJson(route('admin.events.finances.expense.destroy', $this->expense))->assertUnprocessable()->assertJsonValidationErrors('expense');
        $this->postJson(route('admin.events.finances.expense.reimburse', $this->expense))->assertUnprocessable()->assertJsonValidationErrors('expense');
        $this->putJson(route('admin.events.expenses.update', $this->event), ['form_complete' => 1, 'lines' => []])->assertUnprocessable()->assertJsonValidationErrors('expense');
        $this->assertSame('63630.00', $this->expense->fresh()->amount);
        $this->assertDatabaseCount('event_expenses', 1);
        $this->assertDatabaseCount('event_payouts', 2);
        $this->postJson(route('admin.events.finances.expense.store', $other), $update)->assertOk();
    }

    public function test_individually_reimbursed_expense_retains_payment_amount_and_receipt(): void
    {
        Storage::fake('public');
        Storage::disk('public')->put('receipts/original.pdf', 'receipt');
        $this->expense->update(['receipt_path' => 'receipts/original.pdf']);
        $this->actingAs($this->admin)->post(route('admin.events.finances.expense.reimburse', $this->expense))->assertRedirect();
        $this->actingAs($this->admin)->patch(route('admin.events.finances.expense.update', $this->expense), ['expense_type' => 'balls', 'amount' => '1', 'receipt' => UploadedFile::fake()->create('new.pdf', 5, 'application/pdf')])->assertSessionHasErrors('expense');
        $this->delete(route('admin.events.finances.expense.destroy', $this->expense))->assertSessionHasErrors('expense');
        Storage::disk('public')->assertExists('receipts/original.pdf');
        $line = $this->expense->fresh()->toArray() + ['version' => EventExpenseBatchService::version($this->expense->fresh())];
        $line['amount'] = '1';
        $line['date'] = '2026-10-20';
        $this->put(route('admin.events.expenses.update', $this->event), ['form_complete' => 1, 'lines' => [$line]])->assertSessionHasErrors();
        $this->delete(route('admin.events.finances.convenor.destroy', $this->director))->assertSessionHasErrors('convenor');
        try {
            $this->director->user->delete();
            $this->fail('The individually reimbursed expense must retain its director.');
        } catch (\Illuminate\Validation\ValidationException) {
            $this->assertSame($this->director->id, $this->expense->fresh()->paid_by_convenor_id);
        }
        $this->assertSame(63630.0, $this->expense->fresh()->calculatedAmount());
        $this->assertDatabaseCount('event_payouts', 0);
    }

    public function test_cash_balance_deducts_reimbursement_once_and_profit_allocations_keep_the_odd_cent(): void
    {
        $second = EventConvenor::create(['event_id' => $this->event->id, 'user_id' => User::factory()->create()->id, 'role' => 'hulp', 'profit_share_pct' => 50]);
        $shares = EventProfitAllocation::cents(collect([$this->director, $second]), 50065.93);
        $this->assertSame(5006593, array_sum($shares));
        $this->assertSame(2503297, $shares[$this->director->id]);
        $this->assertSame(2503296, $shares[$second->id]);
        $this->record($this->data())->assertRedirect();
        $ledger = app(FinancialLedgerService::class);
        $totals = $ledger->buildTotals(collect([(object) ['type' => 'payment', 'gross' => 122990, 'fee' => -5129.07, 'capeFee' => -3765]]), collect(), $ledger->buildPayoutRows($this->event));
        $this->assertSame(114095.93, $totals['registration_net']);
        $this->assertSame(54095.93, $totals['registration_balance']);
        $this->assertSame(60000.0, $totals['total_paid_out']);
    }
    private function registrationIncome(string $amount): void
    {
        $this->event->update(['cape_tennis_fee' => 0]);
        $order = \App\Models\RegistrationOrder::create(['user_id' => $this->admin->id, 'total_fee' => $amount, 'pay_status' => true]);
        \App\Models\RegistrationManualReceipt::create([
            'order_id' => $order->id, 'event_id' => $this->event->id, 'amount' => $amount,
            'method' => 'eft', 'reference' => 'TEST-INCOME', 'verified_by_user_id' => $this->admin->id, 'paid_at' => now(),
        ]);
    }

    public function test_payment_can_cover_expenses_and_profit_share_without_changing_profit(): void
    {
        $this->registrationIncome('100000.02');
        $data = $this->data(['amount' => '80000.01']);
        $this->record($data)->assertRedirect();
        $this->record($data)->assertRedirect();
        $this->assertDatabaseCount('event_payouts', 1);
        $response = $this->get(route('admin.events.finances', $this->event))->assertOk();
        $row = $response->viewData('recon')->first();
        $this->assertSame(18185.01, $row['profit_share_amount']);
        $this->assertSame(0.0, $row['reimbursed']);
        $this->assertSame(80000.01, $row['director_paid']);
        $this->assertSame(1815.0, $row['final_payout']);
        $this->assertEqualsWithDelta(36370.02, $response->viewData('netProfit'), 0.000001);
        $this->record($this->data(['amount' => '1815.01']))->assertSessionHasErrors('amount');
        $this->record($this->data(['amount' => '1815.00']))->assertRedirect();
        $this->record($this->data(['amount' => '0.01']))->assertSessionHasErrors('amount');
        $this->assertDatabaseCount('event_payouts', 2);
        $totals = app(FinancialLedgerService::class)->buildForEvent($this->event)['totals'];
        $this->assertSame(81815.01, $totals['total_paid_out']);
        $this->assertSame(18185.01, $totals['registration_balance']);
    }

    public function test_profit_only_payment_needs_no_expenses_and_retains_audit_guards(): void
    {
        $this->expense->delete();
        $this->registrationIncome('100.02');
        $data = $this->data(['amount' => '50.01']);
        $this->record($data)->assertRedirect();
        $payment = EventPayout::firstOrFail();
        foreach (['update', 'delete'] as $operation) {
            try {
                $operation === 'update' ? $payment->update(['amount' => '1.00']) : $payment->delete();
                $this->fail('Must retain immutable director payment');
            } catch (\Illuminate\Validation\ValidationException) {
            }
        }
        $other = Event::factory()->create();
        EventAdmin::create(['event_id' => $other->id, 'user_id' => $this->admin->id]);
        $foreign = EventConvenor::create(['event_id' => $other->id, 'user_id' => User::factory()->create()->id, 'role' => 'hulp']);
        $this->post(route('admin.events.expense-reimbursements.store', $other), array_replace($data, ['convenor_id' => $foreign->id]))->assertSessionHasErrors('amount');
        $this->record($this->data(['amount' => '0.01']))->assertSessionHasErrors('amount');
        $this->assertDatabaseCount('event_payouts', 1);
        $this->assertDatabaseHas('event_payouts', ['id' => $payment->id, 'amount' => '50.01', 'event_id' => $this->event->id]);
    }

    public function test_historical_reimbursements_and_general_payments_are_each_deducted_once(): void
    {
        $this->registrationIncome('100000.00');
        EventExpense::create(['event_id' => $this->event->id, 'paid_by_convenor_id' => $this->director->id, 'expense_type' => 'venue', 'amount' => '100.00', 'reimbursed_at' => now()]);
        EventPayout::create(['event_id' => $this->event->id, 'convenor_id' => $this->director->id, 'amount' => '200.00', 'purpose' => 'expense_reimbursement', 'paid_by' => $this->admin->id, 'recipient_name' => $this->director->user->name]);
        $this->record($this->data(['amount' => '70000.00']))->assertRedirect();
        $response = $this->get(route('admin.events.finances', $this->event))->assertOk();
        $row = $response->viewData('recon')->first();
        $this->assertSame(300.0, $row['reimbursed']);
        $this->assertSame(70000.0, $row['director_paid']);
        $this->assertSame(11565.0, $row['final_payout']);
        $this->assertDatabaseCount('event_payouts', 2);
        $this->assertDatabaseHas('event_payouts', ['purpose' => 'expense_reimbursement', 'amount' => '200.00']);
    }

    private function superAdmin(): void
    {
        Role::findOrCreate('super-user', 'web');
        $this->admin->assignRole('super-user');
    }

    private function assertAdvanceMetadata(object $audit, int $recordedCents): void
    {
        $expected = ['moves_money' => false, 'already_paid_confirmed' => true, 'outstanding_before_cents' => 0, 'recorded_cents' => $recordedCents];
        $actual = json_decode($audit->metadata, true);
        ksort($expected);
        ksort($actual);
        $this->assertSame($expected, $actual);
    }

    public function test_completed_payment_can_be_recorded_when_nothing_is_owed_and_replayed_without_duplicates(): void
    {
        $this->expense->delete();
        $this->superAdmin();
        $data = $this->data(['already_paid_excess_confirmed' => '1', 'paid_at' => '2026-01-01']);
        $this->record($data)->assertRedirect()->assertSessionHasNoErrors();
        $original = EventPayout::sole()->toArray();
        $this->record($data)->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame($original, EventPayout::sole()->toArray());
        $this->assertDatabaseCount('event_payouts', 1);
        $this->assertDatabaseHas('event_payouts', ['amount' => '60000.00', 'purpose' => 'director_payment', 'settlement_details' => null]);
        $audit = \Illuminate\Support\Facades\DB::table('audit_events')->where('action', 'director_payment.already_paid_excess_recorded')->sole();
        $this->assertSame($this->admin->id, $audit->actor_id);
        $this->assertSame($this->event->id, $audit->event_id);
        $this->assertAdvanceMetadata($audit, 6000000);
        $page = $this->get(route('admin.events.finances', $this->event))->assertOk()->assertSee('Advance / overpayment');
        $this->assertSame(-60000.0, $page->viewData('recon')->first()['final_payout']);
        $this->assertSame(0.0, $page->viewData('netProfit'));
        $totals = app(FinancialLedgerService::class)->buildForEvent($this->event)['totals'];
        $this->assertSame(60000.0, $totals['total_paid_out']);
        $this->assertSame(-60000.0, $totals['registration_balance']);
        $this->assertDatabaseCount('wallet_transactions', 0);
        $this->assertDatabaseCount('transactions_pf', 0);
        foreach (['amount' => '60000.01', 'description' => 'Changed reason', 'already_paid_excess_confirmed' => '0'] as $key => $value) {
            $this->record(array_replace($data, [$key => $value]))->assertSessionHasErrors('amount');
        }
        $this->record(array_replace($data, ['already_paid_excess_confirmed' => '0', 'description' => $original['description']]))
            ->assertSessionHasErrors('already_paid_excess_confirmed');
        $this->assertDatabaseCount('event_payouts', 1);
        if (getenv('DIRECTOR_ADVANCE_SNAPSHOT') === '1') {
            @mkdir(storage_path('app/testing'), 0777, true);
            file_put_contents(storage_path('app/testing/director-advance-finances.html'), $page->getContent());
        }
    }

    public function test_confirmed_excess_retains_expenses_and_profit_and_can_record_further_completed_advance(): void
    {
        $this->superAdmin();
        $before = $this->expense->fresh()->toArray();
        $this->record($this->data(['amount' => '63630.01', 'already_paid_excess_confirmed' => true]))->assertRedirect()->assertSessionHasNoErrors();
        $this->record($this->data(['amount' => '0.02', 'already_paid_excess_confirmed' => true]))->assertRedirect()->assertSessionHasNoErrors();
        $page = $this->get(route('admin.events.finances', $this->event))->assertOk();
        $row = $page->viewData('recon')->first();
        $this->assertSame(-0.03, $row['final_payout']);
        $this->assertSame(0.0, $row['profit_share_amount']);
        $this->assertSame(-63630.0, $page->viewData('netProfit'));
        $this->assertSame($before, $this->expense->fresh()->toArray());
        $this->assertDatabaseCount('event_payouts', 2);
        $this->assertSame(63630.03, app(FinancialLedgerService::class)->buildForEvent($this->event)['totals']['total_paid_out']);
    }

    public function test_excess_requires_super_admin_explicit_confirmation_and_bounds_optional_notes(): void
    {
        $this->record($this->data(['already_paid_excess_confirmed' => true]))->assertForbidden();
        $this->superAdmin();
        $this->record($this->data(['amount' => '63630.01']))->assertSessionHasErrors('amount');
        $this->record($this->data(['already_paid_excess_confirmed' => true, 'description' => str_repeat('x', 201)]))->assertSessionHasErrors('description');
        foreach (['Already-paid advance/overpayment confirmed: Legacy note', 'Already-paid advance/overpayment confirmed.'] as $marker) {
            $this->record($this->data(['amount' => '0.01', 'description' => $marker, 'already_paid_excess_confirmed' => false]))->assertSessionHasErrors('already_paid_excess_confirmed');
        }
        $this->record($this->data(['already_paid_excess_confirmed' => 'false']))->assertSessionHasErrors('already_paid_excess_confirmed');
        $this->record($this->data(['already_paid_excess_confirmed' => true, 'amount' => '0']))->assertSessionHasErrors('amount');
        $this->record($this->data(['already_paid_excess_confirmed' => true, 'amount' => '1.001']))->assertSessionHasErrors('amount');
        $foreign = EventConvenor::create(['event_id' => Event::factory()->create()->id, 'user_id' => User::factory()->create()->id, 'role' => 'hulp']);
        $this->record($this->data(['convenor_id' => $foreign->id, 'already_paid_excess_confirmed' => true]))->assertSessionHasErrors('convenor_id');
        $this->assertDatabaseCount('event_payouts', 0);
    }

    public function test_missing_critical_advance_audit_rolls_back_payment(): void
    {
        $this->superAdmin();
        config(['audit.enabled' => false]);
        try {
            app(FinancialLedgerService::class)->recordExpenseReimbursement($this->event, $this->admin, $this->data(['already_paid_excess_confirmed' => true, 'description' => null]));
            $this->fail('Required audit absence must fail closed.');
        } catch (\RuntimeException $exception) {
            $this->assertStringContainsString('required audit evidence', $exception->getMessage());
        }
        $this->assertDatabaseCount('event_payouts', 0);
    }

    public function test_excess_control_is_only_rendered_for_super_admin(): void
    {
        $this->actingAs($this->admin)->get(route('admin.events.finances', $this->event))->assertOk()->assertDontSee('name="already_paid_excess_confirmed"', false);
        $this->superAdmin();
        $this->get(route('admin.events.finances', $this->event))->assertOk()
            ->assertSee('name="already_paid_excess_confirmed"', false)->assertSee('ct-super-admin-control')
            ->assertSee('Note (optional)')->assertDontSee('Explain the advance or overpayment')
            ->assertSee('maxlength="255"', false);
    }

    public function test_blank_advance_notes_normalize_to_one_audited_idempotent_record_without_moving_money(): void
    {
        $this->expense->delete();
        $this->superAdmin();
        \Illuminate\Support\Facades\Http::fake();
        $data = $this->data(['amount' => '1.23', 'already_paid_excess_confirmed' => true, 'description' => '']);
        foreach (['', null, '   ', "\t\n "] as $note) {
            $this->record(array_replace($data, ['description' => $note]))->assertRedirect()->assertSessionHasNoErrors();
        }
        unset($data['description']);
        $this->record($data)->assertRedirect()->assertSessionHasNoErrors();
        app(FinancialLedgerService::class)->recordExpenseReimbursement($this->event, $this->admin, array_replace($data, ['description' => "\t  "]));
        $payment = EventPayout::sole();
        $this->assertSame('1.23', $payment->amount);
        $this->assertSame('Already-paid advance/overpayment confirmed.', $payment->description);
        $audit = \Illuminate\Support\Facades\DB::table('audit_events')->where('action', 'director_payment.already_paid_excess_recorded')->sole();
        $this->assertSame($payment->description, $audit->reason);
        $this->assertAdvanceMetadata($audit, 123);
        $this->assertDatabaseCount('event_payouts', 1);
        $this->assertDatabaseCount('event_expenses', 0);
        $this->assertDatabaseCount('wallet_transactions', 0);
        $this->assertDatabaseCount('transactions_pf', 0);
        \Illuminate\Support\Facades\Http::assertNothingSent();
        $this->record(array_replace($data, ['amount' => '1.24']))->assertSessionHasErrors('amount');
        $this->record(array_replace($data, ['already_paid_excess_confirmed' => false, 'description' => $payment->description]))->assertSessionHasErrors('already_paid_excess_confirmed');
        $this->assertDatabaseCount('event_payouts', 1);
        $this->assertSame(1, \Illuminate\Support\Facades\DB::table('audit_events')->where('action', 'director_payment.already_paid_excess_recorded')->count());
    }

    public function test_optional_advance_note_200_character_bound_preserves_ordinary_255_character_notes(): void
    {
        $ordinary = str_repeat('a', 255);
        $this->record($this->data(['amount' => '0.01', 'description' => $ordinary]))->assertRedirect()->assertSessionHasNoErrors();
        $this->assertDatabaseHas('event_payouts', ['description' => $ordinary, 'amount' => '0.01']);
        $this->record($this->data(['description' => str_repeat('a', 256)]))->assertSessionHasErrors('description');
        $this->superAdmin();
        $advance = str_repeat('b', 200);
        $this->record($this->data(['amount' => '0.01', 'already_paid_excess_confirmed' => true, 'description' => $advance]))->assertRedirect()->assertSessionHasNoErrors();
        $this->assertDatabaseHas('event_payouts', ['description' => 'Already-paid advance/overpayment confirmed: '.$advance, 'amount' => '0.01']);
        $this->record($this->data(['already_paid_excess_confirmed' => true, 'description' => str_repeat('b', 201)]))->assertSessionHasErrors('description');
        $this->assertDatabaseCount('event_payouts', 2);
    }

}
