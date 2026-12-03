<?php

namespace Tests\Feature\Draw;

use App\Models\{Category, CategoryEvent, Draw, Event, Fixture, OrderOfPlay, Registration, User, Venue};
use App\Services\Draw\FlexibleMonradService;
use App\Services\Scheduling\EventVenueScheduleService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class EventThreeDayProgrammeTest extends TestCase
{
    use RefreshDatabase;

    protected function scenario(bool $full = false, int $size = 16, bool $sixDivisions = false, bool $challenges = false): array
    {
        DB::table('eventtypes')->updateOrInsert(['id'=>1],['name'=>'Individual','type'=>\App\Models\EventType::INDIVIDUAL]);
        $event = Event::factory()->create(['start_date' => '2026-12-04', 'end_date' => '2026-12-06']);
        $venue = Venue::forceCreate(['name' => 'Shared physical courts']);
        $event->venues()->attach($venue->id, ['num_courts' => 8]);
        $draws = collect();
        foreach ($sixDivisions ? [[11,'Boys'],[11,'Girls'],[12,'Boys'],[12,'Girls'],[13,'Boys'],[13,'Girls']] : [[11,'Boys'],[11,'Girls'],[12,'Boys'],[12,'Girls']] as [$age,$gender]) {
            $category = CategoryEvent::factory()->create(['event_id' => $event->id,
                'category_id' => Category::factory()->create(['name' => 'Under '.$age.' '.$gender])->id]);
            $draw = Draw::factory()->create(['event_id' => $event->id, 'category_event_id' => $category->id,
                'drawName' => 'Under '.$age.' '.$gender, 'published' => false, 'locked' => false, 'oop_published' => false]);
            $draw->settings()->create(['workflow' => 'feed_in_monrad']+($challenges?['playoff_config'=>['challenge_playoffs'=>true,'challenge_pairs'=>range(2,16,2)]]:[]));
            $slots = [];
            for ($i = 0; $i < $size; $i++) {
                $path = strtr(str_pad(decbin($i),(int)log($size,2),'0',STR_PAD_LEFT), ['0'=>'a','1'=>'b']);
                if (!$full && $i >= 4) { $slots[$path] = ['type'=>'bye']; continue; }
                $registration = Registration::factory()->create();
                $registration->players()->attach(\App\Models\Player::factory()->create()->id);
                $registration->categoryEvents()->attach($category->id, ['status'=>'registered','payment_status_id'=>1]);
                $slots[$path] = ['type'=>'player','id'=>$registration->id];
            }
            $service = app(FlexibleMonradService::class);
            $service->save($draw, ['mode'=>'feed_in_monrad','size'=>$size,'slots'=>$slots]+($challenges?['challenge_playoffs'=>true,'challenge_pairs'=>range(2,16,2)]:[]),0);
            $service->generate($draw,1);
            $draws->push($draw->fresh());
        }
        $days = array_map(fn ($date) => ['start'=>$date.' 08:00:00','end'=>$date.' 18:00:00'], ['2026-12-04','2026-12-05','2026-12-06']);
        $options = ['allow_partial'=>false,'limit_daily_matches'=>true,'gender_waves'=>'combined','rank_venue_preferences'=>[],'venue_ids'=>[],'draw_rounds'=>[],'draw_starts'=>[],'venue_starts'=>[],'replan_venue_ids'=>[],'reschedule_existing'=>false,'event_three_day'=>true,'draw_ids'=>$draws->pluck('id')->all(),'start'=>$days[0]['start'],'end'=>$days[2]['end'],
            'duration'=>30,'wave_minutes'=>30,'court_gap'=>0,'player_rest'=>15,
            'programme'=>['preset'=>'three_day_feed_in','days'=>$days,'rounds'=>[['draw_id'=>$draws[0]->id,'round'=>1,'day'=>1,'sequence'=>1]]],
            'event_draw_courts'=>$draws->values()->map(fn ($draw,$index) => ['draw_id'=>$draw->id,'court_allocations'=>[['venue_id'=>$venue->id,'court_labels'=>[['1','2','3','4','5'],['2','3','4','5','6'],['4','5','6','7','8'],['1','4','6','7','8']][$index%4]]]])->all(),
        ];
        return [$event,$draws,$venue,$options];
    }

    public function test_all_ages_and_genders_share_actual_courts_and_save_the_full_event_privately(): void
    {
        [$event,$draws,$venue,$options] = $this->scenario(true);
        $opening = $draws[0]->drawFixtures()->orderBy('match_nr')->firstOrFail();
        $fixed = OrderOfPlay::create(['draw_id'=>$draws[0]->id,'fixture_id'=>$opening->id,'venue_id'=>$venue->id,'court'=>'1',
            'time'=>'2026-12-04 08:00:00','duration_minutes'=>30,'gap_minutes'=>0]);
        $fixedBefore = $fixed->fresh()->getAttributes();
        $foreignFixture = Fixture::factory()->create(['draw_id'=>Draw::factory()->create(['event_id'=>Event::factory()->create()->id])->id]);
        OrderOfPlay::create(['draw_id'=>$foreignFixture->draw_id,'fixture_id'=>$foreignFixture->id,'venue_id'=>$venue->id,'court'=>'4',
            'time'=>'2026-12-04 08:00:00','duration_minutes'=>60,'gap_minutes'=>0]);
        $service = app(EventVenueScheduleService::class);
        $preview = $service->preview($event,$options);
        $this->assertSame([],$preview['unscheduled']);
        $this->assertTrue($preview['input']['event_three_day']);
        $this->assertTrue($preview['input']['limit_daily_matches']);
        $this->assertEqualsCanonicalizing($draws->pluck('id')->all(),collect($preview['matches'])->pluck('draw_id')->unique()->values()->all());
        $total = $draws->sum(fn ($draw) => collect(app(FlexibleMonradService::class)->state($draw)['matches'])->reject(fn ($match) => $match['automatic'])->count());
        $this->assertCount($total-1,$preview['matches']);
        foreach (collect($preview['matches'])->groupBy(fn ($row) => $row['venue_id'].'|'.$row['court']) as $rows) {
            $end = null;
            foreach ($rows->sortBy('scheduled_at') as $row) {
                $start = strtotime($row['scheduled_at']);
                if ($end !== null) $this->assertGreaterThanOrEqual($end,$start);
                $end = $start + 30*60;
                if ($row['court']==='4' && str_starts_with($row['scheduled_at'],'2026-12-04')) $this->assertGreaterThanOrEqual(strtotime('2026-12-04 09:00:00'),$start);
                $pool = collect($options['event_draw_courts'])->firstWhere('draw_id',$row['draw_id']);
                $this->assertContains((string) $row['court'],$pool['court_allocations'][0]['court_labels']);
            }
        }
        $this->assertDatabaseCount('order_of_plays',2);
        $this->assertDatabaseMissing('event_venue_schedule_drafts',['event_id'=>$event->id]);
        $this->assertSame($total-1,$service->apply($event,$options,$preview['revision'])['count']);
        $this->assertSame($fixedBefore,$fixed->fresh()->getAttributes());
        $this->assertSame($total,OrderOfPlay::whereIn('draw_id',$draws->pluck('id'))->count());
        $stored = json_decode(DB::table('event_venue_schedule_drafts')->where('event_id',$event->id)->value('options'),true);
        $this->assertSame($options['event_draw_courts'],$stored['event_three_day_draw_courts']);
        $this->assertEqualsCanonicalizing($draws->pluck('id')->all(),collect($stored['round_venue_setups'])->pluck('draw_id')->unique()->values()->all());
        foreach ($draws as $draw) { $this->assertFalse((bool) $draw->fresh()->published); $this->assertFalse((bool) $draw->fresh()->oop_published); }
        $this->assertDatabaseCount('published_schedule_assignments',0);
    }

    public function test_all_draw_scope_division_courts_capacity_and_stale_changes_cannot_save_partially(): void
    {
        [$event,$draws,$venue,$options] = $this->scenario();
        $service = app(EventVenueScheduleService::class);
        foreach ([
            ['draw_ids'=>[$draws[0]->id]],
            ['draw_ids'=>[...$options['draw_ids'],Draw::factory()->create()->id]],
            ['event_draw_courts'=>array_slice($options['event_draw_courts'],1)],
            ['event_draw_courts'=>[$options['event_draw_courts'][0],...array_slice($options['event_draw_courts'],0,3)]],
            ['event_draw_courts'=>[...array_slice($options['event_draw_courts'],0,3),['draw_id'=>999999,'court_allocations'=>$options['event_draw_courts'][0]['court_allocations']]]],
            ['event_age_courts'=>[['age'=>11,'court_allocations'=>[]]]],
        ] as $replacement) {
            try { $service->preview($event,array_replace($options,$replacement)); $this->fail('Invalid all-event scope accepted'); }
            catch (\InvalidArgumentException) { $this->assertDatabaseCount('order_of_plays',0); }
        }
        $short = $options;
        foreach ($short['programme']['days'] as &$day) $day['end']=substr($day['start'],0,10).' 08:10:00';
        unset($day);
        $blocked = $service->preview($event,$short);
        $this->assertNotEmpty($blocked['unscheduled']);
        try { $service->apply($event,$short+['allow_partial'=>true],$blocked['revision']); $this->fail('Incomplete programme saved'); }
        catch (\InvalidArgumentException) { $this->assertDatabaseCount('order_of_plays',0); $this->assertDatabaseMissing('event_venue_schedule_drafts',['event_id'=>$event->id]); }
        $preview = $service->preview($event,$options);
        Draw::factory()->create(['event_id'=>$event->id,'drawName'=>'New draw after preview']);
        try { $service->apply($event,$options,$preview['revision']); $this->fail('Changed full draw set saved'); }
        catch (\InvalidArgumentException) { $this->assertDatabaseCount('order_of_plays',0); }
    }

    public function test_http_all_event_mode_is_authorized_validated_and_exposes_compact_setup(): void
    {
        [$event,$draws,,$options] = $this->scenario();
        Role::findOrCreate('admin','web');
        $admin = User::factory()->create()->assignRole('admin');
        $url = route('backend.event-venue-schedule.preview',$event);
        $this->actingAs($admin)->postJson($url,$options)->assertForbidden();
        DB::table('event_admins')->insert(['event_id'=>$event->id,'user_id'=>$admin->id]);
        $this->postJson($url,$options)->assertOk()->assertJsonPath('input.event_three_day',true)->assertJsonCount(4,'input.event_draw_courts');
        $this->postJson($url,array_replace(array_diff_key($options,['event_draw_courts'=>true]),['event_three_day'=>false]))->assertUnprocessable()->assertJsonPath('message','Select at least one venue.');
        $this->postJson($url,array_diff_key($options,['event_draw_courts'=>true]))->assertUnprocessable();
        $this->postJson($url,array_replace($options,['draw_ids'=>[$draws[0]->id]]))->assertUnprocessable();
        $page = $this->get(route('backend.event-venue-schedule.index',['event'=>$event->id,'three_day_event'=>1]))->assertOk()
            ->assertSee('id="event-three-day-setup"',false)->assertSee('Schedule all 4 event draws')->assertSee('data-event-division="'.$draws[0]->id.'"',false)->assertSee('data-event-division="'.$draws[1]->id.'"',false);
        $this->assertDatabaseCount('order_of_plays',0);
        $directory=storage_path('framework/testing/event-three-day');if(!is_dir($directory))mkdir($directory,0777,true);
        file_put_contents($directory.'/setup.html',$page->getContent());
        $hub=$this->get(route('headOffice.show',$event))->assertOk()->assertSee('data-schedule-all-event-draws',false)
            ->assertSee(route('backend.event-venue-schedule.index',['event'=>$event->id,'three_day_event'=>1]),false);
        file_put_contents($directory.'/hub.html',$hub->getContent());
    }
    public function test_stream_progress_is_authorized_private_and_reports_real_planner_counts(): void
    {
        [$event,$draws,,$options]=$this->scenario();
        Role::findOrCreate('admin','web');
        $admin=User::factory()->create()->assignRole('admin');
        $url=route('backend.event-venue-schedule.preview',$event);
        $this->actingAs($admin)->postJson($url,$options,['X-Schedule-Progress'=>'stream'])->assertForbidden();
        DB::table('event_admins')->insert(['event_id'=>$event->id,'user_id'=>$admin->id]);
        $this->postJson($url,array_diff_key($options,['event_draw_courts'=>true]),['X-Schedule-Progress'=>'stream'])->assertUnprocessable();
        $response=$this->postJson($url,$options,['X-Schedule-Progress'=>'stream'])->assertOk()->assertHeader('Content-Type','application/x-ndjson');
        $frames=collect(explode("\n",trim($response->streamedContent())))->map(fn ($line)=>json_decode($line,true,512,JSON_THROW_ON_ERROR));
        $this->assertSame('preparing',$frames->first()['type']);
        $progress=$frames->where('type','progress')->values();
        $this->assertNotEmpty($progress);
        $this->assertSame(0,$progress->first()['completed']);
        $this->assertSame('result',$frames->last()['type']);
        $result=$frames->last()['data'];
        $this->assertSame(count($result['matches']),$progress->last()['completed']);
        $this->assertSame(count($result['matches'])+count($result['unscheduled']),$progress->first()['total']);
        $previous=0;
        foreach($progress as $frame){$this->assertGreaterThanOrEqual($previous,$frame['completed']);$this->assertLessThanOrEqual($frame['total'],$frame['completed']);$previous=$frame['completed'];}
        $this->assertDatabaseCount('order_of_plays',0);
        $this->assertDatabaseMissing('event_venue_schedule_drafts',['event_id'=>$event->id]);
    }

    public function test_resumable_generation_matches_single_preview_and_saves_once_privately(): void
    {
        [$event,$draws,,$options]=$this->scenario();
        Role::findOrCreate('admin','web');$admin=User::factory()->create()->assignRole('admin');
        DB::table('event_admins')->insert(['event_id'=>$event->id,'user_id'=>$admin->id]);$this->actingAs($admin);
        $planner=app(EventVenueScheduleService::class);
        $expected=$planner->preview($event,$options);
        $generation=new \App\Services\Scheduling\EventScheduleGeneration($planner,2);
        $state=$generation->start($event,$admin->id,$options);$steps=0;
        do {
            $step=$state['next_step'];$token=$state['generation_token'];
            $state=$generation->step($event,$admin->id,$token,$step);$steps++;
            $this->assertSame($state,$generation->step($event,$admin->id,$token,$step));
            $this->assertDatabaseCount('order_of_plays',0);
            $this->assertDatabaseMissing('event_venue_schedule_drafts',['event_id'=>$event->id]);
        } while(!$state['complete'] && $steps<100);
        $this->assertGreaterThan(1,$steps);
        $this->assertTrue($state['complete']);
        $this->assertSame($expected,$state['preview']);
        $context=\Illuminate\Support\Facades\Cache::get('schedule-generation:'.$token);
        array_walk_recursive($context,function($value){$this->assertFalse(is_object($value));});
        $result=$generation->apply($event,$admin->id,$token,$expected['revision']);
        $this->assertSame(count($expected['matches']),$result['count']);
        $this->assertSame($result,$generation->apply($event,$admin->id,$token,$expected['revision']));
        $this->assertDatabaseCount('order_of_plays',count($expected['matches']));
        $this->assertDatabaseCount('published_schedule_assignments',0);
        foreach($draws as $draw){$this->assertFalse((bool)$draw->fresh()->published);$this->assertFalse((bool)$draw->fresh()->oop_published);}
    }

    public function test_resumable_http_generation_rejects_wrong_scope_expiry_locks_and_stale_courts(): void
    {
        [$event,$draws,$venue,$options]=$this->scenario();
        Role::findOrCreate('admin','web');$admin=User::factory()->create()->assignRole('admin');$other=User::factory()->create()->assignRole('admin');
        $start=route('backend.event-venue-schedule.generation.start',$event);$step=route('backend.event-venue-schedule.generation.step',$event);
        $this->actingAs($admin)->postJson($start,$options)->assertForbidden();
        foreach([$admin,$other] as $user)DB::table('event_admins')->insert(['event_id'=>$event->id,'user_id'=>$user->id]);
        $state=$this->postJson($start,$options)->assertOk()->json();$body=['generation_token'=>$state['generation_token'],'step'=>0];
        $this->postJson(route('backend.event-venue-schedule.apply',$event),['generation_token'=>$state['generation_token'],'revision'=>str_repeat('a',64)])->assertConflict();
        $this->postJson($step,$body+['fixture_rows'=>[['court'=>'foreign']]])->assertOk();
        $this->actingAs($other)->postJson($step,$body)->assertConflict();$this->actingAs($admin);
        $this->postJson($step,array_replace($body,['step'=>99]))->assertConflict();
        $state=$this->postJson($start,$options)->assertOk()->json();$body=['generation_token'=>$state['generation_token'],'step'=>0];
        $lock=\Illuminate\Support\Facades\Cache::lock('schedule-generation-lock:'.$state['generation_token'],90);$this->assertTrue($lock->get());
        $this->postJson($step,$body)->assertConflict();$lock->release();
        $key='schedule-generation:'.$state['generation_token'];$context=\Illuminate\Support\Facades\Cache::get($key);$context['expires_at']=time()-1;\Illuminate\Support\Facades\Cache::put($key,$context,60);
        $this->postJson($step,$body)->assertConflict();
        $state=$this->postJson($start,$options)->assertOk()->json();$body=['generation_token'=>$state['generation_token'],'step'=>0];
        $foreignFixture=Fixture::factory()->create(['draw_id'=>Draw::factory()->create(['event_id'=>Event::factory()->create()->id])->id]);
        OrderOfPlay::create(['draw_id'=>$foreignFixture->draw_id,'fixture_id'=>$foreignFixture->id,'venue_id'=>$venue->id,'court'=>'1','time'=>'2026-12-04 08:00:00','duration_minutes'=>75]);
        $this->postJson($step,$body)->assertConflict();
        $this->assertDatabaseCount('order_of_plays',1);
        $this->assertDatabaseMissing('event_venue_schedule_drafts',['event_id'=>$event->id]);
    }

    public function test_checkpoint_replay_preserves_shared_real_player_workload_and_detects_alias_changes(): void
    {
        [$event,$draws,,$options]=$this->scenario();
        Role::findOrCreate('admin','web');$admin=User::factory()->create()->assignRole('admin');DB::table('event_admins')->insert(['event_id'=>$event->id,'user_id'=>$admin->id]);$this->actingAs($admin);
        $first=Registration::findOrFail($draws[0]->fresh()->flexibleMonrad->graph['players'][0]);$second=Registration::findOrFail($draws[1]->fresh()->flexibleMonrad->graph['players'][0]);$second->players()->sync([$first->players()->firstOrFail()->id]);
        $planner=app(EventVenueScheduleService::class);$expected=$planner->preview($event,$options);$generation=new \App\Services\Scheduling\EventScheduleGeneration($planner,2);$state=$generation->start($event,$admin->id,$options);$steps=0;
        while(!$state['complete']&&$steps++<100)$state=$generation->step($event,$admin->id,$state['generation_token'],$state['next_step']);
        $this->assertSame($expected,$state['preview']);
        $bookings=collect($expected['matches'])->mapWithKeys(fn($row)=>[$row['fixture_key']=>substr($row['scheduled_at'],0,10)])->all();$identities=[];
        foreach(DB::table('player_registrations')->get() as $membership)$identities[$membership->registration_id][]='profile:'.$membership->player_id;
        foreach(['2026-12-04','2026-12-05','2026-12-06'] as $date){$totals=[];foreach($draws as $draw)foreach(\App\Services\Scheduling\DailyMatchLimit::pathCounts((array)app(FlexibleMonradService::class)->state($draw)['matches'],$bookings,$date,$identities) as $player=>$count)$totals[$player]=($totals[$player]??0)+$count;$this->assertLessThanOrEqual(3,$totals?max($totals):0);}
        $state=$generation->start($event,$admin->id,$options);
        Registration::factory()->create(['competition_replacement'=>['draw_id'=>$draws[0]->id,'source_registration_id'=>$first->id,'category_event_id'=>$draws[0]->category_event_id,'entry_mode'=>'private']]);
        try{$generation->step($event,$admin->id,$state['generation_token'],0);$this->fail('Changed replacement evidence accepted');}catch(\DomainException $exception){$this->assertStringContainsString('evidence changed',$exception->getMessage());}
        $this->assertDatabaseCount('order_of_plays',0);$this->assertDatabaseMissing('event_venue_schedule_drafts',['event_id'=>$event->id]);
    }

}
