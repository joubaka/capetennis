<?php

namespace App\Services\Draw;

use App\Models\Draw;
use Illuminate\Support\Collection;

/** Preserve legacy engine topology; only its presentation is adapted. */
final class LegacyBracketPresentation
{
    public function project(Draw $draw, array $legacy, bool $empty = false, ?Collection $schedules = null, ?string $only = null): array
    {
        $brackets = [];
        foreach (['main' => ['Championship', 1], 'plate' => ['Plate', 3], 'consolation' => ['Consolation', 9]] as $key => [$title, $position]) {
            if (empty($legacy[$key])) continue;
            $rounds = $legacy[$key];
            $numbers = array_keys($rounds);
            sort($numbers);
            foreach ($rounds as $round => &$rows) {
                $remaining = count($numbers) - array_search($round, $numbers, true) - 1;
                foreach ($rows as &$row) {
                    $row['roundLabel'] = match ($remaining) {
                        0 => count($rows) === 1 ? 'Final' : 'Finals', 1 => 'Semifinals', 2 => 'Quarterfinals', default => 'Round '.$round,
                    };
                    // Only these legacy identities have a canonical finishing-position
                    // mapping in DrawFinalPlacementService. Do not infer lower finals
                    // from their stage: historical generators used differing routes.
                    $row['position'] = $row['fx']->position ?: match ((int) $row['fx']->match_nr) { 2003 => 1, 2004 => 3, default => null };
                }
                unset($row);
            }
            unset($rows);
            $brackets[] = ['name' => $title, 'rounds' => $rounds];
        }
        $projection = app(StandardBracketPresentation::class)->project($draw, ['brackets' => $brackets], $empty, $schedules);
        // The historical Plate tab also contains its consolation programme.
        if ($only) $projection['boards'][0]['sections'] = array_values(array_filter($projection['boards'][0]['sections'], fn ($section) => in_array($section['title'], $only === 'Plate' ? ['Plate', 'Consolation'] : [$only], true)));
        return $projection;
    }
}
