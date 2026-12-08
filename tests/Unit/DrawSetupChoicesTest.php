<?php

namespace Tests\Unit;

use App\Http\Controllers\Backend\DrawSetupController;
use App\Support\DrawSetupChoices;
use Tests\TestCase;

class DrawSetupChoicesTest extends TestCase
{
    public function test_all_supported_workflows_remain_available_once_under_three_families(): void
    {
        $options = DrawSetupController::OPTIONS;
        $families = DrawSetupChoices::families($options);
        $this->assertSame(['round_robin', 'knockout', 'monrad'], array_keys($families));
        $all = [];
        foreach ($families as $family) {
            $keys = array_merge($family['basic'], $family['advanced']);
            $this->assertContains($family['default'], $keys);
            $all = array_merge($all, $keys);
        }
        $this->assertCount(count($options), array_unique($all));
        $this->assertEqualsCanonicalizing(array_keys($options), $all);
    }

    public function test_render_preserves_each_saved_workflow_and_opens_its_advanced_preset(): void
    {
        $options = DrawSetupController::OPTIONS;
        $families = DrawSetupChoices::families($options);
        foreach (array_keys($options) as $saved) {
            $html = view('backend.draw.partials.format-families', ['options' => $options, 'formatFamilies' => $families, 'selectedWorkflow' => $saved])->render();
            $dom = new \DOMDocument;
            @$dom->loadHTML('<?xml encoding="UTF-8">'.$html);
            $xpath = new \DOMXPath($dom);
            $this->assertSame(9, $xpath->query('//input[@name="workflow"]')->length);
            $selected = $xpath->query('//input[@name="workflow" and @checked]');
            $this->assertSame(1, $selected->length);
            $this->assertSame($saved, $selected->item(0)->getAttribute('value'));
            $this->assertTrue($selected->item(0)->hasAttribute('required'));
            foreach ($families as $key => $family) {
                if (in_array($saved, $family['advanced'], true)) {
                    $this->assertSame(1, $xpath->query('//section[@data-format-family-panel="'.$key.'"]/details[@open]')->length);
                }
            }
        }
    }

    public function test_unrecognised_supported_options_are_preserved_instead_of_silently_dropped(): void
    {
        $options = ['existing_custom' => ['Existing custom format', 'Preserve its canonical key.']];
        $families = DrawSetupChoices::families($options);
        $this->assertSame(['other'], array_keys($families));
        $this->assertSame(['existing_custom'], $families['other']['basic']);
    }
}
