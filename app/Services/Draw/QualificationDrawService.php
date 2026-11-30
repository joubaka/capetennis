<?php

namespace App\Services\Draw;

use App\Domain\Draws\Services\{RoundRobinGenerationService, ScoreValidationService, TennisScoreFormat};
use App\Models\{Draw, DrawAuditLog, DrawGroup, Event, Fixture};
use App\Services\IndividualMatchOutcomeService;
use Illuminate\Support\Facades\{DB, Gate, Validator};

/** One qualifying match feeds one reserved place in a six-player main competition. */
final class QualificationDrawService
{
    public const FORMAT = 'qualification_round_robin_playoffs';

    public static function metadata(Draw $draw): ?array
    {
        $value = $draw->settings?->playoff_config['_qualification'] ?? null;
        if (!is_array($value) || ($value['version'] ?? null) !== 1) return null;
        foreach (['source_draw_id', 'main_draw_id', 'source_group_id', 'target_group_id', 'seed', 'source_fixture_id'] as $key) {
            if (!is_int($value[$key] ?? null) || $value[$key] < 1) return null;
        }
        foreach (['qualifiers' => 2, 'direct_a' => 3, 'direct_b' => 2, 'pending_fixture_ids' => 2] as $key => $count) {
            if (!is_array($value[$key] ?? null) || count($value[$key]) !== $count
                || collect($value[$key])->contains(fn ($id) => !is_int($id) || $id < 1)) return null;
        }
        return in_array($value['state'] ?? null, ['pending', 'confirmed'], true) ? $value : null;
    }

    public static function assertIndependent(Draw $draw): void
    {
        FourthPlacePlayoutService::assertIndependent($draw);
        abort_if(self::metadata($draw) !== null, 409, 'This draw belongs to a linked qualification programme. Preserve its players, fixtures and qualification history.');
    }

    public function setupRevision(Draw $draw): string
    {
        return hash('sha256', json_encode([app(RoundRobinRebuildService::class)->revision($draw),
            app(GroupAssignmentService::class)->eligible($draw)->orderBy('id')->get()->map->getAttributes()->all(),
            app(GroupAssignmentService::class)->assignedElsewhere($draw)->sort()->values()->all()]));
    }

