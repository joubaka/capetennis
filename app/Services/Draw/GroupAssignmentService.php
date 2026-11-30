<?php

namespace App\Services\Draw;

use App\Models\CategoryEventRegistration;
use App\Models\CategoryEvent;
use App\Models\Draw;
use App\Models\DrawAuditLog;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

final class GroupAssignmentService
{
    /** Compare saved group membership with existing RR fixtures without changing either. */
    public function fixturesNeedRegeneration(Draw $draw, ?\Illuminate\Support\Collection $fixtures = null, ?\Illuminate\Support\Collection $groups = null): bool
    {
        if (QualificationDrawService::metadata($draw)) return !app(QualificationDrawService::class)->structureValid($draw);
        $fixtures ??= $draw->drawFixtures()->where('stage', 'RR')->get();
        if ($draw->hasHybridRoundRobin() || $draw->hasTopBottomRoundRobin()) {
            $draw->loadMissing('groups.groupRegistrations');
            $fixtures = HybridRoundRobinService::effectiveFixtures($draw, $fixtures);
        }
        if ($fixtures->isEmpty()) return false;

        $groups ??= $draw->groups()->with('groupRegistrations')->get();
        if ($groups->isEmpty()) return false;
        if ($draw->isTwoStageRoundRobin() && ! $draw->hasConfirmedSecondRoundRobin()
            && $groups->contains('round_robin_phase', 2)) {
            if (! app(TwoStageRoundRobinService::class)->preparedStructureIsValid($draw)) return true;
            $groups = $groups->where('round_robin_phase', 1);
            $fixtures = $fixtures->whereIn('draw_group_id', $groups->pluck('id'));
        }
        $expected = [];
        foreach ($groups as $group) {
            $ids = $group->groupRegistrations->pluck('registration_id')->filter()->map(fn ($id) => (int) $id)->sort()->values();
            foreach ($ids as $index => $first) {
                foreach ($ids->slice($index + 1) as $second) {
                    $expected[] = $group->id.':'.$first.':'.$second;
                }
            }
        }
        $actual = $fixtures->map(function ($fixture) {
            $pair = [(int) $fixture->registration1_id, (int) $fixture->registration2_id];
            sort($pair);
            return $fixture->draw_group_id.':'.implode(':', $pair);
        })->all();
        sort($expected);
        sort($actual);

        return $expected !== $actual;
    }

    public function eligible(Draw $draw): Builder
    {
        return CategoryEventRegistration::query()
            ->whereHas('categoryEvent', fn ($query) => $query->where('event_id', $draw->event_id))
            ->when($draw->category_event_id, fn ($query) => $query->where('category_event_id', $draw->category_event_id))
            ->where('payment_status_id', 1)
            ->whereNull('withdrawn_at')
            ->where(fn ($query) => $query->whereNull('status')->orWhere('status', 'not like', '%withdrawn%'))
            ->whereHas('registration.players');
    }

    /** Competition identities already selected by another draw in the same scope. */
    public function assignedElsewhere(Draw $draw, bool $lock = false, ?int $exceptDrawId = null): \Illuminate\Support\Collection
    {
        $siblings = Draw::query()->where('event_id', $draw->event_id)->whereKeyNot($draw->id)
            ->when($exceptDrawId !== null, fn ($query) => $query->whereKeyNot($exceptDrawId))
            ->when($draw->category_event_id, fn ($query) => $query->where(fn ($scope) => $scope
                ->where('category_event_id', $draw->category_event_id)->orWhereNull('category_event_id')))
            ->select('id');
        $direct = DB::table('draw_registrations')->whereIn('draw_id', clone $siblings);
        $grouped = DB::table('draw_group_registrations')->whereIn('draw_group_id',
            DB::table('draw_groups')->whereIn('draw_id', clone $siblings)->where('round_robin_phase', 1)->select('id'));
        if ($lock) { $direct->lockForUpdate(); $grouped->lockForUpdate(); }
        $registrationIds = $direct->pluck('registration_id')->merge($grouped->pluck('registration_id'))->unique();
        $players = DB::table('player_registrations')->whereIn('registration_id', $registrationIds);
        if ($lock) $players->lockForUpdate();
        $playerIds = $players->pluck('player_id');
        $aliases = DB::table('player_registrations')->whereIn('player_id', $playerIds);
        if ($lock) $aliases->lockForUpdate();

        return $registrationIds->merge($aliases->pluck('registration_id'))->unique()->values();
    }

    public function assignable(Draw $draw): Builder
    {
        return $this->eligible($draw)->whereNotIn('registration_id', $this->assignedElsewhere($draw));
    }

    public function lockAssignmentScope(Draw $draw): void
    {
        CategoryEvent::where('event_id', $draw->event_id)->orderBy('id')->lockForUpdate()->get(['id']);
    }

    public function hasRepeatedPlayers(iterable $registrationIds): bool
    {
        $playerIds = DB::table('player_registrations')->whereIn('registration_id', collect($registrationIds)->unique())->pluck('player_id');
        return $playerIds->count() !== $playerIds->unique()->count();
    }

    public function revision(Draw $draw): string
    {
        $groups = $draw->groups()->where('round_robin_phase', 1)->orderBy('id')->get()->map(fn ($group) => [
            'id' => $group->id,
            'name' => $group->name,
            'players' => $group->groupRegistrations()->get(['registration_id', 'seed'])->toArray(),
        ])->toArray();

        return hash('sha256', json_encode($groups));
    }

