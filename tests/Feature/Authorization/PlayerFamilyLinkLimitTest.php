<?php

namespace Tests\Feature\Authorization;

use App\Models\{BulkEmailLog, Player, PlayerAccessRequest, PlayerFamilyRelationship, User};
use App\Services\{PlayerDuplicateService, PlayerFamilyAccessService, PlayerFamilyLinkLimit, PlayerRelationshipAccess};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\{Bus, DB, Mail};
use Illuminate\Validation\ValidationException;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class PlayerFamilyLinkLimitTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Bus::fake();
        Mail::fake();
        $this->withoutMiddleware([\App\Http\Middleware\EnsureAgreementAccepted::class, \App\Http\Middleware\EnsurePlayerProfileUpdated::class]);
    }

    private function staff(): User
    {
        Role::findOrCreate('admin', 'web');
        return User::factory()->create()->assignRole('admin');
    }

    private function family(): array
    {
        $staff = $this->staff();
        $mom = User::factory()->create();
        $dad = User::factory()->create();
        $player = Player::factory()->create(['userId' => $mom->id, 'dateOfBirth' => now()->subYears(12)->toDateString()]);
        app(PlayerFamilyAccessService::class)->verify($staff, $player, $mom, 'guardian', 'Guardian relationship independently reviewed');
        return [$staff, $mom, $dad, $player];
    }

    private function proof(PlayerAccessRequest $access): string
    {
        return BulkEmailLog::where('mail_type', 'player_family_access')->where('related_id', $access->id)->get()
            ->first(fn ($log) => ($log->payload['purpose'] ?? null) === 'proof')->payload['token'];
    }

    private function assertFull(callable $operation): void
    {
        try {
            $operation();
            $this->fail('A third parent or family account was linked.');
        } catch (ValidationException $error) {
            $this->assertStringContainsString('at most two', $error->errors()['player_id'][0]);
        }
    }

    public function test_final_place_is_rechecked_for_each_invitation_and_request_approval_and_staff_link_path(): void
    {
        [$staff, $mom, $dad, $player] = $this->family();
        $third = User::factory()->create();
        $service = app(PlayerFamilyAccessService::class);
        $dadInvite = $service->create($mom, $player, 'invite', $dad->email);
        $thirdInvite = $service->create($mom, $player, 'invite', $third->email);
        $this->assertSame(1, app(PlayerFamilyLinkLimit::class)->parentAccountIds($player)->count());
        $service->confirm($dad, $dadInvite, $this->proof($dadInvite));
        $audits = DB::table('audit_events')->whereIn('action', ['player.access-email-confirmed', 'player.family-access-granted'])->count();
        $this->actingAs($third)->postJson(route('player-access.confirm.store', $thirdInvite), ['token' => $this->proof($thirdInvite)])
            ->assertUnprocessable()->assertJsonValidationErrors('player_id');
        $this->assertSame($audits, DB::table('audit_events')->whereIn('action', ['player.access-email-confirmed', 'player.family-access-granted'])->count());
        $this->assertSame('pending', $thirdInvite->fresh()->status);
        $this->assertNull($thirdInvite->fresh()->email_confirmed_at);
        $confirmationUrl = route('player-access.confirm', ['access' => $thirdInvite, 'token' => $this->proof($thirdInvite)]);
        $this->from($confirmationUrl)->post(route('player-access.confirm.store', $thirdInvite), ['token' => $this->proof($thirdInvite)])
            ->assertRedirect($confirmationUrl)->assertSessionHasErrors('player_id');
        $fullConfirmation = $this->get($confirmationUrl)->assertOk()->assertSee('at most two parent or family accounts');
        if (getenv('CT_FAMILY_QA_HTML') === '1') {
            \Illuminate\Support\Facades\File::ensureDirectoryExists(storage_path('framework/testing/family-access-qa'));
            file_put_contents(storage_path('framework/testing/family-access-qa/confirmation-full.html'), $fullConfirmation->getContent());
        }
        $request = $service->create($third, $player, 'request');
        $service->confirm($third, $request, $this->proof($request));
        $this->actingAs($mom)->postJson(route('player-access.decide', $request), ['decision' => 'approve'])
            ->assertUnprocessable()->assertJsonValidationErrors('player_id');
        $this->assertSame('pending', $request->fresh()->status);
        $this->actingAs($staff)->postJson(route('player-access.verify'), ['player_id' => $player->id, 'user_id' => $third->id,
            'kind' => 'guardian', 'reason' => 'Guardian identity verified independently'])->assertUnprocessable()->assertJsonValidationErrors('player_id');
        $this->postJson(route('backend.user.players.store', $third), ['player_id' => $player->id, 'reason' => 'Reviewed ordinary relationship'])
            ->assertUnprocessable()->assertJsonValidationErrors('player_id');
        $this->assertDatabaseMissing('user_players', ['player_id' => $player->id, 'user_id' => $third->id]);
        $this->assertDatabaseMissing('player_family_relationships', ['player_id' => $player->id, 'user_id' => $third->id]);
        $this->assertSame(2, app(PlayerFamilyLinkLimit::class)->parentAccountIds($player)->count());
        $this->assertDatabaseCount('player_plus_orders', 0);
        $this->assertDatabaseCount('wallet_transactions', 0);
        Mail::assertNothingOutgoing();
    }

    public function test_legacy_and_duplicate_pivots_count_distinct_accounts_and_existing_overcap_links_are_preserved(): void
    {
        $owner = User::factory()->create();
        $second = User::factory()->create();
        $third = User::factory()->create();
        $fourth = User::factory()->create();
        $player = Player::factory()->create(['userId' => $owner->id]);
        $owner->players()->attach($player);
        $second->players()->attach($player);
        $this->assertSame(2, app(PlayerFamilyLinkLimit::class)->parentAccountIds($player)->count());
        $staff = $this->staff();
        $this->assertFull(fn () => app(PlayerRelationshipAccess::class)->link($staff, $third, $player, 'Reviewed family relationship'));
        // Simulate historical data already above the new limit; implementation must not remove it.
        $third->players()->attach($player);
        $owner->players()->detach($player);
        $this->assertTrue(app(PlayerRelationshipAccess::class)->link($owner, $owner, $player));
        $this->assertFalse(app(PlayerRelationshipAccess::class)->link($owner, $owner, $player));
        $this->assertFull(fn () => app(PlayerRelationshipAccess::class)->link($staff, $fourth, $player, 'Reviewed family relationship'));
        $this->assertSame(3, app(PlayerFamilyLinkLimit::class)->parentAccountIds($player)->count());
        foreach ([$owner, $second, $third] as $existing) $this->assertTrue(app(PlayerRelationshipAccess::class)->related($existing, $player));
    }

    public function test_verified_self_and_explicit_staff_preview_are_separate_but_cannot_be_reclassified_into_a_third_parent(): void
    {
        [$staff, $mom, $dad, $player] = $this->family();
        $service = app(PlayerFamilyAccessService::class);
        $service->verify($staff, $player, $dad, 'guardian', 'Second guardian independently reviewed');
        $self = User::factory()->create();
        $service->verify($staff, $player, $self, 'self', 'Player identity independently reviewed');
        $preview = $this->staff();
        $this->actingAs($preview)->postJson(route('backend.user.players.store', $preview), ['player_id' => $player->id,
            'reason' => 'Technical profile inspection', 'technical_preview' => true])->assertOk();
        $this->assertSame(2, app(PlayerFamilyLinkLimit::class)->parentAccountIds($player)->count());
        $this->assertSame('staff_preview', PlayerFamilyRelationship::where('player_id', $player->id)->where('user_id', $preview->id)->sole()->kind);
        $this->assertFull(fn () => $service->verify($staff, $player, $self, 'guardian', 'Review self as parent relationship'));
        $this->assertFull(fn () => $service->verify($staff, $player, $preview, 'family', 'Review staff as family relationship'));
        $this->assertSame('self', PlayerFamilyRelationship::where('player_id', $player->id)->where('user_id', $self->id)->sole()->kind);
        $this->assertSame('staff_preview', PlayerFamilyRelationship::where('player_id', $player->id)->where('user_id', $preview->id)->sole()->kind);
        $this->get(route('player-access.index'))->assertOk()->assertSee('Staff preview')->assertSee('up to two parent or family accounts');
        $this->actingAs($mom)->postJson(route('backend.user.players.store', $mom), ['player_id' => $player->id, 'technical_preview' => true])->assertForbidden();
        $this->actingAs($staff)->postJson(route('backend.user.players.store', User::factory()->create()), ['player_id' => $player->id,
            'reason' => 'Attempt to bypass family cap', 'technical_preview' => true])->assertForbidden();
    }

    public function test_staff_guardians_unclassified_staff_and_missing_users_count_conservatively(): void
    {
        [$staff, $mom, $dad, $player] = $this->family();
        $service = app(PlayerFamilyAccessService::class);
        $staffGuardian = $this->staff();
        $service->verify($staff, $player, $staffGuardian, 'guardian', 'Staff member is a verified guardian');
        $this->assertSame(2, app(PlayerFamilyLinkLimit::class)->parentAccountIds($player)->count());
        $this->assertFull(fn () => $service->verify($staff, $player, $dad, 'family', 'Adult family access reviewed'));
        $other = Player::factory()->create(['userId' => $mom->id]);
        $unclassifiedStaff = $this->staff();
        $unclassifiedStaff->players()->attach($other);
        $this->assertFull(fn () => app(PlayerRelationshipAccess::class)->link($staff, $dad, $other, 'Reviewed family relationship'));
        $missing = Player::factory()->create(['userId' => 999999999]);
        $mom->players()->attach($missing);
        PlayerFamilyRelationship::create(['player_id' => $missing->id, 'user_id' => 999999999, 'kind' => 'self',
            'basis' => 'staff_review', 'verified_by' => $staff->id]);
        $this->assertFull(fn () => app(PlayerRelationshipAccess::class)->link($staff, $dad, $missing, 'Reviewed family relationship'));
    }

    public function test_preview_role_loss_counts_and_unlink_frees_a_parent_place_without_changing_paid_state(): void
    {
        [$staff, $mom, $dad, $player] = $this->family();
        $preview = $this->staff();
        app(PlayerRelationshipAccess::class)->link($preview, $preview, $player, 'Technical profile inspection', true);
        $this->assertSame(1, app(PlayerFamilyLinkLimit::class)->parentAccountIds($player)->count());
        $preview->removeRole('admin');
        $this->assertSame(2, app(PlayerFamilyLinkLimit::class)->parentAccountIds($player)->count());
        $this->assertFull(fn () => app(PlayerFamilyAccessService::class)->verify($staff, $player, $dad, 'guardian', 'Second guardian relationship reviewed'));
        $this->actingAs($preview)->deleteJson(route('backend.user.players.destroy', [$preview, $player]))->assertOk();
        app(PlayerFamilyAccessService::class)->verify($staff, $player, $dad, 'guardian', 'Second guardian relationship reviewed');
        $this->assertSame(2, app(PlayerFamilyLinkLimit::class)->parentAccountIds($player)->count());
        $this->assertDatabaseCount('wallet_transactions', 0);
        $this->assertDatabaseCount('player_plus_orders', 0);
    }

    public function test_reclassifying_self_to_parent_is_allowed_when_a_place_is_available(): void
    {
        [$staff, $mom, $dad, $player] = $this->family();
        $service = app(PlayerFamilyAccessService::class);
        $service->verify($staff, $player, $dad, 'self', 'Self identity reviewed independently');
        $service->verify($staff, $player, $dad, 'guardian', 'Corrected relationship independently reviewed');
        $this->assertSame('guardian', PlayerFamilyRelationship::where('user_id', $dad->id)->where('player_id', $player->id)->sole()->kind);
        $this->assertSame(2, app(PlayerFamilyLinkLimit::class)->parentAccountIds($player)->count());
    }

    public function test_duplicate_merge_blocks_union_above_two_and_preserves_both_profiles_and_links(): void
    {
        $staff = $this->staff();
        $mom = User::factory()->create();
        $dad = User::factory()->create();
        $third = User::factory()->create();
        $attributes = ['name' => 'Fictional', 'surname' => 'Duplicate', 'dateOfBirth' => '2014-03-02', 'gender' => 1];
        $keep = Player::factory()->create($attributes + ['userId' => $mom->id]);
        $remove = Player::factory()->create($attributes + ['userId' => $third->id]);
        $dad->players()->attach($keep);
        $service = app(PlayerDuplicateService::class);
        $analysis = $service->analyze($keep, $remove);
        $this->assertFalse($analysis['can_merge']);
        $this->assertStringContainsString('two parent', collect($analysis['blockers'])->pluck('message')->implode(' '));
        try {
            $service->merge($keep, $remove, $staff);
            $this->fail('Merge created a third parent account.');
        } catch (ValidationException $error) {
            $this->assertStringContainsString('two parent', implode(' ', \Illuminate\Support\Arr::flatten($error->errors())));
        }
        $this->assertDatabaseHas('players', ['id' => $keep->id, 'userId' => $mom->id]);
        $this->assertDatabaseHas('players', ['id' => $remove->id, 'userId' => $third->id]);
        $this->assertDatabaseMissing('user_players', ['player_id' => $keep->id, 'user_id' => $third->id]);
        $this->assertDatabaseCount('player_merge_audits', 0);
    }

    public function test_duplicate_merge_holds_family_authority_or_mailbox_history_for_separate_review(): void
    {
        [$staff, $mom, $dad, $keep] = $this->family();
        $remove = Player::factory()->create(['name' => $keep->name, 'surname' => $keep->surname, 'dateOfBirth' => $keep->dateOfBirth, 'gender' => $keep->gender]);
        $service = app(PlayerDuplicateService::class);
        $analysis = $service->analyze($keep, $remove);
        $this->assertFalse($analysis['can_merge']);
        $this->assertStringContainsString('Family access', collect($analysis['blockers'])->pluck('message')->implode(' '));
        $relationship = PlayerFamilyRelationship::where('player_id', $keep->id)->sole()->getAttributes();
        try {
            $service->merge($keep, $remove, $staff);
            $this->fail('Merge orphaned reviewed family authority.');
        } catch (ValidationException $error) {
            $this->assertStringContainsString('Family access', implode(' ', \Illuminate\Support\Arr::flatten($error->errors())));
        }
        $this->assertDatabaseHas('players', ['id' => $remove->id]);
        $this->assertSame($relationship, PlayerFamilyRelationship::where('player_id', $keep->id)->sole()->getAttributes());
    }

    public function test_quick_merge_rechecks_new_family_link_and_source_mailbox_history_after_review(): void
    {
        $staff = $this->staff();
        $mom = User::factory()->create();
        $dad = User::factory()->create();
        $third = User::factory()->create();
        $attributes = ['name' => 'Fictional', 'surname' => 'Quick Duplicate', 'dateOfBirth' => '2014-03-02', 'gender' => 1,
            'email' => 'fictional-duplicate@example.test'];
        $keep = Player::factory()->create($attributes + ['userId' => $mom->id]);
        $remove = Player::factory()->create($attributes + ['userId' => $dad->id]);
        $registrationId = DB::table('registrations')->insertGetId(['created_at' => now(), 'updated_at' => now()]);
        DB::table('player_registrations')->insert(['registration_id' => $registrationId, 'player_id' => $keep->id, 'created_at' => now(), 'updated_at' => now()]);
        $pairs = [['first_id' => $keep->id, 'second_id' => $remove->id]];
        $service = app(PlayerDuplicateService::class);
        $review = $service->quickMergeBatchAnalysis($pairs);
        $third->players()->attach($keep);
        try {
            $service->mergeQuickBatch($pairs, $staff, $review['digest'], 'Reviewed exact duplicate identities');
            $this->fail('A stale quick merge added a third family account.');
        } catch (ValidationException $error) {
            $this->assertNotEmpty($error->errors());
        }
        $this->assertDatabaseHas('players', ['id' => $remove->id, 'userId' => $dad->id]);
        $this->assertDatabaseMissing('user_players', ['player_id' => $keep->id, 'user_id' => $dad->id]);
        $third->players()->detach($keep);
        $review = $service->quickMergeBatchAnalysis($pairs);
        $request = app(PlayerFamilyAccessService::class)->create($third, $remove, 'request');
        try {
            $service->mergeQuickBatch($pairs, $staff, $review['digest'], 'Reviewed exact duplicate identities');
            $this->fail('A quick merge orphaned pending mailbox proof.');
        } catch (ValidationException $error) {
            $this->assertNotEmpty($error->errors());
        }
        $this->assertDatabaseHas('players', ['id' => $remove->id]);
        $this->assertSame($remove->id, $request->fresh()->player_id);
        $analysis = $service->analyze($keep, $remove);
        $this->assertFalse($analysis['can_merge']);
        $this->assertStringContainsString('Family access', collect($analysis['blockers'])->pluck('message')->implode(' '));
        $this->assertDatabaseCount('player_merge_audits', 0);
    }
}
