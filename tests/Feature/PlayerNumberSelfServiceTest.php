<?php

namespace Tests\Feature;

use App\Models\{Player, PlayerFamilyRelationship, User};
use App\Services\{PlayerFamilyAccessService, PlayerNumberRequirement, PlayerNumberService};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\{Mail, Notification};
use Tests\TestCase;

class PlayerNumberSelfServiceTest extends TestCase
{
    use RefreshDatabase;

    private function form(Player $player, string $relationship = 'self'): array
    {
        return [
            'action' => 'verify',
            'snapshot' => app(PlayerNumberService::class)->snapshot($player),
            'relationship' => $relationship,
            'birth_date' => $player->dateOfBirth,
            'declaration' => '1',
        ];
    }

    public function test_legacy_self_and_linked_guardian_can_issue_without_mail_or_sharing_authority(): void
    {
        Mail::fake();
        Notification::fake();
        $actor = User::factory()->create();
        $adult = Player::factory()->create(['userId' => $actor->id, 'dateOfBirth' => '1980-06-14']);
        $child = Player::factory()->create(['dateOfBirth' => now()->subYears(12)->toDateString()]);
        $actor->players()->attach($child->id);
        $this->actingAs($actor);
        foreach (['self' => $adult, 'guardian' => $child] as $kind => $player) {
            $show = route('my.tennis.player-number.show', $player);
            $this->get($show)->assertOk()->assertSee('name="birth_date"', false)->assertDontSee($player->dateOfBirth);
            $this->post(route('my.tennis.player-number.store', $player), $this->form($player, $kind))
                ->assertSessionHasNoErrors()->assertRedirect($show);
            $number = app(PlayerNumberService::class)->activeNumber($player);
            $this->assertNotNull($number);
            $this->post(route('my.tennis.player-number.store', $player), $this->form($player, $kind))
                ->assertSessionHasNoErrors()->assertRedirect($show);
            $this->get($show)->assertOk()->assertSee($number)->assertSee('Need a date correction?');
            $this->assertFalse(app(PlayerFamilyAccessService::class)->canShare($actor, $player));
        }
        $this->assertDatabaseCount('player_numbers', 2);
        $this->assertSame(2, \Illuminate\Support\Facades\DB::table('audit_events')
            ->where('action', 'player-number.relationship-declared')->count());
        $this->assertDatabaseCount('player_family_relationships', 0);
        $this->assertFalse(app(PlayerNumberRequirement::class)->enabled());
        Mail::assertNothingOutgoing();
        Notification::assertNothingSent();
    }

    public function test_birth_date_declaration_role_and_snapshot_are_checked_before_issuance(): void
    {
        $actor = User::factory()->create();
        $player = Player::factory()->create(['userId' => $actor->id, 'dateOfBirth' => '1980-06-14']);
        $url = route('my.tennis.player-number.store', $player);
        $form = $this->form($player);
        $this->actingAs($actor);
        $this->post($url, ['relationship' => 'guardian'] + $form)->assertForbidden();
        foreach (['birth_date' => '1980-06-15', 'declaration' => '0'] as $key => $value) {
            $this->post($url, [$key => $value] + $form)->assertSessionHasErrors();
        }
        $player->update(['surname' => 'Changed']);
        $this->post($url, $form)->assertSessionHasErrors('snapshot');
        $this->assertSame('1980-06-14', $player->fresh()->dateOfBirth);
        $this->assertDatabaseCount('player_numbers', 0);
        $this->assertDatabaseCount('player_family_relationships', 0);
    }

    public function test_an_unverified_mailbox_requires_current_password_without_verifying_the_email(): void
    {
        Mail::fake();
        Notification::fake();
        $actor = User::factory()->unverified()->create(['password' => bcrypt('test-local-pass')]);
        $player = Player::factory()->create(['userId' => $actor->id, 'dateOfBirth' => '1980-06-14']);
        $url = route('my.tennis.player-number.store', $player);
        $form = $this->form($player);
        $this->actingAs($actor)->post($url, $form)->assertSessionHasErrors('password');
        $this->post($url, $form + ['password' => 'wrong'])->assertSessionHasErrors('password');
        $this->assertDatabaseCount('player_numbers', 0);
        $this->post($url, $form + ['password' => 'test-local-pass'])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertDatabaseCount('player_numbers', 1);
        $this->assertNull($actor->fresh()->email_verified_at);
        Mail::assertNothingOutgoing();
        Notification::assertNothingSent();
    }

    public function test_existing_link_is_required_and_restricted_links_cannot_upgrade(): void
    {
        $actor = User::factory()->create();
        $player = Player::factory()->create(['userId' => $actor->id, 'dateOfBirth' => '1980-06-14']);
        $url = route('my.tennis.player-number.store', $player);
        $form = $this->form($player);
        $this->actingAs(User::factory()->create())->post($url, $form)->assertForbidden();
        $this->actingAs($actor);
        $relationship = PlayerFamilyRelationship::create([
            'player_id' => $player->id, 'user_id' => $actor->id, 'kind' => 'staff_preview',
            'verified_by' => $actor->id, 'basis' => 'staff_review',
        ]);
        $this->post($url, $form)->assertForbidden();
        $relationship->update(['kind' => 'family']);
        $this->post($url, $form)->assertForbidden();
        $relationship->update(['kind' => 'self', 'revoked_at' => now()]);
        $this->post($url, $form)->assertForbidden();
        $this->assertDatabaseCount('player_numbers', 0);
    }

    public function test_missing_audit_prevents_issuance(): void
    {
        $actor = User::factory()->create();
        $player = Player::factory()->create(['userId' => $actor->id, 'dateOfBirth' => '1980-06-14']);
        config(['audit.enabled' => false]);
        try {
            app(PlayerNumberService::class)->submit($player, $actor, $this->form($player)['snapshot'],
                declaration: $this->form($player));
            $this->fail('Expected the declaration to fail closed.');
        } catch (\RuntimeException $exception) {
            $this->assertStringContainsString('Unable to record', $exception->getMessage());
        }
        $this->assertDatabaseCount('player_numbers', 0);
    }

    public function test_a_matching_profile_still_requires_duplicate_review(): void
    {
        $actor = User::factory()->create();
        $identity = ['name' => 'Alex', 'surname' => 'Botha', 'dateOfBirth' => '1980-06-14'];
        $player = Player::factory()->create($identity + ['userId' => $actor->id]);
        Player::factory()->create($identity);
        $this->actingAs($actor)->post(route('my.tennis.player-number.store', $player), $this->form($player))
            ->assertRedirect();
        $this->assertDatabaseHas('player_number_reviews', ['player_id' => $player->id, 'reason' => 'duplicate']);
        $this->assertDatabaseCount('player_numbers', 0);
        $this->assertDatabaseCount('player_family_relationships', 0);
    }
}
