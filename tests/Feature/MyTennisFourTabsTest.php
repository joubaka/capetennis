<?php

namespace Tests\Feature;

use App\Models\{Player, PlayerPlusAccessOverride, User};
use App\Services\Performance\{PlayerRatingHistoryService, PlayerMatchProgress};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Tests\TestCase;

class MyTennisFourTabsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware([\App\Http\Middleware\EnsureAgreementAccepted::class, \App\Http\Middleware\EnsurePlayerProfileUpdated::class]);
        $this->mock(PlayerRatingHistoryService::class)->shouldReceive('forPlayer')->andReturn(['series' => [], 'reason' => 'Saved results are pending.']);
        app(PlayerRatingHistoryService::class)->shouldReceive('recordSource')->andReturn(['reason' => 'Saved results are pending.']);
        $this->mock(PlayerMatchProgress::class)->shouldReceive('forPlayer')->andReturn(['rows' => [], 'reason' => 'Saved match progress is pending.']);
    }

    private function export(string $name, $response): void
    {
        if (getenv('CT_FOUR_TABS_QA_HTML') !== '1') return;
        $directory = storage_path('framework/testing/four-tabs-qa');
        File::ensureDirectoryExists($directory);
        file_put_contents($directory.'/'.$name.'.html', $response->getContent());
    }

    private function assertFourTabs($response): void
    {
        $response->assertSee('data-template="vertical-menu-', false);
        $dom = new \DOMDocument;
        @$dom->loadHTML($response->getContent());
        $xpath = new \DOMXPath($dom);
        $links = $xpath->query('//*[@id="my-tennis-tabs"]/a');
        $this->assertCount(4, $links);
        $labels = [];
        foreach ($links as $link) $labels[] = trim($xpath->query('./span[1]', $link)->item(0)->textContent);
        $this->assertSame(['Overview', 'Matches', 'Rating', 'Tournaments'], $labels);
    }

    private function publishedMatch(Player $player): void
    {
        $event = \App\Models\Event::factory()->create(['name' => 'Example Coastal Schools Championship with a Long Tournament Name', 'published' => true, 'end_date' => now()->addDays(3)->toDateString()]);
        $category = \App\Models\CategoryEvent::factory()->create(['event_id' => $event->id]);
        $draw = \App\Models\Draw::factory()->create(['event_id' => $event->id, 'category_event_id' => $category->id, 'published' => true, 'oop_published' => true]);
        $registrations = \App\Models\Registration::factory()->count(2)->create();
        foreach ([$player, Player::factory()->create(['name' => 'Example Long Opponent', 'surname' => 'van der Westhuizen'])] as $side => $entrant) {
            $registrations[$side]->players()->attach($entrant);
            \App\Models\CategoryEventRegistration::factory()->create(['registration_id' => $registrations[$side]->id, 'category_event_id' => $category->id, 'payment_status_id' => 1, 'status' => 'confirmed', 'withdrawn_at' => null]);
        }
        $fixture = \App\Models\Fixture::factory()->create(['draw_id' => $draw->id, 'registration1_id' => $registrations[0]->id, 'registration2_id' => $registrations[1]->id, 'scheduled' => 1]);
        $venue = \App\Models\Venue::forceCreate(['name' => 'Example Tennis Centre with a Longer Venue Name']);
        \App\Models\OrderOfPlay::create(['draw_id' => $draw->id, 'fixture_id' => $fixture->id, 'venue_id' => $venue->id, 'time' => now()->addDay(), 'court' => '1']);
        app(\App\Services\Scheduling\SchedulePublicationService::class)->publish($event, ['draw_id' => $draw->id]);
    }

    public function test_members_share_four_tabs_and_retain_detailed_destinations_and_fragments(): void
    {
        $user = User::factory()->create();
        $player = Player::factory()->create(['userId' => $user->id, 'name' => 'Example', 'surname' => 'Player', 'email' => 'player@example.test']);
        $this->publishedMatch($player);
        PlayerPlusAccessOverride::create(['player_id' => $player->id, 'mode' => 'grant', 'starts_at' => now()->subDay(), 'ends_at' => now()->addYear()]);
        $this->actingAs($user);
        $urls = [
            'member-overview' => route('my.tennis', ['player' => $player]),
            'member-matches' => route('my.tennis', ['player' => $player, 'tab' => 'matches']),
            'member-results' => route('my.tennis.record', $player),
            'member-opponents' => route('my.tennis.record', ['player' => $player, 'section' => 'opponents']),
            'member-rating' => route('my.tennis', ['player' => $player, 'tab' => 'rating']),
            'member-tournaments' => route('my.tennis.pathway', $player),
            'member-profile' => route('my.tennis', ['player' => $player, 'tab' => 'profile']),
        ];
        foreach ($urls as $name => $url) {
            $response = $this->get($url)->assertOk()->assertHeader('Cache-Control', 'no-store, private');
            $this->assertFourTabs($response);
            $this->export($name, $response);
            if ($name === 'member-profile') $response->assertSee('Date of birth')->assertSee('data-teamsheet-profile-link', false)->assertDontSee('CTR before &amp; after each match', false);
            if ($name === 'member-overview') $response->assertSee('Next match')->assertDontSee('my-tennis-profile-details')->assertDontSee('profile-match-progress-heading');
            if ($name === 'member-matches') $response->assertSee('Upcoming matches')->assertSee('Entries')->assertSee('Match reminders');
            if (in_array($name, ['member-matches', 'member-results', 'member-opponents'])) $response->assertSee('aria-label="Match views"', false);
        }
        $this->get($urls['member-matches'], ['X-My-Tennis-Navigation' => '1', 'X-Requested-With' => 'XMLHttpRequest'])
            ->assertOk()->assertDontSee('<!DOCTYPE', false)->assertSee('data-my-tennis-workspace', false);
        $this->get(route('my.tennis', ['player' => $player, 'tab' => 'activity']))->assertOk()->assertViewHas('workspaceTab', 'matches')->assertSee('Entries');
        $this->get(route('my.tennis', ['player' => $player, 'entries_page' => 1]))->assertOk()->assertViewHas('workspaceTab', 'matches');
        $this->get(route('my.tennis', ['player' => $player, 'tab' => 'overview', 'entries_page' => 2, 'matches_page' => 2]))
            ->assertOk()->assertViewHas('nextMatch', fn ($match) => $match !== null)
            ->assertViewHas('entries', fn ($entries) => $entries->currentPage() === 1);
        $this->get(route('my.tennis', ['player' => $player, 'tab' => 'tournaments']))->assertOk()->assertViewIs('frontend.my-tennis.pathway-page');
        $this->assertDatabaseCount('player_plus_orders', 0);
    }

    public function test_standard_players_keep_matches_and_entries_but_private_views_stay_locked(): void
    {
        $user = User::factory()->create();
        $player = Player::factory()->create(['userId' => $user->id, 'name' => 'Standard', 'surname' => 'Player']);
        $this->publishedMatch($player);
        $this->actingAs($user);
        $this->mock(PlayerRatingHistoryService::class)->shouldNotReceive('forPlayer', 'recordSource');
        foreach (['overview', 'matches'] as $tab) {
            $response = $this->get(route('my.tennis', ['player' => $player, 'tab' => $tab]))->assertOk();
            $this->assertFourTabs($response);
            $response->assertDontSee('data-rating-url', false)->assertDontSee('player@example.test');
            $this->export('non-plus-'.$tab, $response);
        }
        $this->get(route('my.tennis', ['player' => $player, 'tab' => 'matches']))->assertOk()->assertSee('Upcoming matches')->assertSee('Entries');
        foreach (['my.tennis.record', 'my.tennis.rating', 'my.tennis.pathway'] as $route) $this->get(route($route, $player))->assertForbidden();
        $this->get(route('my.tennis', ['player' => $player, 'tab' => 'tournaments']))->assertOk()->assertViewIs('frontend.my-tennis.feature-preview-page');
        $foreign = Player::factory()->create(['name' => 'Private', 'surname' => 'Foreign', 'email' => 'private@example.test']);
        $this->get(route('my.tennis', ['player' => $foreign, 'tab' => 'matches']))->assertOk()->assertDontSee('private@example.test')->assertDontSee('Private Foreign');
    }
}
