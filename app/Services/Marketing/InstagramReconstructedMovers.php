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
    private const MIN_SHARED_RATINGS = 10;

    public function pair(CarbonImmutable $month): ?array
    {
        $configured = config('instagram.monthly_reconstructions.'.$month->format('Y-m'));
        if ($configured !== null || $month->format('Y-m') < '2027-01') {
            return $configured;
        }

        return [
            'batch' => 'instagram-movers-'.$month->format('Y-m'),
            'start' => $month->startOfMonth()->subDay()->toDateString(),
            'end' => $month->endOfMonth()->toDateString(),
        ];
    }

    // Only the scheduled command builds artifacts. Previews and signed image reads never do.
    public function prepare(CarbonImmutable $month): void
    {
        if (! $month->startOfMonth()->addMonth()->isSameDay(CarbonImmutable::today(WeeklyInstagramWrap::TIMEZONE))
            || $month->format('Y-m') < '2027-01'
            || config('instagram.monthly_reconstructions.'.$month->format('Y-m')) !== null) {
            return;
        }
        if (! app(PlayerRatingReadBudget::class)->ensure()) {
            throw new \RuntimeException('Insufficient memory for monthly rating reconstructions.');
        }
        $pair = $this->pair($month);
        $store = app(PlayerRatingReconstruction::class);
        $pending = [];
        $source = null;
        foreach ([$pair['start'], $pair['end']] as $date) {
            $artifact = $store->loadBatch($pair['batch'], $date);
            if ($artifact === null) {
                $artifact = $pending[] = $store->calculate($date);
            }
            $source ??= $artifact['source_fingerprint'] ?? null;
            if (! is_string($source) || $source === '' || $source !== ($artifact['source_fingerprint'] ?? null)) {
                throw new \RuntimeException('Rating sources changed during monthly preparation.');
            }
        }
        foreach ($pending as $artifact) {
            $store->save($artifact, $pair['batch']);
        }
    }

    public function sections(CarbonImmutable $month, array $pair, bool $publishedHistory = false): array
    {
        if (! app(PlayerRatingReadBudget::class)->ensure()) {
            return [];
        }

        $start = $pair['start'] ?? '';
        $end = $pair['end'] ?? '';
        // Reconstruction dates are inclusive. Use the previous close to count day one.
        $first = $month->startOfMonth();
        $legacy = $publishedHistory && $first->format('Y-m') === '2026-12'
            && $start === '2026-12-06' && $end === '2026-12-29';
        if ((! $legacy && ($start !== $first->subDay()->toDateString() || $end !== $first->endOfMonth()->toDateString()))
            || $end >= CarbonImmutable::today(WeeklyInstagramWrap::TIMEZONE)->toDateString()) {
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

        if (str_starts_with($pair['batch'] ?? '', 'instagram-movers-')
            && (empty($snapshots[$start]['source_fingerprint'])
                || $snapshots[$start]['source_fingerprint'] !== ($snapshots[$end]['source_fingerprint'] ?? null))) {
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
            if (! isset($a['recent_backbone']['component'], $b['recent_backbone']['component'])) {
                continue;
            }
            $adjusted = $a['recent_backbone']['component'] !== $b['recent_backbone']['component']
                || $this->reference($a) !== $this->reference($b);
            if ($legacy && $adjusted) {
                continue;
            }
            $gains = $adjusted ? $this->adjustedGains($a, $b) : $this->sameGroupGains($a, $b);
            $players = $this->leaders($gains);
            if ($players !== []) {
                $sections[] = [
                    'label' => $label, 'date' => $end, 'comparison_start' => $legacy ? $start : $first->toDateString(),
                    ...($legacy ? [] : ['baseline' => $start]), 'players' => $players,
                    ...($adjusted ? ['reference_adjusted' => true] : []),
                    'recalculated' => $legacy ? 'Recalculated CTR gains  /  6-29 December 2026'
                        : ($adjusted ? 'Reference-adjusted' : 'Recalculated').' CTR gains  /  1-'.$first->format('t F Y'),
                    'reconstruction_keys' => array_column($snapshots, 'reconstruction_key'),
                ];
            }
        }

        return $sections;
    }

    private function sameGroupGains(array $a, array $b): array
    {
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

        return $gains;
    }

    // AllAgeRatingModel derives the fitted reference from the first recent member.
    private function reference(array $pool): string|int|null
    {
        return $pool['ratings'][$pool['recent_backbone']['members'][0] ?? 0]['component'] ?? null;
    }

    /**
     * SharedAbilityModel centres unanchored strengths on each component's members.
     * With turnover, use one common centre population at both dates. Require a
     * strict majority of each recent network in common and ten qualified pairs.
     */
    private function adjustedGains(array $a, array $b): array
    {
        $members = [];
        foreach ([$a, $b] as $index => $pool) {
            $reference = $this->reference($pool);
            $component = $pool['components'][$reference] ?? [];
            $ids = $pool['recent_backbone']['members'] ?? [];
            if ($reference === null || ($component['converged'] ?? null) !== true
                || ($component['trial_anchored'] ?? null) !== false
                || ! is_array($ids) || ! array_is_list($ids) || count($ids) > count($pool['ratings'])) {
                return [];
            }
            $members[$index] = [];
            foreach ($ids as $id) {
                if (! is_int($id) || $id < 1 || isset($members[$index][$id])
                    || ($pool['ratings'][$id]['component'] ?? null) !== $reference) {
                    return [];
                }
                $members[$index][$id] = true;
            }
        }
        $common = array_intersect_key($members[0], $members[1]);
        if (2 * count($common) <= max(count($members[0]), count($members[1]))) {
            return [];
        }
        $start = $end = [];
        foreach ($common as $id => $_) {
            $before = $a['ratings'][$id];
            $after = $b['ratings'][$id];
            if (! $this->eligible($before) || ! $this->eligible($after)) {
                continue;
            }
            foreach ([$before, $after] as $rating) {
                if (! is_numeric($rating['strength'] ?? null) || ! is_finite((float) $rating['strength'])) {
                    return [];
                }
            }
            $start[$id] = $before['strength'];
            $end[$id] = $after['strength'];
        }
        if (count($start) < self::MIN_SHARED_RATINGS) {
            return [];
        }
        $meanStart = array_sum($start) / count($start);
        $meanEnd = array_sum($end) / count($end);
        $gains = [];
        foreach ($start as $id => $strength) {
            $gain = $this->scoreUnits($end[$id] - $meanEnd) - $this->scoreUnits($strength - $meanStart);
            if ($gain > 0) {
                $gains[$id] = $gain;
            }
        }

        return $gains;
    }

    private function scoreUnits(float $strength): int
    {
        $score = round(100 * (1 / (1 + exp(-max(-40, min(40, $strength))))), 1);

        return (int) round($score * 10000);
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
