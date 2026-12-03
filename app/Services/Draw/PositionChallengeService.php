<?php

namespace App\Services\Draw;

use App\Models\{Draw, DrawAuditLog, Event, Fixture, User};
use App\Services\IndividualMatchOutcomeService;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\{DB, Gate};

/** Append adjacent-position challenges to ordinary configured playoff brackets. */
final class PositionChallengeService
{
    public const KEY = 'position_challenges';

    public static function metadata(Draw $draw): array
    {
        return $draw->settings?->playoff_config[0][self::KEY] ?? [];
    }

    public static function supported(Draw $draw): bool
    {
        if ($draw->isTeamDraw() || $draw->usesFlexibleMonrad() || $draw->isTwoStageRoundRobin()
            || InterproRoundRobinFormat::selected($draw) || $draw->event?->isInterprovincialTrials()
            || $draw->settings?->workflow !== 'round_robin_playoffs') return false;
        $config = collect($draw->settings->playoff_config)->filter(fn ($e) => is_array($e) && ($e['enabled'] ?? false));
        return $config->isNotEmpty() && $config->every(fn ($e) => in_array((int) ($e['size'] ?? 0), [2, 4], true));
    }

    public function revision(Draw $draw): string
    {
        $draw->load('settings');
        return hash('sha256', json_encode([
            $draw->getAttributes(), $draw->settings?->getAttributes(),
            $draw->drawFixtures()->with('fixtureResults')->orderBy('id')->get()->toArray(),
            $draw->groups()->with('groupRegistrations')->orderBy('id')->get()->toArray(),
            DB::table('order_of_plays')->where('draw_id', $draw->id)->orderBy('id')->get()->all(),
            DB::table('published_schedule_assignments')->where('draw_id', $draw->id)->orderBy('id')->get()->all(),
        ], JSON_THROW_ON_ERROR));
    }

    /** Resolve terminal base positions to exact winner/loser sources, never provisional standings. */
    public function sources(Draw $draw): array
    {
        abort_unless(self::supported($draw), 422, 'Choose an ordinary round-robin playoff draw with two- or four-player brackets.');
        $fixtures = $draw->drawFixtures()->with('fixtureResults')->get();
        $allowedStages = collect($draw->settings->playoff_config)->filter(fn ($e) => is_array($e) && ($e['enabled'] ?? false))
            ->pluck('slug')->map(fn ($slug) => strtoupper($slug))->merge(['RR', 'PC2', 'PC4']);
        abort_if($fixtures->contains(fn ($f) => !$allowedStages->contains($f->stage)), 409, 'Supplementary or legacy playoff fixtures require review before adding challenges.');
        $sources = []; $offset = 0;
        foreach ($draw->settings->playoff_config as $entry) {
            if (!($entry['enabled'] ?? false)) continue;
            $size = (int) $entry['size'];
            $stage = $fixtures->where('stage', strtoupper($entry['slug']))->values();
            abort_unless($stage->count() === ($size === 4 ? 4 : 1), 409, 'Prepare and review the configured playoff brackets before adding challenges.');
            $finals = $stage->filter(fn ($f) => blank($f->playoff_type))->sortByDesc('round');
            $final = $finals->first();
            abort_unless($final && $finals->where('round', $final->round)->count() === 1, 409, 'The playoff final needs review.');
            $sources[$offset + 1] = ['fixture_id' => (int) $final->id, 'outcome' => 'winner'];
            $sources[$offset + 2] = ['fixture_id' => (int) $final->id, 'outcome' => 'loser'];
            if ($size === 4) {
                $third = $stage->filter(fn ($f) => filled($f->playoff_type) && (int) $f->position === $offset + 3);
                abort_unless($third->count() === 1, 409, 'The third/fourth playoff needs review.');
                $sources[$offset + 3] = ['fixture_id' => (int) $third->first()->id, 'outcome' => 'winner'];
                $sources[$offset + 4] = ['fixture_id' => (int) $third->first()->id, 'outcome' => 'loser'];
            }
            $offset += $size;
        }
        return $sources;
    }

