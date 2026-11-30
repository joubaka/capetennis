<?php

namespace App\Services\Draw;

use App\Domain\Draws\Services\{RoundRobinGenerationService, StandingsService, TennisScoreFormat};
use App\Models\{CategoryEventRegistration, Draw, DrawAuditLog, Event, Fixture};
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\{DB, Gate};

/** A separate, append-only play-out for confirmed Interpro fourth-place finishers. */
final class FourthPlacePlayoutService
{
    public const KEY = '_fourth_place_playout';

    public static function metadata(Draw $draw): ?array
    {
        $link = $draw->settings?->playoff_config[self::KEY] ?? null;
        return is_array($link) && ($link['version'] ?? null) === 1
            && is_int($link['source_draw_id'] ?? null) && is_int($link['playout_draw_id'] ?? null)
            && $link['source_draw_id'] > 0 && $link['playout_draw_id'] > 0 && $link['source_draw_id'] !== $link['playout_draw_id']
            && is_array($link['registration_ids'] ?? null) && in_array(count($link['registration_ids']), [3, 4], true)
            && count(array_unique($link['registration_ids'])) === count($link['registration_ids'])
            && collect($link['registration_ids'])->every(fn ($id) => is_int($id) && $id > 0)
            && is_string($link['source_revision'] ?? null) && strlen($link['source_revision']) === 64
            && ($link['position_offset'] ?? null) === 12 && in_array($link['format'] ?? null, ['round_robin', 'playoffs'], true)
            && in_array((int) $draw->id, [$link['source_draw_id'], $link['playout_draw_id']], true) ? $link : null;
    }

    public static function isChild(Draw $draw): bool
    {
        $link = self::metadata($draw);
        return $link && (int) $draw->id === $link['playout_draw_id'];
    }

    /** Readiness may ignore only the reciprocal, same-scope linked participation. */
    public static function peerId(Draw $draw): ?int
    {
        $link = self::metadata($draw);
        if (!$link) return null;
        $id = (int) $draw->id === $link['source_draw_id'] ? $link['playout_draw_id'] : $link['source_draw_id'];
        $peer = Draw::whereKey($id)->where('event_id', $draw->event_id)->where('category_event_id', $draw->category_event_id)->first();
        return $peer && self::metadata($peer) === $link ? $id : null;
    }

    public static function assertIndependent(Draw $draw): void
    {
        abort_if(array_key_exists(self::KEY, $draw->settings?->playoff_config ?? []), 409,
            'This draw belongs to a linked fourth-place play-out. Preserve its players, qualifying results and fixtures.');
    }

    public function review(Draw $source): array
    {
        Gate::authorize('createFourthPlacePlayout', $source);
        $source = $source->fresh(['settings', 'event']);
        abort_if(array_key_exists(self::KEY, $source->settings?->playoff_config ?? []) && !self::metadata($source), 409,
            'The fourth-place play-out link needs review.');
        abort_unless(InterproRoundRobinFormat::selected($source) && $source->category_event_id && !$source->isTeamDraw(),
            422, 'Choose an individual four-group Interpro draw.');
        abort_unless(!empty($source->settings->playoff_config[0]['trials_confirmed']), 409,
            'Confirm the qualifying group standings before creating the fourth-place play-out.');
        $standings = app(StandingsService::class)->forDraw($source);
        app(InterproRoundRobinFormat::class)->assertGroupsReady($source, $standings);
        $sourceIds = $source->groups()->with('groupRegistrations')->get()->flatMap(fn ($group) => $group->groupRegistrations->pluck('registration_id'));
        abort_if(app(GroupAssignmentService::class)->hasRepeatedPlayers($sourceIds), 409,
            'A player identity appears more than once in the qualifying groups. Review the source draw.');
        $withdrawn = app(InterproDrawWithdrawalService::class)->withdrawnIds($source);
        $players = $source->groups()->orderBy('name')->get()->map(function ($group) use ($standings, $withdrawn) {
            $row = array_values($standings[$group->id] ?? [])[3] ?? null;
            return $row && !$withdrawn->contains((int) $row['reg_id'])
                ? ['group' => $group->name, 'registration_id' => (int) $row['reg_id'], 'name' => $row['player']] : null;
        })->filter()->values();
        abort_unless(in_array($players->count(), [3, 4], true), 409,
            'This play-out requires three or four active fourth-place finishers.');
        $ids = $players->pluck('registration_id');
        abort_unless(!app(GroupAssignmentService::class)->hasRepeatedPlayers($ids)
            && app(GroupAssignmentService::class)->eligible($source)->whereIn('registration_id', $ids)->distinct()->count('registration_id') === $ids->count(),
            409, 'A fourth-place entry changed or was withdrawn. Review the qualifying entries.');
        $format = $players->count() === 3 ? 'round_robin' : 'playoffs';
        $stage = $format === 'round_robin' ? 'RR' : 'MAIN';
        $score = $source->settings->scoreFormatForStage($stage);
        // Historical scoring is represented by a blank preset plus its effective
        // maximum set count. Preserve those rules instead of inventing a preset.
        $score = $score === '' ? null : $score;
        abort_unless($score === null || in_array($score, TennisScoreFormat::keys(), true), 409, 'Review the source scoring format first.');
        $scoring = ['score_format' => $score, 'num_sets' => $source->settings->numSetsForStage($stage),
            'require_full_sets' => $source->settings->requiresFullSets()];
        $link = self::metadata($source);
        $child = $link ? $this->ownedChild($source, $link) : null;
        return ['source' => $source, 'players' => $players, 'format' => $format, 'score_format' => $score, 'scoring' => $scoring,
            'match_count' => $players->count() === 3 ? 3 : 4, 'child' => $child,
            'revision' => hash('sha256', json_encode([$this->qualifierRevision($source), $format, $scoring], JSON_THROW_ON_ERROR))];
    }

