<?php

namespace Tests\Feature;

use App\Models\Player;
use App\Models\User;
use App\Services\PlayerNumberRequirement;
use App\Services\PlayerNumberService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

class PlayerNumberMissingBirthDateTest extends TestCase
{
    use RefreshDatabase;

    private function fixture(string $role = 'guardian'): array
    {
        Mail::fake();
        Notification::fake();
        $actor = User::factory()->create(['password' => bcrypt('fixture-password')]);
        $player = Player::factory()->create([
            'userId' => $actor->id, 'email' => $actor->email, 'dateOfBirth' => null,
        ]);
        $actor->players()->attach($player->id);
        config(['player_numbers.missing_birth_date_ids' => [$player->id]]);
        $this->actingAs($actor);
        $date = now()->subYears($role === 'guardian' ? 12 : 30)->toDateString();

        return [$actor, $player, route('my.tennis.player-number.store', $player), [
            'action' => 'verify', 'relationship' => $role, 'declaration' => '1',
            'snapshot' => app(PlayerNumberService::class)->snapshot($player),
            'birth_date' => $date, 'birth_date_confirmation' => $date, 'password' => 'fixture-password',
        ]];
    }

    public function test_reviewed_self_and_guardian_complete_once_without_granting_access_or_sending_mail(): void
    {
        foreach (['self', 'guardian'] as $role) {
            [$actor, $player, $url, $form] = $this->fixture($role);
            $show = route('my.tennis.player-number.show', $player);
            $this->get($show)->assertOk()->assertSee('name="birth_date_confirmation"', false)
                ->assertSee('name="password"', false);
            $this->post($url, $form)->assertSessionHasNoErrors()->assertRedirect($show);
            $player->refresh();
            $this->assertSame($form['birth_date'], $player->dateOfBirth);
            $this->assertNotNull($player->identity_email_dob_hash);
            $number = app(PlayerNumberService::class)->activeNumber($player);
            $this->assertNotNull($number);
            $this->get($show)->assertSee($number)->assertDontSee('name="birth_date_confirmation"', false);
            $this->post($url, $form)->assertForbidden();
            $this->assertSame($number, app(PlayerNumberService::class)->activeNumber($player));
            Mail::assertNothingOutgoing();
            Notification::assertNothingSent();
        }
        $this->assertDatabaseCount('player_numbers', 2);
        $this->assertDatabaseCount('user_players', 2);
        $this->assertDatabaseCount('player_family_relationships', 0);
        $this->assertSame(2, DB::table('audit_events')->where('action', 'player-number.relationship-declared')->count());
        $this->assertFalse(app(PlayerNumberRequirement::class)->enabled());
    }

    public function test_even_verified_accounts_need_password_matching_dates_and_a_valid_declaration(): void
    {
        [, $player, $url, $form] = $this->fixture();
        foreach ([
            ['password' => 'wrong'], ['birth_date_confirmation' => '1999-12-10'],
            ['birth_date' => '2035-02-30', 'birth_date_confirmation' => '2035-02-30'],
            ['declaration' => '0'],
        ] as $override) {
            $this->post($url, $override + $form)->assertSessionHasErrors();
        }
        $this->post($url, ['birth_date' => '1980-01-01', 'birth_date_confirmation' => '1980-01-01'] + $form)->assertForbidden();
        $this->assertNull($player->fresh()->dateOfBirth);
        $this->assertDatabaseCount('player_numbers', 0);
    }

    public function test_unreviewed_or_changed_links_cannot_complete_a_missing_date(): void
    {
        [$actor, $player, $url, $form] = $this->fixture();
        config(['player_numbers.missing_birth_date_ids' => []]);
        $this->get(route('my.tennis.player-number.show', $player))->assertDontSee('name="birth_date_confirmation"', false);
        $this->post($url, $form)->assertForbidden();
        config(['player_numbers.missing_birth_date_ids' => [$player->id]]);
        $other = User::factory()->create();
        $this->actingAs($other)->post($url, $form)->assertForbidden();
        $this->actingAs($actor);
        $other->players()->attach($player->id);
        $this->post($url, $form)->assertForbidden();
        $other->players()->detach($player->id);
        $player->update(['email' => $other->email]);
        $this->post($url, $form)->assertForbidden();
        $actor->players()->detach($player->id);
        $player->update(['email' => $actor->email]);
        $this->post($url, $form)->assertForbidden();
        $this->assertNull($player->fresh()->dateOfBirth);
        $this->assertDatabaseCount('player_numbers', 0);
    }

    public function test_profile_edit_cannot_bypass_password_or_overwrite_existing_date(): void
    {
        [, $player, $url, $form] = $this->fixture();
        $player->update(['dateOfBirth' => $form['birth_date']]);
        $this->post($url, $form)->assertSessionHasErrors('snapshot');
        $form['snapshot'] = app(PlayerNumberService::class)->snapshot($player);
        $this->post($url, ['password' => 'wrong'] + $form)->assertSessionHasErrors('password');
        $this->post($url, ['birth_date' => '2016-03-10', 'birth_date_confirmation' => '2016-03-10'] + $form)
            ->assertSessionHasErrors('birth_date');
        $this->assertSame($form['birth_date'], $player->fresh()->dateOfBirth);
        $this->assertDatabaseCount('player_numbers', 0);
    }

    public function test_duplicate_discovered_from_new_date_rolls_back_profile_and_issuance(): void
    {
        [, $player, $url, $form] = $this->fixture();
        Player::factory()->create(['email' => $player->email, 'dateOfBirth' => $form['birth_date']]);
        $this->post($url, $form)->assertSessionHasErrors();
        $this->assertNull($player->fresh()->dateOfBirth);
        $this->assertNull($player->identity_email_dob_hash);
        $this->assertDatabaseCount('player_numbers', 0);
        $this->assertDatabaseCount('player_number_reviews', 0);
    }
}
