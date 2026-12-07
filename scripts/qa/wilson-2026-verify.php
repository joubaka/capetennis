<?php
if(PHP_SAPI!=='cli')throw new RuntimeException('CLI only');
use Illuminate\Support\Facades\DB;
use Illuminate\Http\Request;
use App\Models\{Event,Draw,Fixture,User};
use App\Http\Controllers\Backend\RoundRobinController;
use App\Services\Draw\{IndividualScoreRevision,AutomaticPlayoffPreparationService};
[$app]=require __DIR__.'/wilson-2026-bootstrap.php';
$path=dirname(__DIR__,2).'/storage/app/private/wilson-2026-rehearsal/report.json';$report=json_decode(file_get_contents($path),true,512,JSON_THROW_ON_ERROR);
if($report['status']!=='created and scheduled')throw new RuntimeException('Requires successful rehearsal');
$event=Event::findOrFail($report['test_event_id']);if(!str_starts_with($event->name,'[LOCAL WILSON 2026 TEST]')||$event->published||$event->results_published)throw new RuntimeException('Private rehearsal only');
$actor=User::role('super-user')->firstOrFail();auth()->login($actor);
$req=function(array $data=[])use($app,$actor){$r=Request::create('http://127.0.0.1:8091/rehearsal','POST',$data,[],[],['HTTP_ACCEPT'=>'application/json']);$r->setUserResolver(fn()=>$actor);$r->setLaravelSession(app('session')->driver());$app->instance('request',$r);return $r;};
$checks=[];$errors=[];$scoreCount=0;
$bookingsBefore=DB::table('order_of_plays')->whereIn('draw_id',$report['draw_ids'])->orderBy('id')->get();
DB::beginTransaction();
foreach(Draw::whereIn('id',$report['draw_ids'])->get() as $draw){
try{
$before=$draw->drawFixtures()->orderBy('id')->pluck('id')->all();$prepared=app(AutomaticPlayoffPreparationService::class)->prepare($draw);if($prepared!==0||$before!==$draw->drawFixtures()->orderBy('id')->pluck('id')->all())throw new RuntimeException('Preparation not idempotent');
$save=function(Fixture $f)use($req,&$scoreCount){$f=$f->fresh();$set=(int)$f->registration1_id<(int)$f->registration2_id?'6-0':'0-6';$response=app(RoundRobinController::class)->saveScore($req(['sets'=>[$set],'score_revision'=>app(IndividualScoreRevision::class)->forFixture($f)]),$f->id);if($response->getStatusCode()!==200)throw new RuntimeException('Score rejected '.$f->id.':'.$response->getContent());$scoreCount++;};
foreach($draw->drawFixtures()->where('stage','RR')->orderBy('id')->get()as$f)$save($f);
$reviewResponse=app(RoundRobinController::class)->progressReview($draw->fresh());if($reviewResponse->getStatusCode()!==200)throw new RuntimeException('Progress review:'.$reviewResponse->getContent());$review=$reviewResponse->getData(true)['review'];
$payload=['confirmed_group_ids'=>array_column($review['groups'],'id'),'standings_snapshot'=>$review['snapshot']];
$response=app(RoundRobinController::class)->progress($req($payload),$draw->fresh());if($response->getStatusCode()!==200)throw new RuntimeException('Progress:'.$response->getContent());
$opening=$draw->drawFixtures()->where('stage','MAIN')->where('round',1)->get();$qualifiers=$opening->flatMap(fn($f)=>[$f->registration1_id,$f->registration2_id]);if($qualifiers->filter()->unique()->count()!==8)throw new RuntimeException('Eight distinct qualifiers missing');
$response=app(RoundRobinController::class)->progress($req($payload),$draw->fresh());if($response->getStatusCode()!==200||$before!==$draw->drawFixtures()->orderBy('id')->pluck('id')->all())throw new RuntimeException('Progression retry not idempotent');
$expected=collect($review['groups'])->flatMap(fn($g)=>array_slice($g['standings'],0,2))->pluck('registration_id')->sort()->values()->all();if($expected!==$qualifiers->map(fn($v)=>(int)$v)->sort()->values()->all())throw new RuntimeException('Qualifier set differs from top two standings');
for($pass=0;$pass<12;$pass++){$ready=$draw->drawFixtures()->where('stage','MAIN')->whereNull('winner_registration')->whereNotNull('registration1_id')->whereNotNull('registration2_id')->orderBy('round')->get();if($ready->isEmpty())break;foreach($ready as$f)$save($f);}
if($draw->drawFixtures()->whereNull('winner_registration')->exists())throw new RuntimeException('Incomplete synthetic scoring');$checks[]=['draw_id'=>$draw->id,'qualifier_count'=>8,'preparation_idempotent'=>true,'progression_idempotent'=>true,'fixture_ids_preserved'=>true,'all_matches_scored'=>$draw->drawFixtures()->whereNull('winner_registration')->count()===0];
}catch(Throwable$e){$errors[]=['draw_id'=>$draw->id,'error'=>$e->getMessage()];}
}
$after=DB::table('order_of_plays')->whereIn('draw_id',$report['draw_ids'])->orderBy('id')->get();
$report['progression']=['draws'=>$checks,'scores_saved'=>$scoreCount,'errors'=>$errors,'bookings_preserved'=>json_encode($bookingsBefore)===json_encode($after)];
$slots=[];$playerSlots=[];$conflicts=[];$rest=[];$dependencies=[];$fixtures=Fixture::whereIn('draw_id',$report['draw_ids'])->with('registration1.players','registration2.players')->get()->keyBy('id');
foreach($after as$s){$f=$fixtures[$s->fixture_id];$start=strtotime($s->time);$end=$start+60*(int)$s->duration_minutes;$slots[$s->fixture_id]=[$start,$end];foreach([$f->registration1,$f->registration2]as$r)foreach($r?->players??[]as$p)$playerSlots[$p->id][]=[$start,$end,$f->id];}
foreach($after as$i=>$a)foreach($after as$j=>$b)if($j>$i&&(int)$a->venue_id===(int)$b->venue_id&&(string)$a->court===(string)$b->court&&$slots[$a->fixture_id][0]<$slots[$b->fixture_id][1]&&$slots[$b->fixture_id][0]<$slots[$a->fixture_id][1])$conflicts[]=[$a->fixture_id,$b->fixture_id];
foreach($playerSlots as$player=>$rows){usort($rows,fn($a,$b)=>$a[0]<=>$b[0]);for($i=1;$i<count($rows);$i++)if($rows[$i][0]<$rows[$i-1][1]+900)$rest[]=[$rows[$i-1][2],$rows[$i][2]];}
foreach($fixtures as$f){foreach([$f->parent_fixture_id,$f->loser_parent_fixture_id]as$parent)if($parent&&isset($slots[$parent],$slots[$f->id])&&$slots[$parent][0]<$slots[$f->id][1]+900)$dependencies[]=[$f->id,$parent];if($f->stage==='MAIN'&&(int)$f->round===1){$rr=$fixtures->where('draw_id',$f->draw_id)->where('stage','RR');$latest=$rr->max(fn($g)=>$slots[$g->id][1]??0);if($slots[$f->id][0]<$latest+900)$dependencies[]=['group_cutoff',$f->id];}}
$report['schedule_audit']=['court_conflicts'=>$conflicts,'player_rest_violations'=>$rest,'feeder_violations'=>$dependencies,'checked_bookings'=>$after->count(),'duration_minutes'=>30,'player_rest_minutes'=>15];
$config=DB::connection()->getConfig();$config['database']='ct';config(['database.connections.wilson_source'=>$config]);$source=DB::connection('wilson_source');$source->statement('SET TRANSACTION READ ONLY');$source->beginTransaction();
try{$ces=$source->table('category_events')->where('event_id',230)->pluck('id');$ds=$source->table('draws')->where('event_id',230)->pluck('id');$fs=$source->table('fixtures')->whereIn('draw_id',$ds)->pluck('id');$sourceAfter=['entries_sha256'=>hash('sha256',json_encode($source->table('category_event_registrations')->whereIn('category_event_id',$ces)->orderBy('id')->get())),'draws_sha256'=>hash('sha256',json_encode($source->table('draws')->whereIn('id',$ds)->orderBy('id')->get())),'fixtures_sha256'=>hash('sha256',json_encode($source->table('fixtures')->whereIn('id',$fs)->orderBy('id')->get())),'results_sha256'=>hash('sha256',json_encode($source->table('fixture_results')->whereIn('fixture_id',$fs)->orderBy('id')->get())),'bookings_sha256'=>hash('sha256',json_encode($source->table('order_of_plays')->whereIn('fixture_id',$fs)->orderBy('id')->get()))];$nullCount=$source->table('category_event_registrations')->whereIn('category_event_id',$ces)->where('payment_status_id',1)->whereNull('withdrawn_at')->whereNull('deleted_at')->whereNull('status')->count();$report['excluded_null_status_paid_entries']=$nullCount;}finally{$source->rollBack();}
$report['source_after']=$sourceAfter;$report['source_unchanged']=$report['source_before']===$sourceAfter;$report['status']=!$errors&&!$conflicts&&!$rest&&!$dependencies&&$report['source_unchanged']&&$report['progression']['bookings_preserved']?'verified':'completed with findings';
DB::rollBack();$report['synthetic_scoring_rolled_back']=true;$report['saved_test_draw_state']='unscored and scheduled';
file_put_contents($path,json_encode($report,JSON_PRETTY_PRINT|JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR));echo json_encode(['status'=>$report['status'],'progression'=>$report['progression'],'schedule_audit'=>$report['schedule_audit'],'source_unchanged'=>$report['source_unchanged'],'excluded_null_status_paid_entries'=>$report['excluded_null_status_paid_entries']],JSON_PRETTY_PRINT);



