<?php

namespace App\Services\Scheduling;

use App\Services\Draw\{FlexibleMonradCompiler, FlexibleMonradService};
use Illuminate\Support\Collection;

/** The trials' nine-slot programme; the shared planner supplies actual courts and times. */
final class ThreeDayFeedInProgramme
{
    public const PRESET = 'three_day_feed_in';

    public function build(array $days, Collection $draws, array $availableRounds): array
    {
        if (count($days) !== 3 || $draws->isEmpty()) throw new \InvalidArgumentException('Choose three playing days and at least one generated feed-in draw.');
        $rounds = []; $overrides = [];
        foreach ($draws as $draw) {
            $draft = $draw->flexibleMonrad?->draft ?? [];
            if (! $draw->usesFlexibleMonrad() || $draw->isTeamDraw() || ($draft['mode'] ?? null) !== 'feed_in_monrad'
                || ! in_array($draft['size'] ?? null, [16, 32], true)) {
                throw new \InvalidArgumentException('The three-day preset requires generated 16- or 32-line individual feed-in draws.');
            }
            $matches = app(\App\Services\Scheduling\ScheduleGraphSnapshot::class)->matches($draw);
            if (! $matches || count($matches) !== count($draw->flexibleMonrad->graph['nodes'] ?? [])) throw new \InvalidArgumentException('Generate every fixture in the draw before creating its three-day schedule.');
            $slots = $this->slots($matches, (int) $draft['size']);
            // Include automatic fixtures' phases too; only playable fixtures receive court bookings.
            foreach ($availableRounds[$draw->id] ?? [] as $round) $rounds[] = ['draw_id' => $draw->id, 'round' => $round, 'day' => 1, 'sequence' => $round];
            foreach ($matches as $key => $match) {
                $slot = $slots[$key];
                $overrides[] = ['draw_id' => $draw->id, 'fixture_id' => $match['id'], 'day' => (int) ceil($slot / 3), 'sequence' => ($slot - 1) % 3 + 1];
            }
        }
        return ['preset' => self::PRESET, 'days' => $days, 'rounds' => $rounds, 'matches' => $overrides];
    }

    public function slots(array $matches, int $size): array
    {
        if (! in_array($size, [16, 32], true)) throw new \InvalidArgumentException('Choose a 16- or 32-line feed-in draw for the three-day preset.');
        $slots = []; $visiting = [];
        $main = $size === 32 ? [1 => 1, 2 => 2, 3 => 4, 4 => 5, 5 => 7] : [1 => 1, 2 => 2, 3 => 4, 4 => 7];
        $visit = function (string $key) use (&$visit, &$slots, &$visiting, $matches, $main): int {
            if (isset($slots[$key])) return $slots[$key];
            if (! isset($matches[$key]) || isset($visiting[$key])) throw new \InvalidArgumentException('The draw has an invalid qualifying route. Regenerate or repair it before scheduling.');
            $visiting[$key] = true;
            $node = $matches[$key]; $slot = 1;
            foreach (FlexibleMonradCompiler::dependencies($node) as $dependency) $slot = max($slot, $visit($dependency) + (empty($matches[$dependency]['automatic']) ? 1 : 0));
            if ($node['section'] === 'Main draw') $slot = max($slot, $main[$node['round']] ?? 10);
            if ($node['section'] === 'Positions 3–4') $slot = max($slot, 7);
            if (isset($node['challenge_positions'])) $slot = max($slot, $key === 'challenge_3' ? 9 : ($key === 'challenge_2_repeat' ? 10 : 8));
            if ($slot > 9 && empty($node['automatic'])) throw new \InvalidArgumentException('The configured play-offs need more than nine rounds. The repeat 2 versus new 3 can require a fourth Sunday match. Review the selected play-offs before using the three-day schedule; no matches were omitted.');
            unset($visiting[$key]);
            return $slots[$key] = min(9, $slot);
        };
        foreach (array_keys($matches) as $key) $visit($key);
        return $slots;
    }
}
