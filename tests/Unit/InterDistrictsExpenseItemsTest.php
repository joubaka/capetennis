<?php

namespace Tests\Unit;

use App\Models\EventExpense;
use App\Support\InterDistrictsExpenseItems;
use PHPUnit\Framework\TestCase;

final class InterDistrictsExpenseItemsTest extends TestCase
{
    public function test_venue_and_convenor_lines_reconcile_without_mutating_the_source(): void
    {
        $venues = new EventExpense([
            'event_id' => 242, 'expense_type' => 'venue', 'amount' => 3000,
            'description' => 'First Venue R2000; Second Venue R1000. Alderd budget 11 Dec 2026.',
        ]);
        $venues->id = 89;
        $convenors = new EventExpense([
            'event_id' => 242, 'expense_type' => 'convenors', 'amount' => 8000,
            'description' => 'A, B: R2200 each; C and D: R1400 each; E: R800 each. Alderd budget 11 Dec 2026.',
        ]);
        $convenors->id = 90;

        foreach ([[$venues, 2, 300000], [$convenors, 5, 800000]] as [$expense, $count, $cents]) {
            $original = $expense->getAttributes();
            $items = InterDistrictsExpenseItems::forExpense($expense);
            self::assertCount($count, $items);
            self::assertSame($cents, array_sum(array_column($items, 'cents')));
            self::assertSame($original, $expense->getAttributes());
        }

        self::assertSame(['A', 'B', 'C', 'D', 'E'], array_column(InterDistrictsExpenseItems::forExpense($convenors), 'name'));
    }

    public function test_other_events_and_unreconciled_descriptions_keep_the_original_line(): void
    {
        $expense = new EventExpense([
            'event_id' => 241, 'expense_type' => 'venue', 'amount' => 1000,
            'description' => 'First Venue R1000',
        ]);
        $expense->id = 89;
        self::assertSame([], InterDistrictsExpenseItems::forExpense($expense));

        $expense->event_id = 242;
        $expense->amount = 2000;
        self::assertSame([], InterDistrictsExpenseItems::forExpense($expense));

        $expense->description .= '; Missing amount';
        self::assertSame([], InterDistrictsExpenseItems::forExpense($expense));
    }
}
