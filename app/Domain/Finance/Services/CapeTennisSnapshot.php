<?php

namespace App\Domain\Finance\Services;

final class CapeTennisSnapshot
{
    private array $cents = [
        'registration_received' => 0,
        'registration_net' => 0,
        'registration_paid_out' => 0,
        'fees' => 0,
        'owed' => 0,
        'overpaid' => 0,
        'pending' => 0,
    ];

    /** Add one FinancialLedgerService::buildFySummaryRow() per event in the selected year. */
    public function add(array $row): void
    {
        foreach (['registration_received', 'registration_net', 'registration_paid_out'] as $key) {
            $this->cents[$key] += (int) round($row[$key] * 100);
        }

        $this->cents['fees'] += (int) round($row['registration_fees'] * 100);
        $this->cents['pending'] += (int) round($row['registration_pending'] * 100);

        // One event's overpayment cannot settle another event's obligations.
        $balance = (int) round($row['registration_balance'] * 100);
        $this->cents['owed'] += max(0, $balance);
        $this->cents['overpaid'] += max(0, -$balance);
    }

    public function totals(): array
    {
        return array_map(static fn (int $amount): float => $amount / 100, $this->cents);
    }
}
