<?php

namespace App\Services\Draw;

use App\Models\{CategoryEvent, Draw, DrawAuditLog, DrawFormats, Fixture, FlexibleMonradDraw, Player, Registration};
use App\Domain\Entries\Services\EntryService;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

final class FlexibleMonradService
{
    public function eligible(Draw $draw)
    {
        return $this->activeEntries($draw)
            ->whereDoesntHave('draws', fn ($q) => $q->where('draws.category_event_id', $draw->category_event_id)
                ->where('draws.id', '!=', $draw->id));
    }

    private function activeEntries(Draw $draw)
    {
        // Category membership is authoritative even if an old draw pivot still exists.
        $additional = FlexibleMonradDraw::where('draw_id', $draw->id)->first()?->draft['additional_registration_ids'] ?? [];
        $aliases = $draw->registrations()->with('players')
            ->where('competition_replacement->draw_id', $draw->id)->get();
        $sources = $this->categoryEntries($draw, true)->with('players')
            ->whereIn('registrations.id', $aliases->map(fn ($alias) => $alias->competition_replacement['source_registration_id'] ?? null)->filter())->get()->keyBy('id');
        $privateSources = $this->categoryEntries($draw, true, false)->with('players')
            ->whereIn('registrations.id', $aliases->filter(fn ($alias) => ($alias->competition_replacement['entry_mode'] ?? null) === 'private')
                ->map(fn ($alias) => $alias->competition_replacement['source_registration_id'] ?? null)->filter())->get()->keyBy('id');
        $activeAliases = $aliases->filter(function ($alias) use ($draw, $sources, $privateSources) {
            $private = ($alias->competition_replacement['entry_mode'] ?? null) === 'private'
                && (int) ($alias->competition_replacement['category_event_id'] ?? 0) === (int) $draw->category_event_id
                && (int) $draw->categoryEvent?->event_id === (int) $draw->event_id;
            $sourceId = $alias->competition_replacement['source_registration_id'] ?? null;
            if (!$sourceId) return ($private || !$draw->event->isInterprovincialTrials()) && !$alias->categoryEvents()->exists()
                && $alias->players->count() === 1;
            $source = $sources->get($sourceId) ?? ($private ? $privateSources->get($sourceId) : null);
            return $source && $source->players->count() === 1 && $alias->players->count() === 1
                && (int) $source->players->first()->id === (int) $alias->players->first()->id;
        });
        $sourceIds = $activeAliases->map(fn ($alias) => $alias->competition_replacement['source_registration_id'] ?? null)->filter()->all();
        return Registration::with('players')->whereNotIn('registrations.id', $sourceIds)->where(fn ($entries) => $entries
            ->whereIn('registrations.id', $this->categoryEntries($draw)->select('registrations.id'))
            ->orWhereIn('registrations.id', $activeAliases->pluck('id'))
            ->orWhere(fn ($extra) => $extra->whereIn('registrations.id', $additional)
                ->whereNull('competition_replacement')->whereDoesntHave('categoryEvents')));
    }

    /** Read-only roster membership without building the full workspace state. */
    public function activeRegistrationIds(Draw $draw, array $ids): array
    {
        return $this->activeEntries($draw)->whereIn('registrations.id', $ids)->pluck('registrations.id')->all();
    }

    private function categoryEntries(Draw $draw, bool $allowLegacyNullStatus = false, bool $requirePaid = true)
    {
        return Registration::query()->whereHas('categoryEvents', fn ($q) => $q
            ->where('category_events.id', $draw->category_event_id)
            ->where('category_events.event_id', $draw->event_id)
            ->where(fn ($status) => $status->whereNotIn('category_event_registrations.status', [
                'withdrawn', 'withdrawn_pending_refund', 'withdrawn_refunded',
                'refund_requested', 'refunded', 'cancelled',
            ])->when($allowLegacyNullStatus, fn ($status) => $status->orWhereNull('category_event_registrations.status')))
            ->when($requirePaid, fn ($query) => $query->where('category_event_registrations.payment_status_id', 1))
            ->whereNull('category_event_registrations.withdrawn_at')
            ->whereNull('category_event_registrations.deleted_at'));
    }

    public function addSystemPlayer(Draw $draw, int $playerId, int $revision, bool $addPaidEntry = false): void
    {
        DB::transaction(function () use ($draw, $playerId, $revision, $addPaidEntry) {
            $draw = Draw::whereKey($draw->id)->lockForUpdate()->firstOrFail();
            $this->editable($draw);
            CategoryEvent::whereKey($draw->category_event_id)->lockForUpdate()->firstOrFail();
            abort_if($draw->event->isInterprovincialTrials() && ! $addPaidEntry, 422, 'Trials players must be added as paid entries.');
            $record = FlexibleMonradDraw::where('draw_id', $draw->id)->first();
            $this->revision($record, $revision);
            abort_if($record?->graph || $draw->drawFixtures()->exists(), 409, 'Use Edit starting positions before adding players. Existing results and schedules must be preserved.');
            Player::findOrFail($playerId);
            try {
                app(\App\Services\PlayerEligibilityService::class)->assertEligible($playerId, $draw->event_id);
            } catch (\RuntimeException $exception) {
                throw ValidationException::withMessages(['player_id' => $exception->getMessage()]);
            }
            $registrations = Registration::whereHas('players', fn ($q) => $q->whereKey($playerId));
            abort_if((clone $registrations)->whereHas('draws', fn ($q) => $q
                ->where('draws.category_event_id', $draw->category_event_id)->where('draws.id', '!=', $draw->id))->exists(),
                422, 'This player is already assigned to another draw in this category.');
            $alreadyAvailable = $this->eligible($draw)->whereHas('players', fn ($q) => $q->whereKey($playerId))->exists();
            if ($alreadyAvailable && ! $addPaidEntry) {
                return;
            }
            abort_if(! $alreadyAvailable && $this->eligible($draw)->count() >= 64, 422, 'The draw already has the maximum of 64 available players.');
            abort_if((clone $registrations)->whereHas('categoryEvents', fn ($q) => $q->where('category_events.id', $draw->category_event_id))->exists(),
                422, 'This player already has a category entry. Manage the existing entry before adding them to the draw.');
            if ($addPaidEntry) {
                try {
                    $entry = app(EntryService::class)->addPlayerAsAdmin($draw->categoryEvent, $playerId, auth()->user(), 'paid_privately');
                } catch (\RuntimeException $exception) {
                    throw ValidationException::withMessages(['player_id' => $exception->getMessage()]);
                }
                $registration = $entry->registration;
            } else {
                app(\App\Services\PlayerNumberRequirement::class)->ensure($playerId);
                $registration = Registration::create([]);
                $registration->players()->attach($playerId);
            }
            $draw->registrations()->syncWithoutDetaching([$registration->id]);
            $record ??= new FlexibleMonradDraw(['draw_id' => $draw->id]);
            $draft = $record->draft ?? ['size' => 32, 'slots' => []];
            if (! $addPaidEntry) $draft['additional_registration_ids'][] = $registration->id;
            $record->fill(['draft' => $draft, 'revision' => $revision + 1])->save();
            DrawAuditLog::record($draw->id, 'monrad_system_player_added', null, [
                'player_id' => $playerId, 'registration_id' => $registration->id, 'revision' => $record->revision,
                'draw_only' => ! $addPaidEntry,
            ]);
        });
    }

    public function save(Draw $draw, array $draft, int $revision): FlexibleMonradDraw
    {
        return DB::transaction(function () use ($draw, $draft, $revision) {
            $draw = Draw::whereKey($draw->id)->lockForUpdate()->firstOrFail();
            $this->editable($draw);
            $record = FlexibleMonradDraw::where('draw_id', $draw->id)->first();
            $this->revision($record, $revision);
            abort_if($record?->graph || $draw->drawFixtures()->exists(), 409, 'Fixtures already exist. Use an empty draw for the placement editor.');
            $draft = $this->validateDraft($draw, $this->withoutWithdrawnSetupSlots($draw, $draft, $record?->draft ?? []));
            $record ??= new FlexibleMonradDraw(['draw_id' => $draw->id]);
            $record->fill(['draft' => $draft, 'revision' => $revision + 1])->save();
            $format = DrawFormats::where('name', 'Flexible Monrad')->firstOrFail();
            $draw->settings()->updateOrCreate(['draw_id' => $draw->id], ['draw_format_id' => $format->id]);
            DrawAuditLog::record($draw->id, 'monrad_draft_saved', null, ['revision' => $record->revision, 'draft' => $draft]);
            return $record;
        });
    }

