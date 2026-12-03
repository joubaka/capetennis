<?php

namespace Tests\Unit;

use App\Domain\Draws\Services\ScheduleAvailability;
use Carbon\Carbon;
use PHPUnit\Framework\TestCase;

class ScheduleAvailabilityTest extends TestCase
{
    public function test_unresolved_sibling_matches_in_one_flexible_draw_can_share_a_time(): void
    {
        $calendar = new ScheduleAvailability();
        $start = Carbon::parse('2026-09-06 09:00:00');
        $possiblePlayers = [1, 2, 3, 4];

        $calendar->reserveWithRest(52, '1', $start, 45, 60, $possiblePlayers, 'flexible-draw-1443');

        $sameDraw = $calendar->nextAvailableForMatch(
            $start, 45, 60, 52, '2', $possiblePlayers, 'flexible-draw-1443'
        );
        $sameCourt = $calendar->nextAvailableForMatch(
            $start, 45, 60, 52, '1', $possiblePlayers, 'flexible-draw-1443'
        );
        $otherDraw = $calendar->nextAvailableForMatch(
            $start, 45, 60, 52, '2', $possiblePlayers, 'flexible-draw-9999'
        );

        $this->assertSame('2026-09-06 09:00:00', $sameDraw->format('Y-m-d H:i:s'));
        $this->assertSame('2026-09-06 09:45:00', $sameCourt->format('Y-m-d H:i:s'));
        $this->assertSame('2026-09-06 10:00:00', $otherDraw->format('Y-m-d H:i:s'));
    }
    public function test_indexed_candidates_equal_full_scan_with_aliases_groups_intervals_and_clones(): void
    {
        $calendar=new ScheduleAvailability;
        (new \ReflectionProperty($calendar,'related'))->setValue($calendar,[1=>[1,'profile:5'],101=>[101,'profile:5']]);
        $base=Carbon::parse('2026-12-04 08:00:00');
        $compare=function(ScheduleAvailability $subject,int $seed)use($base):void{
            $slots=(new \ReflectionProperty($subject,'slots'))->getValue($subject);
            $groups=new \ReflectionMethod(ScheduleAvailability::class,'disjointParticipantGroups');
            foreach(range(0,19) as $query){$venue=($query+$seed)%3+1;$court=(string)(($query*3+$seed)%4+1);$ids=$query%2?[101,9]:[2,3];$group=[null,'flexible-draw-1','interpro-draw-2','rr-position:1:7:1,2','rr-position:1:7:3,4','rr-position:1:7:2,3','rr-position:2:7:1,2'][$query%7];$start=$base->copy()->addMinutes(($query*13+$seed)%300);$duration=35;$rest=80;
                $expanded=array_values(array_unique(array_merge(...array_map(fn($id)=>$id===101?[101,'profile:5']:[$id],$ids))));
                $legacy=array_filter($slots,fn($slot)=>($slot['venue']===$venue && $slot['court']===$court)||!$groups->invoke(null,$group,$slot['participant_group'])&&array_intersect($expanded,$slot['registrations']));
                usort($legacy,fn($left,$right)=>$left['start']<=>$right['start']);$at=$start->copy();
                foreach($legacy as $slot){$courtConflict=$slot['venue']===$venue&&$slot['court']===$court&&$at->lt($slot['court_end'])&&$at->copy()->addMinutes($duration)->gt($slot['start']);$personConflict=!$groups->invoke(null,$group,$slot['participant_group'])&&array_intersect($expanded,$slot['registrations'])&&$at->lt($slot['participant_end'])&&$at->copy()->addMinutes($rest)->gt($slot['start']);if($courtConflict||$personConflict){$end=$courtConflict?$slot['court_end']->copy():$slot['participant_end']->copy();if($personConflict)$end=$end->max($slot['participant_end'])->copy();$at=$end;}}
                $this->assertSame($at->toDateTimeString(),$subject->nextAvailableForMatch($start,$duration,$rest,$venue,$court,$ids,$group)->toDateTimeString());
            }
        };
        foreach(range(0,39) as $index){$calendar->reserveWithRest($index%3+1,$index%2?'Court 01':(string)($index%4+1),$base->copy()->addMinutes(($index*19)%420),45,90,$index%2?[1,9]:[2,3],[null,'flexible-draw-1','interpro-draw-2','rr-position:1:7:1,2','rr-position:1:7:3,4','rr-position:1:7:2,3','rr-position:2:7:1,2'][$index%7]);$compare($calendar,$index);}
        $original=$calendar->fingerprint();$clone=clone $calendar;$clone->reserveWithRest(1,'1',$base,600,600,[101]);$compare($clone,43);$compare($calendar,43);$this->assertSame($original,$calendar->fingerprint());
    }

    public function test_capacity_occupancy_counts_physical_overlap_once_and_clips_the_day(): void
    {
        $calendar=new ScheduleAvailability;$from=Carbon::parse('2026-12-04 08:00');$until=$from->copy()->addHours(2);
        $calendar->reserve(1,'Court 01',$from->copy()->subMinutes(30),90,[]);
        $calendar->reserve(1,'1',$from->copy()->addMinutes(30),90,[]);
        $calendar->reserve(2,'1',$from,120,[]);
        $this->assertSame(120.0,$calendar->occupiedMinutes(1,'1',$from,$until));
        $this->assertSame(0.0,$calendar->occupiedMinutes(1,'2',$from,$until));
    }

    public function test_history_venue_shortcut_equals_original_scan_for_aliases_time_order_and_clones(): void
    {
        $calendar=new ScheduleAvailability;(new \ReflectionProperty($calendar,'related'))->setValue($calendar,[1=>[1,'profile:5'],101=>[101,'profile:5']]);$base=Carbon::parse('2026-12-04 08:00');
        $check=function(ScheduleAvailability $subject)use($base):void{
            $slots=(new \ReflectionProperty($subject,'slots'))->getValue($subject);
            foreach(range(0,11) as $query)foreach([1,2,3] as $venue){$at=$base->copy()->addMinutes($query*40);$expected=[];foreach(['profile:5','no-profile:8'] as $id){$prior=array_filter($slots,fn($slot)=>$slot['venue_history_eligible']&&$slot['start']->lte($at)&&in_array($id,$slot['registrations'],true)&&$slot['venue']);usort($prior,fn($left,$right)=>$right['start']<=>$left['start']);if($prior&&$prior[0]['venue']!==$venue)$expected[]=['participant_id'=>$id,'from_venue_id'=>$prior[0]['venue'],'to_venue_id'=>$venue,'from_booking'=>['scheduled_at'=>$prior[0]['start']->format('Y-m-d H:i:s'),'court'=>$prior[0]['court'],'venue_id'=>$prior[0]['venue'],'fixture'=>$prior[0]['source']??null]];}$this->assertSame($expected,$subject->venueChanges([101,'no-profile:8'],$at,$venue));}
        };
        foreach(range(0,29) as $index){$venue=$index<10?1:$index%3+1;$calendar->reserveWithRest($venue,'Court 01',$base->copy()->addMinutes(($index*70)%360),45,90,[1,'no-profile:8'],null,$index%4!==0,['fixture_key'=>'individual:'.$index]);$check($calendar);}
        $before=$calendar->fingerprint();$clone=clone $calendar;$clone->reserveWithRest(3,'1',$base,60,90,[101],null,true,['fixture_key'=>'individual:clone']);$check($clone);$check($calendar);$this->assertSame($before,$calendar->fingerprint());
    }

}
