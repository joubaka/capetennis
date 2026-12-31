<?php

namespace Tests\Feature;

use App\Domain\Finance\Services\FinancialLedgerService;
use App\Models\CategoryEvent;
use App\Models\CategoryEventRegistration;
use App\Models\Event;
use App\Models\Player;
use App\Models\RegistrationOrder;
use App\Models\User;
use App\Models\Wallet;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class AdminWithdrawalTransactionTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;
    private User $payer;
    private Event $event;
    private CategoryEvent $division;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        Queue::fake();
        Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);
        $this->admin = User::factory()->create()->assignRole('admin');
        $this->payer = User::factory()->create();
        $this->event = Event::factory()->create(['entryFee' => 999, 'start_date' => now()->addDays(30)]);
        $this->event->admins()->attach($this->admin);
        $this->division = CategoryEvent::factory()->create(['event_id' => $this->event->id, 'entry_fee' => null]);
        $this->actingAs($this->admin);
    }

    private function basket(array $prices, int $wallet = 0): array
    {
        $total = array_sum($prices);
        $provider = $total - $wallet;
        $method = $provider ? ($wallet ? 'hybrid' : 'payfast') : ($wallet ? 'wallet' : 'free');
        $pf = $provider ? 'PAY-'.fake()->uuid() : null;
        $order = RegistrationOrder::create([
            'user_id' => $this->payer->id, 'status' => 'completed', 'pay_status' => 1, 'payment_method' => $method,
            'total_fee' => $total / 100, 'payfast_amount_due' => $provider / 100, 'payfast_paid' => $provider > 0,
            'payfast_pf_payment_id' => $pf, 'wallet_reserved' => $wallet / 100, 'wallet_debited' => $wallet > 0,
        ]);
        $debit = null;
        if ($wallet) {
            $debit = DB::table('wallet_transactions')->insertGetId([
                'wallet_id' => Wallet::factory()->forUser($this->payer)->create()->id,
                'type' => 'debit', 'amount' => $wallet / 100,
                'source_type' => 'event_registration_wallet_payment', 'source_id' => $order->id,
            ]);
            DB::table('registration_orders')->where('id', $order->id)->update(['wallet_transaction_id' => $debit]);
        }
        $entries = [];
        foreach ($prices as $index => $price) {
            $entry = CategoryEventRegistration::factory()->create([
                'category_event_id' => $this->division->id, 'user_id' => $this->payer->id, 'payment_status_id' => 1,
                'payment_method' => $method === 'free' ? null : $method, 'pf_transaction_id' => $pf, 'wallet_transaction_id' => $debit,
            ]);
            $player = Player::factory()->create();
            $entry->registration->players()->attach($player);
            DB::table('registration_order_items')->insert([
                'order_id' => $order->id, 'user_id' => $this->payer->id, 'player_id' => $player->id,
                'registration_id' => $entry->registration_id, 'category_event_id' => $this->division->id,
                'item_price' => $price / 100,
            ]);
            if ($provider && $index === 0) {
                DB::table('transactions_pf')->insert([
                    'transaction_type' => 'Registration', 'is_test' => false, 'pf_payment_id' => $pf,
                    'amount_gross' => $provider / 100, 'event_id' => $this->event->id,
                    'category_event_id' => $this->division->id, 'player_id' => $player->id,
                    'custom_int4' => $this->payer->id, 'custom_int5' => $order->id,
                ]);
            }
            $entries[] = $entry;
        }

        return $entries;
    }

    private function withdraw(CategoryEventRegistration $entry)
    {
        return $this->postJson(route('registration.delete'), [
            'id' => $entry->registration_id, 'categoryEvent' => $entry->category_event_id, 'amount_gross' => '1999.99',
        ]);
    }

    public function test_legacy_admin_withdrawal_records_only_original_item_and_no_refund_or_fees(): void
    {
        [$sibling, $entry] = $this->basket([21500, 31025], 5000);
        $this->withdraw($entry)->assertOk();
        $this->withdraw($entry)->assertStatus(409);
        $receipt = DB::table('transactions_pf')->where('transaction_type', 'Withdrawal')->sole();
        $this->assertEquals(-310.25, $receipt->amount_gross);
        $this->assertEquals(0, $receipt->amount_net);
        $this->assertEquals(0, $receipt->amount_fee);
        $this->assertEquals(0, $receipt->cape_tennis_fee);
        $this->assertEquals($entry->registration_id, $receipt->registration_id);
        $this->assertEquals($entry->players->sole()->id, $receipt->player_id);
        $this->assertEquals($this->admin->id, $receipt->custom_int4);
        $this->assertDatabaseCount('transactions_pf', 2);
        $this->assertDatabaseCount('wallet_transactions', 1);
        $this->assertDatabaseHas('category_event_registrations', ['id' => $entry->id, 'status' => 'withdrawn',
            'payment_status_id' => 1, 'refund_status' => 'not_refunded', 'refund_net' => 0]);
        $this->assertSame('active', $sibling->fresh()->status);
    }

    public function test_paid_withdrawal_and_ledger_work_without_legacy_receipt_registration_column(): void
    {
        if (DB::connection()->getDriverName() !== 'sqlite') {
            $this->markTestSkipped('Schema simulation requires transactional SQLite DDL.');
        }
        $this->assertGreaterThan(0, DB::transactionLevel());
        DB::statement('ALTER TABLE transactions_pf DROP COLUMN registration_id');
        $this->assertFalse(Schema::hasColumn('transactions_pf', 'registration_id'));

        [$sibling, $entry] = $this->basket([21500, 31025]);
        $this->withdraw($entry)->assertOk();
        $this->withdraw($entry)->assertStatus(409);

        $withdrawal = DB::table('transactions_pf')->where('transaction_type', 'Withdrawal')->sole();
        $this->assertEquals(-310.25, $withdrawal->amount_gross);
        $this->assertEquals($entry->players->sole()->id, $withdrawal->player_id);
        $this->assertEquals($this->division->id, $withdrawal->category_event_id);
        $this->assertEquals($this->event->id, $withdrawal->event_id);
        $this->assertSame('active', $sibling->fresh()->status);
        $this->assertSame('withdrawn', $entry->fresh()->status);

        $row = app(FinancialLedgerService::class)->buildRefundRows($this->event, 0)->sole();
        $this->assertTrue($row->original_amount_verified);
        $this->assertTrue($row->original_amount_requires_review);
        $this->assertEquals($entry->id, $row->cer_id);
        $this->assertEquals(310.25, $row->original_gross);
        $this->assertEquals(0, $row->net);
        $this->assertDatabaseCount('transactions_pf', 2);
        $this->assertDatabaseCount('wallet_transactions', 0);
    }

    public function test_forbidden_event_and_conflicting_evidence_write_nothing(): void
    {
        [$entry] = $this->basket([28500]);
        $this->actingAs(User::factory()->create()->assignRole('admin'));
        $this->withdraw($entry)->assertForbidden();
        $this->actingAs($this->admin);
        DB::table('transactions_pf')->update(['event_id' => Event::factory()->create()->id]);
        $this->withdraw($entry)->assertStatus(422);
        $this->assertSame('active', $entry->fresh()->status);
        $this->assertDatabaseCount('transactions_pf', 1);
        $this->assertDatabaseCount('wallet_transactions', 0);
    }

    public function test_verified_admin_entry_has_no_platform_payment_or_fee_reversal(): void
    {
        $entry = CategoryEventRegistration::factory()->create([
            'category_event_id' => $this->division->id, 'user_id' => $this->admin->id,
            'payment_status_id' => 1, 'admin_payment_status' => 'unpaid',
        ]);
        $player = Player::factory()->create();
        $entry->registration->players()->attach($player);
        DB::table('transactions_pf')->insert([
            'transaction_type' => 'Registration', 'item_name' => 'Admin Entry', 'registration_id' => $entry->registration_id,
            'event_id' => $this->event->id, 'category_event_id' => $this->division->id, 'player_id' => $player->id,
            'custom_int4' => $this->admin->id, 'amount_gross' => 0, 'amount_fee' => 0, 'amount_net' => 0, 'is_test' => false,
        ]);
        $this->withdraw($entry)->assertOk();
        $this->assertDatabaseHas('transactions_pf', [
            'transaction_type' => 'Withdrawal', 'registration_id' => $entry->registration_id,
            'amount_gross' => 0, 'amount_fee' => 0, 'amount_net' => 0, 'cape_tennis_fee' => 0,
        ]);
        $this->assertDatabaseCount('transactions_pf', 2);
        $this->assertDatabaseCount('wallet_transactions', 0);
    }

    public function test_conflicting_payment_method_blocks_legacy_withdrawal(): void
    {
        [$entry] = $this->basket([28500]);
        DB::table('category_event_registrations')->where('id', $entry->id)->update(['payment_method' => 'wallet']);
        $this->withdraw($entry)->assertStatus(422);
        $this->assertSame('active', $entry->fresh()->status);
        $this->assertDatabaseCount('transactions_pf', 1);
        $this->assertDatabaseCount('wallet_transactions', 0);
    }

    public function test_finance_page_shows_multi_item_amount_for_review_without_a_refund_action(): void
    {
        [$first, $second] = $this->basket([12999, 30000]);
        DB::table('category_event_registrations')->where('id', $first->id)->update(['status' => 'withdrawn', 'withdrawn_at' => now()]);
        Role::firstOrCreate(['name' => 'super-user', 'guard_name' => 'web']);
        $this->actingAs(User::factory()->create()->assignRole('super-user'))
            ->get(route('superadmin.finances.event', $this->event))
            ->assertOk()->assertSee('Review payment')->assertSee('129.99')
            ->assertDontSee('data-route="'.route('superadmin.finances.full-refund.registration', [$this->event, $first]).'"', false);
        $this->assertSame('active', $second->fresh()->status);
        $this->assertDatabaseCount('transactions_pf', 1);
    }

    public function test_ambiguous_item_does_not_withdraw_or_suggest_a_refund_amount(): void
    {
        [$entry] = $this->basket([28500]);
        $item = (array) DB::table('registration_order_items')->sole();
        unset($item['id']);
        DB::table('registration_order_items')->insert($item);
        $this->withdraw($entry)->assertStatus(422);
        $this->assertSame('active', $entry->fresh()->status);
        $this->assertDatabaseCount('transactions_pf', 1);
        DB::table('category_event_registrations')->where('id', $entry->id)->update(['status' => 'withdrawn', 'withdrawn_at' => now()]);
        $row = app(FinancialLedgerService::class)->buildRefundRows($this->event, 0)->sole();
        $this->assertFalse($row->original_amount_verified);
        $this->assertTrue($row->original_amount_requires_review);
        $this->assertEquals(0, $row->original_gross);
    }

    public function test_ledger_uses_verified_paid_items_for_no_refund_rows_and_fails_closed_on_missing_payment(): void
    {
        [$first, $second] = $this->basket([12999, 30000]);
        [$wallet] = $this->basket([26525], 26525);
        [$free] = $this->basket([0]);
        $unknown = CategoryEventRegistration::factory()->paid()->create(['category_event_id' => $this->division->id]);
        $unknown->registration->players()->attach(Player::factory()->create());
        $this->division->update(['entry_fee' => 650]);
        DB::table('category_event_registrations')->update(['status' => 'withdrawn', 'withdrawn_at' => now()]);
        $rows = app(FinancialLedgerService::class)->buildRefundRows($this->event, 0)->keyBy('cer_id');
        foreach ([[$first, 129.99], [$second, 300], [$wallet, 265.25], [$free, 0], [$unknown, 0]] as [$entry, $amount]) {
            $row = $rows->get($entry->id);
            $this->assertEquals($amount, $row->amount_gross);
            $this->assertEquals($amount, $row->original_gross);
            $this->assertSame($entry !== $unknown, $row->original_amount_verified);
            $this->assertSame(in_array($entry, [$first, $second, $unknown], true), $row->original_amount_requires_review);
            $this->assertEquals(0, $row->net);
        }
        $this->assertDatabaseCount('transactions_pf', 1);
        $this->assertDatabaseCount('wallet_transactions', 1);
    }
}
