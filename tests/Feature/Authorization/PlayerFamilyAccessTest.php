<?php

namespace Tests\Feature\Authorization;

use App\Models\{BulkEmailLog, Player, PlayerAccessRequest, PlayerFamilyRelationship, PlayerPlusMembership, PlayerPlusOrder, User};
use App\Services\{PlayerFamilyAccessMail, PlayerFamilyAccessService, PlayerRelationshipAccess};
use App\Services\Performance\PlayerPlusEntitlement;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\{Bus, DB, File, Mail};
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class PlayerFamilyAccessTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        Bus::fake();
        $this->withoutMiddleware([\App\Http\Middleware\EnsureAgreementAccepted::class, \App\Http\Middleware\EnsurePlayerProfileUpdated::class]);
    }

    private function service(): PlayerFamilyAccessService { return app(PlayerFamilyAccessService::class); }

    private function staff(): User
    {
        Role::findOrCreate('admin', 'web');
        return User::factory()->create()->assignRole('admin');
    }

    private function family(): array
    {
        $mom = User::factory()->create(['name' => 'Fictional Mom', 'email' => 'mom@example.test']);
        $dad = User::factory()->create(['name' => 'Fictional Dad', 'email' => 'dad@example.test', 'email_verified_at' => null]);
        $player = Player::factory()->create(['name' => 'Fictional', 'surname' => 'Child', 'dateOfBirth' => now()->subYears(12)->toDateString(), 'userId' => $mom->id]);
        $this->service()->verify($this->staff(), $player, $mom, 'guardian', 'Guardian identity independently reviewed');
        return [$mom, $dad, $player];
    }

    private function proof(PlayerAccessRequest $access): string
    {
        return BulkEmailLog::where('mail_type', 'player_family_access')->where('related_id', $access->id)->get()
            ->first(fn ($log) => ($log->payload['purpose'] ?? null) === 'proof')->payload['token'];
    }

    private function export(string $name, $response): void
    {
        if (getenv('CT_FAMILY_QA_HTML') !== '1') return;
        File::ensureDirectoryExists(storage_path('framework/testing/family-access-qa'));
        file_put_contents(storage_path('framework/testing/family-access-qa/'.$name.'.html'), $response->getContent());
    }

    public function test_invitation_mailbox_confirmation_is_post_only_and_shares_only_one_players_plus_without_billing(): void
    {
        [$mom, $dad, $player] = $this->family();
        $sibling = Player::factory()->create(['userId' => $mom->id]);
        $access = $this->service()->create($mom, $player, 'invite', ' DAD@example.test ');
        $token = $this->proof($access);
        $this->assertSame($access->id, $this->service()->create($mom, $player, 'invite', $dad->email)->id);
        $this->assertDatabaseCount('player_access_requests', 1);
        $this->assertDatabaseCount('bulk_email_logs', 1);
        $this->assertNotNull(app(PlayerFamilyAccessMail::class)->authorizedMailable(BulkEmailLog::sole()));
        $page = $this->actingAs($dad)->get(route('player-access.confirm', ['access' => $access, 'token' => $token]))->assertOk();
        $this->export('confirmation', $page);
        $this->get(route('player-access.confirm', ['access' => $access, 'token' => $token]), ['Purpose' => 'prefetch'])->assertOk();
        $this->assertDatabaseMissing('user_players', ['user_id' => $dad->id, 'player_id' => $player->id]);
        $this->post(route('player-access.confirm.store', $access), ['token' => $token])->assertRedirect(route('player-access.index'));
        $this->post(route('player-access.confirm.store', $access), ['token' => $token])->assertRedirect();
        $this->assertTrue($this->service()->canShare($dad, $player));
        $this->assertFalse(app(PlayerRelationshipAccess::class)->related($dad, $sibling));
        $this->assertSame(2, DB::table('user_players')->where('player_id', $player->id)->count());
        $order = PlayerPlusOrder::create(['player_id' => $player->id, 'user_id' => $mom->id, 'request_token' => (string) \Illuminate\Support\Str::uuid(),
            'price_cents' => 69900, 'status' => 'completed', 'pay_status' => true, 'payfast_paid' => true, 'activated_at' => now(), 'expires_at' => now()->addDay()]);
        PlayerPlusMembership::create(['player_id' => $player->id, 'order_id' => $order->id, 'starts_at' => now()->subDay(), 'ends_at' => now()->addYear()]);
        $this->assertTrue(app(PlayerPlusEntitlement::class)->forPlayer($mom, $player));
        $this->assertTrue(app(PlayerPlusEntitlement::class)->forPlayer($dad, $player));
        $this->assertFalse(app(PlayerPlusEntitlement::class)->forPlayer($dad, $sibling));
        $this->get(route('player-plus.orders.show', $order))->assertForbidden();
        $this->getJson(route('player-plus.orders.payment-status', $order))->assertForbidden();
        $this->post(route('player-plus.orders.cancel', $order))->assertForbidden();
        $this->post(route('player-plus.orders.stop-renewal', $order))->assertForbidden();
        $this->assertSame($mom->id, $order->fresh()->user_id);
        $this->assertSame('completed', $order->fresh()->status);
        $this->assertDatabaseCount('player_plus_orders', 1);
        $this->assertDatabaseCount('wallet_transactions', 0);
        $this->export('member', $this->get(route('player-access.index'))->assertOk()->assertSee('Plus active')->assertSee('Share access'));
        Mail::assertNothingOutgoing();
    }

    public function test_wrong_account_bad_token_and_expired_cancelled_links_cannot_grant_access(): void
    {
        [$mom, $dad, $player] = $this->family();
        $access = $this->service()->create($mom, $player, 'invite', $dad->email);
        $token = $this->proof($access);
        $this->actingAs(User::factory()->create())->post(route('player-access.confirm.store', $access), ['token' => $token])->assertForbidden();
        $this->actingAs($dad)->post(route('player-access.confirm.store', $access), ['token' => str_repeat('x', 64)])->assertForbidden();
        $access->update(['expires_at' => now()->subMinute()]);
        $this->post(route('player-access.confirm.store', $access), ['token' => $token])->assertConflict();
        $access->update(['expires_at' => now()->addDay()]);
        $this->service()->cancel($mom, $access);
        $this->post(route('player-access.confirm.store', $access), ['token' => $token])->assertConflict();
        $this->assertDatabaseMissing('user_players', ['player_id' => $player->id, 'user_id' => $dad->id]);
        $this->assertNull(app(PlayerFamilyAccessMail::class)->authorizedMailable(BulkEmailLog::sole()));
    }

    public function test_request_needs_mailbox_proof_then_other_guardian_approval_without_exposing_guardian_contacts(): void
    {
        [$mom, $dad, $player] = $this->family();
        $access = $this->service()->create($dad, $player, 'request');
        $this->actingAs($mom)->post(route('player-access.decide', $access), ['decision' => 'approve'])->assertConflict();
        $page = $this->actingAs($dad)->get(route('player-access.index'))->assertOk()->assertDontSee($mom->email)->assertDontSee($mom->name);
        $this->export('requester', $page);
        $this->post(route('player-access.confirm.store', $access), ['token' => $this->proof($access)])->assertRedirect();
        $this->assertFalse(app(PlayerRelationshipAccess::class)->related($dad, $player));
        $this->post(route('player-access.decide', $access), ['decision' => 'approve'])->assertForbidden();
        $reviewLog = BulkEmailLog::where('recipient_email', $mom->email)->sole();
        $reviewMail = app(PlayerFamilyAccessMail::class)->authorizedMailable($reviewLog);
        $this->assertNotNull($reviewMail);
        $this->assertStringContainsString($dad->email, $reviewMail->body);
        $audits = DB::table('audit_events')->count();
        $logs = BulkEmailLog::count();
        $this->service()->confirm($dad, $access, $this->proof($access));
        $this->assertSame($audits, DB::table('audit_events')->count());
        $this->assertSame($logs, BulkEmailLog::count());
        $this->actingAs($mom)->get(route('player-access.index'))->assertSee('Fictional Dad')->assertSee($dad->email)->assertSee('Approve access');
        $this->post(route('player-access.decide', $access), ['decision' => 'approve'])->assertRedirect();
        $this->post(route('player-access.decide', $access), ['decision' => 'approve'])->assertConflict();
        $this->assertTrue($this->service()->canShare($dad, $player));
        $this->assertNull(app(PlayerFamilyAccessMail::class)->authorizedMailable($reviewLog));
        $this->assertDatabaseCount('player_plus_orders', 0);
    }

    public function test_legacy_links_cannot_delegate_but_staff_can_verify_existing_link_and_approve_unclaimed_request(): void
    {
        $mom = User::factory()->create();
        $player = Player::factory()->create(['userId' => $mom->id, 'dateOfBirth' => now()->subYears(11)->toDateString()]);
        $mom->players()->attach($player);
        $this->actingAs($mom)->post(route('player-access.store'), ['player_id' => $player->id, 'type' => 'invite', 'email' => 'dad@example.test'])->assertForbidden();
        $access = $this->service()->create($mom, $player, 'request');
        $this->service()->confirm($mom, $access, $this->proof($access));
        $staff = $this->staff();
        $page = $this->actingAs($staff)->get(route('player-access.index'))->assertOk()->assertSee('Staff relationship review');
        $this->export('staff', $page);
        $this->post(route('player-access.decide', $access), ['decision' => 'approve', 'kind' => 'guardian'])->assertSessionHasErrors('reason');
        $this->post(route('player-access.decide', $access), ['decision' => 'approve', 'kind' => 'guardian', 'reason' => 'Guardian identity and permission checked'])->assertRedirect();
        $this->assertTrue($this->service()->canShare($mom, $player));
        $this->assertSame(1, DB::table('user_players')->where('player_id', $player->id)->count());
        $this->actingAs($mom)->post(route('player-access.verify'), ['player_id' => $player->id, 'user_id' => $mom->id, 'kind' => 'self', 'reason' => 'I say so'])->assertForbidden();
    }

    public function test_changed_requester_email_invalidates_mailbox_proof(): void
    {
        [$mom, $dad, $player] = $this->family();
        $access = $this->service()->create($dad, $player, 'request');
        $this->service()->confirm($dad, $access, $this->proof($access));
        $dad->forceFill(['email' => 'changed@example.test'])->save();
        $this->actingAs($mom)->post(route('player-access.decide', $access), ['decision' => 'approve'])->assertConflict();
        $this->assertFalse(app(PlayerRelationshipAccess::class)->related($dad, $player));
    }

    public function test_unlink_revokes_both_legacy_and_pivot_authority_and_pending_invites_do_not_survive_restore(): void
    {
        [$mom, $dad, $player] = $this->family();
        $access = $this->service()->create($mom, $player, 'invite', $dad->email);
        $this->actingAs($mom)->deleteJson(route('backend.user.players.destroy', [$mom, $player]))->assertOk();
        $this->assertFalse(app(PlayerRelationshipAccess::class)->related($mom, $player->fresh()));
        $this->assertSame('cancelled', $access->fresh()->status);
        $this->assertNotNull(PlayerFamilyRelationship::where('user_id', $mom->id)->sole()->revoked_at);
        app(PlayerRelationshipAccess::class)->link($this->staff(), $mom, $player, 'Existing parent link reviewed');
        $this->assertFalse($this->service()->canShare($mom, $player));
        $this->actingAs($dad)->post(route('player-access.confirm.store', $access), ['token' => $this->proof($access)])->assertConflict();
        $this->assertFalse(app(PlayerRelationshipAccess::class)->related($dad, $player));
    }

    public function test_bulk_unlink_cancels_delegation_and_audit_failure_rolls_back_all_access(): void
    {
        [$mom, $dad, $player] = $this->family();
        $access = $this->service()->create($mom, $player, 'invite', $dad->email);
        $this->actingAs($mom)->deleteJson(route('backend.user.players.bulk-destroy', $mom), ['player_ids' => [$player->id]])->assertOk();
        $this->assertFalse($this->service()->canShare($mom, $player->fresh()));
        $this->assertSame('cancelled', $access->fresh()->status);
        $staff = $this->staff();
        $this->mock(\App\Support\Audit\AuditWriter::class)->shouldReceive('record')->once()->andReturn(null);
        try {
            $this->service()->verify($staff, $player, $dad, 'guardian', 'Verified guardian permission');
            $this->fail('Unaudited access was granted');
        } catch (\RuntimeException $error) {
            $this->assertStringContainsString('audit', $error->getMessage());
        }
        $this->assertDatabaseMissing('user_players', ['player_id' => $player->id, 'user_id' => $dad->id]);
        $this->assertDatabaseMissing('player_family_relationships', ['player_id' => $player->id, 'user_id' => $dad->id]);
    }

    public function test_adult_and_unknown_age_authority_require_staff_verified_self_and_dob_edits_cannot_extend_guardianship(): void
    {
        [$mom, $dad, $player] = $this->family();
        $until = PlayerFamilyRelationship::where('user_id', $mom->id)->sole()->guardian_until;
        $player->forceFill(['dateOfBirth' => now()->subYears(5)->toDateString()])->save();
        $this->travelTo($until->addDay());
        $this->assertFalse($this->service()->canShare($mom, $player));
        $this->travelBack();
        $adult = Player::factory()->create(['dateOfBirth' => now()->subYears(22)->toDateString(), 'userId' => $dad->id, 'email' => $dad->email]);
        $this->assertFalse($this->service()->canShare($dad, $adult));
        $this->service()->verify($this->staff(), $adult, $dad, 'self', 'Adult identity independently reviewed');
        $this->assertTrue($this->service()->canShare($dad, $adult));
        $adult->forceFill(['dateOfBirth' => now()->subYears(5)->toDateString()])->save();
        $access = $this->service()->create($dad, $adult, 'invite', $mom->email);
        $this->service()->confirm($mom, $access, $this->proof($access));
        $this->assertTrue(app(PlayerRelationshipAccess::class)->related($mom, $adult));
        $this->assertFalse($this->service()->canShare($mom, $adult));
    }

    public function test_guardian_delegation_chains_preserve_original_majority_cutoff_after_dob_edit(): void
    {
        [$mom, $dad, $player] = $this->family();
        $cutoff = PlayerFamilyRelationship::where('user_id', $mom->id)->sole()->guardian_until;
        $player->forceFill(['dateOfBirth' => now()->subYears(5)->toDateString()])->save();
        $invitation = $this->service()->create($mom, $player, 'invite', $dad->email);
        $this->service()->confirm($dad, $invitation, $this->proof($invitation));
        $dadRelationship = PlayerFamilyRelationship::where('user_id', $dad->id)->sole();
        $this->assertSame($mom->id, $dadRelationship->verified_by);
        $this->assertTrue($cutoff->equalTo($dadRelationship->guardian_until));
        $relative = User::factory()->create();
        $request = $this->service()->create($relative, $player, 'request');
        $this->service()->confirm($relative, $request, $this->proof($request));
        $this->service()->decide($dad, $request, true);
        $this->assertTrue($cutoff->equalTo(PlayerFamilyRelationship::where('user_id', $relative->id)->sole()->guardian_until));
        $this->travelTo($cutoff->addDay());
        $this->assertFalse($this->service()->canShare($dad, $player));
        $this->assertFalse($this->service()->canShare($relative, $player));
        $this->assertTrue(app(PlayerRelationshipAccess::class)->related($dad, $player));
    }

    public function test_unrelated_guardian_cannot_review_another_players_requests_or_cancel_another_invitation(): void
    {
        [$mom, $dad, $player] = $this->family();
        $other = Player::factory()->create(['dateOfBirth' => now()->subYears(10)->toDateString()]);
        $outsider = User::factory()->create();
        $this->service()->verify($this->staff(), $other, $outsider, 'guardian', 'Other family identity verified');
        $access = $this->service()->create($dad, $player, 'request');
        $this->service()->confirm($dad, $access, $this->proof($access));
        $this->actingAs($outsider)->get(route('player-access.index'))->assertOk()->assertDontSee('Fictional Dad');
        $this->post(route('player-access.decide', $access), ['decision' => 'approve'])->assertForbidden();
        $this->delete(route('player-access.cancel', $access))->assertForbidden();
        $this->assertFalse(app(PlayerRelationshipAccess::class)->related($dad, $player));
    }
}
