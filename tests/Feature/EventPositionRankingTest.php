<?php

namespace Tests\Feature;

use App\Models\{Category, CategoryEvent, Draw, Event, EventConvenor, EventPositionRanking, Fixture, FlexibleMonradDraw, Player, Registration, User};
use App\Services\Ranking\EventPositionRankingService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\{Cache, DB};
use Tests\TestCase;

class EventPositionRankingTest extends TestCase
{
    use RefreshDatabase;

    private function campForRanking($draws): array
    {
        \Spatie\Permission\Models\Role::findOrCreate('super-user', 'web');
        $actor = User::factory()->create()->assignRole('super-user');
        DB::table('eventtypes')->insert(['id' => 2000, 'name' => 'Camp', 'type' => 3]);
        $event = Event::factory()->create(['eventType' => 2000, 'name' => 'Fictional Camp and Capping', 'start_date' => '2027-01-16', 'end_date' => '2027-01-16', 'published' => false, 'signUp' => false]);
        $plan = \App\Models\PracticeCampPlan::create(['event_id' => $event->id, 'camp_key' => 'fictional-camp-'.$event->id,
            'created_by' => $actor->id, 'updated_by' => $actor->id, 'revision' => (string) \Illuminate\Support\Str::uuid(), 'candidates' => []]);
        $mapping = []; $rules = [];
        foreach ($draws as $draw) {
            $division = CategoryEvent::factory()->create(['event_id' => $event->id, 'category_id' => $draw->categoryEvent->category_id, 'entry_fee' => 450]);
            $mapping[$draw->id] = $division->id;
            $rules[$division->id] = ['min_age' => 11, 'max_age' => 11, 'gender' => 1];
        }
        Player::query()->update(['dateOfBirth' => '2016-05-01', 'gender' => 1]);
        \App\Models\CampConfiguration::create(['event_id' => $event->id, 'method' => 'invitation_only', 'divisions' => $rules,
            'participation_fees' => ['camp' => 45000, 'capping' => 25000, 'both' => 70000],
            'programme' => ['morning_start' => '09:00', 'morning_end' => '12:00', 'afternoon_start' => '13:30', 'afternoon_end' => '16:00', 'capping_start' => '17:00'],
            'revision' => (string) \Illuminate\Support\Str::uuid(), 'updated_by' => $actor->id]);
        return [$actor, $plan, $mapping];
    }

    public function test_camp_ranking_import_uses_exact_public_top20_with_gaps_and_atomic_review_without_sending(): void
    {
        \Illuminate\Support\Facades\Mail::fake(); \Illuminate\Support\Facades\Bus::fake();
        [$source, $draws] = $this->sources(2); $ranking = $this->ranking($source, $draws);
        [$actor, $plan, $mapping] = $this->campForRanking($draws);
        $service = app(\App\Services\Camps\CampRankingNominations::class);
        $preview = $service->preview($actor, $plan, $ranking, $mapping);
        $this->assertCount(34, $preview['rows']); // 17 per division: missing positions 2,4,6 are not backfilled.
        $this->assertSame(20, collect($preview['rows'])->max('position'));
        $data = ['ranking_id' => $ranking->id, 'mapping' => $mapping, 'fingerprint' => $preview['fingerprint'], 'confirmed' => 1];
        $this->actingAs(User::factory()->create())->post(route('backend.camps.ranking-approve', $plan), $data)->assertForbidden();
        $review = $this->actingAs($actor)->post(route('backend.camps.ranking-preview', $plan), $data)->assertOk()->assertSee('34 players');
        if (getenv('CAMP_RENDER_FIXTURE')) {
            @mkdir(storage_path('framework/testing'), 0777, true);
            file_put_contents(storage_path('framework/testing/camp-ranking-review.html'), $review->getContent());
            $manage = $this->get(route('backend.camps.show', [$plan, 'ranking_id' => $ranking->id]))->assertOk();
            file_put_contents(storage_path('framework/testing/camp-package-manage.html'), $manage->getContent());
        }
        $this->post(route('backend.camps.ranking-approve', $plan), $data)->assertRedirect();
        $this->assertDatabaseCount('camp_nominees', 34);
        $this->post(route('backend.camps.ranking-approve', $plan), $data)->assertConflict();
        $this->assertDatabaseCount('camp_nominees', 34);
        $this->assertFalse($plan->fresh()->event->published); $this->assertFalse($plan->fresh()->event->signUp);
        $nominee = \App\Models\CampNominee::first();
        $this->assertSame('published_event_position_ranking', json_decode($nominee->provenance, true)['source']);
        $this->assertDatabaseCount('registration_orders', 0); $this->assertDatabaseCount('user_players', 0);
        \Illuminate\Support\Facades\Mail::assertNothingSent(); \Illuminate\Support\Facades\Bus::assertNothingDispatched();
    }

