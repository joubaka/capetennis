<?php

namespace Tests\Feature;

use App\Models\{Category, CategoryEvent, CategoryEventRegistration, Draw, Event, EventType, Fixture, Player, Registration, User};
use App\Services\Performance\{BallRatingModel, PlayerAbilitySnapshotStore, PlayerRatingArchive, PlayerRatingMovements};
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\{Bus, DB, File, Mail, Schema};
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class PlayerRatingMovementsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Bus::fake(); Mail::fake();
        $this->travelTo(CarbonImmutable::parse('2026-12-05 12:00', 'Africa/Johannesburg'));
        $this->withoutMiddleware([\App\Http\Middleware\EnsureAgreementAccepted::class, \App\Http\Middleware\EnsurePlayerProfileUpdated::class]);
        Role::findOrCreate('super-user', 'web');
        $this->actingAs(User::factory()->create()->assignRole('super-user'));
    }

    private function context(): array
    {
        $type = EventType::unguarded(fn () => EventType::firstOrCreate(['code' => 'archive-individual'], ['name' => 'Individual', 'type' => EventType::INDIVIDUAL]));
        $event = Event::factory()->create(['name' => 'Fictional Trials', 'published' => true, 'results_published' => true, 'eventType' => $type->id]);
        $field = CategoryEvent::factory()->create(['event_id' => $event->id, 'category_id' => Category::factory()->create(['name' => 'U12 Boys'])->id]);
        $draw = Draw::factory()->create(['event_id' => $event->id, 'category_event_id' => $field->id, 'published' => true]);
        $players = []; $registrations = [];
        foreach (['Aaron', 'Bert'] as $name) {
            $player = Player::factory()->create(['name' => $name, 'surname' => 'Fictional']);
            $registration = Registration::factory()->create(); $registration->players()->attach($player);
            CategoryEventRegistration::factory()->create(['registration_id' => $registration->id, 'category_event_id' => $field->id, 'status' => 'active', 'payment_status_id' => 1]);
            $players[] = $player; $registrations[] = $registration;
        }
        $fixture = Fixture::factory()->create(['draw_id' => $draw->id, 'registration1_id' => $registrations[0]->id, 'registration2_id' => $registrations[1]->id]);
        return compact('event', 'field', 'draw', 'players', 'registrations', 'fixture');
    }

    private function save(array $data, string $date, bool $reverse = false, string $time = '03:02:00', ?string $asOf = null): array
    {
        $asOf ??= $date;
        $match = ['winner' => $data['players'][$reverse ? 1 : 0]->id, 'loser' => $data['players'][$reverse ? 0 : 1]->id,
            'source_id' => 'match:'.$data['fixture']->id, 'event_id' => $data['event']->id, 'event_name' => $data['event']->name, 'category' => 'U12 Boys',
            'cohort' => BallRatingModel::COHORTS['standard'], 'confidence_date' => $asOf, 'confidence_date_basis' => 'actual match date', 'ball_type' => 'standard'];
        $graphs = (new BallRatingModel)->fit([$match], CarbonImmutable::parse($asOf));
        $payload = ['cohorts' => [], 'all_age' => $graphs['standard'], 'ball_ratings' => $graphs, 'names' => [], 'reason' => null,
            'built_at' => $date.' '.$time.' SAST', 'source_events' => [$data['event']->id], 'source_matches' => ['match:'.$data['fixture']->id]];
        $store = new PlayerAbilitySnapshotStore;
        $manifest = $store->manifest($payload);
        $store->replace($payload, CarbonImmutable::parse($asOf), hash('sha256', json_encode($match)), $manifest);
        return [$payload, $manifest];
    }

    private function report(array $filters = []): array
    {
        return app(PlayerRatingMovements::class)->build($filters + ['to' => '2026-12-05', 'period' => 'daily', 'direction' => 'all']);
    }

    public function test_enriched_archive_retains_private_scale_strength_and_own_activity_for_each_pool(): void
    {
        $data = $this->context();
        [$payload, $manifest] = $this->save($data, '2026-12-04');
        $id = $data['players'][0]->id;
        foreach (array_keys(BallRatingModel::LABELS) as $index => $pool) {
            $match = ['winner' => $id, 'loser' => $data['players'][1]->id, 'source_id' => 'match:'.$pool,
                'event_id' => $data['event']->id, 'event_name' => 'Fictional '.$pool, 'category' => 'U12 Boys',
                'cohort' => BallRatingModel::COHORTS[$pool], 'confidence_date' => '2026-12-04',
                'confidence_date_basis' => 'actual match date', 'ball_type' => $pool];
            $payload['ball_ratings'][$pool] = (new BallRatingModel)->fit([$match], CarbonImmutable::parse('2026-12-04'))[$pool];
            $payload['ball_ratings'][$pool]['ratings'][$id]['strength'] = 0.123456789 + $index;
            $payload['ball_ratings'][$pool]['ratings'][$id]['played'] = 7 + $index;
            $payload['ball_ratings'][$pool]['policy']['ball_pool'] = $pool;
        }
        $archive = app(PlayerRatingArchive::class);
        $capture = fn () => $archive->recordSuccessfulSave($payload, CarbonImmutable::parse('2026-12-04'), 'enriched-test', $manifest, new PlayerAbilitySnapshotStore);
        DB::transaction($capture);
        $build = DB::table('player_rating_builds')->orderByDesc('id')->first();
        $this->assertSame(PlayerRatingArchive::ENRICHMENT_VERSION, (int) $build->archive_version);
        $context = json_decode($build->scale_context, true);
        foreach (array_keys(BallRatingModel::LABELS) as $index => $pool) {
            $score = DB::table('player_rating_build_scores')->where('build_id', $build->id)->where('ball_pool', $pool)->where('player_id', $id)->first();
            $this->assertEqualsWithDelta(0.123456789 + $index, $score->strength, 0.0000000001);
            $activity = json_decode($score->activity_context, true);
            $this->assertSame(7 + $index, $activity['played']);
            $this->assertSame(['2026-12-04' => 1], $activity['accepted_matches_by_evidence_date']);
            $this->assertSame([], $activity['proxy_matches_by_evidence_date']);
            $this->assertSame('2026-12-04', $activity['last_direct_match']);
            $this->assertSame($pool, $context['pools'][$pool]['policy']['ball_pool']);
            $this->assertContains($id, $context['pools'][$pool]['recent_reference_members']);
            $component = $context['pools'][$pool]['components'][$score->comparison_group];
            $this->assertContains($id, $component['members']);
            $this->assertFalse($component['trial_anchored']);
        }
        $this->assertStringNotContainsString('Fictional', $build->scale_context);
        $before = DB::table('player_rating_build_scores')->where('build_id', $build->id)->get();
        DB::transaction($capture);
        $this->assertDatabaseCount('player_rating_builds', 2);
        $this->assertEquals($before, DB::table('player_rating_build_scores')->where('build_id', $build->id)->get());
        $response = $this->get(route('backend.player-performance.movements', ['to' => '2026-12-04']))->assertOk();
        $response->assertDontSee('scale_context')->assertDontSee('activity_context')->assertDontSee('accepted_matches_by_evidence_date');
    }

    public function test_enrichment_schema_rollout_preserves_basic_capture_and_never_backfills_retries(): void
    {
        $migration = require database_path('migrations/2026_12_05_200000_enrich_player_rating_archive.php');
        $migration->down();
        $data = $this->context(); $this->save($data, '2026-12-04');
        $migration->up();
        $this->save($data, '2026-12-04');
        $old = DB::table('player_rating_builds')->first();
        $this->assertNull($old->archive_version);
        $this->assertNull($old->scale_context);
        $this->assertNull(DB::table('player_rating_build_scores')->first()->strength);
        $this->assertNull(DB::table('player_rating_build_scores')->first()->activity_context);
        $this->assertDatabaseCount('player_rating_builds', 1);
        $this->save($data, '2026-12-05');
        $this->assertSame(1, (int) DB::table('player_rating_builds')->orderByDesc('id')->first()->archive_version);
    }

    public function test_proxy_dates_are_identified_and_oversized_activity_is_rejected_atomically(): void
    {
        $data = $this->context();
        [$payload, $manifest] = $this->save($data, '2026-12-04');
        $pool = &$payload['ball_ratings']['standard'];
        $pool['history_evidence']['matches'][0]['confidence_date_basis'] = 'event end date';
        $id = $data['players'][0]->id;
        unset($pool['ratings'][$id]['strength'], $pool['ratings'][$id]['played']);
        DB::transaction(fn () => app(PlayerRatingArchive::class)->recordSuccessfulSave($payload, CarbonImmutable::parse('2026-12-04'), 'proxy-test', $manifest, new PlayerAbilitySnapshotStore));
        $build = DB::table('player_rating_builds')->max('id');
        $row = DB::table('player_rating_build_scores')->where('build_id', $build)->where('player_id', $id)->first();
        $activity = json_decode($row->activity_context, true);
        $this->assertSame(['2026-12-04' => 1], $activity['accepted_matches_by_evidence_date']);
        $this->assertSame(['2026-12-04' => 1], $activity['proxy_matches_by_evidence_date']);
        $this->assertNull($activity['played']);
        $this->assertNull($row->strength);
        $match = $pool['history_evidence']['matches'][0];
        $pool['history_evidence']['matches'] = [];
        for ($day = 0; $day < 2500; $day++) {
            $pool['history_evidence']['matches'][] = array_replace($match, ['confidence_date' => CarbonImmutable::parse('2000-01-01')->addDays($day)->toDateString()]);
        }
        try {
            DB::transaction(fn () => app(PlayerRatingArchive::class)->recordSuccessfulSave($payload, CarbonImmutable::parse('2026-12-04'), 'large-activity', $manifest, new PlayerAbilitySnapshotStore));
            $this->fail('Oversized activity accepted');
        } catch (\OverflowException $e) {
            $this->assertStringContainsString('player activity', $e->getMessage());
            $this->assertDatabaseCount('player_rating_builds', 2);
            $this->assertDatabaseCount('player_rating_build_scores', 4);
        }
    }

    public function test_invalid_enrichment_rolls_back_without_changing_the_saved_current_rating(): void
    {
        $data = $this->context();
        [$payload, $manifest] = $this->save($data, '2026-12-04');
        $before = DB::table('player_ability_snapshots')->first();
        $payload['built_at'] = '2026-12-05 03:02:00 SAST';
        $payload['ball_ratings']['standard']['ratings'][$data['players'][0]->id]['strength'] = INF;
        try {
            (new PlayerAbilitySnapshotStore)->replace($payload, CarbonImmutable::parse('2026-12-05'), 'invalid-strength', $manifest);
            $this->fail('Invalid strength accepted');
        } catch (\UnexpectedValueException|\JsonException $e) {
            $this->assertDatabaseCount('player_rating_builds', 1);
            $this->assertEquals($before, DB::table('player_ability_snapshots')->first());
        }
        $payload['ball_ratings']['standard']['ratings'][$data['players'][0]->id]['strength'] = 1.0;
        $component = array_key_first($payload['ball_ratings']['standard']['components']);
        $payload['ball_ratings']['standard']['components'][$component]['members'] = array_fill(0, PlayerRatingArchive::SCORE_LIMIT * 2 + 1, 1);
        try {
            DB::transaction(fn () => app(PlayerRatingArchive::class)->recordSuccessfulSave($payload, CarbonImmutable::parse('2026-12-05'), 'oversized-context', $manifest, new PlayerAbilitySnapshotStore));
            $this->fail('Oversized membership accepted');
        } catch (\OverflowException $e) {
            $this->assertDatabaseCount('player_rating_builds', 1);
        }
    }

    public function test_successful_saves_are_prospectively_immutable_idempotent_and_atomic(): void
    {
        $data = $this->context();
        [$payload] = $this->save($data, '2026-12-04');
        $first = DB::table('player_rating_builds')->first();
        $scores = DB::table('player_rating_build_scores')->where('build_id', $first->id)->get();
        $this->save($data, '2026-12-04');
        $this->assertDatabaseCount('player_rating_builds', 1);
        $this->assertDatabaseCount('player_rating_build_scores', 2);
        $this->save($data, '2026-12-04', true, '15:00:00');
        $this->assertDatabaseCount('player_rating_builds', 2);
        $this->assertEquals($scores, DB::table('player_rating_build_scores')->where('build_id', $first->id)->get());
        $this->assertEquals($first, DB::table('player_rating_builds')->where('id', $first->id)->first());
        $before = DB::table('player_ability_snapshots')->first();
        $this->mock(PlayerRatingArchive::class)->shouldReceive('recordSuccessfulSave')->once()->andThrow(new \RuntimeException('Synthetic archive write failure'));
        try { $this->save($data, '2026-12-05'); $this->fail('Partial save succeeded'); } catch (\RuntimeException $e) { $this->assertSame('Synthetic archive write failure', $e->getMessage()); }
        $this->assertEquals($before, DB::table('player_ability_snapshots')->first());
        $this->assertDatabaseCount('player_rating_builds', 2);
        $this->assertArrayNotHasKey('ball_ratings', json_decode($first->publication_guard, true));
        $this->assertArrayNotHasKey('category_event_registrations', json_decode($first->publication_guard, true));
        $this->assertSame(2, (int) $first->rating_count);
    }

    public function test_exact_dates_and_latest_actual_same_day_build_are_used_without_reconstruction(): void
    {
        $data = $this->context();
        $this->save($data, '2026-12-04');
        $this->save($data, '2026-12-05', false);
        $this->save($data, '2026-12-05', true, '10:00:00');
        $before = DB::table('player_rating_build_scores')->count();
        $report = $this->report();
        $this->assertNull($report['issue']);
        $this->assertSame('2026-12-05 10:00:00', $report['endBuild']->built_at);
        $this->assertSame(2, $report['players']->total());
        $this->assertGreaterThan(0, $report['players']->first()->raw_delta);
        $this->assertNull($this->report(['direction' => 'losers'])['issue']);
        $this->assertLessThan(0, $this->report(['direction' => 'losers'])['players']->first()->raw_delta);
        $this->assertStringContainsString('missing', $this->report(['period' => 'weekly'])['issue']);
        $this->assertNull($this->report(['period' => 'weekly'])['startBuild']);
        $this->assertStringContainsString('missing', $this->report(['period' => 'custom', 'from' => '2026-12-03'])['issue']);
        $this->assertDatabaseCount('player_rating_build_scores', $before);
        $this->assertArrayNotHasKey('publication_guard', (array) $report['startBuild']);
        $this->assertSame('2026-12-03', $this->report(['to' => '2026-12-04', 'from' => '2026-12-05'])['settings']['from']);
        $this->assertSame('2026-11-27', $this->report(['to' => '2026-12-04', 'from' => '2026-12-05', 'period' => 'weekly'])['settings']['from']);
    }

    public function test_monthly_uses_calendar_dates_and_preserves_build_day_separately_from_as_of(): void
    {
        $data = $this->context();
        $this->save($data, '2026-02-28');
        $this->save($data, '2026-03-31', true, '03:02:00', '2026-03-30');
        $report = $this->report(['period' => 'monthly', 'to' => '2026-03-31']);
        $this->assertSame('2026-02-28', $report['settings']['from']);
        $this->assertSame('2026-03-31', $report['endBuild']->captured_on);
        $this->assertSame('2026-03-30', $report['endBuild']->as_of);
        $this->assertNull($report['issue']);
    }

    public function test_local_new_missing_changed_group_and_policy_endpoints_are_not_ranked_deltas(): void
    {
        $data = $this->context(); $this->save($data, '2026-12-04'); $this->save($data, '2026-12-05', true);
        $end = DB::table('player_rating_builds')->max('id');
        DB::table('player_rating_build_scores')->where('build_id', $end)->where('player_id', $data['players'][0]->id)->update(['comparison_group' => 'changed-group']);
        DB::table('player_rating_build_scores')->where('build_id', $end)->where('player_id', $data['players'][1]->id)->update(['comparable' => false]);
        $rows = $this->report(['direction' => 'unranked'])['players'];
        $this->assertSame(2, $rows->total());
        $this->assertEqualsCanonicalizing(['group_changed', 'local'], $rows->pluck('movement_status')->all());
        $this->assertSame([null, null], $rows->pluck('raw_delta')->all());
        $this->assertSame(0, $this->report()['players']->total());
        DB::table('player_rating_builds')->where('id', $end)->update(['policy_hash' => str_repeat('f', 64)]);
        $this->assertSame(['policy_changed', 'policy_changed'], $this->report(['direction' => 'unranked'])['players']->pluck('movement_status')->all());
        DB::table('player_rating_build_scores')->where('build_id', $end)->where('player_id', $data['players'][0]->id)->delete();
        $this->assertContains('missing', $this->report(['direction' => 'unranked'])['players']->pluck('movement_status')->all());
    }

    public function test_historical_visibility_survives_entry_and_finish_lifecycle_but_not_revocation_identity_or_pool_changes(): void
    {
        $data = $this->context();
        DB::table('category_results')->insert(['event_id' => $data['event']->id, 'category_id' => $data['field']->category_id, 'registration_id' => $data['registrations'][0]->id, 'position' => 1]);
        $this->save($data, '2026-12-04'); $this->save($data, '2026-12-05', true);
        DB::table('category_event_registrations')->where('registration_id', $data['registrations'][0]->id)->update(['status' => 'withdrawn', 'withdrawn_at' => now()]);
        DB::table('category_results')->where('event_id', $data['event']->id)->delete();
        $this->assertNull($this->report()['issue']);
        $this->assertSame(1, $this->report(['event_id' => $data['event']->id])['players']->total());
        $data['event']->update(['results_published' => false]);
        $this->assertStringContainsString('withheld', $this->report()['issue']);
        $data['event']->update(['results_published' => true]);
        DB::table('player_registrations')->where('registration_id', $data['registrations'][0]->id)->update(['player_id' => Player::factory()->create()->id]);
        $this->assertStringContainsString('withheld', $this->report()['issue']);
    }

    public function test_service_and_route_are_super_user_only_and_http_has_private_headers(): void
    {
        $data = $this->context(); $this->save($data, '2026-12-04'); $this->save($data, '2026-12-05', true);
        $url = route('backend.player-performance.movements');
        $response = $this->get($url)->assertOk()->assertSee('CTR movements')->assertSee('Fictional');
        $this->assertStringContainsString('no-store', $response->headers->get('Cache-Control'));
        $response->assertDontSee('publication_guard')->assertDontSee('source_fingerprint');
        $this->actingAs(User::factory()->create());
        $this->get($url)->assertForbidden();
        try { $this->report(); $this->fail('Non Super User service allowed'); } catch (\Symfony\Component\HttpKernel\Exception\HttpException $e) { $this->assertSame(403, $e->getStatusCode()); }
        Role::findOrCreate('admin', 'web');
        $this->actingAs(User::factory()->create()->assignRole('admin'));
        $this->get($url)->assertForbidden();
        $plus = User::factory()->create(); $plus->players()->attach($data['players'][0]->id);
        \App\Models\PlayerPlusAccessOverride::create(['player_id' => $data['players'][0]->id, 'mode' => 'grant', 'starts_at' => now()->subDay(), 'ends_at' => now()->addYear(), 'version' => 1]);
        $this->actingAs($plus); $this->get($url)->assertForbidden();
        auth()->logout(); $this->get($url)->assertRedirect();
    }

    public function test_missing_storage_and_missing_dates_are_honest_and_read_only(): void
    {
        $this->assertStringContainsString('missing', $this->report()['issue']);
        $this->assertDatabaseCount('player_rating_builds', 0);
        Schema::drop('player_rating_build_scores');
        $this->assertStringContainsString('migration', $this->report()['issue']);
    }

    public function test_report_filters_validate_dates_pools_and_page_bounds(): void
    {
        foreach ([['to' => '2026-12-06'], ['period' => 'custom', 'from' => '2026-12-05'], ['ball_pool' => 'overall'], ['per_page' => 500], ['page' => 100001]] as $invalid) {
            try { $this->report($invalid); $this->fail('Invalid filter accepted'); } catch (\Illuminate\Validation\ValidationException) { $this->addToAssertionCount(1); }
        }
    }

    public function test_pools_never_substitute_and_new_missing_unrated_and_changed_models_have_no_delta(): void
    {
        $data = $this->context(); $this->save($data, '2026-12-04'); $this->save($data, '2026-12-05', true);
        $this->assertSame(0, $this->report(['ball_pool' => 'orange'])['players']->total());
        $first = DB::table('player_rating_builds')->min('id'); $last = DB::table('player_rating_builds')->max('id');
        DB::table('player_rating_builds')->where('id', $last)->update(['model_version' => 999]);
        $this->assertSame(['policy_changed', 'policy_changed'], $this->report(['direction' => 'unranked'])['players']->pluck('movement_status')->all());
        DB::table('player_rating_build_scores')->where('build_id', $first)->where('player_id', $data['players'][0]->id)->delete();
        DB::table('player_rating_build_scores')->where('build_id', $last)->where('player_id', $data['players'][1]->id)->delete();
        $this->assertEqualsCanonicalizing(['new', 'missing'], $this->report(['direction' => 'unranked'])['players']->pluck('movement_status')->all());
        $this->assertSame([null, null], $this->report(['direction' => 'unranked'])['players']->pluck('raw_delta')->all());
    }

    public function test_changed_recent_reference_backbone_does_not_rank_even_an_unchanged_full_group(): void
    {
        $data = $this->context(); $this->save($data, '2026-12-04'); $this->save($data, '2026-12-05', true);
        $last = DB::table('player_rating_builds')->max('id');
        DB::table('player_rating_build_scores')->where('build_id', $last)->update(['reference_group' => 'changed-recent-backbone']);
        $this->assertSame(0, $this->report()['players']->total());
        $rows = $this->report(['direction' => 'unranked'])['players'];
        $this->assertSame(['group_changed', 'group_changed'], $rows->pluck('movement_status')->all());
        $this->assertSame([null, null], $rows->pluck('raw_delta')->all());
    }

    public function test_an_archive_score_insert_failure_rolls_back_header_scores_and_current_pointer(): void
    {
        $data = $this->context(); $this->save($data, '2026-12-04');
        $before = DB::table('player_ability_snapshots')->first();
        $throw = true;
        DB::listen(function ($query) use (&$throw) {
            if ($throw && str_starts_with(strtolower($query->sql), 'insert into "player_rating_build_scores"')) {
                $throw = false; throw new \RuntimeException('Synthetic score insert failure');
            }
        });
        try { $this->save($data, '2026-12-05', true); $this->fail('Partial archive persisted'); }
        catch (\RuntimeException $error) { $this->assertStringContainsString('Synthetic score insert failure', $error->getMessage()); }
        $this->assertEquals($before, DB::table('player_ability_snapshots')->first());
        $this->assertDatabaseCount('player_rating_builds', 1);
        $this->assertDatabaseCount('player_rating_build_scores', 2);
    }

    public function test_weekly_exact_date_and_same_timestamp_ties_are_deterministic(): void
    {
        $data = $this->context(); $this->save($data, '2026-11-28'); $this->save($data, '2026-12-05');
        $this->save($data, '2026-12-05', true);
        $report = $this->report(['period' => 'weekly']);
        $this->assertNull($report['issue']);
        $this->assertSame('2026-11-28', $report['startBuild']->captured_on);
        $this->assertSame(DB::table('player_rating_builds')->max('id'), $report['endBuild']->id);
    }

    public function test_event_isolation_current_names_and_pagination_are_bounded_and_deterministic(): void
    {
        $data = $this->context(); $this->save($data, '2026-12-04'); $this->save($data, '2026-12-05', true);
        $other = $this->context();
        $this->assertSame(0, $this->report(['event_id' => $other['event']->id])['players']->total());
        $data['players'][0]->update(['name' => 'Current canonical name']);
        $this->assertContains('Current canonical name', $this->report()['players']->pluck('name')->all());
        $first = DB::table('player_rating_builds')->min('id'); $last = DB::table('player_rating_builds')->max('id');
        $template = (array) DB::table('player_rating_build_scores')->where('build_id', $first)->first(); unset($template['id']);
        foreach (range(1, 30) as $index) {
            $player = Player::factory()->create(['name' => 'Fictional '.$index]);
            DB::table('player_rating_build_scores')->insert(array_replace($template, ['player_id' => $player->id, 'build_id' => $first, 'score' => 50]));
            DB::table('player_rating_build_scores')->insert(array_replace($template, ['player_id' => $player->id, 'build_id' => $last, 'score' => 51]));
        }
        $report = $this->report(['per_page' => 25]);
        $this->assertCount(25, $report['players']);
        $this->assertSame(32, $report['players']->total());
        $this->assertSame($report['players']->pluck('id')->all(), $this->report(['per_page' => 25])['players']->pluck('id')->all());
        $this->assertEmpty(array_intersect($report['players']->pluck('id')->all(), $this->report(['per_page' => 25, 'page' => 2])['players']->pluck('id')->all()));
    }

    public function test_selected_oversized_guard_withholds_without_loading_it_or_falling_back(): void
    {
        $data = $this->context(); $this->save($data, '2026-12-04'); $this->save($data, '2026-12-05'); $this->save($data, '2026-12-05', true, '10:00:00');
        $last = DB::table('player_rating_builds')->max('id');
        DB::table('player_rating_builds')->where('id', $last)->update(['publication_guard' => str_repeat('x', PlayerRatingArchive::GUARD_BYTES + 1)]);
        $loadedGuards = [];
        DB::listen(function ($query) use (&$loadedGuards) { if (str_starts_with(strtolower($query->sql), 'select "publication_guard"')) $loadedGuards[] = $query->bindings; });
        $report = $this->report();
        $this->assertStringContainsString('withheld', $report['issue']);
        $this->assertSame($last, $report['endBuild']->id);
        $this->assertCount(1, $loadedGuards, 'Only the bounded start guard is loaded');
    }

    public function test_archive_pool_and_cross_event_source_identity_changes_still_withhold(): void
    {
        $data = $this->context(); $this->save($data, '2026-12-04'); $this->save($data, '2026-12-05', true);
        DB::table('event_venue_courts')->insert(['event_id' => $data['event']->id, 'venue_id' => 1, 'label' => '1', 'ball_type' => 'orange', 'active' => true]);
        DB::table('draw_venue_court_allocations')->insert(['draw_id' => $data['draw']->id, 'venue_id' => 1, 'court_label' => '1']);
        $this->assertStringContainsString('withheld', $this->report()['issue']);
        DB::table('draw_venue_court_allocations')->delete();
        $foreign = Event::factory()->create();
        $data['draw']->update(['event_id' => $foreign->id]);
        $this->assertStringContainsString('withheld', $this->report()['issue']);
    }

    public function test_render_fictional_report_fixture_for_responsive_review(): void
    {
        $data = $this->context(); $this->save($data, '2026-12-04'); $this->save($data, '2026-12-05', true);
        $response = $this->get(route('backend.player-performance.movements', ['direction' => 'all']))->assertOk();
        if (getenv('CT_MOVEMENT_QA_HTML') === '1') {
            File::ensureDirectoryExists(storage_path('framework/testing/ctr-movements'));
            File::put(storage_path('framework/testing/ctr-movements/report.html'), $response->getContent());
        }
        $this->assertStringContainsString('CTR point change', $response->getContent());
    }
}
