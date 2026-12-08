<?php

namespace Tests\Unit;

use App\Models\{Event, EventType};
use App\Support\{EventCapabilities, EventSetupPresentation, EventTypePresentation};
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class EventSetupPresentationTest extends TestCase
{
    #[DataProvider('setups')]
    public function test_labels_explain_setup_without_changing_workflow(int $id, ?int $family, ?string $code, string $name, string $label): void
    {
        $type = (new EventType)->forceFill(compact('id', 'code', 'name') + ['type' => $family]);
        $event = (new Event)->forceFill(['id' => 269, 'eventType' => $id]);
        $event->setRelation('eventTypeModel', $type);
        $event->syncOriginal(); $type->syncOriginal();
        $template = EventTypePresentation::template($event);
        $nominations = EventCapabilities::nominations($event);

        $copy = EventSetupPresentation::forType($type);

        $this->assertSame($label, $copy['label']);
        $this->assertNotEmpty($copy['description']);
        $this->assertSame($copy, EventSetupPresentation::forEvent($event));
        $this->assertFalse($event->isDirty());
        $this->assertFalse($type->isDirty());
        $this->assertSame($template, EventTypePresentation::template($event));
        $this->assertSame($nominations, EventCapabilities::nominations($event));
    }

    public static function setups(): array
    {
        return [
            [1, 1, 'individual', 'Individual', 'Individual tournament — direct registration'],
            [6, 1, 'individual', 'Individual Pdf', 'Individual tournament — direct registration (legacy)'],
            [5, 1, 'individual', 'Cavaliers Trials', 'Selection trials — nominations and roster'],
            [3, 2, 'team', 'team event', 'Team tournament — rosters and fixtures'],
            [4, 2, 'team', 'High School Team', 'High-school team tournament'],
            [7, 2, 'team', 'Platteland Primary Schools', 'Platteland — primary-school teams'],
            [8, 2, 'team', 'Platteland High Schools', 'Platteland — high-school teams'],
            [2, 0, null, 'camp', 'Tennis camp'],
            [9, 1, 'individual', 'ParentChildDoubles', 'Parent–child doubles'],
            [13, 1, 'interprovincial-trials', 'Interpro Trials', 'Interprovincial trials — nominations and invitations'],
            [14, 1, 'masters', 'Masters', 'Masters — qualification and invitations'],
            [12, 1, 'individual', 'Interoro Trials', 'Interoro Trials (legacy setup)'],
            [203, 1, null, 'Custom', 'Individual event — existing setup'],
            [203, 0, null, 'Custom', 'Custom (legacy setup)'],
            [6, 2, null, 'Individual Pdf', 'Team tournament — rosters and fixtures'],
            [6, 3, null, 'Individual Pdf', 'Tennis camp'],
            [6, 1, 'interprovincial-trials', 'Individual Pdf', 'Interprovincial trials — nominations and invitations'],
        ];
    }

    public function test_selector_retains_exact_values_and_selected_legacy_option_with_explanation(): void
    {
        $types = collect([
            (new EventType)->forceFill(['id' => 1, 'type' => 1, 'name' => 'Individual']),
            (new EventType)->forceFill(['id' => 6, 'type' => 1, 'name' => 'Individual Pdf']),
            (new EventType)->forceFill(['id' => 5, 'type' => 1, 'name' => 'Cavaliers Trials']),
        ]);
        $html = view('backend.event.partials.setup-field', [
            'setupId' => 'synthetic-setup', 'setupTypes' => $types, 'setupSelected' => 6,
        ])->render();
        if (getenv('CT_SETUP_QA_HTML') === '1') {
            $directory = storage_path('framework/testing/event-setup-qa');
            if (! is_dir($directory)) mkdir($directory, 0777, true);
            file_put_contents($directory.'/selector.html', '<!doctype html><html lang="en"><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Event setup preview</title><style>body{font:16px system-ui;margin:24px;max-width:760px}select{display:block;width:100%;font:inherit;margin:12px 0}label{font-weight:600}.form-text{line-height:1.5}</style>'.$html.'</html>');
        }

        $this->assertStringContainsString('Event setup', $html);
        $this->assertMatchesRegularExpression('/value="6"[^>]*selected[^>]*>Individual tournament — direct registration \(legacy\)/', $html);
        $this->assertStringContainsString('value="1"', $html);
        $this->assertStringContainsString('value="5"', $html);
        $this->assertStringContainsString('id="synthetic-setup-help" class="form-text" aria-live="polite">Direct player registration', $html);
        $this->assertStringContainsString('No nomination workflow.', $html);
        $this->assertStringContainsString('Registration eligibility follows the event', $html);
        foreach (['create', 'edit', 'settings'] as $view) {
            $this->assertStringContainsString("@include('backend.event.partials.setup-field'", file_get_contents(resource_path('views/backend/event/'.$view.'.blade.php')));
        }
    }

    public function test_simple_families_keep_team_presets_and_advanced_ids_without_merging_records(): void
    {
        $types = collect([
            [1, 1, 'individual', 'Individual'], [6, 1, 'individual', 'Individual Pdf'],
            [3, 2, 'team', 'team event'], [4, 2, 'team', 'High School Team'],
            [7, 2, 'team', 'Platteland Primary Schools'], [8, 2, 'team', 'Platteland High Schools'],
            [5, 1, 'individual', 'Cavaliers Trials'], [13, 1, 'interprovincial-trials', 'Interpro Trials'],
            [14, 1, 'masters', 'Masters'], [2, 0, null, 'camp'], [9, 1, 'individual', 'ParentChildDoubles'],
            [12, 1, 'individual', 'Interoro Trials'], [203, 1, null, 'Custom'],
        ])->map(fn ($data) => (new EventType)->forceFill(array_combine(['id', 'type', 'code', 'name'], $data)));
        $choices = EventSetupPresentation::selectorOptions($types);

        $this->assertCount(7, $choices['families']);
        $this->assertSame([1], $choices['families']['individual']['ids']);
        $this->assertSame(1, $choices['families']['individual']['default']);
        $this->assertSame([3, 4, 7, 8], $choices['families']['team']['ids']);
        foreach ([6, 12, 203] as $id) $this->assertSame('advanced', $choices['membership'][$id]);
        $this->assertCount($types->count(), $choices['membership']);

        foreach ([1, 6, 4, 7, 8, 12, 203, 0] as $selected) {
            $html = view('backend.event.partials.setup-field', [
                'setupId' => 'synthetic-setup', 'setupTypes' => $types, 'setupSelected' => $selected,
            ])->render();
            $this->assertMatchesRegularExpression('/<option value="'.$selected.'"[^>]*selected/', $html);
            $this->assertSame(1, substr_count($html, 'name="eventType"'));
        }
        $html = view('backend.event.partials.setup-field', [
            'setupId' => 'synthetic-setup', 'setupTypes' => $types, 'setupSelected' => 6,
        ])->render();
        $this->assertMatchesRegularExpression('/id="synthetic-setup-advanced"[^>]*checked/', $html);
        $this->assertStringContainsString('select.addEventListener(\'change\', update)', $html);
        $this->assertStringContainsString("select.dispatchEvent(new Event('change', { bubbles: true }))", $html);
        $this->assertStringContainsString("'setupSelected' => old('eventType', \$sourceEvent?->eventType ?? 1)", file_get_contents(resource_path('views/backend/event/create.blade.php')));
    }
}
