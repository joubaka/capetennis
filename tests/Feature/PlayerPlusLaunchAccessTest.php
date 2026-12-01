<?php

namespace Tests\Feature;

use App\Models\{Player, PlayerPlusAccessOverride, PlayerPlusOrder, SiteSetting, User};
use App\Services\Performance\{PlayerAbilitySnapshotStore, PlayerPlusDerivedCommandRunner, PlayerRatingAccess, PlayerRatingHistoryService};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\{Bus, Mail};
use Tests\TestCase;

/** Ordinary accounts only: no Super User bypass and no payment-provider interaction. */
class PlayerPlusLaunchAccessTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->freezeTime();
        $this->withoutMiddleware([\App\Http\Middleware\EnsureAgreementAccepted::class, \App\Http\Middleware\EnsurePlayerProfileUpdated::class]);
        Mail::fake(); Bus::fake();
        $this->mock(PlayerPlusDerivedCommandRunner::class)->shouldNotReceive('run');
        $this->mock(\App\Services\Performance\PlayerMatchProgressCalculator::class)->shouldNotReceive('latest', 'pair');
        $this->mock(\App\Services\Performance\PlayerMatchInfluenceCalculator::class)->shouldNotReceive('calculate');
        $this->mock(\App\Services\Performance\PlayerSharedAbilityService::class)->shouldNotReceive('calculateSnapshot', 'historySnapshot', 'validationSnapshot');
        $this->mock(PlayerAbilitySnapshotStore::class)->shouldReceive('current')->andReturn(['reason' => 'Saved ratings are awaiting update.']);
        $this->mock(\App\Services\Performance\PlayerRatingHistoryStore::class)->shouldReceive('read', 'readForPlayer')->andReturn(null);
        $this->mock(\App\Services\Performance\PlayerMatchProgressStore::class)->shouldReceive('read')->andReturn(null);
        $this->mock(\App\Services\Performance\PlayerEventRatingHistoryStore::class)->shouldReceive('read')->andReturn(null);
        $refresh = $this->mock(\App\Services\Performance\PlayerEventRatingHistoryRefresh::class);
        $refresh->shouldReceive('status')->andReturn(['state' => 'idle', 'message' => 'No update requested.']);
        $refresh->shouldNotReceive('request');
    }

    private function context(): array
    {
        $owner = User::factory()->create();
        $parent = User::factory()->create();
        $sponsor = User::factory()->create();
        $player = Player::factory()->create(['userId' => $owner->id]);
        $parent->players()->attach($player);
        $grant = PlayerPlusAccessOverride::create(['player_id' => $player->id, 'mode' => 'grant', 'starts_at' => now()->subDay(), 'ends_at' => now()->addDay()]);
        // A sponsoring payer's own pending order is not entitlement or an account link.
        PlayerPlusOrder::create(['player_id' => $player->id, 'user_id' => $sponsor->id, 'request_token' => (string) \Illuminate\Support\Str::uuid(),
            'price_cents' => 69900, 'status' => 'pending', 'expires_at' => now()->addMinutes(30)]);
        SiteSetting::set(PlayerRatingAccess::SETTING, '0');
        return [$owner, $parent, $sponsor, $player, $grant];
    }

    private function urls(Player $player): array
    {
        return [route('my.tennis.rating', $player), route('my.tennis.record', $player),
            route('my.tennis.record', ['player' => $player, 'section' => 'opponents']),
            route('my.tennis.pathway', $player), route('my.tennis.pathway.info', ['player' => $player, 'stage' => 'red']),
            route('my.tennis.record.live', $player), route('my.tennis.event-history', $player)];
    }

    public function test_active_ordinary_owner_and_linked_parent_can_read_saved_benefits_while_sales_are_paused(): void
    {
        [$owner, $parent, , $player] = $this->context();
        foreach ([$owner, $parent] as $actor) {
            $this->actingAs($actor);
            foreach ($this->urls($player) as $url) {
                $response = $this->get($url)->assertOk()->assertHeader('Cache-Control', 'no-store, private');
                if (getenv('CT_PLUS_LAUNCH_QA_HTML') === '1' && $actor->id === $owner->id && $url === route('my.tennis.rating', $player)) {
                    \Illuminate\Support\Facades\File::ensureDirectoryExists(storage_path('framework/testing'));
                    file_put_contents(storage_path('framework/testing/player-plus-launch-active-rating.html'), $response->getContent());
                }
            }
            $this->get(route('my.tennis.rating', $player), ['X-Requested-With' => 'XMLHttpRequest'])->assertOk()
                ->assertHeader('Cache-Control', 'no-store, private');
        }
        Mail::assertNothingSent(); Bus::assertNothingDispatched();
        $this->assertDatabaseCount('player_plus_memberships', 0);
        $this->assertDatabaseCount('wallet_transactions', 0);
        $this->assertDatabaseCount('transactions_pf', 0);
    }

    public function test_expired_suspended_unlinked_sponsors_and_outsiders_are_denied_before_private_reads(): void
    {
        [$owner, $parent, $sponsor, $player, $grant] = $this->context();
        $this->mock(PlayerRatingHistoryService::class)->shouldNotReceive('forPlayer', 'recordSource');
        $this->mock(\App\Services\Performance\PlayerPlusRecordService::class)->shouldNotReceive('forPlayer');
        $this->mock(\App\Services\Performance\PlayerEventRatingHistory::class)->shouldNotReceive('forPlayer');
        $this->mock(\App\Services\Performance\PlayerEventRatingHistoryRefresh::class)->shouldNotReceive('request', 'status');
        $outsider = User::factory()->create();
        $states = [[$sponsor, 'grant', false], [$outsider, 'grant', false], [$owner, 'grant', true], [$owner, 'suspended', false]];
        $parent->players()->detach($player);
        $states[] = [$parent, 'grant', false];
        foreach ($states as [$actor, $mode, $expired]) {
            $grant->update(['mode' => $mode, 'ends_at' => $expired ? now() : now()->addDay()]);
            $this->actingAs($actor);
            foreach ($this->urls($player) as $url) $this->get($url)->assertForbidden();
            $this->get(route('my.tennis.rating', $player), ['X-Requested-With' => 'XMLHttpRequest'])->assertForbidden();
            $this->postJson(route('my.tennis.event-history.refresh', $player))->assertForbidden();
        }
        Mail::assertNothingSent(); Bus::assertNothingDispatched();
    }

    public function test_saved_match_content_is_visible_to_active_linked_accounts_only(): void
    {
        [$owner, $parent, $sponsor, $player, $grant] = $this->context();
        $opponent = Player::factory()->create();
        $date = now('Africa/Johannesburg')->subDay()->toDateString();
        $history = $this->mock(PlayerRatingHistoryService::class);
        $history->shouldReceive('forPlayer')->andReturn(['series' => [], 'reason' => 'Saved ratings awaiting update.']);
        $history->shouldReceive('recordSource')->times(4)->andReturn([
            'reason' => null, 'as_of' => now('Africa/Johannesburg')->toDateString(), 'evidence' => [
                ['source_id' => 'match:launch-synthetic', 'kind' => 'match', 'months' => 1, 'cohort' => 'overall', 'event_id' => 1,
                    'event' => 'PRIVATE_SAVED_MATCH_SENTINEL', 'date' => $date, 'date_basis' => 'recorded fixture date',
                    'players' => [$player->id, $opponent->id], 'names' => [$player->full_name, 'Saved Opponent'],
                    'winner_side' => 1, 'score' => '6-3 6-4'],
            ],
        ]);
        $urls = [route('my.tennis.record', $player), route('my.tennis.record', ['player' => $player, 'section' => 'opponents', 'opponent' => $opponent->id])];
        foreach ([$owner, $parent] as $actor) {
            $this->actingAs($actor);
            foreach ($urls as $url) {
                $response = $this->get($url)->assertOk()->assertSee('Saved Opponent')->assertSee('6-3 6-4');
                if ($url === $urls[0]) {
                    $response->assertSee('PRIVATE_SAVED_MATCH_SENTINEL');
                    if (getenv('CT_PLUS_LAUNCH_QA_HTML') === '1' && $actor->id === $owner->id) {
                        \Illuminate\Support\Facades\File::ensureDirectoryExists(storage_path('framework/testing'));
                        file_put_contents(storage_path('framework/testing/player-plus-launch-active-results.html'), $response->getContent());
                    }
                }
            }
        }
        foreach ([$sponsor, User::factory()->create()] as $actor) {
            $this->actingAs($actor);
            foreach ($urls as $url) $this->get($url)->assertForbidden()->assertDontSee('PRIVATE_SAVED_MATCH_SENTINEL')->assertDontSee('Saved Opponent');
        }
        $grant->update(['ends_at' => now()]);
        $this->actingAs($owner);
        foreach ($urls as $url) $this->get($url)->assertForbidden()->assertDontSee('PRIVATE_SAVED_MATCH_SENTINEL');
        $grant->update(['ends_at' => now()->addDay()]); $parent->players()->detach($player);
        $this->actingAs($parent);
        foreach ($urls as $url) $this->get($url)->assertForbidden()->assertDontSee('PRIVATE_SAVED_MATCH_SENTINEL');
        Mail::assertNothingSent(); Bus::assertNothingDispatched();
    }
}
