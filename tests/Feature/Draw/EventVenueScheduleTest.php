<?php

namespace Tests\Feature\Draw;

use App\Jobs\SendBulkEmailJob;
use App\Models\{Announcement, BulkEmailLog, CategoryEvent, CategoryEventRegistration, Draw, DrawGroup, DrawSetting, Event, Fixture, FixtureResult, OrderOfPlay, Player, Registration, TeamFixture, User, Venue};
use App\Services\Draw\FlexibleMonradService;
use App\Services\Scheduling\EventVenueScheduleService;
use App\Services\Scheduling\RoundRobinPlayoffScheduleService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class EventVenueScheduleTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);
    }

    public function test_schedule_page_renders_array_backed_draws_without_changing_saved_bookings(): void
    {
        $event = Event::factory()->create();
        $venue = $this->venue($event, 'Saved courts');
        $draw = Draw::factory()->create(['event_id' => $event->id, 'drawName' => 'Original draw']);
        $draw->venues()->attach($venue->id, ['num_courts' => 1]);
        $fixture = Fixture::factory()->create(['draw_id' => $draw->id, 'round' => 1, 'match_nr' => 1, 'bracket_id' => 1]);
        $booking = OrderOfPlay::create(['draw_id' => $draw->id, 'fixture_id' => $fixture->id,
            'venue_id' => $venue->id, 'court' => '1', 'time' => '2026-09-10 08:00:00']);
        $savedBooking = $booking->fresh()->getAttributes();
        $draw->update(['drawName' => 'Edited scheduled draw']);

        foreach (['admin', 'super-user'] as $role) {
            Role::firstOrCreate(['name' => $role, 'guard_name' => 'web']);
            $actor = User::factory()->create()->assignRole($role);
            DB::table('event_admins')->insert(['event_id' => $event->id, 'user_id' => $actor->id]);
            $response = $this->actingAs($actor)->get(route('backend.event-venue-schedule.index', [
                'event' => $event->id, 'draw_ids' => [$draw->id],
            ]))->assertOk()->assertSee('Edited scheduled draw')->assertSee('Plan the schedule');
            if ($role === 'super-user') {
                $response->assertSee('CTPlayerRatingConfig', false);
            } else {
                $response->assertDontSee('CTPlayerRatingConfig', false);
            }
        }

        $this->assertSame($savedBooking, $booking->fresh()->getAttributes());
        $this->assertSame(1, OrderOfPlay::where('draw_id', $draw->id)->count());
        $this->assertSame(1, Fixture::where('draw_id', $draw->id)->count());
    }

    public function test_gender_waves_finish_all_boys_before_girls_and_repeat_each_round(): void
    {
        $event = Event::factory()->create();
        $venue = $this->venue($event, 'Shared Venue');
        $draws = collect(['Girls', 'Boys'])->map(fn ($gender) => Draw::factory()->create([
            'event_id' => $event->id, 'gender' => $gender, 'drawName' => 'Under 12 '.$gender,
        ]));
        foreach ($draws as $draw) {
            $draw->venues()->attach($venue->id, ['num_courts' => 2]);
            foreach ([1 => 3, 2 => 1] as $round => $count) {
                foreach (range(1, $count) as $match) {
                    Fixture::factory()->create([
                        'draw_id' => $draw->id, 'round' => $round, 'match_nr' => ($round - 1) * 3 + $match,
                        'bracket_id' => 1, 'registration1_id' => Registration::factory()->create()->id,
                        'registration2_id' => Registration::factory()->create()->id,
                    ]);
                }
            }
        }
        $service = app(EventVenueScheduleService::class);
        $options = $this->schedulingOptions() + ['gender_waves' => 'boys_then_girls'];
        $preview = $service->preview($event, $options);
        $matches = collect($preview['matches']);
        $boys = $draws->firstWhere('gender', 'Boys');
        $girls = $draws->firstWhere('gender', 'Girls');
        $this->assertCount(8, $matches);
        $this->assertSame([], $preview['unscheduled']);
        $this->assertSame('2026-09-10 08:00:00', $matches->where('draw_id', $boys->id)->where('round', 1)->min('scheduled_at'));
        $this->assertSame('2026-09-10 10:45:00', $matches->where('draw_id', $girls->id)->where('round', 1)->min('scheduled_at'));
        $this->assertSame('2026-09-10 13:30:00', $matches->where('draw_id', $boys->id)->where('round', 2)->min('scheduled_at'));
        $this->assertSame('2026-09-10 15:00:00', $matches->where('draw_id', $girls->id)->where('round', 2)->min('scheduled_at'));
        $this->assertNotSame($preview['revision'], $service->preview($event, $this->schedulingOptions())['revision']);
        try {
            $service->apply($event, $this->schedulingOptions(), $preview['revision']);
            $this->fail('Changing the gender wave option must invalidate the preview.');
        } catch (\InvalidArgumentException $exception) {
            $this->assertStringContainsString('preview', strtolower($exception->getMessage()));
        }
        $this->assertSame(0, OrderOfPlay::whereIn('draw_id', $draws->pluck('id'))->count());
        $this->assertSame(8, $service->apply($event, $options, $preview['revision'])['count']);
        $this->assertSame(8, OrderOfPlay::whereIn('draw_id', $draws->pluck('id'))->count());
    }

    public function test_gender_waves_leave_single_gender_venues_and_mixed_draws_combined(): void
    {
        $event = Event::factory()->create();
        $boysVenue = $this->venue($event, 'Boys Venue');
        $girlsVenue = $this->venue($event, 'Girls Venue');
        foreach ([['Boys', $boysVenue], ['Girls', $girlsVenue], ['Mixed', $girlsVenue]] as [$gender, $venue]) {
            $draw = Draw::factory()->create(['event_id' => $event->id, 'gender' => $gender]);
            $draw->venues()->attach($venue->id, ['num_courts' => 2]);
            Fixture::factory()->create([
                'draw_id' => $draw->id, 'round' => 1, 'match_nr' => 1, 'bracket_id' => 1,
                'registration1_id' => Registration::factory()->create()->id,
                'registration2_id' => Registration::factory()->create()->id,
            ]);
        }
        $preview = app(EventVenueScheduleService::class)->preview($event, $this->schedulingOptions() + ['gender_waves' => 'boys_then_girls']);
        $this->assertCount(3, $preview['matches']);
        $this->assertSame(['2026-09-10 08:00:00'], collect($preview['matches'])->pluck('scheduled_at')->unique()->values()->all());
    }

    public function test_gender_waves_preserve_saved_matches_and_warn_when_their_order_conflicts(): void
    {
        $event = Event::factory()->create();
        $venue = $this->venue($event, 'Saved Venue');
        foreach (['Girls', 'Boys'] as $gender) {
            $draw = Draw::factory()->create(['event_id' => $event->id, 'drawName' => $gender]);
            $draw->venues()->attach($venue->id, ['num_courts' => 1]);
            $fixture = Fixture::factory()->create([
                'draw_id' => $draw->id, 'round' => 1, 'match_nr' => 1, 'bracket_id' => 1,
                'registration1_id' => Registration::factory()->create()->id,
                'registration2_id' => Registration::factory()->create()->id,
            ]);
            OrderOfPlay::create([
                'draw_id' => $draw->id, 'fixture_id' => $fixture->id, 'venue_id' => $venue->id,
                'court' => '1', 'time' => $gender === 'Girls' ? '2026-09-10 08:00:00' : '2026-09-10 10:00:00',
                'duration_minutes' => 75,
            ]);
        }
        $before = OrderOfPlay::orderBy('id')->pluck('time', 'id')->all();
        $service = app(EventVenueScheduleService::class);
        $options = $this->schedulingOptions() + ['gender_waves' => 'boys_then_girls'];
        $preview = $service->preview($event, $options);
        $this->assertSame([], $preview['matches']);
        $this->assertStringContainsString('saved time does not follow boys then girls waves', implode(' ', $preview['warnings']));
        $this->assertSame(0, $service->apply($event, $options, $preview['revision'])['count']);
        $this->assertSame($before, OrderOfPlay::orderBy('id')->pluck('time', 'id')->all());
    }

    public function test_gender_waves_do_not_delay_a_venue_when_boys_are_scheduled_elsewhere(): void
    {
        $event = Event::factory()->create();
        $firstVenue = $this->venue($event, 'A Venue');
        $secondVenue = $this->venue($event, 'B Venue');
        $boys = Draw::factory()->create(['event_id' => $event->id, 'gender' => 'Boys']);
        $girls = Draw::factory()->create(['event_id' => $event->id, 'gender' => 'Girls']);
        $boys->venues()->attach([$firstVenue->id => ['num_courts' => 1], $secondVenue->id => ['num_courts' => 1]]);
        $girls->venues()->attach($secondVenue->id, ['num_courts' => 1]);
        foreach ([$boys, $girls] as $draw) {
            Fixture::factory()->create([
                'draw_id' => $draw->id, 'round' => 1, 'match_nr' => 1, 'bracket_id' => 1,
                'registration1_id' => Registration::factory()->create()->id,
                'registration2_id' => Registration::factory()->create()->id,
            ]);
        }
        $preview = app(EventVenueScheduleService::class)->preview($event, $this->schedulingOptions() + ['gender_waves' => 'boys_then_girls']);
        $this->assertSame([], $preview['unscheduled']);
        $this->assertSame($firstVenue->id, collect($preview['matches'])->firstWhere('draw_id', $boys->id)['venue_id']);
        $this->assertSame('2026-09-10 08:00:00', collect($preview['matches'])->firstWhere('draw_id', $girls->id)['scheduled_at']);
    }

    public function test_gender_wave_order_is_validated_by_preview_and_apply(): void
    {
        $event = Event::factory()->create();
        $admin = User::factory()->create()->assignRole('admin');
        DB::table('event_admins')->insert(['event_id' => $event->id, 'user_id' => $admin->id]);
        foreach (['preview', 'apply'] as $action) {
            $this->actingAs($admin)->postJson(route('backend.event-venue-schedule.'.$action, $event),
                $this->schedulingOptions() + ['gender_waves' => 'girls_only', 'revision' => str_repeat('a', 64)])
                ->assertUnprocessable()->assertJsonValidationErrors('gender_waves');
        }
    }

    public function test_gender_waves_schedule_team_rubbers_and_preserve_round_dependencies(): void
    {
        $event = Event::factory()->create();
        $venue = $this->venue($event, 'Team Venue');
        foreach (['Girls', 'Boys'] as $gender) {
            $draw = Draw::factory()->create(['event_id' => $event->id, 'gender' => $gender, 'drawName' => $gender]);
            $draw->forceFill(['team_category_id' => 1])->save();
            $draw->venues()->attach($venue->id, ['num_courts' => 2]);
            foreach ([1, 2] as $round) {
                TeamFixture::create(['draw_id' => $draw->id, 'fixture_type' => 1,
                    'round_nr' => $round, 'match_nr' => $round, 'rubber_sequence' => 1]);
            }
        }
        $service = app(EventVenueScheduleService::class);
        $options = $this->schedulingOptions() + ['gender_waves' => 'boys_then_girls', 'round_progression' => 'all_round'];
        $preview = $service->preview($event, $options);
        $this->assertSame([], $preview['unscheduled']);
        $this->assertSame(['Boys', 'Girls', 'Boys', 'Girls'], collect($preview['matches'])->pluck('draw_name')->all());
        $this->assertSame([1, 1, 1, 1], collect($preview['matches'])->pluck('rank')->all());
        $this->assertSame(['2026-09-10 08:00:00', '2026-09-10 09:30:00', '2026-09-10 11:00:00', '2026-09-10 12:30:00'],
            collect($preview['matches'])->pluck('scheduled_at')->all());
        $this->assertSame(4, $service->apply($event, $options, $preview['revision'])['count']);
        $this->assertSame(4, TeamFixture::whereNotNull('scheduled_at')->count());
        $this->assertSame(0, OrderOfPlay::count());
    }

    public function test_it_mixes_draws_on_one_shared_physical_court_pool(): void
    {
        $event = Event::factory()->create();
        $venue = $this->venue($event, 'Eight Court Venue');
        $draws = Draw::factory()->count(2)->create(['event_id' => $event->id]);
        foreach ($draws as $draw) {
            $draw->venues()->attach($venue->id, ['num_courts' => 2]);
            foreach (range(1, 2) as $match) {
                Fixture::factory()->create([
                    'draw_id' => $draw->id, 'round' => 1, 'match_nr' => $match, 'bracket_id' => 1,
                    'registration1_id' => Registration::factory()->create()->id,
                    'registration2_id' => Registration::factory()->create()->id,
                ]);
            }
        }

        $preview = app(EventVenueScheduleService::class)->preview($event, $this->schedulingOptions());

        $this->assertCount(4, $preview['matches']);
        $firstWave = collect($preview['matches'])->where('scheduled_at', '2026-09-10 08:00:00');
        $this->assertCount(2, $firstWave);
        $this->assertCount(2, $firstWave->pluck('draw_id')->unique(), 'The first courts should be shared fairly between draws.');
        $this->assertSame(['1', '2'], $firstWave->pluck('court')->sort()->values()->all());
        $this->assertSame([], $preview['unscheduled']);
    }

    public function test_two_consecutive_byes_keep_the_first_playable_match_in_the_third_wave(): void
    {
        $event = Event::factory()->create();
        $venue = $this->venue($event, 'Main Venue');
        $draw = Draw::factory()->create(['event_id' => $event->id]);
        $draw->venues()->attach($venue->id, ['num_courts' => 1]);
        $player = Registration::factory()->create();
        $opponent = Registration::factory()->create();

        $roundOneBye = Fixture::factory()->create([
            'draw_id' => $draw->id, 'round' => 1, 'match_nr' => 1, 'bracket_id' => 1,
            'registration1_id' => $player->id, 'registration2_id' => null, 'winner_registration' => $player->id,
        ]);
        $roundTwoBye = Fixture::factory()->create([
            'draw_id' => $draw->id, 'round' => 2, 'match_nr' => 2, 'bracket_id' => 1,
            'registration1_id' => $player->id, 'registration2_id' => null, 'winner_registration' => $player->id,
        ]);
        $firstPlayable = Fixture::factory()->create([
            'draw_id' => $draw->id, 'round' => 3, 'match_nr' => 3, 'bracket_id' => 1,
            'registration1_id' => $player->id, 'registration2_id' => $opponent->id,
        ]);
        $roundOneBye->update(['parent_fixture_id' => $roundTwoBye->id]);
        $roundTwoBye->update(['parent_fixture_id' => $firstPlayable->id]);

        $preview = app(EventVenueScheduleService::class)->preview($event, $this->schedulingOptions());

        $this->assertSame(2, $preview['automatic_byes']);
        $this->assertCount(1, $preview['matches']);
        $this->assertSame(3, $preview['matches'][0]['wave']);
        $this->assertSame('2026-09-10 11:00:00', $preview['matches'][0]['scheduled_at']);
    }

    public function test_unresolved_legacy_fixtures_show_winner_and_loser_match_paths(): void
    {
        $event = Event::factory()->create();
        $venue = $this->venue($event, 'Path Venue');
        $draw = Draw::factory()->create(['event_id' => $event->id]);
        $draw->venues()->attach($venue->id, ['num_courts' => 2]);
        $semifinals = collect([1, 2])->map(fn ($match) => Fixture::factory()->create([
            'draw_id' => $draw->id, 'round' => 1, 'match_nr' => $match, 'bracket_id' => 1,
            'registration1_id' => Registration::factory()->create()->id,
            'registration2_id' => Registration::factory()->create()->id,
        ]));
        $final = Fixture::factory()->create([
            'draw_id' => $draw->id, 'round' => 2, 'match_nr' => 3, 'bracket_id' => 1,
            'registration1_id' => null, 'registration2_id' => null,
        ]);
        $playoff = Fixture::factory()->create([
            'draw_id' => $draw->id, 'round' => 2, 'match_nr' => 4, 'bracket_id' => 2,
            'registration1_id' => null, 'registration2_id' => null,
        ]);
        foreach ($semifinals as $slot => $semifinal) {
            $semifinal->update(['parent_fixture_id' => $final->id, 'feeder_slot' => $slot + 1,
                'loser_parent_fixture_id' => $playoff->id]);
            DB::table('fixtures')->where('id', $semifinal->id)->update(['loser_feeder_slot' => $slot + 1]);
        }

        $preview = app(EventVenueScheduleService::class)->preview($event, $this->schedulingOptions());
        $matches = collect($preview['matches'])->keyBy('fixture_id');

        $this->assertSame(['Winner of Match 1', 'Winner of Match 2'], $matches[$final->id]['participants']);
        $this->assertSame(['Loser of Match 1', 'Loser of Match 2'], $matches[$playoff->id]['participants']);
        $this->assertSame(3, $matches[$final->id]['match']);
        $this->assertSame(4, $matches[$playoff->id]['match']);
    }

    public function test_position_pair_playoffs_are_prepared_and_scheduled_after_the_round_robin(): void
    {
        $event = Event::factory()->create();
        $venue = $this->venue($event, 'Round Robin Venue');
        $draw = Draw::factory()->create(['event_id' => $event->id, 'drawName' => 'U/10B Boys']);
        $draw->venues()->attach($venue->id, ['num_courts' => 2]);
        DrawSetting::updateOrCreate(['draw_id' => $draw->id], [
            'workflow' => 'round_robin_playoffs',
            'playoff_config' => [
                ['name' => '1st/2nd', 'slug' => 'main', 'size' => 2, 'positions' => [1, 2], 'enabled' => true],
                ['name' => '3rd/4th', 'slug' => 'plate', 'size' => 2, 'positions' => [3, 4], 'enabled' => true],
                ['name' => '5th/6th', 'slug' => 'cons', 'size' => 2, 'positions' => [5, 6], 'enabled' => true],
            ],
        ]);
        $group = DrawGroup::create(['draw_id' => $draw->id, 'name' => 'A']);
        $registrations = Registration::factory()->count(4)->create();
        foreach ($registrations as $seed => $registration) {
            $group->registrations()->attach($registration->id, ['seed' => $seed + 1]);
        }
        foreach ([[0, 1], [2, 3], [0, 2], [1, 3], [0, 3], [1, 2]] as $index => [$home, $away]) {
            Fixture::factory()->create([
                'draw_id' => $draw->id,
                'draw_group_id' => $group->id,
                'stage' => 'RR',
                'round' => intdiv($index, 2) + 1,
                'match_nr' => $index + 1,
                'registration1_id' => $registrations[$home]->id,
                'registration2_id' => $registrations[$away]->id,
            ]);
        }

        $service = app(RoundRobinPlayoffScheduleService::class);
        $this->assertTrue($service->supportsEntireConfiguration($draw->fresh()));
        $created = $service->prepare($draw->fresh());
        $ids = $draw->drawFixtures()->where('stage', '!=', 'RR')->orderBy('id')->pluck('id')->all();
        $service->prepare($draw->fresh());
        $this->assertSame($ids, $draw->drawFixtures()->where('stage', '!=', 'RR')->orderBy('id')->pluck('id')->all());
        $options = array_replace($this->schedulingOptions(), ['end' => '2026-09-10 20:00:00']);
        $scheduler = app(EventVenueScheduleService::class);
        $preview = $scheduler->preview($event->fresh(), $options);
        $matches = collect($preview['matches']);
        $playoffs = $matches->whereIn('fixture_id', $created->pluck('id'));

        $this->assertCount(2, $created);
        $this->assertCount(8, $matches);
        $this->assertSame([4], $playoffs->pluck('wave')->unique()->values()->all());
        $this->assertSame(['Group A #1', 'Group A #2'], $playoffs->firstWhere('stage', 'MAIN')['participants']);
        $this->assertSame(['Group A #3', 'Group A #4'], $playoffs->firstWhere('stage', 'PLATE')['participants']);
        // Disjoint source positions can use separate courts after qualifying and rest.
        $this->assertSame(['2026-09-10 14:45:00', '2026-09-10 14:45:00'], $playoffs->pluck('scheduled_at')->sort()->values()->all());
        $this->assertSame(['1', '2'], $playoffs->pluck('court')->sort()->values()->all());
        $afterRoundRobinRest = \Carbon\Carbon::parse($matches->where('stage', 'RR')->max('scheduled_at'))
            ->addMinutes($options['duration'] + $options['player_rest'])->toDateTimeString();
        $this->assertGreaterThanOrEqual($afterRoundRobinRest, $playoffs->min('scheduled_at'));

        // Reusing A2 removes the disjointness proof even though a second court is free.
        $created->firstWhere('stage', 'PLATE')->update(['registration1_source_position' => 2]);
        $overlapping = collect($scheduler->preview($event->fresh(), $options)['matches'])
            ->whereIn('fixture_id', $created->pluck('id'));
        $this->assertSame(['2026-09-10 14:45:00', '2026-09-10 17:00:00'], $overlapping->pluck('scheduled_at')->sort()->values()->all());
    }

    public function test_unresolved_flexible_monrad_fixtures_show_their_numbered_source_paths(): void
    {
        $event = Event::factory()->create();
        $category = CategoryEvent::factory()->create(['event_id' => $event->id]);
        $draw = Draw::factory()->create(['event_id' => $event->id, 'category_event_id' => $category->id]);
        $venue = $this->venue($event, 'Monrad Venue');
        $draw->venues()->attach($venue->id, ['num_courts' => 2]);
        $registrations = Registration::factory()->count(4)->create();
        foreach ($registrations as $registration) {
            $registration->categoryEvents()->attach($category->id, ['status' => 'registered', 'payment_status_id' => 1]);
        }
        $slots = [];
        foreach (['aa', 'ab', 'ba', 'bb'] as $index => $path) {
            $slots[$path] = ['type' => 'player', 'id' => $registrations[$index]->id];
        }
        $service = app(FlexibleMonradService::class);
        $service->save($draw, ['size' => 4, 'slots' => $slots], 0);
        $record = $service->generate($draw, 1);

        $preview = app(EventVenueScheduleService::class)->preview($event->fresh(), $this->schedulingOptions());
        $matches = collect($preview['matches'])->keyBy('fixture_id');

        $this->assertSame(['Winner of Match 1', 'Winner of Match 2'],
            $matches[$record->fixture_map['main_final']]['participants']);
        $this->assertSame(['Loser of Match 1', 'Loser of Match 2'],
            $matches[$record->fixture_map['place_3']]['participants']);

        $record = $service->score($draw, $record->fixture_map['main_a'], [[6, 2], [6, 2]], $record->revision, false);
        $partlyResolved = app(EventVenueScheduleService::class)
            ->preview($event->fresh(), $this->schedulingOptions());
        $finalParticipants = collect($partlyResolved['matches'])
            ->firstWhere('fixture_id', $record->fixture_map['main_final'])['participants'];
        $this->assertCount(2, $finalParticipants);
        $this->assertSame('Winner of Match 2', $finalParticipants[1]);
    }

    public function test_player_rest_is_protected_across_draws_and_different_venues(): void
    {
        $event = Event::factory()->create();
        $venues = collect([$this->venue($event, 'North'), $this->venue($event, 'South')]);
        $draws = Draw::factory()->count(2)->create(['event_id' => $event->id]);
        $player = Player::factory()->create();
        foreach ($draws as $index => $draw) {
            $draw->venues()->attach($venues[$index]->id, ['num_courts' => 1]);
            $sharedRegistration = Registration::factory()->create();
            $sharedRegistration->players()->attach($player->id);
            Fixture::factory()->create([
                'draw_id' => $draw->id, 'round' => 1, 'match_nr' => 1, 'bracket_id' => 1,
                'registration1_id' => $sharedRegistration->id,
                'registration2_id' => Registration::factory()->create()->id,
            ]);
        }

        $preview = app(EventVenueScheduleService::class)->preview($event, $this->schedulingOptions());
        $times = collect($preview['matches'])->pluck('scheduled_at')->sort()->values()->all();

        $this->assertSame(['2026-09-10 08:00:00', '2026-09-10 10:15:00'], $times);
        $this->assertCount(2, collect($preview['matches'])->pluck('venue_id')->unique());
    }

    public function test_applying_requires_the_current_preview_revision(): void
    {
        $event = Event::factory()->create();
        $venue = $this->venue($event, 'Main Venue');
        $draw = Draw::factory()->create(['event_id' => $event->id]);
        $draw->venues()->attach($venue->id, ['num_courts' => 1]);
        $fixture = Fixture::factory()->create([
            'draw_id' => $draw->id, 'round' => 1, 'match_nr' => 1, 'bracket_id' => 1,
            'registration1_id' => Registration::factory()->create()->id,
            'registration2_id' => Registration::factory()->create()->id,
        ]);
        $service = app(EventVenueScheduleService::class);
        $preview = $service->preview($event, $this->schedulingOptions());

        $result = $service->apply($event, $this->schedulingOptions(), $preview['revision']);

        $this->assertSame(1, $result['count']);
        $this->assertDatabaseHas('order_of_plays', [
            'fixture_id' => $fixture->id, 'draw_id' => $draw->id, 'venue_id' => $venue->id,
            'court' => '1', 'time' => '2026-09-10 08:00:00',
        ]);
        $this->assertTrue((bool) $fixture->fresh()->scheduled);
    }

    public function test_a_single_venue_can_be_applied_while_other_venues_remain_in_planning(): void
    {
        $event = Event::factory()->create();
        $venues = collect([$this->venue($event, 'Approved Venue'), $this->venue($event, 'Still Planning')]);
        $draws = Draw::factory()->count(2)->create(['event_id' => $event->id]);
        $fixtures = collect();
        foreach ($draws as $index => $draw) {
            $draw->venues()->attach($venues[$index]->id, ['num_courts' => 1]);
            $fixtures->push(Fixture::factory()->create([
                'draw_id' => $draw->id, 'round' => 1, 'match_nr' => 1, 'bracket_id' => 1,
                'registration1_id' => Registration::factory()->create()->id,
                'registration2_id' => Registration::factory()->create()->id,
            ]));
        }
        $service = app(EventVenueScheduleService::class);
        $options = $this->schedulingOptions();
        $preview = $service->preview($event, $options);

        $otherEvent = Event::factory()->create();
        $foreignVenue = $this->venue($otherEvent, 'Foreign Venue');
        try {
            $service->apply($event, $options + ['apply_venue_ids' => [$foreignVenue->id]], $preview['revision']);
            $this->fail('A venue outside the preview was accepted.');
        } catch (\InvalidArgumentException $exception) {
            $this->assertSame('One or more venues selected for applying are not available in this preview.', $exception->getMessage());
        }

        $applied = $service->apply($event, $options + ['apply_venue_ids' => [$venues[0]->id]], $preview['revision']);

        $this->assertSame(1, $applied['count']);
        $this->assertDatabaseHas('order_of_plays', ['fixture_id' => $fixtures[0]->id, 'venue_id' => $venues[0]->id]);
        $this->assertDatabaseMissing('order_of_plays', ['fixture_id' => $fixtures[1]->id]);

        $nextPreview = $service->preview($event->fresh(), $options);
        $this->assertSame([$fixtures[0]->id], collect($nextPreview['existing_matches'])->pluck('fixture_id')->all());
        $this->assertSame([$fixtures[1]->id], collect($nextPreview['matches'])->pluck('fixture_id')->all());
        $this->assertSame(collect($preview['matches'])->firstWhere('fixture_id', $fixtures[0]->id)['scheduled_at'],
            $nextPreview['existing_matches'][0]['scheduled_at']);
    }

    public function test_an_applied_venue_is_only_replanned_when_explicitly_requested(): void
    {
        $event = Event::factory()->create();
        $venue = $this->venue($event, 'Fixed Venue');
        $draw = Draw::factory()->create(['event_id' => $event->id]);
        $draw->venues()->attach($venue->id, ['num_courts' => 1]);
        $fixture = Fixture::factory()->create([
            'draw_id' => $draw->id, 'round' => 1, 'match_nr' => 1, 'bracket_id' => 1,
            'registration1_id' => Registration::factory()->create()->id,
            'registration2_id' => Registration::factory()->create()->id,
        ]);
        $service = app(EventVenueScheduleService::class);
        $options = $this->schedulingOptions();
        $preview = $service->preview($event, $options);
        $service->apply($event, $options, $preview['revision']);

        $laterOptions = array_replace($options, ['start' => '2026-09-10 09:00:00']);
        $fixedPreview = $service->preview($event->fresh(), $laterOptions);
        $this->assertCount(0, $fixedPreview['matches']);
        $this->assertSame('2026-09-10 08:00:00', collect($fixedPreview['existing_matches'])
            ->firstWhere('fixture_id', $fixture->id)['scheduled_at']);

        $replanned = $service->preview($event->fresh(), $laterOptions + ['replan_venue_ids' => [$venue->id]]);
        $this->assertCount(0, $replanned['existing_matches']);
        $this->assertSame('2026-09-10 09:00:00', collect($replanned['matches'])
            ->firstWhere('fixture_id', $fixture->id)['scheduled_at']);
    }

    public function test_replanning_an_applied_venue_keeps_its_matches_at_that_venue(): void
    {
        $event = Event::factory()->create();
        $earlyVenue = $this->venue($event, 'Early Venue');
        $replannedVenue = $this->venue($event, 'Replanned Venue');
        $draw = Draw::factory()->create(['event_id' => $event->id]);
        $draw->venues()->attach([
            $earlyVenue->id => ['num_courts' => 1],
            $replannedVenue->id => ['num_courts' => 1],
        ]);
        $fixture = Fixture::factory()->create([
            'draw_id' => $draw->id, 'round' => 1, 'match_nr' => 1, 'bracket_id' => 1,
            'registration1_id' => Registration::factory()->create()->id,
            'registration2_id' => Registration::factory()->create()->id,
            'scheduled' => true,
        ]);
        OrderOfPlay::create([
            'draw_id' => $draw->id, 'fixture_id' => $fixture->id, 'venue_id' => $replannedVenue->id,
            'court' => '1', 'time' => '2026-09-10 08:00:00', 'duration_minutes' => 75,
        ]);

        $preview = app(EventVenueScheduleService::class)->preview($event, $this->schedulingOptions() + [
            'replan_venue_ids' => [$replannedVenue->id],
            'venue_starts' => [['venue_id' => $replannedVenue->id, 'start' => '2026-09-10 10:00:00']],
        ]);
        $match = collect($preview['matches'])->firstWhere('fixture_id', $fixture->id);

        $this->assertSame($replannedVenue->id, $match['venue_id']);
        $this->assertSame('2026-09-10 10:00:00', $match['scheduled_at']);
        $this->assertCount(0, $preview['existing_matches']);
    }

    public function test_applied_matches_can_be_returned_to_planning_by_venue_or_draw(): void
    {
        $event = Event::factory()->create();
        $venues = collect([$this->venue($event, 'North Venue'), $this->venue($event, 'South Venue')]);
        $draws = Draw::factory()->count(2)->create(['event_id' => $event->id]);
        $fixtures = collect();
        foreach ($draws as $index => $draw) {
            $draw->venues()->attach($venues[$index]->id, ['num_courts' => 1]);
            $fixtures->push(Fixture::factory()->create([
                'draw_id' => $draw->id, 'round' => 1, 'match_nr' => 1, 'bracket_id' => 1,
                'registration1_id' => Registration::factory()->create()->id,
                'registration2_id' => Registration::factory()->create()->id,
            ]));
        }
        $service = app(EventVenueScheduleService::class);
        $options = $this->schedulingOptions();
        $preview = $service->preview($event, $options);
        $service->apply($event, $options, $preview['revision']);

        $venueResult = $service->unapply($event->fresh(), null, $venues[0]->id);

        $this->assertSame(1, $venueResult['count']);
        $this->assertDatabaseMissing('order_of_plays', ['fixture_id' => $fixtures[0]->id]);
        $this->assertDatabaseHas('order_of_plays', ['fixture_id' => $fixtures[1]->id]);
        $this->assertFalse((bool) $fixtures[0]->fresh()->scheduled);
        $this->assertTrue((bool) $fixtures[1]->fresh()->scheduled);

        $drawResult = $service->unapply($event->fresh(), $draws[1]->id, null);

        $this->assertSame(1, $drawResult['count']);
        $this->assertDatabaseMissing('order_of_plays', ['fixture_id' => $fixtures[1]->id]);
        $this->assertFalse((bool) $fixtures[1]->fresh()->scheduled);
        $this->assertDatabaseHas('draw_audit_logs', [
            'draw_id' => $draws[0]->id, 'action' => 'event_venue_schedule_unapplied',
        ]);
        $this->assertDatabaseHas('draw_audit_logs', [
            'draw_id' => $draws[1]->id, 'action' => 'event_venue_schedule_unapplied',
        ]);
    }

    public function test_played_locked_or_published_matches_cannot_be_returned_to_planning(): void
    {
        $event = Event::factory()->create();
        $venue = $this->venue($event, 'Protected Venue');
        $draw = Draw::factory()->create(['event_id' => $event->id]);
        $draw->venues()->attach($venue->id, ['num_courts' => 1]);
        $fixture = Fixture::factory()->create([
            'draw_id' => $draw->id, 'round' => 1, 'match_nr' => 1, 'bracket_id' => 1,
            'registration1_id' => Registration::factory()->create()->id,
            'registration2_id' => Registration::factory()->create()->id,
        ]);
        $service = app(EventVenueScheduleService::class);
        $options = $this->schedulingOptions();
        $preview = $service->preview($event, $options);
        $service->apply($event, $options, $preview['revision']);

        $draw->update(['locked' => true]);
        try {
            $service->unapply($event->fresh(), $draw->id, null);
            $this->fail('A locked draw schedule was unapplied.');
        } catch (\InvalidArgumentException $exception) {
            $this->assertStringContainsString('locked', $exception->getMessage());
        }

        $draw->update(['locked' => false]);
        FixtureResult::factory()->create(['fixture_id' => $fixture->id]);
        try {
            $service->unapply($event->fresh(), $draw->id, null);
            $this->fail('A played match schedule was unapplied.');
        } catch (\InvalidArgumentException $exception) {
            $this->assertSame('Played matches cannot be returned to planning.', $exception->getMessage());
        }
        $this->assertDatabaseHas('order_of_plays', ['fixture_id' => $fixture->id]);
        $this->assertTrue((bool) $fixture->fresh()->scheduled);
    }

    public function test_event_admin_can_remove_one_match_assignment_without_clearing_the_rest(): void
    {
        $event = Event::factory()->create();
        $venue = $this->venue($event, 'Preview Venue');
        $draw = Draw::factory()->create(['event_id' => $event->id, 'published' => true, 'locked' => false]);
        $draw->venues()->attach($venue->id, ['num_courts' => 2]);
        $fixtures = Fixture::factory()->count(2)->create([
            'draw_id' => $draw->id, 'round' => 1, 'bracket_id' => 1, 'scheduled' => true,
        ]);
        foreach ($fixtures as $index => $fixture) {
            OrderOfPlay::create([
                'draw_id' => $draw->id, 'fixture_id' => $fixture->id, 'venue_id' => $venue->id,
                'court' => (string) ($index + 1), 'time' => '2026-09-06 0'.($index + 8).':00:00',
            ]);
        }
        $admin = User::factory()->create()->assignRole('admin');
        DB::table('event_admins')->insert(['event_id' => $event->id, 'user_id' => $admin->id]);

        $this->actingAs($admin)
            ->postJson(route('backend.event-venue-schedule.unapply', $event), ['fixture_id' => $fixtures[0]->id])
            ->assertOk()
            ->assertJsonPath('count', 1);

        $this->assertDatabaseMissing('order_of_plays', ['fixture_id' => $fixtures[0]->id]);
        $this->assertDatabaseHas('order_of_plays', ['fixture_id' => $fixtures[1]->id]);
        $this->assertFalse((bool) $fixtures[0]->fresh()->scheduled);
        $this->assertTrue((bool) $fixtures[1]->fresh()->scheduled);
        $this->assertDatabaseHas('draw_audit_logs', [
            'draw_id' => $draw->id, 'action' => 'event_venue_schedule_unapplied',
        ]);

        $otherEvent = Event::factory()->create();
        $otherDraw = Draw::factory()->create(['event_id' => $otherEvent->id]);
        $otherFixture = Fixture::factory()->create(['draw_id' => $otherDraw->id, 'scheduled' => true]);
        OrderOfPlay::create([
            'draw_id' => $otherDraw->id, 'fixture_id' => $otherFixture->id, 'venue_id' => $venue->id,
            'court' => '1', 'time' => '2026-09-06 12:00:00',
        ]);

        $this->postJson(route('backend.event-venue-schedule.unapply', $event), ['fixture_id' => $otherFixture->id])
            ->assertUnprocessable()
            ->assertJsonPath('message', 'This match does not belong to the event.');
        $this->assertDatabaseHas('order_of_plays', ['fixture_id' => $otherFixture->id]);
    }

    public function test_event_admin_can_drag_one_match_to_an_open_allocated_slot(): void
    {
        $event = Event::factory()->create();
        $venue = $this->venue($event, 'Manual Schedule Venue');
        $draw = Draw::factory()->create(['event_id' => $event->id]);
        $draw->venues()->attach($venue->id, ['num_courts' => 2]);
        DB::table('draw_venue_court_allocations')->insert([
            'draw_id' => $draw->id, 'venue_id' => $venue->id, 'court_label' => '2',
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $fixtures = Fixture::factory()->count(2)->create([
            'draw_id' => $draw->id, 'round' => 1, 'bracket_id' => 1,
            'registration1_id' => Registration::factory(),
            'registration2_id' => Registration::factory(),
        ]);
        $admin = User::factory()->create()->assignRole('admin');
        DB::table('event_admins')->insert(['event_id' => $event->id, 'user_id' => $admin->id]);
        $url = route('backend.event-venue-schedule.manual-assignment', $event);
        $assignment = [
            'fixture_id' => $fixtures[0]->id, 'scheduled_at' => '2026-09-10 09:30:00',
            'venue_id' => $venue->id, 'court' => '2', 'duration' => 75,
            'court_gap' => 5, 'player_rest' => 60,
        ];

        $this->actingAs($admin)->postJson(route('backend.event-venue-schedule.manual-options', $event), [
            'fixture_ids' => $fixtures->pluck('id')->all(),
            'scheduled_at' => $assignment['scheduled_at'], 'venue_id' => $venue->id, 'court' => '2',
            'duration' => 75, 'court_gap' => 5, 'player_rest' => 60,
        ])->assertOk()
            ->assertJsonPath('eligible_fixture_ids', $fixtures->pluck('id')->all())
            ->assertJsonPath('blocked', []);
        $this->postJson(route('backend.event-venue-schedule.manual-options', $event), [
            'fixture_ids' => [$fixtures[0]->id],
            'scheduled_at' => $assignment['scheduled_at'], 'venue_id' => $venue->id, 'court' => '1',
            'duration' => 75, 'court_gap' => 5, 'player_rest' => 60,
        ])->assertOk()
            ->assertJsonPath('eligible_fixture_ids', [])
            ->assertJsonPath('blocked.'.$fixtures[0]->id, 'Choose an active court allocated to this draw.');

        $this->actingAs($admin)->postJson($url, array_replace($assignment, ['court' => '1']))
            ->assertUnprocessable()
            ->assertJsonPath('message', 'Choose an active court allocated to this draw.');

        $this->postJson($url, $assignment)
            ->assertOk()
            ->assertJsonPath('assignment.fixture_id', $fixtures[0]->id)
            ->assertJsonPath('assignment.court', '2');

        $this->assertDatabaseHas('order_of_plays', [
            'fixture_id' => $fixtures[0]->id, 'venue_id' => $venue->id, 'court' => '2',
            'time' => '2026-09-10 09:30:00', 'duration_minutes' => 75, 'gap_minutes' => 5,
        ]);
        $this->assertDatabaseHas('draw_audit_logs', [
            'draw_id' => $draw->id, 'action' => 'event_venue_match_manually_scheduled',
        ]);

        $this->postJson($url, array_replace($assignment, ['fixture_id' => $fixtures[1]->id]))
            ->assertUnprocessable()
            ->assertJsonPath('message', 'Schedule conflict: the court or a participant is already booked during this time.');
        $this->assertDatabaseMissing('order_of_plays', ['fixture_id' => $fixtures[1]->id]);

        $this->postJson($url, array_replace($assignment, [
            'fixture_id' => $fixtures[1]->id, 'scheduled_at' => '2026-09-10 11:00:00',
        ]))->assertOk();
        $this->assertDatabaseHas('order_of_plays', [
            'fixture_id' => $fixtures[1]->id, 'venue_id' => $venue->id, 'court' => '2',
            'time' => '2026-09-10 11:00:00', 'duration_minutes' => 75,
        ]);

        DB::table('draw_venue_court_allocations')->insert([
            'draw_id' => $draw->id, 'venue_id' => $venue->id, 'court_label' => '1',
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->postJson($url, array_replace($assignment, [
            'court' => '1', 'scheduled_at' => '2026-09-10 12:30:00',
        ]))->assertOk()
            ->assertJsonPath('assignment.fixture_id', $fixtures[0]->id)
            ->assertJsonPath('assignment.court', '1')
            ->assertJsonPath('assignment.scheduled_at', '2026-09-10 12:30:00');
        $this->assertDatabaseCount('order_of_plays', 2);
        $this->assertDatabaseHas('order_of_plays', [
            'fixture_id' => $fixtures[0]->id, 'venue_id' => $venue->id, 'court' => '1',
            'time' => '2026-09-10 12:30:00',
        ]);
        $sharedPlayer = Player::factory()->create();
        $fixtures[0]->registration1->players()->attach($sharedPlayer->id);
        $fixtures[1]->registration1->players()->attach($sharedPlayer->id);
        $this->postJson($url, array_replace($assignment, [
            'fixture_id' => $fixtures[1]->id, 'court' => '1', 'scheduled_at' => '2026-09-10 11:00:00',
        ]))->assertUnprocessable()
            ->assertJsonPath('message', 'Schedule conflict: the court or a participant is already booked during this time.');
    }

    public function test_event_admin_can_assign_several_draws_to_the_same_shared_venue(): void
    {
        $event = Event::factory()->create();
        $availableVenue = $this->venue($event, 'Available Venue');
        $venue = $this->venue($event, 'Shared Venue');
        $draws = Draw::factory()->count(2)->create(['event_id' => $event->id]);
        $admin = User::factory()->create()->assignRole('admin');
        DB::table('event_admins')->insert(['event_id' => $event->id, 'user_id' => $admin->id]);
        $programmeOptions = ['programme' => ['days' => [], 'rounds' => []], 'programme_settings' => ['13' => ['duration' => 85], '15' => ['duration' => 60]], 'round_venue_setups' => []];
        DB::table('event_venue_schedule_drafts')->insert(['event_id' => $event->id, 'options' => json_encode($programmeOptions), 'created_at' => now(), 'updated_at' => now()]);
        foreach (range(1, 8) as $label) {
            DB::table('event_venue_courts')->insert([
                'event_id' => $event->id, 'venue_id' => $venue->id, 'label' => (string) $label,
                'ball_type' => null, 'active' => true, 'created_at' => now(), 'updated_at' => now(),
            ]);
        }

        $response = $this->actingAs($admin)->postJson(route('backend.event-venue-schedule.assignments', $event), [
            'venues' => [['id' => $venue->id, 'courts' => 8]],
            'assignments' => $draws->map(fn ($draw) => [
                'draw_id' => $draw->id, 'venue_ids' => [$venue->id],
                'court_allocations' => [['venue_id' => $venue->id, 'court_labels' => ['2', '8']]],
            ])->all(),
            'schedule' => $this->schedulingOptions() + [
                'gender_waves' => 'boys_then_girls',
                'draw_starts' => [['draw_id' => $draws->last()->id, 'start' => '2026-09-10 10:30:00']],
                'venue_starts' => [['venue_id' => $venue->id, 'start' => '2026-09-10 09:15:00']],
                'reschedule_existing' => true,
            ],
        ]);

        $response->assertOk()->assertJsonPath('message', 'Court allocations and timing saved.');
        $this->assertDatabaseHas('event_venue_schedule_drafts', [
            'event_id' => $event->id,
            'updated_by' => $admin->id,
        ]);
        $savedOptions = json_decode(DB::table('event_venue_schedule_drafts')->where('event_id', $event->id)->value('options'), true);
        $this->assertSame('boys_then_girls', $savedOptions['gender_waves']);
        foreach ($programmeOptions as $key => $value) $this->assertSame($value, $savedOptions[$key]);
        foreach ($draws as $draw) {
            $this->assertDatabaseHas('draw_venues', [
                'draw_id' => $draw->id, 'venue_id' => $venue->id, 'num_courts' => 8,
            ]);
        }
        Schema::table('events', fn (Blueprint $table) => $table->string('venues')->nullable());
        DB::table('events')->where('id', $event->id)->update(['venues' => 'Legacy venue description']);
        $this->get(route('backend.event-venue-schedule.index', $event))
            ->assertOk()
            ->assertSee('1. Select individual draws')
            ->assertSee('id="individual-schedule-selection"', false)
            ->assertDontSee('id="individual-schedule-gender"', false)
            ->assertSee('2. Set up schedule')
            ->assertSee('id="individual-schedule-configure"', false)
            ->assertSee($draws->first()->drawName)
            ->assertSee($draws->last()->drawName)
            ->assertSee('Print all-match pack')
            ->assertSee(route('headoffice.drawPack', $event), false)
            ->assertSeeInOrder(['Shared Venue', $availableVenue->name])
            ->assertSeeInOrder(['Court 2', 'Court 8', 'Court 1'])
            ->assertSee('data-draw-summary="'.$draws->first()->id.'"', false)
            ->assertSee('Shared Venue · 2 courts')
            ->assertSee('<details open class="card preview-venue mb-4"', false)
            ->assertDontSee('<details class="card preview-venue mb-4"', false)
            ->assertSee('open only the one you are editing')
            ->assertSee('id="court-allocation-step"', false)
            ->assertSee('class="workspace-section mb-3 d-none" id="schedule-rules-step"', false)
            ->assertSee('id="schedule-review-step"', false)
            ->assertSee('id="continue-to-draws"', false)
            ->assertSee('Continue to tournament draws')
            ->assertSee('Saved times were kept fixed. Continue to the tournament draws to review them.')
            ->assertSee('The selected matches already have saved times. Keep them as they are, or choose to replan saved matches and preview again.')
            ->assertSee('Save allocations & timing', false)
            ->assertSee('Save & next: timing', false)
            ->assertSee('Include already scheduled matches and start a fresh reschedule')
            ->assertSee('value="2026-09-10T10:30"', false)
            ->assertSee('value="2026-09-10T09:15"', false)
            ->assertSee('id="reschedule-existing" checked', false)
            ->assertSee('data-workflow-nav="3"', false)
            ->assertSee('full-page-stepper', false)
            ->assertSee('Score this draw / category')
            ->assertSee(route('frontend.scoring.workspace', ['event' => $event, 'draw' => $draws->first(), 'all_venues' => 1]))
            ->assertSee('ageGroupScheduleSummary', false)
            ->assertSee('draw-accent-0', false)
            ->assertSee('showWorkflowStep(3)', false)
            ->assertSee('id="schedule-activity"', false)
            ->assertSee('id="schedule-activity-bar"', false)
            ->assertSee('Saving schedule…')
            ->assertSee('Rebuilding the applied schedule view…')
            ->assertSee('100% · Complete')
            ->assertSee('window.location.assign(drawsUrl)', false)
            ->assertSee('schedule=applied')
            ->assertSee('Replan all applied venues')
            ->assertSee('Unapply venue times')
            ->assertSee('manual-assignment')
            ->assertSee('manual-options')
            ->assertSee('draggable="true"', false)
            ->assertSee('>Court free</span>', false)
            ->assertSee('Match eligibility checked on move')
            ->assertSee('Remove from schedule')
            ->assertSee('id="toggle-schedule-full-page"', false)
            ->assertSee('Exit full page')
            ->assertSee('schedule-full-page-active')
            ->assertSee("scrollArea.scrollLeft += 24", false)
            ->assertSee('court-grid-scroll')
            ->assertSee('Drag a match to a free court slot, or select the match and then its slot.')
            ->assertSee('Each venue has its own courts.')
            ->assertDontSee('Scroll sideways to see every court')
            ->assertDontSee('Gap too short')
            ->assertDontSee('Not allocated')
            ->assertSee('Suggested · not saved')
            ->assertSee('Only the selected match moves; other matches stay in place.')
            ->assertSee('Selecting a match changes only its preview slot.')
            ->assertSee('all other match slots stayed in place')
            ->assertSee('Match selected. Choose a free court slot.')
            ->assertSee('Choose a match for this slot')
            ->assertSee('Search by draw / category, match or player')
            ->assertSee('result?.unscheduled')
            ->assertSee('Participants determined by feeder path')
            ->assertSee('openMatchPicker(slot)', false)
            ->assertSee('venue-schedule\/unapply', false)
            ->assertSee('Save & next: timing', false);
    }

    public function test_an_admin_of_another_event_cannot_open_or_generate_the_schedule(): void
    {
        $event = Event::factory()->create();
        $other = Event::factory()->create();
        $admin = User::factory()->create()->assignRole('admin');
        DB::table('event_admins')->insert(['event_id' => $other->id, 'user_id' => $admin->id]);

        $this->actingAs($admin)->get(route('backend.event-venue-schedule.index', $event))->assertForbidden();
        $this->actingAs($admin)->postJson(route('backend.event-venue-schedule.preview', $event), $this->schedulingOptions())
            ->assertForbidden();
        $this->actingAs($admin)->postJson(route('backend.event-venue-schedule.unapply', $event), ['draw_id' => 1])
            ->assertForbidden();
        $this->actingAs($admin)->postJson(route('backend.event-venue-schedule.manual-assignment', $event), [
            'fixture_id' => 1, 'scheduled_at' => '2026-09-10 09:00:00', 'venue_id' => 1,
            'court' => '1', 'duration' => 75, 'court_gap' => 5, 'player_rest' => 60,
        ])->assertForbidden();
        $this->actingAs($admin)->postJson(route('backend.event-venue-schedule.manual-options', $event), [
            'fixture_ids' => [1], 'scheduled_at' => '2026-09-10 09:00:00', 'venue_id' => 1,
            'court' => '1', 'duration' => 75, 'court_gap' => 5, 'player_rest' => 60,
        ])->assertForbidden();
    }

    public function test_unscheduled_matches_remain_available_to_the_manual_grid_with_full_context(): void
    {
        $event = Event::factory()->create();
        $venue = $this->venue($event, 'Tight Window Venue');
        $draw = Draw::factory()->create(['event_id' => $event->id, 'drawName' => 'u/13 Girls']);
        $draw->venues()->attach($venue->id, ['num_courts' => 1]);
        DB::table('draw_venue_court_allocations')->insert([
            'draw_id' => $draw->id, 'venue_id' => $venue->id, 'court_label' => '1',
            'created_at' => now(), 'updated_at' => now(),
        ]);
        Fixture::factory()->count(2)->create([
            'draw_id' => $draw->id, 'round' => 1, 'bracket_id' => 1,
            'registration1_id' => Registration::factory(), 'registration2_id' => Registration::factory(),
        ]);

        $preview = app(EventVenueScheduleService::class)->preview($event, array_replace(
            $this->schedulingOptions(), ['end' => '2026-09-10 09:15:00', 'draw_ids' => [$draw->id]],
        ));

        $this->assertCount(1, $preview['matches']);
        $this->assertCount(1, $preview['unscheduled']);
        $unscheduled = $preview['unscheduled'][0];
        $this->assertSame(1, $unscheduled['wave']);
        $this->assertSame(['1'], $unscheduled['venue_courts'][$venue->id]);
        $this->assertArrayHasKey('participants', $unscheduled);
        $this->assertArrayHasKey('participant_ids', $unscheduled);
        $this->assertNull($unscheduled['scheduled_at']);

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('This venue still has unresolved matches. Schedule them before applying the venue.');
        app(EventVenueScheduleService::class)->apply($event, array_replace(
            $this->schedulingOptions(), [
                'end' => '2026-09-10 09:15:00', 'draw_ids' => [$draw->id],
                'apply_venue_ids' => [$venue->id],
            ],
        ), $preview['revision']);
    }

    public function test_existing_booking_from_another_draw_keeps_its_player_names(): void
    {
        $event = Event::factory()->create();
        $venue = $this->venue($event, 'Shared Context Venue');
        $selectedDraw = Draw::factory()->create(['event_id' => $event->id]);
        $selectedDraw->venues()->attach($venue->id, ['num_courts' => 1]);
        Fixture::factory()->create([
            'draw_id' => $selectedDraw->id, 'round' => 1, 'match_nr' => 1, 'bracket_id' => 1,
            'registration1_id' => Registration::factory(), 'registration2_id' => Registration::factory(),
        ]);
        $otherDraw = Draw::factory()->create(['event_id' => $event->id]);
        $otherDraw->venues()->attach($venue->id, ['num_courts' => 1]);
        $registrations = Registration::factory()->count(2)->create();
        $registrations[0]->players()->attach(Player::factory()->create(['name' => 'Lize', 'surname' => 'Beyers']));
        $registrations[1]->players()->attach(Player::factory()->create(['name' => 'Leah', 'surname' => 'Mbhokota']));
        $otherFixture = Fixture::factory()->create([
            'draw_id' => $otherDraw->id, 'round' => 1, 'match_nr' => 2, 'bracket_id' => 1,
            'registration1_id' => $registrations[0]->id, 'registration2_id' => $registrations[1]->id,
            'scheduled' => true,
        ]);
        OrderOfPlay::create([
            'draw_id' => $otherDraw->id, 'fixture_id' => $otherFixture->id, 'venue_id' => $venue->id,
            'court' => '1', 'time' => '2026-09-10 12:00:00', 'duration_minutes' => 75,
        ]);

        $preview = app(EventVenueScheduleService::class)->preview($event, $this->schedulingOptions() + [
            'draw_ids' => [$selectedDraw->id],
        ]);
        $existing = collect($preview['existing_matches'])->firstWhere('fixture_id', $otherFixture->id);

        $this->assertNotNull($existing);
        $this->assertSame(['Lize Beyers', 'Leah Mbhokota'], $existing['participants']);
        $this->assertFalse($existing['editable']);
    }

    public function test_preview_automatically_uses_only_venues_assigned_to_the_selected_draws(): void
    {
        $event = Event::factory()->create();
        $assignedVenue = $this->venue($event, 'Assigned Venue');
        $this->venue($event, 'Unrelated Event Venue');
        $draw = Draw::factory()->create(['event_id' => $event->id]);
        $draw->venues()->attach($assignedVenue->id, ['num_courts' => 1]);
        Fixture::factory()->create([
            'draw_id' => $draw->id, 'round' => 1, 'match_nr' => 1, 'bracket_id' => 1,
            'registration1_id' => Registration::factory()->create()->id,
            'registration2_id' => Registration::factory()->create()->id,
        ]);
        $admin = User::factory()->create()->assignRole('admin');
        DB::table('event_admins')->insert(['event_id' => $event->id, 'user_id' => $admin->id]);

        $response = $this->actingAs($admin)->postJson(
            route('backend.event-venue-schedule.preview', $event),
            $this->schedulingOptions() + ['draw_ids' => [$draw->id]],
        );

        $response->assertOk()
            ->assertJsonCount(1, 'venues')
            ->assertJsonPath('venues.0.id', $assignedVenue->id)
            ->assertJsonCount(1, 'matches');
    }

    public function test_draws_can_be_limited_to_named_ball_type_courts(): void
    {
        $event = Event::factory()->create();
        $venue = $this->venue($event, 'Ball Court Venue');
        $draws = Draw::factory()->count(2)->create(['event_id' => $event->id]);
        foreach ([['Orange 1', 'orange'], ['Orange 2', 'orange'], ['Green 1', 'green'], ['Yellow 1', 'yellow']] as [$label, $type]) {
            DB::table('event_venue_courts')->insert([
                'event_id' => $event->id, 'venue_id' => $venue->id, 'label' => $label,
                'ball_type' => $type, 'active' => true, 'created_at' => now(), 'updated_at' => now(),
            ]);
        }
        foreach ($draws as $draw) {
            $draw->venues()->attach($venue->id, ['num_courts' => 4]);
            Fixture::factory()->create([
                'draw_id' => $draw->id, 'round' => 1, 'match_nr' => 1, 'bracket_id' => 1,
                'registration1_id' => Registration::factory()->create()->id,
                'registration2_id' => Registration::factory()->create()->id,
            ]);
        }
        foreach ([[$draws[0]->id, ['Orange 1', 'Orange 2']], [$draws[1]->id, ['Green 1', 'Yellow 1']]] as [$drawId, $labels]) {
            foreach ($labels as $label) {
                DB::table('draw_venue_court_allocations')->insert([
                    'draw_id' => $drawId, 'venue_id' => $venue->id, 'court_label' => $label,
                    'created_at' => now(), 'updated_at' => now(),
                ]);
            }
        }

        $preview = app(EventVenueScheduleService::class)->preview($event, $this->schedulingOptions());
        $courtsByDraw = collect($preview['matches'])->groupBy('draw_id')->map->pluck('court');

        $this->assertContains($courtsByDraw[$draws[0]->id]->first(), ['Orange 1', 'Orange 2']);
        $this->assertContains($courtsByDraw[$draws[1]->id]->first(), ['Green 1', 'Yellow 1']);
    }

    public function test_an_age_group_can_start_later_without_delaying_other_draws(): void
    {
        $event = Event::factory()->create();
        $venue = $this->venue($event, 'Stacked Venue');
        $draws = Draw::factory()->count(2)->create(['event_id' => $event->id]);
        foreach ($draws as $draw) {
            $draw->venues()->attach($venue->id, ['num_courts' => 1]);
            Fixture::factory()->create([
                'draw_id' => $draw->id, 'round' => 1, 'match_nr' => 1, 'bracket_id' => 1,
                'registration1_id' => Registration::factory()->create()->id,
                'registration2_id' => Registration::factory()->create()->id,
            ]);
        }
        $options = $this->schedulingOptions() + [
            'draw_ids' => $draws->pluck('id')->all(),
            'draw_starts' => [['draw_id' => $draws[1]->id, 'start' => '2026-09-10 11:00:00']],
        ];

        $preview = app(EventVenueScheduleService::class)->preview($event, $options);
        $matches = collect($preview['matches'])->keyBy('draw_id');

        $this->assertSame('2026-09-10 08:00:00', $matches[$draws[0]->id]['scheduled_at']);
        $this->assertSame('2026-09-10 11:00:00', $matches[$draws[1]->id]['scheduled_at']);
    }

    public function test_each_venue_can_have_a_different_opening_time(): void
    {
        $event = Event::factory()->create();
        $venues = collect([
            $this->venue($event, 'Early Venue'),
            $this->venue($event, 'Late Venue'),
        ]);
        $draws = Draw::factory()->count(2)->create(['event_id' => $event->id]);
        foreach ($draws as $index => $draw) {
            $draw->venues()->attach($venues[$index]->id, ['num_courts' => 1]);
            Fixture::factory()->create([
                'draw_id' => $draw->id, 'round' => 1, 'match_nr' => 1, 'bracket_id' => 1,
                'registration1_id' => Registration::factory()->create()->id,
                'registration2_id' => Registration::factory()->create()->id,
            ]);
        }

        $preview = app(EventVenueScheduleService::class)->preview($event, $this->schedulingOptions() + [
            'venue_starts' => [
                ['venue_id' => $venues[0]->id, 'start' => '2026-09-10 08:30:00'],
                ['venue_id' => $venues[1]->id, 'start' => '2026-09-10 11:00:00'],
            ],
        ]);
        $matches = collect($preview['matches'])->keyBy('venue_id');

        $this->assertSame('2026-09-10 08:30:00', $matches[$venues[0]->id]['scheduled_at']);
        $this->assertSame('2026-09-10 11:00:00', $matches[$venues[1]->id]['scheduled_at']);
    }

    public function test_event_admin_can_add_a_venue_and_named_ball_type_courts_from_the_schedule_page(): void
    {
        $event = Event::factory()->create();
        $venue = tap(new Venue(), fn (Venue $model) => $model->forceFill(['name' => 'Junior Courts'])->save());
        $admin = User::factory()->create()->assignRole('admin');
        DB::table('event_admins')->insert(['event_id' => $event->id, 'user_id' => $admin->id]);

        $this->actingAs($admin)->postJson(route('backend.event-venue-schedule.venues', $event), [
            'venue_id' => $venue->id, 'courts' => 3, 'ball_type' => 'orange',
        ])->assertOk()
            ->assertJsonPath('venue.id', $venue->id)
            ->assertJsonPath('venue.name', 'Junior Courts')
            ->assertJsonPath('venue.num_courts', 3)
            ->assertJsonPath('venue.ball_type', 'orange');
        $this->assertDatabaseHas('event_venues', [
            'event_id' => $event->id, 'venue_id' => $venue->id, 'num_courts' => 3,
        ]);
        $this->assertSame(3, DB::table('event_venue_courts')->where('event_id', $event->id)
            ->where('venue_id', $venue->id)->where('ball_type', 'orange')->count());

        $this->actingAs($admin)->postJson(route('backend.event-venue-schedule.courts', $event), [
            'venue_id' => $venue->id, 'label' => 'Green show court', 'ball_type' => 'green',
        ])->assertOk();
        $this->assertDatabaseHas('event_venue_courts', [
            'event_id' => $event->id, 'venue_id' => $venue->id,
            'label' => 'Green show court', 'ball_type' => 'green', 'active' => 1,
        ]);
        $this->assertDatabaseHas('event_venues', [
            'event_id' => $event->id, 'venue_id' => $venue->id, 'num_courts' => 4,
        ]);

        $this->actingAs($admin)->postJson(route('backend.event-venue-schedule.courts.configure', [$event, $venue]), [
            'courts' => 8, 'ball_type' => 'yellow',
        ])->assertOk();
        $this->assertSame(8, DB::table('event_venue_courts')->where('event_id', $event->id)
            ->where('venue_id', $venue->id)->where('active', true)->count());
        $this->assertSame(8, DB::table('event_venue_courts')->where('event_id', $event->id)
            ->where('venue_id', $venue->id)->where('ball_type', 'yellow')->count());
        $this->assertDatabaseMissing('event_venue_courts', [
            'event_id' => $event->id, 'venue_id' => $venue->id, 'label' => 'Green show court',
        ]);
        $this->assertDatabaseHas('event_venues', [
            'event_id' => $event->id, 'venue_id' => $venue->id, 'num_courts' => 8,
        ]);
        $this->actingAs($admin)->get(route('backend.event-venue-schedule.index', $event))
            ->assertOk()
            ->assertSee('Venues & courts', false)
            ->assertSee('Assigned to this event')
            ->assertSee('Edit venues & courts', false)
            ->assertSeeInOrder(['id="venue-management"', 'id="venue-management-modal"', 'id="programme-wizard"', 'id="court-allocation-step"'], false)
            ->assertSee('id="venue-management-modal"', false)
            ->assertSee('id="use-existing-venue"', false)
            ->assertSee('id="create-new-venue"', false)
            ->assertSee('id="existing-venue-panel"', false)
            ->assertSee('id="new-venue-panel"', false)
            ->assertSee('id="add-venue-label"', false)
            ->assertSee('value="yellow" selected', false)
            ->assertSee('value="standard"', false)
            ->assertDontSee('<option value="'.$venue->id.'">'.$venue->name.'</option>', false);
    }

    public function test_editing_a_legacy_numbered_court_preserves_the_other_courts(): void
    {
        $event = Event::factory()->create();
        $venue = $this->venue($event, 'Legacy Courts');
        $event->venues()->updateExistingPivot($venue->id, ['num_courts' => 6]);
        $admin = User::factory()->create()->assignRole('admin');
        DB::table('event_admins')->insert(['event_id' => $event->id, 'user_id' => $admin->id]);
        $this->actingAs($admin)->postJson(route('backend.event-venue-schedule.courts', $event), [
            'venue_id' => $venue->id, 'label' => '5', 'ball_type' => 'green',
        ])->assertOk();
        $this->assertSame(6, DB::table('event_venue_courts')->where('event_id', $event->id)->where('active', true)->count());
        $this->assertDatabaseHas('event_venue_courts', ['event_id' => $event->id, 'venue_id' => $venue->id, 'label' => '5', 'ball_type' => 'green']);
        $this->assertDatabaseHas('event_venues', ['event_id' => $event->id, 'venue_id' => $venue->id, 'num_courts' => 6]);
    }

    public function test_removing_a_court_preserves_other_events_and_rejects_the_last_court(): void
    {
        $event = Event::factory()->create();
        $other = Event::factory()->create();
        $venue = $this->venue($event, 'Shared Courts');
        $event->venues()->updateExistingPivot($venue->id, ['num_courts' => 2]);
        $other->venues()->attach($venue->id, ['num_courts' => 5]);
        $draw = Draw::factory()->create(['event_id' => $event->id]);
        $draw->venues()->attach($venue->id, ['num_courts' => 2]);
        DB::table('draw_venue_court_allocations')->insert([
            'draw_id' => $draw->id, 'venue_id' => $venue->id, 'court_label' => '2', 'created_at' => now(), 'updated_at' => now(),
        ]);
        $admin = User::factory()->create()->assignRole('admin');
        DB::table('event_admins')->insert(['event_id' => $event->id, 'user_id' => $admin->id]);
        $url = route('backend.event-venue-schedule.courts.remove', [$event, $venue]);
        $this->actingAs($admin)->deleteJson($url, ['label' => '2'])->assertOk();
        $this->assertSame(1, DB::table('event_venue_courts')->where('event_id', $event->id)->where('active', true)->count());
        $this->assertDatabaseHas('event_venue_courts', ['event_id' => $event->id, 'venue_id' => $venue->id, 'label' => '2', 'active' => false]);
        $this->assertDatabaseMissing('draw_venue_court_allocations', ['draw_id' => $draw->id, 'venue_id' => $venue->id, 'court_label' => '2']);
        $this->assertDatabaseHas('event_venues', ['event_id' => $other->id, 'venue_id' => $venue->id, 'num_courts' => 5]);
        $this->assertDatabaseHas('draw_venues', ['draw_id' => $draw->id, 'venue_id' => $venue->id, 'num_courts' => 1]);
        $this->deleteJson($url, ['label' => '2'])->assertOk();
        $this->deleteJson($url, ['label' => '1'])->assertUnprocessable();
        $this->assertSame(1, DB::table('event_venue_courts')->where('event_id', $event->id)->where('active', true)->count());
        $this->deleteJson(route('backend.event-venue-schedule.courts.remove', [$other, $venue]), ['label' => '1'])->assertForbidden();
    }

    public function test_a_court_in_a_published_draw_or_with_saved_matches_cannot_be_removed(): void
    {
        $event = Event::factory()->create();
        $venue = $this->venue($event, 'Protected Courts');
        $event->venues()->updateExistingPivot($venue->id, ['num_courts' => 2]);
        $draw = Draw::factory()->create(['event_id' => $event->id, 'published' => true]);
        $draw->venues()->attach($venue->id, ['num_courts' => 2]);
        DB::table('draw_venue_court_allocations')->insert([
            'draw_id' => $draw->id, 'venue_id' => $venue->id, 'court_label' => '2', 'created_at' => now(), 'updated_at' => now(),
        ]);
        $admin = User::factory()->create()->assignRole('admin');
        DB::table('event_admins')->insert(['event_id' => $event->id, 'user_id' => $admin->id]);
        $url = route('backend.event-venue-schedule.courts.remove', [$event, $venue]);
        $this->actingAs($admin)->deleteJson($url, ['label' => '2'])->assertStatus(409);
        DB::table('draw_venue_court_allocations')->where('draw_id', $draw->id)->delete();
        $this->deleteJson($url, ['label' => '2'])->assertStatus(409);
        $draw->update(['published' => false, 'locked' => true]);
        $this->deleteJson($url, ['label' => '2'])->assertStatus(409);
        $draw->update(['locked' => false]);
        $fixture = Fixture::factory()->create(['draw_id' => $draw->id]);
        OrderOfPlay::create(['fixture_id' => $fixture->id, 'draw_id' => $draw->id, 'venue_id' => $venue->id, 'court' => 'Court 2', 'time' => '2026-09-10 08:00:00']);
        $this->deleteJson($url, ['label' => '2'])->assertStatus(409)->assertJsonPath('impact.scheduled_matches', 1);
        $this->assertDatabaseCount('order_of_plays', 1);
        $this->assertSame(0, DB::table('event_venue_courts')->where('event_id', $event->id)->count());
        $this->assertDatabaseHas('event_venues', ['event_id' => $event->id, 'venue_id' => $venue->id, 'num_courts' => 2]);
    }

    public function test_published_court_removal_is_blocked_after_working_matches_move(): void
    {
        $event = Event::factory()->create();
        $venue = $this->venue($event, 'Published Courts');
        $event->venues()->updateExistingPivot($venue->id, ['num_courts' => 2]);
        $draw = Draw::factory()->create(['event_id' => $event->id, 'published' => false]);
        $draw->venues()->attach($venue->id, ['num_courts' => 2]);
        $fixture = TeamFixture::create(['draw_id' => $draw->id, 'fixture_type' => 1, 'round_nr' => 1, 'match_nr' => 1]);
        DB::table('published_schedule_assignments')->insert([
            'event_id' => $event->id, 'draw_id' => $draw->id, 'fixture_kind' => 'team', 'fixture_id' => $fixture->id,
            'venue_id' => $venue->id, 'court' => 'Court 2', 'scheduled_at' => '2026-10-05 08:00:00', 'published_at' => now(),
        ]);
        $admin = User::factory()->create()->assignRole('admin');
        DB::table('event_admins')->insert(['event_id' => $event->id, 'user_id' => $admin->id]);
        $url = route('backend.event-venue-schedule.courts.remove', [$event, $venue]);
        $this->actingAs($admin)->deleteJson($url, ['label' => '2'])->assertStatus(409)->assertJsonPath('impact.published_matches', 1);
        $this->assertDatabaseCount('published_schedule_assignments', 1);
        $this->assertSame(0, DB::table('event_venue_courts')->where('event_id', $event->id)->count());
        $this->deleteJson($url, ['label' => '1'])->assertStatus(409);
        $this->assertDatabaseHas('published_schedule_assignments', ['fixture_id' => $fixture->id, 'court' => 'Court 2']);
    }

    public function test_a_numbered_court_with_a_scheduled_match_cannot_be_removed(): void
    {
        $event = Event::factory()->create();
        $venue = $this->venue($event, 'Protected Venue');
        $draw = Draw::factory()->create(['event_id' => $event->id]);
        $draw->venues()->attach($venue->id, ['num_courts' => 3]);
        foreach (range(1, 3) as $label) {
            DB::table('event_venue_courts')->insert([
                'event_id' => $event->id, 'venue_id' => $venue->id, 'label' => (string) $label,
                'ball_type' => 'standard', 'active' => true, 'created_at' => now(), 'updated_at' => now(),
            ]);
        }
        $fixture = Fixture::factory()->create([
            'draw_id' => $draw->id, 'round' => 1, 'match_nr' => 1, 'bracket_id' => 1,
            'registration1_id' => Registration::factory()->create()->id,
            'registration2_id' => Registration::factory()->create()->id,
        ]);
        OrderOfPlay::create([
            'fixture_id' => $fixture->id, 'draw_id' => $draw->id, 'venue_id' => $venue->id,
            'court' => '3', 'time' => '2026-09-10 08:00:00',
        ]);
        $admin = User::factory()->create()->assignRole('admin');
        DB::table('event_admins')->insert(['event_id' => $event->id, 'user_id' => $admin->id]);

        $this->actingAs($admin)->postJson(route('backend.event-venue-schedule.courts.configure', [$event, $venue]), [
            'courts' => 2, 'ball_type' => 'standard',
        ])->assertStatus(409)->assertJsonPath('impact.scheduled_matches', 1);

        $this->assertDatabaseHas('event_venue_courts', [
            'event_id' => $event->id, 'venue_id' => $venue->id, 'label' => '3',
        ]);
    }

    public function test_venue_court_setup_is_isolated_to_venues_belonging_to_the_event(): void
    {
        $event = Event::factory()->create();
        $otherEvent = Event::factory()->create();
        $otherVenue = $this->venue($otherEvent, 'Other Event Venue');
        $admin = User::factory()->create()->assignRole('admin');
        DB::table('event_admins')->insert(['event_id' => $event->id, 'user_id' => $admin->id]);

        $this->actingAs($admin)->postJson(
            route('backend.event-venue-schedule.courts.configure', [$event, $otherVenue]),
            ['courts' => 8, 'ball_type' => 'standard'],
        )->assertNotFound();

        $this->assertDatabaseMissing('event_venue_courts', [
            'event_id' => $event->id, 'venue_id' => $otherVenue->id,
        ]);
    }

    public function test_blank_venue_and_court_names_are_rejected(): void
    {
        $event = Event::factory()->create();
        $venue = $this->venue($event, 'Valid Venue');
        $admin = User::factory()->create()->assignRole('admin');
        DB::table('event_admins')->insert(['event_id' => $event->id, 'user_id' => $admin->id]);

        $this->actingAs($admin)->postJson(route('backend.event-venue-schedule.venues', $event), [
            'name' => '   ', 'courts' => 1, 'ball_type' => 'standard',
        ])->assertUnprocessable()->assertJsonValidationErrors('name');
        $this->actingAs($admin)->postJson(route('backend.event-venue-schedule.courts', $event), [
            'venue_id' => $venue->id, 'label' => '   ', 'ball_type' => 'standard',
        ])->assertUnprocessable()->assertJsonValidationErrors('label');
    }

    public function test_event_admin_can_review_edit_and_publish_the_saved_venue_announcement(): void
    {
        Queue::fake();
        $event = Event::factory()->create(['name' => 'Overberg Tennis Trials']);
        $venue = $this->venue($event, 'Hermanus High School');
        $draw = Draw::factory()->create(['event_id' => $event->id, 'drawName' => 'u/12 Girls']);
        $draw->venues()->attach($venue->id, ['num_courts' => 2]);
        foreach (['1', '2'] as $label) {
            DB::table('event_venue_courts')->insert([
                'event_id' => $event->id, 'venue_id' => $venue->id, 'label' => $label,
                'ball_type' => 'standard', 'active' => true, 'created_at' => now(), 'updated_at' => now(),
            ]);
            DB::table('draw_venue_court_allocations')->insert([
                'draw_id' => $draw->id, 'venue_id' => $venue->id, 'court_label' => $label,
                'created_at' => now(), 'updated_at' => now(),
            ]);
        }

        $player = Player::factory()->create(['email' => 'Player@Example.com']);
        $activeRegistration = Registration::factory()->create();
        $activeRegistration->players()->attach($player);
        $categoryEvent = CategoryEvent::factory()->for($event)->create();
        CategoryEventRegistration::factory()->paid()->create([
            'category_event_id' => $categoryEvent->id,
            'registration_id' => $activeRegistration->id,
            'status' => 'active',
        ]);

        // Duplicate, withdrawn, and unpaid entries must not expand the delivery list.
        $duplicateRegistration = Registration::factory()->create();
        $duplicateRegistration->players()->attach($player);
        CategoryEventRegistration::factory()->paid()->create([
            'category_event_id' => $categoryEvent->id,
            'registration_id' => $duplicateRegistration->id,
            'status' => 'active',
        ]);
        foreach ([['withdrawn', 1], ['active', null]] as [$status, $paymentStatus]) {
            $registration = Registration::factory()->create();
            $registration->players()->attach(Player::factory()->create());
            CategoryEventRegistration::factory()->create([
                'category_event_id' => $categoryEvent->id,
                'registration_id' => $registration->id,
                'status' => $status,
                'payment_status_id' => $paymentStatus,
                'withdrawn_at' => $status === 'withdrawn' ? now() : null,
            ]);
        }

        $admin = User::factory()->create()->assignRole('admin');
        DB::table('event_admins')->insert(['event_id' => $event->id, 'user_id' => $admin->id]);

        $this->actingAs($admin)->get(route('backend.event-venue-schedule.index', $event))
            ->assertOk()
            ->assertSee('Announce assigned courts')
            ->assertSee('Review venue announcement and email')
            ->assertSee('u/12 Girls')
            ->assertSee('Hermanus High School')
            ->assertSee('Court 1')
            ->assertSee('Court 2')
            ->assertSee('unique active, paid player');

        $announcementService = app(\App\Services\EventAnnouncementService::class);
        $response = $this->actingAs($admin)->postJson(route('admin.events.announcements.store', $event), [
            'title' => 'Final court allocation',
            'message' => '<p>Courts are ready. Please review your age group.</p>',
            'sendMail' => true,
            'confirm_recipients' => true,
            'recipient_hash' => $announcementService->recipientHash($event),
        ]);

        $response->assertOk()
            ->assertJsonPath('mail.total', 1)
            ->assertJsonPath('mail.scheduled', 1)
            ->assertJsonPath('copies.total', 1)
            ->assertJsonPath('copies.queued', 1);
        $announcement = Announcement::where('event_id', $event->id)->sole();
        $this->assertSame('Final court allocation', $announcement->title);
        $job = Queue::pushed(\App\Jobs\QueueEventAnnouncementEmails::class)->sole();
        $this->travelTo($job->delay);
        $job->handle($announcementService);
        $this->assertDatabaseHas('bulk_email_logs', [
            'related_id' => $announcement->id,
            'mail_type' => 'event_announcement',
            'recipient_email' => 'player@example.com',
            'status' => 'queued',
        ]);
        $logs = BulkEmailLog::where('mail_type', 'event_announcement')->where('related_type', Announcement::class)
            ->where('related_id', $announcement->id)->get();
        $participantLogs = $logs->filter(fn ($log) => ($log->payload['recipient_kind'] ?? null) === 'players');
        $copyLogs = $logs->filter(fn ($log) => ($log->payload['recipient_kind'] ?? null) === 'admin_copy');
        $this->assertCount(2, $logs);
        $this->assertCount(1, $participantLogs);
        $this->assertCount(1, $copyLogs);
        $this->assertSame('player@example.com', $participantLogs->sole()->recipient_email);
        $this->assertSame(strtolower(trim($admin->email)), $copyLogs->sole()->recipient_email);
        $this->assertSame(['queued'], $logs->pluck('status')->unique()->values()->all());
        Queue::assertPushed(SendBulkEmailJob::class, 2);
        $this->assertCount(1, Queue::pushed(SendBulkEmailJob::class)->filter(fn ($job) => $job->logId === $participantLogs->sole()->id));
        $this->assertCount(1, Queue::pushed(SendBulkEmailJob::class)->filter(fn ($job) => $job->logId === $copyLogs->sole()->id));
    }

    public function test_an_admin_of_another_event_cannot_publish_or_edit_event_announcements(): void
    {
        $event = Event::factory()->create();
        $otherEvent = Event::factory()->create();
        $announcement = Announcement::create([
            'event_id' => $event->id,
            'title' => 'Protected',
            'message' => '<p>Protected announcement</p>',
        ]);
        $admin = User::factory()->create()->assignRole('admin');
        DB::table('event_admins')->insert(['event_id' => $otherEvent->id, 'user_id' => $admin->id]);

        $this->actingAs($admin)->postJson(route('admin.events.announcements.store', $event), [
            'title' => 'Cross-event', 'message' => '<p>Should not save</p>', 'sendMail' => false,
        ])->assertForbidden();
        $this->actingAs($admin)->patchJson(route('admin.announcements.update', $announcement), [
            'title' => 'Changed', 'message' => '<p>Changed</p>',
        ])->assertForbidden();

        $this->assertSame('Protected', $announcement->fresh()->title);
        $this->assertDatabaseMissing('announcements', ['event_id' => $event->id, 'title' => 'Cross-event']);
    }

    private function schedulingOptions(): array
    {
        return [
            'start' => '2026-09-10 08:00:00', 'end' => '2026-09-10 18:00:00',
            'duration' => 75, 'wave_minutes' => 90, 'court_gap' => 0, 'player_rest' => 60,
        ];
    }

    private function venue(Event $event, string $name): Venue
    {
        $venue = new Venue();
        $venue->forceFill(['name' => $name])->save();
        $event->venues()->attach($venue->id, ['num_courts' => 1]);
        return $venue;
    }
}