    /** Only qualifying evidence is durable; later playoffs, schedules and publication may change normally. */
    public function qualifierRevision(Draw $source): string
    {
        $source = $source->fresh('settings');
        $candidates = collect(app(StandingsService::class)->forDraw($source))
            ->map(fn ($rows) => array_values($rows)[3]['reg_id'] ?? null)->filter()->map(fn ($id) => (int) $id)->values();
        return hash('sha256', json_encode([
            $source->only(['id', 'event_id', 'category_event_id']),
            $source->settings?->only(['workflow', 'preset_key', 'score_format', 'num_sets', 'require_full_sets']),
            $source->groups()->orderBy('id')->get()->map(fn ($group) => [
                $group->only(['id', 'name', 'round_robin_phase']),
                $group->groupRegistrations()->orderBy('registration_id')->get()->map->only(['registration_id', 'seed'])->all(),
            ])->all(),
            $source->drawFixtures()->where('stage', 'RR')->with('fixtureResults')->orderBy('id')->get()->map(fn ($fixture) => [
                $fixture->only(['id', 'draw_group_id', 'registration1_id', 'registration2_id', 'winner_registration', 'match_status', 'round_robin_voided_registration_id']),
                $fixture->fixtureResults->sortBy('id')->map->only(['id', 'set_nr', 'registration1_score', 'registration2_score', 'winner_registration', 'loser_registration'])->values()->all(),
            ])->all(),
            app(GroupAssignmentService::class)->eligible($source)->whereIn('registration_id', $candidates)->orderBy('registration_id')->pluck('registration_id')->unique()->values()->all(),
            app(InterproDrawWithdrawalService::class)->withdrawnIds($source)->intersect($candidates)->sort()->values()->all(),
        ], JSON_THROW_ON_ERROR));
    }

