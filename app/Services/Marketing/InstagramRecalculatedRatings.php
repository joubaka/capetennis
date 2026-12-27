<?php

namespace App\Services\Marketing;

use App\Services\Performance\BallRatingModel;
use App\Services\Performance\PlayerRatingProfileDirectory;
use App\Services\Performance\PlayerRatingReadBudget;
use App\Services\Performance\PlayerRatingReconstruction;
use App\Services\Performance\SuggestedCtrPresentation;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class InstagramRecalculatedRatings
{
    public const WEEK_OF = '2026-12-21';

    public const CUTOFF = '2026-12-20';

    public const LABEL = 'Recalculated ratings as of 20 December';

    public function sections(): array
    {
        if (! app(PlayerRatingReadBudget::class)->ensure()) {
            return [];
        }

        try {
            $artifact = app(PlayerRatingReconstruction::class)->load(self::CUTOFF);
        } catch (\Throwable $failure) {
            report($failure);

            return [];
        }
        $pools = $artifact['pools'] ?? [];
        if (! is_array($pools) || array_diff(array_keys(BallRatingModel::LABELS), array_keys($pools)) !== []) {
            return [];
        }

        $sections = [];
        foreach (BallRatingModel::LABELS as $pool => $label) {
            $ratings = $pools[$pool]['ratings'] ?? null;
            if (! is_array($ratings) || count($ratings) > 30000) {
                return [];
            }

            $buckets = [];
            $profiles = DB::table('players')->select('id', 'name', 'surname', 'gender', 'dateOfBirth')
                ->whereIntegerInRaw('id', array_keys($ratings))->lazyById(500, 'id');
            foreach ($profiles as $player) {
                $rating = $ratings[$player->id];
                $score = $rating['score'] ?? null;
                if (! is_numeric($score) || ! is_finite((float) $score) || $score < 0 || $score > 100
                    || ($rating['comparable'] ?? null) !== true || ! empty($rating['inferred'])
                    || SuggestedCtrPresentation::isSuggested($rating)) {
                    continue;
                }

                $gender = match (true) {
                    in_array(strtolower(trim((string) $player->gender)), PlayerRatingProfileDirectory::BOYS_GENDER_VALUES, true) => 'Boys',
                    in_array(strtolower(trim((string) $player->gender)), PlayerRatingProfileDirectory::GIRLS_GENDER_VALUES, true) => 'Girls',
                    default => null,
                };
                if ($gender === null) {
                    continue;
                }

                $age = 2026 - (int) substr((string) $player->dateOfBirth, 0, 4);
                $group = $pool === 'standard' ? $age : 0;
                $buckets[$group][$gender][] = [
                    'name' => Str::squish($player->name.' '.$player->surname),
                    'value' => number_format((float) $score, 2),
                    'gender' => $gender,
                    'score' => (float) $score,
                ];
            }

            foreach ($pool === 'standard' ? range(9, 13) : [0] as $group) {
                $players = [];
                foreach (['Boys', 'Girls'] as $gender) {
                    $groupPlayers = $buckets[$group][$gender] ?? [];
                    usort($groupPlayers, fn (array $a, array $b) => $b['score'] <=> $a['score']);
                    foreach (array_slice($groupPlayers, 0, $group === 0 ? 5 : 8) as $player) {
                        unset($player['score']);
                        $players[] = $player;
                    }
                }
                if ($players !== []) {
                    $sections[] = [
                        'label' => $group === 0 ? $label.' top 5' : "Green/Yellow CTR U{$group}",
                        'date' => self::CUTOFF,
                        'players' => $players,
                        'recalculated' => self::LABEL,
                        'reconstruction_key' => $artifact['reconstruction_key'],
                    ];
                }
            }
        }

        return $sections;
    }
}
