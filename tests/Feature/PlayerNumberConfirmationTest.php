<?php

namespace Tests\Feature;

use App\Models\{Player, User};
use App\Services\{PlayerDuplicateService, PlayerFamilyAccessService, PlayerNumberService};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class PlayerNumberConfirmationTest extends TestCase
{
    use RefreshDatabase;

    private function staff(): User
    {
        Role::findOrCreate('super-user', 'web');

        return User::factory()->create()->assignRole('super-user');
    }

    public function test_verified_player_confirms_once_and_sponsors_cannot_see_or_issue_numbers(): void
    {
        $staff = $this->staff();
        $owner = User::factory()->create();
        $player = Player::factory()->create(['dateOfBirth' => '1979-05-12', 'userId' => $owner->id]);
        $numbers = app(PlayerNumberService::class);
        $route = route('my.tennis.player-number.store', $player);
        $form = ['action' => 'confirm', 'snapshot' => $numbers->snapshot($player)];
        $this->actingAs(User::factory()->create())->post($route, $form)->assertForbidden();
        $this->get(route('my.tennis.player-number.show', $player))->assertForbidden();
        $this->get(route('superadmin.player-numbers.index'))->assertForbidden();
        $this->actingAs($owner)->post($route, $form)->assertForbidden();

        app(PlayerFamilyAccessService::class)->verify($staff, $player, $owner, 'self', 'Identity checked by staff');
        $this->actingAs($owner)->get(route('my.tennis.player-number.show', $player))->assertOk()->assertSee('Confirm details');
        $this->post($route, $form)->assertRedirect(route('my.tennis.player-number.show', $player));
        $this->post($route, $form)->assertRedirect();
        $this->get(route('my.tennis.player-number.show', $player))->assertSee('CT-7911111');
        $this->assertDatabaseCount('player_numbers', 1);
        $this->assertDatabaseHas('player_number_sequences', ['prefix' => 79, 'next_sequence' => 11112]);

        $player->update(['dateOfBirth' => '1980-05-12']);
        $this->post($route, $form)->assertSessionHasErrors('snapshot');
        $this->assertSame('CT-7911111', $numbers->activeNumber($player));
    }

    public function test_two_verified_guardians_share_one_number_and_a_repeated_prefix_never_reuses_it(): void
    {
        $staff = $this->staff();
        $guardian = User::factory()->create();
        $secondGuardian = User::factory()->create();
        $birthDate = now()->subYears(12)->toDateString();
        $child = Player::factory()->create(['dateOfBirth' => $birthDate, 'userId' => $guardian->id]);
        $centuryApart = Player::factory()->create(['dateOfBirth' => now()->subYears(112)->toDateString()]);
        $family = app(PlayerFamilyAccessService::class);
        $numbers = app(PlayerNumberService::class);
        $family->verify($staff, $child, $guardian, 'guardian', 'Guardian identity independently checked');
        $family->verify($staff, $child, $secondGuardian, 'guardian', 'Second guardian identity independently checked');
        $prefix = substr($birthDate, 2, 2);

        $this->assertSame("CT-{$prefix}11111", $numbers->submit($child, $guardian, $numbers->snapshot($child)));
        $this->assertSame("CT-{$prefix}11111", $numbers->submit($child, $secondGuardian, $numbers->snapshot($child)));
        $this->assertSame("CT-{$prefix}11112", $numbers->submit(
            $centuryApart, $staff, $numbers->snapshot($centuryApart), staffReason: 'Identity independently checked',
        ));
        $this->assertDatabaseHas('player_numbers', ['player_id' => $centuryApart->id, 'birth_year' => now()->year - 112]);
        $this->assertDatabaseCount('player_numbers', 2);
    }

    public function test_only_current_distinct_review_clears_duplicate_and_correction_requires_staff(): void
    {
        $staff = $this->staff();
        $owner = User::factory()->create();
        $attributes = ['name' => 'Jamie', 'surname' => 'Botha', 'dateOfBirth' => '1980-01-02'];
        $first = Player::factory()->create($attributes + ['userId' => $owner->id]);
        $second = Player::factory()->create($attributes);
        $numbers = app(PlayerNumberService::class);
        $duplicates = app(PlayerDuplicateService::class);
        app(PlayerFamilyAccessService::class)->verify($staff, $first, $owner, 'self', 'Identity checked by staff');

        $this->assertNull($numbers->submit($first, $owner, $numbers->snapshot($first)));
        $this->assertDatabaseHas('player_number_reviews', ['player_id' => $first->id, 'reason' => 'duplicate']);
        $decisionUrl = route('superadmin.player-duplicates.decision', [$first, $second]);
        $form = ['decision' => 'not_duplicate', 'reason' => 'Separate people confirmed',
            'number_snapshot' => $duplicates->numberReviewSnapshot($first, $second)];
        $second->update(['dateOfBirth' => '1980-01-03']);
        $this->actingAs($staff)->post($decisionUrl, $form)->assertSessionHasErrors('decision');
        $this->assertNull($numbers->submit($first, $owner, $numbers->snapshot($first)));
        $form['number_snapshot'] = $duplicates->numberReviewSnapshot($first, $second);
        $this->post($decisionUrl, $form)->assertRedirect(route('superadmin.player-duplicates.index'));
        $second->update(['dateOfBirth' => '1980-01-04']);
        $this->assertNull($numbers->submit($first, $owner, $numbers->snapshot($first)));
        $form['number_snapshot'] = $duplicates->numberReviewSnapshot($first, $second);
        $this->post($decisionUrl, $form)->assertRedirect(route('superadmin.player-duplicates.index'));

        $this->assertNull($numbers->submit($first, $owner, $numbers->snapshot($first), correction: true));
        $this->assertNull($numbers->submit($first, $owner, $numbers->snapshot($first)));
        $this->get(route('superadmin.player-numbers.index', ['player' => $first->id]))->assertOk()->assertSee('Correction requested');
        $this->post(route('superadmin.player-numbers.confirm', $first), [
            'reason' => 'Correct details independently checked', 'snapshot' => $numbers->snapshot($first),
        ])->assertRedirect();
        $this->assertSame('CT-8011111', $numbers->activeNumber($first));
        $this->assertDatabaseCount('player_number_reviews', 0);
    }

    public function test_staff_can_replace_a_ct_number_after_a_birth_year_correction_and_the_old_number_is_retired(): void
    {
        $staff = $this->staff();
        $player = Player::factory()->create(['dateOfBirth' => '1979-05-12']);
        $numbers = app(PlayerNumberService::class);
        $oldNumber = $numbers->submit($player, $staff, $numbers->snapshot($player), staffReason: 'Identity independently checked');
        $review = route('superadmin.player-numbers.index', ['player' => $player->id]);
        $replace = route('superadmin.player-numbers.replace', $player);

        $player->update(['dateOfBirth' => '1979-06-12']);
        $this->assertNull($numbers->replacementSnapshot($player, $oldNumber));
        $this->actingAs($staff)->get($review)->assertOk()->assertDontSee('Replace CT number');
        $this->post($replace, ['replacement_snapshot' => str_repeat('a', 64), 'replacement_reason' => 'Corrected date of birth'])
            ->assertSessionHasErrors('replacement_snapshot');

        $player->update(['dateOfBirth' => '1980-06-12']);
        $form = [
            'replacement_snapshot' => $numbers->replacementSnapshot($player, $oldNumber),
            'replacement_reason' => 'Verified the corrected birth year',
        ];
        $this->actingAs(User::factory()->create())->post($replace, $form)->assertForbidden();
        $this->actingAs($staff)->get($review)->assertOk()->assertSee('Replace CT number')->assertSee('Leave out government ID and identity document numbers.');
        $this->post($replace, array_diff_key($form, ['replacement_reason' => true]))->assertSessionHasErrors('replacement_reason');
        $player->update(['dateOfBirth' => '1980-06-13']);
        $this->post($replace, $form)->assertSessionHasErrors('replacement_snapshot');
        $form['replacement_snapshot'] = $numbers->replacementSnapshot($player, $oldNumber);

        $this->post($replace, $form)->assertRedirect($review);
        $this->assertSame('CT-8011111', $numbers->activeNumber($player));
        $this->assertTrue($numbers->findByNumber($oldNumber)->is($player));
        $this->assertDatabaseHas('player_numbers', ['number' => $oldNumber, 'active_player_id' => null, 'player_id' => $player->id]);
        $audit = DB::table('audit_events')->where('action', 'player.ct-number-replaced')->sole();
        $this->assertSame($staff->id, (int) $audit->actor_id);
        $this->assertSame($form['replacement_reason'], $audit->reason);
        $this->assertSame(['ct_number' => $oldNumber], json_decode($audit->before, true));
        $this->assertSame(['ct_number' => 'CT-8011111'], json_decode($audit->after, true));
        $this->post($replace, $form)->assertSessionHasErrors('replacement_snapshot');
        $this->assertDatabaseCount('player_numbers', 2);
        $this->assertDatabaseHas('player_number_sequences', ['prefix' => 80, 'next_sequence' => 11112]);
    }

    public function test_replacement_blocks_unresolved_duplicates_and_exhaustion_keeps_the_current_number_active(): void
    {
        $staff = $this->staff();
        $player = Player::factory()->create(['dateOfBirth' => '1979-05-12']);
        $numbers = app(PlayerNumberService::class);
        $oldNumber = $numbers->submit($player, $staff, $numbers->snapshot($player), staffReason: 'Identity independently checked');
        $player->update(['dateOfBirth' => '1980-05-12']);
        $duplicate = Player::factory()->create([
            'name' => $player->name, 'surname' => $player->surname, 'dateOfBirth' => $player->dateOfBirth,
        ]);
        $replace = route('superadmin.player-numbers.replace', $player);
        $form = [
            'replacement_snapshot' => $numbers->replacementSnapshot($player, $oldNumber),
            'replacement_reason' => 'Verified the corrected birth year',
        ];
        $this->actingAs($staff)->post($replace, $form)->assertSessionHasErrors('number');
        $duplicate->delete();

        DB::table('player_number_sequences')->insert(['prefix' => 80, 'next_sequence' => 100000]);
        $this->post($replace, $form)->assertSessionHasErrors('number');
        $this->assertSame($oldNumber, $numbers->activeNumber($player));
        $this->assertDatabaseCount('player_numbers', 1);
        $this->assertDatabaseMissing('audit_events', ['action' => 'player.ct-number-replaced']);

        DB::table('player_number_sequences')->where('prefix', 80)->update(['next_sequence' => 11111]);
        config(['audit.enabled' => false]);
        $this->post($replace, $form)->assertSessionHasErrors('number');
        $this->assertSame($oldNumber, $numbers->activeNumber($player));
        $this->assertDatabaseCount('player_numbers', 1);
        $this->assertDatabaseHas('player_number_sequences', ['prefix' => 80, 'next_sequence' => 11111]);
    }

    public function test_the_last_number_is_reserved_and_aliases_resolve_after_merge(): void
    {
        $staff = $this->staff();
        $keep = Player::factory()->create(['dateOfBirth' => '1979-05-12']);
        $remove = Player::factory()->create(['dateOfBirth' => '1979-05-12']);
        $third = Player::factory()->create(['dateOfBirth' => '1979-05-12']);
        $numbers = app(PlayerNumberService::class);
        DB::table('player_number_sequences')->insert(['prefix' => 79, 'next_sequence' => 99998]);
        $this->assertSame('CT-7999998', $numbers->submit($keep, $staff, $numbers->snapshot($keep), staffReason: 'Identity independently checked'));
        $this->assertSame('CT-7999999', $numbers->submit($remove, $staff, $numbers->snapshot($remove), staffReason: 'Identity independently checked'));
        $this->assertNull($numbers->submit($third, $staff, $numbers->snapshot($third), staffReason: 'Identity independently checked'));
        $this->assertDatabaseHas('player_number_reviews', ['player_id' => $third->id, 'reason' => 'exhausted']);

        $remove->update(['name' => $keep->name, 'surname' => $keep->surname]);
        $duplicates = app(PlayerDuplicateService::class);
        $analysis = $duplicates->analyze($keep, $remove);
        $duplicates->merge($keep, $remove, $staff, [], $analysis['digest'], 'Same player confirmed');
        $this->assertTrue($numbers->findByNumber('CT-7999999')->is($keep));
        $this->assertSame('CT-7999998', $numbers->activeNumber($keep));
        $this->assertDatabaseCount('player_numbers', 2);
    }
}
