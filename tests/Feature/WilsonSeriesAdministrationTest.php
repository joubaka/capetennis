<?php

namespace Tests\Feature;

use App\Models\{CategoryEvent, Draw, Event, EventType, RankType, Series, User};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\{DB, Gate, Mail, Queue, Schema};
use Illuminate\Database\Schema\Blueprint;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class WilsonSeriesAdministrationTest extends TestCase
{
    use RefreshDatabase;

    private function admin(): User
    {
        Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);
        return User::factory()->create()->assignRole('admin');
    }

    private function series(): Series
    {
        return Series::create(['name' => 'Synthetic Wilson series', 'year' => 2027, 'best_num_of_scores' => 3]);
    }

    private function event(Series $series, ?User $admin = null): Event
    {
        if (! EventType::find(1)) EventType::forceCreate(['id' => 1, 'name' => 'Individual', 'type' => EventType::INDIVIDUAL]);
        $event = Event::factory()->create(['eventType' => 1, 'series_id' => $series->id]);
        if ($admin) $event->admins()->attach($admin->id);
        return $event;
    }

    private function configured(Series $series, User $coordinator): void
    {
        $series->forceFill(['ownership_configured_at' => now()])->save();
        $series->coordinators()->sync([$coordinator->id]);
    }

    private function capture(string $name, $response): void
    {
        if ($directory = getenv('WILSON_SERIES_QA_DIR') ?: getenv('WILSON_QA_HTML_DIR')) file_put_contents($directory.'/'.$name.'.html', $response->getContent());
    }

    public function test_legacy_ranking_access_survives_but_one_leg_admin_cannot_change_series_membership(): void
    {
        $admin = $this->admin();
        $series = $this->series();
        $own = $this->event($series, $admin);
        $foreign = $this->event($series);
        $this->actingAs($admin);
        $this->assertTrue(Gate::allows('update', $series));
        $this->assertFalse(Gate::allows('manageEvents', $series));
        $this->post(route('series.events.copy', [$series, $own]))->assertForbidden();
        $this->delete(route('series.events.remove', [$series, $foreign]))->assertForbidden();
        $this->assertDatabaseCount('events', 2);
        $this->assertSame($series->id, $foreign->fresh()->series_id);
    }

    public function test_explicit_coordinators_separate_series_access_without_removing_leg_access(): void
    {
        $coordinator = $this->admin(); $legAdmin = $this->admin();
        $series = $this->series();
        $event = $this->event($series, $legAdmin);
        $sibling = $this->event($series);
        $sibling->update(['name' => 'Unrelated private sibling', 'published' => false]);
        $this->configured($series, $coordinator);
        $this->actingAs($legAdmin);
        $this->assertTrue(Gate::allows('view', $series));
        $this->assertFalse(Gate::allows('update', $series));
        $this->assertTrue(Gate::allows('event.settings.manage', $event));
        $page = $this->get(route('series.show', $series))->assertOk()->assertSee('Your events in this series')->assertDontSee('Recalculate Rankings');
        $this->capture('series-leg-home', $page);
        $this->get(route('series.events', $series))->assertOk()->assertSee($event->name)->assertDontSee('Unrelated private sibling')->assertDontSee('Create New Event in Series');
        $this->get(route('series.settings', $series))->assertForbidden();
        $this->actingAs($coordinator);
        $this->assertTrue(Gate::allows('update', $series));
        $this->assertTrue(Gate::allows('manageEvents', $series));
    }

    public function test_outsiders_cannot_read_or_mutate_series_or_legacy_event_settings(): void
    {
        $owner = $this->admin(); $outsider = $this->admin();
        $series = $this->series(); $event = $this->event($series, $owner);
        $before = $event->fresh()->getAttributes();
        $this->actingAs($outsider);
        $this->get(route('series.show', $series))->assertForbidden();
        $this->get(route('series.events', $series))->assertForbidden();
        $this->post(route('series.events.add', $series), ['event_id' => $event->id])->assertForbidden();
        $this->post(route('series.events.create', $series), ['name' => 'Rejected', 'eventType' => 1])->assertForbidden();
        $this->post(route('series.events.copy', [$series, $event]))->assertForbidden();
        $this->delete(route('series.destroy', $series))->assertForbidden();
        $this->get(route('backend.events.edit', $event))->assertForbidden();
        $this->patchJson(route('backend.events.update', $event), ['name' => 'Tampered', 'eventType' => 1])->assertForbidden();
        $this->assertSame($before, $event->fresh()->getAttributes());
        $this->assertDatabaseCount('events', 1);
        $this->assertDatabaseCount('series', 1);
    }

    public function test_next_leg_copies_only_setup_and_retains_actor_without_competition_or_financial_history(): void
    {
        $this->ensureOptionalCalendarFixture();
        $admin = $this->admin(); $other = $this->admin();
        $series = $this->series(); $source = $this->event($series, $admin);
        $source->admins()->attach($other->id);
        $source->update(['status' => 'completed', 'results_published' => true]);
        $source->forceFill(['calendar_region' => 'winelands'])->save();
        $category = CategoryEvent::factory()->create([
            'event_id' => $source->id, 'entry_fee' => 175, 'entry_limit' => 24,
            'locked_at' => now(), 'nominations_published' => true,
            'cancelled_at' => now(), 'cancellation' => ['reason' => 'Synthetic cancellation'],
        ]);
        Draw::factory()->create(['event_id' => $source->id, 'published' => true]);
        $tables = ['draws', 'fixtures', 'registrations', 'category_event_registrations', 'category_results', 'transactions_pf', 'wallet_transactions', 'event_convenors'];
        $before = collect($tables)->mapWithKeys(fn ($table) => [$table => DB::table($table)->count()]);
        $sourceBefore = $source->fresh()->getAttributes();
        Mail::fake(); Queue::fake();
        $response = $this->actingAs($admin)->post(route('series.events.copy', [$series, $source]))->assertRedirect();
        $copy = Event::where('id', '!=', $source->id)->sole();
        $response->assertRedirect(route('admin.events.settings', $copy));
        $this->assertFalse($copy->published); $this->assertFalse($copy->signUp); $this->assertFalse($copy->results_published);
        $this->assertSame('draft', $copy->status);
        $this->assertSame('winelands', $copy->getRawOriginal('calendar_region'));
        $this->assertNull($copy->start_date); $this->assertNull($copy->end_date); $this->assertNull($copy->withdrawal_deadline);
        $this->assertSame([$admin->id], $copy->admins()->pluck('users.id')->all());
        $copied = $copy->categoryEvents()->sole();
        $this->assertSame($category->category_id, $copied->category_id);
        $this->assertEquals(175, $copied->entry_fee); $this->assertSame(24, $copied->entry_limit);
        $this->assertNull($copied->locked_at); $this->assertNull($copied->cancelled_at); $this->assertFalse((bool) $copied->nominations_published);
        $this->assertSame($sourceBefore, $source->fresh()->getAttributes());
        foreach ($before as $table => $count) $this->assertDatabaseCount($table, $count);
        $this->assertTrue(Gate::allows('event.settings.manage', $copy));
        Mail::assertNothingSent(); Queue::assertNothingPushed();
    }

    public function test_next_leg_copy_works_without_optional_calendar_column_and_preserves_private_setup_only_boundary(): void
    {
        $hasIndex = Schema::hasIndex('events', ['calendar_region']);
        $hasColumn = Schema::hasColumn('events', 'calendar_region');
        if (($hasIndex || $hasColumn) && DB::connection()->getDriverName() !== 'sqlite') {
            $this->markTestSkipped('Removing the optional calendar fixture requires transactional SQLite DDL.');
        }
        if ($hasIndex) Schema::table('events', fn (Blueprint $table) => $table->dropIndex(['calendar_region']));
        if ($hasColumn) Schema::table('events', fn (Blueprint $table) => $table->dropColumn('calendar_region'));
        $admin = $this->admin(); $series = $this->series(); $source = $this->event($series, $admin);
        CategoryEvent::factory()->create(['event_id' => $source->id, 'locked_at' => now()]);
        Draw::factory()->create(['event_id' => $source->id, 'published' => true]);
        $sourceBefore = $source->fresh()->getAttributes();
        $tables = ['draws', 'fixtures', 'registrations', 'category_event_registrations', 'category_results', 'transactions_pf', 'wallet_transactions', 'event_convenors'];
        $before = collect($tables)->mapWithKeys(fn ($table) => [$table => DB::table($table)->count()]);
        Mail::fake(); Queue::fake();
        $response = $this->actingAs($admin)->post(route('series.events.copy', [$series, $source]));
        $copy = Event::where('id', '!=', $source->id)->sole();
        $response->assertRedirect(route('admin.events.settings', $copy));
        $this->assertArrayNotHasKey('calendar_region', $copy->getAttributes());
        $this->assertFalse($copy->published); $this->assertFalse($copy->signUp); $this->assertFalse($copy->results_published);
        $this->assertSame('draft', $copy->status);
        $this->assertNull($copy->start_date); $this->assertNull($copy->end_date);
        $this->assertNull($copy->categoryEvents()->sole()->locked_at);
        $this->assertSame([$admin->id], $copy->admins()->pluck('users.id')->all());
        $this->assertSame($sourceBefore, $source->fresh()->getAttributes());
        foreach ($before as $table => $count) $this->assertDatabaseCount($table, $count);
        Mail::assertNothingSent(); Queue::assertNothingPushed();
    }

    private function wilsonInput(): array
    {
        return [
            'town' => 'Paarl', 'start_date' => '2027-02-13', 'venue_notes' => 'Club courts',
            'entryFee' => 310, 'deadline' => 10,
        ];
    }

    public function test_wilson_template_converts_legacy_setup_only_and_requires_a_fee_decision(): void
    {
        $admin = $this->admin();
        $series = $this->series();
        $this->configured($series, $admin);
        $source = $this->event($series, $admin);
        if (! EventType::find(6)) {
            EventType::forceCreate(['id' => 6, 'name' => 'Individual Pdf', 'type' => EventType::INDIVIDUAL]);
        }
        $source->forceFill(['eventType' => 6, 'entryFee' => 285, 'name' => 'Legacy leg'])->save();
        foreach ([285, 175, 0] as $fee) {
            CategoryEvent::factory()->create(['event_id' => $source->id, 'entry_fee' => $fee, 'entry_limit' => 24, 'locked_at' => now()]);
        }
        $before = $source->fresh()->getAttributes();
        $url = route('series.events.wilson', $series);
        $input = $this->wilsonInput() + ['source_event_id' => $source->id, 'published' => 1, 'signUp' => 1, 'eventType' => 6];
        $this->actingAs($admin)->post($url, $input)->assertSessionHasErrors('fee_policy');
        $this->assertDatabaseCount('events', 1);
        $input['fee_policy'] = 'preserve';
        $response = $this->post($url, $input);
        $response->assertSessionHasNoErrors();
        $leg = $series->events()->where('name', 'Wilson Series 2027 – Paarl')->sole();
        $response->assertRedirect(route('admin.events.settings', $leg));
        $this->assertSame(1, (int) $leg->eventType);
        $this->assertSame('draft', $leg->status);
        $this->assertFalse((bool) $leg->published);
        $this->assertFalse((bool) $leg->signUp);
        $this->assertEquals(310, $leg->entryFee);
        $this->assertEquals(10, $leg->deadline);
        $this->assertSame([$admin->id], $leg->admins()->pluck('users.id')->all());
        $this->assertSame(1, $leg->categoryEvents()->whereNull('entry_fee')->count());
        $leg->update(['entryFee' => 330]);
        $this->assertEquals([0, 175, 330], $leg->categoryEvents()->get()->map->effectiveEntryFee()->sort()->values()->all());
        $this->assertSame(3, $leg->categoryEvents()->whereNull('locked_at')->where('entry_limit', 24)->count());
        $this->post($url, $input)->assertSessionHasErrors();
        $this->assertDatabaseCount('events', 2);
        $this->assertSame($before, $source->fresh()->getAttributes());
        $this->capture('wilson-template', $this->get(route('series.events', $series))->assertOk()->assertSee('wilson-dashboard'));
        $this->post($url, ['town' => 'Strand', 'fee_policy' => 'uniform'] + $input)->assertSessionHasNoErrors();
        $uniform = $series->events()->where('name', 'Wilson Series 2027 – Strand')->sole();
        $this->assertSame(3, $uniform->categoryEvents()->whereNull('entry_fee')->count());
    }

    public function test_wilson_template_requires_both_series_and_source_authority(): void
    {
        $owner = $this->admin();
        $admin = $this->admin();
        $series = $this->series();
        $this->configured($series, $owner);
        $source = $this->event($series, $admin);
        $source->update(['entryFee' => 943]);
        $this->actingAs($owner)->get(route('series.events', $series))->assertOk()->assertDontSee('R943');
        $foreign = $this->event($this->series(), $owner);
        $url = route('series.events.wilson', $series);
        $input = $this->wilsonInput() + ['source_event_id' => $source->id];
        $this->actingAs($admin)->post($url, $input)->assertForbidden();
        $this->actingAs($owner)->postJson($url, $input)->assertStatus(403);
        $input['source_event_id'] = $foreign->id;
        $this->postJson($url, $input)->assertStatus(404);
        $this->assertDatabaseCount('events', 2);
    }

    public function test_first_wilson_leg_uses_exact_divisions_and_masters_is_separate(): void
    {
        $admin = $this->admin();
        $series = $this->series();
        $this->configured($series, $admin);
        if (! EventType::find(1)) {
            EventType::forceCreate(['id' => 1, 'name' => 'Individual', 'type' => EventType::INDIVIDUAL]);
        }
        $mastersType = EventType::where('code', EventType::MASTERS_CODE)->first()
            ?? EventType::forceCreate(['name' => 'Masters', 'type' => 1, 'code' => EventType::MASTERS_CODE]);
        $url = route('series.events.wilson', $series);
        $this->actingAs($admin)->post($url, $this->wilsonInput())->assertSessionHasErrors();
        $this->assertDatabaseCount('events', 0);
        foreach ([9, 10, 11, 12, 13, 14, 18] as $age) {
            foreach (['Boys', 'Girls'] as $gender) {
                foreach (['A', 'B'] as $level) {
                    \App\Models\Category::factory()->create(['name' => "u/$age $gender - $level division"]);
                }
            }
        }
        $this->post($url, $this->wilsonInput())->assertSessionHasNoErrors();
        $this->assertSame(28, $series->events()->sole()->categoryEvents()->count());
        $this->assertSame(28, $series->events()->sole()->categoryEvents()->whereNull('entry_fee')->count());
        $this->post($url, ['kind' => 'masters', 'start_date' => '2027-10-02'] + $this->wilsonInput())->assertSessionHasNoErrors();
        $masters = $series->events()->where('name', 'Wilson Masters 2027')->sole();
        $this->assertEquals($mastersType->id, $masters->eventType);
        $this->assertFalse((bool) $masters->signUp);
        $this->assertSame(0, $masters->categoryEvents()->count());
        $this->capture('wilson-season', $this->get(route('series.events', $series))->assertOk()->assertSee($masters->name));
    }

    private function ensureOptionalCalendarFixture(): void
    {
        $hasColumn = Schema::hasColumn('events', 'calendar_region');
        $hasIndex = Schema::hasIndex('events', ['calendar_region']);
        if ((!$hasColumn || !$hasIndex) && DB::connection()->getDriverName() !== 'sqlite') {
            $this->markTestSkipped('Adding the optional calendar fixture requires transactional SQLite DDL.');
        }
        if (!$hasColumn) {
            Schema::table('events', fn (Blueprint $table) => $table->string('calendar_region', 32)->nullable()->index());
        } elseif (!$hasIndex) {
            Schema::table('events', fn (Blueprint $table) => $table->index('calendar_region'));
        }
    }

    public function test_series_coordinator_cannot_copy_or_move_an_event_without_event_and_source_series_authority(): void
    {
        $admin = $this->admin(); $owner = $this->admin();
        $series = $this->series(); $this->configured($series, $admin);
        $foreign = $this->event($series, $owner);
        $otherSeries = $this->series(); $this->configured($otherSeries, $owner);
        $ownEventInOtherSeries = $this->event($otherSeries, $admin);
        $this->actingAs($admin);
        $this->post(route('series.events.copy', [$series, $foreign]))->assertForbidden();
        $this->post(route('series.events.add', $series), ['event_id' => $foreign->id])->assertForbidden();
        $this->post(route('series.events.add', $series), ['event_id' => $ownEventInOtherSeries->id])->assertForbidden();
        $this->assertSame($otherSeries->id, $ownEventInOtherSeries->fresh()->series_id);
        $this->assertDatabaseCount('events', 2);
    }

    public function test_new_series_and_new_leg_keep_creator_access_and_stay_private(): void
    {
        $admin = $this->admin();
        $rankType = RankType::create(['name' => 'Wilson', 'type' => RankType::WILSON_SERIES]);
        $this->actingAs($admin)->post(route('series.store'), ['name' => 'New Wilson', 'rankType' => $rankType->id, 'year' => 2027, 'numScores' => 3])->assertRedirect();
        $series = Series::sole();
        $this->assertNotNull($series->ownership_configured_at);
        $this->assertSame([$admin->id], $series->coordinators()->pluck('users.id')->all());
        if (! EventType::find(1)) EventType::forceCreate(['id' => 1, 'name' => 'Individual', 'type' => EventType::INDIVIDUAL]);
        $response = $this->post(route('series.events.create', $series), ['name' => 'Leg 1', 'eventType' => 1, 'published' => 1, 'signUp' => 1])->assertRedirect();
        $event = Event::sole();
        $response->assertRedirect(route('admin.events.settings', $event));
        $this->assertFalse($event->published); $this->assertFalse($event->signUp);
        $this->assertSame([$admin->id], $event->admins()->pluck('users.id')->all());
        $this->get(route('admin.events.settings', $event))->assertOk();
    }

    public function test_coordinator_save_requires_review_rejects_stale_state_and_does_not_assign_roles(): void
    {
        $admin = $this->admin(); $replacement = $this->admin(); $ordinary = User::factory()->create();
        $series = $this->series(); $this->event($series, $admin);
        $this->actingAs($admin);
        $page = $this->get(route('series.show', $series))->assertOk();
        $this->capture('series-coordinators', $page);
        $token = $page->viewData('coordinatorToken');
        $payload = ['coordinators' => [$replacement->id], 'coordinator_token' => $token];
        $this->post(route('series.coordinators', $series), $payload)->assertSessionHasErrors('ownership_acknowledged');
        $this->post(route('series.coordinators', $series), array_merge($payload, ['ownership_acknowledged' => 1, 'coordinators' => [$ordinary->id]]))->assertSessionHasErrors('coordinators');
        $this->assertNull($series->fresh()->ownership_configured_at);
        $this->post(route('series.coordinators', $series), $payload + ['ownership_acknowledged' => 1])->assertRedirect();
        $this->assertSame([$replacement->id], $series->coordinators()->pluck('users.id')->all());
        $this->assertFalse($ordinary->hasRole('admin'));
        $this->assertTrue(Gate::allows('event.settings.manage', $series->events()->first()));
        $this->actingAs($replacement);
        $this->post(route('series.coordinators', $series), $payload + ['ownership_acknowledged' => 1])->assertStatus(409);
    }

    public function test_admin_discovery_is_scoped_and_legacy_update_without_admins_preserves_assignment(): void
    {
        $admin = $this->admin(); $series = $this->series(); $own = $this->event($series, $admin);
        $foreign = $this->series(); $foreign->update(['name' => 'Foreign private series']); $this->event($foreign);
        $this->actingAs($admin);
        $this->get(route('series.index'))->assertOk()->assertSee($series->name)->assertDontSee('Foreign private series');
        $page = $this->get(route('series.events', $series))->assertOk()->assertSee('Create next leg');
        $this->capture('series-events', $page);
        $page = $this->get(route('backend.dashboard'))->assertOk()->assertSee('Open my series')->assertSee(route('backend.events.create'), false);
        $this->capture('series-dashboard', $page);
        $this->patchJson(route('backend.events.update', $own), ['name' => 'Updated own leg', 'eventType' => 1, 'entryFee' => 175, 'deadline' => 7])->assertOk();
        $this->assertSame([$admin->id], $own->admins()->pluck('users.id')->all());
    }

    public function test_stale_event_instance_cannot_detach_an_event_from_its_current_series(): void
    {
        $admin = $this->admin(); $series = $this->series(); $other = $this->series();
        $this->configured($series, $admin);
        $event = $this->event($series, $admin);
        DB::table('events')->where('id', $event->id)->update(['series_id' => $other->id]);
        $this->actingAs($admin);
        try {
            app(\App\Http\Controllers\Backend\SeriesController::class)->removeEvent($series, $event);
            $this->fail('A stale event instance must not detach the current series.');
        } catch (\Symfony\Component\HttpKernel\Exception\HttpException $exception) {
            $this->assertSame(403, $exception->getStatusCode());
        }
        $this->assertSame($other->id, $event->fresh()->series_id);
    }

    public function test_super_user_series_delete_removes_only_its_coordinator_assignments(): void
    {
        $admin = $this->admin(); $series = $this->series(); $other = $this->series();
        $this->configured($series, $admin); $this->configured($other, $admin);
        $this->actingAs($admin)->delete(route('series.destroy', $series))->assertForbidden();
        $this->assertDatabaseCount('series_coordinators', 2);
        Role::firstOrCreate(['name' => 'super-user', 'guard_name' => 'web']);
        $super = User::factory()->create()->assignRole('super-user');
        $this->actingAs($super)->delete(route('series.destroy', $series))->assertOk();
        $this->assertDatabaseCount('series', 1);
        $this->assertDatabaseCount('series_coordinators', 1);
        $this->assertDatabaseHas('series_coordinators', ['series_id' => $other->id, 'user_id' => $admin->id]);
    }
}
