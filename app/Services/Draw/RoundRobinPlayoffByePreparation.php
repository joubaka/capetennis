<?php

namespace App\Services\Draw;

use App\Models\Draw;

/** Collapse vacant paths in a newly prepared, unresolved qualifier graph only. */
final class RoundRobinPlayoffByePreparation
{
    public function collapse(Draw $draw): void
    {
        $fixtures = $draw->drawFixtures()->where('stage', '!=', 'RR')->orderBy('match_nr')->get()->keyBy('id');
        $incoming = [];
        foreach ($fixtures as $fixture) {
            foreach (['winner' => 'parent_fixture_id', 'loser' => 'loser_parent_fixture_id'] as $role => $column) {
                if ($fixture->$column) $incoming[$fixture->$column][] = ['fixture_id' => $fixture->id, 'role' => $role];
            }
        }

        $inputs = [];
        $outputs = [];
        $resolve = function (int $id) use (&$resolve, &$inputs, &$outputs, $fixtures, $incoming): array {
            if (isset($outputs[$id])) return $outputs[$id];
            $fixture = $fixtures[$id];
            $slots = [null, null];
            foreach ([1, 2] as $slot) {
                if ($fixture->getAttribute("registration{$slot}_source_group_id")) {
                    $slots[$slot - 1] = ['group_id' => $fixture->getAttribute("registration{$slot}_source_group_id"),
                        'position' => $fixture->getAttribute("registration{$slot}_source_position")];
                }
            }
            foreach ($incoming[$id] ?? [] as $index => $source) {
                $slots[$index] = $resolve($source['fixture_id'])[$source['role']];
            }
            $inputs[$id] = $slots;
            // An unresolved qualifier or result is potential participation, never a bye.
            $both = $slots[0] !== null && $slots[1] !== null;
            return $outputs[$id] = [
                'winner' => $both ? ['fixture_id' => $id, 'role' => 'winner'] : ($slots[0] ?? $slots[1]),
                'loser' => $both ? ['fixture_id' => $id, 'role' => 'loser'] : null,
            ];
        };
        foreach ($fixtures->keys() as $id) $resolve($id);

        $retained = $fixtures->filter(fn ($fixture) => $inputs[$fixture->id][0] !== null && $inputs[$fixture->id][1] !== null);
        if ($retained->count() === $fixtures->count()) return;
        foreach ($retained as $fixture) {
            $fixture->parent_fixture_id = null;
            $fixture->loser_parent_fixture_id = null;
            $fixture->feeder_slot = null;
            $fixture->loser_feeder_slot = null;
            foreach ([1, 2] as $slot) {
                $fixture->setAttribute("registration{$slot}_source_group_id", null);
                $fixture->setAttribute("registration{$slot}_source_position", null);
            }
        }
        foreach ($retained as $fixture) {
            foreach ($inputs[$fixture->id] as $index => $source) {
                $slot = $index + 1;
                if (isset($source['group_id'])) {
                    $fixture->setAttribute("registration{$slot}_source_group_id", $source['group_id']);
                    $fixture->setAttribute("registration{$slot}_source_position", $source['position']);
                } else {
                    $feeder = $retained[$source['fixture_id']];
                    $feeder->setAttribute($source['role'] === 'winner' ? 'parent_fixture_id' : 'loser_parent_fixture_id', $fixture->id);
                    $feeder->setAttribute($source['role'] === 'winner' ? 'feeder_slot' : 'loser_feeder_slot', $slot);
                }
            }
        }
        foreach ($retained as $fixture) $fixture->save();
        $removed = $fixtures->keys()->diff($retained->keys());
        if ($removed->isNotEmpty()) $draw->drawFixtures()->whereIn('id', $removed)->delete();
    }
}