    public function test_camp_ranking_review_rejects_stale_results_foreign_mapping_and_unpublished_sources(): void
    {
        [$source, $draws, $registrations] = $this->sources(1); $ranking = $this->ranking($source, $draws);
        [$actor, $plan, $mapping] = $this->campForRanking($draws);
        $preview = app(\App\Services\Camps\CampRankingNominations::class)->preview($actor, $plan, $ranking, $mapping);
        $data = ['ranking_id' => $ranking->id, 'mapping' => $mapping, 'fingerprint' => $preview['fingerprint'], 'confirmed' => 1];
        $registrations[0][0]->players->first()->update(['name' => 'Changed after review']);
        $this->actingAs($actor)->post(route('backend.camps.ranking-approve', $plan), $data)->assertConflict();
        $foreign = CategoryEvent::factory()->create();
        $this->post(route('backend.camps.ranking-preview', $plan), [...$data, 'mapping' => [$draws[0]->id => $foreign->id]])->assertNotFound();
        $draws[0]->update(['published' => false]);
        $this->post(route('backend.camps.ranking-preview', $plan), $data)->assertUnprocessable();
        $draws[0]->update(['published' => true]); $ranking->update(['published' => false]);
        $this->post(route('backend.camps.ranking-preview', $plan), $data)->assertNotFound();
        $this->assertDatabaseCount('camp_nominees', 0);
    }

    public function test_homepage_series_rankings_include_only_public_event_lists_and_preserve_series_links(): void
    {
        [$event, $draws] = $this->sources(1);
        $ranking = $this->ranking($event, $draws);
        $draft = $ranking->replicate()->fill(['title' => 'Private trial list', 'published' => false]);
        $draft->save();
        $invalid = $ranking->replicate()->fill(['title' => 'Invalid source list', 'draw_ids' => []]);
        $invalid->save();
        $series = \App\Models\Series::factory()->create(['name' => 'Published junior series', 'leaderboard_published' => true]);
        \App\Models\Series::factory()->create(['name' => 'Private junior series', 'leaderboard_published' => false]);
        $before = $this->snapshot();

        $page = $this->get(route('home'))->assertOk()
            ->assertSee('Series Rankings')
            ->assertSee($ranking->title)
            ->assertSee(route('event-position-rankings.show', $ranking), false)
            ->assertSee($series->name)
            ->assertSee(route('frontend.ranking.show', $series), false)
            ->assertDontSee('Private trial list')
            ->assertDontSee('Invalid source list')
            ->assertDontSee('Private junior series')
            ->assertDontSee('No series rankings have been published yet.');
        $this->assertSame($before, $this->snapshot());
        if (getenv('EVENT_POSITION_RANKING_SNAPSHOT') === '1') {
            @mkdir(storage_path('app/testing'), 0777, true);
            file_put_contents(storage_path('app/testing/event-position-ranking-home.html'), $page->getContent());
        }

        $event->update(['published' => false]);
        $this->get(route('home'))->assertOk()->assertDontSee($ranking->title)->assertSee($series->name);
        $this->actingAs($this->admin($event))->get(route('home'))->assertOk()->assertDontSee($ranking->title);
        $event->update(['published' => true]);
        $ranking->update(['published' => false]);
        $this->get(route('home'))->assertOk()->assertDontSee($ranking->title)->assertSee($series->name);
    }

