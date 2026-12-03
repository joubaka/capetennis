<?php

namespace Tests\Feature\Draw;

use App\Models\Draw;
use App\Models\DrawSetting;
use App\Models\Fixture;
use App\Models\Player;
use App\Models\Registration;
use App\Services\Draw\DrawFinalPlacementService;
use Tests\TestCase;

class CanonicalBracketPresentationTest extends TestCase
{
    public function test_playoff_preview_uses_shared_renderer_and_withholds_private_state(): void
    {
        $draw = new Draw(['id' => 999]);
        $draw->setRelation('settings', new DrawSetting(['playoff_config' => []]));
        $draw->setRelation('drawFixtures', collect());
        $html = view('backend.draw.roundrobin.dynamic-bracket-svg', [
            'draw' => $draw,
            'emptyBracket' => true,
            'svgData' => [
                'totalWidth' => 500, 'totalHeight' => 300,
                'brackets' => [[
                    'name' => 'Main', 'numRounds' => 1,
                    'rounds' => [1 => [[
                        'fx' => null, 'x' => 60, 'y' => 70, 'width' => 190, 'height' => 60,
                        'seedLabel1' => 'A1', 'seedLabel2' => 'B2',
                    ]]],
                    'positionPlayoffs' => [[
                        'fx' => null, 'x' => 60, 'y' => 200, 'width' => 190, 'height' => 60,
                        'label' => '3rd place', 'isFinal' => true,
                        'feederLabel1' => 'L1', 'feederLabel2' => 'L2',
                    ]],
                ]],
            ],
        ])->render();

        $this->assertStringContainsString('<ct-interpro-bracket', $html);
        $this->assertStringContainsString('css/flexible-monrad.css?v=', $html);
        $this->assertStringContainsString('js/tennis-bracket-layout.js?v=', $html);
        $this->assertStringContainsString('A1', $html);
        $this->assertStringContainsString('B2', $html);
        $this->assertStringContainsString('L1', $html);
        preg_match('/data-interpro-payload>(.*?)<\/script>/s', $html, $payload);
        $matches = json_decode($payload[1], true)['matches'];
        $this->assertCount(2, $matches);
        foreach ($matches as $match) {
            $this->assertSame([null, null], $match['players']);
            $this->assertSame([], $match['sets']);
            $this->assertNull($match['schedule']);
            $this->assertFalse($match['can_score']);
            $this->assertFalse($match['can_lucky_loser']);
        }
        // A public/anonymous viewer must not gain score controls from presentation.
        $this->assertStringNotContainsString('class="match-hit bracket-score-btn"', $html);
        $this->assertStringNotContainsString('ct-final-positions', $html);
    }

    public function test_shared_assets_are_emitted_once_and_cache_busted(): void
    {
        $html = \Illuminate\Support\Facades\Blade::render(
            "@include('draw.partials.bracket-assets') @include('draw.partials.bracket-assets')"
        );
        $this->assertSame(1, substr_count($html, 'css/tennis-bracket.css?v='));
        $this->assertSame(1, substr_count($html, 'js/tennis-bracket.js?v='));
    }

    public function test_all_active_playoff_renderers_share_monrad_player_identity_styles(): void
    {
        $css = file_get_contents(public_path('css/tennis-bracket.css'));

        $this->assertStringContainsString('.player-identity-bg', $css);
        $this->assertStringContainsString('.player-identity-text', $css);
        $this->assertStringContainsString('.bracket-winner', $css);
        foreach (['dynamic-bracket-svg', 'draw-svg', 'plate-bracket'] as $view) {
            $this->assertStringContainsString('draw.partials.standard-bracket', file_get_contents(resource_path('views/backend/draw/roundrobin/'.$view.'.blade.php')));
        }
        foreach (['flexible-monrad', 'interpro-bracket'] as $script) {
            $this->assertStringContainsString('.renderScene(', file_get_contents(public_path('js/'.$script.'.js')));
        }
    }

    public function test_standard_playoffs_project_every_final_position_like_flexible_monrad(): void
    {
        $draw = new Draw(['id' => 1000]);
        $draw->setRelation('settings', new DrawSetting(['playoff_config' => [[
            'name' => 'Main Draw (1-4)', 'slug' => 'main', 'size' => 4,
            'positions' => [1, 2], 'enabled' => true,
        ]]]));

        $players = collect(['Champion', 'Runner Up', 'Third Place'])->map(function (string $name, int $index) {
            $player = new Player(['name' => $name, 'surname' => 'Player']);
            $registration = new Registration(['id' => 101 + $index]);
            $registration->setRelation('players', collect([$player]));
            return $registration;
        });

        $final = new Fixture([
            'id' => 201, 'stage' => 'MAIN', 'round' => 2, 'match_nr' => 1002,
            'position' => 1, 'winner_registration' => $players[0]->id,
            'registration1_id' => $players[0]->id, 'registration2_id' => $players[1]->id,
        ]);
        $final->setRelation('registration1', $players[0]);
        $final->setRelation('registration2', $players[1]);

        $third = new Fixture([
            'id' => 202, 'stage' => 'MAIN', 'round' => 2, 'match_nr' => 1003,
            'position' => 3, 'playoff_type' => '3rd/4th',
            'winner_registration' => $players[2]->id,
            'registration1_id' => $players[2]->id, 'registration2_id' => null,
        ]);
        $third->setRelation('registration1', $players[2]);
        $third->setRelation('registration2', null);
        $draw->setRelation('drawFixtures', collect([$final, $third]));

        $placements = app(DrawFinalPlacementService::class)->forDraw($draw);

        $this->assertSame([1, 2, 3, 4], $placements->pluck('position')->all());
        $this->assertSame(
            ['Champion Player', 'Runner Up Player', 'Third Place Player', 'Bye · no position awarded'],
            $placements->pluck('name')->all()
        );
        $this->assertSame(['resolved', 'resolved', 'resolved', 'bye'], $placements->pluck('status')->all());

        $html = view('draw.partials.final-positions', compact('draw', 'placements'))->render();
        $this->assertStringContainsString('Final positions', $html);
        $this->assertStringContainsString('Positions update automatically', $html);
    }

