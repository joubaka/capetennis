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
    }
}
