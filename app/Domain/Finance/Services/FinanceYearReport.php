<?php

namespace App\Domain\Finance\Services;

use App\Models\Event;
use App\Models\PlayerPlusOrder;
use App\Services\Performance\PlayerPlusReconciliation;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

final class FinanceYearReport
{
    public function __construct(private FinancialLedgerService $ledger, private PlayerPlusReconciliation $receipts) {}

    public function build(mixed $requested, string $page): array
    {
        $year = fn ($column) => DB::getDriverName() === 'sqlite' ? "strftime('%Y', $column)" : "YEAR($column)";
        $years = Event::whereNotNull('start_date')->selectRaw($year('start_date').' as fy')->distinct()->pluck('fy');
        $plus = Schema::hasTable('player_plus_orders');
        if ($plus) {
            $years = $years->concat(PlayerPlusOrder::whereNotNull('activated_at')->selectRaw($year('activated_at').' as fy')->distinct()->pluck('fy'));
        }
        $financeYears = $years->map(fn ($y) => (string) $y)->unique()->sort()->values();
        $financeYear = is_string($requested) && $financeYears->containsStrict($requested)
            ? $requested : ($financeYears->last() ?? (string) now()->year);
        $query = Event::whereYear('start_date', (int) $financeYear);
        $financeEvents = (clone $query)->orderByDesc('start_date')->orderByDesc('id')->paginate(25, ['*'], $page)->withQueryString();
        $ids = $financeEvents->pluck('id')->flip();
        $snapshot = new CapeTennisSnapshot;
        $keys = ['registration_received', 'registration_net', 'registration_paid_out', 'registration_balance',
            'registration_fees', 'registration_admin', 'registration_pending', 'registration_held',
            'clothing_received', 'clothing_net', 'clothing_paid_out', 'clothing_recoveries', 'clothing_offsets', 'clothing_balance', 'total_entries'];
        $financeSummary = array_fill_keys($keys, 0);
        $rows = [];
        foreach ($query->with('incomeItems')->lazyById(25) as $event) {
            $row = $this->ledger->buildFySummaryRow($event);
            $snapshot->add($row);
            foreach ($keys as $key) {
                $financeSummary[$key] += (int) round($row[$key] * 100);
            }
            if ($ids->has($event->id)) {
                $rows[$event->id] = $row;
            }
        }
        $financeSummary = array_map(fn ($amount): float => $amount / 100, $financeSummary);
        $financeSummary += $snapshot->totals();
        $financeByEvent = $financeEvents->getCollection()->map(fn ($event) => $rows[$event->id]);
        $ctr = $plus ? $this->ctr($financeYear) : null;

        return compact('financeYear', 'financeYears', 'financeEvents', 'financeByEvent', 'financeSummary', 'ctr')
            + ['availableFYs' => $financeYears, 'currentFY' => $financeYear];
    }

    private function ctr(string $year): array
    {
        $result = ['payfast' => 0, 'wallet' => 0, 'review' => 0];
        $orders = PlayerPlusOrder::verifiedSettlement()->whereYear('activated_at', (int) $year)
            ->when(Schema::hasColumn('player_plus_orders', 'super_user_test'), fn ($q) => $q->where('super_user_test', false));
        foreach ($orders->lazyById(100) as $order) {
            if ($order->reconciliation_reason || $order->price_cents <= 0) {
                $result['review']++;
                continue;
            }
            if ($order->payfast_paid) {
                // PlayerPlusService checks COMPLETE before recording. The receipt writer leaves payment_status null.
                $matches = $this->receipts->receipts($order)->limit(2)->get();
                if ($matches->count() !== 1 || !$order->payfast_pf_payment_id
                    || $matches->first()->is_test || $matches->first()->archived_at
                    || $matches->first()->transaction_type !== 'Player Plus'
                    || ! in_array($matches->first()->payment_status, [null, 'COMPLETE'], true)
                    || $matches->first()->pf_payment_id !== $order->payfast_pf_payment_id
                    || (int) round($matches->first()->amount_gross * 100) !== $order->price_cents) {
                    $result['review']++;
                    continue;
                }
            }
            $result[$order->payfast_paid ? 'payfast' : 'wallet'] += $order->price_cents;
        }

        return $result;
    }
}
