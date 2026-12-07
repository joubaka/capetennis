<?php

namespace App\Domain\Finance\Services;

use Illuminate\Support\Collection;

class EventProfitAllocation
{
    public static function configuration(Collection $directors): array
    {
        $financial = $directors->reject(fn ($director) => $director->role === 'score-keeper');
        $default = $financial->count() === 2 && $financial->every(fn ($director) => $director->profit_share_pct === null);
        return $financial->mapWithKeys(fn ($director) => [$director->id => [
            'percentage' => $default ? 50.0 : ($director->profit_share_pct === null ? null : (float) $director->profit_share_pct),
            'source' => $default ? 'Default 50/50' : ($director->profit_share_pct === null ? 'Unconfigured' : 'Configured'),
        ]])->all();
    }

    public static function summary(Collection $directors, float $profit): array
    {
        $configuration = self::configuration($directors);
        $basisPoints = collect($configuration)->sum(fn ($row) => EventExpenseAmounts::cents($row['percentage'] ?? 0));
        $percent = $basisPoints / 100;
        $allocated = array_sum(self::cents($directors, $profit));
        return ['percentage' => $percent, 'over_limit' => $percent > 100,
            'allocated_cents' => $allocated, 'unallocated_cents' => max(0, (int) round($profit * 100)) - $allocated];
    }

    public static function assertWithinLimit(Collection $directors): void
    {
        if (collect(self::configuration($directors))->sum(fn ($row) => EventExpenseAmounts::cents($row['percentage'] ?? 0)) > 10000) {
            throw \Illuminate\Validation\ValidationException::withMessages(['profit_share_pct' => 'Combined director profit shares cannot exceed 100%.']);
        }
    }
    /** Largest remainder allocation; ties use director ID so odd cents remain stable. */
    public static function cents(Collection $directors, float $profit): array
    {
        $profitCents = max(0, (int) round($profit * 100));
        $weights = collect(self::configuration($directors))->map(fn ($row) => EventExpenseAmounts::cents($row['percentage'] ?? 0));
        $allocations = $weights->map(fn ($weight) => intdiv($profitCents * $weight, 10000))->all();
        $target = intdiv($profitCents * $weights->sum() + 5000, 10000);
        $ids = $weights->keys()->all();
        usort($ids, fn ($a, $b) => (($profitCents * $weights[$b]) % 10000 <=> ($profitCents * $weights[$a]) % 10000) ?: ($a <=> $b));
        $remainder = $target - array_sum($allocations);
        foreach ($ids as $id) {
            if ($remainder-- <= 0) break;
            $allocations[$id]++;
        }

        return $allocations;
    }
}
