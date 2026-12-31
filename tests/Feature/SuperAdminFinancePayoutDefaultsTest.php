<?php

namespace Tests\Feature;

use App\Domain\Finance\Services\FinancialLedgerService;
use App\Models\Event;
use App\Models\EventAdmin;
use App\Models\EventConvenor;
use App\Models\EventPayout;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class SuperAdminFinancePayoutDefaultsTest extends TestCase
{
    use RefreshDatabase;

    private User $superUser;

    protected function setUp(): void
    {
        parent::setUp();

        Role::firstOrCreate(['name' => 'super-user', 'guard_name' => 'web']);
        $this->superUser = User::factory()->create();
        $this->superUser->assignRole('super-user');
    }

    public function test_registration_shortcuts_open_the_correct_blank_form_for_event_recipients_only(): void
    {
        $event = Event::factory()->create(['start_date' => '2026-06-01']);
        $other = Event::factory()->create(['start_date' => '2025-06-01']);
        $director = User::factory()->create(['name' => 'Assigned Director']);
        EventConvenor::create(['event_id' => $event->id, 'user_id' => $director->id, 'role' => 'hoof']);
        EventAdmin::create(['event_id' => $event->id, 'user_id' => $this->superUser->id]);
        $link = route('superadmin.finances.event', ['event' => $event, 'tab' => 'payouts']);
        $shortcut = $link.'#registration-payment';

        $this->actingAs($this->superUser)->get(route('superadmin.finances', ['fy' => 2026]))
            ->assertOk()->assertSee($shortcut);
        $this->get(route('backend.superadmin.workspace', ['tab' => 'finance', 'finance_year' => 2026]))
            ->assertOk()->assertSee($shortcut);
        $this->get(route('superadmin.finances', ['fy' => 2026, 'category' => 'clothing']))
            ->assertOk()->assertDontSee($shortcut);
        $this->get($link)->assertOk()
            ->assertSee('class="tab-pane fade show active" id="pane-payouts"', false)
            ->assertSee('class="collapse show" id="payoutFormCollapse"', false)
            ->assertSee(route('superadmin.finances.payout.store', $event))
            ->assertSee('Assigned Director')->assertSee('(Event admin) · You')
            ->assertSee('id="payoutRecipientUserId" name="recipient_user_id" value=""', false);
        $this->get(route('superadmin.finances.event', ['event' => $other, 'tab' => 'payouts']))
            ->assertOk()->assertDontSee('(Event admin) · You')->assertDontSee('Assigned Director');
        $this->actingAs($director)->get($link)->assertForbidden();
        $this->assertDatabaseCount('event_payouts', 0);
    }

    public function test_payout_form_defaults_to_remaining_balance_convenor_entry_fees_bank_and_today(): void
    {
        $event = Event::factory()->create(['cape_tennis_fee' => 15.00]);
        $convenorUser = User::factory()->create(['name' => 'Primary Convenor']);
        $convenor = EventConvenor::create([
            'event_id' => $event->id,
            'user_id' => $convenorUser->id,
            'role' => 'hoof',
        ]);

        DB::table('transactions_pf')->insert([
            'pf_payment_id' => 'PF-PAYOUT-DEFAULT',
            'event_id' => $event->id,
            'transaction_type' => 'Registration',
            'amount_gross' => 300.00,
            'is_test' => false,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        EventPayout::create([
            'event_id' => $event->id,
            'convenor_id' => $convenor->id,
            'amount' => 25.00,
            'description' => 'Part payment',
            'payment_method' => 'bank_transfer',
            'paid_by' => $this->superUser->id,
            'paid_at' => now(),
        ]);

        $expectedBalance = app(FinancialLedgerService::class)
            ->buildForEvent($event)['totals']['registration_balance'];

        $this->actingAs($this->superUser)
            ->get(route('superadmin.finances.event', $event))
            ->assertSuccessful()
            ->assertViewHas('defaultPayoutAmount', $expectedBalance)
            ->assertViewHas('defaultConvenor', fn ($default) => $default?->is($convenor))
            ->assertSee('Primary Convenor')
            ->assertSee('Entry fees')
            ->assertSee('Bank Transfer')
            ->assertSee(now()->format('Y-m-d'));
    }

    public function test_event_admin_is_default_recipient_when_event_has_no_convenor(): void
    {
        $event = Event::factory()->create();
        $admin = User::factory()->create(['name' => 'Event Administrator']);
        EventAdmin::create(['event_id' => $event->id, 'user_id' => $admin->id]);

        $this->actingAs($this->superUser)
            ->get(route('superadmin.finances.event', $event))
            ->assertSuccessful()
            ->assertViewHas('defaultConvenor', null)
            ->assertViewHas('defaultAdmin', fn ($default) => $default?->is($admin))
            ->assertSee('Event Administrator')
            ->assertSee('Event admin');
    }

    public function test_team_refunds_render_without_an_original_payment_date_or_financial_writes(): void
    {
        $event = Event::factory()->create();
        $payer = User::factory()->create();
        $player = \App\Models\Player::factory()->create(['name' => 'Refund', 'surname' => 'Example']);
        foreach (['pending', 'completed'] as $status) {
            \App\Models\TeamPaymentOrder::create([
                'event_id' => $event->id, 'user_id' => $payer->id, 'player_id' => $player->id,
                'total_amount' => 100, 'pay_status' => true, 'wallet_debited' => true,
                'refund_status' => $status, 'refund_method' => 'wallet',
                'refund_gross' => 100, 'refund_fee' => 10, 'refund_net' => 90,
                'withdrawn_at' => now(), 'refunded_at' => $status === 'completed' ? now() : null,
            ]);
        }
        $otherEvent = Event::factory()->create();
        $otherPlayer = \App\Models\Player::factory()->create(['name' => 'Foreign', 'surname' => 'Refund']);
        \App\Models\TeamPaymentOrder::create([
            'event_id' => $otherEvent->id, 'user_id' => $payer->id, 'player_id' => $otherPlayer->id,
            'total_amount' => 500, 'pay_status' => true, 'wallet_debited' => true,
            'refund_status' => 'completed', 'refund_method' => 'wallet',
            'refund_gross' => 500, 'refund_fee' => 0, 'refund_net' => 500, 'withdrawn_at' => now(),
        ]);
        $before = DB::table('team_payment_orders')->orderBy('id')->get()->toJson();

        $this->actingAs($this->superUser)->get(route('superadmin.finances.event', $event))
            ->assertOk()->assertSee('Refund Example')->assertSee('Refund pending')->assertSee('Refunded')
            ->assertDontSee('Foreign Refund')
            ->assertViewHas('transactions', function ($transactions) {
                $refunds = $transactions->where('type', 'refund');
                $this->assertCount(2, $refunds);
                foreach ($refunds as $refund) {
                    $this->assertNull($refund->paid_at);
                    $this->assertSame(-100.0, $refund->gross);
                    $this->assertSame(-90.0, $refund->net);
                }
                return true;
            });

        $this->actingAs($payer)->get(route('superadmin.finances.event', $event))->assertForbidden();

        $this->assertSame($before, DB::table('team_payment_orders')->orderBy('id')->get()->toJson());
        $this->assertDatabaseCount('wallet_transactions', 0);
    }

    public function test_payout_rejects_convenor_from_another_event(): void
    {
        $event = Event::factory()->create();
        $otherEvent = Event::factory()->create();
        $otherConvenor = EventConvenor::create([
            'event_id' => $otherEvent->id,
            'user_id' => User::factory()->create()->id,
            'role' => 'hoof',
        ]);

        $this->actingAs($this->superUser)
            ->from(route('superadmin.finances.event', $event))
            ->post(route('superadmin.finances.payout.store', $event), [
                'convenor_id' => $otherConvenor->id,
                'amount' => 100,
                'description' => 'Entry fees',
                'payment_method' => 'bank_transfer',
                'paid_at' => now()->format('Y-m-d'),
            ])
            ->assertRedirect(route('superadmin.finances.event', $event))
            ->assertSessionHasErrors('convenor_id');

        $this->assertDatabaseCount('event_payouts', 0);
    }
}
