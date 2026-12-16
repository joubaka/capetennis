<?php

namespace Tests\Feature\Draw;

use App\Models\{CategoryEvent, Draw, DrawAuditLog, Event, EventConvenor, Registration, User};
use App\Services\Draw\FlexibleMonradService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class FlexibleMonradSeedTest extends TestCase
{
    use RefreshDatabase;

    public function test_automatic_layout_stays_stable_through_manual_and_generated_swaps_without_exposing_seed_metadata(): void
    {
        [$draw, $admin, $draft, $players] = $this->context();
        $draft['seeds'] = [];
        foreach (['aa' => 1, 'ab' => 4, 'ba' => 2, 'bb' => 3] as $path => $seed) {
            $id = $draft['slots'][$path]['id'];
            $draft['seeds'][$id] = $seed;
            $draft['placement_sources'][$id] = ['basis' => 'nomination', 'path' => $path, 'seed' => $seed];
        }
        $service = app(FlexibleMonradService::class);
        $record = $service->save($draw, $draft, 0);
        $this->assertTrue($record->draft['seed_layout']);
        [$draft['slots']['aa'], $draft['slots']['bb']] = [$draft['slots']['bb'], $draft['slots']['aa']];
        $record = $service->save($draw->fresh(), $draft, 1);
        $this->assertTrue($record->draft['seed_layout']);
        $service->generate($draw->fresh(), 2);
        app(\App\Services\Draw\AlternateReplacementService::class)->swapPositions($draw->fresh(), $players[0]->id, $players[1]->id, 3);
        $this->assertTrue($service->state($draw->fresh())['main_draw_seed_layout']);
        $service->publish($draw->fresh(), 4, true);
        auth()->logout();
        $this->getJson(route('public.flexible-monrad.live', $draw))->assertOk()
            ->assertJsonPath('state.main_draw_seed_layout', true)
            ->assertJsonPath('state.draft.seed_layout', true)
            ->assertJsonMissingPath('state.draft.seeds')->assertJsonMissingPath('state.draft.placement_sources');
    }

    public function test_unseeded_legacy_layout_is_unchanged_without_an_explicit_layout_choice(): void
    {
        [$draw, , $draft] = $this->context();
        unset($draft['seeds']);
        $service = app(FlexibleMonradService::class);
        $record = $service->save($draw, $draft, 0);
        $this->assertFalse($record->draft['seed_layout']);
        $this->assertFalse($service->state($draw->fresh())['main_draw_seed_layout']);
        $this->assertSame($draft['slots'], $record->draft['slots']);
    }

    public function test_unsaved_automatic_layout_choice_survives_manual_edits_before_first_save(): void
    {
        [$draw, , $draft] = $this->context();
        $draft['seed_layout'] = true;
        foreach ($draft['slots'] as $path => $slot) $draft['placement_sources'][$slot['id']] = [
            'basis' => 'manual', 'path' => $path, 'seed' => $draft['seeds'][$slot['id']],
        ];
        [$draft['slots']['aa'], $draft['slots']['bb']] = [$draft['slots']['bb'], $draft['slots']['aa']];
        $service = app(FlexibleMonradService::class);
        $this->assertTrue($service->save($draw, $draft, 0)->draft['seed_layout']);
        $this->assertTrue($service->state($draw->fresh())['main_draw_seed_layout']);
    }

    private function context(): array
    {
        $event = Event::factory()->create();
        $category = CategoryEvent::factory()->create(['event_id' => $event->id]);
        $draw = Draw::factory()->create(['event_id' => $event->id, 'category_event_id' => $category->id]);
        $draw->settings()->create(['workflow' => 'monrad', 'num_sets' => 1]);
        Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);
        $admin = User::factory()->create()->assignRole('admin');
        DB::table('event_admins')->insert(['event_id' => $event->id, 'user_id' => $admin->id]);
        $players = Registration::factory()->count(4)->create();
        $slots = $seeds = [];
        foreach (['aa', 'ab', 'ba', 'bb'] as $index => $path) {
            $players[$index]->categoryEvents()->attach($category->id, ['status' => 'registered', 'payment_status_id' => 1]);
            $slots[$path] = ['type' => 'player', 'id' => $players[$index]->id];
            $seeds[$players[$index]->id] = $index + 1;
        }
        $this->actingAs($admin);
        return [$draw, $admin, ['size' => 4, 'slots' => $slots, 'seeds' => $seeds], $players];
    }

    private function pageConfig(Draw $draw): array
    {
        $response = $this->get(route('public.flexible-monrad.show', $draw))->assertOk();
        preg_match('/<script id="fm-config" type="application\/json">(.*?)<\/script>/s', $response->getContent(), $match);
        return json_decode($match[1], true, flags: JSON_THROW_ON_ERROR);
    }

    public function test_seed_display_choice_is_omitted_for_public_viewers_even_when_seeds_are_published(): void
    {
        [$draw, $admin, $draft] = $this->context();
        $service = app(FlexibleMonradService::class);
        $service->save($draw, $draft, 0);
        $service->generate($draw->fresh(), 1);
        $service->publish($draw->fresh(), 2, true);

        foreach ([false, true] as $publicSeeds) {
            if ($publicSeeds) $service->showSeedsPublicly($draw->fresh(), 3, true);
            auth()->logout();
            foreach ([null, User::factory()->create()] as $viewer) {
                if ($viewer) $this->actingAs($viewer);
                $this->get(route('public.flexible-monrad.show', $draw))->assertOk()
                    ->assertDontSee('id="fm-draw-options"', false)
                    ->assertDontSee('id="fm-seed-display-dialog"', false)
                    ->assertDontSee('id="fm-seed-display-open"', false);
                $config = $this->pageConfig($draw);
                $this->assertFalse($config['canChooseSeedDisplay']);
                if ($publicSeeds) $this->assertEquals($draft['seeds'], $config['state']['draft']['seeds']);
                else $this->assertArrayNotHasKey('seeds', $config['state']['draft']);
                if ($viewer) $this->putJson(route('flexible-monrad.seed-visibility', $draw), [
                    'revision' => $publicSeeds ? 4 : 3, 'show_seeds_publicly' => ! $publicSeeds,
                ])->assertForbidden();
            }
        }

        Role::firstOrCreate(['name' => 'super-user', 'guard_name' => 'web']);
        foreach ([$admin, User::factory()->create()->assignRole('super-user')] as $manager) {
            $this->actingAs($manager)->get(route('public.flexible-monrad.show', $draw))->assertOk()
                ->assertSee('id="fm-seed-display-open"', false)
                ->assertSee('id="fm-seed-display-dialog"', false);
            $this->assertTrue($this->pageConfig($draw)['canChooseSeedDisplay']);
        }
    }

    public function test_seed_identity_survives_moves_and_generation_and_public_visibility_is_presentation_only(): void
    {
        [$draw, $admin, $draft] = $this->context();
        $service = app(FlexibleMonradService::class);
        $service->save($draw, $draft, 0);
        [$draft['slots']['aa'], $draft['slots']['bb']] = [$draft['slots']['bb'], $draft['slots']['aa']];
        $service->save($draw->fresh(), $draft, 1);
        $record = $service->generate($draw->fresh(), 2);
        $this->assertEquals($draft['seeds'], $record->draft['seeds']);
        $this->assertSame($draft['slots'], $record->draft['slots']);
        $this->assertFalse($record->draft['show_seeds_publicly']);
        $service->publish($draw->fresh(), 3, true);
        $fixtures = $draw->drawFixtures()->orderBy('id')->get()->toJson();
        $graph = $record->fresh()->graph;
        $map = $record->fresh()->fixture_map;

        // The management role sees every assigned seed, even on the public viewer.
        $this->get(route('public.flexible-monrad.show', $draw))->assertOk()->assertHeader('Cache-Control', 'max-age=0, must-revalidate, no-cache, no-store, private');
        $this->assertEquals($draft['seeds'], $this->pageConfig($draw)['state']['draft']['seeds']);
        $this->assertEquals($draft['seeds'], $this->getJson(route('public.flexible-monrad.live', $draw))->assertOk()->json('state.draft.seeds'));
        auth()->logout();
        $this->assertArrayNotHasKey('seeds', $this->pageConfig($draw)['state']['draft']);
        $this->getJson(route('public.flexible-monrad.live', $draw))->assertOk()->assertJsonMissingPath('state.draft.seeds')->assertJsonPath('placement', null);
        $this->actingAs(User::factory()->create());
        $this->assertArrayNotHasKey('seeds', $this->pageConfig($draw)['state']['draft']);
        $this->getJson(route('public.flexible-monrad.live', $draw))->assertOk()->assertJsonMissingPath('state.draft.seeds');
        Role::firstOrCreate(['name' => 'super-user', 'guard_name' => 'web']);
        $this->actingAs(User::factory()->create()->assignRole('super-user'));
        $this->assertEquals($draft['seeds'], $this->pageConfig($draw)['state']['draft']['seeds']);
        $this->assertEquals($draft['seeds'], $this->getJson(route('public.flexible-monrad.live', $draw))->assertOk()->json('state.draft.seeds'));

        $this->actingAs($admin);
        $url = route('flexible-monrad.seed-visibility', $draw);
        $this->putJson($url, ['revision' => 4, 'show_seeds_publicly' => true])->assertOk()->assertJsonPath('revision', 5);
        $this->putJson($url, ['revision' => 5, 'show_seeds_publicly' => true])->assertOk()->assertJsonPath('revision', 5);
        $this->putJson($url, ['revision' => 4, 'show_seeds_publicly' => false])->assertConflict();
        $this->assertTrue((bool) $draw->fresh()->published);
        $this->assertSame($fixtures, $draw->drawFixtures()->orderBy('id')->get()->toJson());
        $this->assertSame($graph, $record->fresh()->graph);
        $this->assertSame($map, $record->fresh()->fixture_map);
        $this->assertSame(1, DrawAuditLog::where('draw_id', $draw->id)->where('action', 'monrad_seed_visibility_changed')->count());
        auth()->logout();
        $this->assertEquals($draft['seeds'], $this->pageConfig($draw)['state']['draft']['seeds']);
        $this->getJson(route('public.flexible-monrad.live', $draw))->assertOk()->assertJsonPath('state.draft.show_seeds_publicly', true);

        $this->actingAs(User::factory()->create()->assignRole('admin'));
        $this->putJson($url, ['revision' => 5, 'show_seeds_publicly' => false])->assertForbidden();
        $this->actingAs($admin);
        $draw->update(['locked' => true]);
        $this->putJson($url, ['revision' => 5, 'show_seeds_publicly' => false])->assertConflict();
        $draw->update(['locked' => false]);
        $this->putJson($url, ['revision' => 5, 'show_seeds_publicly' => false])->assertOk()->assertJsonPath('revision', 6);
        auth()->logout();
        $this->getJson(route('public.flexible-monrad.live', $draw))->assertOk()->assertJsonMissingPath('state.draft.seeds');
        $draw->refresh()->update(['published' => false]);
        $this->getJson(route('public.flexible-monrad.live', $draw))->assertForbidden();
    }

    public function test_seed_validation_rejects_foreign_duplicate_and_out_of_range_values_without_inventing_legacy_seeds(): void
    {
        [$draw, $admin, $draft, $players] = $this->context();
        $url = route('flexible-monrad.save', $draw);
        $foreign = Registration::factory()->create();
        foreach ([[$foreign->id => 1], [$players[0]->id => 1, $players[1]->id => 1], [$players[0]->id => 5], ['bad' => 1]] as $seeds) {
            $this->putJson($url, ['revision' => 0, 'draft' => array_replace($draft, ['seeds' => $seeds])])->assertUnprocessable();
            $this->assertDatabaseCount('flexible_monrad_draws', 0);
        }
        unset($draft['seeds']);
        $this->putJson($url, ['revision' => 0, 'draft' => $draft])->assertOk()->assertJsonPath('draft.seeds', []);
        $this->assertDatabaseCount('fixtures', 0);
        $unplaced = Registration::factory()->create();
        $unplaced->categoryEvents()->attach($draw->category_event_id, ['status' => 'registered', 'payment_status_id' => 1]);
        $draft['seeds'] = [$unplaced->id => 1];
        $draft['show_seeds_publicly'] = true;
        $this->putJson($url, ['revision' => 1, 'draft' => $draft])->assertOk()
            ->assertJsonPath('draft.show_seeds_publicly', false)->assertJsonPath('revision', 2);
        $convenor = User::factory()->create();
        EventConvenor::create(['event_id' => $draw->event_id, 'user_id' => $convenor->id, 'role' => 'convenor']);
        $this->actingAs($convenor);
        $this->putJson($url, ['revision' => 2, 'draft' => $draft])->assertOk()
            ->assertJsonPath('draft.show_seeds_publicly', false)->assertJsonPath('revision', 3);
        $this->putJson(route('flexible-monrad.seed-visibility', $draw), ['revision' => 3, 'show_seeds_publicly' => true])->assertForbidden();
        $this->actingAs($admin);
        $service = app(FlexibleMonradService::class);
        $service->generate($draw->fresh(), 3);
        $service->publish($draw->fresh(), 4, true);
        $service->showSeedsPublicly($draw->fresh(), 5, true);
        $this->assertSame([], $this->pageConfig($draw)['state']['draft']['seeds'], 'Even administrators see only graph participants on the public viewer.');
        $this->assertSame($draft['seeds'], $service->state($draw->fresh())['draft']['seeds']);
        auth()->logout();
        $this->assertSame([], $this->pageConfig($draw)['state']['draft']['seeds']);
        $this->getJson(route('public.flexible-monrad.live', $draw))->assertOk()->assertJsonPath('state.draft.seeds', []);
    }
}