    public function append(Draw $draw, array $pairs, string $revision, User $actor): int
    {
        $pairs = array_map('intval', $pairs); sort($pairs);
        abort_unless($pairs && count(array_unique($pairs)) === count($pairs) && !array_diff($pairs, [2, 4]), 422, 'Choose 2 v 3 and/or 4 v 5.');
        return DB::transaction(function () use ($draw, $pairs, $revision, $actor) {
            Event::whereKey($draw->event_id)->lockForUpdate()->firstOrFail();
            $current = Draw::whereKey($draw->id)->lockForUpdate()->firstOrFail();
            abort_unless((int) $current->event_id === (int) $draw->event_id, 409, 'The draw changed. Reload its settings.');
            Gate::forUser($actor)->authorize('appendPositionChallenges', $current);
            abort_if($current->locked, 403, 'Unlock the draw before adding challenges.');
            $current->settings()->lockForUpdate()->firstOrFail();
            $current->drawFixtures()->lockForUpdate()->get();
            $sources = $this->sources($current);
            $members = $current->groups()->with('groupRegistrations')->get()->flatMap(fn ($g) => $g->groupRegistrations->pluck('registration_id'));
            $fieldSize = collect($current->settings->playoff_config)->where('enabled', true)->sum('size');
            $eligible = app(GroupAssignmentService::class)->eligible($current)->pluck('registration_id');
            abort_unless($members->count() === (int) $fieldSize && $members->unique()->count() === $members->count()
                && $members->diff($eligible)->isEmpty(), 409, 'Challenges require a full active field without vacant or withdrawn positions. Review the draw.');
            $metadata = self::metadata($current);
            $existing = array_map('intval', array_keys($metadata));
            abort_if(array_diff($existing, $pairs), 409, 'Existing challenges cannot be removed here.');
            if ($existing === $pairs) return 0;
            abort_unless(strlen($revision) === 64 && hash_equals($this->revision($current), $revision), 409, 'The draw changed. Reload before adding challenges.');
            $added = [];
            foreach (array_diff($pairs, $existing) as $upper) {
                abort_unless(isset($sources[$upper], $sources[$upper + 1]), 422, 'That challenge pair is not present in this draw.');
                $stage = 'PC'.$upper;
                abort_if($current->drawFixtures()->where('stage', $stage)->exists(), 409, 'An unrecognised challenge fixture needs review.');
                $fixture = Fixture::create(['draw_id' => $current->id, 'stage' => $stage, 'round' => 1,
                    'match_nr' => 1 + (int) $current->drawFixtures()->max('match_nr'), 'position' => $upper, 'match_status' => 0]);
                $feeders = [$sources[$upper], $sources[$upper + 1]];
                foreach ($feeders as $index => $source) {
                    $feeder = $current->drawFixtures()->findOrFail($source['fixture_id']);
                    $field = $source['outcome'] === 'winner' ? 'parent_fixture_id' : 'loser_parent_fixture_id';
                    $slot = $source['outcome'] === 'winner' ? 'feeder_slot' : 'loser_feeder_slot';
                    abort_if($feeder->$field, 409, 'A base position already feeds another match. Review the existing routes.');
                    $feeder->update([$field => $fixture->id, $slot => $index + 1]);
                }
                $metadata[$upper] = ['fixture_id' => (int) $fixture->id, 'sources' => $feeders];
                $added[] = (int) $fixture->id;
            }
            ksort($metadata);
            $config = $current->settings->playoff_config;
            $config[0][self::KEY] = $metadata;
            $current->settings->update(['playoff_config' => $config]);
            $this->resolve($current->fresh());
            DrawAuditLog::record($current->id, 'position_challenges_added', null, ['actor_id' => $actor->id, 'fixture_ids' => $added, 'pairs' => $pairs]);
            return count($added);
        });
    }