    public function test_homepage_displays_a_published_event_ranking_when_no_series_exist(): void
    {
        $this->get(route('home'))->assertOk()->assertSee('No series rankings have been published yet.');
        [$event, $draws] = $this->sources(1);
        $ranking = $this->ranking($event, $draws);
        $this->get(route('home'))->assertOk()->assertSee($ranking->title)
            ->assertDontSee('No series rankings have been published yet.');
    }

    public function test_six_divisions_show_actual_positions_with_gaps_and_medical_rank_without_source_writes_or_private_data(): void
    {
        [$event, $draws, $registrations] = $this->sources(6);
        $ranking = $this->ranking($event, $draws);
        $before = $this->snapshot();
        $response = $this->getJson(route('event-position-rankings.live', $ranking))->assertOk();
        $this->assertCount(6, $response->json('divisions'));
        $this->assertSame('Cavaliers Primary School Rankings 2027', $response->json('title'));
        foreach ($response->json('divisions') as $index => $division) {
            $this->assertSame(['u/11 Boys', 'u/11 Girls', 'u/12 Boys', 'u/12 Girls', 'u/13 Boys', 'u/13 Girls'][$index], $division['name']);
            $this->assertTrue($division['complete']);
            $positions = array_column($division['rows'], 'position');
            $this->assertNotContains(2, $positions); // Ordinary conceded W/O: DNF.
            $this->assertNotContains(4, $positions); // Actual withdrawn entry.
            $this->assertNotContains(6, $positions); // Ambiguous two-player registration.
            $this->assertContains(13, $positions); // Approved medical loss keeps normal rank.
            $this->assertContains(32, $positions);
            $this->assertSame(route('public.flexible-monrad.show', $draws[$index]), $division['draw_url']);
        }
        foreach (['walkover_reason', 'medical', 'registration_id', 'CTR', '@example', 'updated_by'] as $private) $this->assertStringNotContainsString($private, $response->getContent());
        $this->assertSame($before, $this->snapshot());
        $page = $this->get(route('event-position-rankings.show', $ranking))->assertOk();
        $page->assertSee('Cavaliers Primary School Rankings 2027')->assertSee('View draw')->assertDontSee('Total points');
        $page->assertSee('css/public-rankings.css', false)->assertSee('public-ranking-division-picker', false)
            ->assertSee('public-ranking-summary', false)->assertSee('public-ranking-player__action', false)
            ->assertSee('<td class="public-ranking-rank">#13</td>', false)
            ->assertDontSee('<td class="public-ranking-rank">#2</td>', false)
            ->assertSee('Prints the current division and search.');
        $this->get(route('rankings.index'))->assertOk()->assertSee('Cavaliers Primary School Rankings 2027');
        if (getenv('EVENT_POSITION_RANKING_SNAPSHOT') === '1') {
            @mkdir(storage_path('app/testing'), 0777, true);
            file_put_contents(storage_path('app/testing/event-position-rankings.html'), $page->getContent());
            file_put_contents(storage_path('app/testing/event-position-rankings.json'), $response->getContent());
        }
    }

