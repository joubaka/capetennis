<?php

namespace Tests\Feature\Draw;

use App\Models\{Draw,Event,EventType,Fixture,OrderOfPlay,Registration,User,Venue};
use App\Services\Draw\{InterproChallengeSelectionService,InterproRoundRobinFormat};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\{Bus,DB,Http,Mail,Notification,Queue};
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class InterproChallengeSelectionTest extends TestCase
{
    use RefreshDatabase;

    private function draw(): Draw
    {
        Mail::fake(); Notification::fake(); Queue::fake(); Bus::fake(); Http::preventStrayRequests();
        $type=DB::table('eventtypes')->insertGetId(['name'=>'Fictional challenge trials','type'=>EventType::INDIVIDUAL,'code'=>EventType::INTERPROVINCIAL_TRIALS_CODE]);
        $event=Event::factory()->create(['eventType'=>$type,'result_notifications_enabled'=>false]);
        $draw=Draw::factory()->create(['event_id'=>$event->id,'published'=>false,'oop_published'=>false,'locked'=>false]);
        $draw->settings()->create(['workflow'=>'round_robin_playoffs','preset_key'=>InterproRoundRobinFormat::PRESET,
            'playoff_config'=>InterproRoundRobinFormat::configuration(),'score_format'=>'one_full_set','num_sets'=>1]);
        foreach (['A','B','C','D'] as $name) {
            $group=$draw->groups()->create(['name'=>$name]);
            $regs=Registration::factory()->count(4)->create();
            foreach ($regs as $index=>$reg) $group->registrations()->attach($reg->id,['seed'=>$index+1]);
            for ($i=0;$i<4;$i++) for ($j=$i+1;$j<4;$j++) {
                Fixture::factory()->create(['draw_id'=>$draw->id,'draw_group_id'=>$group->id,'stage'=>'RR',
                    'registration1_id'=>$regs[$i]->id,'registration2_id'=>$regs[$j]->id,'match_status'=>0,'winner_registration'=>null]);
            }
        }
        app(InterproRoundRobinFormat::class)->prepare($draw);
        $draw->update(['published'=>true,'oop_published'=>true]);
        Role::firstOrCreate(['name'=>'admin','guard_name'=>'web']);
        $admin=User::factory()->create()->assignRole('admin');
        DB::table('event_admins')->insert(['event_id'=>$event->id,'user_id'=>$admin->id]);
        $this->actingAs($admin);
        return $draw->fresh();
    }

    private function submit(Draw $draw,array $pairs,?string $revision=null)
    {
        return $this->postJson(route('draw.interpro-challenges.append',$draw),['challenge_pairs'=>$pairs,
            'revision'=>$revision ?? app(InterproChallengeSelectionService::class)->revision($draw->fresh())]);
    }

    public function test_append_preserves_existing_records_publication_and_bookings_and_retry_is_idempotent(): void
    {
        $draw=$this->draw();
        $original=$draw->drawFixtures()->orderBy('id')->get();
        $rr=$original->firstWhere('stage','RR');
        $rr->update(['match_status'=>1,'winner_registration'=>$rr->registration1_id]);
        $rr->fixtureResults()->create(['set_nr'=>1,'registration1_score'=>6,'registration2_score'=>2,'winner_registration'=>$rr->registration1_id,'loser_registration'=>$rr->registration2_id]);
        $venue=Venue::forceCreate(['name'=>'Fictional challenge venue']);
        foreach ($original->where('stage','RR') as $fixture) {
            OrderOfPlay::create(['fixture_id'=>$fixture->id,'draw_id'=>$draw->id,'venue_id'=>$venue->id,'court'=>'1',
                'time'=>'2026-11-27 13:00','duration_minutes'=>45]);
            DB::table('published_schedule_assignments')->insert(['event_id'=>$draw->event_id,'draw_id'=>$draw->id,
                'fixture_kind'=>'individual','fixture_id'=>$fixture->id,'venue_id'=>$venue->id,'court'=>'1',
                'scheduled_at'=>'2026-11-27 13:00','published_at'=>now()]);
        }
        $bookings=DB::table('order_of_plays')->orderBy('id')->get()->toJson();
        $published=DB::table('published_schedule_assignments')->orderBy('id')->get()->toJson();
        $results=DB::table('fixture_results')->orderBy('id')->get()->toJson();
        $before=DB::table('fixtures')->where('draw_id',$draw->id)->orderBy('id')->get()->map(fn($row)=>(array)$row)->all();
        $revision=app(InterproChallengeSelectionService::class)->revision($draw->fresh());
        $html=view('backend.draw.roundrobin.interpro-challenge-settings',['draw'=>$draw->fresh(),
            'errors'=>new \Illuminate\Support\ViewErrorBag()])->render();
        $this->assertStringContainsString('Add selected challenges',$html);
        $this->assertStringContainsString('10 v 11',$html);
        $this->assertStringContainsString($revision,$html);
        $this->submit($draw,[2,4,6,8],$revision)->assertOk()->assertJsonPath('appended',4);
        $this->assertSame(46,$draw->drawFixtures()->count());
        $this->assertSame([5002,5004,5006,5008],$draw->drawFixtures()->where('stage','CHALLENGE')->orderBy('match_nr')->pluck('match_nr')->all());
        $this->assertSame($bookings,DB::table('order_of_plays')->orderBy('id')->get()->toJson());
        $this->assertSame($published,DB::table('published_schedule_assignments')->orderBy('id')->get()->toJson());
        $this->assertSame($results,DB::table('fixture_results')->orderBy('id')->get()->toJson());
        foreach ($before as $row) {
            $after=(array)DB::table('fixtures')->find($row['id']);
            foreach (['parent_fixture_id','loser_parent_fixture_id','updated_at'] as $field) {unset($row[$field],$after[$field]);}
            $this->assertSame($row,$after);
        }
        $this->assertTrue((bool)$draw->fresh()->published); $this->assertTrue((bool)$draw->fresh()->oop_published);
        $this->assertSame(1,DB::table('draw_audit_logs')->where('action','interpro_challenges_appended')->count());
        $this->submit($draw,[2,4,6,8],$revision)->assertOk()->assertJsonPath('appended',0);
        $this->assertSame(1,DB::table('draw_audit_logs')->where('action','interpro_challenges_appended')->count());
        $this->assertCount(0,app(InterproRoundRobinFormat::class)->prepare($draw->fresh()));
    }

    public function test_invalid_stale_foreign_unauthorized_and_removal_requests_have_no_writes(): void
    {
        $draw=$this->draw();
        $count=$draw->drawFixtures()->count();
        $this->submit($draw,[2,10,12])->assertUnprocessable();
        $this->submit($draw,[2,2])->assertUnprocessable();
        $this->submit($draw,[2],str_repeat('0',64))->assertConflict();
        $stale=app(InterproChallengeSelectionService::class)->revision($draw->fresh());
        $draw->settings()->update(['num_sets'=>3]);
        $this->submit($draw,[2],$stale)->assertConflict();
        $foreign=Draw::factory()->create();
        $this->submit($foreign,[2])->assertForbidden();
        $this->assertSame($count,$draw->drawFixtures()->count());
        $this->submit($draw,[2,4])->assertOk();
        $this->submit($draw,[2])->assertConflict();
        $this->assertSame($count+2,$draw->drawFixtures()->count());
        $user=User::factory()->create(); $this->actingAs($user);
        $this->submit($draw,[2,4,6])->assertForbidden();
        $this->assertSame($count+2,$draw->drawFixtures()->count());
    }

    public function test_appending_winner_rounds_preserves_publication_and_rejects_route_replacement(): void
    {
        $draw = $this->draw();
        $service = app(InterproChallengeSelectionService::class);
        $revision = $service->revision($draw);
        $payload = ['challenge_pairs' => [2, 4, 6, 8, 10], 'challenge_continuation' => 'winners',
            'challenge_first_result_stands' => true, 'revision' => $revision];
        $this->postJson(route('draw.interpro-challenges.append', $draw), $payload)
            ->assertOk()->assertJsonPath('appended', 9);
        $this->assertSame([5002, 5004, 5006, 5008, 5010, 6001, 6002, 7001, 8001],
            $draw->drawFixtures()->where('stage', 'CHALLENGE')->orderBy('match_nr')->pluck('match_nr')->all());
        $this->assertTrue((bool) $draw->fresh()->published);
        $this->assertTrue((bool) $draw->fresh()->oop_published);
        $this->assertSame('winners', $draw->fresh()->settings->playoff_config['challenge_continuation']);
        $this->assertTrue($draw->fresh()->settings->playoff_config['challenge_first_result_stands']);
        $this->postJson(route('draw.interpro-challenges.append', $draw), $payload)
            ->assertOk()->assertJsonPath('appended', 0);
        $this->post(route('draw.interpro-challenges.append', $draw), $payload)
            ->assertRedirect(route('backend.draw.roundrobin.show', $draw).'#groups');
        $before = DB::table('fixtures')->where('draw_id', $draw->id)->orderBy('id')->get()->toJson();
        $payload['challenge_continuation'] = 'single';
        $payload['revision'] = $service->revision($draw->fresh());
        $this->postJson(route('draw.interpro-challenges.append', $draw), $payload)->assertConflict();
        $this->assertSame($before, DB::table('fixtures')->where('draw_id', $draw->id)->orderBy('id')->get()->toJson());
        $this->assertSame('winners', $draw->fresh()->settings->playoff_config['challenge_continuation']);
        $payload['challenge_continuation'] = 'invalid';
        $this->postJson(route('draw.interpro-challenges.append', $draw), $payload)->assertUnprocessable();
    }

    public function test_route_collision_rolls_back_atomically_and_locked_draw_is_rejected(): void
    {
        $draw=$this->draw();
        $terminal=$draw->drawFixtures()->where('match_nr',3009)->firstOrFail();
        $terminal->update(['loser_parent_fixture_id'=>$draw->drawFixtures()->where('stage','RR')->value('id')]);
        $before=DB::table('fixtures')->where('draw_id',$draw->id)->orderBy('id')->get()->toJson();
        $settings=$draw->settings()->first()->getAttributes();
        $this->submit($draw,[2,4])->assertConflict();
        $this->assertSame($before,DB::table('fixtures')->where('draw_id',$draw->id)->orderBy('id')->get()->toJson());
        $this->assertSame($settings,$draw->settings()->first()->getAttributes());
        $draw->update(['locked'=>true]); $this->submit($draw,[2])->assertForbidden();
    }

    public function test_duplicate_graph_is_rejected_and_confirmed_qualification_allows_append(): void
    {
        $draw=$this->draw();
        $fixture=$draw->drawFixtures()->where('match_nr',3001)->firstOrFail();
        $duplicate=$fixture->replicate(); $duplicate->save();
        $before=DB::table('fixtures')->where('draw_id',$draw->id)->orderBy('id')->get()->toJson();
        $this->submit($draw,[2])->assertConflict();
        $this->assertSame($before,DB::table('fixtures')->where('draw_id',$draw->id)->orderBy('id')->get()->toJson());
        $duplicate->delete();
        $config=$draw->settings()->first()->playoff_config;
        $config[0]['trials_confirmed']=true; $draw->settings()->update(['playoff_config'=>$config]);
        $count=$draw->drawFixtures()->count();
        $this->submit($draw,[2])->assertOk()->assertJsonPath('appended',1);
        $this->assertSame($count+1,$draw->drawFixtures()->count());
    }

    public function test_mid_tournament_append_hydrates_only_new_matches_and_can_reference_group_meetings(): void
    {
        $draw = $this->draw();
        $a = $draw->groups()->where('name','A')->first()->registrations()->pluck('registrations.id')->all();
        $b = $draw->groups()->where('name','B')->first()->registrations()->pluck('registrations.id')->all();
        $record = function (Fixture $fixture, int $first, int $second, int $winner): void {
            $fixture->update(['registration1_id'=>$first,'registration2_id'=>$second,'winner_registration'=>$winner,'match_status'=>1]);
            $fixture->fixtureResults()->create(['set_nr'=>1,'registration1_score'=>$winner === $first ? 6 : 2,
                'registration2_score'=>$winner === $second ? 6 : 2,'winner_registration'=>$winner,
                'loser_registration'=>$winner === $first ? $second : $first]);
        };
        $rr = $draw->drawFixtures()->where('stage','RR')->where('registration1_id',$a[0])->where('registration2_id',$a[1])->firstOrFail();
        $record($rr,$a[0],$a[1],$a[0]);
        $record($draw->drawFixtures()->where('match_nr',2003)->firstOrFail(),$b[0],$a[1],$b[0]);
        $record($draw->drawFixtures()->where('match_nr',3009)->firstOrFail(),$a[0],$b[1],$a[0]);
        $partial = $draw->drawFixtures()->where('stage','RR')->whereKeyNot($rr->id)->firstOrFail();
        $partial->update(['match_status'=>2]);
        $partial->fixtureResults()->create(['set_nr'=>1,'registration1_score'=>3,'registration2_score'=>2]);
        $venue = Venue::forceCreate(['name'=>'Fictional mid-tournament venue']);
        OrderOfPlay::create(['fixture_id'=>$partial->id,'draw_id'=>$draw->id,'venue_id'=>$venue->id,
            'court'=>'1','time'=>'2026-12-01 08:00','duration_minutes'=>45]);
        DB::table('published_schedule_assignments')->insert(['event_id'=>$draw->event_id,'draw_id'=>$draw->id,
            'fixture_kind'=>'individual','fixture_id'=>$partial->id,'venue_id'=>$venue->id,'court'=>'1',
            'scheduled_at'=>'2026-12-01 08:00','published_at'=>now()]);
        $bookings = DB::table('order_of_plays')->orderBy('id')->get()->toJson();
        $published = DB::table('published_schedule_assignments')->orderBy('id')->get()->toJson();
        $config = $draw->fresh()->settings->playoff_config;
        $config[0]['trials_confirmed'] = true;
        $draw->settings()->update(['playoff_config'=>$config]);
        $before = $draw->drawFixtures()->orderBy('id')->get()->keyBy('id');
        $results = DB::table('fixture_results')->orderBy('id')->get()->toJson();
        $payload = ['challenge_pairs'=>[2,4], 'challenge_first_result_stands'=>true,
            'challenge_include_round_robin'=>true,'revision'=>app(InterproChallengeSelectionService::class)->revision($draw->fresh())];
        $this->postJson(route('draw.interpro-challenges.append',$draw),$payload)->assertOk()->assertJsonPath('appended',2);
        $challenge = $draw->fresh()->drawFixtures()->where('match_nr',5002)->firstOrFail();
        $this->assertSame([$a[1],$a[0]],[(int)$challenge->registration1_id,(int)$challenge->registration2_id]);
        $this->assertSame($rr->id,InterproRoundRobinFormat::source($challenge)?->id);
        $this->assertSame(0,(int)$challenge->match_status);
        $this->assertSame(0,$challenge->fixtureResults()->count());
        $this->assertSame($results,DB::table('fixture_results')->orderBy('id')->get()->toJson());
        $this->assertSame($bookings,DB::table('order_of_plays')->orderBy('id')->get()->toJson());
        $this->assertSame($published,DB::table('published_schedule_assignments')->orderBy('id')->get()->toJson());
        foreach ($before as $old) {
            $actual = $old->fresh()->getAttributes(); $expected = $old->getAttributes();
            foreach (['parent_fixture_id','loser_parent_fixture_id','updated_at'] as $field) unset($actual[$field],$expected[$field]);
            $this->assertSame($expected,$actual);
        }
        $projected = InterproRoundRobinFormat::projectChallenges($draw->fresh(), $draw->drawFixtures()->with('fixtureResults')->get());
        $this->assertSame(24,$projected->where('stage','RR')->count());
        $record($draw->drawFixtures()->where('match_nr',5004)->firstOrFail(),$a[1],$b[0],$a[1]);
        $results = DB::table('fixture_results')->orderBy('id')->get()->toJson();
        // Additional winner rounds retain old challenge rules and every existing result.
        $payload['challenge_continuation'] = 'winners';
        $payload['challenge_include_round_robin'] = false;
        $payload['revision'] = app(InterproChallengeSelectionService::class)->revision($draw->fresh());
        $this->postJson(route('draw.interpro-challenges.append',$draw),$payload)->assertOk()->assertJsonPath('appended',1);
        $this->assertTrue(InterproRoundRobinFormat::challengeRules($challenge->fresh())['include_round_robin']);
        $this->assertSame($rr->id,InterproRoundRobinFormat::source($challenge->fresh())?->id);
        $continuation = $draw->drawFixtures()->where('match_nr',6001)->firstOrFail();
        $this->assertFalse(InterproRoundRobinFormat::challengeRules($continuation)['include_round_robin']);
        $this->assertSame($rr->id,InterproRoundRobinFormat::source($continuation)?->id);
        $this->assertSame(0,$continuation->fixtureResults()->count());
        $this->assertSame($results,DB::table('fixture_results')->orderBy('id')->get()->toJson());
        $this->assertSame($bookings,DB::table('order_of_plays')->orderBy('id')->get()->toJson());
        $this->assertSame($published,DB::table('published_schedule_assignments')->orderBy('id')->get()->toJson());
        $rr->fixtureResults()->update(['registration1_score'=>7]);
        $this->assertNull(InterproRoundRobinFormat::source($challenge->fresh()));
        $this->assertNull(InterproRoundRobinFormat::source($continuation->fresh()));
    }

    public function test_browser_conflict_returns_actionable_error_and_preserves_json_and_authorization(): void
    {
        $draw = $this->draw();
        $payload = ['challenge_pairs'=>[2], 'revision'=>str_repeat('0',64)];
        $this->post(route('draw.interpro-challenges.append',$draw),$payload)
            ->assertRedirect(route('backend.draw.roundrobin.show',$draw).'#challenges')
            ->assertSessionHasErrors('challenge_pairs');
        $this->postJson(route('draw.interpro-challenges.append',$draw),$payload)->assertConflict();
        $this->actingAs(User::factory()->create());
        $this->post(route('draw.interpro-challenges.append',$draw),$payload)->assertForbidden();
    }

    public function test_challenge_schedule_uses_its_actual_feeders_and_preserves_unrelated_playoffs(): void
    {
        $draw = $this->draw();
        $this->submit($draw, [8, 10])->assertOk();
        $venue = Venue::forceCreate(['name' => 'Fictional challenge courts']);
        $draw->event->venues()->attach($venue->id, ['num_courts' => 3]);
        $draw->venues()->attach($venue->id, ['num_courts' => 3]);
        $fixtures = $draw->drawFixtures()->get()->keyBy('match_nr');
        foreach ($draw->drawFixtures()->where('stage', '!=', 'CHALLENGE')->get() as $fixture) {
            $registrations = Registration::factory()->count(2)->create();
            $fixture->update(['registration1_id' => $registrations[0]->id, 'registration2_id' => $registrations[1]->id,
                'winner_registration' => $registrations[0]->id, 'match_status' => 1]);
            $fixture->fixtureResults()->create(['set_nr' => 1, 'registration1_score' => 6, 'registration2_score' => 2,
                'winner_registration' => $registrations[0]->id, 'loser_registration' => $registrations[1]->id]);
            OrderOfPlay::create(['fixture_id' => $fixture->id, 'draw_id' => $draw->id, 'venue_id' => $venue->id,
                'court' => '1', 'time' => '2026-12-01 08:00:00', 'duration_minutes' => 45]);
        }
        $unrelated = $fixtures[3011]->fresh();
        $unrelated->fixtureResults()->delete();
        $unrelated->update(['winner_registration' => null, 'match_status' => 0]);
        $unrelated->orderOfPlay()->update(['time' => '2026-12-02 08:45:00']);
        foreach ([5008 => [3010, 4003], 5010 => [4003, 4004]] as $number => [$loser, $winner]) {
            $fixtures[$number]->update(['registration1_id' => $fixtures[$loser]->fresh()->registration2_id,
                'registration2_id' => $fixtures[$winner]->fresh()->registration1_id]);
        }
        $results = DB::table('fixture_results')->orderBy('id')->get()->toJson();
        $unrelatedBooking = $unrelated->orderOfPlay()->first()->getAttributes();
        $options = ['start' => '2026-12-02 08:45:00', 'end' => '2026-12-02 14:00:00', 'duration' => 45,
            'wave_minutes' => 45, 'court_gap' => 0, 'player_rest' => 45, 'draw_ids' => [$draw->id],
            'full_day_scope' => '2026-12-02', 'venue_ids' => [$venue->id],
            'draw_rounds' => [['draw_id' => $draw->id, 'rounds' => [5]]]];
        $preview = app(\App\Services\Scheduling\EventVenueScheduleService::class)->preview($draw->event, $options);
        $this->assertSame([], $preview['unscheduled']);
        foreach ([5008, 5010] as $number) {
            $row = collect($preview['matches'])->firstWhere('fixture_id', $fixtures[$number]->id);
            $this->assertNotNull($row);
            $this->assertSame('2026-12-02 08:45:00', $row['scheduled_at']);
        }
        $url = route('backend.event-venue-schedule.manual-assignment', $draw->event);
        foreach ([5008 => '2', 5010 => '3'] as $number => $court) {
            $this->postJson($url, ['fixture_id' => $fixtures[$number]->id, 'scheduled_at' => '2026-12-02 08:45:00',
                'venue_id' => $venue->id, 'court' => $court, 'duration' => 45, 'court_gap' => 0, 'player_rest' => 45])
                ->assertOk()->assertJsonPath('assignment.scheduled_at', '2026-12-02 08:45:00');
        }
        $this->assertSame($unrelatedBooking, $unrelated->orderOfPlay()->first()->getAttributes());
        $this->assertSame($results, DB::table('fixture_results')->orderBy('id')->get()->toJson());
        $source = $fixtures[4004]->fresh();
        $source->orderOfPlay()->update(['time' => '2026-12-02 08:00:00']);
        $assignment = ['fixture_id' => $fixtures[5010]->id, 'scheduled_at' => '2026-12-02 08:45:00',
            'venue_id' => $venue->id, 'court' => '3', 'duration' => 45, 'court_gap' => 0, 'player_rest' => 45];
        $targetBooking = $fixtures[5010]->orderOfPlay()->first()->getAttributes();
        $bookingCount = OrderOfPlay::count();
        $this->postJson($url, $assignment)->assertUnprocessable();
        $replan = app(\App\Services\Scheduling\EventVenueScheduleService::class)->preview($draw->event,
            $options + ['replan_venue_ids' => [$venue->id]]);
        $this->assertGreaterThanOrEqual('2026-12-02 09:30:00',
            collect($replan['matches'])->firstWhere('fixture_id', $fixtures[5010]->id)['scheduled_at']);
        $this->assertSame($targetBooking, $fixtures[5010]->orderOfPlay()->first()->getAttributes());
        $this->assertSame($bookingCount, OrderOfPlay::count());
        $source->orderOfPlay()->delete();
        $source->fixtureResults()->delete();
        $source->update(['winner_registration' => null, 'match_status' => 0]);
        $this->postJson($url, $assignment)->assertUnprocessable();
        $blocked = app(\App\Services\Scheduling\EventVenueScheduleService::class)->preview($draw->event,
            $options + ['replan_venue_ids' => [$venue->id]]);
        $this->assertNotNull(collect($blocked['unscheduled'])->firstWhere('fixture_id', $fixtures[5010]->id));
        $this->assertSame($targetBooking, $fixtures[5010]->orderOfPlay()->first()->getAttributes());
        $this->assertSame($bookingCount - 1, OrderOfPlay::count());
    }
}
