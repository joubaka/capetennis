<?php

namespace App\Services\Scheduling;

use Carbon\Carbon;
use Illuminate\Support\Collection;

/** A complete round-to-day programme, evaluated against one shared calendar. */
final class ScheduleProgramme
{
    public function supports(\App\Models\Draw $draw): bool
    {
        return $draw->isTeamDraw() || ($draw->usesFlexibleMonrad() && in_array($draw->settings?->workflow, ['monrad', 'custom_monrad', 'feed_in_monrad'], true));
    }

    public function key(\App\Models\Draw $draw): ?string
    {
        $age = $this->age($draw);
        return $age === null ? null : ($draw->usesFlexibleMonrad() && ! $draw->isTeamDraw() ? 'monrad:'.$age : (string) $age);
    }

    public function age(\App\Models\Draw $draw): ?int
    {
        $ids = $draw->team_draw_selection['category_ids'] ?? [];
        $names = $ids ? \App\Models\CategoryEvent::with('category')->where('event_id', $draw->event_id)->whereIn('id', $ids)->get()->map(fn ($row) => $row->category?->name) : collect([preg_match('/^(?:u\s*\/?\s*|under\s+)(\d+)\b/i', trim((string) $draw->drawName)) ? $draw->drawName : ($draw->categoryEvent?->category?->name ?: $draw->drawName)]);
        $ages = $names->map(fn ($name) => preg_match('/^(?:u\s*\/?\s*|under\s+)(\d+)\b/i', trim((string) $name), $matches) ? (int) $matches[1] : null)->unique();
        return $ages->count() === 1 ? $ages->first() : null;
    }

    public function eventDates(\App\Models\Event $event): array
    {
        if (! $event->start_date) return [];
        $start = Carbon::parse($event->start_date)->startOfDay();
        $end = $event->end_date ? Carbon::parse($event->end_date)->startOfDay() : $start->copy();
        if ($end->lt($start)) return [];
        return array_map(fn ($day) => $start->copy()->addDays($day)->toDateString(), range(0, (int) $start->diffInDays($end)));
    }