    public function test_finality_and_publication_are_rechecked_before_cached_rows_and_304_even_for_logged_in_admin(): void
    {
        [$event, $draws] = $this->sources(2); $ranking = $this->ranking($event, $draws);
        $url = route('event-position-rankings.live', $ranking);
        $first = $this->getJson($url)->assertOk(); $etag = $first->headers->get('ETag');
        $this->withHeader('If-None-Match', $etag)->getJson($url)->assertStatus(304);
        $fixture = $draws[0]->drawFixtures()->first(); $fixture->fixtureResults()->delete(); $fixture->update(['winner_registration' => null, 'match_status' => 0]);
        $changed = $this->withHeader('If-None-Match', $etag)->getJson($url)->assertOk();
        $this->assertFalse($changed->json('divisions.0.complete')); $this->assertSame([], $changed->json('divisions.0.rows'));
        $this->assertNotEmpty($changed->json('divisions.1.rows'));
        $draws[1]->update(['published' => false]);
        $changed = $this->getJson($url)->assertOk(); $this->assertSame([], $changed->json('divisions.1.rows'));
        $actor = $this->admin($event); $this->actingAs($actor);
        $event->update(['published' => false]);
        $this->withHeader('If-None-Match', $etag)->getJson($url)->assertNotFound();
        $this->get(route('event-position-rankings.show', $ranking))->assertNotFound();
        $this->get(route('rankings.index'))->assertOk()->assertDontSee('Cavaliers Primary School Rankings 2027');
        $preview = $this->get(route('event-position-rankings.preview', [$event, $ranking]))->assertOk();
        $this->assertStringContainsString('no-store', $preview->headers->get('Cache-Control'));
        $preview->assertSee('Private preview')->assertSee('Results under review');
        $event->update(['published' => true]); $ranking->update(['published' => false]);
        $this->withHeader('If-None-Match', $etag)->getJson($url)->assertNotFound();
    }

    public function test_cache_tracks_entry_identity_and_medical_changes_and_reuses_unchanged_projection(): void
    {
        [$event, $draws, $registrations] = $this->sources(1); $ranking = $this->ranking($event, $draws);
        $url = route('event-position-rankings.live', $ranking);
        DB::enableQueryLog(); DB::flushQueryLog(); $this->getJson($url)->assertOk(); $cold = count(DB::getQueryLog());
        DB::flushQueryLog(); $initial = $this->getJson($url)->assertOk(); $warm = count(DB::getQueryLog()); DB::disableQueryLog();
        $this->assertLessThan($cold, $warm, 'Unchanged visitors should reuse the shared projection.');
        $registrations[0][0]->players->first()->update(['name' => 'Renamed']);
        $this->getJson($url)->assertOk()->assertSee('Renamed');
        DB::table('category_event_registrations')->where('category_event_id', $draws[0]->category_event_id)
            ->where('registration_id', $registrations[0][0]->id)->update(['status' => 'withdrawn_pending_refund']);
        $after = $this->getJson($url)->assertOk(); $this->assertNotContains(1, array_column($after->json('divisions.0.rows'), 'position'));
        $medical = $draws[0]->drawFixtures()->where('walkover_reason', 'medical')->first();
        $medical->update(['walkover_reason' => null]);
        $after = $this->getJson($url)->assertOk(); $this->assertNotContains(13, array_column($after->json('divisions.0.rows'), 'position'));
        $this->assertNotSame($initial->headers->get('ETag'), $after->headers->get('ETag'));
    }

    public function test_lock_timeout_builds_current_public_rows_without_source_writes(): void
    {
        [$event, $draws] = $this->sources(1);
        $ranking = $this->ranking($event, $draws);
        $before = $this->snapshot();
        $lock = Cache::lock('event-position-ranking-build:'.$ranking->id, 15);
        $this->assertTrue($lock->get());
        try {
            $response = $this->getJson(route('event-position-rankings.live', $ranking))->assertOk();
            $this->assertNotEmpty($response->json('divisions.0.rows'));
            $this->assertSame($before, $this->snapshot());
            $this->get(route('event-position-rankings.show', $ranking))->assertOk()->assertSee($ranking->title);
        } finally {
            $lock->release();
        }
    }