    public function resolve(Draw $draw): void
    {
        if (!self::metadata($draw)) return;
        $fixtures = $draw->drawFixtures()->with(['fixtureResults', 'registration1.players', 'registration2.players'])->get()->keyBy('id');
        $outcomes = app(IndividualMatchOutcomeService::class);
        $eligible = app(GroupAssignmentService::class)->eligible($draw)->pluck('registration_id')->map(fn ($id) => (int) $id);
        $metadata = self::metadata($draw);
        foreach ($metadata as $upper => &$entry) {
            $target = $fixtures->get($entry['fixture_id']);
            abort_unless($target && $target->stage === 'PC'.$upper, 409, 'The challenge structure changed. Review the draw.');
            $players = [];
            foreach ($entry['sources'] as $index => $source) {
                $feeder = $fixtures->get($source['fixture_id']);
                abort_unless($feeder, 409, 'A challenge source is missing. Review the draw.');
                $winner = $outcomes->winner($feeder);
                $players[$index] = !$winner ? null : ($source['outcome'] === 'winner' ? $winner
                    : ((int) $feeder->registration1_id === $winner ? $feeder->registration2_id : $feeder->registration1_id));
                if ($players[$index] && !$eligible->contains((int) $players[$index])) {
                    // Withdrawal keeps the base result but cannot revive future participation.
                    if (!$target->fixtureResults->isNotEmpty() && !$target->winner_registration && empty($entry['skipped_source_id'])) {
                        $target->{'registration'.($index + 1).'_id'} = null;
                        $entry['withdrawal_review'] = true;
                    }
                    $players[$index] = null;
                }
                $field = 'registration'.($index + 1).'_id';
                abort_if($players[$index] && $target->$field && (int) $target->$field !== (int) $players[$index], 409, 'A challenge source changed. Review the original result.');
                if ($players[$index] && !$target->$field) $target->$field = $players[$index];
            }
            if ($target->isDirty()) $target->save();
            if (in_array(null, $players, true) || $target->fixtureResults->isNotEmpty() || $target->isWalkover() || $target->isRetired()) continue;
            $identities = fn ($reg) => $reg?->players->pluck('id')->map(fn ($id) => (int) $id)->sort()->values()->all();
            $one = $identities($fixtures->get($entry['sources'][0]['fixture_id'])->registration1_id == $players[0]
                ? $fixtures->get($entry['sources'][0]['fixture_id'])->registration1 : $fixtures->get($entry['sources'][0]['fixture_id'])->registration2);
            $two = $identities($fixtures->get($entry['sources'][1]['fixture_id'])->registration1_id == $players[1]
                ? $fixtures->get($entry['sources'][1]['fixture_id'])->registration1 : $fixtures->get($entry['sources'][1]['fixture_id'])->registration2);
            $prior = $fixtures->filter(fn ($f) => $f->stage !== 'RR' && !str_starts_with((string) $f->stage, 'PC') && $outcomes->winner($f))
                ->first(fn ($f) => $one && $two && (($identities($f->registration1) === $one && $identities($f->registration2) === $two)
                    || ($identities($f->registration1) === $two && $identities($f->registration2) === $one)));
            if ($prior) {
                $entry['skipped_source_id'] = (int) $prior->id;
                if ((int) $target->match_status !== 5) {
                    $target->update(['match_status' => 5]);
                    $booking = $target->orderOfPlay;
                    if ($booking) {
                        DrawAuditLog::record($draw->id, 'position_challenge_booking_released', $target->id, ['booking' => $booking->getAttributes()]);
                        $target->orderOfPlay()->delete();
                    }
                    $target->schedule()->delete();
                    DrawAuditLog::record($draw->id, 'position_challenge_skipped', $target->id, ['source_fixture_id' => $prior->id]);
                }
            }
        }
        unset($entry);
        $config = $draw->settings->playoff_config;
        if (($config[0][self::KEY] ?? []) !== $metadata) {
            $config[0][self::KEY] = $metadata;
            $draw->settings->update(['playoff_config' => $config]);
        }
    }

    public static function skipped(Fixture $fixture): bool
    {
        if (!in_array($fixture->stage, ['PC2', 'PC4'], true)) return false;
        $entry = self::metadata($fixture->draw)[(int) substr($fixture->stage, 2)] ?? [];
        if ((int) ($entry['fixture_id'] ?? 0) !== (int) $fixture->id || empty($entry['skipped_source_id'])
            || (int) $fixture->match_status !== 5 || $fixture->winner_registration || $fixture->fixtureResults()->exists()) return false;
        $source = $fixture->draw->drawFixtures()->with(['fixtureResults', 'registration1.players', 'registration2.players'])->find($entry['skipped_source_id']);
        if (!$source || $source->stage === 'RR' || str_starts_with((string) $source->stage, 'PC')
            || !app(IndividualMatchOutcomeService::class)->winner($source)) return false;
        $identity = fn ($registration) => $registration?->players->pluck('id')->sort()->values()->all();
        $one = $identity($fixture->registration1); $two = $identity($fixture->registration2);
        return $one && $two && (($identity($source->registration1) === $one && $identity($source->registration2) === $two)
            || ($identity($source->registration1) === $two && $identity($source->registration2) === $one));
    }

