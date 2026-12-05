<?php

namespace Tests\Feature;

use App\Http\Controllers\Frontend\PlayerPlusController;
use App\Models\{Player, PlayerPlusOrder, SiteSetting, User};
use App\Services\Performance\{PlayerPlusService, PlayerRatingAccess, PlayerRatingHistoryService};
use Illuminate\Support\Facades\{Bus, DB, File, Http, Mail};
use Illuminate\Support\Str;
use Mockery;
use Tests\TestCase;

/** Real HTTP kernel, canonical payment services and real daily files; no external payment. */
class PlayerPlusCheckoutFileLogTest extends TestCase
{
    private string $originalStorage;
    private string $evidenceDirectory;

    protected function setUp(): void
    {
        parent::setUp();
        $this->originalStorage = storage_path();
        $this->evidenceDirectory = storage_path('framework/testing/plus-checkout-file-log-'.Str::uuid());
        File::ensureDirectoryExists($this->evidenceDirectory.'/logs');
        File::ensureDirectoryExists($this->evidenceDirectory.'/framework/views');
        $this->app->useStoragePath($this->evidenceDirectory);
        config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:',
            'database.connections.sqlite.synchronous' => 'OFF', 'logging.default' => 'null',
            'view.compiled' => $this->evidenceDirectory.'/framework/views',
            'app.url' => 'https://synthetic-cape-tennis.test',
            'services.payfast.sandbox' => true, 'services.payfast.sandbox_id' => 'synthetic-log-merchant',
            'services.payfast.sandbox_key' => 'synthetic-log-key',
            'services.payfast.passphrase_sandbox' => 'synthetic-log-passphrase']);
        DB::purge('sqlite');
        // Deliberately no RefreshDatabase/DatabaseTransactions: afterCommit must really write.
        $this->artisan('migrate:fresh', ['--database' => 'sqlite', '--force' => true])->assertSuccessful();
        $this->assertSame(0, DB::transactionLevel());
        Mail::fake(); Bus::fake(); Http::preventStrayRequests();
        SiteSetting::set(PlayerRatingAccess::SETTING, '1');
        SiteSetting::set(PlayerPlusService::PRICE_SETTING, '69900');
        $this->withoutMiddleware([\App\Http\Middleware\EnsureAgreementAccepted::class,
            \App\Http\Middleware\EnsurePlayerProfileUpdated::class]);
        $history = Mockery::mock(PlayerRatingHistoryService::class);
        $history->shouldReceive('forPlayer')->andReturn(['reason' => null, 'series' => [], 'stale' => false]);
        $this->app->instance(PlayerRatingHistoryService::class, $history);
    }

    protected function tearDown(): void
    {
        if (isset($this->originalStorage)) $this->app->useStoragePath($this->originalStorage);
        parent::tearDown();
    }

    private function records(): array
    {
        $records = [];
        foreach (glob($this->evidenceDirectory.'/logs/player-plus-checkouts-*.log') as $path) {
            foreach (file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $line) {
                $this->assertSame(1, preg_match('/player-plus\.checkout\.([a-z_]+) (\{.*\})/', $line, $match), $line);
                $records[] = ['stage' => $match[1], 'context' => json_decode($match[2], true, flags: JSON_THROW_ON_ERROR)];
            }
        }
        return $records;
    }

    private function assertStagesSince(int $offset, array $expected): array
    {
        $records = array_slice($this->records(), $offset);
        $this->assertSame($expected, array_column($records, 'stage'));
        return $records;
    }

    private function checkout(User $payer, string $suffix): PlayerPlusOrder
    {
        $player = Player::factory()->create(['name' => 'Synthetic Log '.$suffix, 'surname' => 'Test']);
        $offset = count($this->records());
        $this->actingAs($payer)->post(route('player-plus.store', $player), [
            'request_token' => (string) Str::uuid(), 'confirm' => 1, 'recurring_consent' => 1,
            'terms_version' => PlayerPlusController::TERMS_VERSION,
            'quoted_price_cents' => 69900, 'plan' => 'annual_recurring',
        ])->assertOk()->assertSee('Taking you to PayFast')->assertSee('https://sandbox.payfast.co.za/eng/process', false);
        $order = PlayerPlusOrder::where('player_id', $player->id)->sole();
        $records = $this->assertStagesSince($offset, ['request_ingress', 'checkout_created', 'handoff_prepared', 'launch_response_prepared', 'request_outcome']);
        $this->assertSame(200, $records[4]['context']['http_status']);
        $this->assertSame($records[0]['context']['correlation_id'], $records[4]['context']['correlation_id']);
        $this->assertSame((int) $order->id, $records[1]['context']['order_id']);
        $this->assertSame(69900, $records[2]['context']['price_cents']);
        $this->assertNull($records[1]['context']['handoff_prepared_at']);
        $this->assertNotNull($records[2]['context']['handoff_prepared_at']);
        $this->assertFalse($order->pay_status);
        $this->assertNull($order->activated_at);
        $this->assertSame(0, DB::transactionLevel());
        return $order;
    }

    private function signedItn(PlayerPlusOrder $order, string $reference, array $overrides = []): array
    {
        $data = array_replace(['merchant_id' => 'synthetic-log-merchant', 'custom_str5' => 'PlayerPlus',
            'custom_int2' => $order->player_id, 'custom_int4' => $order->user_id, 'custom_int5' => $order->id,
            'payment_status' => 'COMPLETE', 'amount_gross' => '699.00', 'pf_payment_id' => $reference,
            'token' => 'synthetic-private-token-'.$order->id, 'email_address' => 'synthetic-private@example.test'], $overrides);
        $data['signature'] = md5(http_build_query($data).'&passphrase=synthetic-log-passphrase');
        return $data;
    }

    public function test_actual_checkout_routes_write_each_stage_to_disk_without_charging_or_leaking_payloads(): void
    {
        $payer = User::factory()->create(['email' => 'synthetic-payer@example.test']);
        $this->actingAs($payer)->postJson('/player-plus/players/999999', ['plan' => 'invalid'])->assertNotFound();
        $failed = $this->assertStagesSince(0, ['request_ingress', 'request_outcome']);
        $this->assertSame(404, $failed[1]['context']['http_status'] ?? $failed[1]['context']['inferred_http_status']);
        $this->assertDatabaseCount('player_plus_orders', 0);

        $order = $this->checkout($payer, 'OnTime');
        $offset = count($this->records());
        $this->get(route('player-plus.orders.show', ['order' => $order, 'checkout' => 'cancelled']))->assertOk();
        $this->get(route('player-plus.orders.return', $order))->assertOk();
        $returns = $this->assertStagesSince($offset, ['browser_cancel_return', 'browser_success_return']);
        foreach ($returns as $return) $this->assertSame('unverified_browser_navigation', $return['context']['observation']);
        $this->assertSame('pending', $order->fresh()->status);
        $this->assertDatabaseCount('player_plus_memberships', 0);

        $data = $this->signedItn($order, 'synthetic-ontime-receipt');
        $offset = count($this->records());
        $this->post('/notify', array_replace($data, ['signature' => 'invalid']))->assertStatus(400);
        $this->assertStagesSince($offset, ['callback_ingress', 'callback_outcome']);
        $this->assertDatabaseCount('transactions_pf', 0);

        $offset = count($this->records());
        $this->post('/notify', $this->signedItn($order, 'synthetic-wrong-amount', ['amount_gross' => '698.99']))->assertStatus(400);
        $rejected = $this->assertStagesSince($offset, ['callback_ingress', 'callback_outcome']);
        $this->assertSame(400, $rejected[1]['context']['http_status']);
        $this->assertDatabaseCount('transactions_pf', 0);

        $offset = count($this->records());
        $this->post('/notify', $data)->assertOk();
        $settled = $this->assertStagesSince($offset, ['callback_ingress', 'membership_activated', 'callback_outcome']);
        $this->assertSame('unverified_callback_transport', $settled[0]['context']['observation']);
        $this->assertSame('completed', $settled[1]['context']['status']);
        $this->assertSame(200, $settled[2]['context']['http_status']);
        $this->assertTrue($order->fresh()->hasVerifiedSettlement());
        $this->assertDatabaseCount('transactions_pf', 1);
        $this->assertDatabaseCount('player_plus_memberships', 1);

        $offset = count($this->records());
        $this->post('/notify', $data)->assertOk();
        $this->assertStagesSince($offset, ['callback_ingress', 'callback_outcome']);
        $this->assertDatabaseCount('transactions_pf', 1);
        $this->assertDatabaseCount('player_plus_memberships', 1);

        $late = $this->checkout($payer, 'Late');
        $offset = count($this->records());
        $this->travel(6)->minutes();
        $this->artisan('player-plus:expire-checkouts', ['--apply' => true])->assertSuccessful();
        $this->assertStagesSince($offset, ['checkout_expired']);
        $this->assertSame('expired', $late->fresh()->status);
        $offset = count($this->records());
        $this->post('/notify', $this->signedItn($late, 'synthetic-late-receipt'))->assertOk();
        $lateRecords = $this->assertStagesSince($offset, ['callback_ingress', 'payment_reconciliation_required', 'callback_outcome']);
        $this->assertSame('reconciliation_required', $lateRecords[1]['context']['status']);
        $this->assertSame('reconciliation_required', $late->fresh()->status);
        $this->assertFalse($late->fresh()->hasVerifiedSettlement());
        $this->assertDatabaseCount('transactions_pf', 2);
        $this->assertDatabaseCount('player_plus_memberships', 1);

        $sinkOrder = $this->checkout($payer, 'SinkFailure');
        $offset = count($this->records());
        $logPath = glob($this->evidenceDirectory.'/logs/player-plus-checkouts-*.log')[0];
        $beforeFailure = file_get_contents($logPath);
        // An existing ordinary file is not a directory: real Monolog file creation must fail.
        $this->app->useStoragePath($logPath);
        try {
            $this->post('/notify', $this->signedItn($sinkOrder, 'synthetic-sink-failure-receipt'))->assertOk();
        } finally {
            $this->app->useStoragePath($this->evidenceDirectory);
        }
        $this->assertSame($beforeFailure, file_get_contents($logPath));
        $this->assertStagesSince($offset, []);
        $this->assertTrue($sinkOrder->fresh()->hasVerifiedSettlement());
        $this->assertDatabaseCount('transactions_pf', 3);
        $this->assertDatabaseCount('player_plus_memberships', 2);

        // Genuine pre-handoff cancellation remains distinguishable from automatic expiry.
        $cancelPlayer = Player::factory()->create(['name' => 'Synthetic Log Cancelled', 'surname' => 'Test']);
        $cancelOrder = app(PlayerPlusService::class)->start($cancelPlayer, $payer, (string) Str::uuid(), 69900, 'annual_recurring', true);
        $offset = count($this->records());
        $this->post(route('player-plus.orders.cancel', $cancelOrder))->assertRedirect(route('player-plus.orders.show', $cancelOrder));
        $this->assertStagesSince($offset, ['request_ingress', 'checkout_cancelled', 'request_outcome']);
        $this->assertSame('cancelled', $cancelOrder->fresh()->status);
        $this->assertNull($cancelOrder->fresh()->payfast_handed_off_at);
        $this->assertDatabaseCount('player_plus_orders', 4);
        Http::assertNothingSent(); Mail::assertNothingSent();

        $contents = file_get_contents($logPath);
        foreach (['synthetic-private-token', 'synthetic-private@example.test', 'synthetic-payer@example.test',
            'synthetic-log-passphrase', 'synthetic-log-key', 'signature', 'request_token', 'reconciliation_reason'] as $secret) {
            $this->assertStringNotContainsString($secret, $contents);
        }
        File::put($this->evidenceDirectory.'/evidence.json', json_encode([
            'scope' => 'Synthetic HTTP-kernel checkout and signed callback simulation; no external PayFast interaction or charge.',
            'log_file' => $logPath, 'stages' => array_column($this->records(), 'stage'),
            'canonical_counts' => ['orders' => 4, 'provider_receipts' => 3, 'memberships' => 2],
            'file_sink_failure' => 'Signed callback settled exactly once despite real unavailable log sink.',
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
        fwrite(STDOUT, "\nSynthetic checkout log evidence: ".$this->evidenceDirectory."\n");
    }
}
