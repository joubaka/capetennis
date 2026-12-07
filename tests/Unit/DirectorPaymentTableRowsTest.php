<?php
namespace Tests\Unit;

use App\Domain\Finance\Services\EventDirectorReconciliation;
use App\Models\EventPayout;
use App\Support\DirectorPaymentTableRows;
use PHPUnit\Framework\TestCase;

class DirectorPaymentTableRowsTest extends TestCase
{
    private function fixtures(): array
    {
        $source = (new EventPayout())->forceFill(['id' => 1, 'event_id' => 10, 'convenor_id' => 20, 'recipient_user_id' => 30,
            'purpose' => 'director_payment', 'payment_method' => 'recorded_payment', 'funding_source' => 'registration_entries', 'amount' => '100.01']);
        $adjustment = (new EventPayout())->forceFill(['id' => 2, 'event_id' => 10, 'convenor_id' => 20, 'recipient_user_id' => 30,
            'purpose' => 'clothing_allocation_adjustment', 'payment_method' => 'recorded_clothing_allocation', 'funding_source' => 'registration_entries', 'amount' => '-30.02']);
        $link = (object) ['id' => 40, 'event_id' => 10, 'source_payout_id' => 1, 'registration_adjustment_id' => 2, 'recipient_user_id' => 30, 'amount_cents' => 3002];
        return [$source, $adjustment, $link];
    }
    public function test_canonical_pair_groups_without_changing_signed_tournament_total(): void
    {
        [$source, $adjustment, $link] = $this->fixtures();
        $payments = collect([$adjustment, $source]);
        $rows = DirectorPaymentTableRows::build($payments, collect([$link]));
        $this->assertCount(1, $rows);
        $this->assertSame(3002, $rows->first()['allocated_cents']);
        $this->assertSame(6999, $rows->first()['net_cents']);
        $this->assertSame($payments->sum(fn ($payment) => EventDirectorReconciliation::signedPaymentCents($payment)), $rows->sum('net_cents'));
    }
    public function test_missing_source_wrong_amount_foreign_recipient_or_reversed_legs_keep_raw_rows(): void
    {
        foreach (['missing source', 'wrong amount', 'foreign recipient', 'reversed source', 'reversed adjustment'] as $case) {
            [$source, $adjustment, $link] = $this->fixtures();
            $payments = collect([$adjustment, $source]);
            if ($case === 'missing source') $payments = collect([$adjustment]);
            if ($case === 'wrong amount') $link->amount_cents = 3003;
            if ($case === 'foreign recipient') $adjustment->recipient_user_id = 99;
            if (str_starts_with($case, 'reversed')) $payments->push((new EventPayout())->forceFill(['id' => 3, 'event_id' => 10,
                'purpose' => 'payout_reversal', 'reversal_of_id' => $case === 'reversed source' ? 1 : 2, 'amount' => '1.00']));
            $rows = DirectorPaymentTableRows::build($payments, collect([$link]));
            $this->assertCount($payments->count(), $rows, $case);
            $this->assertTrue($rows->every(fn ($row) => $row['allocations']->isEmpty()), $case);
            $this->assertSame($payments->sum(fn ($payment) => EventDirectorReconciliation::signedPaymentCents($payment)), $rows->sum('net_cents'), $case);
        }
    }
}
