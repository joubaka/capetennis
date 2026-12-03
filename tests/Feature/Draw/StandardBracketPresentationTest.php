<?php

namespace Tests\Feature\Draw;

use App\Models\Draw;
use App\Models\Fixture;
use App\Models\FixtureResult;
use App\Models\Player;
use App\Models\Registration;
use App\Services\Draw\StandardBracketPresentation;
use Tests\TestCase;

class StandardBracketPresentationTest extends TestCase
{
    public function test_shared_projection_keeps_exact_winner_and_loser_slots_scores_and_sections(): void
    {
        $draw = new Draw(['id' => 999]);
        $fixtures = collect(range(1, 4))->map(function ($id) {
            $fixture = new Fixture(['id' => $id, 'stage' => 'MAIN', 'round' => $id < 3 ? 1 : 2,
                'match_nr' => 100 + $id, 'match_status' => 0]);
            $fixture->id = $id;
            $fixture->setRelation('fixtureResults', collect());
            $fixture->setRelation('registration1', null);
            $fixture->setRelation('registration2', null);
            return $fixture;
        });
        foreach ([0, 1] as $index) $fixtures[$index]->fill(['parent_fixture_id' => 3,
            'feeder_slot' => 2 - $index, 'loser_parent_fixture_id' => 4, 'loser_feeder_slot' => $index + 1]);
        $registration = new Registration(['id' => 10]);
        $registration->id = 10;
        $registration->setRelation('players', collect([new Player(['name' => 'Fictional', 'surname' => 'Player'])]));
        $fixtures[0]->registration1_id = 10;
        $fixtures[0]->setRelation('registration1', $registration);
        $fixtures[0]->setRelation('fixtureResults', collect([new FixtureResult(['set_nr' => 1, 'registration1_score' => 6, 'registration2_score' => 3])]));
        $row = fn ($fixture, $x = 60) => ['fx' => $fixture, 'x' => $x, 'roundLabel' => $x === 60 ? 'Semifinals' : 'Final'];
        $data = ['brackets' => [['name' => 'Positions 1–4', 'posFrom' => 1,
            'rounds' => [1 => [$row($fixtures[0]), $row($fixtures[1])], 2 => [$row($fixtures[2], 260)]],
            'positionPlayoffs' => [$row($fixtures[3], 260)]]]];
        $schedule = ['time' => '2026-12-02 08:00:00', 'venue' => 'Fictional venue', 'court' => '2'];
        $project = app(StandardBracketPresentation::class)->project($draw, $data, schedules: collect([1 => $schedule]));
        $this->assertSame('b0m1', $project['matches']['b0m2']['sources'][0]['match']);
        $this->assertSame('b0m0', $project['matches']['b0m2']['sources'][1]['match']);
        $this->assertSame('loser', $project['matches']['b0m3']['sources'][0]['type']);
        $this->assertSame('b0m0', $project['matches']['b0m3']['sources'][0]['match']);
        $this->assertSame([[6, 3]], $project['matches']['b0m0']['sets']);
        $this->assertSame($schedule, $project['matches']['b0m0']['schedule']);
        $this->assertCount(4, $project['matches']);
        $this->assertCount(2, $project['boards'][0]['sections']);
        $this->assertSame(['Semifinals', 'Final'], $project['boards'][0]['sections'][0]['roundLabels']);
        $this->assertSame(10, $project['matches']['b0m0']['players'][0]['id']);
        $this->assertFalse($project['matches']['b0m0']['can_lucky_loser']);

        $blank = app(StandardBracketPresentation::class)->project($draw, $data, true, collect([1 => $schedule]));
        $this->assertSame([null, null], $blank['matches']['b0m0']['players']);
        $this->assertSame([], $blank['matches']['b0m0']['sets']);
        $this->assertNull($blank['matches']['b0m0']['schedule']);
        $this->assertNull($blank['matches']['b0m0']['fixture_id']);
        $this->assertSame($project['matches']['b0m2']['sources'], $blank['matches']['b0m2']['sources']);

        foreach ([0, 1] as $index) $fixtures[$index]->fill(['feeder_slot' => null, 'loser_feeder_slot' => null]);
        $legacy = app(StandardBracketPresentation::class)->project($draw, $data);
        $this->assertSame('b0m0', $legacy['matches']['b0m2']['sources'][0]['match']);
        $this->assertSame('b0m1', $legacy['matches']['b0m2']['sources'][1]['match']);
        $fixtures[0]->feeder_slot = 2;
        $mixed = app(StandardBracketPresentation::class)->project($draw, $data);
        $this->assertSame('b0m1', $mixed['matches']['b0m2']['sources'][0]['match']);
        $this->assertSame('b0m0', $mixed['matches']['b0m2']['sources'][1]['match']);

        // Fictional snapshot consumed by the focused responsive browser harness.
        $directory = storage_path('app/testing/standard-bracket');
        if (!is_dir($directory)) mkdir($directory, 0777, true);
        file_put_contents($directory.'/projection.json', json_encode($project));
        file_put_contents($directory.'/monrad.html', app(\App\Http\Controllers\Backend\FlexibleMonradController::class)->demo()->render());
        $draft = ['size' => 32, 'slots' => []];
        foreach (range(0, 31) as $index) $draft['slots'][strtr(sprintf('%05b', $index), '01', 'ab')] = ['type' => 'player', 'id' => $index + 1];
        $graph = app(\App\Services\Draw\FlexibleMonradCompiler::class)->compile($draft);
        $graph['fixture_order'] = \App\Services\Draw\FlexibleMonradCompiler::fixtureOrder($graph);
        file_put_contents($directory.'/monrad32.json', json_encode(['draft' => $draft, 'graph' => $graph]));
        file_put_contents($directory.'/rating-stamp.html', \Illuminate\Support\Facades\Blade::render('<x-ctr-badge size="inline" :score="98.7" stage="standard" title="__CTR_TITLE__" />'));
    }

