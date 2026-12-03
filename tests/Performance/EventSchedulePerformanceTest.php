<?php
namespace Tests\Performance;

use Tests\Feature\Draw\EventThreeDayProgrammeTest;

use App\Models\Venue;
use App\Services\Scheduling\EventVenueScheduleService;

class EventSchedulePerformanceTest extends EventThreeDayProgrammeTest
{
    public function test_six_full_thirty_two_player_divisions_with_shared_real_courts(): void
    {
        if (getenv('CT_SCHEDULE_BENCHMARK') !== '1') $this->markTestSkipped('Explicit local full-event performance benchmark.');
        [$event,$draws,$oldVenue,$options]=$this->scenario(true,32,true,getenv('CT_BENCHMARK_CHALLENGES')==='1');
        $event->venues()->detach($oldVenue->id);
        $venues=[];
        foreach(range(0,4) as $index){$venue=Venue::forceCreate(['name'=>'Synthetic venue '.$index]);$event->venues()->attach($venue->id,['num_courts'=>$index===4?10:6]);$venues[]=$venue;}
        $options['duration']=$options['wave_minutes']=75;$options['player_rest']=45;
        $options['event_draw_courts']=$draws->values()->map(fn ($draw,$index)=>['draw_id'=>$draw->id,'court_allocations'=>[['venue_id'=>$venues[min($index,4)]->id,'court_labels'=>array_map('strval',range(1,$index>=4?10:6))]]])->all();
        $started=microtime(true);
        $preview=app(EventVenueScheduleService::class)->preview($event,$options,static function(int $done,int $total) use($started):void {if($done%100===0)fwrite(STDERR,sprintf("\nBENCH %d/%d %.3fs\n",$done,$total,microtime(true)-$started));});
        $elapsed=microtime(true)-$started;
        fwrite(STDERR,sprintf("\nBENCH TOTAL %.3fs %d allocated %d unallocated\n",$elapsed,count($preview['matches']),count($preview['unscheduled'])));
        $this->assertSame(getenv('CT_BENCHMARK_CHALLENGES')==='1'?600:552,count($preview['matches'])+count($preview['unscheduled']));
        if(getenv('CT_BENCHMARK_CHALLENGES')!=='1'){$this->assertCount(254,$preview['matches']);$this->assertCount(298,$preview['unscheduled']);}
        foreach(collect($preview['matches'])->groupBy(fn($row)=>$row['venue_id'].'|'.$row['court']) as $rows){$end=0;foreach($rows->sortBy('scheduled_at') as $row){$at=strtotime($row['scheduled_at']);$this->assertGreaterThanOrEqual($end,$at);$end=$at+75*60;$pool=collect($options['event_draw_courts'])->firstWhere('draw_id',$row['draw_id'])['court_allocations'][0];$this->assertSame($pool['venue_id'],$row['venue_id']);$this->assertContains((string)$row['court'],$pool['court_labels']);}}
        $bookings=collect($preview['matches'])->mapWithKeys(fn($row)=>[$row['fixture_key']=>substr($row['scheduled_at'],0,10)])->all();
        foreach($draws as $draw){$matches=(array)app(\App\Services\Draw\FlexibleMonradService::class)->state($draw)['matches'];foreach(['2026-12-04','2026-12-05','2026-12-06'] as $date){$counts=\App\Services\Scheduling\DailyMatchLimit::pathCounts($matches,$bookings,$date,[]);$this->assertLessThanOrEqual(3,$counts?max($counts):0);}}
        $this->assertCount(6,collect(array_merge($preview['matches'],$preview['unscheduled']))->pluck('draw_id')->unique());
        $this->assertDatabaseCount('order_of_plays',0);
        \Spatie\Permission\Models\Role::findOrCreate('admin','web');$admin=\App\Models\User::factory()->create()->assignRole('admin');\Illuminate\Support\Facades\DB::table('event_admins')->insert(['event_id'=>$event->id,'user_id'=>$admin->id]);$this->actingAs($admin);
        $preflight=microtime(true);
        try{app(\App\Services\Scheduling\EventScheduleGeneration::class)->start($event,$admin->id,$options);$this->fail('Impossible shared pool accepted');}catch(\InvalidArgumentException $exception){$this->assertStringContainsString('cannot fit all matches',$exception->getMessage());}
        fwrite(STDERR,sprintf("\nBENCH CONSTRAINED PREFLIGHT %.3fs\n",microtime(true)-$preflight));
    }
    public function test_feasible_six_divisions_complete_in_bounded_batches_and_save_privately(): void
    {
        if(getenv('CT_SCHEDULE_BENCHMARK')!=='1')$this->markTestSkipped('Explicit local full-event performance benchmark.');
        [$event,$draws,$oldVenue,$options]=$this->scenario(true,32,true,true);$event->venues()->detach($oldVenue->id);$venues=[];
        foreach(range(0,4) as $index){$venue=Venue::forceCreate(['name'=>'Ample synthetic venue '.$index]);$event->venues()->attach($venue->id,['num_courts'=>$index===4?32:16]);$venues[]=$venue;}
        $options['duration']=$options['wave_minutes']=75;$options['player_rest']=45;
        $options['event_draw_courts']=$draws->values()->map(fn($draw,$index)=>['draw_id'=>$draw->id,'court_allocations'=>[['venue_id'=>$venues[min($index,4)]->id,'court_labels'=>array_map('strval',range(1,$index>=4?32:16))]]])->all();
        \Spatie\Permission\Models\Role::findOrCreate('admin','web');$admin=\App\Models\User::factory()->create()->assignRole('admin');\Illuminate\Support\Facades\DB::table('event_admins')->insert(['event_id'=>$event->id,'user_id'=>$admin->id]);$this->actingAs($admin);
        $opening=$draws[0]->drawFixtures()->orderBy('match_nr')->take(2)->get();
        $record=$draws[0]->fresh()->flexibleMonrad;
        app(\App\Services\Draw\FlexibleMonradService::class)->score($draws[0],$opening[0]->id,[[6,1],[6,2]],$record->revision,false);
        $protected=[];
        foreach($opening as $index=>$fixture){$slot=\App\Models\OrderOfPlay::create(['draw_id'=>$draws[0]->id,'fixture_id'=>$fixture->id,'venue_id'=>$venues[0]->id,'court'=>(string)($index+1),'time'=>'2026-12-04 08:00:00','duration_minutes'=>75,'gap_minutes'=>0]);$protected[$slot->id]=$slot->fresh()->getAttributes();}
        $played=$opening[0]->fresh()->getAttributes();$scores=\Illuminate\Support\Facades\DB::table('fixture_results')->where('fixture_id',$opening[0]->id)->orderBy('id')->get()->toArray();
        config(['cache.stores.schedule_benchmark'=>['driver'=>'file','path'=>storage_path('framework/testing/schedule-generation-benchmark-cache')]]);\Illuminate\Support\Facades\Cache::setDefaultDriver('schedule_benchmark');
        $generation=app(\App\Services\Scheduling\EventScheduleGeneration::class);$started=microtime(true);$time=microtime(true);$state=$generation->start($event,$admin->id,$options);$startSeconds=microtime(true)-$time;$maximum=$startSeconds;$steps=0;
        fwrite(STDERR,sprintf("\nBATCH START %.3fs %d matches\n",$startSeconds,$state['total']));
        while(!$state['complete']&&$steps<100){$time=microtime(true);$state=$generation->step($event,$admin->id,$state['generation_token'],$state['next_step']);$elapsed=microtime(true)-$time;$maximum=max($maximum,$elapsed);$steps++;fwrite(STDERR,sprintf("BATCH %d %.3fs %d/%d\n",$steps,$elapsed,$state['completed'],$state['total']));$this->assertDatabaseCount('order_of_plays',2);}
        $preview=$state['preview'];$this->assertTrue($state['complete']);$this->assertCount(0,$preview['unscheduled']);$this->assertCount(598,$preview['matches']);$this->assertLessThan(90,$maximum);
        $rows=collect($preview['matches'])->keyBy('fixture_id');
        foreach($preview['matches'] as $row)foreach($row['dependencies'] as $dependency){$prior=$rows->get($dependency);$priorTime=$prior?strtotime($prior['scheduled_at']):(($slot=\App\Models\OrderOfPlay::where('fixture_id',$dependency)->first())?strtotime($slot->time):null);if($priorTime===null)continue;$required=$priorTime+(in_array($dependency,$row['programme_start_dependencies'],true)?0:(in_array($dependency,$row['day_finish_dependencies'],true)?75:120)*60);$this->assertGreaterThanOrEqual($required,strtotime($row['scheduled_at']));}
        $all=collect($preview['matches'])->concat($opening->map(fn($fixture)=>['fixture_key'=>'individual:'.$fixture->id,'scheduled_at'=>'2026-12-04 08:00:00','venue_id'=>$venues[0]->id,'court'=>(string)($fixture->id===$opening[0]->id?1:2)]));
        foreach($all->groupBy(fn($row)=>$row['venue_id'].'|'.$row['court']) as $court){$end=0;foreach($court->sortBy('scheduled_at') as $row){$at=strtotime($row['scheduled_at']);$this->assertGreaterThanOrEqual($end,$at);$end=$at+75*60;}}
        $bookings=$all->mapWithKeys(fn($row)=>[$row['fixture_key']=>substr($row['scheduled_at'],0,10)])->all();
        foreach($draws as $draw){$matches=(array)app(\App\Services\Draw\FlexibleMonradService::class)->state($draw)['matches'];foreach(['2026-12-04','2026-12-05','2026-12-06'] as $date){$counts=\App\Services\Scheduling\DailyMatchLimit::pathCounts($matches,$bookings,$date,[]);$this->assertLessThanOrEqual(3,$counts?max($counts):0);}}
        $generationSeconds=microtime(true)-$started;$time=microtime(true);$result=$generation->apply($event,$admin->id,$state['generation_token'],$preview['revision']);$applySeconds=microtime(true)-$time;
        fwrite(STDERR,sprintf("BATCH TOTAL %.3fs MAX %.3fs APPLY %.3fs\n",$generationSeconds,$maximum,$applySeconds));
        $this->assertSame(598,$result['count']);$this->assertDatabaseCount('order_of_plays',600);$this->assertDatabaseCount('published_schedule_assignments',0);
        foreach($protected as $id=>$attributes)$this->assertSame($attributes,\App\Models\OrderOfPlay::findOrFail($id)->getAttributes());$this->assertSame($played,$opening[0]->fresh()->getAttributes());$this->assertEquals($scores,\Illuminate\Support\Facades\DB::table('fixture_results')->where('fixture_id',$opening[0]->id)->orderBy('id')->get()->toArray());
    }

}
