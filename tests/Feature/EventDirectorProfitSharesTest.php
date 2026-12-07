<?php
namespace Tests\Feature;

use App\Domain\Finance\Services\{EventDirectorProfitShares, EventProfitAllocation, EventDirectorNetSettlementService};
use App\Models\{Event, EventAdmin, EventConvenor, EventPayout, User};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class EventDirectorProfitSharesTest extends TestCase
{
    use RefreshDatabase;
    private Event $event;
    private User $actor;
    protected function setUp(): void
    {
        parent::setUp();
        \Spatie\Permission\Models\Role::findOrCreate('admin', 'web');
        $this->actor = User::factory()->create()->assignRole('admin');
        $this->event = Event::factory()->create();
        EventAdmin::create(['event_id' => $this->event->id, 'user_id' => $this->actor->id]);
    }
    private function director(?string $pct = null, string $role = 'hoof'): EventConvenor
    {
        return EventConvenor::create(['event_id' => $this->event->id, 'user_id' => User::factory()->create()->id, 'role' => $role,
            'profit_share_pct' => $pct, 'expires_at' => '2020-01-01']);
    }
    private function data(array $shares): array
    {
        return ['share_snapshot' => app(EventDirectorProfitShares::class)->snapshot($this->event), 'shares' => $shares];
    }
    public function test_two_null_shares_default_to_equal_odd_cent_allocation_without_changing_saved_values_or_expired_entitlement(): void
    {
        $a = $this->director(); $b = $this->director(); $scorer = $this->director('100', 'score-keeper');
        $shares = EventProfitAllocation::cents($this->event->convenors()->get(), 100.01);
        $this->assertSame(5001, $shares[$a->id]); $this->assertSame(5000, $shares[$b->id]);
        $this->assertArrayNotHasKey($scorer->id, $shares);
        $this->assertNull($a->fresh()->profit_share_pct);
        $page = $this->actingAs($this->actor)->get(route('admin.events.finances', $this->event))->assertOk()->assertSee('Default 50/50')->assertSee('50.00%');
        $settings = $this->get(route('admin.events.settings', $this->event))->assertOk()->assertSee('Save profit shares')->assertSee('Default 50/50');
        if ($path = getenv('CT_SUPPLIER_PROFIT_QA')) { file_put_contents($path.'/profit-finance.html', $page->getContent()); file_put_contents($path.'/profit-settings.html', $settings->getContent()); }
    }
    public function test_explicit_zero_and_custom_gaps_override_default_and_show_unallocated_profit(): void
    {
        $a = $this->director(); $b = $this->director();
        $url = route('admin.events.director-profit-shares.store', $this->event);
        $this->actingAs($this->actor)->post($url, $this->data([$a->id => '0', $b->id => null]))->assertSessionHasNoErrors();
        $this->assertSame('0.00', $a->fresh()->profit_share_pct); $this->assertNull($b->fresh()->profit_share_pct);
        $summary = EventProfitAllocation::summary($this->event->convenors()->get(), 100);
        $this->assertSame(0, $summary['allocated_cents']); $this->assertSame(10000, $summary['unallocated_cents']);
        $this->post($url, $this->data([$a->id => '33.33', $b->id => '33.33']))->assertSessionHasNoErrors();
        $this->assertSame(6666, EventProfitAllocation::summary($this->event->convenors()->get(), 100)['allocated_cents']);
        $this->assertSame(2, DB::table('audit_events')->where('action', 'director_profit_shares.saved')->count());
        $this->post($url, $this->data([$a->id => '33.33', $b->id => '33.33']))->assertSessionHasNoErrors();
        $this->assertSame(2, DB::table('audit_events')->where('action', 'director_profit_shares.saved')->count());
    }
    public function test_cap_exact_membership_snapshot_precision_and_authorization_fail_closed(): void
    {
        $a = $this->director(); $b = $this->director();
        $url = route('admin.events.director-profit-shares.store', $this->event);
        $valid = $this->data([$a->id => '50', $b->id => '50']);
        $this->post($url, $valid)->assertRedirect('login');
        $this->actingAs(User::factory()->create())->post($url, $valid)->assertForbidden();
        $this->actingAs($this->actor)->post($url, $this->data([$a->id => '50.01', $b->id => '50']))->assertSessionHasErrors('profit_share_pct');
        $this->post($url, $this->data([$a->id => '50.001', $b->id => '50']))->assertSessionHasErrors();
        $this->post($url, $this->data([$a->id => '50']))->assertSessionHasErrors('shares');
        $this->post($url, $this->data([$a->id => '50', 999999 => '50']))->assertSessionHasErrors('shares');
        $a->update(['profit_share_pct' => '20']);
        $this->post($url, $valid)->assertSessionHasErrors('shares');
        $this->assertSame('20.00', $a->fresh()->profit_share_pct);
    }
    public function test_unrelated_settings_preserve_custom_or_historical_over_limit_shares_and_payout_membership(): void
    {
        $a = $this->director('80'); $b = $this->director('80', 'hulp');
        $this->actingAs($this->actor)->patchJson(route('admin.events.settings.update', $this->event), ['name' => 'Unrelated setting'])->assertOk();
        $this->assertSame('80.00', $a->fresh()->profit_share_pct);
        $this->patchJson(route('admin.events.settings.update', $this->event), ['convenors' => [$a->user_id, $b->user_id], 'convenor_starts_at' => '2026-01-01', 'convenor_expires_at' => '2027-01-01'])->assertOk();
        $this->assertSame('hulp', $b->fresh()->role);
        $this->assertSame('80.00', $b->fresh()->profit_share_pct);
        $this->get(route('admin.events.settings', $this->event))->assertOk()->assertSee('Saved shares exceed 100%');
        EventPayout::create(['event_id' => $this->event->id, 'convenor_id' => $a->id, 'amount' => '1', 'paid_by' => $this->actor->id]);
        $this->patchJson(route('admin.events.settings.update', $this->event), ['convenors' => [$b->user_id]])->assertUnprocessable();
        $this->assertDatabaseHas('event_convenors', ['id' => $a->id]);
        $this->assertDatabaseHas('event_payouts', ['convenor_id' => $a->id]);
    }
    public function test_role_conversion_cannot_activate_over_limit_shares_and_audit_failure_rolls_back_configuration(): void
    {
        $a = $this->director('100'); $scorer = $this->director('100', 'score-keeper');
        $this->actingAs($this->actor)->patchJson(route('admin.events.settings.update', $this->event), ['convenors' => [$a->user_id, $scorer->user_id]])->assertUnprocessable();
        $this->assertSame('score-keeper', $scorer->fresh()->role);
        config(['audit.enabled' => false]);
        try { app(EventDirectorProfitShares::class)->save($this->event, $this->actor, $this->data([$a->id => '90'])); $this->fail('Audit must fail closed.'); }
        catch (\RuntimeException $e) { $this->assertStringContainsString('audit evidence', $e->getMessage()); }
        $this->assertSame('100.00', $a->fresh()->profit_share_pct);
    }

    public function test_legacy_finance_share_edits_are_audited_capped_and_do_not_treat_explicit_zero_as_null(): void
    {
        $a = $this->director(); $b = $this->director();
        $this->actingAs($this->actor)->patchJson(route('admin.events.finances.convenor.update', $a), ['profit_share_pct' => 0])->assertOk();
        $this->assertSame('0.00', $a->fresh()->profit_share_pct);
        $this->assertSame(1, DB::table('audit_events')->where('action', 'director_profit_shares.saved')->count());
        $this->patchJson(route('admin.events.finances.convenor.update', $a), ['profit_share_pct' => 100])->assertOk();
        $scorer = $this->director('100', 'score-keeper');
        $this->patchJson(route('admin.events.finances.convenor.update', $scorer), ['role' => 'hoof'])->assertUnprocessable();
        $this->assertSame('score-keeper', $scorer->fresh()->role);
        config(['audit.enabled' => false]);
        $this->patchJson(route('admin.events.finances.convenor.update', $a), ['profit_share_pct' => 90])->assertStatus(500);
        $this->assertSame('100.00', $a->fresh()->profit_share_pct);
    }

    public function test_dedicated_share_changes_invalidate_full_net_previews_and_generic_settings_reject_share_keys(): void
    {
        $a = $this->director(); $b = $this->director();
        $before = app(EventDirectorNetSettlementService::class)->previews($this->event)[$a->id]['preview_token'];
        $this->actingAs($this->actor)->post(route('admin.events.director-profit-shares.store', $this->event), $this->data([$a->id => '20', $b->id => '80']))->assertSessionHasNoErrors();
        $after = app(EventDirectorNetSettlementService::class)->previews($this->event)[$a->id]['preview_token'];
        $this->assertNotSame($before, $after);
        $this->patchJson(route('admin.events.settings.update', $this->event), ['shares' => [$a->id => 0]])->assertUnprocessable();
        $this->assertSame('20.00', $a->fresh()->profit_share_pct);
    }

    public function test_scoring_account_sync_fails_before_role_writes_when_permission_tables_are_not_transactional(): void
    {
        $scorer = User::factory()->create();
        $roleCount = DB::table(config('permission.table_names.roles'))->count();
        $linkCount = DB::table(config('permission.table_names.model_has_roles'))->count();
        $manager = DB::getFacadeRoot();
        $metadata = \Mockery::mock();
        $metadata->shouldReceive('where')->with('TABLE_SCHEMA', 'simulated')->andReturnSelf();
        $metadata->shouldReceive('whereIn')->with('TABLE_NAME', \Mockery::on(fn ($tables) => in_array(config('permission.table_names.roles'), $tables, true)
            && in_array(config('permission.table_names.model_has_roles'), $tables, true)))->andReturnSelf();
        $tables = ['events', 'event_convenors', 'audit_events', config('permission.table_names.roles'), config('permission.table_names.model_has_roles')];
        $metadata->shouldReceive('get')->andReturn(collect($tables)->map(fn ($table) => (object) ['TABLE_NAME' => $table,
            'ENGINE' => $table === config('permission.table_names.model_has_roles') ? 'MyISAM' : 'InnoDB']));
        $database = \Mockery::mock($manager)->makePartial();
        $database->shouldReceive('getDriverName')->andReturn('mysql');
        $database->shouldReceive('getDatabaseName')->andReturn('simulated');
        $database->shouldReceive('table')->with('information_schema.tables')->andReturn($metadata);
        DB::swap($database);
        try {
            $this->actingAs($this->actor)->patchJson(route('admin.events.settings.update', $this->event), ['scoring_accounts' => [$scorer->id]])
                ->assertUnprocessable()->assertJsonValidationErrors('shares');
        } finally { DB::swap($manager); }
        $this->assertSame($roleCount, DB::table(config('permission.table_names.roles'))->count());
        $this->assertSame($linkCount, DB::table(config('permission.table_names.model_has_roles'))->count());
        $this->assertDatabaseMissing('event_convenors', ['event_id' => $this->event->id, 'user_id' => $scorer->id]);
    }
}
