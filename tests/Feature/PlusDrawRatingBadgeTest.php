<?php

namespace Tests\Feature;

use App\Models\{Category, CategoryEvent, CategoryEventRegistration, Draw, Event, EventType, Fixture, Player, PlayerPlusAccessOverride, PlayerPlusMembership, PlayerPlusOrder, Registration, SiteSetting, User};
use App\Services\Draw\FlexibleMonradService;
use App\Services\Performance\{PlayerAbilityRefreshState, PlayerAbilitySnapshotStore, PlayerRatingBadgeService, PlayerSharedAbilityService};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\{Blade, Bus, DB, File, Mail, Schema};
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class PlusDrawRatingBadgeTest extends TestCase
{
    use RefreshDatabase;

    private array $snapshot = ['reason' => null, 'ball_ratings' => [], 'snapshot_stale' => false, 'built_at' => 'Not yet updated'];

    protected function setUp(): void
    {
        parent::setUp();
        Bus::fake(); Mail::fake();
        $this->withoutMiddleware([\App\Http\Middleware\EnsureAgreementAccepted::class, \App\Http\Middleware\EnsurePlayerProfileUpdated::class]);
        $this->mock(PlayerAbilitySnapshotStore::class)->shouldReceive('current')->andReturnUsing(fn () => $this->snapshot);
    }

    private function participant(Draw $draw, string $name, float $score): array
    {
        $player = Player::factory()->create(['name' => $name, 'surname' => 'Fictional', 'userId' => 0]);
        $registration = Registration::factory()->create();
        $registration->players()->attach($player);
        CategoryEventRegistration::factory()->create(['category_event_id' => $draw->category_event_id, 'registration_id' => $registration->id,
            'payment_status_id' => 1, 'status' => 'active', 'withdrawn_at' => null]);
        $draw->registrations()->attach($registration);
        foreach (['standard' => $score, 'orange' => $score - 20, 'red' => $score - 30] as $stage => $value) {
            $this->snapshot['ball_ratings'][$stage]['ratings'][$player->id] = ['score' => $value, 'comparable' => true,
                'confidence_index' => 50, 'played' => 8, 'component' => 'private-comparison-component',
                'reason' => 'PRIVATE-ARTIFACT-SENTINEL', 'baseline_source' => ['private' => 'PRIVATE-ARTIFACT-SENTINEL'],
                'matches' => ['PRIVATE-ARTIFACT-SENTINEL']];
        }
        return [$player, $registration];
    }

    private function setupDraw(): array
    {
        $type = EventType::unguarded(fn () => EventType::firstOrCreate(['code' => 'plus-draw-individual'], ['name' => 'Individual', 'type' => EventType::INDIVIDUAL]));
        $event = Event::factory()->create(['published' => true, 'eventType' => $type->id]);
        $field = CategoryEvent::factory()->create(['event_id' => $event->id, 'category_id' => Category::factory()->create(['name' => 'U/12 Boys A'])->id]);
        $draw = Draw::factory()->create(['event_id' => $event->id, 'category_event_id' => $field->id, 'drawName' => 'Fictional draw', 'published' => true]);
        [$child, $childReg] = $this->participant($draw, 'Linked child', 61.2);
        [$opponent, $opponentReg] = $this->participant($draw, 'Actual opponent', 72.3);
        [$sibling, $siblingReg] = $this->participant($draw, 'Nonplus sibling', 83.4);
        [$future, $futureReg] = $this->participant($draw, 'Possible future opponent', 94.5);
        $mom = User::factory()->create(); $dad = User::factory()->create();
        $child->forceFill(['userId' => $mom->id])->save();
        $mom->players()->attach([$child->id, $sibling->id]);
        $dad->players()->attach($child);
        PlayerPlusAccessOverride::create(['player_id' => $child->id, 'mode' => 'grant', 'starts_at' => now()->subDay(), 'ends_at' => now()->addYear(), 'version' => 1]);
        $fixture = Fixture::factory()->create(['draw_id' => $draw->id, 'registration1_id' => $childReg->id, 'registration2_id' => $opponentReg->id]);
        Fixture::factory()->create(['draw_id' => $draw->id, 'registration1_id' => $siblingReg->id, 'registration2_id' => $futureReg->id]);
        Fixture::factory()->create(['draw_id' => $draw->id, 'round' => 2, 'registration1_id' => null, 'registration2_id' => null,
            'parent_fixture_id' => $fixture->id]);
        return compact('event', 'field', 'draw', 'child', 'opponent', 'sibling', 'future', 'childReg', 'opponentReg', 'siblingReg', 'futureReg', 'mom', 'dad', 'fixture');
    }

    private function requestBadges(array $data, array $ids = []): \Illuminate\Testing\TestResponse
    {
        return $this->getJson(route('backend.player-performance.badges').'?'.http_build_query(['draw_id' => $data['draw']->id,
            'players' => $ids ?: [$data['child']->id, $data['opponent']->id, $data['sibling']->id, $data['future']->id],
            'registrations' => [$data['childReg']->id, $data['opponentReg']->id, $data['siblingReg']->id, $data['futureReg']->id], 'fixtures' => [$data['fixture']->id]]));
    }

    private function export(string $name, string $content): void
    {
        if (getenv('CT_PLUS_DRAW_QA_HTML') !== '1') return;
        File::ensureDirectoryExists(storage_path('framework/testing/plus-draw-ratings'));
        file_put_contents(storage_path('framework/testing/plus-draw-ratings/'.$name), $content);
    }

    public function test_jta_ratings_require_the_signed_cape_account_plus_and_an_actual_match(): void
    {
        $data = $this->setupDraw();
        $data['field']->category->update(['name' => 'Orange ball']);
        $fixture = $data['fixture'];
        $fixture->update(['match_status' => 1]);
        \App\Models\FixtureResult::factory()->create(['fixture_id' => $fixture->id]);
        $unrelated = Fixture::where('registration1_id', $data['siblingReg']->id)->firstOrFail();
        $unrelated->update(['match_status' => 1]);
        \App\Models\FixtureResult::factory()->create(['fixture_id' => $unrelated->id]);

        $subject = str_repeat('a', 64);
        $accounts = app(\App\Services\Integrations\JtaPlusAccountLink::class);
        $token = User::factory()->create()->createToken('jta-test', ['jta-results:read'])->plainTextToken;
        $url = route('api.v1.integrations.jta.players.match-ratings', ['player' => $data['child']]);
        $payload = [
            'jta_subject' => $subject,
            'account_assertion' => $accounts->issue($data['mom'], $subject),
            'fixtures' => [$fixture->id, $unrelated->id],
        ];
        $this->withToken($token)->postJson($url, $payload)->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath("data.{$fixture->id}.pool", 'orange')
            ->assertJsonCount(2, "data.{$fixture->id}.players")
            ->assertJsonPath("data.{$fixture->id}.players.{$data['child']->id}.score", 41.2)
            ->assertJsonPath("data.{$fixture->id}.players.{$data['opponent']->id}.score", 52.3)
            ->assertDontSee('PRIVATE-ARTIFACT-SENTINEL');

        $this->postJson($url, array_replace($payload, ['jta_subject' => str_repeat('b', 64)]))->assertForbidden();
        $this->postJson($url, array_replace($payload, [
            'account_assertion' => $accounts->issue(User::factory()->create(), $subject),
        ]))->assertForbidden();
        unset($this->snapshot['ball_ratings']['orange']['ratings'][$data['opponent']->id]);
        $this->postJson($url, $payload)->assertOk()
            ->assertJsonMissingPath("data.{$fixture->id}.players.{$data['opponent']->id}");
        PlayerPlusAccessOverride::where('player_id', $data['child']->id)->update(['ends_at' => now()->subMinute()]);
        $this->postJson($url, $payload)->assertForbidden();
    }

    public function test_jta_link_consent_uses_signed_in_account_and_code_requires_verifier_and_is_single_use(): void
    {
        $secret = str_repeat('k', 64);
        config([
            'integrations.jta.plus_signing_key' => $secret,
            'integrations.jta.plus_callback' => 'https://jta.test/parent/matches/cape-tennis/callback',
        ]);
        $capeUser = User::factory()->create();
        $serviceToken = User::factory()->create()->createToken('jta-test', ['jta-results:read'])->plainTextToken;
        $state = str_repeat('a', 64);
        $subject = str_repeat('b', 64);
        $verifier = str_repeat('c', 64);
        $challenge = hash('sha256', $verifier);
        $expires = now()->addMinutes(5)->timestamp;
        $signature = hash_hmac('sha256', "jta-plus-link-v1:$subject:$state:$challenge:$expires", $secret);
        $consent = compact('state', 'subject', 'challenge', 'expires', 'signature');

        $route = route('integrations.jta.plus.confirm');
        $this->post($route, $consent)->assertRedirect(route('login'));
        $this->actingAs($capeUser)->get(route('integrations.jta.plus.consent', $consent))
            ->assertOk()->assertSee($capeUser->email)->assertSee('Link account');
        $this->post($route, array_replace($consent, ['subject' => str_repeat('d', 64)]))
            ->assertForbidden();
        $response = $this->post($route, $consent)->assertRedirect();
        $destination = parse_url($response->headers->get('Location'));
        $this->assertSame('jta.test', $destination['host']);
        parse_str($destination['query'], $query);
        $this->assertSame($state, $query['state']);
        $this->assertSame(['code', 'state'], array_keys($query));

        auth('web')->logout();
        app('auth')->forgetGuards();
        $url = route('api.v1.integrations.jta.plus.redeem');
        $payload = compact('state', 'subject', 'verifier') + ['code' => $query['code']];
        $this->withToken($serviceToken)->postJson($url, array_replace($payload, ['verifier' => str_repeat('e', 64)]))
            ->assertForbidden();
        $assertion = $this->postJson($url, $payload)->assertOk()->json('assertion');
        $this->assertSame($capeUser->id, app(\App\Services\Integrations\JtaPlusAccountLink::class)->resolve($assertion, $subject)->id);
        $this->postJson($url, $payload)->assertForbidden();

        $auditMetadata = \App\Models\AuditEvent::whereIn('route_name', [
            'integrations.jta.plus.confirm', 'api.v1.integrations.jta.plus.redeem',
        ])->pluck('metadata')->toJson();
        foreach ([$signature, $challenge, $query['code'], $verifier, $assertion] as $privateValue) {
            $this->assertStringNotContainsString($privateValue, $auditMetadata);
        }
    }

    public function test_rating_assets_reject_array_context_even_for_entitled_and_super_users(): void
    {
        $data = $this->setupDraw();
        Role::findOrCreate('super-user', 'web');
        $super = User::factory()->create()->assignRole('super-user');
        foreach ([$data['mom'], $super] as $actor) {
            $this->actingAs($actor);
            $html = view('draw.partials.player-rating-assets', ['draw' => ['id' => $data['draw']->id]])->render();
            $this->assertStringNotContainsString('CTPlayerRatingConfig', $html);
            $this->assertStringNotContainsString('player-rating-badges.js', $html);
        }
    }

    public function test_both_parents_receive_only_own_active_plus_player_and_actual_opponent_in_html_svg_and_mixed_lazy_batches(): void
    {
        $data = $this->setupDraw();
        $this->partialMock(PlayerAbilityRefreshState::class)->shouldNotReceive('status');
        $this->partialMock(PlayerSharedAbilityService::class)->shouldNotReceive('ballBadgeSnapshot');
        foreach ([$data['mom'], $data['dad']] as $actor) {
            $response = $this->actingAs($actor)->requestBadges($data)->assertOk();
            $ratings = $response->json('ratings');
            $this->assertSame(['ratings'], array_keys($response->json()));
            $this->assertSame(61.2, $ratings['p:'.$data['child']->id][0]['score']);
            $this->assertSame(72.3, $ratings['p:'.$data['opponent']->id][0]['score']);
            foreach (['p:'.$data['sibling']->id, 'p:'.$data['future']->id, 'r:'.$data['siblingReg']->id, 'r:'.$data['futureReg']->id] as $key) $this->assertArrayNotHasKey($key, $ratings);
            $this->assertStringStartsWith($data['opponent']->full_name.' · ', $ratings['r:'.$data['opponentReg']->id][0]['title']);
            foreach (['PRIVATE-ARTIFACT-SENTINEL', 'private-comparison-component', 'baseline_source', 'matches', 'snapshot_version'] as $private) $this->assertStringNotContainsString($private, $response->getContent());
            $html = Blade::render('<x-player-name :players="$players" :context="$draw" />', ['players' => collect([$data['child'], $data['opponent'], $data['sibling'], $data['future']]), 'draw' => $data['draw']]);
            $this->assertStringContainsString('61.2', $html); $this->assertStringContainsString('72.3', $html);
            $this->assertStringNotContainsString('data-rating-player="'.$data['future']->id.'"', $html);
            $this->assertStringNotContainsString('data-rating-player="'.$data['sibling']->id.'"', $html);
            $svg = Blade::render('<svg><text><x-player-rating :player-id="$child" :context="$draw" :svg="true" /><x-player-rating :player-id="$future" :context="$draw" :svg="true" /></text></svg>',
                ['child' => $data['child']->id, 'future' => $data['future']->id, 'draw' => $data['draw']]);
            $this->assertStringContainsString('61.2', $svg); $this->assertStringNotContainsString('94.5', $svg);
            $this->export('allowed.json', $response->getContent());
            $this->export('identities.html', '<html><body>'.$html.$svg.'</body></html>');
            $this->get(route('backend.player.profile', $data['opponent']->id))->assertForbidden();
        }
    }

    public function test_actual_known_later_opponents_are_allowed_but_feeders_hints_voids_and_withdrawn_members_are_not(): void
    {
        $data = $this->setupDraw();
        // Some legacy installations retain hint columns; they never establish an assigned opponent.
        if (!Schema::hasColumn('fixtures', 'hint_registration2_id')) Schema::table('fixtures', fn ($table) => $table->unsignedBigInteger('hint_registration2_id')->nullable());
        Fixture::factory()->create(['draw_id' => $data['draw']->id, 'registration1_id' => $data['childReg']->id,
            'registration2_id' => null, 'hint_registration2_id' => $data['futureReg']->id]);
        $this->actingAs($data['mom'])->requestBadges($data)->assertOk()->assertJsonMissingPath('ratings.p:'.$data['future']->id);
        Fixture::factory()->create(['draw_id' => $data['draw']->id, 'round' => 3, 'registration1_id' => $data['childReg']->id, 'registration2_id' => $data['futureReg']->id]);
        $this->requestBadges($data)->assertOk()->assertJsonPath('ratings.p:'.$data['future']->id.'.0.score', 94.5);
        CategoryEventRegistration::where('registration_id', $data['futureReg']->id)->update(['status' => 'withdrawn', 'withdrawn_at' => now()]);
        $this->requestBadges($data)->assertOk()->assertJsonMissingPath('ratings.p:'.$data['future']->id);
        $data['fixture']->update(['stage' => 'RR', 'round_robin_voided_registration_id' => $data['opponentReg']->id]);
        $this->requestBadges($data)->assertOk()->assertJsonMissingPath('ratings.p:'.$data['opponent']->id);
        $data['fixture']->delete();
        $this->requestBadges($data)->assertOk()->assertJsonPath('ratings.p:'.$data['child']->id.'.0.score', 61.2);
        CategoryEventRegistration::where('registration_id', $data['childReg']->id)->update(['status' => 'withdrawn', 'withdrawn_at' => now()]);
        $this->requestBadges($data)->assertForbidden();
    }

    public function test_no_other_draw_event_field_or_context_can_expand_the_allowed_rating_payload(): void
    {
        $data = $this->setupDraw(); $other = $this->setupDraw();
        $this->actingAs($data['mom']);
        $url = route('backend.player-performance.badges');
        $this->getJson($url.'?'.http_build_query(['draw_id' => $data['draw']->id, 'players' => [$other['child']->id],
            'registrations' => [$other['childReg']->id], 'fixtures' => [$other['fixture']->id]]))->assertOk()->assertExactJson(['ratings' => []]);
        $this->getJson($url.'?'.http_build_query(['draw_id' => $other['draw']->id, 'players' => [$other['child']->id]]))->assertForbidden();
        foreach ([[], ['category_event_id' => $data['field']->id], ['category_id' => $data['field']->category_id]] as $context) {
            $this->getJson($url.'?'.http_build_query($context + ['players' => [$data['opponent']->id]]))->assertForbidden();
        }
        $this->getJson($url.'?'.http_build_query(['draw_id' => $data['draw']->id, 'category_id' => $data['field']->category_id]))->assertUnprocessable();
        $data['draw']->update(['category_event_id' => $other['field']->id]);
        $this->requestBadges($data)->assertForbidden();
    }

    public function test_nonplus_siblings_unrelated_members_sponsors_expiry_suspension_and_unlink_do_not_grant_draw_ratings(): void
    {
        $data = $this->setupDraw(); $other = $this->setupDraw();
        $this->actingAs($other['mom'])->requestBadges($data)->assertForbidden();
        $sponsor = User::factory()->create();
        $order = PlayerPlusOrder::create(['player_id' => $data['child']->id, 'user_id' => $sponsor->id, 'request_token' => (string) \Illuminate\Support\Str::uuid(),
            'price_cents' => 69900, 'status' => 'completed', 'pay_status' => true, 'payfast_paid' => true, 'activated_at' => now(), 'expires_at' => now()->addDay()]);
        PlayerPlusMembership::create(['player_id' => $data['child']->id, 'order_id' => $order->id, 'starts_at' => now()->subDay(), 'ends_at' => now()->subSecond()]);
        $this->actingAs($sponsor)->requestBadges($data)->assertForbidden();
        PlayerPlusAccessOverride::where('player_id', $data['child']->id)->update(['ends_at' => now()->subSecond()]);
        $this->actingAs($data['mom'])->requestBadges($data)->assertForbidden();
        PlayerPlusMembership::where('player_id', $data['child']->id)->update(['ends_at' => now()->addYear()]);
        $this->requestBadges($data)->assertOk();
        PlayerPlusAccessOverride::where('player_id', $data['child']->id)->update(['mode' => 'suspended', 'ends_at' => now()->addYear()]);
        $this->requestBadges($data)->assertForbidden();
        PlayerPlusAccessOverride::where('player_id', $data['child']->id)->delete();
        $this->actingAs($data['dad'])->requestBadges($data)->assertOk();
        $this->deleteJson(route('backend.user.players.destroy', [$data['dad'], $data['child']]))->assertOk();
        $this->requestBadges($data)->assertForbidden();
        auth()->logout();
        $this->requestBadges($data)->assertUnauthorized();
    }

    public function test_doubles_only_show_linked_plus_anchors_and_the_actual_opposite_side_not_the_unlinked_partner(): void
    {
        $data = $this->setupDraw();
        $data['childReg']->players()->attach($data['sibling']);
        $this->actingAs($data['mom']);
        $response = $this->requestBadges($data)->assertOk();
        $this->assertCount(1, $response->json('ratings.r:'.$data['childReg']->id));
        $response->assertJsonMissingPath('ratings.p:'.$data['sibling']->id);
        $data['opponentReg']->players()->attach($data['future']);
        $response = $this->requestBadges($data)->assertOk();
        $this->assertCount(2, $response->json('ratings.r:'.$data['opponentReg']->id));
        $response->assertJsonPath('ratings.p:'.$data['future']->id.'.0.score', 94.5);
    }

    public function test_unpublished_cancelled_team_and_missing_schema_contexts_fail_closed_and_sales_pause_does_not_revoke_existing_access(): void
    {
        $data = $this->setupDraw(); $this->actingAs($data['mom']);
        SiteSetting::set(\App\Services\Performance\PlayerRatingAccess::SETTING, '0');
        $this->requestBadges($data)->assertOk();
        $data['draw']->update(['published' => false]); $this->requestBadges($data)->assertForbidden();
        $data['draw']->update(['published' => true]);
        $data['event']->update(['published' => false]); $this->requestBadges($data)->assertForbidden();
        $data['event']->update(['published' => true]);
        DB::table('category_events')->where('id', $data['field']->id)->update(['cancelled_at' => now()]); $this->requestBadges($data)->assertForbidden();
        DB::table('category_events')->where('id', $data['field']->id)->update(['cancelled_at' => null]);
        DB::table('eventtypes')->where('id', $data['event']->eventType)->update(['type' => EventType::TEAM]); $this->requestBadges($data)->assertForbidden();
        DB::table('eventtypes')->where('id', $data['event']->eventType)->update(['type' => EventType::INDIVIDUAL]);
        $data['draw']->update(['team_scoring_rules' => ['singles' => 1]]); $this->requestBadges($data)->assertForbidden();
        $data['draw']->update(['team_scoring_rules' => null, 'category_event_id' => null]); $this->requestBadges($data)->assertForbidden();
        $data['draw']->update(['category_event_id' => $data['field']->id]);
        Schema::shouldReceive('hasTable')->andReturnUsing(fn ($table) => !in_array($table, ['player_plus_memberships', 'player_plus_orders'], true));
        $this->requestBadges($data)->assertForbidden();
    }

    public function test_exact_draw_ball_pool_only_and_invalid_or_stale_artifacts_retain_honest_qualification(): void
    {
        $data = $this->setupDraw(); $this->actingAs($data['mom']);
        $this->requestBadges($data)->assertOk()->assertJsonPath('ratings.p:'.$data['child']->id.'.0.ball_type', 'standard');
        $forged = clone $data['draw'];
        $forged->setRelation('categoryEvent', new CategoryEvent(['event_id' => $data['event']->id]));
        $this->assertSame('standard', app(PlayerRatingBadgeService::class)->forPlayer($data['child']->id, $forged)['ball_type']);
        unset($this->snapshot['ball_ratings']['standard']['ratings'][$data['opponent']->id]);
        $this->requestBadges($data)->assertOk()->assertJsonMissingPath('ratings.p:'.$data['opponent']->id);
        $this->snapshot['snapshot_stale'] = true;
        $this->requestBadges($data)->assertOk()->assertJsonPath('ratings.p:'.$data['child']->id.'.0.snapshot_stale', true);
        $this->snapshot['reason'] = 'PRIVATE-ARTIFACT-SENTINEL';
        $this->requestBadges($data)->assertOk()->assertExactJson(['ratings' => []]);
        $this->snapshot['reason'] = null;
        $data['field']->category->update(['name' => 'Orange ball']);
        $this->requestBadges($data)->assertOk()->assertJsonPath('ratings.p:'.$data['child']->id.'.0.ball_type', 'orange')
            ->assertJsonPath('ratings.p:'.$data['child']->id.'.0.score', 41.2);
        $this->mock(\App\Services\Performance\BallRatingContext::class)->shouldReceive('stage')->andReturn(null);
        $this->requestBadges($data)->assertForbidden();
    }

    public function test_public_monrad_html_and_live_state_are_private_and_never_embed_the_draws_entire_rating_map(): void
    {
        $data = $this->setupDraw();
        Role::findOrCreate('admin', 'web');
        $admin = User::factory()->create()->assignRole('admin');
        DB::table('event_admins')->insert(['event_id' => $data['event']->id, 'user_id' => $admin->id]);
        $this->actingAs($admin);
        $data['draw']->drawFixtures()->delete();
        $data['draw']->update(['published' => false]);
        $data['draw']->settings()->create(['workflow' => 'custom_monrad', 'num_sets' => 1]);
        $draft = ['size' => 4, 'slots' => []];
        foreach (['aa', 'ab', 'ba', 'bb'] as $index => $slot) $draft['slots'][$slot] = ['type' => 'player', 'id' => [$data['childReg'], $data['opponentReg'], $data['siblingReg'], $data['futureReg']][$index]->id];
        $monrad = app(FlexibleMonradService::class);
        $monrad->save($data['draw'], $draft, 0); $monrad->generate($data['draw'], 1); $monrad->publish($data['draw'], 2, true);
        $response = $this->actingAs($data['mom'])->get(route('public.flexible-monrad.show', $data['draw']))->assertOk()
            ->assertSee('CTPlayerRatingConfig')->assertDontSee('PRIVATE-ARTIFACT-SENTINEL')->assertDontSee('private-comparison-component');
        $this->assertStringContainsString('private', $response->headers->get('Cache-Control'));
        $this->assertStringContainsString('no-store', $response->headers->get('Cache-Control'));
        $this->assertStringContainsString('Cookie', $response->headers->get('Vary'));
        $live = $this->getJson(route('public.flexible-monrad.live', $data['draw']))->assertOk()->assertDontSee('PRIVATE-ARTIFACT-SENTINEL');
        $this->assertStringNotContainsString('"score":94.5', $live->getContent());
        $this->export('monrad.html', $response->getContent());
        $this->export('allowed.json', $this->requestBadges($data)->assertOk()->getContent());
        $context = $this->getJson(route('public.draw.player-overview.context', $data['draw']))->assertOk();
        $this->assertEqualsCanonicalizing([$data['child']->id, $data['opponent']->id], array_column($context->json('participants'), 'id'));
        $this->export('overview-context.json', $context->getContent());
        $card = $this->getJson(route('public.draw.player-overview', ['draw' => $data['draw'], 'player' => $data['opponent']->id, 'selected_player' => $data['child']->id]))->assertOk();
        $this->export('overview-card.json', $card->getContent());
        Role::findOrCreate('super-user', 'web'); $admin->assignRole('super-user');
        $this->actingAs($admin);
        $this->export('admin-monrad.html', $this->get(route('public.flexible-monrad.show', $data['draw']))->assertOk()->getContent());
        $this->export('admin-badges.json', $this->requestBadges($data)->assertOk()->getContent());
        $this->export('admin-context.json', $this->getJson(route('public.draw.player-overview.context', $data['draw']))->assertOk()->getContent());
        $this->export('admin-card.json', $this->getJson(route('public.draw.player-overview', ['draw' => $data['draw'], 'player' => $data['opponent']->id, 'preview' => 1]))->assertOk()->getContent());
        auth()->logout();
        $guest = $this->get(route('public.flexible-monrad.show', $data['draw']))->assertOk()->assertDontSee('CTPlayerRatingConfig');
        $this->export('guest-monrad.html', $guest->getContent());
    }

    public function test_guest_draw_offers_an_explicit_matchup_preview_without_preloading_real_ratings(): void
    {
        $data = $this->setupDraw();
        Role::findOrCreate('admin', 'web');
        $admin = User::factory()->create()->assignRole('admin');
        DB::table('event_admins')->insert(['event_id' => $data['event']->id, 'user_id' => $admin->id]);
        $this->actingAs($admin);
        $data['draw']->drawFixtures()->delete();
        $data['draw']->update(['published' => false]);
        $data['draw']->settings()->create(['workflow' => 'custom_monrad', 'num_sets' => 1]);
        $draft = ['size' => 4, 'slots' => []];
        foreach (['aa', 'ab', 'ba', 'bb'] as $index => $slot) $draft['slots'][$slot] = ['type' => 'player', 'id' => [$data['childReg'], $data['opponentReg'], $data['siblingReg'], $data['futureReg']][$index]->id];
        $monrad = app(FlexibleMonradService::class);
        $monrad->save($data['draw'], $draft, 0); $monrad->generate($data['draw'], 1); $monrad->publish($data['draw'], 2, true);
        auth()->logout();
        $response = $this->get(route('public.flexible-monrad.show', $data['draw']))->assertOk()
            ->assertSee('Plus+ · Click here')->assertSee('View this matchup')->assertDontSee('57.2')->assertDontSee('63.4')
            ->assertSee('benefits you get when you subscribe to Player Plus')
            ->assertSee('assigned opponents in published individual draws')
            ->assertSee('Create free account')->assertSee('Registration alone does not unlock them.')
            ->assertDontSee('CTPlayerRatingConfig')->assertDontSee('data-plus-draw-overview')->assertDontSee('PRIVATE-ARTIFACT-SENTINEL')
            ->assertDontSee('/player-overview/context')->assertDontSee('61.2')->assertDontSee('72.3');
        $this->getJson(route('public.draw.player-overview.context', $data['draw']))->assertUnauthorized();
        $this->getJson(route('public.draw.player-overview', ['draw' => $data['draw'], 'player' => $data['opponent']->id]))->assertUnauthorized();
        $this->export('guest-demo.html', $response->getContent());
        $nonPlus = User::factory()->create();
        $nonPlus->players()->attach($data['sibling']);
        $linkedPreview = $this->actingAs($nonPlus)->get(route('public.flexible-monrad.show', $data['draw']))->assertOk()
            ->assertSee('data-plus-demo-open')->assertSee('"inline":', false)
            ->assertDontSee('data-plus-draw-overview')->assertDontSee('CTPlayerRatingConfig')
            ->assertDontSee('61.2')->assertDontSee('72.3')->assertDontSee('83.4')->assertDontSee('94.5');
        $this->assertStringContainsString('private', $linkedPreview->headers->get('Cache-Control'));
        $this->assertStringContainsString('no-store', $linkedPreview->headers->get('Cache-Control'));
        $this->export('linked-nonplus-demo.html', $linkedPreview->getContent());
        $this->actingAs($data['mom'])->get(route('public.flexible-monrad.show', $data['draw']))->assertOk()
            ->assertSee('data-plus-draw-overview')->assertSee('Plus details')->assertDontSee('data-plus-demo-open');
        $outsider = User::factory()->create();
        $this->actingAs($outsider)->get(route('public.flexible-monrad.show', $data['draw']))->assertOk()
            ->assertSee('data-plus-demo-open')->assertDontSee('data-plus-draw-overview')->assertDontSee('Create free account');
        $this->getJson(route('public.draw.player-overview.context', $data['draw']))->assertForbidden();
    }

    public function test_public_demo_is_withheld_for_private_draft_team_mismatched_and_schedule_preview_contexts(): void
    {
        $data = $this->setupDraw();
        $demo = app(\App\Services\Performance\PublishedDrawPlusDemo::class);
        $this->assertTrue($demo->available($data['draw']));
        $data['draw']->published = false;
        $this->assertFalse($demo->available($data['draw']));
        $data['draw']->published = true;
        $pdfRoute = new \Illuminate\Routing\Route('GET', '/fictional-draw-pack', fn () => null);
        $pdfRoute->name('headoffice.printDrawsPdf');
        request()->setRouteResolver(fn () => $pdfRoute);
        $this->assertFalse($demo->available($data['draw']));
        request()->setRouteResolver(fn () => null);
        request()->attributes->set('public_schedule_preview', true);
        $this->assertFalse($demo->available($data['draw']));
        request()->attributes->remove('public_schedule_preview');
        $data['event']->update(['published' => false]);
        $this->assertFalse($demo->available($data['draw']));
        $data['event']->update(['published' => true]);
        $data['draw']->team_format_snapshot = ['format' => 'team'];
        $this->assertFalse($demo->available($data['draw']));
        $data['draw']->team_format_snapshot = null;
        $data['draw']->categoryEvent->cancelled_at = now();
        $this->assertFalse($demo->available($data['draw']));
        $data['draw']->categoryEvent->cancelled_at = null;
        $data['draw']->categoryEvent->event_id = $data['event']->id + 1;
        $this->assertFalse($demo->available($data['draw']));
    }

    public function test_existing_overview_context_and_direct_card_are_scoped_to_each_selected_draw_anchor_before_history_reads(): void
    {
        $data = $this->setupDraw();
        $outside = $this->setupDraw();
        $historyCalls = 0;
        $this->mock(\App\Services\Performance\PlayerRatingHistoryService::class)->shouldReceive('recordSource')->andReturnUsing(function () use (&$historyCalls) {
            $historyCalls++;
            return ['reason' => 'Saved history unavailable.'];
        });
        $this->mock(\App\Services\Performance\PublishedPlayerRecentResults::class)->shouldReceive('forPlayer')->andReturn([]);
        $this->actingAs($data['mom']);
        $context = $this->getJson(route('public.draw.player-overview.context', $data['draw']))->assertOk();
        $this->assertEqualsCanonicalizing([$data['child']->id, $data['opponent']->id], array_column($context->json('participants'), 'id'));
        $this->assertSame([$data['child']->id], array_column($context->json('players'), 'id'));
        $this->assertSame(0, $historyCalls);
        $url = fn ($target, $selected) => route('public.draw.player-overview', ['draw' => $data['draw'], 'player' => $target->id, 'selected_player' => $selected->id]);
        $this->getJson($url($data['opponent'], $data['child']))->assertOk();
        $this->assertSame(1, $historyCalls);
        $this->getJson($url($data['future'], $data['child']))->assertNotFound();
        $this->getJson($url($data['opponent'], $data['sibling']))->assertForbidden();
        $this->getJson($url($data['opponent'], $outside['child']))->assertForbidden();
        $this->assertSame(1, $historyCalls);
        PlayerPlusAccessOverride::create(['player_id' => $data['sibling']->id, 'mode' => 'grant', 'starts_at' => now()->subDay(), 'ends_at' => now()->addYear(), 'version' => 1]);
        $this->export('multi-context.json', $this->getJson(route('public.draw.player-overview.context', $data['draw']))->assertOk()->getContent());
        $this->export('multi-badges.json', $this->requestBadges($data)->assertOk()->getContent());
        $this->getJson($url($data['future'], $data['child']))->assertNotFound();
        $this->export('multi-card.json', $this->getJson($url($data['future'], $data['sibling']))->assertOk()->getContent());
        $this->actingAs($outside['mom'])->getJson(route('public.draw.player-overview.context', $data['draw']))->assertForbidden();
        $this->getJson($url($data['opponent'], $outside['child']))->assertForbidden();
    }
}