    public function generate(Draw $draw, int $revision): FlexibleMonradDraw
    {
        return DB::transaction(function () use ($draw, $revision) {
            $draw = Draw::whereKey($draw->id)->lockForUpdate()->firstOrFail();
            $this->editable($draw);
            $record = FlexibleMonradDraw::where('draw_id', $draw->id)->firstOrFail();
            $this->revision($record, $revision);
            if ($record->graph) return $record;
            abort_if($draw->drawFixtures()->exists(), 409, 'This draw already contains fixtures.');
            $draft = $this->validateDraft($draw, $this->withoutWithdrawnSetupSlots($draw, $record->draft));
            $graph = app(FlexibleMonradCompiler::class)->compile($draft);
            $map = [];
            foreach (FlexibleMonradCompiler::fixtureOrder($graph) as $key) {
                $node = $graph['nodes'][$key];
                $fixture = Fixture::create(['draw_id' => $draw->id, 'stage' => 'FM',
                    'round' => $node['round'], 'match_nr' => count($map) + 1, 'match_status' => 0]);
                $map[$key] = $fixture->id;
            }
            // Also populate the standard links for existing fixture consumers.
            foreach ($graph['nodes'] as $key => $node) {
                foreach ($node['sources'] as $slot => $source) {
                    if (! isset($source['match'])) continue;
                    $from = Fixture::findOrFail($map[$source['match']]);
                    $from->{$source['type'] === 'winner' ? 'parent_fixture_id' : 'loser_parent_fixture_id'} = $map[$key];
                    if ($source['type'] === 'winner') $from->feeder_slot = $slot + 1;
                    $from->save();
                }
            }
            $draw->registrations()->sync($graph['players']);
            $record->fill(['draft' => $draft, 'graph' => $graph, 'fixture_map' => $map, 'revision' => $revision + 1])->save();
            $this->resolve($record);
            DrawAuditLog::record($draw->id, 'monrad_generated', null, ['revision' => $record->revision, 'matches' => count($map)]);
            return $record;
        });
    }

    public function showSeedsPublicly(Draw $draw, int $revision, bool $show): FlexibleMonradDraw
    {
        return DB::transaction(function () use ($draw, $revision, $show) {
            $draw = Draw::whereKey($draw->id)->lockForUpdate()->firstOrFail();
            abort_if($draw->locked, 409, 'The draw is locked.');
            $record = FlexibleMonradDraw::where('draw_id', $draw->id)->lockForUpdate()->firstOrFail();
            $this->revision($record, $revision);
            $draft = $record->draft;
            if ((bool) ($draft['show_seeds_publicly'] ?? false) === $show) return $record;
            $draft['show_seeds_publicly'] = $show;
            $record->fill(['draft' => $draft, 'revision' => $revision + 1])->save();
            DrawAuditLog::record($draw->id, 'monrad_seed_visibility_changed', null, ['show_seeds_publicly' => $show]);
            return $record;
        });
    }

    /** Append tournament-day challenges without regenerating or publishing the draw. */
    public function enableRollingChallenges(Draw $draw, int $revision): FlexibleMonradDraw
    {
        return $this->configureRollingChallenges($draw, $revision, null);
    }

    public function configureRollingChallenges(Draw $draw, int $revision, ?array $stages, ?string $scheduleConfirmation = null): FlexibleMonradDraw
    {
        return DB::transaction(function () use ($draw, $revision, $stages, $scheduleConfirmation) {
            // Share the scheduling/publication sentinel before event/draw locks.
            DB::table('venues')->orderBy('id')->limit(1)->lockForUpdate()->get();
            \App\Models\Event::whereKey($draw->event_id)->lockForUpdate()->firstOrFail();
            $draw = Draw::whereKey($draw->id)->lockForUpdate()->firstOrFail();
            abort_if($draw->locked, 409, 'The draw is locked.');
            abort_unless($draw->settings?->workflow === 'feed_in_monrad', 422, 'Rolling challenges require Feed-in Monrad.');
            $record = FlexibleMonradDraw::where('draw_id', $draw->id)->lockForUpdate()->firstOrFail();
            $this->revision($record, $revision);
            abort_unless($record->graph, 422, 'Generate the base draw first.');
            $wasRolling = (bool) ($record->graph['rolling_challenges'] ?? false);
            $graph = FlexibleMonradCompiler::withRollingChallenges($record->graph, $stages);
            $stages = $graph['rolling_challenge_stages'];
            $before = FlexibleMonradCompiler::selectedRollingStages($record->graph);
            if (($record->graph['rolling_challenges'] ?? false) && $before === $stages) return $record;
            $changed = array_values(array_filter(FlexibleMonradCompiler::allowedChallengeStages($record->graph),
                fn ($key) => in_array($key, $before, true) !== in_array($key, $stages, true)));
            $topChanged = (bool) array_intersect($changed, FlexibleMonradCompiler::ROLLING_STAGES);
            // Editing one independent pair must not rewrite another pair's
            // dependency footprint, including legacy draws with all-base gates.
            foreach (FlexibleMonradCompiler::baseChallengeKeys($record->graph) as $key) {
                if (! in_array($key, $changed, true) && isset($record->graph['nodes'][$key])
                    && (! in_array($key, FlexibleMonradCompiler::ROLLING_STAGES, true) || $wasRolling || ! $topChanged)) {
                    $graph['nodes'][$key] = $record->graph['nodes'][$key];
                }
            }
            if (! $topChanged) {
                foreach (FlexibleMonradCompiler::ROLLING_STAGES as $key) {
                    if (isset($record->graph['nodes'][$key])) $graph['nodes'][$key] = $record->graph['nodes'][$key];
                }
            }
            $modified = array_values(array_filter(array_keys($record->graph['nodes']), fn ($key) => isset($graph['nodes'][$key]['challenge_positions'])
                && $graph['nodes'][$key] != $record->graph['nodes'][$key]));
            $affected = array_values(array_unique(array_merge($changed, $modified)));
            foreach ($affected as $key) $affected = array_merge($affected,
                $this->descendants($record->graph['nodes'], $key), $this->descendants($graph['nodes'], $key));
            $fixtures = $draw->drawFixtures()->lockForUpdate()->with('fixtureResults')->get()->keyBy('id');
            $input = [];
            foreach ($graph['nodes'] as $key => $node) {
                $fixture = $fixtures->get($record->fixture_map[$key] ?? null);
                $input[$key] = ['players' => [$fixture?->registration1_id ? (int) $fixture->registration1_id : null,
                    $fixture?->registration2_id ? (int) $fixture->registration2_id : null],
                    'winner' => $fixture?->winner_registration ? (int) $fixture->winner_registration : null,
                    'walkover' => $fixture?->isWalkover() ?? false,
                    'played' => $fixture && ($fixture->fixtureResults->isNotEmpty() || $fixture->isWalkover())];
            }
            $projection = app(FlexibleMonradProgression::class)->resolve($graph, $input, $this->withdrawn($draw, $graph));
            // Include bookings that the new projection would automatically close;
            // switching from a legacy all-base gate must not remove times silently.
            foreach ($projection['matches'] as $key => $match) {
                if (in_array($match['automatic'], ['challenge_disabled', 'challenge_skipped'], true)
                    && ($record->graph['automatic'][$key] ?? null) !== $match['automatic']) $affected[] = $key;
            }
            $affectedIds = array_values(array_filter(array_map(fn ($key) => $record->fixture_map[$key] ?? null, array_unique($affected))));
            $protected = $fixtures->only($affectedIds)->contains(fn ($fixture) => $fixture->fixtureResults->isNotEmpty()
                || in_array((int) $fixture->match_status, [1, 2, 4], true) || $fixture->isWalkover());
            $started = DrawAuditLog::where('draw_id', $draw->id)->whereIn('fixture_id', $affectedIds)
                ->where('action', 'match_started')->lockForUpdate()->get()->isNotEmpty();
            abort_if($protected || $started, 409, 'A changed challenge or a later dependent match has started or has a result. Use the existing score correction process first.');
            $published = DB::table('published_schedule_assignments')->where('event_id', $draw->event_id)
                ->where('draw_id', $draw->id)->where('fixture_kind', 'individual')->whereIn('fixture_id', $affectedIds)->lockForUpdate()->get();
            abort_if($published->isNotEmpty(), 409, 'A changed challenge or a later dependent match has a published time. Hide its published time through the calendar before changing these choices.');
            $orders = DB::table('order_of_plays')->whereIn('fixture_id', $affectedIds)->orderBy('id')->lockForUpdate()->get();
            $schedules = DB::table('schedules')->where('draw_id', $draw->id)->whereIn('fixture_id', $affectedIds)->orderBy('id')->lockForUpdate()->get();
            $removals = $orders->map(fn ($row) => ['fixture_id' => $row->fixture_id, 'match' => $fixtures[$row->fixture_id]->match_nr,
                'time' => $row->time, 'venue_id' => $row->venue_id, 'court' => $row->court])->all();
            foreach ($schedules as $row) {
                if ($orders->contains(fn ($order) => (int) $order->fixture_id === (int) $row->fixture_id
                    && $order->time === $row->time && (int) $order->venue_id === (int) $row->venue_id)) continue;
                $removals[] = ['fixture_id' => $row->fixture_id, 'match' => $fixtures[$row->fixture_id]->match_nr,
                    'time' => $row->time, 'venue_id' => $row->venue_id, 'court' => null];
            }
            $venueNames = DB::table('venues')->whereIn('id', array_column($removals, 'venue_id'))->pluck('name', 'id');
            foreach ($removals as &$removal) $removal['venue'] = $venueNames[$removal['venue_id']] ?? 'Unassigned venue';
            unset($removal);
            $token = hash_hmac('sha256', json_encode([$draw->id, auth()->id(), $revision, $stages, $orders, $schedules]), (string) config('app.key'));
            if ($removals && ($scheduleConfirmation === null || ! hash_equals($token, $scheduleConfirmation))) {
                throw new \Illuminate\Http\Exceptions\HttpResponseException(response()->json([
                    'message' => 'Review the private match times that must be removed before saving these challenge choices.',
                    'schedule_confirmation' => $token, 'schedule_removals' => $removals,
                ], 409));
            }
            if ($removals) {
                DB::table('order_of_plays')->whereIn('id', $orders->pluck('id'))->delete();
                DB::table('schedules')->whereIn('id', $schedules->pluck('id'))->delete();
                Fixture::where('draw_id', $draw->id)->whereIn('id', $affectedIds)->update(['scheduled' => 0]);
            }
            $map = $record->fixture_map;
            $previousMap = $map;
            $number = (int) $draw->drawFixtures()->max('match_nr');
            foreach ($graph['nodes'] as $key => $node) {
                if (isset($map[$key])) continue;
                $fixture = Fixture::create(['draw_id' => $draw->id, 'stage' => 'FM',
                    'round' => $node['round'], 'match_nr' => ++$number, 'match_status' => 0]);
                $map[$key] = $fixture->id;
            }
            $draft = $record->draft;
            $draft['rolling_challenges'] = true;
            $draft['rolling_challenge_stages'] = $stages;
            $record->fill(['draft' => $draft, 'graph' => $graph, 'fixture_map' => $map, 'revision' => $revision + 1])->save();
            $config = $draw->settings->playoff_config ?? [];
            $draw->settings->update(['playoff_config' => array_replace($config,
                ['rolling_challenges' => true, 'rolling_challenge_stages' => $stages,
                    'challenge_playoffs' => $stages !== [], 'challenge_pairs' => $graph['challenge_pairs']])]);
            $this->resolve($record);
            DrawAuditLog::record($draw->id, $wasRolling ? 'monrad_rolling_challenges_configured' : 'monrad_rolling_challenges_enabled', null,
                ['revision' => $record->revision, 'stages_before' => $before, 'stages_after' => $stages,
                    'added_fixture_ids' => array_values(array_diff_key($map, $previousMap)), 'removed_private_times' => $removals,
                    'previous_orders' => $orders->all(), 'previous_schedules' => $schedules->all()]);
            return $record->refresh();
        });
    }

