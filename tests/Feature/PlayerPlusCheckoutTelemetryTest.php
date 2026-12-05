<?php

namespace Tests\Feature;

use App\Http\Middleware\{PayfastCallbackTelemetry, PlayerPlusCheckoutTelemetry};
use App\Models\PlayerPlusOrder;
use App\Services\Performance\PlayerPlusCheckoutLog;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\{DB, Log, Schema};
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class PlayerPlusCheckoutTelemetryTest extends TestCase
{
    private PlayerPlusCheckoutLog $log;

    protected function setUp(): void
    {
        parent::setUp();
        $this->log = new class extends PlayerPlusCheckoutLog {
            public array $records = [];
            protected function write(string $stage, array $context): void { $this->records[] = [$stage, $context]; }
        };
        $this->app->instance(PlayerPlusCheckoutLog::class, $this->log);
    }

    public function test_model_stages_are_commit_confirmed_snapshot_based_and_rollback_safe(): void
    {
        // An isolated in-memory connection: no application database or financial fixtures.
        config(['database.connections.plus_telemetry' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']]);
        config(['database.default' => 'plus_telemetry']);
        Schema::connection('plus_telemetry')->create('player_plus_orders', function (Blueprint $table) {
            $table->id(); $table->unsignedBigInteger('player_id'); $table->unsignedBigInteger('user_id');
            $table->integer('price_cents'); $table->string('status'); $table->string('plan');
            $table->timestamp('expires_at'); $table->timestamp('payfast_handed_off_at')->nullable();
            $table->timestamp('activated_at')->nullable(); $table->text('reconciliation_reason')->nullable();
            $table->timestamps();
        });
        $connection = DB::connection('plus_telemetry');
        $order = new PlayerPlusOrder(['player_id' => 91, 'user_id' => 92, 'price_cents' => 69900,
            'plan' => 'annual_recurring', 'status' => 'pending', 'expires_at' => now()->addMinutes(5)]);
        $order->setConnection('plus_telemetry');
        $connection->beginTransaction();
        $order->save();
        $order->update(['payfast_handed_off_at' => now()]);
        $order->update(['status' => 'expired']);
        $this->assertSame([], $this->log->records);
        $connection->commit();
        $this->assertSame(['checkout_created', 'handoff_prepared', 'checkout_expired'], array_column($this->log->records, 0));
        $this->assertSame('pending', $this->log->records[0][1]['status']);
        $this->assertNull($this->log->records[0][1]['handoff_prepared_at']);
        $this->assertSame('pending', $this->log->records[1][1]['status']);
        $this->assertSame('expired', $this->log->records[2][1]['status']);
        $this->assertSame(69900, $this->log->records[2][1]['price_cents']);
        $connection->beginTransaction();
        $order->update(['activated_at' => now()]);
        $connection->rollBack();
        $this->assertCount(3, $this->log->records);
        $order->refresh()->update(['reconciliation_reason' => 'Synthetic private reason']);
        $this->assertSame('payment_reconciliation_required', $this->log->records[3][0]);
        $order->update(['reconciliation_reason' => 'Synthetic private reason']);
        $this->assertCount(4, $this->log->records);
        $this->assertStringNotContainsString('Synthetic private reason', json_encode($this->log->records));
        DB::purge('plus_telemetry');
    }

    public function test_early_checkout_requests_capture_failure_stage_without_payload_or_authority_claim(): void
    {
        $middleware = new PlayerPlusCheckoutTelemetry;
        $request = Request::create('/player-plus/players/91', 'POST', ['email' => 'private@example.test',
            'request_token' => 'private-token', 'signature' => 'private-signature']);
        $failure = ValidationException::withMessages(['membership' => 'Private details']);
        try {
            $middleware->handle($request, fn () => throw $failure);
            $this->fail('Original validation failure was swallowed.');
        } catch (ValidationException $caught) { $this->assertSame($failure, $caught); }
        $this->assertSame(['request_ingress', 'request_outcome'], array_column($this->log->records, 0));
        $this->assertSame('create_checkout', $this->log->records[0][1]['operation']);
        $this->assertSame('91', $this->log->records[0][1]['unverified_player_id']);
        $this->assertSame(422, $this->log->records[1][1]['inferred_http_status']);
        $this->assertSame(ValidationException::class, $this->log->records[1][1]['exception_class']);
        $this->assertSame($this->log->records[0][1]['correlation_id'], $this->log->records[1][1]['correlation_id']);
        $middleware->handle(Request::create('/player-plus/orders/12/pay', 'POST'), fn () => response('', 403));
        $this->assertSame('12', $this->log->records[2][1]['unverified_order_id']);
        $this->assertSame(403, $this->log->records[3][1]['http_status']);
        foreach ([['GET', '/player-plus/players/91'], ['POST', '/player-plus/players/91/extra'], ['POST', '/ordinary']] as [$method, $path]) {
            $middleware->handle(Request::create($path, $method), fn () => response('', 200));
        }
        $this->assertCount(4, $this->log->records);
        $this->assertStringNotContainsString('private', json_encode($this->log->records));
    }

    public function test_plus_callbacks_keep_unverified_transport_separate_from_settlement_and_drop_secrets(): void
    {
        $middleware = new PayfastCallbackTelemetry;
        $request = Request::create('/notify', 'POST', ['custom_str5' => 'PlayerPlus', 'custom_int5' => '11',
            'pf_payment_id' => 'provider-1', 'signature' => 'secret', 'token' => 'secret-token', 'email_address' => 'private@example.test']);
        $response = $middleware->handle($request, fn () => response('rejected', 400));
        $this->assertSame(400, $response->getStatusCode());
        $this->assertSame(['callback_ingress', 'callback_outcome'], array_column($this->log->records, 0));
        $this->assertSame('11', $this->log->records[0][1]['unverified_order_id']);
        $this->assertSame('unverified_callback_transport', $this->log->records[0][1]['observation']);
        $this->assertSame(400, $this->log->records[1][1]['http_status']);
        $this->assertStringNotContainsString('secret', json_encode($this->log->records));
        $this->assertStringNotContainsString('private', json_encode($this->log->records));
        $middleware->handle(Request::create('/notify', 'POST', ['custom_str5' => 'Other']), fn () => response('ok'));
        $this->assertCount(2, $this->log->records);
        try {
            $middleware->handle($request, fn () => throw new HttpException(503, 'Private failure'));
        } catch (HttpException $caught) { $this->assertSame(503, $caught->getStatusCode()); }
        $this->assertSame(503, $this->log->records[3][1]['inferred_http_status']);
    }

    public function test_logger_is_allowlisted_and_file_failure_cannot_change_checkout_outcome(): void
    {
        $order = new PlayerPlusOrder(['id' => 11, 'player_id' => 91, 'user_id' => 92, 'price_cents' => 69900,
            'plan' => 'annual_recurring', 'status' => 'pending', 'request_token' => 'secret-token',
            'expires_at' => now()->addMinutes(5)]);
        $this->log->order('browser_cancel_return', $order);
        $this->assertSame('unverified_browser_navigation', $this->log->records[0][1]['observation']);
        $this->assertArrayNotHasKey('request_token', $this->log->records[0][1]);
        $this->log->order('arbitrary-private-message', $order);
        $this->assertCount(1, $this->log->records);
        Log::shouldReceive('build')->andThrow(new \RuntimeException('File unavailable'));
        $logger = new PlayerPlusCheckoutLog;
        $this->app->instance(PlayerPlusCheckoutLog::class, $logger);
        $logger->order('launch_response_prepared', $order);
        $this->assertSame(200, (new PlayerPlusCheckoutTelemetry)->handle(Request::create('/player-plus/orders/11/pay', 'POST'), fn () => response('ok'))->getStatusCode());
        $failure = new \RuntimeException('Original checkout failure');
        try {
            (new PlayerPlusCheckoutTelemetry)->handle(Request::create('/player-plus/orders/11/pay', 'POST'), fn () => throw $failure);
            $this->fail('Original exception was swallowed.');
        } catch (\RuntimeException $caught) { $this->assertSame($failure, $caught); }
    }

    public function test_another_payer_cannot_create_an_authorized_browser_return_observation(): void
    {
        $controller = new \App\Http\Controllers\Frontend\PlayerPlusController;
        $order = new PlayerPlusOrder(['id' => 11, 'user_id' => 92, 'player_id' => 91]);
        $request = Request::create('/player-plus/orders/11?checkout=cancelled');
        $request->setUserResolver(fn () => new \App\Models\User(['id' => 93]));
        foreach (['show', 'paymentReturn'] as $method) {
            try {
                $controller->$method($request, $order);
                $this->fail('Another payer was allowed to visit this order.');
            } catch (HttpException $caught) { $this->assertSame(403, $caught->getStatusCode()); }
        }
        $this->assertSame([], $this->log->records);
    }
}
