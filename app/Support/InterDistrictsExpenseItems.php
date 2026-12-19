<?php

namespace App\Support;

use App\Models\EventExpense;

final class InterDistrictsExpenseItems
{
    /** @return list<array{name: string, cents: int}> */
    public static function forExpense(EventExpense $expense): array
    {
        // The 2026 Inter-Districts import stored these two breakdowns in descriptions.
        $type = match ((int) $expense->id) {
            89 => 'venue',
            90 => 'convenors',
            default => null,
        };

        if ((int) $expense->event_id !== 242 || $type === null || $expense->expense_type !== $type) {
            return [];
        }

        $description = preg_replace('/\.? Alderd budget 11 Dec 2026\.$/', '', trim($expense->description ?? ''));
        $items = [];

        foreach (explode(';', $description) as $group) {
            $pattern = $type === 'venue' ? '/^(.+) R([1-9][0-9]{0,7})$/' : '/^(.+): R([1-9][0-9]{0,7}) each$/';
            if (! preg_match($pattern, trim($group), $matches)) {
                return [];
            }

            $names = $type === 'venue' ? [$matches[1]] : preg_split('/,\s*|\s+and\s+/', $matches[1]);
            foreach ($names as $name) {
                $name = trim($name);
                if ($name === '') {
                    return [];
                }

                // The separately recorded R1,000 high-school charge identifies the grouped portion.
                if ($type === 'venue' && $name === 'Hermanus schools' && $matches[2] === '1000') {
                    $name = 'Hermanus Primary School';
                }

                $items[] = ['name' => $name, 'cents' => (int) $matches[2] * 100];
            }
        }

        if (array_sum(array_column($items, 'cents')) !== (int) round($expense->calculatedAmount() * 100)) {
            return [];
        }

        return $items;
    }
}