    public function publish(Draw $draw, int $revision, bool $published): FlexibleMonradDraw
    {
        return DB::transaction(function () use ($draw, $revision, $published) {
            \App\Models\Event::whereKey($draw->event_id)->lockForUpdate()->firstOrFail();
            $draw = Draw::whereKey($draw->id)->lockForUpdate()->firstOrFail();
            if ($draw->published) app(\App\Services\PlusPublicationNotificationService::class)->record($draw, baseline: true);
            abort_if($draw->locked, 409, 'The draw is locked.');
            $record = FlexibleMonradDraw::where('draw_id', $draw->id)->firstOrFail();
            $this->revision($record, $revision);
            abort_if($published && ! in_array($draw->settings?->workflow, ['playoffs', 'monrad', 'custom_monrad', 'feed_in_monrad'], true),
                422, 'Select a draw format before publishing.');
            abort_unless($record->graph, 422, 'Generate and review the fixtures first.');
            $this->resolve($record);
            $draw->update(['published' => $published]);
            $record->increment('revision');
            DrawAuditLog::record($draw->id, $published ? 'monrad_published' : 'monrad_unpublished');
            app(\App\Services\PlusPublicationNotificationService::class)->record($draw);
            return $record->refresh();
        });
    }

    public function reopen(Draw $draw, int $revision, ?string $scheduleConfirmation = null): FlexibleMonradDraw
    {
        return DB::transaction(function () use ($draw, $revision, $scheduleConfirmation) {
            $draw = Draw::whereKey($draw->id)->lockForUpdate()->firstOrFail();
            $this->editable($draw);
            $record = FlexibleMonradDraw::where('draw_id', $draw->id)->firstOrFail();
            $this->revision($record, $revision);
            $fixtures = $draw->drawFixtures()->where('stage', 'FM');
            abort_if((clone $fixtures)->withRecordedResult()->exists(), 409, 'This draw has results. Starting positions cannot be reopened.');
            $ids = $fixtures->pluck('id');
            $orders = DB::table('order_of_plays')->where(fn ($query) => $query->where('draw_id', $draw->id)->orWhereIn('fixture_id', $ids))
                ->orderBy('id')->lockForUpdate()->get();
            $schedules = DB::table('schedules')->where(fn ($query) => $query->where('draw_id', $draw->id)->orWhereIn('fixture_id', $ids))
                ->orderBy('id')->lockForUpdate()->get();
            $published = DB::table('published_schedule_assignments')->where('event_id', $draw->event_id)->where('draw_id', $draw->id)
                ->orderBy('id')->lockForUpdate()->get();
            $token = hash_hmac('sha256', json_encode([$draw->id, auth()->id(), $revision, $orders, $schedules, $published]), (string) config('app.key'));
            if (($orders->isNotEmpty() || $schedules->isNotEmpty() || $published->isNotEmpty() || $scheduleConfirmation !== null)
                && ($scheduleConfirmation === null || !hash_equals($token, $scheduleConfirmation))) {
                throw new \Illuminate\Http\Exceptions\HttpResponseException(response()->json([
                    'message' => 'All scheduled matches for this draw will be deleted. Generated fixtures will also be removed. Edit the starting positions, generate fixtures again, then reschedule this draw. Other draws are unchanged.',
                    'schedule_confirmation' => $token,
                ], 409));
            }
            DB::table('order_of_plays')->whereIn('id', $orders->pluck('id'))->delete();
            DB::table('schedules')->whereIn('id', $schedules->pluck('id'))->delete();
            DB::table('published_schedule_assignments')->whereIn('id', $published->pluck('id'))->delete();
            $draw->update(['oop_created' => false, 'oop_published' => false]);
            $fixtures->delete();
            $record->fill(['graph' => null, 'fixture_map' => null, 'revision' => $revision + 1])->save();
            DrawAuditLog::record($draw->id, 'monrad_draft_reopened', null, ['revision' => $record->revision,
                'schedule_snapshot' => $orders->all(), 'legacy_schedule_snapshot' => $schedules->all(), 'published_schedule_snapshot' => $published->all()]);
            return $record;
        });
    }

    /**
     * Reopen a withdrawal-affected draw while retaining an auditable copy of
     * its complete schedule footprint. Other draws and bookings are untouched.
     *
     * @return array{record: FlexibleMonradDraw, schedule_count: int}
     */
    public function prepareWithdrawalRedraw(Draw $draw, int $revision): array
    {
        return DB::transaction(function () use ($draw, $revision) {
            $draw = Draw::whereKey($draw->id)->lockForUpdate()->firstOrFail();
            abort_if($draw->locked, 409, 'Unlock the draw before preparing a withdrawal redraw.');

            $record = FlexibleMonradDraw::where('draw_id', $draw->id)->lockForUpdate()->firstOrFail();
            $this->revision($record, $revision);
            abort_unless($record->graph, 422, 'Generate fixtures before preparing a withdrawal redraw.');

            $fixtures = $draw->drawFixtures()->where('stage', 'FM');
            abort_if((clone $fixtures)->withRecordedResult()->exists(), 409,
                'This draw has results. Use withdrawal walkovers so completed history is preserved.');

            $withdrawn = $this->withdrawn($draw, $record->graph);
            abort_unless($withdrawn, 422, 'This draw has no withdrawn players to remove.');

            $publishedBefore = (bool) $draw->published;
            $schedulePublishedBefore = (bool) $draw->oop_published;
            $draftBefore = $record->draft;

            $fixtureIds = $fixtures->pluck('id');
            $schedule = DB::table('order_of_plays')
                ->whereIn('fixture_id', $fixtureIds)
                ->orderBy('time')->orderBy('venue_id')->orderBy('court')
                ->get(['fixture_id', 'draw_id', 'venue_id', 'court', 'time', 'duration_minutes', 'gap_minutes', 'round_number'])
                ->map(fn ($row) => (array) $row)->values()->all();

            $draft = $record->draft;
            $draft['slots'] = collect($draft['slots'] ?? [])->reject(fn ($source) =>
                ($source['type'] ?? null) === 'player'
                && in_array((int) ($source['id'] ?? 0), $withdrawn, true)
            )->all();

            DB::table('order_of_plays')->whereIn('fixture_id', $fixtureIds)->delete();
            if (Schema::hasTable('schedules')) {
                DB::table('schedules')->where(function ($query) use ($draw, $fixtureIds) {
                    $query->where('draw_id', $draw->id)
                        ->orWhereIn('fixture_id', $fixtureIds);
                })->delete();
            }
            $fixtures->delete();
            $draw->registrations()->detach($withdrawn);
            $draw->update(['published' => false, 'oop_published' => false, 'oop_created' => false]);
            $record->fill([
                'draft' => $draft,
                'graph' => null,
                'fixture_map' => null,
                'revision' => $revision + 1,
            ])->save();

            DrawAuditLog::record($draw->id, 'monrad_withdrawal_redraw_prepared', null, [
                'withdrawn' => $withdrawn,
                'published_before' => $publishedBefore,
                'schedule_published_before' => $schedulePublishedBefore,
                'draft_before' => $draftBefore,
                'schedule_snapshot' => $schedule,
                'schedule_count' => count($schedule),
            ]);

            return ['record' => $record, 'schedule_count' => count($schedule)];
        });
    }