    public function create(Draw $draw, array $input): Draw
    {
        $data = Validator::make($input, [
            'revision' => 'required|string|size:64', 'confirm_reset' => 'required|accepted',
            'qualifiers' => 'required|array|size:2', 'qualifiers.*' => 'required|integer|distinct',
            'group_a' => 'required|array|size:3', 'group_a.*' => 'required|integer|distinct',
            'group_b' => 'required|array|size:2', 'group_b.*' => 'required|integer|distinct',
            'qualification_name' => 'required|string|max:150', 'main_name' => 'required|string|max:150',
            'score_format' => ['required', \Illuminate\Validation\Rule::in(TennisScoreFormat::keys())],
            'main_score_format' => ['nullable', \Illuminate\Validation\Rule::in(TennisScoreFormat::keys())],
            'playoff_score_format' => ['nullable', \Illuminate\Validation\Rule::in(TennisScoreFormat::keys())],
        ])->validate();
        return DB::transaction(function () use ($draw, $data) {
            Event::whereKey($draw->event_id)->lockForUpdate()->firstOrFail();
            app(GroupAssignmentService::class)->lockAssignmentScope($draw);
            $draw = Draw::whereKey($draw->id)->lockForUpdate()->firstOrFail();
            Gate::authorize('update', $draw);
            Gate::authorize('event.manage', $draw->event);
            self::assertIndependent($draw);
            abort_if($draw->isTeamDraw() || !$draw->category_event_id || $draw->locked || $draw->published || $draw->oop_published, 409,
                'Choose an unlocked, private individual category draw.');
            abort_if($draw->event->hasRecordedResults(), 409, 'Competition format cannot change after event results have been recorded.');
            abort_unless(hash_equals($this->setupRevision($draw), $data['revision']), 409, 'The draw or eligible entries changed. Review setup again.');
            $ids = collect([...$data['qualifiers'], ...$data['group_a'], ...$data['group_b']])->map(static fn ($id) => (int) $id);
            $currentEntries = app(GroupAssignmentService::class)->eligible($draw)->whereIn('registration_id', $ids)->orderBy('id')->lockForUpdate()->get();
            abort_unless($currentEntries->pluck('registration_id')->unique()->count() === 7, 422, 'Choose seven current paid, active entries.');
            abort_unless($ids->unique()->count() === 7 && !app(GroupAssignmentService::class)->hasRepeatedPlayers($ids), 422, 'Choose seven different players.');
            abort_unless(app(GroupAssignmentService::class)->assignable($draw)->whereIn('registration_id', $ids)->distinct()->count('registration_id') === 7,
                422, 'Choose paid, active players in this category who are not assigned to another draw.');
            app(DrawFormatResetService::class)->reset($draw);
            $draw->update(['drawName' => $data['qualification_name']]);
            $main = Draw::create(['event_id' => $draw->event_id, 'category_event_id' => $draw->category_event_id,
                'drawType_id' => $draw->drawType_id, 'drawName' => $data['main_name'], 'published' => 0, 'oop_published' => 0, 'locked' => 0]);
            // Reuse the event's venue defaults without publishing or copying bookings.
            foreach ($draw->venues as $venue) $main->venues()->syncWithoutDetaching([$venue->id => ['num_courts' => $venue->pivot->num_courts]]);
            $source = $draw->groups()->create(['name' => 'A']);
            $a = $main->groups()->create(['name' => 'A']);
            $b = $main->groups()->create(['name' => 'B']);
            foreach ([[$source, $data['qualifiers']], [$a, $data['group_a']], [$b, $data['group_b']]] as [$group, $members]) {
                $group->registrations()->sync(collect($members)->mapWithKeys(fn ($id, $index) => [(int) $id => ['seed' => $index + 1]])->all());
            }
            $draw->registrations()->sync($data['qualifiers']);
            $main->registrations()->sync([...$data['group_a'], ...$data['group_b']]);
            $settings = ['draw_format_id' => \App\Models\DrawFormats::where('name', 'Round Robin')->value('id'),
                'score_format' => $data['score_format'], 'num_sets' => TennisScoreFormat::maxSets($data['score_format']), 'preset_key' => null];
            $draw->settings()->updateOrCreate(['draw_id' => $draw->id], $settings + ['workflow' => 'round_robin', 'boxes' => 1, 'playoff_config' => []]);
            $mainScoreFormat = $data['main_score_format'] ?? $data['score_format'];
            $playoffScoreFormat = $data['playoff_score_format'] ?? $data['score_format'];
            $mainSettings = array_replace($settings, ['score_format' => $mainScoreFormat,
                'num_sets' => TennisScoreFormat::maxSets($mainScoreFormat)]);
            $main->settings()->create($mainSettings + ['workflow' => 'round_robin_playoffs', 'boxes' => 2,
                'playoff_score_format' => $playoffScoreFormat, 'playoff_config' => [
                    ['enabled' => true, 'name' => 'Positions 1–4', 'slug' => 'main', 'size' => 4, 'positions' => [1, 2]],
                    ['enabled' => true, 'name' => 'Positions 5–6', 'slug' => 'plate', 'size' => 2, 'positions' => [3]],
                ]]);
            $generation = app(RoundRobinGenerationService::class);
            $generation->generate($draw->fresh());
            $generation->generate($main->fresh());
            $main->drawFixtures()->where('draw_group_id', $b->id)->update(['round' => 3, 'match_nr' => 6]);
            $pending = [];
            foreach (array_values($data['group_b']) as $index => $id) {
                $fixture = Fixture::create(['draw_id' => $main->id, 'draw_group_id' => $b->id, 'stage' => 'RR',
                    'round' => 2 - $index, 'match_nr' => 5 - $index, 'registration1_id' => $id,
                    'registration2_source_group_id' => $source->id, 'registration2_source_position' => 1, 'match_status' => 0]);
                $pending[] = (int) $fixture->id;
            }
            $link = ['version' => 1, 'state' => 'pending', 'source_draw_id' => (int) $draw->id, 'main_draw_id' => (int) $main->id,
                'source_group_id' => (int) $source->id, 'target_group_id' => (int) $b->id, 'seed' => 3,
                'qualifiers' => array_map('intval', $data['qualifiers']), 'direct_a' => array_map('intval', $data['group_a']),
                'direct_b' => array_map('intval', $data['group_b']), 'pending_fixture_ids' => $pending,
                'source_fixture_id' => (int) $draw->drawFixtures()->sole()->id];
            foreach ([$draw, $main] as $candidate) {
                $config = $candidate->fresh('settings')->settings->playoff_config ?? [];
                $candidate->settings()->update(['playoff_config' => $config + ['_qualification' => $link]]);
                DrawAuditLog::record($candidate->id, 'qualification_programme_created', null, $link);
            }
            app(AutomaticPlayoffPreparationService::class)->prepare($main->fresh());
            return $main->fresh();
        });
    }