    public function test_legacy_cross_section_feeders_plate_consolation_and_preview_routes_remain_exact(): void
    {
        $draw = new Draw;
        $make = function ($id, $attributes = []) {
            $fixture = new Fixture($attributes + ['stage' => 'MAIN', 'round' => 1, 'match_nr' => $id, 'match_status' => 0]);
            $fixture->id = $id;
            $fixture->setRelation('registration1', null)->setRelation('registration2', null)->setRelation('fixtureResults', collect());
            return ['fx' => $fixture, 'x' => 60];
        };
        $legacy = ['main' => [1 => [$make(1, ['loser_parent_fixture_id' => 2, 'loser_feeder_slot' => 2])]],
            'plate' => [1 => [$make(2, ['stage' => 'PLATE'])]],
            'consolation' => [1 => [$make(3, ['stage' => 'CONS'])]]];
        $projection = app(\App\Services\Draw\LegacyBracketPresentation::class)->project($draw, $legacy, only: 'Plate');
        $this->assertSame(['Plate', 'Consolation'], array_column($projection['boards'][0]['sections'], 'title'));
        $this->assertSame(['type' => 'loser', 'match' => 'b0m0', 'label' => 'Loser of Match 1'], $projection['matches']['b1m0']['sources'][1]);
        $this->assertNull($projection['matches']['b1m0']['position']);
        $this->assertNull($projection['matches']['b2m0']['position']);
        $planning = ['brackets' => [['name' => 'Planned', 'rounds' => [1 => [['fx' => null, 'virtualMatchNr' => 1]],
            2 => [['fx' => null, 'virtualMatchNr' => 2, 'feederLabel1' => 'Winner match 1']]]]]];
        $preview = app(StandardBracketPresentation::class)->project($draw, $planning, true);
        $this->assertSame('b0m0', $preview['matches']['b0m1']['sources'][0]['match']);
        $this->assertSame('winner', $preview['matches']['b0m1']['sources'][0]['type']);
        file_put_contents(storage_path('app/testing/standard-bracket/legacy.json'), json_encode($projection));
    }
}