    /** Declare one confirmed player unavailable for this challenge only. */
    public function challengeDecline(Draw $draw, int $fixtureId, int $registrationId, int $revision, bool $declined, \App\Models\User $actor): FlexibleMonradDraw
    {
        return DB::transaction(function () use ($draw, $fixtureId, $registrationId, $revision, $declined, $actor) {
            $eventId = (int) $draw->event_id;
            \App\Models\Event::whereKey($eventId)->lockForUpdate()->firstOrFail();
            $draw = Draw::whereKey($draw->id)->lockForUpdate()->firstOrFail();
            abort_unless((int) $draw->event_id === $eventId, 409, 'The draw moved. Reload the court list.');
            \Illuminate\Support\Facades\Gate::forUser($actor)->authorize('saveScore', $draw);
            abort_if($draw->locked, 403, 'Draw is locked.');
            $record = FlexibleMonradDraw::where('draw_id', $draw->id)->lockForUpdate()->firstOrFail();
            $this->revision($record, $revision);
            abort_unless(($record->draft['mode'] ?? null) === 'feed_in_monrad' && !($record->graph['rolling_challenges'] ?? false),
                422, 'Challenge declarations require a fixed Feed-in Monrad draw.');
            $key = array_search($fixtureId, array_map('intval', $record->fixture_map ?? []), true);
            abort_unless($key !== false && isset($record->graph['nodes'][$key]['challenge_positions'])
                && ($record->graph['nodes'][$key]['challenge_enabled'] ?? true), 422, 'Choose an active challenge match.');
            $fixtures = $draw->drawFixtures()->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            $results = \App\Models\FixtureResult::whereIn('fixture_id', $fixtures->keys())->orderBy('fixture_id')->orderBy('id')->lockForUpdate()->get()->groupBy('fixture_id');
            foreach ($fixtures as $fixture) $fixture->setRelation('fixtureResults', $results->get($fixture->id, collect()));
            $fixture = $fixtures->get($fixtureId);
            abort_unless($fixture, 404);
            $booking = $fixture->orderOfPlay()->lockForUpdate()->first();
            if ($actor->is_event_score_keeper($eventId)) abort_unless($actor->canScoreVenue($eventId, $booking?->venue_id === null ? null : (int) $booking->venue_id), 403);
            $graph = $record->graph;
            $intent = $graph['challenge_declines'][$key][$registrationId] ?? null;
            if ($intent) abort_unless((int) ($intent['event_id'] ?? 0) === $eventId && (int) ($intent['draw_id'] ?? 0) === (int) $draw->id
                && (int) ($intent['fixture_id'] ?? 0) === $fixtureId && (int) ($intent['registration_id'] ?? 0) === $registrationId,
                409, 'The declaration belongs to a different challenge. Reload before changing it.');
            abort_unless(in_array($registrationId, array_map('intval', $graph['players'] ?? []), true), 422, 'Choose a player in this draw.');
            abort_if($fixture->fixtureResults->isNotEmpty() || $fixture->isWalkover() || $fixture->isRetired()
                || (int) $fixture->match_status === \App\Domain\Draws\Enums\FixtureState::STATUS_PARTIAL,
                422, 'This match has started or has a result. Use its normal result correction instead.');
            $draw->setRelation('flexibleMonrad', $record);
            $projection = ((array) $this->state($draw)['matches'])[$key] ?? [];
            if ($declined) {
                abort_if(!empty($projection['automatic']) || !empty($projection['resolved']), 422, 'This challenge already has an outcome. The previous result or completed result stands.');
                abort_unless(in_array($registrationId, array_map('intval', array_filter($projection['players'] ?? [])), true)
                    && in_array($registrationId, array_map('intval', $this->activeRegistrationIds($draw, [$registrationId])), true)
                    && !array_filter($projection['pending_withdrawal_players'] ?? []), 409, 'This player has not qualified for this challenge, or the draw changed. Reload the court list.');
                $canonical = array_map('intval', $projection['players']);
                abort_if(($fixture->registration1_id && (int) $fixture->registration1_id !== $canonical[0])
                    || ($fixture->registration2_id && (int) $fixture->registration2_id !== $canonical[1]),
                    409, 'The saved participants conflict with this challenge. Reload and review the pairing.');
                if ($intent && (int) ($intent['fixture_id'] ?? 0) === $fixtureId) return $record;
                $graph['challenge_declines'][$key][$registrationId] = ['fixture_id' => $fixtureId, 'event_id' => $eventId, 'draw_id' => (int) $draw->id,
                    'registration_id' => $registrationId, 'recorded_by' => (int) $actor->id, 'recorded_at' => now()->toIso8601String()];
            } else {
                if (!$intent) return $record;
                abort_unless((int) ($intent['fixture_id'] ?? 0) === $fixtureId, 409, 'This challenge changed. Reload before cancelling its declaration.');
                unset($graph['challenge_declines'][$key][$registrationId]);
                if (!$graph['challenge_declines'][$key]) unset($graph['challenge_declines'][$key]);
                if (!$graph['challenge_declines']) unset($graph['challenge_declines']);
            }
            $record->update(['graph' => $graph]);
            // Pending intent never synchronizes participants or touches bookings.
            // A fully qualified pair uses the normal canonical result resolver.
            $after = ((array) $this->state($draw)['matches'])[$key] ?? [];
            if (($after['automatic'] ?? null) === 'challenge_declined') {
                // A declaration changes this challenge only. Do not reconcile
                // unrelated absence routes, entries or automatic bookings here.
                $graph = $record->graph;
                $graph['automatic'][$key] = 'challenge_declined';
                if ($booking) $graph['absence_bookings'][$key] = $booking->getAttributes();
                $record->update(['graph' => $graph]);
                $fixture->update(['registration1_id' => $after['players'][0], 'registration2_id' => $after['players'][1],
                    'winner_registration' => $after['winner'], 'match_status' => 3, 'scheduled' => 0]);
                DB::table('order_of_plays')->where('fixture_id', $fixtureId)->delete();
                DB::table('schedules')->where('draw_id', $draw->id)->where('fixture_id', $fixtureId)->delete();
            }
            $record->increment('revision');
            DrawAuditLog::record($draw->id, $declined ? 'challenge_declined' : 'challenge_decline_cancelled', $fixtureId,
                ['registration_id' => $registrationId, 'scope' => 'match', 'actor_id' => (int) $actor->id, 'revision' => $record->revision]);
            return $record->refresh();
        });
    }