    public function test_publication_is_rechecked_when_a_ranking_build_lock_times_out(): void
    {
        [$event, $draws] = $this->sources(1);
        $ranking = $this->ranking($event, $draws);
        $lock = \Mockery::mock(\Illuminate\Contracts\Cache\Lock::class);
        $lock->shouldReceive('block')->once()->andReturnUsing(function () use ($ranking) {
            $ranking->update(['published' => false]);
            throw new \Illuminate\Contracts\Cache\LockTimeoutException();
        });
        $store = \Mockery::mock(\Illuminate\Cache\ArrayStore::class)->makePartial();
        $store->shouldReceive('lock')->once()->andReturn($lock);
        Cache::swap(new \Illuminate\Cache\Repository($store));

        $this->getJson(route('event-position-rankings.live', $ranking))->assertNotFound();
    }

    public function test_timeout_fallback_refreshes_changed_player_and_draw_publication(): void
    {
        [$event, $draws, $registrations] = $this->sources(2);
        $ranking = $this->ranking($event, $draws);
        $lock = \Mockery::mock(\Illuminate\Contracts\Cache\Lock::class);
        $lock->shouldReceive('block')->once()->andReturnUsing(function () use ($draws, $registrations) {
            $registrations[0][0]->players->first()->update(['name' => 'Current identity']);
            $draws[1]->update(['published' => false]);
            throw new \Illuminate\Contracts\Cache\LockTimeoutException();
        });
        $store = \Mockery::mock(\Illuminate\Cache\ArrayStore::class)->makePartial();
        $store->shouldReceive('lock')->once()->andReturn($lock);
        Cache::swap(new \Illuminate\Cache\Repository($store));

        $response = $this->getJson(route('event-position-rankings.live', $ranking))->assertOk();
        $this->assertSame('Current identity Example', $response->json('divisions.0.rows.0.name'));
        $this->assertSame([], $response->json('divisions.1.rows'));
        $this->assertFalse($response->json('divisions.1.complete'));
    }

    public function test_timeout_reuses_the_exact_current_projection_finished_by_another_request(): void
    {
        [$event, $draws] = $this->sources(1);
        $ranking = $this->ranking($event, $draws);
        $payload = app(EventPositionRankingService::class)->project($ranking, false);
        $lock = \Mockery::mock(\Illuminate\Contracts\Cache\Lock::class);
        $lock->shouldReceive('block')->once()->andThrow(new \Illuminate\Contracts\Cache\LockTimeoutException());
        $store = \Mockery::mock(\Illuminate\Cache\ArrayStore::class)->makePartial();
        $store->shouldReceive('lock')->once()->andReturn($lock);
        $keys = [];
        $store->shouldReceive('get')->with(\Mockery::pattern('/^event-position-ranking:/'))->twice()
            ->andReturnUsing(function ($key) use (&$keys, $payload) {
                $keys[] = $key;
                return count($keys) === 1 ? null : $payload;
            });
        Cache::swap(new \Illuminate\Cache\Repository($store));
        $monrad = \Mockery::mock(app(\App\Services\Draw\FlexibleMonradService::class));
        $monrad->shouldNotReceive('state');
        $this->app->instance(\App\Services\Draw\FlexibleMonradService::class, $monrad);

        $response = $this->getJson(route('event-position-rankings.live', $ranking))->assertOk();
        $this->assertSame($payload, $response->json());
        $this->assertSame($keys[0], $keys[1]);
    }

