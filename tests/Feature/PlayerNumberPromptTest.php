<?php

namespace Tests\Feature;

use App\Models\{Player, PlayerFamilyRelationship, User};
use App\Services\{PlayerFamilyAccessService, PlayerNumberRequirement, PlayerNumberService};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class PlayerNumberPromptTest extends TestCase
{
    use RefreshDatabase;

    public function test_prompt_follows_activation_relationship_and_birth_date_confirmation(): void
    {
        Role::findOrCreate('super-user', 'web');
        $staff = User::factory()->create()->assignRole('super-user');
        $guardian = User::factory()->create();
        $player = Player::factory()->create(['dateOfBirth' => now()->subYears(11)->toDateString()]);
        app(PlayerFamilyAccessService::class)->verify($staff, $player, $guardian, 'guardian', 'Verified guardian for test');
        $this->actingAs($guardian);
        $this->view('frontend.partials.ct-number-prompt')->assertDontSee('Get CT number');
        app(PlayerNumberRequirement::class)->change($staff, true, 'initial');
        $url = route('my.tennis.player-number.show', ['player' => $player, 'registration' => 1]);
        $this->view('frontend.partials.ct-number-prompt', ['numberRegistration' => true])
            ->assertSee($url)->assertDontSee($player->dateOfBirth);
        $this->get($url)->assertOk()->assertSee('Confirm details and date of birth')->assertSee($player->dateOfBirth);
        $this->post(route('my.tennis.player-number.store', $player), [
            'registration' => 1, 'return_url' => 'https://example.invalid', 'action' => 'confirm',
            'snapshot' => app(PlayerNumberService::class)->snapshot($player),
        ])->assertRedirect($url);
        $this->get($url)->assertSee('Return to your registration tab');
        $this->view('frontend.partials.ct-number-prompt')->assertDontSee('Get CT number');
    }

    public function test_sponsor_and_staff_preview_never_get_a_profile_confirmation_link(): void
    {
        Role::findOrCreate('super-user', 'web');
        $staff = User::factory()->create()->assignRole('super-user');
        app(PlayerNumberRequirement::class)->change($staff, true, 'initial');
        $player = Player::factory()->create(['userId' => $staff->id]);
        PlayerFamilyRelationship::create([
            'player_id' => $player->id, 'user_id' => $staff->id, 'kind' => 'staff_preview',
            'verified_by' => $staff->id, 'basis' => 'staff_review',
        ]);
        foreach ([$staff, User::factory()->create()] as $viewer) {
            $this->actingAs($viewer);
            $this->view('frontend.partials.ct-number-prompt', ['numberPlayerId' => $player->id, 'numberRegistration' => true])
                ->assertSee('ask the player or verified guardian')->assertDontSee('Get CT number')
                ->assertDontSee($player->full_name)->assertDontSee('/number');
        }
    }
}