    public function score(Draw $draw, int $fixtureId, ?array $sets, int $revision, bool $resetDependents, ?int $decidingPointWinnerId = null, ?int $walkoverWinnerId = null, ?int $retiredRegistrationId = null, string $absenceScope = 'match', ?string $walkoverReason = null, bool $walkoverReasonProvided = false): FlexibleMonradDraw
    {
        return DB::transaction(function () use ($draw, $fixtureId, $sets, $revision, $resetDependents, $decidingPointWinnerId, $walkoverWinnerId, $retiredRegistrationId, $absenceScope, $walkoverReason, $walkoverReasonProvided) {
            abort_unless(in_array($absenceScope, ['match', 'event'], true)
                && ($absenceScope !== 'event' || $walkoverWinnerId !== null || $retiredRegistrationId !== null), 422, 'Choose an absence scope for a walkover or retirement.');
            \App\Models\Event::whereKey($draw->event_id)->lockForUpdate()->firstOrFail();
            $draw = Draw::whereKey($draw->id)->lockForUpdate()->firstOrFail();
            app(MedicalWalkover::class)->validate($draw, $walkoverReason, $walkoverWinnerId);
            if ($absenceScope === 'event') \Illuminate\Support\Facades\Gate::authorize('recordEventAbsence', $draw);
            abort_if($draw->locked, 409, 'The draw is locked.');
            $record = FlexibleMonradDraw::where('draw_id', $draw->id)->lockForUpdate()->firstOrFail();
            $this->revision($record, $revision);
            $key = array_search($fixtureId, $record->fixture_map ?? [], true);
            abort_if($key === false, 404);
            $existing = $draw->drawFixtures()->whereKey($fixtureId)->lockForUpdate()->firstOrFail();
            // Cached clients do not know this field. Only an explicit reason
            // choice may reclassify an otherwise unchanged historical W/O.
            if (!$walkoverReasonProvided && $walkoverReason === null && $sets === null && $retiredRegistrationId === null
                && $existing->isWalkover() && $walkoverWinnerId !== null && (int) $existing->winner_registration === $walkoverWinnerId) {
                $walkoverReason = $existing->walkover_reason;
            }
            if ($sets === null && $retiredRegistrationId === null && $walkoverWinnerId !== null
                && ($walkoverReason !== null || $existing->walkover_reason !== null)
                && $existing->isWalkover() && (int) $existing->winner_registration === $walkoverWinnerId
                && in_array($walkoverWinnerId, [(int) $existing->registration1_id, (int) $existing->registration2_id], true)
                && count(array_unique(array_filter([(int) $existing->registration1_id, (int) $existing->registration2_id]))) === 2
                && !$existing->fixtureResults()->exists()) {
                $cause = \Illuminate\Support\Facades\DB::table('event_competition_absences')->where('event_id', $draw->event_id)
                    ->where('registration_id', app(MedicalWalkover::class)->loser($existing))->exists();
                if (($absenceScope === 'event') === $cause) {
                    \Illuminate\Support\Facades\Gate::authorize('saveScore', $draw);
                    $booking = \App\Models\OrderOfPlay::where('fixture_id', $fixtureId)->lockForUpdate()->first();
                    $actor = auth()->user();
                    if ($actor->is_event_score_keeper($draw->event_id)) {
                        abort_unless($booking && $actor->canScoreVenue($draw->event_id, (int) $booking->venue_id), 403);
                    }
                    app(MedicalWalkover::class)->annotate($draw, $record, $existing, $walkoverReason);
                    return $record->refresh();
                }
            }
            $reconciled = $this->resolve($record);
            $fixtures = $draw->drawFixtures()->with('fixtureResults')->get()->keyBy('id');
            $fixture = $fixtures->get($fixtureId);
            abort_unless($fixture, 404);
            $projection = $this->progression($record, $fixtures, $this->withdrawn($draw, $record->graph))['matches'][$key];
            abort_if(($projection['automatic'] ?? null) === 'previous_result', 422,
                'The previous result stands. Correct the original match instead.');
            $absent = app(EventCompetitionAbsenceService::class)->ids((int) $draw->event_id);
            abort_if($absenceScope === 'match' && array_intersect(array_filter([
                $fixture->retiredRegistrationId(), $fixture->isWalkover()
                    ? ((int) $fixture->winner_registration === (int) $fixture->registration1_id ? (int) $fixture->registration2_id : (int) $fixture->registration1_id) : null,
            ]), $absent), 422, 'This player is already unavailable for the rest of the event. Restore their event participation before choosing match only.');
            if ($sets !== null || $walkoverWinnerId !== null || $retiredRegistrationId !== null) {
                if (isset($record->graph['nodes'][$key]['challenge_positions'])) {
                    $challenge = $this->progression($record, $fixtures, $this->withdrawn($draw, $record->graph))['matches'][$key];
                    abort_unless(in_array($challenge['challenge_status'], ['ready', 'completed'], true)
                        && ! array_intersect(array_filter($challenge['players']), $this->withdrawn($draw, $record->graph)), 422,
                        $challenge['skip_reason'] ?? 'Wait for both challenge players and their required earlier results before entering a score.');
                }
                abort_unless($fixture->registration1_id && $fixture->registration2_id && (int) $fixture->registration1_id !== (int) $fixture->registration2_id, 422,
                    'Both active players must qualify before entering a score. Withdrawals advance by walkover.');
            }
            if ($walkoverWinnerId !== null) {
                abort_unless($sets === null && $decidingPointWinnerId === null && $retiredRegistrationId === null
                    && in_array($walkoverWinnerId, [(int) $fixture->registration1_id, (int) $fixture->registration2_id], true), 422,
                    'Choose a current player as the walkover winner without set scores.');
            }
            if ($retiredRegistrationId !== null) {
                abort_unless($sets !== null && $walkoverWinnerId === null && $decidingPointWinnerId === null
                    && in_array($retiredRegistrationId, [(int) $fixture->registration1_id, (int) $fixture->registration2_id], true), 422,
                    'Choose a current player who retired and enter the score reached.');
                $fixture->setRelation('draw', $draw);
                $validation = app(\App\Domain\Draws\Services\ScoreValidationService::class)->validateRetirement($fixture, $sets);
                abort_unless($validation['valid'], 422, $validation['message']);
            }
            if ($sets !== null && $retiredRegistrationId === null) {
                $settings = $draw->settings;
                if ($settings?->score_format) {
                    $draw->setRelation('settings', $settings);
                    $fixture->setRelation('draw', $draw);
                    $validation = app(\App\Domain\Draws\Services\ScoreValidationService::class)
                        ->validate($fixture, $sets, $decidingPointWinnerId);
                    if (! $validation['valid']) {
                        throw \Illuminate\Validation\ValidationException::withMessages([
                            'sets' => $validation['message'],
                        ]);
                    }
                } else {
                    app(FlexibleMonradScoreValidator::class)->validate(
                        $sets,
                        (int) ($settings?->num_sets ?: 3),
                        $settings?->requiresFullSets() ?? true,
                    );
                }
            }
            if ($sets !== null) $sets = array_map(fn ($set) => array_map('intval', $set), $sets);
            $newWinner = $sets === null ? $walkoverWinnerId : app(\App\Services\IndividualMatchOutcomeService::class)->winnerFromSets($fixture, $sets, $decidingPointWinnerId);
            if ($retiredRegistrationId !== null) $newWinner = $retiredRegistrationId === (int) $fixture->registration1_id ? (int) $fixture->registration2_id : (int) $fixture->registration1_id;
            // Legacy flexible draws without an explicit format retain their agreed set-count validator.
            if ($sets !== null && $retiredRegistrationId === null && ! $draw->settings?->score_format) {
                $newWinner = count(array_filter($sets, fn ($set) => $set[0] > $set[1])) > count($sets) / 2
                    ? $fixture->registration1_id : $fixture->registration2_id;
            }
            $previousWinner = $fixture->winner_registration;
            $previousWalkover = $fixture->isWalkover();
            $previousWalkoverReason = $fixture->walkover_reason;
            $previousRetiredRegistrationId = $fixture->retiredRegistrationId();
            $old = $fixture->fixtureResults->sortBy('set_nr')->map(fn ($r) => [(int) $r->registration1_score, (int) $r->registration2_score])->values()->all();
            if ($old === ($sets ?? []) && (int) $newWinner === (int) $fixture->winner_registration
                && $fixture->isWalkover() === ($walkoverWinnerId !== null) && $fixture->retiredRegistrationId() === $retiredRegistrationId
                && $fixture->walkover_reason === $walkoverReason) {
                if ($reconciled) $record->increment('revision');
                if ($absenceScope === 'event') {
                    app(EventCompetitionAbsenceService::class)->record($fixture,
                        $retiredRegistrationId ?? ((int) $fixture->registration1_id === $walkoverWinnerId
                            ? (int) $fixture->registration2_id : (int) $fixture->registration1_id));
                    return $record->refresh();
                }
                return $record;
            }
            if ($fixture->isWalkover()) {
                $loser = (int) $fixture->registration1_id === (int) $fixture->winner_registration ? (int) $fixture->registration2_id : (int) $fixture->registration1_id;
                $graph = $record->graph;
                $intent = $graph['challenge_declines'][$key][$loser] ?? null;
                if ($intent && (int) ($intent['event_id'] ?? 0) === (int) $draw->event_id
                    && (int) ($intent['draw_id'] ?? 0) === (int) $draw->id && (int) ($intent['fixture_id'] ?? 0) === $fixtureId
                    && (int) ($intent['registration_id'] ?? 0) === $loser) {
                    unset($graph['challenge_declines'][$key][$loser]);
                    if (!$graph['challenge_declines'][$key]) unset($graph['challenge_declines'][$key]);
                    if (!$graph['challenge_declines']) unset($graph['challenge_declines']);
                    $record->update(['graph' => $graph]);
                    DrawAuditLog::record($draw->id, 'challenge_decline_cancelled', $fixtureId,
                        ['registration_id' => $loser, 'reason' => 'Explicit result correction', 'original_declaration' => $intent]);
                }
            }
            $changedWinner = $fixture->winner_registration && (int) $newWinner !== (int) $fixture->winner_registration;
            $descendants = $this->descendants($record->graph['nodes'], $key);
            $affected = array_values(array_filter($descendants, fn ($k) => ($fixtures[$record->fixture_map[$k]]->fixtureResults->isNotEmpty() || $fixtures[$record->fixture_map[$k]]->isWalkover())));
            $resetResults = [];
            if ($changedWinner && $affected && ! $resetDependents) {
                abort(409, 'This correction changes later scored matches: '.implode(', ', array_map(fn ($k) => 'Match '.$fixtures[$record->fixture_map[$k]]->match_nr, $affected)).'. Confirm resetting these results before continuing.');
            }
            if ($changedWinner) {
                foreach ($descendants as $child) {
                    $next = $fixtures[$record->fixture_map[$child]];
                    if ($next->fixtureResults->isNotEmpty() || $next->isWalkover()) {
                        $resetResults[] = ['fixture_id' => $next->id, 'winner' => $next->winner_registration,
                            'players' => [$next->registration1_id, $next->registration2_id], 'walkover' => $next->isWalkover(), 'retired_registration_id' => $next->retiredRegistrationId(),
                            'sets' => $next->fixtureResults->sortBy('set_nr')->map(fn ($r) => [$r->registration1_score, $r->registration2_score])->values()->all()];
                    }
                    $next->fixtureResults()->delete();
                    $next->update(['winner_registration' => null, 'match_status' => 0, 'walkover_reason' => null]);
                }
            }
            $fixture->fixtureResults()->delete();
            foreach ($sets ?? [] as $i => [$a, $b]) {
                $complete = $retiredRegistrationId === null || app(\App\Domain\Draws\Services\ScoreValidationService::class)->retirementSetComplete($fixture, $i, $a, $b, count($sets));
                $fixture->fixtureResults()->create(['set_nr' => $i + 1,
                    'registration1_score' => $a, 'registration2_score' => $b,
                    'winner_registration' => !$complete || (int) $a === (int) $b ? null : ($a > $b ? $fixture->registration1_id : $fixture->registration2_id),
                    'loser_registration' => !$complete || (int) $a === (int) $b ? null : ($a > $b ? $fixture->registration2_id : $fixture->registration1_id)]);
            }
            $fixture->update(['winner_registration' => $newWinner, 'walkover_reason' => $walkoverWinnerId !== null ? $walkoverReason : null, 'match_status' => $retiredRegistrationId !== null ? \App\Domain\Draws\Enums\FixtureState::STATUS_RETIRED : ($walkoverWinnerId !== null ? 3 : ($newWinner ? 1 : 0))]);
            if ($absenceScope === 'event') {
                app(EventCompetitionAbsenceService::class)->record($fixture,
                    $retiredRegistrationId ?? ((int) $fixture->registration1_id === $walkoverWinnerId
                        ? (int) $fixture->registration2_id : (int) $fixture->registration1_id), false);
            }
            $this->resolve($record);
            $record->increment('revision');
            DrawAuditLog::record($draw->id, 'monrad_score_changed', $fixtureId, ['before' => $old, 'previous_winner' => $previousWinner, 'previous_walkover' => $previousWalkover, 'previous_retired_registration_id' => $previousRetiredRegistrationId, 'after' => $sets, 'walkover_winner_id' => $walkoverWinnerId, 'retired_registration_id' => $retiredRegistrationId, 'deciding_point_winner_id' => $decidingPointWinnerId,
                'previous_walkover_reason' => $previousWalkoverReason, 'walkover_reason' => $walkoverReason, 'reset_matches' => $changedWinner ? $affected : [], 'reset_results' => $resetResults, 'revision' => $record->revision]);
            app(\App\Services\MatchResultNotificationService::class)->record($fixture);
            if ($absenceScope === 'event') {
                $unavailable = $retiredRegistrationId ?? ((int) $fixture->registration1_id === $walkoverWinnerId
                    ? (int) $fixture->registration2_id : (int) $fixture->registration1_id);
                app(EventCompetitionAbsenceService::class)->record($fixture, $unavailable);
            }
            return $record->refresh();
        });
    }

