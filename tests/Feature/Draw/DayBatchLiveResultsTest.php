<?php

namespace Tests\Feature\Draw;

use App\Models\{CategoryEvent, Draw, Event, Fixture, OrderOfPlay, Player, Registration, User, Venue};
use App\Services\Draw\FlexibleMonradService;
use App\Services\Scheduling\EventVenueScheduleService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\{Cache, DB};
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class DayBatchLiveResultsTest extends TestCase
{
    use RefreshDatabase;

    private function context(int $size = 4, int $drawCount = 1, int $selectedPerDraw = 2): array
    {
        $event = Event::factory()->create(['start_date'=>'2026-12-05','end_date'=>'2026-12-06']);
        $venue = Venue::forceCreate(['name'=>'Fictional six courts']);
        $event->venues()->attach($venue->id,['num_courts'=>6]);
        Role::findOrCreate('admin','web');
        $actor = User::factory()->create()->assignRole('admin');
        DB::table('event_admins')->insert(['event_id'=>$event->id,'user_id'=>$actor->id]);
        $this->actingAs($actor);
        $draws = collect(); $selected = []; $earlier = [];
        $monrad = app(FlexibleMonradService::class);
        for ($i=0;$i<$drawCount;$i++) {
            $category = CategoryEvent::factory()->create(['event_id'=>$event->id]);
            $draw = Draw::factory()->create(['event_id'=>$event->id,'category_event_id'=>$category->id,'drawName'=>'Fictional draw '.$i]);
            $draw->settings()->create(['workflow'=>'custom_monrad','num_sets'=>1]);
            $draw->venues()->attach($venue->id,['num_courts'=>6]);
            $slots = [];
            foreach (Registration::factory()->count($size)->create() as $index=>$registration) {
                $registration->categoryEvents()->attach($category->id,['status'=>'registered','payment_status_id'=>1]);
                $registration->players()->attach(Player::factory()->create()->id);
                $slots[strtr(str_pad(decbin($index),(int)log($size,2),'0',STR_PAD_LEFT),['0'=>'a','1'=>'b'])] = ['type'=>'player','id'=>$registration->id];
            }
            $monrad->save($draw,['size'=>$size,'slots'=>$slots],0);
            $record = $monrad->generate($draw,1);
            $fixtures = Fixture::whereIn('id',array_values($record->fixture_map))->orderBy('match_nr')->get();
            $chosen = $fixtures->take(-$selectedPerDraw);
            $selected = array_merge($selected,$chosen->pluck('id')->all());
            foreach ($fixtures->diff($chosen)->values() as $index=>$fixture) {
                OrderOfPlay::create(['fixture_id'=>$fixture->id,'draw_id'=>$draw->id,'venue_id'=>$venue->id,
                    'time'=>now()->setDate(2026,12,5)->startOfDay()->addHours(8)->addMinutes(intdiv($index,6)*75)->toDateTimeString(),
                    'court'=>(string)($index%6+1),'duration_minutes'=>60,'gap_minutes'=>0]);
                $earlier[] = $fixture;
            }
            $draws->push($draw);
        }
        $service = app(EventVenueScheduleService::class);
        $options = ['day_batch'=>true,'full_day_scope'=>'2026-12-06','start'=>'2026-12-06 08:00','end'=>'2026-12-06 22:00',
            'draw_ids'=>$draws->pluck('id')->all(),'draw_order'=>$draws->pluck('id')->all(),'draw_order_mode'=>'mixed',
            'draw_rounds'=>$draws->map(fn($draw)=>['draw_id'=>$draw->id,'rounds'=>array_values(array_unique(array_intersect_key($service->programmeFixtureRounds($draw),array_flip($selected))))])->all(),
            'selected_fixture_keys'=>array_map(fn($id)=>'individual:'.$id,$selected),'venue_ids'=>[$venue->id],
            'day_court_labels'=>[$venue->id=>['1','2','3','4','5','6']],'duration'=>60,'wave_minutes'=>90,'player_rest'=>30,'court_gap'=>0,'reschedule_existing'=>false];
        return [$event,$draws,$venue,$earlier,$selected,$options];
    }

    private function tuples(array $matches): array
    {
        return collect($matches)->map(fn($row)=>[$row['fixture_id'],$row['draw_id'],$row['scheduled_at'],(int)$row['venue_id'],(string)$row['court'],(int)$row['duration'],(int)$row['court_gap']])->sortBy(0)->values()->all();
    }

    public function test_exact_twenty_eight_reviewed_slots_survive_routine_results_without_changing_today(): void
    {
        [$event,$draws,$venue,$earlier,$selected,$options] = $this->context(32,2,14);
        $service = app(EventVenueScheduleService::class);
        $preview = $service->preview($event,$options);
        $this->assertCount(28,$preview['matches']);
        $this->assertSame([],$preview['unscheduled']);
        $today = DB::table('order_of_plays')->whereDate('time','2026-12-05')->orderBy('id')->get()->toJson();
        $source = $earlier[0];
        $monrad = app(FlexibleMonradService::class);
        $monrad->score($draws[0],$source->id,[[6,2]],$draws[0]->flexibleMonrad()->value('revision'),false);
        $scores = DB::table('fixture_results')->orderBy('id')->get()->toJson();
        $this->assertSame(28,$service->apply($event,$options,$preview['revision'])['count']);
        $saved = OrderOfPlay::whereIn('fixture_id',$selected)->get()->map(fn($slot)=>['fixture_id'=>$slot->fixture_id,'draw_id'=>$slot->draw_id,'scheduled_at'=>$slot->time,'venue_id'=>$slot->venue_id,'court'=>$slot->court,'duration'=>$slot->duration_minutes,'court_gap'=>$slot->gap_minutes])->all();
        $this->assertSame($this->tuples($preview['matches']),$this->tuples($saved));
        $this->assertSame($today,DB::table('order_of_plays')->whereDate('time','2026-12-05')->orderBy('id')->get()->toJson());
        $this->assertSame($scores,DB::table('fixture_results')->orderBy('id')->get()->toJson());
        $this->assertDatabaseCount('published_schedule_assignments',0);
        $this->expectException(\InvalidArgumentException::class);
        $service->apply($event,$options,$preview['revision']);
    }

    public function test_selected_started_fixture_rejects_atomically(): void
    {
        foreach ([2,1] as $status) {
        [$event,$draws,$venue,$earlier,$selected,$options] = $this->context();
        $service=app(EventVenueScheduleService::class); $preview=$service->preview($event,$options);
        Fixture::whereKey($selected[0])->update(['match_status'=>$status]);
        try { $service->apply($event,$options,$preview['revision']); $this->fail('Started match must reject'); }
        catch (\InvalidArgumentException $error) { $this->assertStringContainsString('started',$error->getMessage()); }
        $this->assertSame(0,OrderOfPlay::whereIn('fixture_id',$selected)->count());
        }
    }

    public function test_http_preview_accepts_same_winner_correction_and_keeps_reviewed_times(): void
    {
        [$event,$draws,$venue,$earlier,$selected,$options]=$this->context();
        $preview=$this->postJson(route('backend.event-venue-schedule.preview',$event),$options)->assertOk()->json();
        $monrad=app(FlexibleMonradService::class);
        foreach ([[6,2],[6,3]] as $score) $monrad->score($draws[0],$earlier[0]->id,[$score],$draws[0]->flexibleMonrad()->value('revision'),false);
        $this->postJson(route('backend.event-venue-schedule.apply',$event),$options+['revision'=>$preview['revision']])->assertOk()->assertJsonPath('count',2);
        foreach ($preview['matches'] as $row) $this->assertDatabaseHas('order_of_plays',['fixture_id'=>$row['fixture_id'],'time'=>$row['scheduled_at'],'court'=>$row['court'],'venue_id'=>$row['venue_id']]);
    }

    public function test_result_in_another_event_draw_does_not_invalidate_new_slots(): void
    {
        [$event,$draws,$venue,$earlier,$selected,$options]=$this->context(4,2);
        $options['draw_ids']=$options['draw_order']=[$draws[0]->id];
        $options['draw_rounds']=[$options['draw_rounds'][0]];
        $options['selected_fixture_keys']=array_slice($options['selected_fixture_keys'],0,2);
        $service=app(EventVenueScheduleService::class); $preview=$service->preview($event,$options);
        app(FlexibleMonradService::class)->score($draws[1],$earlier[2]->id,[[6,2]],$draws[1]->flexibleMonrad()->value('revision'),false);
        $this->assertSame(2,$service->apply($event,$options,$preview['revision'])['count']);
    }

    public function test_changed_winner_rechecks_current_players_against_kept_bookings(): void
    {
        [$event,$draws,$venue,$earlier,$selected,$options]=$this->context(4,1,1);
        $monrad=app(FlexibleMonradService::class);
        $source=$earlier[0];
        $monrad->score($draws[0],$source->id,[[6,2]],$draws[0]->flexibleMonrad()->value('revision'),false);
        $other=Draw::factory()->create(['event_id'=>$event->id]);
        $external=Fixture::factory()->create(['draw_id'=>$other->id,'registration1_id'=>$source->registration1_id,'registration2_id'=>Registration::factory()->create()->id]);
        OrderOfPlay::create(['fixture_id'=>$external->id,'draw_id'=>$other->id,'venue_id'=>$venue->id,'court'=>'6','time'=>'2026-12-06 08:00:00','duration_minutes'=>60]);
        $service=app(EventVenueScheduleService::class); $preview=$service->preview($event,$options);
        $this->assertCount(1,$preview['matches']);
        $this->assertSame('2026-12-06 08:00:00',$preview['matches'][0]['scheduled_at']);
        $monrad->score($draws[0],$source->id,[[2,6]],$draws[0]->flexibleMonrad()->value('revision'),false);
        $before=DB::table('order_of_plays')->orderBy('id')->get()->toJson();
        try { $service->apply($event,$options,$preview['revision']); $this->fail('Fresh player conflict must reject'); }
        catch (\InvalidArgumentException $error) { $this->assertStringContainsString('overlaps',$error->getMessage()); }
        $this->assertSame($before,DB::table('order_of_plays')->orderBy('id')->get()->toJson());
    }

    public function test_review_is_actor_options_and_integrity_bound_and_expiry_is_rechecked_under_locks(): void
    {
        foreach (['actor','options','tamper','expired'] as $change) {
            [$event,$draws,$venue,$earlier,$selected,$options]=$this->context();
            $service=app(EventVenueScheduleService::class); $preview=$service->preview($event,$options);
            $key='day-batch-slot-review:'.$event->id.':'.auth()->id().':'.$preview['revision'];
            if ($change==='actor') {
                $other=User::factory()->create()->assignRole('admin');
                DB::table('event_admins')->insert(['event_id'=>$event->id,'user_id'=>$other->id]); $this->actingAs($other);
            }
            if ($change==='options') $options['duration']=61;
            if ($change==='tamper') { $value=Cache::get($key); $value['preview']['matches'][0]['court']='6'; Cache::put($key,$value,1800); }
            try {
                if ($change==='expired') {
                    $review=app(\App\Services\Scheduling\DayBatchSlotReview::class)->retrieve($event,$options,$preview['revision']);
                    $review['expires']=time()-1;
                    app(\App\Services\Scheduling\DayBatchSlotReview::class)->refresh($event,$review);
                } else $service->apply($event,$options,$preview['revision']);
                $this->fail('Invalid review must reject');
            } catch (\InvalidArgumentException $error) { $this->assertStringContainsString('preview',strtolower($error->getMessage())); }
            $this->assertSame(0,OrderOfPlay::whereIn('fixture_id',$selected)->count());
        }
    }

    public function test_root_reassignment_and_changed_bookings_reject(): void
    {
        foreach (['root','booking','rules','topology','absence'] as $change) {
            [$event,$draws,$venue,$earlier,$selected,$options]=$this->context();
            $service=app(EventVenueScheduleService::class); $preview=$service->preview($event,$options);
            if ($change==='root') $earlier[0]->update(['registration1_id'=>Registration::factory()->create()->id]);
            if ($change==='booking') OrderOfPlay::where('fixture_id',$earlier[0]->id)->update(['time'=>'2026-12-05 11:00']);
            if ($change==='rules') $draws[0]->settings()->update(['num_sets'=>3]);
            if ($change==='topology') {
                $record=$draws[0]->flexibleMonrad; $graph=$record->graph;
                $key=array_key_last($graph['nodes']); $graph['nodes'][$key]['sources']=array_reverse($graph['nodes'][$key]['sources']);
                $record->update(['graph'=>$graph]);
            }
            if ($change==='absence') DB::table('event_competition_absences')->insert(['event_id'=>$event->id,'fixture_id'=>$earlier[0]->id,'registration_id'=>$earlier[0]->registration1_id,'user_id'=>auth()->id(),'created_at'=>now(),'updated_at'=>now()]);
            try { $service->apply($event,$options,$preview['revision']); $this->fail('Changed evidence must reject'); }
            catch (\InvalidArgumentException $error) { $this->assertStringContainsString('changed',$error->getMessage()); }
            $this->assertSame(0,OrderOfPlay::whereIn('fixture_id',$selected)->count());
        }
    }
}
