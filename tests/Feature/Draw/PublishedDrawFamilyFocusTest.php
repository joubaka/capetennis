<?php

namespace Tests\Feature\Draw;

use App\Models\{CategoryEvent, Draw, Event, Fixture, Player, Registration, User};
use App\Services\Draw\FlexibleMonradService;
use App\Services\PublishedDrawFamilyFocus;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PublishedDrawFamilyFocusTest extends TestCase
{
    use RefreshDatabase;

    private function context(): array
    {
        $event = Event::factory()->create(['published' => true]);
        $category = CategoryEvent::factory()->create(['event_id' => $event->id]);
        $draw = Draw::factory()->create(['event_id' => $event->id, 'category_event_id' => $category->id, 'published' => false, 'locked' => false]);
        $draw->settings()->create(['workflow' => 'custom_monrad', 'num_sets' => 1]);
        $admin = User::factory()->create();
        $event->admins()->attach($admin);
        $this->actingAs($admin);
        $players = Player::factory()->count(4)->create();
        $registrations = Registration::factory()->count(4)->create();
        $slots = [];
        foreach (['aa', 'ab', 'ba', 'bb'] as $index => $path) {
            $registrations[$index]->players()->attach($players[$index]->id);
            $registrations[$index]->categoryEvents()->attach($category->id, ['status' => 'registered', 'payment_status_id' => 1]);
            $slots[$path] = ['type' => 'player', 'id' => $registrations[$index]->id];
        }
        $service = app(FlexibleMonradService::class);
        $service->save($draw, ['size' => 4, 'slots' => $slots], 0);
        $record = $service->generate($draw, 1);
        $draw->update(['published' => true]);
        $parent = User::factory()->create();
        $parent->players()->attach($players[0]->id);
        $this->actingAs($parent);
        return [$draw, $record, $players, $registrations, $parent, $admin];
    }

    public function test_free_family_focus_exposes_only_linked_draw_players_and_honours_eligible_remembered_player(): void
    {
        [$draw, $record, $players, $registrations, $parent] = $this->context();
        $players[1]->update(['userId' => $parent->id]);
        $outside = Player::factory()->create(['userId' => $parent->id]);
        $focus = app(PublishedDrawFamilyFocus::class)->context($draw->fresh(), $parent, $players[1]->id);
        $this->assertSame([$players[0]->id, $players[1]->id], collect($focus['players'])->pluck('id')->sort()->values()->all());
        $this->assertSame($players[1]->id, $focus['selected_player_id']);
        $this->assertSame($record->fixture_map['main_a'], $focus['players'][0]['fixture_id']);
        foreach ($focus['players'] as $choice) {
            $index = $players->search(fn ($player) => (int) $player->id === $choice['id']);
            $this->assertSame((int) $registrations[$index]->id, $choice['registration_id']);
        }
        $this->assertArrayNotHasKey('rating', $focus['players'][0]);
        $this->assertNotContains($outside->id, array_column($focus['players'], 'id'));
        $fallback = app(PublishedDrawFamilyFocus::class)->context($draw->fresh(), $parent, $outside->id);
        $this->assertContains($fallback['selected_player_id'], [$players[0]->id, $players[1]->id]);
        $this->assertNull(app(PublishedDrawFamilyFocus::class)->context($draw->fresh(), User::factory()->create()));
        $this->assertNull(app(PublishedDrawFamilyFocus::class)->context($draw->fresh(), null));
    }

    public function test_next_real_feed_in_assignment_and_latest_completed_fallback_do_not_follow_speculative_sources(): void
    {
        [$draw, $record, , , $parent, $admin] = $this->context();
        $service = app(FlexibleMonradService::class);
        $this->actingAs($admin);
        $first = Fixture::findOrFail($record->fixture_map['main_a']);
        $service->score($draw, $first->id, [[2, 6]], 2, false);
        $focus = app(PublishedDrawFamilyFocus::class)->context($draw->fresh(), $parent);
        $this->assertSame($record->fixture_map['place_3'], $focus['players'][0]['fixture_id']);
        $this->assertSame('next', $focus['players'][0]['kind']);
        // The player's actual next slot is known even while the opponent is pending.
        $this->assertNull(Fixture::findOrFail($record->fixture_map['place_3'])->registration2_id);
        $other = Fixture::findOrFail($record->fixture_map['main_b']);
        $service->score($draw, $other->id, [[6, 2]], $record->fresh()->revision, false);
        $service->score($draw, $record->fixture_map['place_3'], [[6, 2]], $record->fresh()->revision, false);
        $focus = app(PublishedDrawFamilyFocus::class)->context($draw->fresh(), $parent);
        $this->assertSame($record->fixture_map['place_3'], $focus['players'][0]['fixture_id']);
        $this->assertSame('latest', $focus['players'][0]['kind']);
        $first->touch();
        $this->assertSame($record->fixture_map['place_3'], app(PublishedDrawFamilyFocus::class)->context($draw->fresh(), $parent)['players'][0]['fixture_id']);
    }

    public function test_partial_scores_remain_upcoming_and_playing_has_priority_without_leaking_unpublished_times(): void
    {
        [$draw, $record, , $registrations, $parent] = $this->context();
        $first = Fixture::findOrFail($record->fixture_map['main_a']);
        $first->fixtureResults()->create(['set_nr' => 1, 'registration1_score' => 3, 'registration2_score' => 2]);
        $first->update(['match_status' => 2]);
        $later = Fixture::findOrFail($record->fixture_map['main_final']);
        $later->update(['registration1_id' => $registrations[0]->id]);
        $focus = app(PublishedDrawFamilyFocus::class)->context($draw->fresh(), $parent);
        $this->assertSame($first->id, $focus['players'][0]['fixture_id']);
        $this->assertSame('next', $focus['players'][0]['kind']);
        $this->assertArrayNotHasKey('time', $focus['players'][0]);
        $this->assertArrayNotHasKey('schedule', $focus['players'][0]);
    }

    public function test_public_page_is_private_free_of_plus_requirement_and_admin_and_guest_pages_are_not_personalized(): void
    {
        [$draw, , $players, , $parent] = $this->context();
        $response = $this->withSession(['my_tennis.selected_player' => $players[0]->id])->get(route('public.flexible-monrad.show', $draw))->assertOk();
        $response->assertSee('data-draw-family-focus', false)->assertSee('data-family-config', false);
        $this->assertStringContainsString('private', $response->headers->get('Cache-Control'));
        $this->assertStringContainsString('no-store', $response->headers->get('Cache-Control'));
        if (getenv('CT_FAMILY_FOCUS_QA_HTML') === '1') {
            $path = storage_path('app/testing/family-focus');
            if (!is_dir($path)) mkdir($path, 0777, true);
            file_put_contents($path.'/flexible-monrad.html', $response->getContent());
        }
        auth()->logout();
        $this->get(route('public.flexible-monrad.show', $draw))->assertOk()->assertDontSee('data-draw-family-focus', false);
        $this->actingAs($parent);
        $draw->update(['published' => false]);
        $this->assertNull(app(PublishedDrawFamilyFocus::class)->context($draw->fresh(), $parent));
    }

    public function test_unlink_and_staff_preview_do_not_grant_focus_and_foreign_event_entry_does_not_join_this_draw(): void
    {
        [$draw, , $players, , $parent] = $this->context();
        \App\Models\PlayerFamilyRelationship::create(['player_id' => $players[0]->id, 'user_id' => $parent->id,
            'kind' => 'staff_preview', 'basis' => 'staff_preview', 'verified_by' => $parent->id]);
        $this->assertNull(app(PublishedDrawFamilyFocus::class)->context($draw->fresh(), $parent));
        \App\Models\PlayerFamilyRelationship::query()->delete();
        $parent->players()->detach($players[0]->id);
        $this->assertNull(app(PublishedDrawFamilyFocus::class)->context($draw->fresh(), $parent));
        $foreignPlayer = Player::factory()->create(['email' => $parent->email]);
        $foreign = Registration::factory()->create();
        $foreign->players()->attach($foreignPlayer->id);
        $foreign->categoryEvents()->attach(CategoryEvent::factory()->create()->id);
        $parent->players()->attach($foreignPlayer->id);
        Fixture::factory()->create(['draw_id' => $draw->id, 'registration1_id' => $foreign->id]);
        $this->assertNull(app(PublishedDrawFamilyFocus::class)->context($draw->fresh(), $parent));
    }

    public function test_public_round_robin_and_ordinary_fixtures_have_free_focus_outside_polling_fragments(): void
    {
        [$original, , , $registrations, $parent] = $this->context();
        foreach (['round_robin', 'playoffs'] as $workflow) {
            $draw = Draw::factory()->create(['event_id' => $original->event_id, 'category_event_id' => $original->category_event_id,
                'published' => true, 'locked' => false]);
            $draw->settings()->create(['workflow' => $workflow, 'num_sets' => 1, 'score_format' => 'one_set_to_6', 'boxes' => 1]);
            $group = $draw->groups()->create(['name' => 'A']);
            foreach ($registrations->take(2) as $registration) $group->registrations()->attach($registration->id);
            $fixture = Fixture::factory()->create(['draw_id' => $draw->id, 'stage' => 'RR', 'draw_group_id' => $group->id,
                'registration1_id' => $registrations[0]->id, 'registration2_id' => $registrations[1]->id,
                'winner_registration' => null, 'match_status' => 0, 'match_nr' => 1]);
            $response = $this->get(route('frontend.fixtures.index', $draw))->assertOk()->assertSee('data-draw-family-focus', false);
            $this->assertStringContainsString('private', $response->headers->get('Cache-Control'));
            $this->assertSame($fixture->id, app(PublishedDrawFamilyFocus::class)->context($draw->fresh(), $parent)['players'][0]['fixture_id']);
            if (getenv('CT_FAMILY_FOCUS_QA_HTML') === '1') file_put_contents(storage_path('app/testing/family-focus/'.$workflow.'.html'), $response->getContent());
        }
    }

    public function test_timed_draws_are_completed_and_working_times_do_not_choose_a_private_next_match(): void
    {
        [$original, , , $registrations, $parent] = $this->context();
        $draw = Draw::factory()->create(['event_id' => $original->event_id, 'category_event_id' => $original->category_event_id,
            'published' => true, 'oop_published' => false]);
        $draw->settings()->create(['workflow' => 'round_robin', 'score_format' => 'timed', 'num_sets' => 1]);
        $first = Fixture::factory()->create(['draw_id' => $draw->id, 'stage' => 'RR', 'match_nr' => 1, 'round' => 1,
            'registration1_id' => $registrations[0]->id, 'registration2_id' => $registrations[1]->id, 'match_status' => 0]);
        $later = Fixture::factory()->create(['draw_id' => $draw->id, 'stage' => 'RR', 'match_nr' => 2, 'round' => 2,
            'registration1_id' => $registrations[0]->id, 'registration2_id' => $registrations[2]->id, 'match_status' => 0]);
        $venue = \App\Models\Venue::forceCreate(['name' => 'Private working venue']);
        foreach ([[$first, '11:00:00'], [$later, '08:00:00']] as [$fixture, $time]) {
            \App\Models\OrderOfPlay::create(['draw_id' => $draw->id, 'fixture_id' => $fixture->id,
                'venue_id' => $venue->id, 'court' => '1', 'time' => now()->toDateString().' '.$time]);
        }
        $focus = app(PublishedDrawFamilyFocus::class)->context($draw->fresh(), $parent);
        $this->assertSame($first->id, $focus['players'][0]['fixture_id']);
        foreach ([$first, $later] as $fixture) {
            $fixture->fixtureResults()->create(['set_nr' => 1, 'registration1_score' => 5, 'registration2_score' => 5]);
            $fixture->update(['match_status' => 1, 'winner_registration' => null]);
        }
        $focus = app(PublishedDrawFamilyFocus::class)->context($draw->fresh(), $parent);
        $this->assertSame($later->id, $focus['players'][0]['fixture_id']);
        $this->assertSame('latest', $focus['players'][0]['kind']);
        $this->assertStringNotContainsString('Private working venue', json_encode($focus));
    }
}