    public function state(Draw $draw): array
    {
        $record = FlexibleMonradDraw::where('draw_id', $draw->id)->first();
        $eligible = $this->eligible($draw)->get();
        $assigned = $record?->graph['players'] ?? array_column(array_filter($record?->draft['slots'] ?? [], fn ($s) => $s['type'] === 'player'), 'id');
        $withdrawn = $record?->graph ? $this->withdrawn($draw, $record->graph) : array_values(array_diff(
            $assigned, $this->activeEntries($draw)->whereIn('registrations.id', $assigned)->pluck('registrations.id')->all()
        ));
        if (! $record?->graph) {
            $withdrawn = array_values(array_unique(array_merge($withdrawn, $this->withdrawnSetupIds($draw))));
            $assigned = array_values(array_unique(array_merge($assigned, $withdrawn)));
        }
        $lateWithdrawals = array_values(array_unique(array_merge(
            array_map('intval', array_keys($record?->graph['late_withdrawals'] ?? [])),
            $draw->published ? $withdrawn : []
        )));
        $players = $eligible->merge(Registration::with('players')->whereIn('id', $assigned)->get())
            ->map(fn ($r) => ['id' => $r->id, 'name' => $r->displayName(),
                'profiles' => $r->players->map(fn ($player) => [
                    'name' => trim($player->full_name),
                    'url' => URL::signedRoute('public.player.profile', $player),
                ])->filter(fn ($profile) => $profile['name'] !== '')->values()->all(),
                'eligible' => $eligible->contains('id', $r->id) && ! in_array($r->id, $withdrawn, true),
                'withdrawn' => in_array($r->id, $withdrawn, true),
                'late_withdrawal' => in_array($r->id, $lateWithdrawals, true)])->values();
        $fixtures = $draw->drawFixtures()->where('stage', 'FM')->with(['fixtureResults', 'oop.venue'])->get()->keyBy('id');
        $starts = DrawAuditLog::where('draw_id', $draw->id)->where('action', 'match_started')->pluck('fixture_id');
        $swappable = $players->filter(fn ($player) => $player['eligible'] && !$player['withdrawn']
            && !app(AlternateReplacementService::class)->hasStarted($draw, (int) $player['id'], $fixtures, false, $starts))->pluck('id')->all();
        $reconciledWithdrawals = array_map('intval', $record?->graph['withdrawn'] ?? []);
        $pendingWithdrawals = array_values(array_diff($withdrawn, $reconciledWithdrawals));
        // Until an organiser chooses redraw or continuation, retain both names
        // and leave the winner unresolved. The published bracket can show the
        // red withdrawal status without making the operational decision itself.
        $progression = $record?->graph ? $this->progression($record, $fixtures, $reconciledWithdrawals) : ['matches' => [], 'positions' => []];
        $matches = [];
        $eventAbsences = app(EventCompetitionAbsenceService::class)->ids((int) $draw->event_id);
        foreach ($record?->graph['nodes'] ?? [] as $key => $node) {
            $fx = $fixtures->get($record->fixture_map[$key]);
            if (! $fx) continue;
            $absentPlayer = $fx->retiredRegistrationId() ?? ($fx->isWalkover()
                ? ((int) $fx->winner_registration === (int) $fx->registration1_id ? (int) $fx->registration2_id : (int) $fx->registration1_id) : null);
            $matches[$key] = $node + $progression['matches'][$key] + ['id' => $fx->id, 'number' => $fx->match_nr, 'walkover' => $fx->isWalkover(), 'retired' => $fx->isRetired(), 'retired_registration_id' => $fx->retiredRegistrationId(),
                'absence_scope' => in_array($absentPlayer, $eventAbsences, true) ? 'event' : 'match',
                'pending_withdrawal_players' => array_map(fn ($id) => in_array((int) $id, $pendingWithdrawals, true) ? (int) $id : null,
                    $progression['matches'][$key]['players']),
                'schedule' => $fx->oop ? ['time' => $fx->oop->time, 'court' => $fx->oop->court, 'venue' => $fx->oop->venue?->name] : null,
                'sets' => $fx->fixtureResults->sortBy('set_nr')->map(fn ($r) => [$r->registration1_score, $r->registration2_score])->values()->all()];
        }
        $draft = $record?->draft ?? ['size' => 32, 'slots' => []];
        $setupSlotsRemoved = false;
        if (! $record?->graph && ! $draw->published && ! $draw->locked) {
            $cleaned = $this->withoutWithdrawnSetupSlots($draw, $draft);
            $setupSlotsRemoved = $cleaned !== $draft;
            $draft = $cleaned;
        }
        // Slot paths are object keys in the editor, including for an empty saved draft.
        $draft['seed_layout'] = FlexibleMonradSeedLayout::applies($draft);
        $draft['slots'] = (object) $draft['slots'];
        return ['revision' => $record?->revision ?? 0, 'draft' => $draft, 'setup_withdrawals_removed' => $setupSlotsRemoved,
            'main_draw_seed_layout' => FlexibleMonradSeedLayout::applies($draft),
            'challenge_playoffs' => (bool) ($record?->graph['challenge_playoffs'] ?? $draft['challenge_playoffs'] ?? false),
            'rolling_challenges' => (bool) ($record?->graph['rolling_challenges'] ?? false),
            'rolling_challenge_stages' => FlexibleMonradCompiler::selectedRollingStages($record?->graph ?? []),
            'challenge_stage_options' => FlexibleMonradCompiler::challengeOptions($record?->graph ?? []),
            'base_positions' => $progression['base_positions'] ?? [],
            'positions_complete' => $progression['positions_complete'] ?? false,
            'best_of' => (int) ($draw->settings?->num_sets ?: 3),
            'score_set_types' => $draw->settings?->score_format
                ? \App\Domain\Draws\Services\TennisScoreFormat::get($draw->settings->score_format)['set_types']
                : ($draw->settings?->requiresFullSets() === false ? [] : ((int) ($draw->settings?->num_sets ?: 3) === 3
                    ? ['full', 'full', 'match_tiebreak'] : array_fill(0, (int) ($draw->settings?->num_sets ?: 3), 'full'))),
            'score_max_sets' => $draw->settings?->score_format
                ? \App\Domain\Draws\Services\TennisScoreFormat::maxSets($draw->settings->score_format) : (int) ($draw->settings?->num_sets ?: 3),
            'score_guidance' => $draw->settings?->score_format
                ? \App\Domain\Draws\Services\TennisScoreFormat::rules($draw->settings->score_format)
                : ($draw->settings?->requiresFullSets() === false ? 'Custom set scores allowed.' : 'Enter completed sets using the configured match format.'),
            'generated' => (bool) $record?->graph, 'published' => (bool) $draw->published, 'locked' => (bool) $draw->locked,
            'reopen_blocker' => $draw->drawFixtures()->where('stage', 'FM')->withRecordedResult()->exists()
                ? 'Results have been recorded. Starting positions cannot be reopened.'
                : null,
            'reopen_has_schedule' => DB::table('order_of_plays')->where('draw_id', $draw->id)->exists()
                || DB::table('schedules')->where('draw_id', $draw->id)->exists()
                || DB::table('published_schedule_assignments')->where('draw_id', $draw->id)->exists(),
            'players' => $players, 'swappable_registration_ids' => $swappable, 'matches' => (object) $matches,
            'positions' => app(CavaliersFinalPositions::class)->project($draw, collect($progression['positions']), 'player')->all(),
            'has_withdrawals' => (bool) $withdrawn,
            'withdrawals_pending' => (bool) array_diff($withdrawn, $record?->graph['withdrawn'] ?? [])];
    }

