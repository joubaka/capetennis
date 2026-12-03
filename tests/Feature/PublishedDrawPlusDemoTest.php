<?php

namespace Tests\Feature;

use App\Models\{Category, CategoryEvent, CategoryEventRegistration, Draw, Event, EventType, Fixture, Player, Registration, User};
use App\Services\Performance\{PlayerAbilitySnapshotStore, PublishedDrawPlusDemo};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\{Bus, Cache, Mail};
use Tests\TestCase;

class PublishedDrawPlusDemoTest extends TestCase
{
    use RefreshDatabase;
    private array $snapshot;
    private array $data;

    protected function setUp(): void
    {
        parent::setUp(); Mail::fake(); Bus::fake();
        $cachePath = storage_path('framework/testing/plus-real-demo-cache-'.getmypid());
        config(['cache.stores.file.path'=>$cachePath, 'cache.stores.file.lock_path'=>$cachePath.'/locks']);
        Cache::purge('file');
        $this->withServerVariables(['REMOTE_ADDR' => '192.0.2.'.random_int(1, 250)]);
        $this->data = $this->draw();
        $this->snapshot = ['reason' => null, 'snapshot_as_of' => '2026-12-03', 'snapshot_stale' => true, 'PRIVATE_SECRET' => 'PRIVATE_SENTINEL',
            'ball_ratings' => ['standard' => ['reference_component' => 'private-component', 'ratings' => []], 'orange' => ['ratings' => []]]];
        foreach ($this->data['players'] as $i => $player) {
            $this->snapshot['ball_ratings']['standard']['ratings'][$player->id] = ['score' => 60.1 + $i, 'confidence_index' => 50,
                'comparable' => true, 'component' => 'private-component', 'matches' => ['PRIVATE_SENTINEL']];
            $this->snapshot['ball_ratings']['orange']['ratings'][$player->id] = ['score' => 40.1 + $i, 'confidence_index' => 10, 'comparable' => false];
        }
        $this->mock(PlayerAbilitySnapshotStore::class)->shouldReceive('current')->andReturnUsing(fn () => $this->snapshot);
    }

    private function draw(): array
    {
        $type = EventType::unguarded(fn () => EventType::firstOrCreate(['code' => 'guest-demo-singles'], ['name' => 'Singles', 'type' => EventType::INDIVIDUAL]));
        $event = Event::factory()->create(['published' => true, 'eventType' => $type->id]);
        $field = CategoryEvent::factory()->create(['event_id' => $event->id, 'category_id' => Category::factory()->create(['name' => 'U12 Boys A'])->id]);
        $draw = Draw::factory()->create(['event_id' => $event->id, 'category_event_id' => $field->id, 'published' => true, 'drawName' => 'Public singles']);
        $players = []; $registrations = [];
        foreach (['First', 'Second', 'Third', 'Fourth'] as $name) {
            $players[] = $player = Player::factory()->create(['name' => $name, 'surname' => 'Public', 'email' => 'PRIVATE_CONTACT@example.test']);
            $registrations[] = $registration = Registration::factory()->create(); $registration->players()->attach($player);
            $draw->registrations()->attach($registration);
            CategoryEventRegistration::factory()->create(['category_event_id' => $field->id, 'registration_id' => $registration->id,
                'status' => 'active', 'payment_status_id' => 1, 'withdrawn_at' => null]);
        }
        $fixture = Fixture::factory()->create(['draw_id' => $draw->id, 'match_nr' => 1, 'registration1_id' => $registrations[0]->id, 'registration2_id' => $registrations[1]->id]);
        $other = Fixture::factory()->create(['draw_id' => $draw->id, 'match_nr' => 2, 'registration1_id' => $registrations[2]->id, 'registration2_id' => $registrations[3]->id]);
        return compact('event', 'field', 'draw', 'players', 'registrations', 'fixture', 'other');
    }

    private function preview(?Fixture $fixture = null, ?Draw $draw = null)
    {
        return $this->postJson(route('public.draw.plus-demo', $draw ?? $this->data['draw']), ['fixture_id' => ($fixture ?? $this->data['fixture'])->id]);
    }

