<?php
namespace App\Support;

use App\Domain\Finance\Services\EventDirectorReconciliation;
use Illuminate\Support\Collection;

/** Read-only display groups; raw signed ledger records remain unchanged. */
final class DirectorPaymentTableRows
{
    public static function build(Collection $payments, Collection $allocations): Collection
    {
        $byId = $payments->keyBy('id');
        $groups = collect(); $suppressed = [];
        foreach ($allocations->groupBy('source_payout_id') as $sourceId => $links) {
            $source = $byId->get($sourceId);
            if (! $source || $source->purpose !== 'director_payment' || $source->payment_method !== 'recorded_payment'
                || $source->funding_source !== 'registration_entries' || $source->settlement_details || $source->reversal_of_id
                || ! $source->convenor_id || ! $source->recipient_user_id
                || (float) $source->amount <= 0 || $payments->contains('reversal_of_id', $sourceId)) continue;
            $valid = $links->every(function ($link) use ($source, $byId, $payments) {
                $adjustment = $byId->get($link->registration_adjustment_id);
                return $adjustment && (int) $link->event_id === (int) $source->event_id
                    && (int) $adjustment->event_id === (int) $source->event_id
                    && (int) $adjustment->convenor_id === (int) $source->convenor_id
                    && (int) $link->recipient_user_id === (int) $source->recipient_user_id
                    && (int) $adjustment->recipient_user_id === (int) $source->recipient_user_id
                    && $adjustment->purpose === 'clothing_allocation_adjustment'
                    && $adjustment->payment_method === 'recorded_clothing_allocation'
                    && $adjustment->funding_source === 'registration_entries'
                    && ! $payments->contains('reversal_of_id', $adjustment->id)
                    && ! $adjustment->settlement_details && ! $adjustment->reversal_of_id
                    && $link->amount_cents > 0
                    && EventDirectorReconciliation::signedPaymentCents($adjustment) === -$link->amount_cents;
            });
            $allocated = (int) $links->sum('amount_cents');
            $net = EventDirectorReconciliation::signedPaymentCents($source) - $allocated;
            if (! $valid || $net < 0) continue;
            $groups->put($sourceId, ['payment' => $source, 'allocations' => $links, 'allocated_cents' => $allocated, 'net_cents' => $net]);
            foreach ($links as $link) $suppressed[] = (int) $link->registration_adjustment_id;
        }
        $rows = collect();
        foreach ($payments as $payment) {
            if (in_array((int) $payment->id, $suppressed, true)) continue;
            $rows->push($groups->get($payment->id) ?? ['payment' => $payment, 'allocations' => collect(), 'allocated_cents' => 0,
                'net_cents' => EventDirectorReconciliation::signedPaymentCents($payment)]);
        }
        return $rows->sortByDesc(fn ($row) => max((int) $row['payment']->id, (int) ($row['allocations']->max('registration_adjustment_id') ?? 0)))->values();
    }
}