    public function create(Draw $source, string $revision): Draw
    {
        Gate::authorize('createFourthPlacePlayout', $source);
        return DB::transaction(function () use ($source, $revision) {
            // Withdrawal updates the entry before locking its draw participation.
            // Take those entry locks first so a newly created child cannot miss cleanup.
            $this->lockEntries($source);
            Event::whereKey($source->event_id)->lockForUpdate()->firstOrFail();
            app(GroupAssignmentService::class)->lockAssignmentScope($source);
            $source = Draw::whereKey($source->id)->lockForUpdate()->firstOrFail();
            Gate::authorize('createFourthPlacePlayout', $source);
            $review = $this->review($source);
            abort_unless(strlen($revision) === 64 && hash_equals($review['revision'], $revision), 409,
                'The qualifying standings changed. Review the fourth-place players again.');
            if ($review['child']) {
                $this->assertCurrent($review['child']);
                return $review['child'];
            }
            $ids = $review['players']->pluck('registration_id')->all();
            $child = Draw::create(['event_id' => $source->event_id, 'category_event_id' => $source->category_event_id,
                'drawType_id' => $source->drawType_id, 'drawName' => mb_substr($source->drawName, 0, 100).' — Fourth-place play-out (13–'.(12 + count($ids)).')',
                'published' => 0, 'oop_published' => 0, 'locked' => 0]);
            abort_if(app(GroupAssignmentService::class)->assignedElsewhere($child, true, (int) $source->id)->intersect($ids)->isNotEmpty(),
                409, 'A fourth-place player is already assigned to a different draw.');
            $settings = ['workflow' => $review['format'], 'preset_key' => null,
                'draw_format_id' => $source->settings->draw_format_id, 'score_format' => $review['score_format'],
                'playoff_score_format' => $review['score_format'], 'num_sets' => $review['scoring']['num_sets'],
                'require_full_sets' => $review['scoring']['require_full_sets'], 'boxes' => $review['format'] === 'round_robin' ? 1 : 0,
                'playoff_config' => []];
            $child->settings()->create($settings);
            $child->registrations()->sync($ids);
            foreach ($source->venues as $venue) $child->venues()->syncWithoutDetaching([$venue->id => ['num_courts' => $venue->pivot->num_courts]]);
            if ($review['format'] === 'round_robin') {
                $group = $child->groups()->create(['name' => 'A']);
                $group->registrations()->sync(collect($ids)->mapWithKeys(fn ($id, $index) => [$id => ['seed' => $index + 1]])->all());
                app(RoundRobinGenerationService::class)->generate($child->fresh());
            } else {
                $final = Fixture::create(['draw_id' => $child->id, 'stage' => 'MAIN', 'match_nr' => 3, 'round' => 2, 'position' => 13]);
                $bronze = Fixture::create(['draw_id' => $child->id, 'stage' => 'MAIN', 'match_nr' => 4, 'round' => 2, 'position' => 15, 'playoff_type' => '3rd/4th']);
                foreach ([[0, 3], [1, 2]] as $index => [$first, $second]) {
                    Fixture::create(['draw_id' => $child->id, 'stage' => 'MAIN', 'match_nr' => $index + 1, 'round' => 1,
                        'registration1_id' => $ids[$first], 'registration2_id' => $ids[$second],
                        'parent_fixture_id' => $final->id, 'loser_parent_fixture_id' => $bronze->id]);
                }
            }
            $link = ['version' => 1, 'source_draw_id' => (int) $source->id, 'playout_draw_id' => (int) $child->id,
                'registration_ids' => $ids, 'source_revision' => $this->qualifierRevision($source), 'format' => $review['format'], 'position_offset' => 12,
                'scoring' => $review['scoring']];
            foreach ([$source, $child] as $draw) {
                $config = $draw->fresh('settings')->settings->playoff_config ?? [];
                $draw->settings()->update(['playoff_config' => $config + [self::KEY => $link]]);
                DrawAuditLog::record($draw->id, 'fourth_place_playout_created', null, $link);
            }
            return $child->fresh();
        });
    }

    public function lockEntries(Draw $draw): void
    {
        CategoryEventRegistration::where('category_event_id', $draw->category_event_id)
            ->whereHas('categoryEvent', fn ($query) => $query->where('event_id', $draw->event_id))
            ->orderBy('id')->lockForUpdate()->get(['id']);
    }

    private function ownedChild(Draw $source, array $link): Draw
    {
        $child = Draw::whereKey($link['playout_draw_id'])->where('event_id', $source->event_id)
            ->where('category_event_id', $source->category_event_id)->first();
        abort_unless($child && (int) $source->id === $link['source_draw_id'] && self::metadata($child) === $link,
            409, 'The fourth-place play-out link needs review.');
        return $child;
    }