    public function test_configuration_is_event_scoped_private_by_default_and_publication_is_explicit_and_authorized(): void
    {
        [$event, $draws] = $this->sources(2); $actor = $this->admin($event); $this->actingAs($actor);
        $data = ['title' => 'Cavaliers Primary School Rankings 2027', 'year' => 2027, 'draw_ids' => $draws->modelKeys(), 'published' => true];
        $sourceBefore = $this->snapshot();
        $this->post(route('event-position-rankings.store', $event), $data)->assertRedirect();
        $ranking = EventPositionRanking::firstOrFail(); $this->assertFalse($ranking->published); $this->assertSame($sourceBefore, $this->snapshot());
        $this->get(route('event-position-rankings.manage', $event))->assertOk()->assertSee('Save privately');
        $this->get(route('event-position-rankings.edit', [$event, $ranking]))->assertOk();
        $this->get(route('event-position-rankings.preview', [$event, $ranking]))->assertOk();
        $this->get(route('event-position-rankings.show', $ranking))->assertNotFound();
        $this->put(route('event-position-rankings.publication', [$event, $ranking]), ['published' => true, 'revision' => 1])->assertRedirect();
        $this->assertTrue($ranking->fresh()->published);
        $this->putJson(route('event-position-rankings.update', [$event, $ranking]), $data + ['revision' => 1])->assertConflict();
        $this->put(route('event-position-rankings.update', [$event, $ranking]), $data + ['revision' => 2])->assertRedirect();
        $this->assertFalse($ranking->fresh()->published);
        [$foreign, $foreignDraws] = $this->sources(1);
        $this->postJson(route('event-position-rankings.store', $event), array_replace($data, ['draw_ids' => $foreignDraws->modelKeys()]))->assertUnprocessable();
        $this->get(route('event-position-rankings.edit', [$foreign, $ranking]))->assertNotFound();
        $sourceBefore = $this->snapshot();
        $this->actingAs(User::factory()->create());
        $this->get(route('event-position-rankings.preview', [$event, $ranking]))->assertForbidden();
        $this->postJson(route('event-position-rankings.store', $event), $data)->assertForbidden();
        \Spatie\Permission\Models\Role::findOrCreate('score-keeper', 'web');
        $scorer = User::factory()->create()->assignRole('score-keeper');
        EventConvenor::create(['event_id' => $event->id, 'user_id' => $scorer->id, 'role' => 'score-keeper']); $this->actingAs($scorer);
        $this->get(route('event-position-rankings.manage', $event))->assertForbidden();
        $this->putJson(route('event-position-rankings.publication', [$event, $ranking]), ['published' => true, 'revision' => 3])->assertForbidden();
        $this->assertSame($sourceBefore, $this->snapshot());
    }

    public function test_ambiguous_identity_and_foreign_or_duplicate_source_divisions_fail_closed(): void
    {
        [$event, $draws, $registrations] = $this->sources(1); $ranking = $this->ranking($event, $draws);
        $record = $draws[0]->flexibleMonrad; $graph = $record->graph;
        $graph['positions'][3] = $graph['positions'][1];
        $record->update(['graph' => $graph]);
        $registrations[0][7]->players()->detach();
        $registrations[0][7]->players()->attach($registrations[0][6]->players->first()->id);
        $rows = $this->getJson(route('event-position-rankings.live', $ranking))->assertOk()->json('divisions.0.rows');
        foreach ([1, 3, 7, 8] as $position) $this->assertNotContains($position, array_column($rows, 'position'));
        $this->actingAs($this->admin($event));
        $duplicate = $draws[0]->replicate(); $duplicate->save(); $duplicate->settings()->create(['workflow' => 'feed_in_monrad']);
        $this->postJson(route('event-position-rankings.store', $event), ['title' => 'Duplicate divisions', 'year' => 2027,
            'draw_ids' => [$draws[0]->id, $duplicate->id]])->assertUnprocessable();
        [$foreign, $foreignDraws] = $this->sources(1);
        $ranking->update(['draw_ids' => $foreignDraws->modelKeys()]);
        $this->getJson(route('event-position-rankings.live', $ranking))->assertNotFound();
        $this->get(route('event-position-rankings.preview', [$event, $ranking]))->assertNotFound();
        $this->assertSame(1, EventPositionRanking::count());
    }

    private function admin(Event $event): User
    {
        \Spatie\Permission\Models\Role::findOrCreate('admin', 'web');
        $actor = User::factory()->create()->assignRole('admin');
        DB::table('event_admins')->insert(['event_id' => $event->id, 'user_id' => $actor->id]); return $actor;
    }