    public function test_legacy_eight_player_playoffs_project_all_finishing_positions(): void
    {
        $draw = new Draw(['id' => 1001]);
        $draw->setRelation('settings', new DrawSetting(['playoff_config' => []]));
        $registrations = collect(range(1, 8))->map(function (int $position) {
            $player = new Player(['name' => "Position {$position}", 'surname' => 'Player']);
            $registration = new Registration(['id' => 300 + $position]);
            $registration->setRelation('players', collect([$player]));
            return $registration;
        });

        $fixtures = collect([
            ['stage' => 'F', 'match_nr' => 7, 'start' => 0],
            ['stage' => '3/4', 'match_nr' => 12, 'start' => 2],
            ['stage' => 'C-F', 'match_nr' => 10, 'start' => 4],
            ['stage' => '7/8', 'match_nr' => 11, 'start' => 6],
        ])->map(function (array $definition) use ($registrations) {
            $first = $registrations[$definition['start']];
            $second = $registrations[$definition['start'] + 1];
            $fixture = new Fixture([
                'stage' => $definition['stage'],
                'match_nr' => $definition['match_nr'],
                'round' => 3,
                'bracket_id' => 1,
                'registration1_id' => $first->id,
                'registration2_id' => $second->id,
                'winner_registration' => $first->id,
            ]);
            $fixture->setRelation('registration1', $first);
            $fixture->setRelation('registration2', $second);
            return $fixture;
        });
        $draw->setRelation('drawFixtures', $fixtures);

        $placements = app(DrawFinalPlacementService::class)->forDraw($draw);

        $this->assertSame(range(1, 8), $placements->pluck('position')->all());
        $this->assertSame($registrations->pluck('id')->all(), $placements->pluck('registration_id')->all());
        $this->assertTrue($placements->every(fn (array $placement) => $placement['status'] === 'resolved'));
    }

    public function test_additional_placement_result_overrides_original_order_and_is_explained(): void
    {
        $draw = new Draw(['id' => 1398]);
        $draw->setRelation('settings', new DrawSetting(['playoff_config' => [
            ['name' => '1st/2nd', 'slug' => 'main', 'size' => 2, 'enabled' => true],
            ['name' => '3rd/4th', 'slug' => 'plate', 'size' => 2, 'enabled' => true],
            ['name' => '5th/6th', 'slug' => 'cons', 'size' => 2, 'enabled' => true],
        ]]));

        $registrations = collect(['Nico Stoltz', 'Rome Sargeant', 'Gerhard Bruwer', 'Jeremiah Hogervorst', 'Frederick Van Coller'])
            ->map(function (string $fullName, int $index) {
                [$name, $surname] = explode(' ', $fullName, 2);
                $player = new Player(['name' => $name, 'surname' => $surname]);
                $registration = new Registration(['id' => 500 + $index]);
                $registration->setRelation('players', collect([$player]));
                return $registration;
            });

        $makeFixture = function (array $attributes, Registration $first, ?Registration $second): Fixture {
            $fixture = new Fixture($attributes + [
                'registration1_id' => $first->id,
                'registration2_id' => $second?->id,
            ]);
            $fixture->setRelation('registration1', $first);
            $fixture->setRelation('registration2', $second);
            $fixture->setRelation('fixtureResults', collect());
            return $fixture;
        };

        $fixtures = collect([
            $makeFixture(['id' => 1, 'stage' => 'MAIN', 'position' => 1, 'winner_registration' => $registrations[0]->id], $registrations[0], $registrations[1]),
            $makeFixture(['id' => 2, 'stage' => 'PLATE', 'position' => 3, 'winner_registration' => $registrations[2]->id], $registrations[3], $registrations[2]),
            $makeFixture(['id' => 3, 'stage' => 'CONS', 'position' => 5, 'winner_registration' => $registrations[4]->id], $registrations[4], null),
        ]);

        $adjustment = $makeFixture([
            'id' => 4,
            'stage' => DrawFinalPlacementService::ADJUSTMENT_STAGE,
            'position' => 2,
            'playoff_type' => 'Additional 2nd/3rd placement match',
            'winner_registration' => $registrations[2]->id,
        ], $registrations[2], $registrations[1]);
        $adjustment->setRelation('fixtureResults', collect([new \App\Models\FixtureResult([
            'set_nr' => 1,
            'registration1_score' => 7,
            'registration2_score' => 5,
        ])]));
        $draw->setRelation('drawFixtures', $fixtures->push($adjustment));

        $placements = app(DrawFinalPlacementService::class)->forDraw($draw);

        $this->assertSame([1, 2, 3, 4, 5], $placements->pluck('position')->all());
        $this->assertSame(
            ['Nico Stoltz', 'Gerhard Bruwer', 'Rome Sargeant', 'Jeremiah Hogervorst', 'Frederick Van Coller'],
            $placements->pluck('name')->all(),
        );

        $html = view('draw.partials.final-positions', [
            'draw' => $draw,
            'placements' => $placements,
            'adjustments' => collect([$adjustment]),
        ])->render();

        $this->assertStringContainsString('Additional 2nd/3rd placement match', $html);
        $this->assertStringContainsString('Gerhard Bruwer', $html);
        $this->assertStringContainsString('Rome Sargeant', $html);
        $this->assertStringContainsString('7-5', $html);
    }
}
