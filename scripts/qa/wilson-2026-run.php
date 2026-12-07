<?php
if(PHP_SAPI!=='cli')throw new RuntimeException('CLI only');
/** CLI-only isolated rehearsal using local source event 230. No outbound operations. */
use App\Models\{Event,Category,CategoryEvent,Player,User,Draw,Venue,Fixture};
use Illuminate\Support\Facades\DB;
use Illuminate\Http\Request;
use App\Http\Controllers\Backend\{DrawController,RoundRobinController};
use App\Services\Draw\{GroupAssignmentService,RoundRobinRebuildService,IndividualScoreRevision};
use App\Services\Scheduling\EventVenueScheduleService;
use App\Domain\Entries\Services\EntryService;
[$app]=require __DIR__.'/wilson-2026-bootstrap.php';
if(PHP_SAPI!=='cli') throw new RuntimeException('CLI only');
$config=DB::connection()->getConfig();$config['database']='ct';config(['database.connections.wilson_source'=>$config]);
$source=DB::connection('wilson_source');
if($source->getDatabaseName()!=='ct'||!in_array($source->getConfig('host'),['127.0.0.1','localhost','::1'])) throw new RuntimeException('Local source only');
$root=dirname(__DIR__,2).'/storage/app/private/wilson-2026-rehearsal';
$source->statement('SET TRANSACTION READ ONLY');$source->beginTransaction();
try {
$eventSource=$source->table('events')->where('id',230)->first(['id','name','start_date','end_date','eventType']);
if(!$eventSource||$eventSource->name!=='Cavaliers Junior Wilson Paarl Tournament 2026')throw new RuntimeException('Source identity mismatch');
$ces=$source->table('category_events as ce')->join('categories as c','c.id','=','ce.category_id')->where('ce.event_id',230)->get(['ce.id','c.name']);
$entries=$source->table('category_event_registrations as e')->join('category_events as ce','ce.id','=','e.category_event_id')->join('player_registrations as pr','pr.registration_id','=','e.registration_id')->join('players as p','p.id','=','pr.player_id')->where('ce.event_id',230)->where('e.payment_status_id',1)->where(fn($q)=>$q->whereNull('e.status')->orWhere('e.status','!=','pending_checkout'))->whereNull('e.withdrawn_at')->whereNull('e.deleted_at')->where(fn($q)=>$q->whereNull('e.status')->orWhere('e.status','not like','%withdrawn%'))->get(['e.id','e.category_event_id','e.registration_id','p.id as player_id','p.name','p.surname','p.gender','p.dateOfBirth']);
$sourceDrawIds=$source->table('draws')->where('event_id',230)->pluck('id');
$sourceFixtureIds=$source->table('fixtures')->whereIn('draw_id',$sourceDrawIds)->pluck('id');
$before=['entries_sha256'=>hash('sha256',json_encode($source->table('category_event_registrations')->whereIn('category_event_id',$ces->pluck('id'))->orderBy('id')->get())), 'draws_sha256'=>hash('sha256',json_encode($source->table('draws')->whereIn('id',$sourceDrawIds)->orderBy('id')->get())), 'fixtures_sha256'=>hash('sha256',json_encode($source->table('fixtures')->whereIn('id',$sourceFixtureIds)->orderBy('id')->get())), 'results_sha256'=>hash('sha256',json_encode($source->table('fixture_results')->whereIn('fixture_id',$sourceFixtureIds)->orderBy('id')->get())), 'bookings_sha256'=>hash('sha256',json_encode($source->table('order_of_plays')->whereIn('fixture_id',$sourceFixtureIds)->orderBy('id')->get()))];
}finally{$source->rollBack();}
$report=['source_event_id'=>230,'source_name'=>$eventSource->name,'database'=>'ct_wilson_2026_rehearsal','eligible_entries'=>$entries->count(),'source_before'=>$before,'cohorts'=>[],'errors'=>[]];
$actor=User::role('super-user')->firstOrFail();auth()->login($actor);
$req=function(array $data=[])use($app,$actor){$r=Request::create('http://127.0.0.1:8091/rehearsal','POST',$data,[],[],['HTTP_ACCEPT'=>'application/json']);$r->setUserResolver(fn()=>$actor);$r->setLaravelSession(app('session')->driver());$app->instance('request',$r);return $r;};
$assert=function($test,$message){if(!$test)throw new RuntimeException($message);};
$eventName='[LOCAL WILSON 2026 TEST] RR to playoffs of 8 '.date('Ymd-His');
$nonTransactional=DB::table('information_schema.tables')->where('TABLE_SCHEMA','ct_wilson_2026_rehearsal')->where('TABLE_TYPE','BASE TABLE')->where('ENGINE','!=','InnoDB')->pluck('TABLE_NAME')->all();
$report['non_innodb_tables']=$nonTransactional;
if($nonTransactional)throw new RuntimeException('Nontransactional rehearsal tables: '.implode(',',$nonTransactional));
DB::beginTransaction();
try{
$event=Event::create(['name'=>$eventName,'information'=>'<p>PRIVATE LOCAL REHEARSAL. Synthetic test results; never publish.</p>','eventType'=>6,'start_date'=>'2026-12-12','end_date'=>'2026-12-13','entryFee'=>0,'deadline'=>0,'email'=>'rehearsal@example.invalid','organizer'=>'LOCAL TEST','logo'=>'','status'=>'active','published'=>false,'results_published'=>false,'result_notifications_enabled'=>false,'result_auto_refresh_enabled'=>false,'signUp'=>false]);
$report['test_event_id']=$event->id;
$venue=Venue::forceCreate(['name'=>'LOCAL Wilson rehearsal courts','num_courts'=>16]);$event->venues()->attach($venue->id,['num_courts'=>16]);
$draws=[];$playerMap=[];
foreach($ces as $ce){
$cohort=$entries->where('category_event_id',$ce->id)->unique('player_id')->values();
$summary=['source_category_event_id'=>$ce->id,'category'=>$ce->name,'eligible_players'=>$cohort->count()];
if($cohort->count()<8){$report['cohorts'][]=$summary+['status'=>'skipped: fewer than eight eligible entrants'];continue;}
$category=Category::create(['name'=>$ce->name,'Fee'=>0]);$newCe=CategoryEvent::create(['event_id'=>$event->id,'category_id'=>$category->id,'entry_fee'=>0,'ordering'=>0,'entry_limit'=>null,'nominations_published'=>false]);
$regIds=[];
foreach($cohort as $person){if(!isset($playerMap[$person->player_id]))$playerMap[$person->player_id]=Player::create(['name'=>$person->name,'surname'=>$person->surname,'gender'=>$person->gender,'dateOfBirth'=>$person->dateOfBirth,'email'=>'','cellNr'=>'','userId'=>0,'profile_complete'=>false])->id;
$entry=app(EntryService::class)->addPlayerAsAdmin($newCe,$playerMap[$person->player_id],$actor);$regIds[]=$entry->registration_id;}
app(DrawController::class)->generate($req(['category_event_id'=>$newCe->id,'draw_name'=>'LOCAL TEST '.$ce->name,'draw_type'=>6]));
$draw=Draw::where('category_event_id',$newCe->id)->sole();
app(DrawController::class)->addPlayers($req(['players'=>$regIds]),$draw);
$draw->settings()->create(['workflow'=>'round_robin_playoffs','boxes'=>4,'playoff_size'=>8,'num_sets'=>1,'score_format'=>'one_full_set','match_duration_minutes'=>30,'changeover_minutes'=>0,'playoff_config'=>[['slug'=>'MAIN','name'=>'Championship 1–8','size'=>8,'positions'=>[1,2],'enabled'=>true]]]);
$groups=[];for($i=0;$i<4;$i++)$groups[$i]=$draw->groups()->create(['name'=>chr(65+$i),'round_robin_phase'=>1]);
$assignments=[];foreach($regIds as $i=>$id){$cycle=intdiv($i,4);$slot=$cycle%2===0?$i%4:3-$i%4;$assignments[$slot][]=$id;}
$payload=[];foreach($groups as $i=>$group)$payload[]=['group_id'=>$group->id,'registration_ids'=>$assignments[$i]];
app(GroupAssignmentService::class)->save($draw,['groups'=>$payload,'revision'=>app(GroupAssignmentService::class)->revision($draw)]);
$response=app(RoundRobinController::class)->regenerateRR($req(['revision'=>app(GroupAssignmentService::class)->revision($draw),'rebuild_revision'=>app(RoundRobinRebuildService::class)->revision($draw)]),$draw);
$assert($response->getStatusCode()===200,'RR generation failed: '.$response->getContent());
$expected=array_sum(array_map(fn($ids)=>count($ids)*(count($ids)-1)/2,$assignments));
$rr=$draw->drawFixtures()->where('stage','RR')->get();$assert($rr->count()===$expected,'RR count mismatch');
$pairs=$rr->map(function($f){$p=[$f->registration1_id,$f->registration2_id];sort($p);return $f->draw_group_id.':'.implode(':',$p);})->all();$assert(count($pairs)===count(array_unique($pairs)),'Repeated RR pair');
$main=$draw->drawFixtures()->where('stage','MAIN')->get();$assert($main->where('round',1)->count()===4,'Expected four quarterfinals');
$draw->venues()->attach($venue->id,['num_courts'=>16]);$draws[]=$draw;
$report['cohorts'][]=$summary+['status'=>'created','draw_id'=>$draw->id,'groups'=>array_map('count',$assignments),'rr_matches'=>$rr->count(),'playoff_matches'=>$main->count(),'opening_playoff_slots'=>8];
}
$assert(count($draws)>0,'No suitable cohorts');
$service=app(EventVenueScheduleService::class);$ids=array_map(fn($d)=>$d->id,$draws);
$options=['day_batch'=>true,'full_day_scope'=>'2026-12-12','start'=>'2026-12-12 08:00','end'=>'2026-12-12 22:00','draw_ids'=>$ids,'draw_order'=>$ids,'draw_order_mode'=>'mixed','draw_rounds'=>array_map(fn($d)=>['draw_id'=>$d->id,'rounds'=>$service->availableDrawRounds(collect([$d->fresh()]),true)[$d->id]],$draws),'selected_fixture_keys'=>Fixture::whereIn('draw_id',$ids)->pluck('id')->map(fn($id)=>'individual:'.$id)->all(),'venue_ids'=>[$venue->id],'day_court_labels'=>[$venue->id=>array_map('strval',range(1,16))],'duration'=>30,'player_rest'=>15,'court_gap'=>0];
$report['scheduling_preview']=[];$saved=0;
foreach(['2026-12-12'=>'RR','2026-12-13'=>'MAIN']as$day=>$stage){
$options['full_day_scope']=$day;$options['start']=$day.' 08:00';$options['end']=$day.' 18:00';
$options['selected_fixture_keys']=Fixture::whereIn('draw_id',$ids)->where('stage',$stage)->pluck('id')->map(fn($id)=>'individual:'.$id)->all();
$options['draw_rounds']=array_map(function($d)use($service,$options){$rounds=[];foreach($service->dayRoundDetails($d->fresh())as$round=>$groups){$keys=collect($groups)->flatMap(fn($g)=>$g['matches'])->pluck('key');if($keys->intersect($options['selected_fixture_keys'])->isNotEmpty())$rounds[]=(int)$round;}return ['draw_id'=>$d->id,'rounds'=>$rounds];},$draws);
$preview=$service->preview($event,$options);$report['scheduling_preview'][$day]=['stage'=>$stage,'matches'=>count($preview['matches']),'unscheduled'=>$preview['unscheduled']];
$assert(count($preview['unscheduled'])===0,'Unscheduled matches remain on '.$day);
$service->apply($event,$options,$preview['revision'],$preview);$saved+=count($preview['matches']);
}
$report['saved_bookings']=DB::table('order_of_plays')->whereIn('draw_id',$ids)->count();
$assert($report['saved_bookings']===$saved,'Booking count mismatch');$report['draw_ids']=$ids;$report['venue_id']=$venue->id;$report['schedule_options']=$options;$report['status']='created and scheduled';
DB::commit();
}catch(Throwable $e){DB::rollBack();$report['errors'][]=get_class($e).': '.$e->getMessage();$report['status']='failed and rolled back';}
file_put_contents($root.'/report.json',json_encode($report,JSON_PRETTY_PRINT|JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR));
echo json_encode($report,JSON_PRETTY_PRINT|JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR);




