<?php

namespace Tests\Feature;

use App\Models\{Category, CategoryEvent, CategoryEventRegistration, Draw, DrawGroup, Event, EventType, Fixture, NoProfileTeamPlayer, Player, PlayerPlusAccessOverride, PlayerPlusOrder, Registration, Team, TeamFixture, TeamFixturePlayer, TeamPlayer, User};
use App\Services\Performance\{AllAgeRatingModel, BallRatingContext, PlayerAbilitySnapshotStore, PlayerPlusDerivedCommandRunner, PlayerRatingHistoryService, PlayerSharedAbilityService};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\{Bus, DB, File, Mail, Schema};
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class PublishedDrawPlayerOverviewTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(\Carbon\Carbon::parse('2026-12-01 10:00:00', 'Africa/Johannesburg'));
        Mail::fake();
        Bus::fake();
        $this->mock(PlayerPlusDerivedCommandRunner::class)->shouldNotReceive('run');
        $this->partialMock(PlayerSharedAbilityService::class)->shouldNotReceive('calculateSnapshot', 'historySnapshot', 'validationSnapshot');
        $this->mock(PlayerAbilitySnapshotStore::class)->shouldReceive('current')->byDefault()->andReturn(['reason' => 'Unavailable saved ratings.']);
        $this->mock(PlayerRatingHistoryService::class)->shouldReceive('recordSource')->byDefault()->andReturn(['reason' => 'Unavailable saved history.']);
    }

    private function context(): array
    {
        $actor = User::factory()->create();
        $own = Player::factory()->create(['userId' => $actor->id, 'name' => 'Selected', 'surname' => 'Plus Player']);
        $grant = PlayerPlusAccessOverride::create(['player_id' => $own->id, 'mode' => 'grant',
            'starts_at' => now()->subDay(), 'ends_at' => now()->addYear()]);
        $event = Event::factory()->create(['published' => true, 'name' => 'Published fictional tournament', 'eventType' => 1]);
        $category = Category::factory()->create(['name' => 'U13 Girls']);
        $field = CategoryEvent::factory()->create(['event_id' => $event->id, 'category_id' => $category->id]);
        $draw = Draw::factory()->create(['event_id' => $event->id, 'category_event_id' => $field->id,
            'drawName' => 'Published singles draw', 'published' => true]);
        $draw->settings()->create(['workflow' => 'round_robin']);
        $target = Player::factory()->create(['name' => 'Public', 'surname' => 'Draw Player',
            'email' => 'PRIVATE_CONTACT_SENTINEL@example.test', 'cellNr' => 'PRIVATE_PHONE_SENTINEL', 'dateOfBirth' => '2013-02-03']);
        $registration = Registration::factory()->create();
        $registration->players()->attach($target);
        CategoryEventRegistration::factory()->create(['category_event_id' => $field->id, 'registration_id' => $registration->id, 'payment_status_id' => 1]);
        $other = Player::factory()->create(['name' => 'Other', 'surname' => 'Draw Player']);
        $otherRegistration = Registration::factory()->create();
        $otherRegistration->players()->attach($other);
        CategoryEventRegistration::factory()->create(['category_event_id' => $field->id, 'registration_id' => $otherRegistration->id, 'payment_status_id' => 1]);
        $ownRegistration = Registration::factory()->create();
        $ownRegistration->players()->attach($own);
        CategoryEventRegistration::factory()->create(['category_event_id' => $field->id, 'registration_id' => $ownRegistration->id, 'payment_status_id' => 1]);
        $draw->registrations()->attach([$registration->id, $otherRegistration->id, $ownRegistration->id]);
        $group = DrawGroup::create(['draw_id' => $draw->id, 'name' => 'A']);
        $group->registrations()->attach([$registration->id => ['seed' => 1], $otherRegistration->id => ['seed' => 2], $ownRegistration->id => ['seed' => 3]]);
        Fixture::factory()->create(['draw_id' => $draw->id, 'stage' => 'RR', 'draw_group_id' => $group->id,
            'registration1_id' => $registration->id, 'registration2_id' => $otherRegistration->id]);
        foreach ([$registration, $otherRegistration] as $opponentRegistration) Fixture::factory()->create(['draw_id' => $draw->id, 'stage' => 'RR', 'draw_group_id' => $group->id,
            'registration1_id' => $ownRegistration->id, 'registration2_id' => $opponentRegistration->id]);
        return compact('actor', 'own', 'ownRegistration', 'grant', 'event', 'category', 'field', 'draw', 'target', 'registration', 'other', 'otherRegistration', 'group');
    }

    private function cardUrl(array $context, array $query = []): string
    {
        return route('public.draw.player-overview', ['draw' => $context['draw'], 'player' => $context['target']->id]
            + $query + ['selected_player' => $context['own']->id]);
    }

    public function test_card_shows_both_current_birthday_aware_ages_without_exposing_birth_dates(): void
    {
        $context = $this->context();
        $context['target']->update(['dateOfBirth' => '2016-12-03']);
        $context['own']->update(['dateOfBirth' => '2015-12-02']);
        // Already 2 December in the application timezone, while UTC is still 1 December.
        $this->travelTo(\Carbon\Carbon::parse('2026-12-01 22:30:00', 'UTC'));
        $response = $this->actingAs($context['actor'])->getJson($this->cardUrl($context))->assertOk();
        $html = $response->json('html');
        $this->assertStringContainsString('class="plus-player-age"> · Age 9 · Born 2016</span>', $html);
        $this->assertStringContainsString('class="plus-player-age"> · Age 11 · Born 2015</span>', $html);
        $this->assertStringNotContainsString('Born 2017', $html);
        foreach (['2016-12-03', '2015-12-02', 'dateOfBirth', 'PRIVATE_CONTACT_SENTINEL', 'PRIVATE_PHONE_SENTINEL'] as $private) {
            $this->assertStringNotContainsString($private, $response->getContent());
        }
        $contextResponse = $this->getJson(route('public.draw.player-overview.context', $context['draw']))->assertOk();
        foreach (['2016-12-03', '2015-12-02', 'dateOfBirth', 'birth_year', 'selected_birth_year', 'Born 2016', 'Born 2015'] as $private) {
            $this->assertStringNotContainsString($private, $contextResponse->getContent());
        }
    }

    public function test_card_handles_missing_and_future_birth_dates_as_unavailable(): void
    {
        $context = $this->context();
        $context['target']->update(['dateOfBirth' => '2030-01-01']);
        $context['own']->update(['dateOfBirth' => null]);
        $response = $this->actingAs($context['actor'])->getJson($this->cardUrl($context))->assertOk();
        $this->assertSame(2, substr_count($response->json('html'), 'class="plus-player-age"> · Age unavailable</span>'));
        $this->assertStringNotContainsString('2030-01-01', $response->getContent());
        $this->assertStringNotContainsString('Born ', $response->json('html'));
    }

    public function test_context_defaults_to_linked_active_participant_before_remembered_player_outside_draw(): void
    {
        $context = $this->context();
        $context['own']->update(['name' => 'Aaron']);
        $context['actor']->players()->attach($context['target']);
        PlayerPlusAccessOverride::create(['player_id' => $context['target']->id, 'mode' => 'grant', 'starts_at' => now()->subDay(), 'ends_at' => now()->addDay()]);
        $this->mock(PlayerRatingHistoryService::class)->shouldNotReceive('recordSource');
        $response = $this->actingAs($context['actor'])->withSession(['my_tennis.selected_player' => $context['own']->id])
            ->getJson(route('public.draw.player-overview.context', $context['draw']))->assertOk();
        $response->assertJsonPath('players.0.id', $context['own']->id)->assertJsonPath('default_player_id', $context['own']->id);
        $this->assertPrivateResponse($response);

        $context['actor']->players()->attach($context['other']);
        PlayerPlusAccessOverride::create(['player_id' => $context['other']->id, 'mode' => 'grant', 'starts_at' => now()->subDay(), 'ends_at' => now()->addDay()]);
        $this->withSession(['my_tennis.selected_player' => $context['target']->id])->getJson(route('public.draw.player-overview.context', $context['draw']))
            ->assertOk()->assertJsonPath('default_player_id', $context['target']->id);
    }

    public function test_context_falls_back_to_remembered_eligible_player_and_ignores_unlinked_expired_or_suspended_ids(): void
    {
        $context = $this->context();
        $context['own']->update(['name' => 'Aaron']);
        $second = Player::factory()->create(['userId' => 0, 'name' => 'Zoe']);
        $context['actor']->players()->attach($second);
        $grant = PlayerPlusAccessOverride::create(['player_id' => $second->id, 'mode' => 'grant', 'starts_at' => now()->subDay(), 'ends_at' => now()->addDay()]);
        $url = route('public.draw.player-overview.context', $context['draw']);
        $this->actingAs($context['actor'])->withSession(['my_tennis.selected_player' => $second->id])->getJson($url)
            ->assertOk()->assertJsonPath('default_player_id', $context['own']->id)->assertJsonCount(1, 'players');
        $grant->update(['ends_at' => now()]);
        $this->getJson($url)->assertOk()->assertJsonPath('default_player_id', $context['own']->id);
        $grant->update(['mode' => 'suspended', 'ends_at' => now()->addDay()]);
        $this->getJson($url)->assertOk()->assertJsonPath('default_player_id', $context['own']->id);
        $grant->update(['mode' => 'grant']); $context['actor']->players()->detach($second);
        $this->getJson($url)->assertOk()->assertJsonPath('default_player_id', $context['own']->id);
        $this->withSession(['my_tennis.selected_player' => $context['target']->id])->getJson($url)
            ->assertOk()->assertJsonPath('default_player_id', $context['own']->id);
        $this->withSession(['my_tennis.selected_player' => [$context['own']->id]])->getJson($url)
            ->assertOk()->assertJsonPath('default_player_id', $context['own']->id);
    }

    public function test_super_user_defaults_to_linked_non_plus_draw_participant_as_explicit_preview_without_granting_membership(): void
    {
        $context = $this->context();
        $context['draw']->drawFixtures()->where(fn ($q) => $q->where('registration1_id', $context['ownRegistration']->id)->orWhere('registration2_id', $context['ownRegistration']->id))->delete();
        $context['group']->registrations()->detach($context['ownRegistration']);
        $context['draw']->registrations()->detach($context['ownRegistration']);
        Role::findOrCreate('super-user', 'web');
        $context['actor']->assignRole('super-user');
        $context['actor']->players()->attach($context['target']);
        $response = $this->actingAs($context['actor'])->withSession(['my_tennis.selected_player' => $context['own']->id])
            ->getJson(route('public.draw.player-overview.context', $context['draw']))->assertOk()
            ->assertJsonPath('default_player_id', $context['target']->id);
        $choice = collect($response->json('players'))->firstWhere('id', $context['target']->id);
        $this->assertTrue($choice['preview']);
        $this->getJson(route('public.draw.player-overview', ['draw' => $context['draw'], 'player' => $context['other']->id, 'selected_player' => $context['target']->id]))
            ->assertOk()->assertSee('Super User preview')->assertSee('linked-player comparison')->assertSee('Public Draw Player')->assertDontSee('no personal comparison selected');
        $this->getJson(route('public.draw.player-overview', ['draw' => $context['draw'], 'player' => $context['target']->id, 'selected_player' => $context['other']->id]))->assertForbidden();
        $this->assertDatabaseCount('player_plus_access_overrides', 1);
        $this->assertDatabaseCount('player_plus_memberships', 0);
        $this->assertDatabaseCount('player_plus_orders', 0);
        $this->assertDatabaseCount('wallet_transactions', 0);
        $context['actor']->removeRole('super-user');
        $this->getJson(route('public.draw.player-overview.context', $context['draw']))->assertForbidden();
        $this->getJson($this->cardUrl($context, ['selected_player' => $context['target']->id, 'preview' => true]))->assertForbidden();
    }

    private function snapshot(array $context, array $scores = ['standard' => [57.2, 63.4]]): array
    {
        $graphs = [];
        foreach ($scores as $pool => [$own, $target]) {
            $rating = ['component' => 'reference', 'comparable' => true, 'confidence_index' => 55,
                'played' => 8, 'component_inferred' => 0, 'bridge_count' => 0,
                'historical_connection' => false, 'evidence_basis' => 'matches', 'strength' => 'PRIVATE_STRENGTH_SENTINEL'];
            $graphs[$pool] = ['reference_component' => 'reference', 'components' => ['reference' =>
                ['converged' => true, 'members' => [$context['own']->id, $context['target']->id]]],
                'ratings' => [$context['own']->id => $rating + ['score' => $own], $context['target']->id => $rating + ['score' => $target]]];
        }
        return ['reason' => null, 'snapshot_as_of' => '2026-12-01', 'snapshot_stale' => false,
            'ball_ratings' => $graphs, 'private_metadata' => 'PRIVATE_SNAPSHOT_SENTINEL'];
    }

    private function savedMatch(array $context, string $id, array $changes = []): array
    {
        return array_replace(['kind' => 'match', 'source_id' => $id, 'months' => 1,
            'date' => '2026-11-28', 'event' => 'Recorded public meeting', 'event_id' => $context['event']->id,
            'date_basis' => 'scheduled match date', 'cohort' => AllAgeRatingModel::COHORT, 'rating_ball_type' => 'standard',
            'players' => [$context['own']->id, $context['target']->id], 'winner_side' => 1, 'score' => '6-3 6-4'], $changes);
    }

    private function mockHistory(array $context, array $rows, array $extra = []): void
    {
        $this->mock(PlayerRatingHistoryService::class)->shouldReceive('recordSource')
            ->withArgs(fn ($selected) => $selected->id === $context['own']->id)
            ->andReturn($extra + ['reason' => null, 'as_of' => '2026-12-01', 'stale' => false, 'evidence' => $rows]);
    }

    private function assertPrivateResponse($response): void
    {
        $this->assertStringContainsString('no-store', $response->headers->get('Cache-Control', ''));
        $this->assertStringContainsString('private', $response->headers->get('Cache-Control', ''));
    }

    public function test_card_renders_only_allowlisted_public_recent_result_fields_with_escaped_names(): void
    {
        $context = $this->context();
        $this->mock(PlayerAbilitySnapshotStore::class)->shouldReceive('current')->andReturn($this->snapshot($context));
        $this->mockHistory($context, [$this->savedMatch($context, 'match:1')]);
        $recent = $this->mock(\App\Services\Performance\PublishedPlayerRecentResults::class);
        $recent->shouldReceive('forPlayer')->once()
            ->withArgs(fn (Player $player, string $stage) => (int) $player->id === $context['target']->id && $stage === 'standard')
            ->andReturn([['date' => '2026-11-30', 'date_label' => 'Result updated',
                'event' => 'Public event <script>private()</script>', 'opponent' => 'Fictional opponent <b>name</b>',
                'score' => '6-2 6-4', 'outcome' => 'Win', 'unexpected_private_field' => 'NEVER_RENDER_THIS'],
                ['date' => '2026-11-29', 'date_label' => 'Event date', 'event' => 'Fictional coastal public tournament',
                    'opponent' => 'Alexandra Extremelylongfictionalopponentname Example-Surname', 'score' => '4-6 3-6', 'outcome' => 'Loss'],
                ['date' => '2026-11-28', 'date_label' => 'Event date', 'event' => 'Fictional public round robin',
                    'opponent' => 'Jordan Example', 'score' => '6-3 7-5', 'outcome' => 'Win'],
                ['date' => '2026-11-27', 'date_label' => 'Event date', 'event' => 'Fourth public event',
                    'opponent' => 'Fourth Example', 'score' => '6-1 6-4', 'outcome' => 'Win'],
                ['date' => '2026-11-26', 'date_label' => 'Event date', 'event' => 'Fifth public event',
                    'opponent' => 'Fifth Example', 'score' => '2-6 4-6', 'outcome' => 'Loss']]);
        $recent->shouldReceive('forPlayer')->once()
            ->withArgs(fn (Player $player, string $stage) => (int) $player->id === $context['own']->id && $stage === 'standard')
            ->andReturn([['date' => '2026-11-30', 'date_label' => 'Event date', 'event' => 'Selected player public event',
                'opponent' => 'Selected player opponent', 'score' => '7-5 6-3', 'outcome' => 'Win']]);
        $response = $this->actingAs($context['actor'])->getJson($this->cardUrl($context))->assertOk();
        $html = $response->json('html');
        foreach (['Latest public results', '2026-11-30', 'Result updated', '6-2 6-4', 'Win',
            'Public event &lt;script&gt;private()&lt;/script&gt;', 'Fictional opponent &lt;b&gt;name&lt;/b&gt;'] as $text) {
            $this->assertStringContainsString($text, $html);
        }
        $this->assertStringNotContainsString('NEVER_RENDER_THIS', $html);
        $this->assertStringNotContainsString('<script>private()', $html);
        $this->assertStringContainsString('data-plus-results-player="target"', $html);
        $this->assertStringContainsString('data-plus-results-player="selected"', $html);
        $this->assertStringContainsString('Selected player public event', $html);
        $this->assertStringContainsString('Selected player opponent', $html);
        if (getenv('CT_PLUS_DRAW_QA_HTML') === '1') {
            $directory = storage_path('framework/testing/plus-draw-overview');
            File::ensureDirectoryExists($directory);
            File::put($directory.'/recent-card.json', $response->getContent());
        }
    }

    public function test_linked_active_member_can_inspect_their_actual_opponent_in_the_same_published_draw(): void
    {
        $context = $this->context();
        $this->mock(PlayerAbilitySnapshotStore::class)->shouldReceive('current')->andReturn($this->snapshot($context));
        $this->mockHistory($context, [$this->savedMatch($context, 'match:1')]);
        $this->assertDatabaseHas('player_registrations', ['player_id' => $context['own']->id, 'registration_id' => $context['ownRegistration']->id]);
        $this->actingAs($context['actor']);
        $choices = $this->getJson(route('public.draw.player-overview.context', $context['draw']))->assertOk();
        $choices->assertJsonPath('players.0.id', $context['own']->id)->assertJsonPath('preview_allowed', false);
        $this->assertSame(['id', 'name', 'rating'], array_keys($choices->json('participants.0')));
        $card = $this->getJson($this->cardUrl($context))->assertOk();
        $this->assertSame(['html'], array_keys($card->json()));
        $html = $card->json('html');
        foreach (['Public Draw Player', 'Selected Plus Player', '<strong>57.2</strong>', '<strong>63.4</strong>',
            'Medium evidence confidence', 'data-plus-comparable', '1 recorded meeting · 1 win for', '6-3 6-4'] as $text) {
            $this->assertStringContainsString($text, $html);
        }
        foreach (['PRIVATE_CONTACT_SENTINEL', 'PRIVATE_PHONE_SENTINEL', 'PRIVATE_STRENGTH_SENTINEL',
            'PRIVATE_SNAPSHOT_SENTINEL', '2013-02-03', 'reference_component', '/public-profile', '/profile/edit'] as $private) {
            $this->assertStringNotContainsString($private, $card->getContent());
        }
        $this->assertPrivateResponse($choices);
        $this->assertPrivateResponse($card);
        Mail::assertNothingSent();
        Bus::assertNothingDispatched();
        $this->assertDatabaseCount('wallet_transactions', 0);
        $this->assertDatabaseCount('player_plus_memberships', 0);
        if (getenv('CT_PLUS_DRAW_QA_HTML') === '1') {
            $directory = storage_path('framework/testing/plus-draw-overview');
            File::ensureDirectoryExists($directory);
            File::put($directory.'/context.json', $choices->getContent());
            File::put($directory.'/card.json', $card->getContent());
            File::put($directory.'/card.html', $html);
            $page = $this->get(route('public.roundrobin.show', $context['draw']))->assertOk();
            File::put($directory.'/page.html', $page->getContent());
        }
    }

    public function test_both_result_panels_use_only_the_exact_draw_ball_pool(): void
    {
        $context = $this->context();
        $recent = $this->mock(\App\Services\Performance\PublishedPlayerRecentResults::class);
        foreach (['red' => 'Red Ball U8', 'orange' => 'Orange Ball U9', 'standard' => 'U13 Girls'] as $pool => $label) {
            foreach ([$context['target'], $context['own']] as $player) {
                $recent->shouldReceive('forPlayer')->once()
                    ->withArgs(fn (Player $candidate, string $stage) => (int) $candidate->id === $player->id && $stage === $pool)
                    ->andReturn([]);
            }
            $context['category']->update(['name' => $label]);
            $html = $this->actingAs($context['actor'])->getJson($this->cardUrl($context))->assertOk()->json('html');
            $this->assertSame(1, substr_count($html, 'data-plus-results-player="target"'));
            $this->assertSame(1, substr_count($html, 'data-plus-results-player="selected"'));
            $this->assertSame(2, substr_count($html, 'No recent published results available in this ball level.'));
        }
    }

    public function test_same_player_and_unselected_super_preview_show_only_one_public_result_panel(): void
    {
        $context = $this->context();
        $recent = $this->mock(\App\Services\Performance\PublishedPlayerRecentResults::class);
        $recent->shouldReceive('forPlayer')->once()
            ->withArgs(fn (Player $player, string $stage) => (int) $player->id === $context['own']->id && $stage === 'standard')->andReturn([]);
        $recent->shouldReceive('forPlayer')->once()
            ->withArgs(fn (Player $player, string $stage) => (int) $player->id === $context['target']->id && $stage === 'standard')->andReturn([]);
        $sameUrl = route('public.draw.player-overview', ['draw' => $context['draw'], 'player' => $context['own']->id, 'selected_player' => $context['own']->id]);
        $html = $this->actingAs($context['actor'])->getJson($sameUrl)->assertOk()->json('html');
        $this->assertSame(1, substr_count($html, 'data-plus-results-player="target"'));
        $this->assertStringNotContainsString('data-plus-results-player="selected"', $html);
        Role::findOrCreate('super-user', 'web');
        $context['actor']->assignRole('super-user');
        $previewUrl = route('public.draw.player-overview', ['draw' => $context['draw'], 'player' => $context['target']->id, 'preview' => 1]);
        $html = $this->getJson($previewUrl)->assertOk()->json('html');
        $this->assertSame(1, substr_count($html, 'data-plus-results-player="target"'));
        $this->assertStringNotContainsString('data-plus-results-player="selected"', $html);
    }

    public function test_context_badges_read_one_saved_snapshot_and_only_allowlisted_exact_pool_summaries(): void
    {
        $context = $this->context();
        $snapshot = $this->snapshot($context);
        $snapshot['snapshot_stale'] = true;
        $snapshot['ball_ratings']['standard']['ratings'][$context['target']->id]['component'] = 'disconnected';
        $snapshot['ball_ratings']['standard']['ratings'][$context['target']->id]['historical_connection'] = true;
        $this->mock(PlayerAbilitySnapshotStore::class)->shouldReceive('current')->once()->andReturn($snapshot);
        $this->mock(PlayerRatingHistoryService::class)->shouldNotReceive('recordSource');
        $this->mock(\App\Services\Performance\PublishedPlayerRecentResults::class)->shouldNotReceive('forPlayer');
        $response = $this->actingAs($context['actor'])->getJson(route('public.draw.player-overview.context', $context['draw']))->assertOk();
        $target = collect($response->json('participants'))->firstWhere('id', $context['target']->id);
        $this->assertSame(63.4, $target['rating']['score']);
        $this->assertTrue($target['rating']['suggested']);
        $this->assertTrue($target['rating']['local']);
        $this->assertTrue($target['rating']['historical']);
        $this->assertSame(['score', 'confidence', 'suggested', 'local', 'historical'], array_keys($target['rating']));
        $this->assertNull(collect($response->json('participants'))->firstWhere('id', $context['other']->id)['rating']);
        $response->assertJsonPath('rating_context.label', 'CTR')->assertJsonPath('rating_context.as_of', '2026-12-01')->assertJsonPath('rating_context.stale', true);
        foreach (['PRIVATE_CONTACT_SENTINEL', 'PRIVATE_PHONE_SENTINEL', 'PRIVATE_STRENGTH_SENTINEL', 'PRIVATE_SNAPSHOT_SENTINEL',
            'reference_component', 'recent_results', 'meetings', 'own_rating', '2013-02-03'] as $private) $this->assertStringNotContainsString($private, $response->getContent());
        $this->assertTrue(collect($response->json('participants'))->contains('id', $context['own']->id));
        $this->assertPrivateResponse($response);
    }

    public function test_context_badge_summaries_never_borrow_a_rating_from_another_ball_pool(): void
    {
        $context = $this->context();
        $scores = ['red' => [32.1, 41.2], 'orange' => [54.3, 66.7], 'standard' => [71.8, 82.9]];
        $this->mock(PlayerAbilitySnapshotStore::class)->shouldReceive('current')->andReturn($this->snapshot($context, $scores));
        $this->mock(PlayerRatingHistoryService::class)->shouldNotReceive('recordSource');
        $this->actingAs($context['actor']);
        foreach (['red' => 'Red Ball U8', 'orange' => 'Orange Ball U9', 'standard' => 'U13 Girls'] as $pool => $label) {
            $context['category']->update(['name' => $label]);
            $response = $this->getJson(route('public.draw.player-overview.context', $context['draw']))->assertOk();
            $target = collect($response->json('participants'))->firstWhere('id', $context['target']->id);
            $this->assertSame($scores[$pool][1], $target['rating']['score']);
            $this->assertSame(match ($pool) { 'red' => 'Red ball rating', 'orange' => 'Orange ball rating', default => 'CTR' }, $response->json('rating_context.label'));
        }
        $context['category']->update(['name' => 'Orange Ball U9']);
        $this->mock(PlayerAbilitySnapshotStore::class)->shouldReceive('current')->andReturn($this->snapshot($context));
        $response = $this->getJson(route('public.draw.player-overview.context', $context['draw']))->assertOk();
        $this->assertNull(collect($response->json('participants'))->firstWhere('id', $context['target']->id)['rating']);
        $this->mock(BallRatingContext::class)->shouldReceive('stage')->andReturn(null);
        $this->getJson(route('public.draw.player-overview.context', $context['draw']))->assertForbidden();
    }

    public function test_guests_nonmembers_expired_suspended_unlinked_and_sponsor_only_accounts_are_denied(): void
    {
        $context = $this->context();
        $this->mock(PlayerAbilitySnapshotStore::class)->shouldNotReceive('current');
        $this->assertPrivateResponse($this->getJson($this->cardUrl($context))->assertUnauthorized());
        $this->assertPrivateResponse($this->getJson(route('public.draw.player-overview.context', $context['draw']))->assertUnauthorized());
        $outsider = User::factory()->create();
        PlayerPlusOrder::create(['player_id' => $context['own']->id, 'user_id' => $outsider->id,
            'request_token' => (string) str()->uuid(), 'price_cents' => 69900, 'status' => 'pending', 'expires_at' => now()->addMinutes(30)]);
        $this->actingAs($outsider)->getJson($this->cardUrl($context))->assertForbidden();
        $this->getJson(route('public.draw.player-overview.context', $context['draw']))->assertForbidden();
        $this->actingAs($context['actor']);
        foreach ([['grant', now()], ['suspended', now()->addYear()]] as [$mode, $end]) {
            $context['grant']->update(['mode' => $mode, 'ends_at' => $end]);
            $this->assertPrivateResponse($this->getJson($this->cardUrl($context))->assertForbidden());
        }
        $context['grant']->delete();
        $this->getJson($this->cardUrl($context))->assertForbidden();
        $context['grant'] = PlayerPlusAccessOverride::create(['player_id' => $context['own']->id, 'mode' => 'grant',
            'starts_at' => now()->subDay(), 'ends_at' => now()->addYear()]);
        $context['own']->update(['userId' => null]);
        $this->getJson($this->cardUrl($context))->assertForbidden();
        Mail::assertNothingSent();
        Bus::assertNothingDispatched();
    }

    public function test_forged_context_missing_context_and_preview_flags_do_not_bypass_membership(): void
    {
        $context = $this->context();
        $other = Player::factory()->create();
        PlayerPlusAccessOverride::create(['player_id' => $other->id, 'mode' => 'grant', 'starts_at' => now()->subDay(), 'ends_at' => now()->addYear()]);
        $this->mock(PlayerAbilitySnapshotStore::class)->shouldNotReceive('current');
        $this->mock(\App\Services\Performance\PublishedPlayerRecentResults::class)->shouldNotReceive('forPlayer');
        $this->actingAs($context['actor']);
        $this->getJson($this->cardUrl($context, ['selected_player' => $other->id]))->assertForbidden();
        $this->getJson(route('public.draw.player-overview', ['draw' => $context['draw'], 'player' => $context['target']->id]))->assertForbidden();
        $this->getJson(route('public.draw.player-overview', ['draw' => $context['draw'], 'player' => $context['target']->id, 'preview' => 1]))->assertForbidden();
        $this->assertPrivateResponse($this->getJson($this->cardUrl($context, ['selected_player' => -1]))->assertUnprocessable());
    }

    public function test_secondary_linked_parent_has_the_same_active_player_context(): void
    {
        $context = $this->context();
        $parent = User::factory()->create();
        $parent->players()->attach($context['own']);
        $this->actingAs($parent)->getJson($this->cardUrl($context))->assertOk();
        $parent->players()->detach($context['own']);
        $this->getJson($this->cardUrl($context))->assertForbidden();
    }

    public function test_same_named_draw_players_are_resolved_only_by_their_exact_canonical_ids(): void
    {
        $context = $this->context();
        $context['other']->update(['name' => $context['target']->name, 'surname' => $context['target']->surname]);
        $snapshot = $this->snapshot($context);
        $snapshot['ball_ratings']['standard']['ratings'][$context['other']->id] =
            array_replace($snapshot['ball_ratings']['standard']['ratings'][$context['target']->id], ['score' => 82.6]);
        $snapshot['ball_ratings']['standard']['components']['reference']['members'][] = $context['other']->id;
        $this->mock(PlayerAbilitySnapshotStore::class)->shouldReceive('current')->andReturn($snapshot);
        $this->actingAs($context['actor']);
        $participants = $this->getJson(route('public.draw.player-overview.context', $context['draw']))->assertOk()->json('participants');
        $participants = array_values(array_filter($participants, fn ($player) => $player['id'] !== $context['own']->id));
        $this->assertEqualsCanonicalizing([$context['target']->id, $context['other']->id], array_column($participants, 'id'));
        $this->assertSame(1, count(array_unique(array_column($participants, 'name'))));
        $first = $this->getJson($this->cardUrl($context))->assertOk()->json('html');
        $second = $this->getJson(route('public.draw.player-overview', ['draw' => $context['draw'],
            'player' => $context['other']->id, 'selected_player' => $context['own']->id]))->assertOk()->json('html');
        $this->assertStringContainsString('<strong>63.4</strong>', $first);
        $this->assertStringNotContainsString('<strong>82.6</strong>', $first);
        $this->assertStringContainsString('<strong>82.6</strong>', $second);
        $this->assertStringNotContainsString('<strong>63.4</strong>', $second);
        $this->getJson(route('public.draw.player-overview', ['draw' => $context['draw'], 'player' => 999999,
            'selected_player' => $context['own']->id, 'name' => $context['target']->full_name]))->assertNotFound();
    }

    public function test_team_context_uses_canonical_slots_and_never_matches_unlinked_imported_names(): void
    {
        $context = $this->context();
        $type = DB::table('eventtypes')->insertGetId(['name' => 'Fictional team card event', 'type' => EventType::TEAM]);
        $context['event']->update(['eventType' => $type]);
        $this->actingAs($context['actor'])->getJson(route('public.draw.player-overview.context', $context['draw']))->assertForbidden();
        Role::findOrCreate('super-user', 'web');
        $context['actor']->assignRole('super-user');
        $context['other']->update(['name' => $context['target']->name, 'surname' => $context['target']->surname]);
        $team = Team::factory()->create(['category_event_id' => $context['field']->id, 'published' => true]);
        foreach ([$context['target'], $context['other']] as $index => $player) {
            TeamPlayer::create(['team_id' => $team->id, 'player_id' => $player->id, 'rank' => $index + 1]);
        }
        $imported = NoProfileTeamPlayer::forceCreate(['team_id' => $team->id, 'name' => $context['target']->name,
            'surname' => $context['target']->surname, 'rank' => 3, 'pay_status' => 0, 'player_profile' => null]);
        $first = TeamFixture::create(['draw_id' => $context['draw']->id, 'fixture_type' => 1, 'numSets' => 3, 'match_nr' => 1, 'round_nr' => 1]);
        $firstSlot = TeamFixturePlayer::create(['team_fixture_id' => $first->id, 'slot_no' => 1,
            'team1_id' => $context['target']->id, 'team2_no_profile_id' => $imported->id]);
        $second = TeamFixture::create(['draw_id' => $context['draw']->id, 'fixture_type' => 1, 'numSets' => 3, 'match_nr' => 2, 'round_nr' => 1]);
        TeamFixturePlayer::create(['team_fixture_id' => $second->id, 'slot_no' => 1, 'team1_id' => $context['other']->id]);
        $response = $this->actingAs($context['actor'])->getJson(route('public.draw.player-overview.context', $context['draw']))->assertOk();
        $participants = $response->json('participants');
        $this->assertEqualsCanonicalizing([$context['target']->id, $context['other']->id], array_column($participants, 'id'));
        $this->assertSame(1, count(array_unique(array_column($participants, 'name'))));
        $this->assertSame($context['target']->id, $response->json('slots.'.$first->id.':home:0'));
        $this->assertSame($context['other']->id, $response->json('slots.'.$second->id.':home:0'));
        $this->assertArrayNotHasKey($first->id.':away:0', $response->json('slots'), 'An imported name does not establish profile identity.');
        $this->assertPrivateResponse($response);
        $page = $this->get(route('frontend.fixtures.show', $context['draw']))->assertOk();
        $page->assertSee('data-plus-draw-overview', false)->assertSee('plus-draw-player-overview.js');
        $third = TeamFixture::create(['draw_id' => $context['draw']->id, 'fixture_type' => 1, 'numSets' => 3, 'match_nr' => 3, 'round_nr' => 1]);
        TeamFixturePlayer::create(['team_fixture_id' => $third->id, 'slot_no' => 1, 'team1_id' => $context['target']->id]);
        $firstSlot->update(['team1_id' => $context['other']->id]);
        $this->mock(PlayerAbilitySnapshotStore::class)->shouldNotReceive('current');
        $this->mock(PlayerRatingHistoryService::class)->shouldNotReceive('recordSource');
        $this->assertPrivateResponse($this->getJson($this->cardUrl($context, ['slot' => $first->id.':home:0']))->assertNotFound());
        $this->getJson($this->cardUrl($context, ['slot' => $first->id.':away:0']))->assertNotFound();
        $this->mock(PlayerAbilitySnapshotStore::class)->shouldReceive('current')->andReturn(['reason' => 'Unavailable saved ratings.']);
        $this->mock(PlayerRatingHistoryService::class)->shouldReceive('recordSource')->andReturn(['reason' => 'Unavailable saved history.']);
        $this->getJson($this->cardUrl($context))->assertOk();
        $this->getJson(route('public.draw.player-overview', ['draw' => $context['draw'], 'player' => $context['other']->id,
            'selected_player' => $context['own']->id, 'slot' => $first->id.':home:0']))->assertOk();
    }

    public function test_changed_registration_binding_is_rejected_even_when_old_player_remains_elsewhere_in_draw(): void
    {
        $context = $this->context();
        $context['otherRegistration']->players()->attach($context['target']);
        $context['registration']->players()->sync([$context['other']->id]);
        $this->mock(PlayerAbilitySnapshotStore::class)->shouldNotReceive('current');
        $this->mock(PlayerRatingHistoryService::class)->shouldNotReceive('recordSource');
        $this->actingAs($context['actor'])->getJson($this->cardUrl($context,
            ['registration' => $context['registration']->id]))->assertNotFound();
        $this->mock(PlayerAbilitySnapshotStore::class)->shouldReceive('current')->andReturn(['reason' => 'Unavailable saved ratings.']);
        $this->mock(PlayerRatingHistoryService::class)->shouldReceive('recordSource')->andReturn(['reason' => 'Unavailable saved history.']);
        $this->getJson($this->cardUrl($context))->assertOk();
    }

    public function test_hidden_publications_foreign_targets_and_cross_event_fields_fail_before_rating_reads(): void
    {
        $context = $this->context();
        $this->mock(PlayerAbilitySnapshotStore::class)->shouldNotReceive('current');
        $this->actingAs($context['actor']);
        $foreign = Player::factory()->create();
        $this->assertPrivateResponse($this->getJson(route('public.draw.player-overview', ['draw' => $context['draw'],
            'player' => $foreign->id, 'selected_player' => $context['own']->id]))->assertNotFound());
        $context['draw']->update(['published' => false]);
        $this->getJson($this->cardUrl($context))->assertNotFound();
        $context['draw']->update(['published' => true]);
        $context['event']->update(['published' => false]);
        $this->getJson($this->cardUrl($context))->assertNotFound();
        $context['event']->update(['published' => true]);
        $context['draw']->update(['category_event_id' => CategoryEvent::factory()->create()->id]);
        $this->getJson($this->cardUrl($context))->assertNotFound();
    }

    public function test_an_entry_in_the_same_event_does_not_make_a_foreign_player_a_draw_participant(): void
    {
        $context = $this->context();
        $foreign = Player::factory()->create();
        $registration = Registration::factory()->create();
        $registration->players()->attach($foreign);
        CategoryEventRegistration::factory()->create(['category_event_id' => $context['field']->id, 'registration_id' => $registration->id]);
        $this->mock(PlayerAbilitySnapshotStore::class)->shouldNotReceive('current');
        $this->actingAs($context['actor'])->getJson(route('public.draw.player-overview', ['draw' => $context['draw'],
            'player' => $foreign->id, 'selected_player' => $context['own']->id]))->assertNotFound();
    }

    public function test_group_and_flexible_monrad_identities_use_their_actual_published_draw_membership(): void
    {
        $context = $this->context();
        Role::findOrCreate('super-user', 'web');
        $context['actor']->assignRole('super-user');
        $context['group']->registrations()->detach($context['ownRegistration']);
        $context['draw']->registrations()->detach($context['ownRegistration']);
        $context['draw']->drawFixtures()->delete();
        $this->actingAs($context['actor']);
        $group = $this->getJson(route('public.draw.player-overview.context', $context['draw']))->assertOk();
        $this->assertEqualsCanonicalizing([$context['target']->id, $context['other']->id], array_column($group->json('participants'), 'id'));
        $this->getJson($this->cardUrl($context))->assertOk();
        $context['group']->registrations()->detach();
        $context['group']->delete();
        $context['draw']->flexibleMonrad()->create(['revision' => 1, 'draft' => [],
            'graph' => ['players' => [$context['registration']->id]]]);
        $monrad = $this->getJson(route('public.draw.player-overview.context', $context['draw']))->assertOk();
        $this->assertSame([$context['target']->id], array_column($monrad->json('participants'), 'id'));
        $this->getJson($this->cardUrl($context))->assertOk();
        $this->getJson(route('public.draw.player-overview', ['draw' => $context['draw'], 'player' => $context['other']->id,
            'selected_player' => $context['own']->id]))->assertNotFound();
    }

    public function test_red_orange_and_standard_ratings_and_meetings_never_mix(): void
    {
        $context = $this->context();
        $scores = ['red' => [21.3, 24.5], 'orange' => [41.6, 47.8], 'standard' => [61.9, 69.1]];
        $this->mock(PlayerAbilitySnapshotStore::class)->shouldReceive('current')->andReturn($this->snapshot($context, $scores));
        $this->mockHistory($context, array_map(fn ($pool) => $this->savedMatch($context, 'match:'.$pool,
            ['rating_ball_type' => $pool, 'event' => strtoupper($pool).'_MEETING']), array_keys($scores)));
        $this->actingAs($context['actor']);
        foreach (['red' => 'Red Ball U8', 'orange' => 'Orange Ball U9', 'standard' => 'U13 Girls'] as $pool => $label) {
            $context['category']->update(['name' => $label]);
            $html = $this->getJson($this->cardUrl($context))->assertOk()->json('html');
            $this->assertStringContainsString('<strong>'.number_format($scores[$pool][1], 1).'</strong>', $html);
            $this->assertStringContainsString(strtoupper($pool).'_MEETING', $html);
            if ($pool !== 'standard') {
                $this->assertStringContainsString($pool === 'red' ? 'Red ball rating' : 'Orange ball rating', $html);
                $this->assertStringNotContainsString('>CTR ', $html);
                $this->assertStringNotContainsString('Suggested CTR', $html);
            }
            foreach (array_diff(array_keys($scores), [$pool]) as $other) {
                $this->assertStringNotContainsString('<strong>'.number_format($scores[$other][1], 1).'</strong>', $html);
                $this->assertStringNotContainsString(strtoupper($other).'_MEETING', $html);
            }
        }
    }

    public function test_missing_exact_pool_or_ambiguous_context_never_borrows_another_rating(): void
    {
        $context = $this->context();
        $context['category']->update(['name' => 'Orange Ball U9']);
        $this->mock(PlayerAbilitySnapshotStore::class)->shouldReceive('current')->andReturn($this->snapshot($context));
        $this->actingAs($context['actor']);
        $html = $this->getJson($this->cardUrl($context))->assertOk()->json('html');
        $this->assertStringContainsString('No available saved rating in this ball level.', $html);
        $this->assertStringNotContainsString('<strong>63.4</strong>', $html);
        $this->mock(BallRatingContext::class)->shouldReceive('stage')->andReturn(null);
        $this->mock(PlayerRatingHistoryService::class)->shouldNotReceive('recordSource');
        $this->getJson($this->cardUrl($context))->assertForbidden();
    }

    public function test_noncomparable_groups_keep_qualified_estimates_without_numeric_comparison(): void
    {
        $context = $this->context();
        $snapshot = $this->snapshot($context);
        $snapshot['ball_ratings']['standard']['ratings'][$context['target']->id]['component'] = 'other';
        $snapshot['ball_ratings']['standard']['ratings'][$context['target']->id]['comparable'] = false;
        $this->mock(PlayerAbilitySnapshotStore::class)->shouldReceive('current')->andReturn($snapshot);
        $this->actingAs($context['actor']);
        $html = $this->getJson($this->cardUrl($context))->assertOk()->json('html');
        $this->assertStringContainsString('Suggested CTR', $html);
        $this->assertStringContainsString('within-group estimate only', $html);
        $this->assertStringContainsString('data-plus-not-comparable', $html);
        $this->assertStringNotContainsString('data-plus-comparable', $html);
    }

    public function test_only_five_latest_exact_pair_meetings_are_shown_after_dedup_and_exclusions(): void
    {
        $context = $this->context();
        $rows = [];
        for ($index = 1; $index <= 8; $index++) $rows[] = $this->savedMatch($context, 'match:'.$index,
            ['date' => '2026-11-'.str_pad($index, 2, '0', STR_PAD_LEFT), 'event' => 'MEETING_'.$index,
                'players' => [$context['target']->id, $context['own']->id], 'winner_side' => 2, 'score' => '2-6 3-6']);
        $rows[] = $rows[7];
        $rows[] = $this->savedMatch($context, 'match:orange', ['rating_ball_type' => 'orange', 'event' => 'WRONG_POOL_EVENT']);
        $rows[] = $this->savedMatch($context, 'teamsheet:private', ['event' => 'PRIVATE_TEAMSHEET_EVENT']);
        $rows[] = $this->savedMatch($context, 'match:future', ['event' => 'FUTURE_EVENT', 'date' => '2026-12-02']);
        $rows[] = $this->savedMatch($context, 'match:unused', ['event' => 'UNUSED_EVENT', 'months' => 0]);
        $rows[] = $this->savedMatch($context, 'finish:1', ['event' => 'FINISH_ONLY_EVENT', 'kind' => 'finish']);
        $rows[] = $this->savedMatch($context, 'match:unrelated', ['event' => 'PRIVATE_OTHER_OPPONENT', 'players' => [$context['own']->id, 999999]]);
        $rows[] = $this->savedMatch($context, 'match:conflict', ['event' => 'CONFLICT_EVENT']);
        $rows[] = $this->savedMatch($context, 'match:conflict', ['event' => 'CONFLICT_EVENT', 'score' => '6-1 6-1']);
        $this->mockHistory($context, $rows);
        $html = $this->actingAs($context['actor'])->getJson($this->cardUrl($context))->assertOk()->json('html');
        $this->assertStringContainsString('8 recorded meetings', $html);
        $this->assertStringContainsString('8 wins for Selected Plus Player', $html);
        $this->assertSame(5, substr_count($html, '<time>'));
        $this->assertStringContainsString('6-2 6-3', $html);
        foreach (['MEETING_1', 'MEETING_2', 'MEETING_3', 'WRONG_POOL_EVENT', 'PRIVATE_TEAMSHEET_EVENT', 'FUTURE_EVENT',
            'UNUSED_EVENT', 'FINISH_ONLY_EVENT', 'PRIVATE_OTHER_OPPONENT', 'CONFLICT_EVENT'] as $excluded) $this->assertStringNotContainsString($excluded, $html);
    }

    public function test_missing_plus_schema_fails_closed_without_rating_or_history_reads(): void
    {
        $context = $this->context();
        Schema::partialMock()->shouldReceive('hasTable')->with('player_plus_orders')->andReturn(false);
        $this->mock(PlayerAbilitySnapshotStore::class)->shouldNotReceive('current');
        $this->mock(PlayerRatingHistoryService::class)->shouldNotReceive('recordSource');
        $this->actingAs($context['actor']);
        $this->assertPrivateResponse($this->getJson(route('public.draw.player-overview.context', $context['draw']))->assertForbidden());
        $this->assertPrivateResponse($this->getJson($this->cardUrl($context))->assertForbidden());
    }

    public function test_super_user_preview_is_explicit_published_only_and_does_not_load_personal_history(): void
    {
        $context = $this->context();
        Role::findOrCreate('super-user', 'web');
        $super = User::factory()->create()->assignRole('super-user');
        $this->mock(PlayerRatingHistoryService::class)->shouldNotReceive('recordSource');
        $url = route('public.draw.player-overview', ['draw' => $context['draw'], 'player' => $context['target']->id]);
        $this->actingAs($super)->getJson($url)->assertForbidden();
        $response = $this->getJson($url.'?preview=1')->assertOk();
        $this->assertStringContainsString('Super User preview', $response->json('html'));
        $context['draw']->update(['published' => false]);
        $this->getJson($url.'?preview=1')->assertNotFound();
    }
}