    public static function assertScoreMutable(Fixture $fixture): void
    {
        $metadata = self::metadata($fixture->draw);
        if (!$metadata) return;
        if (in_array($fixture->stage, ['PC2', 'PC4'], true)) {
            $entry = $metadata[(int) substr($fixture->stage, 2)] ?? [];
            abort_unless((int) ($entry['fixture_id'] ?? 0) === (int) $fixture->id, 409, 'Review the challenge structure.');
            abort_if(self::blocked($fixture), 409, 'A challenge player withdrew. Review the draw before continuing this challenge.');
            abort_if(!empty($entry['skipped_source_id']) && !self::skipped($fixture), 409, 'The previous playoff reference needs review.');
            abort_if(self::skipped($fixture), 409, 'These players already met in the playoffs. Their base positions stand; no challenge is played.');
            abort_unless($fixture->registration1_id && $fixture->registration2_id, 409, 'Complete both challenge feeder matches first.');
            return;
        }
        if (app(IndividualMatchOutcomeService::class)->winner($fixture) === null && !$fixture->isRoundRobinVoided()) return;

        // A terminal base result may be corrected before its own challenges
        // start. Other branches (including completed challenges) are unrelated.
        // Keep RR/earlier-round, booked, skipped and withdrawn-source recovery
        // behind review rather than silently changing their commitments.
        $targets = [];
        foreach ($metadata as $upper => $entry) {
            foreach ($entry['sources'] as $index => $source) {
                if ((int) $source['fixture_id'] !== (int) $fixture->id) continue;
                $field = $source['outcome'] === 'winner' ? 'parent_fixture_id' : 'loser_parent_fixture_id';
                $slot = $source['outcome'] === 'winner' ? 'feeder_slot' : 'loser_feeder_slot';
                abort_unless((int) $fixture->$field === (int) $entry['fixture_id'] && (int) $fixture->$slot === $index + 1,
                    409, 'The challenge routes changed. Review the draw before correcting this result.');
                $target = $fixture->draw->drawFixtures()->with('fixtureResults')->find($entry['fixture_id']);
                abort_unless($target && $target->stage === 'PC'.$upper && (int) $target->match_status === 0
                    && !$target->winner_registration && $target->fixtureResults->isEmpty()
                    && empty($entry['skipped_source_id']) && empty($entry['withdrawal_review']) && !self::blocked($target)
                    && !$target->orderOfPlay()->exists() && !$target->schedule()->exists()
                    && !DB::table('published_schedule_assignments')->where('draw_id', $fixture->draw_id)
                        ->where('fixture_kind', 'individual')->where('fixture_id', $target->id)->exists(),
                    409, 'This result feeds a started, booked or protected challenge. Review the draw before correcting it.');
                $targets[] = (int) $target->id;
            }
        }
        $routes = array_map('intval', array_filter([$fixture->parent_fixture_id, $fixture->loser_parent_fixture_id]));
        abort_unless($fixture->stage !== 'RR' && !$fixture->isRoundRobinVoided() && $targets
            && !array_diff($routes, $targets), 409,
            'Challenge matches protect the existing playoff sources. Review the draw before correcting or clearing an earlier result.');
    }

    /** Withdrawn players cannot be restored from immutable base-result history. */
    public static function blocked(Fixture $fixture): bool
    {
        if (!in_array($fixture->stage, ['PC2', 'PC4'], true)) return false;
        $entry = self::metadata($fixture->draw)[(int) substr($fixture->stage, 2)] ?? [];
        if (empty($entry) || $fixture->fixtureResults()->exists() || $fixture->winner_registration || self::skipped($fixture)) return false;
        if (!empty($entry['withdrawal_review'])) return true;
        $eligible = app(GroupAssignmentService::class)->eligible($fixture->draw)->pluck('registration_id')->map(fn ($id) => (int) $id);
        foreach ($entry['sources'] as $source) {
            $feeder = $fixture->draw->drawFixtures()->with('fixtureResults')->find($source['fixture_id']);
            $winner = $feeder ? app(IndividualMatchOutcomeService::class)->winner($feeder) : null;
            if (!$winner) continue;
            $registration = $source['outcome'] === 'winner' ? $winner
                : ((int) $feeder->registration1_id === $winner ? $feeder->registration2_id : $feeder->registration1_id);
            if (!$eligible->contains((int) $registration)) return true;
        }
        return false;
    }

    public function assertRetained(Draw $draw, array $config): void
    {
        if (!self::metadata($draw)) {
            abort_if(!empty($config[0][self::KEY]), 422, 'Use the dedicated challenge action.');
            return;
        }
        abort_unless($config === $draw->settings->playoff_config, 422, 'Challenge routes and base playoff rules cannot be replaced through general settings.');
    }

    public function placements(Draw $draw, Collection $rows): Collection
    {
        $rows = $rows->keyBy('position');
        foreach (self::metadata($draw) as $upper => $entry) {
            $fixture = $draw->drawFixtures->firstWhere('id', $entry['fixture_id']);
            if (!$fixture || self::skipped($fixture)) continue;
            $winner = app(IndividualMatchOutcomeService::class)->winner($fixture);
            foreach ([(int) $upper, (int) $upper + 1] as $index => $position) {
                $registration = !$winner ? null : (($index === 0) === ((int) $fixture->registration1_id === $winner) ? $fixture->registration1 : $fixture->registration2);
                $rows->put($position, ['position' => $position, 'registration_id' => $registration ? (int) $registration->id : null,
                    'name' => $registration?->display_name ?: 'Awaiting result', 'status' => $registration ? 'resolved' : 'awaiting']);
            }
        }
        return $rows->sortKeys()->values();
    }
}
