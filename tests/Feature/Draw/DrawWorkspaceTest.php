<?php

namespace Tests\Feature\Draw;

use App\Models\{CategoryEvent, CategoryEventRegistration, Draw, Event, Fixture, FixtureResult, Player, Registration, User};
use App\Services\Draw\GroupAssignmentService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class DrawWorkspaceTest extends TestCase
{
    use RefreshDatabase;

    public function test_workflow_progress_requires_every_eligible_player_and_current_matches(): void
    {
        foreach (['round_robin', 'round_robin_playoffs', 'round_robin_round_robin'] as $format) {
            [$draw, $category] = $this->workspace();
            $draw->settings()->create(['workflow'=>$format, 'score_format'=>'best_of_3_full', 'playoff_score_format'=>'best_of_3_full']);
            $staged = $format === 'round_robin_round_robin';
            $players = collect(range(1, $staged ? 4 : 3))->map(fn () => $this->entrant($category));
            $group = $draw->groups()->create(['name'=>'A']);
            $group->registrations()->sync($players->take($staged ? 1 : 2)->pluck('id')->all());
            if ($staged) {
                $draw->groups()->create(['name'=>'B'])->registrations()->sync($players->slice(2)->pluck('id')->all());
            }
            $presenter = app(\App\Services\Draw\DrawWorkflow::class);
            $this->assertFalse($presenter->forDraw($draw->fresh())['playersReady']);
            $group->registrations()->sync(($staged ? $players->take(2) : $players)->pluck('id')->all());
            $this->assertSame('matches', $presenter->forDraw($draw->fresh())['next']);
            app(\App\Services\DrawService::class)->regenerateRoundRobinFixtures($draw->fresh());
            $this->assertSame('schedule', $presenter->forDraw($draw->fresh())['next']);
            $group->registrations()->detach($players->first()->id);
            $this->assertFalse($presenter->forDraw($draw->fresh())['generated']);
        }
    }

    public function test_workflow_refresh_is_private_event_scoped_and_read_only(): void
    {
        [$draw] = $this->workspace();
        $url = route('draw.guide.show', [$draw->event_id, $draw, 'workflow_only'=>1]);
        $this->getJson($url)->assertOk()->assertJsonStructure(['workflow_html'])->assertHeader('Cache-Control', 'no-store, private');
        $this->assertDatabaseCount('fixtures', 0);
        $this->assertDatabaseCount('draw_groups', 0);
        $this->getJson(route('draw.guide.show', [Event::factory()->create(), $draw, 'workflow_only'=>1]))->assertNotFound();
        $this->actingAs(User::factory()->create())->getJson($url)->assertForbidden();
    }

    public function test_compact_workspace_keeps_publication_in_its_own_section_and_refresh_stays_read_only(): void
    {
        [$draw] = $this->workspace();
        $draw->settings()->create(['workflow' => 'round_robin', 'score_format' => 'one_set_to_6']);
        $before = $draw->fresh()->getAttributes();
        $response = $this->get(route('backend.draw.roundrobin.show', $draw))->assertOk()
            ->assertSee('data-workspace-compact', false)
            ->assertSee('Matches &amp; results', false)
            ->assertSee('data-workspace-publication-panel hidden', false)
            ->assertSee('Draw visibility and published match times are controlled separately.')
            ->assertDontSee('Next required step:');
        $document = new \DOMDocument;
        @$document->loadHTML($response->getContent());
        $xpath = new \DOMXPath($document);
        $this->assertSame(5, $xpath->query('//nav[@class="draw-workspace-sections"]/a')->length);
        $this->assertSame(1, $xpath->query('//section[@data-workspace-publication-panel]//button[@id="rr-publish-draw"]')->length);
        $this->assertSame(0, $xpath->query('//*[contains(@class,"draw-workspace-header")]//button[@id="rr-publish-draw"]')->length);
        $refresh = $this->getJson(route('draw.guide.show', [$draw->event_id, $draw, 'workflow_only' => 1, 'workspace_compact' => 1]))
            ->assertOk()->assertHeader('Cache-Control', 'no-store, private')->json('workflow_html');
        $this->assertStringContainsString('data-workspace-compact', $refresh);
        $this->assertStringContainsString('#publish', $refresh);
        $this->assertSame($before, $draw->fresh()->getAttributes());
        $this->assertDatabaseCount('fixtures', 0);
        $this->assertDatabaseCount('draw_groups', 0);
        $this->assertDatabaseCount('published_schedule_assignments', 0);
    }

    private function workspace(): array
    {
        Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);
        $event = Event::factory()->create();
        $category = CategoryEvent::factory()->create(['event_id' => $event->id]);
        $draw = Draw::factory()->create(['event_id' => $event->id, 'category_event_id' => $category->id]);
        $admin = User::factory()->create()->assignRole('admin');
        DB::table('event_admins')->insert(['event_id' => $event->id, 'user_id' => $admin->id]);
        $this->actingAs($admin);
        return [$draw, $category];
    }

    private function entrant(CategoryEvent $category, array $attributes = []): Registration
    {
        $registration = Registration::factory()->create();
        $registration->players()->attach(Player::factory()->create()->id);
        CategoryEventRegistration::factory()->create(array_merge([
            'category_event_id' => $category->id, 'registration_id' => $registration->id, 'payment_status_id' => 1,
        ], $attributes));
        return $registration;
    }

    public function test_empty_workspace_renders_all_views_without_creating_groups_or_fixtures(): void
    {
        [$draw, $category] = $this->workspace();
        $category->category->update(['name' => 'U19 Boys']);
        $this->entrant($category);
        $this->get(route('backend.draw.roundrobin.show', $draw))->assertRedirect(route('draw.setup.show', $draw));
        if (getenv('DRAW_GUIDE_SNAPSHOT_DIR')) file_put_contents(getenv('DRAW_GUIDE_SNAPSHOT_DIR').'/individual-format.html', $this->get(route('draw.setup.show', $draw))->assertOk()->getContent());
        $this->post(route('draw.setup.store', $draw), ['workflow' => 'round_robin_playoffs'])
            ->assertRedirect(route('backend.draw.roundrobin.show', $draw).'#settings');
        $page = $this->get(route('backend.draw.roundrobin.show', $draw))->assertOk()
            ->assertSee('Players &amp; Positions', false)->assertSee('Draw &amp; Results', false)
            ->assertSee('data-workspace="setup">Draw settings', false)->assertSee('data-workspace="rules">Rules &amp; notes', false)->assertSee('Print Draw Pack')
            ->assertSee('Schedule multiple draws')
            ->assertSee('data-full-schedule-action', false)
            ->assertSee(route('backend.event-venue-schedule.index', ['event' => $draw->event_id, 'manual' => 1]));
        $page->assertSee('Create groups');
        $page->assertSee('id="rr-category-name">U19 Boys', false);
        $page->assertSee('Create your groups first. Then choose players and add them to a group.');
        $this->assertSame(1, substr_count($page->getContent(), 'id="groups-tab-boxes"'));
        $this->assertSame(1, substr_count($page->getContent(), 'id="rr-apply-group-count"'));
        $this->assertMatchesRegularExpression('/<details\b[^>]*\bdata-individual-draw-tools\b[^>]*>/', $page->getContent());
        $page->assertSee('More tools');
        $page->assertDontSee('data-individual-draw-tools open', false);
        $page->assertSee('href="'.route('admin.events.entries.new', $draw->event_id).'">Manage event entries', false);
        if (getenv('DRAW_GUIDE_SNAPSHOT_DIR')) file_put_contents(getenv('DRAW_GUIDE_SNAPSHOT_DIR').'/rr-empty.html', $page->getContent());
        $this->assertSame(0, $draw->groups()->count());
        $this->assertSame(0, $draw->drawFixtures()->count());
    }

    public function test_saved_group_changes_stay_visible_after_resume_until_explicit_regeneration(): void
    {
        [$draw, $category] = $this->workspace();
        $draw->settings()->create(['workflow' => 'round_robin']);
        $group = $draw->groups()->create(['name' => 'A']);
        $players = collect(range(1, 3))->map(fn () => $this->entrant($category));
        $group->registrations()->sync([$players[0]->id => ['seed' => 1], $players[1]->id => ['seed' => 2]]);
        app(\App\Services\DrawService::class)->regenerateRoundRobinFixtures($draw->fresh());
        $service = app(GroupAssignmentService::class);
        $this->assertFalse($service->fixturesNeedRegeneration($draw));
        if (getenv('DRAW_GUIDE_SNAPSHOT_DIR')) file_put_contents(getenv('DRAW_GUIDE_SNAPSHOT_DIR').'/rr-populated.html', $this->get(route('backend.draw.roundrobin.show', $draw))->assertOk()->getContent());
        $before = $draw->drawFixtures()->get()->map(fn ($fixture) => $fixture->getAttributes())->all();
        $service->save($draw, ['revision' => $service->revision($draw->fresh()), 'groups' => [['group_id' => $group->id, 'registration_ids' => [$players[2]->id, $players[0]->id]]]]);
        $url = route('draw.guide.show', [$draw->event_id, $draw]);
        $this->get($url)->assertOk()->assertSee('Saved groups differ from the generated matches')->assertSee('2. Players');
        $this->get($url)->assertOk()->assertSee('Saved groups differ from the generated matches');
        $this->get(route('backend.draw.roundrobin.show', $draw))->assertOk()
            ->assertSee('Saved groups differ from the generated matches')
            ->assertSee('Open Players &amp; Groups', false);
        $this->assertSame([$players[2]->id, $players[0]->id], $group->groupRegistrations()->orderBy('seed')->pluck('registration_id')->all());
        $this->assertSame($before, $draw->drawFixtures()->get()->map(fn ($fixture) => $fixture->getAttributes())->all());
        app(\App\Services\DrawService::class)->regenerateRoundRobinFixtures($draw->fresh());
        $this->assertFalse($service->fixturesNeedRegeneration($draw));
        $this->get($url)->assertOk()->assertSee('3. Matches')->assertDontSee('Saved groups differ from the generated matches');
    }

    public function test_group_fixture_comparison_handles_odd_groups_swapped_sides_and_duplicate_fixtures(): void
    {
        [$draw, $category] = $this->workspace();
        $group = $draw->groups()->create(['name' => 'A']);
        $players = collect(range(1, 3))->map(fn () => $this->entrant($category));
        $group->registrations()->sync($players->pluck('id')->all());
        app(\App\Services\DrawService::class)->regenerateRoundRobinFixtures($draw->fresh());
        $service = app(GroupAssignmentService::class);
        $this->assertSame(3, $draw->drawFixtures()->count());
        $this->assertFalse($service->fixturesNeedRegeneration($draw));
        $fixture = $draw->drawFixtures()->firstOrFail();
        $fixture->update(['registration1_id' => $fixture->registration2_id, 'registration2_id' => $fixture->registration1_id]);
        $this->assertFalse($service->fixturesNeedRegeneration($draw));
        $fixture->replicate()->save();
        $this->assertTrue($service->fixturesNeedRegeneration($draw));
        $legacy = Draw::factory()->create(['event_id' => $draw->event_id]);
        Fixture::factory()->create(['draw_id' => $legacy->id, 'stage' => 'RR']);
        $this->assertFalse($service->fixturesNeedRegeneration($legacy));
    }

    public function test_grouped_workspace_does_not_generate_fixtures_on_refresh(): void
    {
        [$draw, $category] = $this->workspace();
        $group = $draw->groups()->create(['name' => 'A']);
        $group->registrations()->attach([$this->entrant($category)->id, $this->entrant($category)->id]);
        $this->get(route('backend.draw.roundrobin.show', $draw))->assertOk();
        $this->assertSame(0, $draw->drawFixtures()->count());
        $this->assertSame(2, $group->registrations()->count());
    }

    public function test_web_and_api_reject_foreign_group_without_mutating_either_draw(): void
    {
        [$draw, $category] = $this->workspace();
        $group = $draw->groups()->create(['name' => 'A']);
        $player = $this->entrant($category);
        $group->registrations()->attach($player->id);
        $foreign = Draw::factory()->create()->groups()->create(['name' => 'A']);
        foreach (['backend.draw.save-groups', 'api.draws.groups.save'] as $route) {
            $this->postJson(route($route, $draw), ['revision' => app(\App\Services\Draw\GroupAssignmentService::class)->revision($draw->fresh())] + (['groups' => [
                ['group_id' => $group->id, 'registration_ids' => []],
                ['group_id' => $foreign->id, 'registration_ids' => [$player->id]],
            ]]))->assertUnprocessable();
            $this->assertSame([$player->id], $group->registrations()->pluck('registrations.id')->all());
            $this->assertSame(0, $foreign->registrations()->count());
        }
    }

    public function test_only_paid_active_players_in_the_correct_category_can_be_assigned(): void
    {
        [$draw, $category] = $this->workspace();
        $group = $draw->groups()->create(['name' => 'A']);
        $invalid = [
            $this->entrant($category, ['payment_status_id' => 2]),
            $this->entrant($category, ['status' => 'withdrawn']),
            $this->entrant($category, ['withdrawn_at' => now()]),
            $this->entrant(CategoryEvent::factory()->create(['event_id' => $draw->event_id])),
            $this->entrant(CategoryEvent::factory()->create()),
        ];
        foreach ($invalid as $registration) {
            $this->postJson(route('backend.draw.save-groups', $draw), ['revision' => app(\App\Services\Draw\GroupAssignmentService::class)->revision($draw->fresh())] + (['groups' => [
                ['group_id' => $group->id, 'registration_ids' => [$registration->id]],
            ]]))->assertUnprocessable();
        }
        $this->assertSame(0, $group->registrations()->count());
        $this->getJson(route('backend.draw.available-players', $draw))->assertOk()->assertJsonPath('categories', []);
    }

    public function test_duplicate_assignment_across_groups_is_rejected(): void
    {
        [$draw, $category] = $this->workspace();
        $a = $draw->groups()->create(['name' => 'A']);
        $b = $draw->groups()->create(['name' => 'B']);
        $id = $this->entrant($category)->id;
        $this->postJson(route('backend.draw.save-groups', $draw), ['revision' => app(\App\Services\Draw\GroupAssignmentService::class)->revision($draw->fresh())] + (['groups' => [
            ['group_id' => $a->id, 'registration_ids' => [$id]],
            ['group_id' => $b->id, 'registration_ids' => [$id]],
        ]]))->assertUnprocessable();
        $this->assertDatabaseCount('draw_group_registrations', 0);
    }

    public function test_assign_move_remove_and_seed_order_survive_repeat_save_without_changing_entries(): void
    {
        [$draw, $category] = $this->workspace();
        $a = $draw->groups()->create(['name' => 'A']);
        $b = $draw->groups()->create(['name' => 'B']);
        $one = $this->entrant($category)->id;
        $two = $this->entrant($category)->id;
        $payload = ['groups' => [['group_id' => $a->id, 'registration_ids' => [$two, $one]], ['group_id' => $b->id, 'registration_ids' => []]]];
        $url = route('backend.draw.save-groups', $draw);
        $this->postJson($url, ['revision' => app(\App\Services\Draw\GroupAssignmentService::class)->revision($draw->fresh())] + ($payload))->assertOk();
        $this->postJson($url, ['revision' => app(\App\Services\Draw\GroupAssignmentService::class)->revision($draw->fresh())] + ($payload))->assertOk();
        $this->assertSame([$two, $one], $a->groupRegistrations()->pluck('registration_id')->all());
        $this->assertDatabaseCount('draw_group_registrations', 2);
        $payload['groups'][0]['registration_ids'] = [];
        $payload['groups'][1]['registration_ids'] = [$one];
        $this->postJson($url, ['revision' => app(\App\Services\Draw\GroupAssignmentService::class)->revision($draw->fresh())] + ($payload))->assertOk();
        $this->assertDatabaseCount('draw_group_registrations', 1);
        $this->assertSame([$one], $b->groupRegistrations()->pluck('registration_id')->all());
        $this->assertSame(2, CategoryEventRegistration::where('category_event_id', $category->id)->where('payment_status_id', 1)->where('status', 'active')->count());
    }

    public function test_stale_revision_cannot_overwrite_another_admins_assignment(): void
    {
        [$draw, $category] = $this->workspace();
        $group = $draw->groups()->create(['name' => 'A']);
        $revision = app(GroupAssignmentService::class)->revision($draw);
        $id = $this->entrant($category)->id;
        $group->registrations()->attach($id);
        $this->postJson(route('backend.draw.save-groups', $draw), ['revision' => $revision, 'groups' => [
            ['group_id' => $group->id, 'registration_ids' => []],
        ]])->assertConflict();
        $this->assertSame([$id], $group->registrations()->pluck('registrations.id')->all());
    }

    public function test_scored_draw_rejects_assignment_changes_and_preserves_results(): void
    {
        [$draw, $category] = $this->workspace();
        $group = $draw->groups()->create(['name' => 'A']);
        $group->registrations()->attach($this->entrant($category)->id);
        $fixture = Fixture::factory()->create(['draw_id' => $draw->id, 'draw_group_id' => $group->id]);
        $result = FixtureResult::factory()->create(['fixture_id' => $fixture->id]);
        $this->postJson(route('backend.draw.save-groups', $draw), ['revision' => app(\App\Services\Draw\GroupAssignmentService::class)->revision($draw->fresh())] + (['groups' => [
            ['group_id' => $group->id, 'registration_ids' => []],
        ]]))->assertUnprocessable();
        $this->assertSame(1, $group->registrations()->count());
        $this->assertDatabaseHas('fixture_results', ['id' => $result->id]);
    }

    public function test_resize_preserves_group_ids_and_requires_a_destination_for_removed_players(): void
    {
        [$draw, $category] = $this->workspace();
        $a = $draw->groups()->create(['name' => 'A']);
        $b = $draw->groups()->create(['name' => 'B']);
        $one = $this->entrant($category)->id;
        $two = $this->entrant($category)->id;
        $a->registrations()->attach($one, ['seed' => 1]);
        $b->registrations()->attach($two, ['seed' => 1]);
        $url = '/backend/draw/'.$draw->id.'/settings';
        $this->postJson($url, ['boxes' => 3])->assertOk();
        $this->assertDatabaseHas('draw_groups', ['id' => $a->id, 'name' => 'A']);
        $this->assertSame([$two], $b->registrations()->pluck('registrations.id')->all());
        $this->postJson($url, ['boxes' => 1])->assertUnprocessable();
        $this->assertSame(3, $draw->groups()->count());
        $this->assertSame(3, (int) $draw->settings()->first()->boxes);
        $this->postJson($url, ['boxes' => 1, 'move_to_group_id' => $a->id])->assertOk();
        $this->assertSame(1, $draw->groups()->count());
        $this->assertSame([$one, $two], $a->registrations()->pluck('registrations.id')->all());
    }

    public function test_resize_cannot_delete_a_group_referenced_by_fixtures(): void
    {
        [$draw] = $this->workspace();
        $a = $draw->groups()->create(['name' => 'A']);
        $b = $draw->groups()->create(['name' => 'B']);
        $fixture = Fixture::factory()->create(['draw_id' => $draw->id, 'draw_group_id' => $b->id]);
        $this->postJson('/backend/draw/'.$draw->id.'/settings', ['boxes' => 1, 'move_to_group_id' => $a->id])->assertUnprocessable();
        $this->assertSame(2, $draw->groups()->count());
        $this->assertDatabaseHas('fixtures', ['id' => $fixture->id, 'draw_group_id' => $b->id]);
    }

    public function test_play_order_persists_without_renumbering_bracket_matches_or_dropping_filtered_fixtures(): void
    {
        [$draw] = $this->workspace();
        $one = Fixture::factory()->create(['draw_id' => $draw->id, 'match_nr' => 1001]);
        $two = Fixture::factory()->create(['draw_id' => $draw->id, 'match_nr' => 1002]);
        $url = route('backend.draw.save-order', $draw);
        $this->postJson($url, ['order' => [$two->id]])->assertUnprocessable();
        $this->postJson($url, ['order' => [$two->id, $one->id]])->assertOk();
        $this->assertDatabaseHas('fixtures', ['id' => $one->id, 'match_nr' => 1001, 'play_order' => 2]);
        $this->assertDatabaseHas('fixtures', ['id' => $two->id, 'match_nr' => 1002, 'play_order' => 1]);
        $this->getJson(route('api.draws.hub', $draw))->assertOk()->assertJsonPath('oops.0.id', $two->id);
        $draw->update(['locked' => true]);
        $this->postJson($url, ['order' => [$one->id, $two->id]])->assertForbidden();
    }

    public function test_populated_workspace_retains_print_configuration_and_exports_optional_browser_fixture(): void
    {
        [$draw, $category] = $this->workspace();
        $draw->update(['drawName' => 'Draw workspace regression demo']);
        DB::table('venues')->insert([
            'name' => 'Browser Test Venue',
            'event_id' => $draw->event_id,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $a = $draw->groups()->create(['name' => 'A']);
        $b = $draw->groups()->create(['name' => 'B']);
        $draw->settings()->create(['boxes' => 2, 'num_sets' => 3, 'workflow' => 'round_robin_playoffs', 'score_format' => 'best_of_3_full']);
        foreach (['Alex Test', 'Blair Test', 'Casey Test', 'Drew Test', 'Ellis Test', 'Frankie Test'] as $index => $name) {
            $player = $this->entrant($category);
            $player->players()->first()->update(['name' => explode(' ', $name)[0], 'surname' => 'Test']);
            if ($index < 2) $a->registrations()->attach($player->id, ['seed' => $index + 1]);
        }
        $response = $this->get(route('backend.draw.roundrobin.show', $draw))->assertOk();
        foreach (['btn-print-fixtures', 'btn-print-matrix', 'btn-print-bracket', 'btn-print-empty-bracket', 'btn-print-combined', 'btn-print-draw-pack', 'preset-selector', 'btn-save-notes', 'autoScheduleBtn'] as $id) {
            $response->assertSee('id="'.$id.'"', false);
        }
        foreach (['matrix', 'scores', 'standings', 'oop', 'groups', 'schedule', 'brackets', 'state-badges', 'workspace', 'init'] as $asset) {
            $response->assertSee(
                $asset.'.js?v='.md5_file(public_path('assets/js/admin/roundrobin/'.$asset.'.js')),
                false
            );
        }
        $response->assertSee('name="scheduled_at"', false)
            ->assertSee('id="rr-add-venues"', false)
            ->assertSee('id="venuesModal"', false)
            ->assertSee('id="create-draw-venue" data-audit-ignore="true"', false)
            ->assertSee('type="submit" class="btn btn-primary" data-audit-ignore="true"', false)
            ->assertSee('Create a venue not in the list')
            ->assertSee('window.RR_ALL_VENUES', false)
            ->assertDontSee('data-bs-target="#basicModal"', false)
            ->assertSee('name="score_format"', false)
            ->assertSee('One set · first to 3 games')
            ->assertSee('Best of 3 sets · first to 6 games')
            ->assertSee('Best of 5 sets · first to 5 games')
            ->assertSee('data-set-row="5"', false)
            ->assertSee('court_label:', false)
            ->assertSee('duration_minutes:', false)
            ->assertSee("start:    $('#autoStart').val()", false)
            ->assertSee('response.error', false);
        if (getenv('DRAW_WORKSPACE_SNAPSHOT') === '1') {
            $directory = storage_path('app/testing');
            if (! is_dir($directory)) mkdir($directory, 0777, true);
            file_put_contents($directory.'/draw-workspace.html', $response->getContent());
        }
    }

    public function test_selected_round_auto_schedule_only_schedules_that_round(): void
    {
        [$draw] = $this->workspace();
        $venueId = DB::table('venues')->insertGetId(['name' => 'Round-robin courts', 'event_id' => $draw->event_id]);
        $draw->venues()->attach($venueId, ['num_courts' => 2]);
        $players = Registration::factory()->count(4)->create();
        $roundOne = Fixture::factory()->create([
            'draw_id' => $draw->id,
            'round' => 1,
            'registration1_id' => $players[0]->id,
            'registration2_id' => $players[1]->id,
        ]);
        $roundTwo = Fixture::factory()->create([
            'draw_id' => $draw->id,
            'round' => 2,
            'registration1_id' => $players[2]->id,
            'registration2_id' => $players[3]->id,
        ]);

        $this->postJson(route('backend.individual-schedule.auto', $draw), [
            'start' => '2026-09-06T08:00',
            'duration' => 60,
            'gap' => 15,
            'round' => 1,
        ])->assertOk()->assertJsonPath('count', 1);

        $this->assertDatabaseHas('order_of_plays', [
            'fixture_id' => $roundOne->id,
            'venue_id' => $venueId,
            'duration_minutes' => 60,
            'gap_minutes' => 15,
        ]);
        $this->assertDatabaseMissing('order_of_plays', ['fixture_id' => $roundTwo->id]);
    }

    public function test_stale_fixture_preview_cannot_replace_existing_fixtures(): void
    {
        [$draw] = $this->workspace();
        $fixture = Fixture::factory()->create(['draw_id' => $draw->id]);
        $this->postJson(route('backend.draw.regenerate-rr', $draw), ['revision' => 'old-revision'])->assertUnprocessable();
        $this->assertDatabaseHas('fixtures', ['id' => $fixture->id]);
        $this->assertSame(1, $draw->drawFixtures()->count());
    }

    public function test_playoff_regeneration_preserves_recorded_playoff_scores(): void
    {
        [$draw] = $this->workspace();
        $fixture = Fixture::factory()->create(['draw_id' => $draw->id, 'stage' => 'MAIN']);
        $result = FixtureResult::factory()->create(['fixture_id' => $fixture->id]);
        $this->postJson(route('backend.draw.generate-main-bracket', $draw))->assertUnprocessable();
        $this->assertDatabaseHas('fixtures', ['id' => $fixture->id]);
        $this->assertDatabaseHas('fixture_results', ['id' => $result->id]);
    }
}
