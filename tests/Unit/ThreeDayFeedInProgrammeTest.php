<?php

namespace Tests\Unit;

use App\Services\Draw\FlexibleMonradCompiler;
use App\Services\Scheduling\{DailyMatchLimit, ThreeDayFeedInProgramme};
use PHPUnit\Framework\TestCase;

class ThreeDayFeedInProgrammeTest extends TestCase
{
    private function graph(int $size, bool $rolling = false): array
    {
        $slots = [];
        for ($i = 0; $i < $size; $i++) $slots[strtr(str_pad(decbin($i), (int) log($size, 2), '0', STR_PAD_LEFT), ['0' => 'a', '1' => 'b'])] = ['type' => 'player', 'id' => $i + 1];
        $graph = (new FlexibleMonradCompiler)->compile(['mode' => 'feed_in_monrad', 'size' => $size, 'slots' => $slots, 'challenge_playoffs' => true, 'rolling_challenges' => $rolling]);
        $id = 1;
        foreach ($graph['nodes'] as &$node) $node += ['id' => $id++, 'automatic' => null];
        return $graph;
    }

    public function test_complete_32_line_programme_has_expected_daily_counts_and_every_path_obeys_daily_limit(): void
    {
        $graph = $this->graph(32);
        $slots = (new ThreeDayFeedInProgramme)->slots($graph['nodes'], 32);
        $this->assertCount(107, $slots);
        $this->assertSame([1 => 44, 2 => 42, 3 => 21], array_count_values(array_map(fn ($slot) => (int) ceil($slot / 3), $slots)));
        $bookings = []; $identities = [];
        foreach ($graph['players'] as $id) $identities[$id] = ['registration:'.$id];
        foreach ($slots as $key => $slot) {
            $bookings['individual:'.$graph['nodes'][$key]['id']] = '2026-12-0'.(3 + (int) ceil($slot / 3));
            foreach (FlexibleMonradCompiler::dependencies($graph['nodes'][$key]) as $dependency) $this->assertLessThan($slot, $slots[$dependency]);
        }
        foreach (['2026-12-04', '2026-12-05', '2026-12-06'] as $date) $this->assertLessThanOrEqual(3, max(DailyMatchLimit::pathCounts($graph['nodes'], $bookings, $date, $identities)));
    }

    public function test_full_rolling_repeat_is_rejected_without_dropping_a_match(): void
    {
        $graph = $this->graph(32, true);
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('more than nine rounds');
        (new ThreeDayFeedInProgramme)->slots($graph['nodes'], 32);
    }

    public function test_sixteen_line_draw_retains_all_matches_and_a_sunday_final(): void
    {
        $graph = $this->graph(16);
        $slots = (new ThreeDayFeedInProgramme)->slots($graph['nodes'], 16);
        $this->assertCount(count($graph['nodes']), $slots);
        $final = array_key_first(array_filter($graph['nodes'], fn ($node) => $node['section'] === 'Main draw' && $node['label'] === 'Final'));
        $this->assertSame(7, $slots[$final]);
        $this->assertLessThanOrEqual(9, max($slots));
    }
}
