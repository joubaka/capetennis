<?php

namespace Tests\Unit;

use App\Domain\Finance\Services\CapeTennisSnapshot;
use PHPUnit\Framework\TestCase;

final class CapeTennisSnapshotTest extends TestCase
{
    public function test_registration_totals_keep_event_debts_separate_and_exclude_other_ledgers(): void
    {
        $snapshot = new CapeTennisSnapshot;
        $snapshot->add([
            'registration_received' => 120.10,
            'registration_net' => 100.01,
            'registration_paid_out' => 50,
            'registration_fees' => 10.01,
            'registration_pending' => 2.05,
            'registration_balance' => 50.01,
            'clothing_received' => 80,
            'ctr_received' => 500,
            'total_gross' => 200.10,
            'pending_refunds' => 12.05,
        ]);
        $snapshot->add([
            'registration_received' => 20.20,
            'registration_net' => 10.05,
            'registration_paid_out' => 20,
            'registration_fees' => -0.02,
            'registration_pending' => 0,
            'registration_balance' => -9.95,
        ]);

        $expected = [
            'registration_received' => 140.30,
            'registration_net' => 110.06,
            'registration_paid_out' => 70.0,
            'fees' => 9.99,
            'owed' => 50.01,
            'overpaid' => 9.95,
            'pending' => 2.05,
        ];
        self::assertSame($expected, $snapshot->totals());
        self::assertSame($expected, $snapshot->totals());
        self::assertSame(array_fill_keys(array_keys($expected), 0.0), (new CapeTennisSnapshot)->totals());
    }
}
