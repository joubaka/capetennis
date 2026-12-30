<?php

namespace Tests\Feature;

use App\Models\Player;
use App\Models\PlayerFamilyRelationship;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PlayerAchievementGalleryTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware([\App\Http\Middleware\EnsureAgreementAccepted::class, \App\Http\Middleware\EnsurePlayerProfileUpdated::class]);
    }

    public function test_free_player_card_is_private_and_requires_a_current_link(): void
    {
        $owner = User::factory()->create();
        $family = User::factory()->create();
        $player = Player::factory()->create(['userId' => $owner->id, 'name' => 'Alex', 'surname' => 'Example', 'email' => 'secret-contact@example.test']);
        $url = route('my.tennis.achievements', $player);
        $this->get($url)->assertRedirect();
        $this->actingAs($family)->get($url)->assertForbidden();
        $family->players()->attach($player);
        $page = $this->get($url.'?title=Forged&name=Injected')->assertOk()->assertSee('Cape Tennis player')
            ->assertSee('Alex Example')->assertDontSee('secret-contact@example.test')
            ->assertDontSee('Forged')->assertDontSee('Injected')->assertSee('Share image')
            ->assertSee('Download PNG')->assertHeader('X-Robots-Tag', 'noindex, nofollow');
        $this->assertTrue($page->headers->hasCacheControlDirective('no-store'));
        $page->assertSee('100 career singles wins, locked')->assertDontSee('career singles wins, earned');
        $family->players()->detach($player);
        $this->get($url)->assertForbidden();
        $this->actingAs($owner)->get($url)->assertOk();
    }

    public function test_earned_milestones_have_one_tap_choices_and_keep_names_hidden_by_default(): void
    {
        $this->actingAs(User::factory()->create());
        $player = Player::factory()->create(['userId' => auth()->id(), 'name' => 'Alex', 'surname' => 'Example']);
        $cards = array_map(fn ($target) => [
            'milestone' => $target, 'title' => "$target career singles wins",
            'date' => null, 'detail' => 'Verified Cape Tennis results',
        ], [100, 50, 25, 10]);
        $gallery = $this->view('frontend.my-tennis.achievements', compact('player', 'cards'));
        $gallery->assertSeeInOrder(['100 career singles wins', '50 career singles wins', '25 career singles wins', '10 career singles wins'])
            ->assertSee('100 career singles wins, earned')->assertDontSee('career singles wins, locked')
            ->assertSee('id="card-name-0" value="" checked', false);
        if (getenv('CT_CARD_QA') === '1') {
            file_put_contents(storage_path('framework/testing/achievement-gallery.html'), (string) $gallery);
        }
    }

    public function test_technical_preview_does_not_grant_sharing_access(): void
    {
        $user = User::factory()->create();
        $player = Player::factory()->create();
        $user->players()->attach($player);
        PlayerFamilyRelationship::create(['user_id' => $user->id, 'player_id' => $player->id, 'kind' => 'staff_preview',
            'verified_by' => $user->id, 'basis' => 'staff']);
        $this->actingAs($user)->get(route('my.tennis.achievements', $player))->assertForbidden();
    }
}
