<?php

namespace Tests\Feature\Draw;

use App\Models\{CategoryEvent, CategoryEventRegistration, Draw, Event, EventType, Player, Registration, User};
use App\Services\Draw\InterproRoundRobinFormat;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\{DB, Mail, Notification, Queue};
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class InterproGuidedFlowTest extends TestCase
{
    use RefreshDatabase;

    public function test_guided_setup_and_dedicated_challenges_render_without_mutating_the_draw(): void
    {
        Mail::fake(); Notification::fake(); Queue::fake();
        $type = DB::table('eventtypes')->insertGetId(['name' => 'Fictional guided tournament', 'type' => EventType::INDIVIDUAL, 'code' => 'fictional_guided']);
        $event = Event::factory()->create(['eventType' => $type, 'name' => 'Fictional guided tournament']);
        $category = CategoryEvent::factory()->create(['event_id' => $event->id]);
        $draw = Draw::factory()->create(['event_id' => $event->id, 'category_event_id' => $category->id,
            'drawName' => 'Fictional Interpro draw', 'published' => false, 'oop_published' => false, 'locked' => false]);
        $draw->settings()->create(['workflow' => 'round_robin_playoffs', 'preset_key' => InterproRoundRobinFormat::PRESET,
            'playoff_config' => InterproRoundRobinFormat::configuration(), 'boxes' => 4, 'num_sets' => 1, 'score_format' => 'one_set_to_6', 'playoff_score_format' => 'one_set_to_6']);
        Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);
        $admin = User::factory()->create()->assignRole('admin');
        DB::table('event_admins')->insert(['event_id' => $event->id, 'user_id' => $admin->id]);
        $this->actingAs($admin);
        foreach (['A', 'B', 'C', 'D'] as $name) {
            $group = $draw->groups()->create(['name' => $name]);
            for ($index = 1; $index <= 3; $index++) {
                $registration = Registration::factory()->create();
                $registration->players()->attach(Player::factory()->create(['name' => 'Fictional '.$name, 'surname' => 'Player '.$index])->id);
                CategoryEventRegistration::factory()->create(['category_event_id' => $category->id, 'registration_id' => $registration->id, 'payment_status_id' => 1]);
                $group->registrations()->attach($registration->id, ['seed' => $index]);
            }
        }
        $before = $draw->settings()->first()->getAttributes();
        $setup = $this->get(route('draw.setup.show', $draw))->assertOk()
            ->assertSee('data-format-stage="format"', false)->assertSee('data-format-stage="challenges"', false)
            ->assertSee('Continue challenges: winners play winners')->assertSee('First result stands for challenges');
        $workspace = $this->get(route('backend.draw.roundrobin.show', $draw))->assertOk()
            ->assertSee('data-workspace-compact', false)->assertSee('id="challenges-pane"', false)
            ->assertSee('Four groups: A–D')
            ->assertSee('10 v 11')->assertSee('name="challenge_continuation"', false);
        $this->assertSame($before, $draw->settings()->first()->getAttributes());
        $this->assertSame(0, $draw->drawFixtures()->count());
        if (getenv('INTERPRO_GUIDED_EXPORT') === '1') {
            $directory = storage_path('app/testing/interpro-guided');
            if (!is_dir($directory)) mkdir($directory, 0777, true);
            file_put_contents($directory.'/setup.html', $setup->getContent());
            file_put_contents($directory.'/workspace.html', $workspace->getContent());
        }
        $config = $draw->settings()->first()->playoff_config;
        $config[0]['trials_confirmed'] = true;
        $draw->settings()->update(['playoff_config' => $config]);
        $confirmed = $this->get(route('backend.draw.roundrobin.show', $draw))->assertOk()
            ->assertSee('id="interpro-challenge-settings"', false)->assertSee('Also exclude rematches from the group draw');
        if (getenv('INTERPRO_GUIDED_EXPORT') === '1') file_put_contents(storage_path('app/testing/interpro-guided/confirmed.html'), $confirmed->getContent());
        $draw->update(['locked' => true]);
        $readonly = $this->get(route('backend.draw.roundrobin.show', $draw))->assertOk()
            ->assertSee('data-rules-editable="0"', false);
        if (getenv('INTERPRO_GUIDED_EXPORT') === '1') file_put_contents(storage_path('app/testing/interpro-guided/readonly.html'), $readonly->getContent());
    }
}