    /** Only this exact programme may use a foreign source group. */
    public static function sourceFor(Fixture $fixture, int $slot): ?DrawGroup
    {
        $draw = $fixture->draw;
        $link = $draw ? self::metadata($draw) : null;
        if (!$link || (int) $draw->id !== (int) $link['main_draw_id'] || $fixture->stage !== 'RR'
            || !in_array((int) $fixture->id, $link['pending_fixture_ids'], true)
            || (int) $fixture->draw_group_id !== (int) $link['target_group_id']
            || (int) $fixture->getAttribute("registration{$slot}_source_group_id") !== (int) $link['source_group_id']
            || (int) $fixture->getAttribute("registration{$slot}_source_position") !== 1) return null;
        $source = Draw::whereKey($link['source_draw_id'])->where('event_id', $draw->event_id)
            ->where('category_event_id', $draw->category_event_id)->first();
        if (!$source || self::metadata($source) !== $link) return null;
        return $source->groups()->whereKey($link['source_group_id'])->with('groupRegistrations')->first();
    }

    public function review(Draw $draw): array
    {
        $link = self::metadata($draw);
        abort_unless($link, 409, 'This draw has no linked qualification programme.');
        $source = Draw::findOrFail($link['source_draw_id']);
        $main = Draw::findOrFail($link['main_draw_id']);
        abort_unless($source->event_id === $main->event_id && $source->category_event_id === $main->category_event_id
            && self::metadata($source) === $link && self::metadata($main) === $link, 409, 'Review the qualification link ownership.');
        $fixture = $source->drawFixtures()->with(['fixtureResults', 'draw.settings'])->findOrFail($link['source_fixture_id']);
        $winner = app(IndividualMatchOutcomeService::class)->winner($fixture);
        $sets = $fixture->fixtureResults->sortBy('set_nr')->map(fn ($set) => [(int) $set->registration1_score, (int) $set->registration2_score])->values()->all();
        $valid = !$fixture->isRoundRobinVoided() && ($fixture->isWalkover() || $fixture->isRetired()
            || app(ScoreValidationService::class)->validate($fixture, $sets)['valid']);
        $eligible = $winner && app(GroupAssignmentService::class)->eligible($source)->where('registration_id', $winner)->exists();
        $revision = hash('sha256', json_encode([app(RoundRobinRebuildService::class)->revision($source),
            app(RoundRobinRebuildService::class)->revision($main), $eligible, $winner]));
        return compact('source', 'main', 'link', 'fixture', 'winner', 'revision') + ['ready' => $valid && $eligible && in_array((int) $winner, $link['qualifiers'], true)];
    }

