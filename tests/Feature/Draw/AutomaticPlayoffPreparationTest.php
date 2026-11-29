<?php

namespace Tests\Feature\Draw;

use App\Models\{Draw, Event, Fixture, OrderOfPlay, Registration, User, Venue};
use App\Services\Draw\AutomaticPlayoffPreparationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class AutomaticPlayoffPreparationTest extends TestCase
{
    use RefreshDatabase;

    private function scenario(bool $configured = true, array $groupSizes = [2, 2, 2, 2]): Draw
    {
        $event = Event::factory()->create(['eventType' => 6]);
        $draw = Draw::factory()->create(['event_id' => $event->id, 'locked' => false, 'published' => false, 'oop_published' => false]);
        foreach ($groupSizes as $index => $size) {
            $name = chr(65 + $index);
            $group = $draw->groups()->create(['name' => $name]);
            $registrations = Registration::factory()->count($size)->create();
            $group->registrations()->sync($registrations->modelKeys());
            foreach ($registrations as $registration) $draw->registrations()->attach($registration->id, ['box_number' => $index + 1]);
        }
        $draw->settings()->create(['workflow' => 'round_robin_playoffs', 'playoff_config' => $configured ? $this->config() : []]);
        Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);
        $user = User::factory()->create()->assignRole('admin');
        DB::table('event_admins')->insert(['event_id' => $event->id, 'user_id' => $user->id]);
        $this->actingAs($user);
        return $draw;
    }

    private function config(): array
    {
        return [
            ['slug' => 'MAIN', 'name' => 'Main', 'size' => 4, 'positions' => [1], 'enabled' => true],
            ['slug' => 'PLATE', 'name' => 'Plate', 'size' => 4, 'positions' => [2], 'enabled' => true],
        ];
    }

    public function test_settings_save_replaces_old_final_with_main_and_bye_plate_without_phantom_matches(): void
    {
        $draw = $this->scenario(false, [3, 3]);
        $draw->settings()->update(['playoff_config' => [
            ['slug' => 'MAIN', 'name' => 'Championship', 'size' => 2, 'positions' => [1], 'enabled' => true],
        ]]);
        $this->postJson(route('admin.draws.generateRoundRobin', $draw))->assertOk();
        $rr = $draw->drawFixtures()->where('stage', 'RR')->pluck('id')->all();
        $old = $draw->drawFixtures()->where('stage', '!=', 'RR')->pluck('id')->all();
        $config = [
            ['slug' => 'MAIN', 'name' => 'Main Draw (1-4)', 'size' => 4, 'positions' => [1, 2], 'enabled' => true],
            ['slug' => 'PLATE', 'name' => 'Plate (5-8)', 'size' => 4, 'positions' => [3, 4], 'enabled' => true],
        ];
        $this->postJson(route('backend.draw.update-settings', $draw), ['playoff_config' => $config,
            'score_format' => 'best_of_3_start_2_match_tiebreak', 'playoff_score_format' => 'best_of_3_match_tiebreak'])->assertOk();
        $this->assertEquals($config, $draw->settings()->first()->playoff_config);
        $this->assertSame($rr, $draw->drawFixtures()->where('stage', 'RR')->pluck('id')->all());
        $this->assertSame(0, $draw->drawFixtures()->whereIn('id', $old)->count());
        $this->assertSame(4, $draw->drawFixtures()->where('stage', 'MAIN')->count());
        $plate = $draw->drawFixtures()->where('stage', 'PLATE')->sole();
        $this->assertSame(2, (int) $plate->round);
        foreach ([1, 2] as $slot) {
            $this->assertSame(3, (int) $plate->getAttribute("registration{$slot}_source_position"));
            $this->assertNotNull($plate->getAttribute("registration{$slot}_source_group_id"));
            $this->assertNull($plate->getAttribute("registration{$slot}_id"));
        }
        $this->assertNull($plate->winner_registration);
        $this->assertDatabaseCount('fixture_results', 0);
        $this->assertDatabaseCount('order_of_plays', 0);
        $before = $draw->drawFixtures()->pluck('id')->all();
        $this->postJson(route('backend.draw.update-settings', $draw), ['playoff_config' => $config])->assertOk();
        $this->assertSame($before, $draw->drawFixtures()->pluck('id')->all());
        $this->assertSame(0, app(AutomaticPlayoffPreparationService::class)->prepare($draw));
    }

    public function test_uneven_group_bye_keeps_pending_qualifier_and_explicit_surviving_feeder_slot(): void
    {
        $draw = $this->scenario(false, [3, 2]);
        $config = [['slug' => 'MAIN', 'name' => 'Main', 'size' => 4, 'positions' => [2, 3], 'enabled' => true]];
        $draw->settings()->update(['playoff_config' => $config]);
        $this->postJson(route('admin.draws.generateRoundRobin', $draw))->assertOk();
        $this->assertSame(2, $draw->drawFixtures()->where('stage', 'MAIN')->count());
        $opening = $draw->drawFixtures()->where('stage', 'MAIN')->where('round', 1)->sole();
        $final = $draw->drawFixtures()->where('stage', 'MAIN')->where('round', 2)->sole();
        // B2 plays A3, while A2 bypasses the empty B3 path into final slot 1.
        $this->assertSame($final->id, $opening->parent_fixture_id);
        $this->assertSame(2, (int) $opening->feeder_slot);
        $this->assertNull($opening->loser_parent_fixture_id);
        $this->assertSame(2, (int) $final->registration1_source_position);
        $this->assertNull($final->registration2_source_group_id);
        $groups = $draw->groups()->with('groupRegistrations')->orderBy('name')->get();
        $standings = $groups->mapWithKeys(fn ($group) => [$group->id => $group->groupRegistrations
            ->map(fn ($entry) => ['reg_id' => $entry->registration_id])->all()])->all();
        foreach ($draw->drawFixtures()->where('stage', 'RR')->get() as $fixture) {
            $fixture->update(['match_status' => 3, 'winner_registration' => $fixture->registration1_id]);
        }
        app(\App\Services\Scheduling\RoundRobinPlayoffScheduleService::class)->resolveFromStandings($draw->fresh(), $standings, true);
        $opening->refresh();
        $final->refresh();
        $direct = $final->registration1_id;
        app(\App\Domain\Fixtures\Services\FixtureProgressionService::class)->advance($opening, $opening->registration1_id, $opening->registration2_id);
        $this->assertSame($opening->registration1_id, $final->fresh()->registration2_id);
        $this->assertSame($direct, $final->fresh()->registration1_id);
        $opening->update(['winner_registration' => $opening->registration1_id]);
        app(\App\Domain\Fixtures\Services\FixtureProgressionService::class)->rollback($opening);
        $this->assertNull($final->fresh()->registration2_id);
        $this->assertSame($direct, $final->fresh()->registration1_id);
        $this->assertSame(0, app(AutomaticPlayoffPreparationService::class)->prepare($draw));
    }

    public function test_sparse_eight_place_bracket_retains_only_real_winner_and_loser_matches(): void
    {
        $draw = $this->scenario(false, [3, 2, 2, 2]);
        $draw->settings()->update(['playoff_config' => [
            ['slug' => 'MAIN', 'name' => 'Main', 'size' => 8, 'positions' => [2, 3], 'enabled' => true],
        ]]);
        $this->postJson(route('admin.draws.generateRoundRobin', $draw))->assertOk();
        $fixtures = $draw->drawFixtures()->where('stage', 'MAIN')->get();
        $this->assertCount(5, $fixtures);
        $opening = $fixtures->where('round', 1)->sole();
        $this->assertNull($opening->loser_parent_fixture_id);
        $this->assertCount(2, $fixtures->where('round', 2));
        $third = $fixtures->where('position', 3)->sole();
        $this->assertCount(2, $fixtures->where('loser_parent_fixture_id', $third->id));
        $this->assertCount(0, $fixtures->where('position', '>=', 5));
        foreach ($fixtures as $fixture) {
            foreach ([1, 2] as $slot) {
                $groupId = $fixture->getAttribute("registration{$slot}_source_group_id");
                if ($groupId) $this->assertLessThanOrEqual($draw->groups()->findOrFail($groupId)->groupRegistrations()->count(),
                    (int) $fixture->getAttribute("registration{$slot}_source_position"));
            }
            $this->assertNull($fixture->winner_registration);
            $this->assertNull($fixture->registration1_id);
            $this->assertNull($fixture->registration2_id);
        }
    }

    public function test_direct_fixture_creation_also_prepares_configured_placeholders(): void
    {
        $draw = $this->scenario();
        $this->postJson(route('admin.draws.generateRoundRobin', $draw))->assertOk()->assertJsonPath('prepared_playoffs', 8);
        $this->assertSame(4, $draw->drawFixtures()->where('stage', 'RR')->count());
        $this->assertSame(8, $draw->drawFixtures()->where('stage', '!=', 'RR')->count());
    }

    public function test_rebuild_creates_all_configured_brackets_with_unresolved_qualifiers_and_no_bookings(): void
    {
        $draw = $this->scenario();
        $response = $this->postJson(route('backend.draw.regenerate-rr', $draw), ['rebuild_revision' => app(\App\Services\Draw\RoundRobinRebuildService::class)->revision($draw->fresh())] + ['revision' => app(\App\Services\Draw\GroupAssignmentService::class)->revision($draw->fresh())])->assertOk();
        $this->assertSame(4, $draw->drawFixtures()->where('stage', 'RR')->count());
        $playoffs = $draw->drawFixtures()->where('stage', '!=', 'RR')->orderBy('id')->get();
        $this->assertSame(8, $playoffs->count());
        $response->assertJsonPath('fixture_count', 12);
        foreach (['MAIN', 'PLATE'] as $stage) {
            $opening = $playoffs->where('stage', $stage)->where('round', 1);
            $this->assertCount(2, $opening);
            foreach ($opening as $fixture) {
                $this->assertNull($fixture->registration1_id);
                $this->assertNull($fixture->registration2_id);
                $this->assertNotNull($fixture->registration1_source_group_id);
                $this->assertNotNull($fixture->registration2_source_group_id);
            }
        }
        $before = $playoffs->modelKeys();
        $this->assertSame(0, app(AutomaticPlayoffPreparationService::class)->prepare($draw));
        $this->assertSame($before, $draw->drawFixtures()->where('stage', '!=', 'RR')->orderBy('id')->pluck('id')->all());
        $this->assertDatabaseCount('order_of_plays', 0);
        $this->assertDatabaseCount('published_schedule_assignments', 0);
    }

    public function test_configuration_saved_after_rr_generation_prepares_placeholders(): void
    {
        $draw = $this->scenario(false);
        $this->postJson(route('backend.draw.regenerate-rr', $draw), ['rebuild_revision' => app(\App\Services\Draw\RoundRobinRebuildService::class)->revision($draw->fresh())] + ['revision' => app(\App\Services\Draw\GroupAssignmentService::class)->revision($draw->fresh())])->assertOk();
        $this->assertSame(4, $draw->drawFixtures()->count());
        $this->postJson(route('backend.draw.update-playoff-config', $draw), ['playoff_config' => $this->config()])->assertOk();
        $this->assertSame(8, $draw->drawFixtures()->where('stage', '!=', 'RR')->count());
    }

    public function test_incomplete_configuration_keeps_rr_and_manual_fallback_without_partial_brackets(): void
    {
        $draw = $this->scenario();
        $config = $this->config();
        $config[1]['size'] = 8;
        $draw->settings()->update(['playoff_config' => $config]);
        $this->postJson(route('backend.draw.regenerate-rr', $draw), ['rebuild_revision' => app(\App\Services\Draw\RoundRobinRebuildService::class)->revision($draw->fresh())] + ['revision' => app(\App\Services\Draw\GroupAssignmentService::class)->revision($draw->fresh())])->assertOk();
        $this->assertSame(4, $draw->drawFixtures()->count());
        $this->assertSame(0, $draw->drawFixtures()->where('stage', '!=', 'RR')->count());
    }

    public function test_auto_preparation_preserves_locked_published_and_recorded_draws(): void
    {
        $draw = $this->scenario();
        $fixture = Fixture::factory()->create(['draw_id' => $draw->id, 'stage' => 'RR', 'match_status' => 0]);
        foreach (['locked', 'published', 'oop_published'] as $flag) {
            $draw->update([$flag => true]);
            $this->assertSame(0, app(AutomaticPlayoffPreparationService::class)->prepare($draw));
            $draw->update([$flag => false]);
        }
        $fixture->update(['match_status' => 4]);
        // A retirement is protected even when legacy data has no set rows.
        $this->assertSame(0, app(AutomaticPlayoffPreparationService::class)->prepare($draw));
        $this->assertSame(1, $draw->drawFixtures()->count());
    }

    public function test_config_edits_replace_only_unbooked_placeholder_graph_and_keep_rr(): void
    {
        $draw = $this->scenario();
        $this->postJson(route('backend.draw.regenerate-rr', $draw), ['rebuild_revision' => app(\App\Services\Draw\RoundRobinRebuildService::class)->revision($draw->fresh())] + ['revision' => app(\App\Services\Draw\GroupAssignmentService::class)->revision($draw->fresh())])->assertOk();
        $rr = $draw->drawFixtures()->where('stage', 'RR')->orderBy('id')->pluck('id')->all();
        $old = $draw->drawFixtures()->where('stage', '!=', 'RR')->orderBy('id')->pluck('id')->all();
        $config = $this->config();
        $config[0]['positions'] = [2];
        $config[1]['positions'] = [1];
        $this->postJson(route('backend.draw.update-playoff-config', $draw), ['playoff_config' => $config])->assertOk();
        $this->assertSame($rr, $draw->drawFixtures()->where('stage', 'RR')->orderBy('id')->pluck('id')->all());
        $this->assertSame(0, $draw->drawFixtures()->whereIn('id', $old)->count());
        $main = $draw->drawFixtures()->where('stage', 'MAIN')->where('round', 1)->firstOrFail();
        $this->assertSame(2, (int) $main->registration1_source_position);
        $before = $draw->drawFixtures()->orderBy('id')->pluck('id')->all();
        $config[0]['size'] = 8;
        $this->postJson(route('backend.draw.update-playoff-config', $draw), ['playoff_config' => $config])->assertUnprocessable();
        $this->assertSame($before, $draw->drawFixtures()->orderBy('id')->pluck('id')->all());
        $this->assertSame(4, $draw->settings()->first()->playoff_config[0]['size']);
    }

    public function test_config_edit_with_saved_playoff_time_is_rejected_without_changing_graph_or_settings(): void
    {
        $draw = $this->scenario();
        $this->postJson(route('backend.draw.regenerate-rr', $draw), ['rebuild_revision' => app(\App\Services\Draw\RoundRobinRebuildService::class)->revision($draw->fresh())] + ['revision' => app(\App\Services\Draw\GroupAssignmentService::class)->revision($draw->fresh())])->assertOk();
        $playoff = $draw->drawFixtures()->where('stage', 'MAIN')->firstOrFail();
        $venue = Venue::forceCreate(['name' => 'Placeholder guard court']);
        $booking = OrderOfPlay::create(['draw_id' => $draw->id, 'fixture_id' => $playoff->id, 'venue_id' => $venue->id,
            'court' => '1', 'time' => '2026-10-31 10:00:00']);
        $config = $this->config();
        $config[0]['positions'] = [2];
        $config[1]['positions'] = [1];
        $this->postJson(route('backend.draw.update-playoff-config', $draw), ['playoff_config' => $config])->assertUnprocessable();
        $this->assertDatabaseHas('fixtures', ['id' => $playoff->id]);
        $this->assertDatabaseHas('order_of_plays', ['id' => $booking->id]);
        $this->assertSame([1], $draw->settings()->first()->playoff_config[0]['positions']);
    }
}