    public function normalize(array $programme, Collection $draws, array $availableRounds, ?\App\Models\Event $event = null): array
    {
        if (! $programme) return [];
        $eventDates = $event ? $this->eventDates($event) : [];
        if ($event && ! $eventDates) throw new \InvalidArgumentException('Set valid event start and end dates before scheduling.');
        $days = [];
        foreach (array_values($programme['days'] ?? []) as $index => $day) {
            $start = Carbon::parse($day['start']);
            $end = Carbon::parse($day['end']);
            if (! $start->isSameDay($end) || ! $end->gt($start)) throw new \InvalidArgumentException('Each programme day must finish after it starts on the same date.');
            if ($index && $start->copy()->startOfDay()->lte(Carbon::parse($days[$index - 1]['start'])->startOfDay())) throw new \InvalidArgumentException('Choose distinct programme dates in chronological order.');
            if ($event && ($eventDates[$index] ?? null) !== $start->toDateString()) throw new \InvalidArgumentException('Programme days must match the event start and end dates.');
            $normalized = ['start' => $start->format('Y-m-d H:i:s'), 'end' => $end->format('Y-m-d H:i:s')];
            if (isset($day['gender_waves'])) {
                if (! in_array($day['gender_waves'], ['combined', 'boys_then_girls', 'girls_then_boys'], true)) throw new \InvalidArgumentException('Choose a valid boys/girls order for each programme day.');
                $normalized['gender_waves'] = $day['gender_waves'];
            }
            if (! empty($day['break_start']) || ! empty($day['break_end'])) {
                if (empty($day['break_start']) || empty($day['break_end'])) throw new \InvalidArgumentException('Choose both the start and end of a daily break.');
                $breakStart = Carbon::parse($day['break_start']);
                $breakEnd = Carbon::parse($day['break_end']);
                if ($breakStart->lt($start) || ! $breakEnd->gt($breakStart) || $breakEnd->gt($end)) throw new \InvalidArgumentException('Daily breaks must be within their programme window.');
                $normalized += ['break_start' => $breakStart->format('Y-m-d H:i:s'), 'break_end' => $breakEnd->format('Y-m-d H:i:s')];
            }
            $days[] = $normalized;
        }
        if (! $days || ($event && count($days) !== count($eventDates))) throw new \InvalidArgumentException('Choose a programme window for every event day.');
        $rounds = [];
        foreach ($programme['rounds'] ?? [] as $row) {
            $drawId = (int) $row['draw_id'];
            $round = (int) $row['round'];
            $day = (int) $row['day'];
            $sequence = (int) $row['sequence'];
            $key = $drawId.'|'.$round;
            if (! $draws->contains('id', $drawId) || ! in_array($round, $availableRounds[$drawId] ?? [], true)) throw new \InvalidArgumentException('Programme rounds must belong to the selected event draws.');
            if (isset($rounds[$key]) || $day < 1 || $day > count($days) || $sequence < 1 || $sequence > 100) throw new \InvalidArgumentException('Choose one valid day and order for each programme round.');
            $rounds[$key] = compact('drawId', 'round', 'day', 'sequence');
        }
        foreach ($draws as $draw) {
            if (empty($availableRounds[$draw->id])) throw new \InvalidArgumentException('Every discipline needs generated fixtures before creating a complete programme.');
            $previousPhase = 0;
            foreach ($availableRounds[$draw->id] as $round) {
                if (! isset($rounds[$draw->id.'|'.$round])) throw new \InvalidArgumentException('The programme must include every round of every selected draw.');
                $row = $rounds[$draw->id.'|'.$round];
                $phase = ($row['day'] - 1) * 100 + $row['sequence'];
                if ($phase <= $previousPhase) throw new \InvalidArgumentException($draw->drawName.' round '.$round.' must follow its preceding round. Move earlier rounds before later rounds.');
                $previousPhase = $phase;
            }
        }
        if (! $rounds) throw new \InvalidArgumentException('The selected age group has no rounds to schedule.');
        ksort($rounds);
        $matches = []; $availableMatches = [];
        foreach ($programme['matches'] ?? [] as $row) {
            $drawId = (int) ($row['draw_id'] ?? 0);
            $fixtureId = (int) ($row['fixture_id'] ?? 0);
            $day = (int) ($row['day'] ?? 0);
            $sequence = (int) ($row['sequence'] ?? 0);
            $draw = $draws->firstWhere('id', $drawId);
            if (! $draw || $draw->isTeamDraw() || ! $draw->usesFlexibleMonrad()) throw new \InvalidArgumentException('Match overrides must belong to a selected individual Monrad draw.');
            $availableMatches[$drawId] ??= collect((array) app(\App\Services\Draw\FlexibleMonradService::class)->state($draw)['matches'])
                ->reject(fn ($match) => $match['automatic'] && ($programme['preset'] ?? null) !== ThreeDayFeedInProgramme::PRESET)->pluck('id')->map(fn ($id) => (int) $id)->all();
            if (! in_array($fixtureId, $availableMatches[$drawId], true)) throw new \InvalidArgumentException('Choose a playable match from the selected draw.');
            if (isset($matches[$fixtureId]) || $day < 1 || $day > count($days) || $sequence < 1 || $sequence > 100) throw new \InvalidArgumentException('Choose one valid day and order for each match override.');
            $matches[$fixtureId] = compact('drawId', 'fixtureId', 'day', 'sequence');
        }
        ksort($matches);
        $disciplineOrder = $programme['discipline_order'] ?? null;
        if ($disciplineOrder !== null && (! in_array($disciplineOrder, ['event', 'by_day'], true)
            || $draws->contains(fn ($draw) => ! $draw->isTeamDraw() || $this->age($draw) === null)
            || $draws->map(fn ($draw) => $this->age($draw))->unique()->count() !== 1)) {
            throw new \InvalidArgumentException('Choose a discipline order for one team age group.');
        }
        return ['days' => $days, 'rounds' => array_values($rounds)]
            + (isset($programme['preset']) ? ['preset' => $programme['preset']] : [])
            + ($matches ? ['matches' => array_values($matches)] : [])
            + ($disciplineOrder !== null ? ['discipline_order' => $disciplineOrder] : []);
    }

