<?php
namespace Tests\Feature\Draw;

use Tests\TestCase;

class EventThreeDayDivisionSetupTest extends TestCase
{
    private function renderSetup(array $draft = [], array $pools = []): string
    {
        return view('backend.schedule.partials.event-three-day-setup', [
            'teamPlanning'=>false,'programmeDayCount'=>3,'programmeDates'=>['2026-12-04','2026-12-05','2026-12-06'],
            'draws'=>collect([['id'=>1,'name'=>'Under 11 Boys','programme_age'=>'monrad:11','court_allocations'=>$pools[1]??[]],
                ['id'=>2,'name'=>'Under 11 Girls','programme_age'=>'monrad:11','court_allocations'=>$pools[2]??[]]]),
            'venues'=>collect([['id'=>7,'name'=>'Shared venue','courts'=>2,'court_list'=>[['label'=>'1'],['label'=>'2']]]]),
            'scheduleDraft'=>$draft+['duration'=>30,'player_rest'=>15,'court_gap'=>0],
        ])->render();
    }

    private function checked(string $html, int $draw): array
    {
        $document = new \DOMDocument();
        @$document->loadHTML($html);
        $nodes = (new \DOMXPath($document))->query('//fieldset[@data-event-division="'.$draw.'"]//input[@data-event-court and @checked]');
        return array_map(fn ($node) => $node->getAttribute('value'), iterator_to_array($nodes));
    }

    public function test_legacy_age_pools_prefill_both_divisions_but_current_draw_allocations_win(): void
    {
        $legacy=['event_three_day_age_courts'=>[['age'=>11,'court_allocations'=>[['venue_id'=>7,'court_labels'=>['1']]]]]];
        $html=$this->renderSetup($legacy);
        $this->assertSame(['1'],$this->checked($html,1));
        $this->assertSame(['1'],$this->checked($html,2));
        $html=$this->renderSetup($legacy,[1=>[7=>['2']],2=>[7=>['1']]]);
        $this->assertSame(['2'],$this->checked($html,1));
        $this->assertSame(['1'],$this->checked($html,2));
        $roundHtml=$this->renderSetup($legacy+['round_venue_setups'=>[['draw_id'=>1,'court_allocations'=>[['venue_id'=>7,'court_labels'=>['2']]]]]]);
        $this->assertSame(['2'],$this->checked($roundHtml,1));
        $this->assertSame(['1'],$this->checked($roundHtml,2));
        $directory=storage_path('framework/testing/event-three-day');
        if(!is_dir($directory)) mkdir($directory,0777,true);
        file_put_contents($directory.'/division-setup.html',$html);
    }

    public function test_saved_independent_pools_and_explicit_empty_override_legacy_and_current_defaults(): void
    {
        $html=$this->renderSetup(['event_three_day_draw_courts'=>[
            ['draw_id'=>1,'court_allocations'=>[]],['draw_id'=>2,'court_allocations'=>[['venue_id'=>7,'court_labels'=>['2']]]]],
            'event_three_day_age_courts'=>[['age'=>11,'court_allocations'=>[['venue_id'=>7,'court_labels'=>['1']]]]]], [1=>[7=>['1']],2=>[7=>['1']]]);
        $this->assertSame([],$this->checked($html,1));
        $this->assertSame(['2'],$this->checked($html,2));
        $this->assertStringContainsString('All courts at Shared venue for Under 11 Boys',$html);
        $this->assertStringContainsString('All courts at Shared venue for Under 11 Girls',$html);
    }
}
