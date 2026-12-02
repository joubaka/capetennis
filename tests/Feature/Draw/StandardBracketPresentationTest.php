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
    }
}
