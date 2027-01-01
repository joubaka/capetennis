<?php

namespace Tests\Feature;

use App\Models\{Player, User};
use App\Services\{PlayerFamilyAccessService, PlayerNumberRequirement, PlayerNumberService};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\{DB, Mail, Queue};
use Illuminate\Validation\ValidationException;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class PlayerNumberRequirementTest extends TestCase
{
    use RefreshDatabase;

    private function staff(): User
    {
        Role::findOrCreate('super-user', 'web');

        return User::factory()->create()->assignRole('super-user');
    }

    public function test_switch_is_optional_by_default_super_user_only_audited_reversible_and_stale_safe(): void
    {
        $staff = $this->staff();
        Role::findOrCreate('admin', 'web');
        $gate = app(PlayerNumberRequirement::class);
        $player = Player::factory()->create();
        $url = route('superadmin.player-numbers.requirement');
        $index = route('superadmin.player-numbers.index');
        $on = ['enabled' => '1', 'revision' => 'initial'];
        $this->assertFalse($gate->enabled());
        $gate->ensure($player->id);
        $this->actingAs(User::factory()->create()->assignRole('admin'))->post($url, $on)->assertForbidden();
        $this->actingAs($staff)->get($index)->assertOk()->assertSee('Require CT numbers now');
        Mail::fake();
        Queue::fake();
        $this->post($url, $on)->assertRedirect($index);
        $this->assertTrue($gate->enabled());
        $this->get($index)->assertOk()->assertSee('Review reminder emails');
        $this->post($url, $on)->assertSessionHasErrors('revision');
        $this->assertDatabaseCount('player_numbers', 0);
        $this->post($url, ['enabled' => 0, 'revision' => $gate->state()['revision']])->assertRedirect($index);
        $this->post($url, $on)->assertSessionHasErrors('revision');
        $this->assertFalse($gate->enabled());
        $this->assertSame(2, DB::table('activity_log')->where('description', 'CT number requirement changed')->where('causer_id', $staff->id)->count());
        Mail::assertNothingOutgoing();
        Queue::assertNothingPushed();
    }

    public function test_reminder_returns_to_correct_profile_after_login_and_still_checks_access(): void
    {
        $user = User::factory()->create();
        $player = Player::factory()->create();
        $url = route('my.tennis.player-number.show', $player);
        $this->get($url)->assertRedirect(route('login'));
        $this->post('/login', ['email' => $user->email, 'password' => 'password'])->assertRedirect($url);
        $this->get($url)->assertForbidden();
        $this->assertDatabaseCount('player_numbers', 0);
    }

    public function test_new_profile_goes_to_verification_without_granting_confirmation_authority(): void
    {
        $staff = $this->staff();
        app(PlayerNumberRequirement::class)->change($staff, true, 'initial');
        $owner = User::factory()->create();
        $result = $this->actingAs($owner)->post(route('player.profile.store'), [
            'name' => 'Test', 'surname' => 'Junior', 'dateOfBirth' => today()->subYears(10)->toDateString(),
            'gender' => '1', 'cellNr' => '0821234567',
        ]);
        $player = Player::sole();
        $url = route('my.tennis.player-number.show', $player);
        $result->assertRedirect($url);
        $this->get($url)->assertOk()->assertSee('Request verified player access')->assertDontSee('Confirm details and date of birth');
        $this->assertDatabaseCount('player_numbers', 0);
        $this->assertDatabaseCount('player_family_relationships', 0);
    }

    public function test_legacy_link_cannot_change_a_confirmed_date_even_after_deactivation(): void
    {
        $staff = $this->staff();
        $linked = User::factory()->create();
        $player = Player::factory()->create(['dateOfBirth' => '1991-07-15']);
        $linked->players()->attach($player);
        $gate = app(PlayerNumberRequirement::class);
        $gate->change($staff, true, 'initial');
        $numbers = app(PlayerNumberService::class);
        $this->assertNotNull($numbers->submit($player, $staff, $numbers->snapshot($player), staffReason: 'Confirmed by staff'));
        $url = route('player.profile.update', $player);
        $data = ['name' => $player->name, 'surname' => $player->surname, 'gender' => 'Female',
            'dateOfBirth' => '1991-07-16', 'cellNr' => '0821234567'];
        $this->actingAs($linked)->putJson($url, $data)->assertJsonValidationErrors('dateOfBirth');
        $gate->change($staff, false, $gate->state()['revision']);
        $this->putJson($url, $data)->assertJsonValidationErrors('dateOfBirth');
        $this->postJson(route('register.update.player.details'), $data + ['player_id' => $player->id])->assertUnprocessable();
        $data['dateOfBirth'] = '1991-07-15';
        $this->putJson($url, $data)->assertOk();
        $this->assertSame('1991-07-15', $player->fresh()->getRawOriginal('dateOfBirth'));
        $gate->change($staff, true, $gate->state()['revision']);
        $gate->ensure($player->id);
        $this->get(route('player.profile.edit', $player))->assertOk()->assertSee('Contact Cape Tennis')->assertDontSee('Request a date correction');
    }

    public function test_sponsor_gets_minimal_status_and_cannot_edit_or_issue_and_owner_can_still_declare(): void
    {
        $staff = $this->staff();
        $owner = User::factory()->create();
        $payer = User::factory()->create();
        $player = Player::factory()->create(['dateOfBirth' => '1990-04-13', 'userId' => $owner->id]);
        $owner->players()->attach($player);
        $other = Player::factory()->create();
        app(PlayerFamilyAccessService::class)->verify($staff, $player, $owner, 'self', 'Verified for test');
        $gate = app(PlayerNumberRequirement::class);
        $gate->change($staff, true, 'initial');
        $this->actingAs($staff)->get(route('superadmin.player-numbers.index', ['list' => 'access']))
            ->assertOk()->assertViewHas('needsAccess', 1)->assertViewHas('missing', 2)
            ->assertViewHas('profiles', fn ($profiles) => $profiles->pluck('id')->all() === [$other->id]);
        $data = ['player_id' => $player->id];
        $details = route('register.player.details');
        $update = route('register.update.player.details');
        $this->actingAs($payer)->postJson($details, $data)->assertOk()->assertJsonPath('ct_number_required', true)
            ->assertJsonPath('ct_confirmation_url', null)->assertJsonMissingPath('dateOfBirth')->assertJsonMissingPath('email');
        $this->postJson($update, $data + ['dateOfBirth' => '2001-01-01'])->assertUnprocessable();
        $this->postJson($update, $data + ['is_player_of_colour' => 1])->assertForbidden();
        $this->assertSame('1990-04-13', $player->fresh()->getRawOriginal('dateOfBirth'));
        $this->actingAs($owner)->postJson($details, $data)->assertJsonPath('ct_confirmation_url', route('my.tennis.player-number.show', $player));
        $this->postJson($update, $data + ['is_player_of_colour' => 1])->assertJsonValidationErrors('player_number');
        $numbers = app(PlayerNumberService::class);
        $number = $numbers->submit($player, $owner, $numbers->snapshot($player));
        $this->assertNotNull($number);
        $this->postJson($update, $data + ['is_player_of_colour' => 1])->assertOk();
        $this->assertTrue($player->fresh()->is_player_of_colour);
        $this->actingAs($payer)->postJson($details, $data)->assertJsonPath('ct_number_required', false)->assertDontSee($number);
        $gate->ensure($player->id);
        $this->assertSame([$other->id], $gate->missingIds([$player->id, $other->id, $other->id]));
        $this->expectException(ValidationException::class);
        $gate->ensureAll([$player->id, $other->id]);
    }
}