    public function configureNodes(array &$nodes, array $programme): void
    {
        if (! $programme) return;
        $rounds = collect($programme['rounds'])->keyBy(fn ($row) => $row['drawId'].'|'.$row['round']);
        $matches = collect($programme['matches'] ?? [])->keyBy(fn ($row) => $row['drawId'].'|'.$row['fixtureId']);
        foreach ($nodes as &$node) {
            $row = $matches[$node['draw_id'].'|'.$node['fixture']->id] ?? $rounds[$node['draw_id'].'|'.$node['round']];
            $node['programme_phase'] = ($row['day'] - 1) * 100 + $row['sequence'];
            $node['draw_start'] = Carbon::parse($programme['days'][$row['day'] - 1]['start']);
            $node['programme_end'] = Carbon::parse($programme['days'][$row['day'] - 1]['end']);
            $node['programme_day'] = $row['day'];
            $node['programme_gender_waves'] = $programme['days'][$row['day'] - 1]['gender_waves'] ?? null;
            $node['programme_sequence'] = $row['sequence'];
            $node['programme_break'] = isset($programme['days'][$row['day'] - 1]['break_start']) ? [Carbon::parse($programme['days'][$row['day'] - 1]['break_start']), Carbon::parse($programme['days'][$row['day'] - 1]['break_end'])] : null;
        }
        unset($node);
        foreach ($nodes as $node) foreach ($node['dependencies'] as $dependency) {
            if (isset($nodes[$dependency]) && $nodes[$dependency]['programme_phase'] > $node['programme_phase']) {
                if (isset($node['discipline_phase'], $nodes[$dependency]['discipline_phase'])
                    && $nodes[$dependency]['draw_id'] === $node['draw_id']
                    && $nodes[$dependency]['discipline_phase'] < $node['discipline_phase']
                    && $nodes[$dependency]['programme_day'] === $node['programme_day']) continue;
                if (isset($node['discipline_phase'], $nodes[$dependency]['discipline_phase'])
                    && $nodes[$dependency]['draw_id'] === $node['draw_id']
                    && $nodes[$dependency]['discipline_phase'] < $node['discipline_phase']) {
                    throw new \InvalidArgumentException('Composite team rounds must finish singles, reverse singles, doubles, then mixed. Put these rounds on the same day or use separate discipline draws to plan them across days.');
                }
                throw new \InvalidArgumentException($node['draw_name'].' match '.$node['match'].' must follow its qualifying matches. Move its match override or qualifying section to an earlier day/order.');
            }
        }
        $prerequisites = [];
        // Separate age groups can use their own venues at the same time.
        foreach (collect($nodes)->groupBy(fn ($node) => $node['discipline_group'] ?? 'individual', preserveKeys: true) as $group) {
            $previous = [];
            foreach ($group->groupBy('programme_phase', preserveKeys: true)->sortKeys() as $phaseNodes) {
                foreach ($phaseNodes as $key => $node) $prerequisites[$key] = $previous;
                $previous = $phaseNodes->keys()->all();
            }
        }
        foreach ($nodes as $key => &$node) {
            if (isset($node['discipline_phase'])) {
                $prerequisites[$key] = array_values(array_filter($prerequisites[$key], fn ($dependency) => ($nodes[$dependency]['discipline_phase'] ?? 0) <= $node['discipline_phase']));
            }
            // Programme order controls section starts; genuine draw dependencies still require finish/rest.
            $node['programme_start_dependencies'] = array_values(array_diff($prerequisites[$key], $node['dependencies']));
            $node['dependencies'] = array_merge($node['dependencies'], $prerequisites[$key]);
            $node['dependencies'] = array_values(array_unique($node['dependencies']));
        }
        unset($node);
    }
}