    public function reconcileWithdrawals(Draw $draw, int $revision): FlexibleMonradDraw
    {
        return DB::transaction(function () use ($draw, $revision) {
            $draw = Draw::whereKey($draw->id)->lockForUpdate()->firstOrFail();
            abort_if($draw->locked, 409, 'The draw is locked.');
            $record = FlexibleMonradDraw::where('draw_id', $draw->id)->firstOrFail();
            $this->revision($record, $revision);
            abort_unless($record->graph, 422, 'Generate fixtures first.');
            if ($this->resolve($record)) $record->increment('revision');
            return $record->refresh();
        });
    }

    private function withdrawn(Draw $draw, array $graph): array
    {
        $active = $this->activeRegistrationIds($draw, $graph['players']);
        // A reconciled withdrawal cannot silently re-enter an already played graph.
        return array_values(array_unique(array_merge($graph['withdrawn'] ?? [], array_diff($graph['players'], $active),
            array_intersect($graph['players'], app(EventCompetitionAbsenceService::class)->ids((int) $draw->event_id)))));
    }

    /** Shared read-only projection for workspaces, scoring and scheduling guides. */
    public function progression(FlexibleMonradDraw $record, $fixtures, array $withdrawn): array
    {
        $input = [];
        $progressionDraw = Draw::with('settings')->findOrFail($record->draw_id);
        foreach ($record->fixture_map as $key => $id) {
            $fixture = $fixtures->get($id);
            abort_unless($fixture, 409, 'A generated fixture is missing. Restore the draw before continuing.');
            $fixture->setRelation('draw', $progressionDraw);
            $input[$key] = ['players' => [$fixture->registration1_id ? (int) $fixture->registration1_id : null,
                $fixture->registration2_id ? (int) $fixture->registration2_id : null],
                'winner' => $fixture->winner_registration ? (int) $fixture->winner_registration : null,
                'walkover' => $fixture->isWalkover(), 'retired' => $fixture->isRetired(),
                'id' => (int) $fixture->id, 'number' => (int) $fixture->match_nr,
                'sets' => $fixture->fixtureResults->sortBy('set_nr')->map(fn ($row) => [(int) $row->registration1_score, (int) $row->registration2_score])->values()->all(),
                'previous_eligible' => (int) $fixture->match_status !== \App\Domain\Draws\Enums\FixtureState::STATUS_PARTIAL
                    && $fixture->fixtureResults->isNotEmpty() && (int) $fixture->winner_registration > 0,
                'canonical_settled' => (int) $fixture->match_status !== \App\Domain\Draws\Enums\FixtureState::STATUS_PARTIAL
                    && (int) $fixture->winner_registration > 0
                    && app(\App\Services\IndividualMatchOutcomeService::class)->winner($fixture) === (int) $fixture->winner_registration,
                'played' => $fixture->fixtureResults->isNotEmpty() || $fixture->isWalkover()];
        }
        $graph = $record->graph;
        $graph['carry_previous_results'] = ($record->draft['mode'] ?? null) === 'feed_in_monrad';
        $graph['live_challenge_slots'] = ($record->draft['mode'] ?? null) === 'feed_in_monrad';
        $graph['challenge_decline_context'] = ['event_id' => (int) $progressionDraw->event_id, 'draw_id' => (int) $record->draw_id];
        return app(FlexibleMonradProgression::class)->resolve($graph, $input, $withdrawn);
    }

    private function resolve(FlexibleMonradDraw $record): bool
    {
        $draw = Draw::findOrFail($record->draw_id);
        $fixtures = $draw->drawFixtures()->with('fixtureResults')->get()->keyBy('id');
        $withdrawn = $this->withdrawn($draw, $record->graph);
        $progression = $this->progression($record, $fixtures, $withdrawn);
        $automatic = [];
        $notificationPairs = [];
        $notify = [];
        $changed = false;
        foreach ($progression['matches'] as $key => $match) {
            $fixture = $fixtures[$record->fixture_map[$key]];
            if ($match['automatic']) $automatic[$key] = $match['automatic'];
            if ($match['automatic'] === 'walkover' && !array_filter($match['byes'] ?? [])) {
                $pair = array_map(fn ($slot) => $match['players'][$slot] ?? $match['withdrawn_players'][$slot] ?? null, [0, 1]);
                $absent = array_values(array_filter($match['withdrawn_players'] ?? []));
                if (count(array_unique(array_filter($pair))) === 2 && count($absent) === 1
                    && in_array($absent[0], $withdrawn, true) && in_array($match['winner'], $pair, true)) {
                    // Persist the exact resolved pair before clearing the inactive
                    // side. Pending feeder labels and byes never create recipients.
                    $notificationPairs[$key] = ['players' => $pair, 'winner' => $match['winner'], 'unavailable' => $absent[0]];
                    $priorPair = $record->graph['notification_pairs'][$key] ?? null;
                    if (($record->graph['automatic'][$key] ?? null) !== 'walkover'
                        || ($priorPair !== null && $priorPair !== $notificationPairs[$key])) $notify[] = $fixture->id;
                }
            }
            if ($fixture->fixtureResults->isNotEmpty() || $fixture->isWalkover()) continue;
            $status = in_array($match['automatic'], ['challenge_skipped', 'challenge_disabled', 'previous_result'], true) ? 5 : ($match['resolved'] ? 3 : 0);
            // Rebuilding other paths must not take an unchanged, active match off court.
            if ($status === 0 && ! $match['automatic']
                && (int) $fixture->match_status === \App\Domain\Draws\Enums\FixtureState::STATUS_PARTIAL
                && $fixture->registration1_id && $fixture->registration2_id
                && (int) $fixture->registration1_id !== (int) $fixture->registration2_id
                && [(int) $fixture->registration1_id, (int) $fixture->registration2_id] === array_map('intval', $match['players'])) {
                $status = \App\Domain\Draws\Enums\FixtureState::STATUS_PARTIAL;
            }
            $fixture->fill(['registration1_id' => $match['players'][0], 'registration2_id' => $match['players'][1],
                'winner_registration' => $match['winner'], 'match_status' => $status]);
            $changed = $fixture->isDirty() || $changed;
            $fixture->save();
        }
        $graph = $record->graph;
        // Keep the exact working footprint before automatic absence outcomes
        // remove court bookings. Corrections must not invent a new time.
        $bookingsChanged = false;
        foreach (array_keys($automatic) as $automaticKey) {
            $booking = DB::table('order_of_plays')->where('fixture_id', $record->fixture_map[$automaticKey])->first();
            if ($booking && ($graph['absence_bookings'][$automaticKey] ?? null) !== (array) $booking) {
                $graph['absence_bookings'][$automaticKey] = (array) $booking;
                $bookingsChanged = true;
            }
        }
        $previousAutomatic = $graph['automatic'] ?? [];
        ksort($previousAutomatic);
        ksort($automatic);
        if ($bookingsChanged || ($graph['withdrawn'] ?? []) !== $withdrawn || $previousAutomatic !== $automatic
            || ($graph['notification_pairs'] ?? []) !== $notificationPairs) {
            DrawAuditLog::record($draw->id, 'monrad_withdrawals_resolved', null,
                ['withdrawn' => $withdrawn, 'automatic' => $automatic, 'previous_automatic' => $graph['automatic'] ?? []]);
            $graph['withdrawn'] = $withdrawn;
            $graph['automatic'] = $automatic;
            $graph['notification_pairs'] = $notificationPairs;
            $record->update(['graph' => $graph]);
            $changed = true;
        }
        if ($withdrawn) $draw->registrations()->detach($withdrawn);
        $closedIds = array_map(fn ($key) => $record->fixture_map[$key], array_keys($automatic));
        if ($closedIds) {
            $flags = Fixture::where('draw_id', $draw->id)->whereIn('id', $closedIds)
                ->where(fn ($q) => $q->whereNull('scheduled')->orWhere('scheduled', '!=', 0))->update(['scheduled' => 0]);
            $orders = DB::table('order_of_plays')->whereIn('fixture_id', $closedIds)->delete();
            $schedules = DB::table('schedules')->where('draw_id', $draw->id)->whereIn('fixture_id', $closedIds)->delete();
            $changed = $changed || $flags > 0 || $orders > 0 || $schedules > 0;
        }
        foreach ($notify as $fixtureId) {
            app(\App\Services\MatchResultNotificationService::class)->record(Fixture::findOrFail($fixtureId));
        }
        return $changed;
    }