    public function assertCurrent(Draw $child): void
    {
        $link = self::metadata($child);
        abort_unless($link && self::isChild($child), 409, 'Review the fourth-place play-out link.');
        $source = Draw::whereKey($link['source_draw_id'])->where('event_id', $child->event_id)
            ->where('category_event_id', $child->category_event_id)->first();
        abort_unless($source && self::metadata($source) === $link
            && hash_equals($link['source_revision'], $this->qualifierRevision($source)), 409,
            'The fourth-place qualifying evidence changed. Review the linked play-out before scoring.');
        $actual = $child->registrations()->pluck('registrations.id')->map(fn ($id) => (int) $id)->sort()->values()->all();
        $expected = $link['registration_ids']; sort($expected);
        abort_unless($actual === $expected, 409, 'The fourth-place play-out participants changed.');
        abort_unless($child->settings?->workflow === $link['format'], 409, 'The fourth-place play-out format changed.');
        if (isset($link['scoring'])) {
            $scoring = ['score_format' => $child->settings->scoreFormatForStage($link['format'] === 'round_robin' ? 'RR' : 'MAIN'),
                'num_sets' => $child->settings->numSetsForStage($link['format'] === 'round_robin' ? 'RR' : 'MAIN'),
                'require_full_sets' => $child->settings->requiresFullSets()];
            abort_unless($scoring === $link['scoring'], 409, 'The inherited play-out scoring rules changed.');
        }
        $fixtures = $child->drawFixtures()->orderBy('match_nr')->get();
        if ($link['format'] === 'round_robin') {
            $groups = $child->groups()->with('groupRegistrations')->get();
            $members = $groups->count() === 1 ? $groups->sole()->groupRegistrations->pluck('registration_id')->map(fn ($id) => (int) $id)->sort()->values()->all() : [];
            $pairs = $fixtures->map(function ($fixture) { $pair = [(int) $fixture->registration1_id, (int) $fixture->registration2_id]; sort($pair); return implode(':', $pair); });
            $expectedPairs = [];
            foreach ($expected as $index => $first) foreach (array_slice($expected, $index + 1) as $second) $expectedPairs[] = $first.':'.$second;
            sort($expectedPairs);
            abort_unless($members === $expected && $fixtures->count() === 3 && $fixtures->every(fn ($fixture) => $fixture->stage === 'RR' && (int) $fixture->draw_group_id === (int) $groups->sole()->id)
                && $pairs->sort()->values()->all() === $expectedPairs, 409, 'The linked play-out round-robin structure changed.');
        } else {
            $byNumber = $fixtures->keyBy('match_nr');
            abort_unless($child->groups()->count() === 0 && $fixtures->count() === 4 && $byNumber->keys()->map(fn ($id) => (int) $id)->all() === [1, 2, 3, 4]
                && $fixtures->every(fn ($fixture) => $fixture->stage === 'MAIN')
                && (int) $byNumber[3]->position === 13 && (int) $byNumber[4]->position === 15
                && $fixtures->where('round', 1)->count() === 2 && $fixtures->where('round', 2)->count() === 2,
                409, 'The linked play-out playoff structure changed.');
            foreach ([[0, 3], [1, 2]] as $index => [$first, $second]) {
                $semi = $byNumber[$index + 1];
                abort_unless((int) $semi->registration1_id === $link['registration_ids'][$first] && (int) $semi->registration2_id === $link['registration_ids'][$second]
                    && (int) $semi->parent_fixture_id === (int) $byNumber[3]->id && (int) $semi->loser_parent_fixture_id === (int) $byNumber[4]->id,
                    409, 'The linked play-out semifinal routes changed.');
                $winner = app(\App\Services\IndividualMatchOutcomeService::class)->winner($semi);
                $loser = $winner ? ((int) $semi->registration1_id === $winner ? $semi->registration2_id : $semi->registration1_id) : null;
                $field = 'registration'.($index + 1).'_id';
                foreach ([3 => $winner, 4 => $loser] as $number => $qualifier) {
                    $occupied = $byNumber[$number]->getAttribute($field);
                    abort_if($occupied !== null && (!$qualifier || (int) $occupied !== (int) $qualifier), 409,
                        'A play-out final participant does not match its decisive semifinal result.');
                }
            }
        }
    }

    public function assertScoreMutable(Fixture $fixture): void
    {
        $draw = $fixture->draw;
        if (!$draw || !self::isChild($draw)) return;
        $this->assertCurrent($draw);
        if (self::metadata($draw)['format'] !== 'playoffs' || (int) $fixture->round !== 2) return;
        $feeders = $draw->drawFixtures()->where('round', 1)->with('fixtureResults')->get();
        abort_unless($feeders->count() === 2 && $fixture->registration1_id && $fixture->registration2_id
            && $feeders->every(fn ($feeder) => app(\App\Services\IndividualMatchOutcomeService::class)->winner($feeder) !== null),
            409, 'Complete both play-out semifinals before scoring the final or bronze match.');
    }

    public function roundRobinPlacements(Draw $draw): Collection
    {
        $draw->loadMissing(['groups.groupRegistrations.registration.players', 'drawFixtures.fixtureResults']);
        $group = $draw->groups->sole();
        $fixtures = $draw->drawFixtures->where('stage', 'RR');
        $standings = array_values(app(StandingsService::class)->forDraw($draw)[$group->id] ?? []);
        $complete = app(TwoStageRoundRobinService::class)->complete($draw, $group, $fixtures)
            && app(TwoStageRoundRobinService::class)->positionsResolved($draw, $standings, $fixtures);
        return collect($standings)->values()->map(function ($row, $index) use ($complete) {
            return ['position' => 13 + $index, 'registration_id' => $complete ? (int) $row['reg_id'] : null,
                'name' => $complete ? $row['player'] : 'Awaiting result', 'status' => $complete ? 'resolved' : 'awaiting'];
        });
    }
}