    public function test_inline_choices_identify_only_an_assigned_opponent_of_a_verified_linked_player_without_plus(): void
    {
        $actor = User::factory()->create();
        $actor->players()->attach($this->data['players'][0]);
        $this->actingAs($actor);
        $service = app(PublishedDrawPlusDemo::class);
        $choices = $service->choices($this->data['draw']);
        $this->assertCount(2, $choices);
        $this->assertSame(['player_id' => $this->data['players'][1]->id,
            'registration_id' => $this->data['registrations'][1]->id], $choices[0]['inline']);
        $this->assertArrayNotHasKey('inline', $choices[1]);
        $this->assertStringNotContainsString('score', json_encode($choices));
        $this->assertStringNotContainsString('PRIVATE_CONTACT', json_encode($choices));
        $this->assertDatabaseCount('player_plus_memberships', 0);

        $this->data['fixture']->update(['stage' => 'RR', 'round_robin_voided_registration_id' => $this->data['registrations'][0]->id]);
        $this->assertSame([], array_values(array_filter($service->choices($this->data['draw']), fn ($choice) => isset($choice['inline']))));
        $this->data['fixture']->update(['round_robin_voided_registration_id' => null]);
        $entry = CategoryEventRegistration::where('category_event_id', $this->data['field']->id)
            ->where('registration_id', $this->data['registrations'][1]->id)->firstOrFail();
        $entry->update(['status' => 'withdrawn', 'withdrawn_at' => now()]);
        $this->assertSame([], array_values(array_filter($service->choices($this->data['draw']), fn ($choice) => isset($choice['inline']))));
        $entry->update(['status' => 'active', 'withdrawn_at' => null]);

        $actor->players()->attach($this->data['players'][1]);
        $this->assertArrayNotHasKey('inline', $service->choices($this->data['draw'])[0], 'Two linked players never produce an own-player action.');
        $this->actingAs(User::factory()->create());
        foreach ($service->choices($this->data['draw']) as $choice) $this->assertArrayNotHasKey('inline', $choice);
        auth()->logout();
        foreach ($service->choices($this->data['draw']) as $choice) $this->assertArrayNotHasKey('inline', $choice);
    }

    public function test_guest_receives_only_two_real_same_pool_summaries_once_and_no_record_mutations(): void
    {
        $counts = [];
        foreach (['players', 'fixtures', 'wallet_transactions', 'player_plus_memberships', 'user_players'] as $table) $counts[$table] = \Illuminate\Support\Facades\DB::table($table)->count();
        $response = $this->preview()->assertOk()->assertJsonPath('state', 'preview')->assertJsonCount(2, 'matchup.players')
            ->assertJsonPath('matchup.players.0.name', 'First Public')->assertJsonPath('matchup.players.0.score', 60.1)
            ->assertJsonPath('matchup.players.1.score', 61.1)->assertJsonPath('matchup.pool', 'Green/Yellow ball')->assertJsonPath('matchup.stale', true);
        $this->assertSame(['state', 'matchup'], array_keys($response->json()));
        $this->assertSame(['players','pool','label','as_of','stale'], array_keys($response->json('matchup')));
        foreach (['PRIVATE_SENTINEL','PRIVATE_CONTACT','private-component','Third Public','Fourth Public'] as $secret) $response->assertDontSee($secret);
        $this->assertStringContainsString('no-store', $response->headers->get('Cache-Control'));
        $this->preview()->assertExactJson(['state' => 'used']);
        $this->preview($this->data['other'])->assertExactJson(['state' => 'used']);
        foreach ($counts as $table => $count) $this->assertDatabaseCount($table, $count);
        $otherDraw = $this->draw(); $this->preview($otherDraw['fixture'], $otherDraw['draw'])->assertExactJson(['state' => 'used']);
        // Check counts before the deliberately created second draw, preserving every existing row.
        foreach (['wallet_transactions','player_plus_memberships','user_players'] as $table) $this->assertDatabaseCount($table, $counts[$table]);
        Mail::assertNothingSent(); Bus::assertNothingDispatched();
    }

    public function test_atomic_file_marker_stops_a_stale_session_replaying_the_preview(): void
    {
        $request = \Illuminate\Http\Request::create('/draws/'.$this->data['draw']->id.'/plus-demo', 'POST');
        $session = new \Illuminate\Session\Store('preview-test', new \Illuminate\Session\ArraySessionHandler(120));
        $session->start(); $request->setLaravelSession($session);
        $service = app(PublishedDrawPlusDemo::class);
        $this->assertSame('preview', $service->preview($request, $this->data['draw']->id, $this->data['fixture']->id)['state']);
        $session->forget(PublishedDrawPlusDemo::SESSION_USED);
        $this->assertSame(['state'=>'used'], $service->preview($request, $this->data['draw']->id, $this->data['other']->id));
    }

    public function test_missing_invalid_and_unavailable_ratings_do_not_consume_or_substitute_another_pool(): void
    {
        $id = $this->data['players'][1]->id;
        $valid = $this->snapshot['ball_ratings']['standard']['ratings'][$id];
        foreach ([null, ['score' => 101], ['score' => 'not-a-number']] as $rating) {
            $this->snapshot['ball_ratings']['standard']['ratings'][$id] = $rating;
            $this->preview()->assertStatus(422)->assertJsonMissingPath('matchup');
            $this->assertFalse(app(PublishedDrawPlusDemo::class)->used(request()));
        }
        $this->snapshot['ball_ratings']['standard']['ratings'][$id] = $valid;
        $this->preview()->assertOk()->assertJsonPath('state','preview');
    }