    public function confirm(Draw $draw, string $revision): Draw
    {
        return DB::transaction(function () use ($draw, $revision) {
            Event::whereKey($draw->event_id)->lockForUpdate()->firstOrFail();
            app(GroupAssignmentService::class)->lockAssignmentScope($draw);
            $link = self::metadata($draw->fresh());
            abort_unless($link, 409, 'Reload the qualification programme.');
            $currentEntries = \App\Models\CategoryEventRegistration::where('category_event_id', $draw->category_event_id)
                ->whereIn('registration_id', [...$link['qualifiers'], ...$link['direct_a'], ...$link['direct_b']])->orderBy('id')->lockForUpdate()->get();
            abort_unless($currentEntries->filter(fn ($entry) => (int) $entry->payment_status_id === 1 && $entry->withdrawn_at === null
                && !str_contains(strtolower((string) $entry->status), 'withdrawn'))->pluck('registration_id')->unique()->count() === 7,
                409, 'An entry was withdrawn or its payment state changed. Review the programme before confirmation.');
            $draws = Draw::whereIn('id', [$link['source_draw_id'], $link['main_draw_id']])->orderBy('id')->lockForUpdate()->get();
            foreach ($draws as $candidate) Gate::authorize('progress', $candidate);
            abort_unless($draws->count() === 2, 409, 'Both linked draws must exist.');
            $review = $this->review($draw->fresh());
            $source = $review['source']; $main = $review['main']; $winner = (int) $review['winner'];
            abort_if($source->locked || $main->locked, 409, 'Unlock both linked draws before confirming qualification.');
            if ($link['state'] === 'confirmed') {
                abort_unless($review['ready'] && (int) $link['winner_registration_id'] === $winner && $this->structureValid($main), 409, 'The confirmed qualification requires review.');
                return $main;
            }
            abort_unless($review['ready'] && hash_equals($review['revision'], $revision), 409, 'Qualification is incomplete or changed. Review the current result again.');
            abort_if($main->drawFixtures()->where(fn ($q) => $q->withRecordedResult()->orWhere('match_status', '!=', 0)->orWhereNotNull('winner_registration'))->exists(), 409,
                'Main-draw play has started. Preserve its participant history.');
            abort_unless($this->structureValid($main), 409, 'The linked programme changed. Review its players and fixtures.');
            $all = [...$link['qualifiers'], ...$link['direct_a'], ...$link['direct_b']];
            abort_if(app(GroupAssignmentService::class)->hasRepeatedPlayers($all), 409, 'A player identity appears more than once. Review the programme.');
            abort_unless(app(GroupAssignmentService::class)->eligible($main)->whereIn('registration_id', $all)->distinct()->count('registration_id') === 7,
                409, 'An entry changed or was withdrawn. Review the programme before confirming qualification.');
            // The validated qualification source is intentional participation.
            // Exclude that draw before expanding aliases, retaining conflicts from every other sibling.
            $otherIds = app(GroupAssignmentService::class)->assignedElsewhere($main, exceptDrawId: (int) $source->id);
            $aliases = DB::table('player_registrations')->whereIn('registration_id', $otherIds)->pluck('player_id');
            abort_if(DB::table('player_registrations')->where('registration_id', $winner)->whereIn('player_id', $aliases)->exists(), 409, 'The qualifier is already assigned to another draw.');
            $group = $main->groups()->findOrFail($link['target_group_id']);
            $group->registrations()->attach($winner, ['seed' => $link['seed']]);
            $main->registrations()->syncWithoutDetaching([$winner]);
            foreach ($main->drawFixtures()->whereIn('id', $link['pending_fixture_ids'])->lockForUpdate()->get() as $fixture) {
                abort_unless(self::sourceFor($fixture, 2), 409, 'The reserved qualification source changed.');
                $fixture->update(['registration2_id' => $winner]);
            }
            $link['state'] = 'confirmed'; $link['winner_registration_id'] = $winner;
            foreach ([$source, $main] as $candidate) {
                $config = $candidate->settings->playoff_config; $config['_qualification'] = $link;
                $candidate->settings()->update(['playoff_config' => $config]);
                DrawAuditLog::record($candidate->id, 'qualification_confirmed', $candidate->id === $source->id ? $link['source_fixture_id'] : null,
                    ['winner_registration_id' => $winner, 'source_draw_id' => $source->id, 'main_draw_id' => $main->id, 'review_revision' => $revision]);
            }
            return $main->fresh();
        });
    }

    public function structureValid(Draw $draw): bool
    {
        $link = self::metadata($draw);
        if (!$link) return false;
        $source = Draw::find($link['source_draw_id']); $main = Draw::find($link['main_draw_id']);
        if (!$source || !$main || $source->isTeamDraw() || $main->isTeamDraw()
            || (int) $source->event_id !== (int) $main->event_id || (int) $source->category_event_id !== (int) $main->category_event_id
            || self::metadata($source) !== $link || self::metadata($main) !== $link) return false;
        $all = [...$link['qualifiers'], ...$link['direct_a'], ...$link['direct_b']];
        if (collect($all)->unique()->count() !== 7 || app(GroupAssignmentService::class)->hasRepeatedPlayers($all)
            || app(GroupAssignmentService::class)->eligible($source)->whereIn('registration_id', $all)->distinct()->count('registration_id') !== 7) return false;
        $expected = collect($link['qualifiers'])->sort()->values()->all();
        $sourceIds = $source->groups()->with('groupRegistrations')->get()->flatMap(fn ($g) => $g->groupRegistrations->pluck('registration_id'))->map(static fn ($id) => (int) $id)->sort()->values()->all();
        if ($sourceIds !== $expected || $source->drawFixtures()->count() !== 1) return false;
        if ($source->registrations()->reorder()->pluck('registrations.id')->map(static fn ($id) => (int) $id)->sort()->values()->all() !== $expected) return false;
        $mainRoster = [...$link['direct_a'], ...$link['direct_b'], ...($link['state'] === 'confirmed' ? [$link['winner_registration_id']] : [])];
        if ($main->registrations()->reorder()->pluck('registrations.id')->map(static fn ($id) => (int) $id)->sort()->values()->all() !== collect($mainRoster)->sort()->values()->all()) return false;
        $sf = $source->drawFixtures()->first();
        if ((int) $sf->id !== $link['source_fixture_id'] || (int) $sf->draw_group_id !== $link['source_group_id'] || $sf->stage !== 'RR'
            || collect([(int) $sf->registration1_id, (int) $sf->registration2_id])->sort()->values()->all() !== $expected) return false;
        $groups = $main->groups()->with('groupRegistrations')->orderBy('name')->get();
        if ($groups->count() !== 2 || (int) $groups[1]->id !== $link['target_group_id']) return false;
        foreach ([$link['direct_a'], [...$link['direct_b'], ...($link['state'] === 'confirmed' ? [$link['winner_registration_id']] : [])]] as $index => $ids) {
            if ($groups[$index]->groupRegistrations->pluck('registration_id')->map(static fn ($id) => (int) $id)->sort()->values()->all() !== collect($ids)->sort()->values()->all()) return false;
        }
        $rr = $main->drawFixtures()->where('stage', 'RR')->get();
        if ($rr->count() !== 6 || $rr->whereIn('id', $link['pending_fixture_ids'])->count() !== 2) return false;
        $actual = [];
        foreach ($rr as $fixture) {
            $pair = [(int) $fixture->registration1_id, (int) $fixture->registration2_id];
            if (in_array((int) $fixture->id, $link['pending_fixture_ids'], true)) $pair[1] = -1;
            elseif ($fixture->registration1_source_group_id || $fixture->registration2_source_group_id) return false;
            sort($pair); $actual[] = $fixture->draw_group_id.':'.implode(':', $pair);
        }
        $expectedPairs = [];
        foreach ([$link['direct_a'], [...$link['direct_b'], -1]] as $index => $ids) {
            foreach ($ids as $first => $one) foreach (array_slice($ids, $first + 1) as $two) {
                $pair = [$one, $two]; sort($pair); $expectedPairs[] = $groups[$index]->id.':'.implode(':', $pair);
            }
        }
        sort($actual); sort($expectedPairs);
        if ($actual !== $expectedPairs) return false;
        foreach ($rr->whereIn('id', $link['pending_fixture_ids']) as $fixture) {
            if (!self::sourceFor($fixture, 2) || !in_array((int) $fixture->registration1_id, $link['direct_b'], true)
                || (int) $fixture->registration2_id !== (int) ($link['winner_registration_id'] ?? 0)) return false;
        }
        return true;
    }