    /** A saved selection completes the Players step without claiming category-wide entries. */
    public function savedSelection(Draw $draw): ?array
    {
        $saved = DrawAuditLog::where('draw_id', $draw->id)->where('action', 'groups_saved')->latest('id')->first()?->payload;
        if (($saved['selection_version'] ?? null) !== 1
            || (int) ($saved['event_id'] ?? 0) !== (int) $draw->event_id
            || (int) ($saved['category_event_id'] ?? 0) !== (int) $draw->category_event_id
            || !is_array($saved['selected_registration_ids'] ?? null)
            || !hash_equals($this->revision($draw), (string) ($saved['assignment_revision'] ?? ''))) return null;

        return $saved['selected_registration_ids'];
    }

    public function selectionNeedsConfirmation(Draw $draw): bool
    {
        return !$draw->registrations()->reorder()->exists()
            && $draw->groups()->where('round_robin_phase', 1)->whereHas('groupRegistrations')->exists()
            && $this->savedSelection($draw) === null;
    }

    public function save(Draw $draw, array $input): array
    {
        $data = Validator::make($input, [
            'groups' => 'present|array',
            'groups.*.group_id' => 'required|integer|distinct',
            'groups.*.registration_ids' => 'present|array',
            'groups.*.registration_ids.*' => 'required|integer',
            'revision' => 'required|string',
        ])->validate();

        return DB::transaction(function () use ($draw, $data) {
            // Includes every category when an event-wide draw can overlap this
            // selection. Ordered locks also serialize simultaneous sibling saves.
            $this->lockAssignmentScope($draw);
            $draw = Draw::query()->lockForUpdate()->findOrFail($draw->id);
            QualificationDrawService::assertIndependent($draw);
            abort_if($draw->isTwoStageRoundRobin() && $draw->groups()->where('round_robin_phase', 2)->exists(), 409,
                'Group membership is fixed once second-stage matches are prepared. Preserve the planned qualification sources.');
            abort_if($draw->locked || $draw->published, 403, 'This draw cannot be rearranged.');
            $revision = $this->revision($draw);
            abort_if(! hash_equals($revision, $data['revision']), 409,
                'Assignments changed in another session. Reload the roster before saving.');

            $groupIds = collect($data['groups'])->pluck('group_id')->map(fn ($id) => (int) $id);
            if ($draw->groups()->whereIn('id', $groupIds)->count() !== $groupIds->count()) {
                throw ValidationException::withMessages(['groups' => 'Every group must belong to this draw.']);
            }
            $ids = collect($data['groups'])->flatMap(fn ($group) => $group['registration_ids'])->map(fn ($id) => (int) $id);
            $untouched = DB::table('draw_group_registrations')->whereIn('draw_group_id',
                $draw->groups()->whereNotIn('id', $groupIds)->select('id'))->pluck('registration_id');
            if ($ids->unique()->count() !== $ids->count() || $ids->intersect($untouched)->isNotEmpty()) {
                throw ValidationException::withMessages(['groups' => 'A player can only appear in one group.']);
            }
            $eligible = $this->eligible($draw)->whereIn('registration_id', $ids)->pluck('registration_id')->unique();
            if ($ids->diff($eligible)->isNotEmpty()) {
                throw ValidationException::withMessages(['groups' => 'Choose paid, active players from this draw’s event and category.']);
            }
            $selection = $ids->merge($untouched)->map(fn ($id) => (int) $id);
            if ($selection->intersect($this->assignedElsewhere($draw))->isNotEmpty()) {
                throw ValidationException::withMessages(['groups' => 'A player is already assigned to another draw in this category. Remove that assignment before moving the player.']);
            }
            if ($this->hasRepeatedPlayers($selection)) {
                throw ValidationException::withMessages(['groups' => 'A player can only appear once in this draw, including through different registrations.']);
            }

            $changed = collect($data['groups'])->contains(function ($group) use ($draw) {
                $current = $draw->groups()->findOrFail($group['group_id'])->groupRegistrations()->pluck('registration_id')->map(fn ($id) => (int) $id)->all();
                return $current !== array_map('intval', $group['registration_ids']);
            });
            if ($changed && $draw->drawFixtures()->whereHas('fixtureResults')->exists()) {
                throw ValidationException::withMessages(['groups' => 'Players cannot be rearranged after results have been recorded.']);
            }
            if ($changed) {
                foreach ($data['groups'] as $group) {
                    $links = [];
                    foreach ($group['registration_ids'] as $index => $id) {
                        $links[$id] = ['seed' => $index + 1];
                    }
                    $draw->groups()->findOrFail($group['group_id'])->registrations()->sync($links);
                }
            }
            // Record the exact complete saved selection, including groups outside
            // this request. This is presentation evidence, not a claim on the
            // separate canonical draw roster or another draw's entrants.
            $selection = DB::table('draw_group_registrations')->whereIn('draw_group_id',
                $draw->groups()->where('round_robin_phase', 1)->select('id'))
                ->pluck('registration_id')->map(fn ($id) => (int) $id)->unique()->sort()->values()->all();
            DrawAuditLog::record($draw->id, 'groups_saved', null, [
                'groups_processed' => $groupIds->count(), 'selection_version' => 1,
                'event_id' => $draw->event_id, 'category_event_id' => $draw->category_event_id,
                'selected_registration_ids' => $selection, 'assignment_revision' => $this->revision($draw),
            ]);

            return ['success' => true, 'status' => 'ok', 'groups_processed' => $groupIds->count(),
                'revision' => $this->revision($draw), 'rebuild_revision' => app(RoundRobinRebuildService::class)->revision($draw), 'fixtures_need_regeneration' => $changed && $draw->drawFixtures()->exists()];
        });
    }
}