    public function test_orange_preview_uses_orange_scores_and_keeps_suggested_qualifications(): void
    {
        $this->data['field']->category->update(['name' => 'Orange ball']);
        $this->preview()->assertOk()->assertJsonPath('matchup.pool','Orange ball')->assertJsonPath('matchup.players.0.score',40.1)
            ->assertJsonPath('matchup.players.0.suggested',true)->assertJsonPath('matchup.players.0.local',true);
    }

    public function test_cross_draw_void_unresolved_withdrawn_and_doubles_requests_do_not_consume(): void
    {
        $other = $this->draw(); $this->preview($other['fixture'])->assertNotFound();
        $fixture = $this->data['fixture'];
        $fixture->update(['stage' => 'RR', 'round_robin_voided_registration_id' => $this->data['registrations'][0]->id]); $this->preview()->assertStatus(422);
        $fixture->update(['round_robin_voided_registration_id' => null, 'registration2_id' => null]); $this->preview()->assertStatus(422);
        $fixture->update(['registration2_id' => $this->data['registrations'][1]->id]);
        $entry = CategoryEventRegistration::where('registration_id',$this->data['registrations'][1]->id)->first();
        $entry->update(['status'=>'withdrawn','withdrawn_at'=>now()]); $this->preview()->assertStatus(422);
        \Illuminate\Support\Facades\DB::table('category_event_registrations')->where('id',$entry->id)->update(['status'=>'active','withdrawn_at'=>null]);
        $this->data['registrations'][1]->players()->attach($this->data['players'][2]); $this->preview()->assertStatus(422);
        $this->data['registrations'][1]->players()->detach($this->data['players'][2]);
        $this->preview()->assertOk()->assertJsonPath('state','preview');
    }

    public function test_draft_private_cancelled_and_explicit_doubles_contexts_are_unavailable(): void
    {
        $draw = $this->data['draw'];
        $draw->update(['published'=>false]); $this->preview()->assertNotFound(); $draw->update(['published'=>true]);
        $this->data['event']->update(['published'=>false]); $this->preview()->assertNotFound(); $this->data['event']->update(['published'=>true]);
        $this->data['field']->update(['cancelled_at'=>now()]); $this->preview()->assertNotFound(); $this->data['field']->update(['cancelled_at'=>null]);
        $draw->update(['drawName'=>'Mixed Doubles']); $this->preview()->assertNotFound(); $draw->update(['drawName'=>'Public singles']);
        $this->preview()->assertOk()->assertJsonPath('state','preview');
    }

    public function test_signed_in_unlinked_viewer_gets_only_the_same_once_off_exception(): void
    {
        $this->actingAs(User::factory()->create());
        $this->preview()->assertOk()->assertJsonPath('state','preview');
        $this->preview()->assertExactJson(['state'=>'used']);
        $this->getJson(route('public.draw.player-overview.context',$this->data['draw']))->assertForbidden();
    }

    public function test_monrad_orphan_fixture_and_outside_published_membership_do_not_consume(): void
    {
        $data = $this->data;
        $record = $data['draw']->flexibleMonrad()->create(['revision'=>1, 'draft'=>[],
            'graph'=>['players'=>array_map(fn ($row) => $row->id,$data['registrations'])],
            'fixture_map'=>['opening'=>$data['fixture']->id]]);
        $this->preview($data['other'])->assertNotFound();
        $record->update(['graph'=>['players'=>[$data['registrations'][0]->id]]]);
        $this->preview()->assertStatus(422);
        $record->update(['graph'=>['players'=>array_map(fn ($row) => $row->id,$data['registrations'])]]);
        $this->preview()->assertOk()->assertJsonPath('state','preview');
    }

    public function test_endpoint_requires_post_and_csrf_and_does_not_consume_on_rejection(): void
    {
        $url = route('public.draw.plus-demo',$this->data['draw']);
        $this->getJson($url)->assertStatus(405);
        $this->app->instance('env','production');
        $this->postJson($url,['fixture_id'=>$this->data['fixture']->id])->assertStatus(419);
        $this->app->instance('env','testing');
        $this->preview()->assertOk()->assertJsonPath('state','preview');
    }

    public function test_persistent_rate_limit_returns_no_ratings_and_does_not_consume(): void
    {
        $ip = '192.0.2.251'; $this->withServerVariables(['REMOTE_ADDR'=>$ip]);
        $limiter = new \Illuminate\Cache\RateLimiter(Cache::store('file'));
        $key = 'plus-demo-rate:testing:'.hash('sha256',$ip); $limiter->clear($key);
        for ($i=0;$i<60;$i++) $limiter->hit($key,60);
        $this->preview()->assertStatus(429)->assertJsonMissingPath('matchup');
        $limiter->clear($key);
        $this->preview()->assertOk()->assertJsonPath('state','preview');
    }
}