    private function ranking(Event $event, $draws): EventPositionRanking
    {
        return EventPositionRanking::create(['event_id' => $event->id, 'title' => 'Cavaliers Primary School Rankings 2027', 'year' => 2027,
            'draw_ids' => $draws->modelKeys(), 'published' => true]);
    }

    private function sources(int $count): array
    {
        Cache::flush();
        $event = Event::factory()->create(['eventType' => 5, 'name' => 'Fictional primary school trials 2026', 'published' => true, 'start_date' => '2026-12-05']);
        $draws = new \Illuminate\Database\Eloquent\Collection(); $all = [];
        foreach (array_slice(['u/11 Boys', 'u/11 Girls', 'u/12 Boys', 'u/12 Girls', 'u/13 Boys', 'u/13 Girls'], 0, $count) as $name) {
            $category = CategoryEvent::factory()->create(['event_id' => $event->id, 'category_id' => Category::factory()->create(['name' => $name])->id]);
            $draw = Draw::factory()->create(['event_id' => $event->id, 'category_event_id' => $category->id, 'drawName' => $name.' Draw', 'published' => true, 'locked' => false]);
            $draw->settings()->create(['workflow' => 'feed_in_monrad', 'num_sets' => 1]);
            $registrations = Registration::factory()->count(32)->create(); $nodes = []; $map = []; $positions = [];
            foreach ($registrations as $index => $registration) {
                $registration->players()->attach(Player::factory()->create(['name' => $name.' Player '.($index + 1), 'surname' => 'Example'])->id);
                $registration->categoryEvents()->attach($category->id, ['status' => $index === 3 ? 'withdrawn' : 'registered', 'payment_status_id' => 1]);
                $positions[$index + 1] = ['type' => 'player', 'id' => $registration->id];
            }
            $registrations[5]->players()->attach(Player::factory()->create()->id);
            for ($index = 0; $index < 32; $index += 2) {
                $key = 'pair_'.$index; $a = $registrations[$index]; $b = $registrations[$index + 1];
                $medical = $index === 12; $walkover = $index === 0 || $medical;
                $winner = $medical ? $b : $a;
                $fixture = Fixture::factory()->create(['draw_id' => $draw->id, 'stage' => 'FM', 'match_nr' => $index / 2 + 1,
                    'registration1_id' => $a->id, 'registration2_id' => $b->id, 'winner_registration' => $winner->id,
                    'match_status' => $walkover ? 3 : 1, 'walkover_reason' => $medical ? 'medical' : null]);
                if (!$walkover) $fixture->fixtureResults()->create(['set_nr' => 1, 'registration1_score' => 6, 'registration2_score' => 2,
                    'winner_registration' => $a->id, 'loser_registration' => $b->id]);
                $nodes[$key] = ['sources' => [['type' => 'player', 'id' => $a->id], ['type' => 'player', 'id' => $b->id]], 'section' => 'Main draw', 'round' => 1];
                $map[$key] = $fixture->id;
            }
            FlexibleMonradDraw::create(['draw_id' => $draw->id, 'revision' => 1, 'draft' => ['size' => 32, 'mode' => 'feed_in_monrad', 'slots' => []],
                'graph' => ['players' => $registrations->modelKeys(), 'nodes' => $nodes, 'positions' => $positions], 'fixture_map' => $map]);
            $draws->push($draw); $all[] = $registrations;
        }
        return [$event, $draws, $all];
    }

    private function snapshot(): array
    {
        return collect(['fixtures', 'fixture_results', 'order_of_plays', 'schedules', 'published_schedule_assignments', 'category_event_registrations',
            'draw_registrations', 'event_competition_absences', 'flexible_monrad_draws', 'match_result_notifications', 'wallet_transactions'])
            ->mapWithKeys(fn ($table) => [$table => hash('sha256', DB::table($table)->orderByRaw('1')->get()->toJson())])->all();
    }
}
