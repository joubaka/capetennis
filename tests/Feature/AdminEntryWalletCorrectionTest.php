<?php

namespace Tests\Feature;

use App\Domain\Entries\Services\EntryService;
use App\Domain\Finance\Services\FinancialLedgerService;
use App\Domain\Payments\Services\AdminEntryWalletCorrectionService;
use App\Models\{CategoryEvent, CategoryEventRegistration, Event, EventType, Player, RegistrationOrder, SiteSetting, Transaction, User};
use App\Services\Wallet\WalletService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\{DB, Mail, Queue};
use Illuminate\Validation\ValidationException;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class AdminEntryWalletCorrectionTest extends TestCase
{
    use RefreshDatabase;

    protected function beforeRefreshingDatabase(): void
    {
        $this->assertTrue((DB::getDriverName() === 'sqlite' && DB::connection()->getDatabaseName() === ':memory:')
            || (DB::getDriverName() === 'mysql' && DB::connection()->getDatabaseName() === 'ct_testing'));
    }

    public function test_preview_apply_and_retry_preserve_entry_and_original_receipt_with_one_wallet_charge(): void
    {
        [$actor, $payer, $event, $entry, $receipt, $ids] = $this->scenario();
        $original = $receipt->getAttributes();
        $registration = $entry->registration_id;
        $counts = $this->counts();
        $preview = $this->correct($actor, $ids);
        $this->assertTrue($preview['preview']);
        $this->assertSame($counts, $this->counts());
        $this->assertEquals(375, $preview['amount']);
        $this->assertEquals(75, $preview['wallet_after']);
        $result = $this->correct($actor, $ids, $preview['confirmation']);
        $this->assertFalse($result['preview']);
        $this->assertEquals(75, $payer->wallet->fresh()->balance);
        $this->assertEquals(375, DB::table('wallet_transactions')->where('type', 'debit')->sum('amount'));
        $this->assertDatabaseCount('registration_orders', 1);
        $this->assertDatabaseCount('registration_order_items', 1);
        $this->assertDatabaseCount('category_event_registrations', 1);
        $this->assertDatabaseCount('transactions_pf', 1);
        $this->assertDatabaseCount('user_players', 0);
        $this->assertEquals($registration, $entry->fresh()->registration_id);
        $this->assertEquals($payer->id, $entry->fresh()->user_id);
        $this->assertSame('wallet', $entry->fresh()->payment_method);
        $this->assertNull($entry->fresh()->admin_payment_status);
        $this->assertNotNull($receipt->fresh()->archived_at);
        $this->assertSame(array_diff_key($original, ['archived_at' => true]), array_diff_key($receipt->fresh()->getAttributes(), ['archived_at' => true]));
        $ledger = app(FinancialLedgerService::class)->buildForEvent($event);
        $this->assertEquals(375, $ledger['totals']['gross_payments']);
        $this->assertEquals(-15, $ledger['totals']['totalCapeTennisFees']);
        $this->assertCount(1, $ledger['paymentRows']);
        $after = $this->counts();
        $this->assertTrue($this->correct($actor, $ids, $preview['confirmation'])['already_applied']);
        $this->assertSame($after, $this->counts());
        Mail::assertNothingSent(); Mail::assertNothingQueued(); Queue::assertNothingPushed();
    }

    public function test_stale_fee_or_wallet_and_existing_checkout_reject_without_financial_writes(): void
    {
        [$actor, $payer, $event, $entry, $receipt, $ids] = $this->scenario();
        $preview = $this->correct($actor, $ids);
        $entry->categoryEvent->update(['entry_fee' => 380]);
        $before = $this->counts();
        $this->rejects(fn () => $this->correct($actor, $ids, $preview['confirmation']));
        $this->assertSame($before, $this->counts());
        $entry->categoryEvent->update(['entry_fee' => 375]);
        app(WalletService::class)->credit($payer->wallet, 1, 'test_credit', 2);
        $this->rejects(fn () => $this->correct($actor, $ids, $preview['confirmation']));
        $this->assertDatabaseCount('registration_orders', 0);
        RegistrationOrder::create(['user_id' => $payer->id, 'wallet_reserved' => 1, 'wallet_debited' => false, 'total_fee' => 1, 'status' => 'pending']);
        $this->rejects(fn () => $this->correct($actor, $ids));
        $this->assertDatabaseCount('wallet_transactions', 2);
    }

    public function test_insufficient_wallet_private_funds_and_unauthorized_actor_are_rejected(): void
    {
        [$actor, $payer, $event, $entry, $receipt, $ids] = $this->scenario();
        app(WalletService::class)->debit($payer->wallet, 100, 'test_spend', 1);
        $this->rejects(fn () => $this->correct($actor, $ids));
        $this->rejects(fn () => app(AdminEntryWalletCorrectionService::class)->run($actor, $ids, $this->reason(), false));
        try { $this->correct($payer, $ids); $this->fail('Unauthorized actor accepted.'); }
        catch (\Symfony\Component\HttpKernel\Exception\HttpException $e) { $this->assertSame(403, $e->getStatusCode()); }
        $this->assertDatabaseCount('registration_orders', 0);
        $this->assertNull($receipt->fresh()->archived_at);
    }

    public function test_cross_event_and_wrong_player_are_rejected_without_writes(): void
    {
        [$actor, $payer, $event, $entry, $receipt, $ids] = $this->scenario();
        foreach (['event_id' => Event::factory()->create()->id, 'player_id' => Player::factory()->create()->id] as $key => $value) {
            try { $this->correct($actor, array_replace($ids, [$key => $value])); $this->fail('Cross boundary correction accepted.'); }
            catch (\Symfony\Component\HttpKernel\Exception\HttpException $e) { $this->assertSame(404, $e->getStatusCode()); }
        }
        $this->assertDatabaseCount('registration_orders', 0);
        $this->assertDatabaseCount('wallet_transactions', 1);
    }

    public function test_archival_failure_rolls_back_wallet_order_and_entry_changes(): void
    {
        [$actor, $payer, $event, $entry, $receipt, $ids] = $this->scenario();
        $preview = $this->correct($actor, $ids);
        $this->mock(FinancialLedgerService::class)->shouldReceive('archiveErroneousPrivateAdminReceipt')->once()->andThrow(new \RuntimeException('storage failure'));
        try { $this->correct($actor, $ids, $preview['confirmation']); $this->fail('Failure ignored.'); }
        catch (\RuntimeException $e) { $this->assertSame('storage failure', $e->getMessage()); }
        $this->assertEquals(450, $payer->wallet->fresh()->balance);
        $this->assertDatabaseCount('registration_orders', 0);
        $this->assertDatabaseCount('registration_order_items', 0);
        $this->assertDatabaseCount('wallet_transactions', 1);
        $this->assertSame('paid', $entry->fresh()->admin_payment_status);
        $this->assertNull($receipt->fresh()->archived_at);
    }

    public function test_retry_rejects_changed_entry_order_item_or_wallet_debit_without_another_charge(): void
    {
        [$actor, $payer, $event, $entry, $receipt, $ids] = $this->scenario();
        $preview = $this->correct($actor, $ids);
        $result = $this->correct($actor, $ids, $preview['confirmation']);
        $order = RegistrationOrder::findOrFail($result['order_id']);
        $item = $order->items()->sole();

        foreach ([
            ['category_event_registrations', $entry->id, 'status', 'withdrawn'],
            ['registration_orders', $order->id, 'total_fee', 374],
            ['registration_order_items', $item->id, 'item_price', 374],
            ['wallet_transactions', $result['wallet_transaction_id'], 'amount', 374],
        ] as [$table, $id, $column, $changed]) {
            $original = DB::table($table)->where('id', $id)->value($column);
            DB::table($table)->where('id', $id)->update([$column => $changed]);
            $before = $this->counts();
            $this->rejects(fn () => $this->correct($actor, $ids, $preview['confirmation']));
            $this->assertSame($before, $this->counts());
            DB::table($table)->where('id', $id)->update([$column => $original]);
        }

        $this->assertEquals(75, $payer->wallet->fresh()->balance);
        $this->assertDatabaseCount('wallet_transactions', 2);
        $this->assertTrue($this->correct($actor, $ids, $preview['confirmation'])['already_applied']);
    }

    public function test_correction_sends_no_managed_update_when_notifications_and_additional_contact_are_enabled(): void
    {
        [$actor, $payer, $event, $entry, $receipt, $ids] = $this->scenario();
        SiteSetting::set('player_email_on_registration', '1', SiteSetting::GROUP_EMAIL);
        SiteSetting::set('player_email_on_admin_entry', '1', SiteSetting::GROUP_EMAIL);
        Player::findOrFail($ids['player_id'])->update(['email_2' => 'additional-contact@example.test']);
        $this->assertTrue(SiteSetting::emailEnabled('player_email_on_registration'));
        $this->assertTrue(SiteSetting::emailEnabled('player_email_on_admin_entry'));
        $logsBefore = DB::table('bulk_email_logs')->count();
        $preview = $this->correct($actor, $ids);
        $this->correct($actor, $ids, $preview['confirmation']);

        $this->assertSame($logsBefore, DB::table('bulk_email_logs')->count());
        Mail::assertNothingSent();
        Mail::assertNothingQueued();
        Queue::assertNothingPushed();
    }

    private function scenario(): array
    {
        Role::firstOrCreate(['name' => 'super-user', 'guard_name' => 'web']);
        $actor = User::factory()->create()->assignRole('super-user');
        $payer = User::factory()->create();
        $this->actingAs($actor);
        $type = EventType::forceCreate(['name' => 'Individual wallet correction', 'type' => EventType::INDIVIDUAL]);
        $event = Event::factory()->create(['eventType' => $type->id, 'entryFee' => 375, 'cape_tennis_fee' => 15, 'start_date' => now()->addMonth()]);
        $category = CategoryEvent::factory()->create(['event_id' => $event->id, 'entry_fee' => 375]);
        $player = Player::factory()->create();
        $entry = app(EntryService::class)->addPlayerAsAdmin($category, $player->id, $actor, 'paid_privately');
        $receipt = Transaction::where('event_id', $event->id)->sole();
        $wallet = $payer->wallet()->create();
        app(WalletService::class)->credit($wallet, 450, 'test_funding', 1);
        Mail::fake(); Queue::fake();
        return [$actor, $payer, $event, $entry, $receipt, ['event_id' => $event->id, 'entry_id' => $entry->id,
            'player_id' => $player->id, 'payer_id' => $payer->id, 'receipt_id' => $receipt->id]];
    }

    private function correct(User $actor, array $ids, ?string $confirmation = null): array
    {
        return app(AdminEntryWalletCorrectionService::class)->run($actor, $ids, $this->reason(), true, $confirmation);
    }

    private function reason(): string { return 'Correct mistaken private collection entry using the explicitly reviewed payer wallet.'; }
    private function counts(): array { return array_map(fn ($table) => DB::table($table)->count(), ['registration_orders', 'registration_order_items', 'wallet_transactions', 'transactions_pf', 'category_event_registrations', 'activity_log']); }
    private function rejects(callable $action): void
    {
        try { $action(); $this->fail('Unsafe correction accepted.'); }
        catch (ValidationException $e) { $this->assertNotEmpty($e->errors()); }
    }
}
