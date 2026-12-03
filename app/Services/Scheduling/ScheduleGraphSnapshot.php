<?php
namespace App\Services\Scheduling;

use App\Models\{Draw, Event};
use App\Services\Draw\FlexibleMonradService;
use Illuminate\Support\Facades\DB;

/** Scalar match projections only; authorization and live calendars are never cached. */
final class ScheduleGraphSnapshot
{
    public function __construct(private array $matches = []) {}

    public function matches(Draw $draw): array
    {
        return $this->matches[$draw->id] ??= (array)app(FlexibleMonradService::class)->state($draw)['matches'];
    }

    public function export(array $drawIds): array
    {
        return json_decode(json_encode(array_intersect_key($this->matches,array_fill_keys($drawIds,true)),JSON_THROW_ON_ERROR),true,512,JSON_THROW_ON_ERROR);
    }

    public static function run(array $matches, callable $work): array
    {
        $previous=app()->bound(self::class)?app(self::class):null;
        $snapshot=new self($matches);app()->instance(self::class,$snapshot);
        try { return $work($snapshot); }
        finally { app()->forgetInstance(self::class);if($previous)app()->instance(self::class,$previous); }
    }

    /** Fresh bounded raw evidence for every input used by the cached match projection. */
    public static function evidence(Event $event): array
    {
        $draws=DB::table('draws')->where('event_id',$event->id)->orderBy('id')->get();$ids=$draws->pluck('id')->all();
        $categories=DB::table('category_events')->whereIn('id',$draws->pluck('category_event_id')->filter())->orderBy('id')->get();
        $fixtures=DB::table('fixtures')->whereIn('draw_id',$ids)->orderBy('id')->get();
        if($fixtures->count()>20000)throw new \InvalidArgumentException('The event is too large for one generated preview.');
        $graphs=DB::table('flexible_monrad_draws')->whereIn('draw_id',$ids)->orderBy('draw_id')->get();
        $entries=DB::table('category_event_registrations')->whereIn('category_event_id',$categories->pluck('id'))->orderBy('category_event_id')->orderBy('registration_id')->get();
        $assignments=DB::table('draw_registrations')->whereIn('draw_id',$ids)->orderBy('draw_id')->orderBy('registration_id')->get();
        $registrations=$entries->pluck('registration_id')->merge($assignments->pluck('registration_id'))->merge($fixtures->pluck('registration1_id'))->merge($fixtures->pluck('registration2_id'));
        foreach($graphs as $record){$graph=json_decode($record->graph??'[]',true)?:[];$draft=json_decode($record->draft??'[]',true)?:[];$registrations=$registrations->merge($graph['players']??[])->merge($draft['additional_registration_ids']??[]);}
        $aliases=DB::table('registrations')->whereIn('competition_replacement->draw_id',$ids)->pluck('id');
        $registrationRows=DB::table('registrations')->whereIn('id',$registrations->merge($aliases)->filter()->unique())->orderBy('id')->get();
        $sources=$registrationRows->map(fn($row)=>json_decode($row->competition_replacement??'null',true)['source_registration_id']??null)->filter();
        $registrationRows=DB::table('registrations')->whereIn('id',$registrationRows->pluck('id')->merge($sources)->unique())->orderBy('id')->get();
        $memberships=DB::table('player_registrations')->whereIn('registration_id',$registrationRows->pluck('id'))->orderBy('registration_id')->orderBy('player_id')->get();
        $allAssignments=DB::table('draw_registrations')->whereIn('registration_id',$registrationRows->pluck('id'))->orderBy('draw_id')->orderBy('registration_id')->get();
        $state=['event'=>DB::table('events')->where('id',$event->id)->first(),'draws'=>$draws->all(),'categories'=>$categories->all(),
            'fixtures'=>$fixtures->all(),'graphs'=>$graphs->all(),'settings'=>DB::table('draw_settings')->whereIn('draw_id',$ids)->orderBy('draw_id')->get()->all(),
            'registrations'=>$registrationRows->all(),'entries'=>DB::table('category_event_registrations')->whereIn('registration_id',$registrationRows->pluck('id'))->orderBy('category_event_id')->orderBy('registration_id')->get()->all(),
            'assignments'=>$allAssignments->all(),'related_draws'=>DB::table('draws')->whereIn('id',$allAssignments->pluck('draw_id'))->orderBy('id')->get()->all(),
            'memberships'=>$memberships->all(),'players'=>DB::table('players')->whereIn('id',$memberships->pluck('player_id'))->orderBy('id')->get()->all(),
            'results'=>DB::table('fixture_results')->whereIn('fixture_id',$fixtures->pluck('id'))->orderBy('fixture_id')->orderBy('id')->get()->all(),
            'bookings'=>DB::table('order_of_plays')->whereIn('fixture_id',$fixtures->pluck('id'))->orderBy('fixture_id')->get()->all()];
        return ['revision'=>hash('sha256',json_encode($state,JSON_THROW_ON_ERROR)),'draw_ids'=>$ids];
    }
}
