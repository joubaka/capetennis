<?php

namespace App\Services\Marketing;

use App\Services\Performance\PlayerAbilitySnapshotStore;
use App\Services\Performance\PlayerRatingProfileDirectory;
use App\Services\Performance\PlayerRatingReadBudget;
use App\Services\Performance\PlayerRatingReconstruction;
use App\Services\Performance\PlayerSharedAbilityService;
use App\Services\Performance\SuggestedCtrPresentation;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class InstagramReconstructedMovers
{
    public function sections(CarbonImmutable $month, array $pair): array
    {
        if (! app(PlayerRatingReadBudget::class)->ensure()) {
            return [];
        }

        $start = $pair['start'] ?? '';
        $end = $pair['end'] ?? '';
        $prefix = $month->format('Y-m-');
        if (! str_starts_with($start, $prefix) || ! str_starts_with($end, $prefix)
            || $start >= $end || $end > CarbonImmutable::today(WeeklyInstagramWrap::TIMEZONE)->toDateString()) {
            return [];
        }

        $store = app(PlayerRatingReconstruction::class);
        $policy = app(PlayerAbilitySnapshotStore::class)->policyHash();
        try {
            foreach ([$start, $end] as $date) {
                $artifact = $store->loadBatch($pair['batch'] ?? '', $date);
                if (($artifact['policy_hash'] ?? null) !== $policy
                    || ($artifact['model_version'] ?? null) !== PlayerSharedAbilityService::VERSION) {
                    return [];
                }
                $snapshots[$date] = $artifact;
            }
        } catch (\JsonException|\InvalidArgumentException $exception) {
            report($exception);

            return [];
        }

        $sections = [];
        foreach (['red' => 'Red Ball', 'orange' => 'Orange Ball', 'standard' => 'Green/Yellow CTR'] as $pool => $label) {
            $a = $snapshots[$start]['pools'][$pool] ?? [];
            $b = $snapshots[$end]['pools'][$pool] ?? [];
            if (! is_array($a['ratings'] ?? null) || ! is_array($b['ratings'] ?? null)
                || count($a['ratings']) > 30000 || count($b['ratings']) > 30000) {
                return [];
            }
            if (! isset($a['recent_backbone']['component'])
                || $a['recent_backbone']['component'] !== ($b['recent_backbone']['component'] ?? null)) {
                continue;
            }
            $gains = [];
            foreach ($b['ratings'] as $id => $after) {
                $before = $a['ratings'][$id] ?? [];
                if (! is_int($id) || $id < 1 || ! $this->eligible($before) || ! $this->eligible($after)
                    || $before['component'] !== $after['component']) {
                    continue;
                }
                $gain = (int) round($after['score'] * 10000) - (int) round($before['score'] * 10000);
                if ($gain > 0) {
                    $gains[$id] = $gain;
                }
            }
            $players = $this->leaders($gains);
            if ($players !== []) {
                $sections[] = [
                    'label' => $label, 'date' => $end, 'comparison_start' => $start, 'players' => $players,
                    'recalculated' => 'Recalculated CTR gains  /  '.(int) substr($start, -2).'-'.(int) substr($end, -2).' '.$month->format('F Y'),
                    'reconstruction_keys' => array_column($snapshots, 'reconstruction_key'),
                ];
            }
        }

        return $sections;
    }

    private function eligible(array $rating): bool
    {
        $score = $rating['score'] ?? null;

        return isset($rating['component']) && ($rating['comparable'] ?? null) === true
            && is_numeric($score) && $score >= 0 && $score <= 100
            && in_array($rating['confidence_label'] ?? null, ['Medium', 'High'], true)
            && ! SuggestedCtrPresentation::isSuggested($rating);
    }

    private function leaders(array $gains): array
    {
        ksort($gains);
        arsort($gains);
        $players = [];
        foreach (['Boys' => PlayerRatingProfileDirectory::BOYS_GENDER_VALUES, 'Girls' => PlayerRatingProfileDirectory::GIRLS_GENDER_VALUES] as $gender => $values) {
            $count = 0;
            foreach (array_chunk($gains, 500, true) as $chunk) {
                $profiles = DB::table('players')->whereIntegerInRaw('id', array_keys($chunk))
                    ->whereIn(DB::raw('LOWER(TRIM(gender))'), $values)->get(['id', 'name', 'surname'])->keyBy('id');
                foreach ($chunk as $id => $gain) {
                    if ($profile = $profiles->get($id)) {
                        $players[] = ['name' => Str::squish($profile->name.' '.$profile->surname),
                            'value' => '+'.number_format($gain / 10000, 4), 'gender' => $gender];
                        if (++$count === 5) {
                            break 2;
                        }
                    }
                }
            }
        }

        return $players;
    }
}