    private function descendants(array $nodes, string $key): array
    {
        $found = [];
        $queue = [$key];
        while ($queue) {
            $source = array_shift($queue);
            foreach ($nodes as $id => $node) {
                if (isset($found[$id])) continue;
                foreach (FlexibleMonradCompiler::dependencies($node) as $dependency) {
                    if ($dependency === $source) {
                        $found[$id] = true;
                        $queue[] = $id;
                    }
                }
            }
        }
        return array_keys($found);
    }

    private function withdrawnSetupIds(Draw $draw): array
    {
        return Registration::whereHas('categoryEvents', fn ($query) => $query
            ->where('category_events.id', $draw->category_event_id)
            ->where('category_events.event_id', $draw->event_id)
            ->where(fn ($entry) => $entry
                ->whereIn('category_event_registrations.status', ['withdrawn', 'withdrawn_pending_refund', 'withdrawn_refunded'])
                ->orWhereNotNull('category_event_registrations.withdrawn_at')))
            ->pluck('registrations.id')->map(fn ($id) => (int) $id)->all();
    }

    private function withoutWithdrawnSetupSlots(Draw $draw, array $draft, ?array $savedDraft = null): array
    {
        if (! is_array($draft['slots'] ?? null)) return $draft;
        // Only stale assignments already saved by the server may be removed.
        // Newly submitted ineligible players must still fail normal validation.
        $assigned = array_column(array_filter(($savedDraft ?? $draft)['slots'] ?? [],
            fn ($slot) => is_array($slot) && ($slot['type'] ?? null) === 'player'), 'id');
        $withdrawn = array_intersect($this->withdrawnSetupIds($draw), array_map('intval', $assigned));
        $draft['slots'] = array_filter($draft['slots'], fn ($slot) => ! is_array($slot)
            || ($slot['type'] ?? null) !== 'player'
            || ! in_array((int) ($slot['id'] ?? 0), $withdrawn, true));
        foreach ($withdrawn as $id) unset($draft['seeds'][$id], $draft['placement_sources'][$id]);
        return $draft;
    }

    private function validateDraft(Draw $draw, array $draft): array
    {
        $draft = Validator::make($draft, ['size' => 'required|integer|in:4,8,16,32,64', 'slots' => 'present|array|max:64',
            'slots.*.type' => 'required|in:player,bye', 'slots.*.id' => 'nullable|integer|min:1',
            'seeds' => 'sometimes|array|max:64', 'seeds.*' => 'required|integer|min:1|max:64|distinct',
            'placement_sources' => 'sometimes|array|max:64',
            'seed_layout' => 'sometimes|boolean',
            'show_seeds_publicly' => 'sometimes|boolean'])->validate();
        $slots = [];
        $ids = [];
        foreach ($draft['slots'] as $path => $source) {
            if (! preg_match('/^[ab]{1,6}$/', $path) || strlen($path) > log($draft['size'], 2)) $this->fail('Invalid starting position.');
            if (in_array($draw->settings?->workflow, ['playoffs', 'monrad', 'feed_in_monrad'], true) && strlen($path) !== (int) log($draft['size'], 2)) {
                $this->fail('Place players and byes in the opening round. Choose Custom Monrad for later-round entry.');
            }
            for ($i = 1; $i < strlen($path); $i++) {
                if (isset($draft['slots'][substr($path, 0, $i)])) $this->fail('This position conflicts with an earlier qualifying path.');
            }
            $slots[$path] = ['type' => $source['type']];
            if ($source['type'] === 'player') {
                $id = (int) ($source['id'] ?? 0);
                if (! $id || in_array($id, $ids, true)) $this->fail('Place each player once.');
                $ids[] = $id;
                $slots[$path]['id'] = $id;
            }
        }
        if ($this->eligible($draw)->whereIn('registrations.id', $ids)->count() !== count($ids)) {
            $this->fail('Players must be eligible category entrants or explicitly added to this draw by an administrator.');
        }
        $seeds = [];
        foreach ($draft['seeds'] ?? [] as $id => $seed) {
            if (! ctype_digit((string) $id) || (int) $id < 1 || (int) $seed > (int) $draft['size']) {
                $this->fail('Seed numbers must identify eligible players and fit the starting bracket.');
            }
            $seeds[(int) $id] = (int) $seed;
        }
        if ($this->eligible($draw)->whereIn('registrations.id', array_keys($seeds))->count() !== count($seeds)) {
            $this->fail('Seed numbers must belong to eligible players in this draw.');
        }
        // The saved workflow, never a submitted mode, controls progression.
        $savedDraft = FlexibleMonradDraw::where('draw_id', $draw->id)->first()?->draft ?? [];
        $additional = $savedDraft['additional_registration_ids'] ?? [];
        $sources = app(FlexibleMonradPlacementSources::class)->normalize(
            $draft['placement_sources'] ?? array_intersect_key($savedDraft['placement_sources'] ?? [], array_fill_keys($ids, true)),
            $slots, $seeds, $savedDraft['placement_sources'] ?? [], auth()->user()?->hasRole('super-user') ?? false);
        return ['size' => (int) $draft['size'], 'slots' => $slots,
            'seed_layout' => (bool) ($draft['seed_layout'] ?? false) || FlexibleMonradSeedLayout::applies($savedDraft)
                || FlexibleMonradSeedLayout::applies(['size' => (int) $draft['size'], 'slots' => $slots, 'seeds' => $seeds, 'placement_sources' => $sources]),
            // Public visibility is changed only by the separately authorised endpoint.
            'seeds' => $seeds, 'show_seeds_publicly' => (bool) ($savedDraft['show_seeds_publicly'] ?? false)]
            + ($sources ? ['placement_sources' => $sources] : [])
            + ($draw->settings?->workflow === 'feed_in_monrad' && ($draw->settings?->playoff_config['rolling_challenges'] ?? false)
                ? ['rolling_challenges' => true, 'rolling_challenge_stages' => $draw->settings->playoff_config['rolling_challenge_stages'] ?? FlexibleMonradCompiler::ROLLING_STAGES] : [])
            + ($draw->settings?->workflow === 'feed_in_monrad' && ($draw->settings?->playoff_config['challenge_playoffs'] ?? false)
                ? ['challenge_playoffs' => true] + (array_key_exists('challenge_pairs', $draw->settings->playoff_config)
                    ? ['challenge_pairs' => array_map('intval', $draw->settings->playoff_config['challenge_pairs'])] : []) : [])
            + ($additional ? ['additional_registration_ids' => $additional] : [])
            + ($draw->settings?->workflow ? ['mode' => $draw->settings->workflow] : []);
    }

    private function editable(Draw $draw): void
    {
        abort_if(in_array($draw->settings?->workflow, ['round_robin', 'round_robin_playoffs', 'round_robin_round_robin'], true), 409, 'Use the round robin workspace for this draw.');
        abort_if($draw->locked || $draw->published, 409, 'The draw must be unlocked and unpublished to change its structure.');
        abort_unless($draw->category_event_id, 422, 'Flexible Monrad requires a player category.');
    }

    private function revision(?FlexibleMonradDraw $record, int $revision): void
    {
        abort_if(($record?->revision ?? 0) !== $revision, 409, 'This draw changed in another session. Reload before saving.');
    }

    private function fail(string $message): never
    {
        throw ValidationException::withMessages(['draft' => $message]);
    }
}