    public static function groupSize(Draw $draw, DrawGroup $group): int
    {
        $count = $group->relationLoaded('groupRegistrations') ? $group->groupRegistrations->count()
            : ($group->group_registrations_count ?? $group->groupRegistrations()->count());
        $link = self::metadata($draw);
        return (int) $count + ($link && $link['state'] === 'pending' && (int) $draw->id === $link['main_draw_id']
            && (int) $group->id === $link['target_group_id'] ? 1 : 0);
    }

    /** Display-only reserved row; never persisted or accepted as an entrant identifier. */
    public static function projectGroups(Draw $draw, \Illuminate\Support\Collection $groups): \Illuminate\Support\Collection
    {
        $link = self::metadata($draw);
        if (!$link || $link['state'] !== 'pending' || (int) $draw->id !== $link['main_draw_id']) return $groups;
        return $groups->map(function ($group) use ($link) {
            if ((int) $group['id'] === $link['target_group_id']) {
                $group['registrations'] = collect($group['registrations'])->push(['id' => 0, 'display_name' => 'Qualifier 1', 'seed' => 3, 'qualification_pending' => true]);
                $group['qualification_pending'] = true;
            }
            return $group;
        });
    }

    public static function assertScoreMutable(Fixture $fixture): void
    {
        if ($fixture->draw && array_key_exists(FourthPlacePlayoutService::KEY, $fixture->draw->settings?->playoff_config ?? [])) {
            abort_unless(FourthPlacePlayoutService::metadata($fixture->draw), 409, 'Review the linked fourth-place play-out.');
        }
        if ($fixture->draw && FourthPlacePlayoutService::isChild($fixture->draw)) {
            app(FourthPlacePlayoutService::class)->assertScoreMutable($fixture);
        }
        $draw = $fixture->draw; $link = $draw ? self::metadata($draw) : null;
        if (!$link) return;
        if ((int) $draw->id === $link['source_draw_id'] && $link['state'] === 'confirmed') {
            abort(409, 'Qualification is confirmed. Preserve the source result and main-draw identities.');
        }
        if ((int) $draw->id === $link['main_draw_id'] && $link['state'] !== 'confirmed') {
            abort(409, 'Confirm the qualification winner before recording main-draw results.');
        }
        $ids = array_filter([$fixture->registration1_id, $fixture->registration2_id]);
        if (count($ids) !== 2 || app(GroupAssignmentService::class)->eligible($draw)->whereIn('registration_id', $ids)->distinct()->count('registration_id') !== 2) {
            abort(409, 'Both current players must be active, eligible entries before recording this result.');
        }
    }
}
