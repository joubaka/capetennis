<?php

namespace App\Domain\Finance\Services;

use App\Domain\Finance\Constants\RefundType;
use App\Models\CategoryEventRegistration;
use App\Models\ClothingOrder;
use App\Models\Event;
use App\Models\EventPayout;
use App\Models\RegistrationOrder;
use App\Models\SiteSetting;
use App\Models\TeamPaymentOrder;
use App\Models\Transaction;
use App\Models\WalletTransaction;
use Illuminate\Support\Collection;

/**
 * FinancialLedgerService
 *
 * Single authoritative ledger builder for an event's financial state.
 *
 * Used by:
 *  - SuperAdminFinanceController (dashboard FY summary + per-event view)
 *  - EventTransactionController (PDF / export)
 *  - Future CSV / Excel exports
 *
 * Design decisions:
 *  - Gross Payments (gross_payments) = sum of all incoming money, NEVER reduced by refunds.
 *  - Completed Refunds reduce realized net revenue.
 *  - Pending Refunds are reported as a separate liability.
 *  - Wallet-only, hybrid, and PayFast-only orders are all included.
 *  - No double-counting: each registration/order is counted once.
 */
class FinancialLedgerService
{
    public function recordClothingSupplierInvoice(Event $event, \App\Models\User $actor, array $data): \App\Models\ClothingSupplierInvoice
    {
        return app(ClothingSupplierCosts::class)->invoice($event, $actor, $data);
    }
    public function recordClothingSupplierPayment(Event $event, \App\Models\ClothingSupplierInvoice $invoice, \App\Models\User $actor, array $data): \App\Models\ClothingSupplierPayment
    {
        return app(ClothingSupplierCosts::class)->pay($event, $invoice, $actor, $data);
    }
    public function reverseClothingSupplierInvoice(Event $event, \App\Models\ClothingSupplierInvoice $invoice, \App\Models\User $actor, array $data): \App\Models\ClothingSupplierInvoice
    {
        return app(ClothingSupplierCosts::class)->reverse($event, $invoice, $actor, $data);
    }
    public function configureDirectorProfitShares(Event $event, \App\Models\User $actor, array $data): void
    {
        app(EventDirectorProfitShares::class)->save($event, $actor, $data);
    }
    /** Archive a genuine zero-money source after an exact private-admin mistake review. */
    public function archiveErroneousPrivateAdminReceipt(Event $event, Transaction $receipt, string $archivedAt): void
    {
        abort_unless((\App\Support\FinanceMutationScope::allows('private_trial_admin_correction')
            || \App\Support\FinanceMutationScope::allows('admin_entry_wallet_correction'))
            && \Illuminate\Support\Facades\DB::transactionLevel() > 0, 403);
        if ((int) $receipt->event_id !== (int) $event->id || $receipt->item_name !== 'Admin Entry'
            || $receipt->transaction_type !== 'Registration' || $receipt->archived_at !== null
            || filled($receipt->pf_payment_id) || filled($receipt->custom_int5) || filled($receipt->custom_str5)
            || filled($receipt->payment_status) || (bool) $receipt->is_test
            || (float) $receipt->amount_gross !== 0.0 || (float) $receipt->amount_net !== 0.0 || (float) $receipt->amount_fee !== 0.0) {
            throw \Illuminate\Validation\ValidationException::withMessages(['correction' => 'Only the exact unarchived zero-money administrative receipt may be retired.']);
        }
        $affected = \Illuminate\Support\Facades\DB::table('transactions_pf')->where('id', $receipt->id)
            ->whereNull('archived_at')->update(['archived_at' => $archivedAt]);
        if ($affected !== 1) throw \Illuminate\Validation\ValidationException::withMessages(['correction' => 'Receipt state changed. Preview the correction again.']);
    }
    /** Internal half of the reviewed free-test archive; never changes money amounts. */
    public function archiveFreeTestReceipt(Event $event, Transaction $receipt, string $archivedAt): void
    {
        abort_unless(\App\Support\FinanceMutationScope::allows('free_test_archive')
            && \Illuminate\Support\Facades\DB::transactionLevel() > 0, 403);
        if ((int) $receipt->event_id !== (int) $event->id || $receipt->item_name !== 'Admin Entry'
            || $receipt->archived_at !== null || filled($receipt->pf_payment_id)
            || filled($receipt->custom_int5) || filled($receipt->custom_str5)
            || (float) $receipt->amount_gross !== 0.0 || (float) $receipt->amount_net !== 0.0
            || (float) $receipt->amount_fee !== 0.0) {
            throw \Illuminate\Validation\ValidationException::withMessages(['archive' => 'Only the exact unarchived zero-money Admin Entry receipt can be archived.']);
        }
        $affected = \Illuminate\Support\Facades\DB::table('transactions_pf')->where('id', $receipt->id)
            ->whereNull('archived_at')->update(['archived_at' => $archivedAt]);
        if ($affected !== 1) {
            throw \Illuminate\Validation\ValidationException::withMessages(['archive' => 'The receipt archive changed concurrently.']);
        }
    }

    /** Remove only empty-event generated fee projections, retained in the maintenance audit. */
    public function clearArchivedTestSystemExpenses(Event $event): void
    {
        abort_unless(\App\Support\FinanceMutationScope::allows('free_test_archive')
            && \Illuminate\Support\Facades\DB::transactionLevel() > 0, 403);
        $ledger = $this->buildForEvent($event);
        if ($ledger['paymentRows']->isNotEmpty() || $ledger['refundRows']->isNotEmpty()
            || $ledger['payoutRows']->isNotEmpty()) {
            throw \Illuminate\Validation\ValidationException::withMessages(['archive' => 'The event still has financial history; generated expenses cannot be cleared.']);
        }
        foreach (\App\Models\EventExpense::where('event_id', $event->id)->lockForUpdate()->get() as $expense) {
            $description = match ($expense->expense_type) {
                'cape_tennis_fee' => 'Cape Tennis fee (auto-synced)',
                'payfast' => 'PayFast fees (auto-synced)',
                default => null,
            };
            if ($description === null || $expense->description !== $description
                || $expense->paid_by_convenor_id || $expense->reimbursed_at || $expense->reimbursed_by
                || $expense->approved_at || $expense->approved_by || filled($expense->receipt_path)
                || filled($expense->recipient_name) || filled($expense->convenor_name)
                || $expense->budget_amount !== null) {
                throw \Illuminate\Validation\ValidationException::withMessages(['archive' => 'Only untouched generated system fee projections may be cleared.']);
            }
            $expense->delete();
        }
    }

    public function recordRegistrationPayout(Event $event, \App\Models\User $actor, array $data): EventPayout
    {
        return app(EventPayoutRecordingService::class)->record($event, $actor, $data);
    }

    public function reverseRegistrationPayout(EventPayout $payout, \App\Models\User $actor, array $data): EventPayout
    {
        return app(EventPayoutRecordingService::class)->reverse($payout, $actor, $data);
    }
    /** Confirm an event-only financial recipient identity; moves no money. */
    public function recordRegionalFinancialRecipientLink(Event $event, \App\Models\User $actor, array $data, bool $apply = false): array
    {
        return app(EventRegionFinancialRecipientLinkService::class)->record($event, $actor, $data, $apply);
    }


    /** Local archival evidence only; does not execute or notify a refund. */
    public function importHistoricalClothingRefund(Event $event, \App\Models\User $actor, array $snapshot, bool $apply = false): array
    {
        return app(HistoricalClothingRefundImportService::class)->import($event, $actor, $snapshot, $apply);
    }

    /** Record clothing evidence separately from registration payouts and totals. */
    public function recordClothingSettlement(Event $event, \App\Models\User $actor, array $data, ?EventPayout $directorSettlement = null): \App\Models\RegionalClothingSettlement
    {
        return app(RegionalClothingSettlementService::class)->record($event, $actor, $data, $directorSettlement);
    }

    /** Record an already-paid director payment; does not initiate a transfer. */
    public function recordExpenseReimbursement(Event $event, \App\Models\User $actor, array $data): EventPayout
    {
        return app(EventExpenseReimbursementService::class)->record($event, $actor, $data);
    }

    /** Record a full director settlement with separately audited clothing legs. */
    public function recordDirectorNetSettlement(Event $event, \App\Models\User $actor, array $data): EventPayout
    {
        return app(EventDirectorNetSettlementService::class)->record($event, $actor, $data);
    }

    public function allocateDirectorPaymentToClothing(Event $event, EventPayout $source, \App\Models\User $actor, array $data): \App\Models\DirectorPaymentClothingAllocation
    {
        return app(DirectorPaymentClothingAllocationService::class)->record($event, $source, $actor, $data);
    }

    // ─────────────────────────────────────────────────────────────────────────
    // Public API
    // ─────────────────────────────────────────────────────────────────────────

    /**
     * Build the complete ledger for a single event.
     *
     * Returns an associative array:
     *  - payment_rows        : Collection of received-payment rows plus admin-entry fee liabilities
     *  - refund_rows         : Collection of stdClass (type='refund'|'withdrawal', refund_status on each)
     *  - payout_rows         : Collection of stdClass (type='payout')
     *  - totals              : array (see buildTotals)
     *
     * refund_rows contains ALL withdrawn registrations:
     *   - type='refund'      → refund_status in (completed, pending)  — affects accounting
     *   - type='withdrawal'  → refund_status = not_refunded           — operational visibility only
     */
    public function buildForEvent(Event $event): array
    {
        $feePerEntry = (float) $event->cape_tennis_fee;

        $paymentRows = $this->buildPaymentRows($event, $feePerEntry);
        $refundRows  = $this->buildRefundRows($event, $feePerEntry);
        $payoutRows  = $this->buildPayoutRows($event);

        $totals = $this->buildTotals($paymentRows, $refundRows, $payoutRows, $this->clothingSettlements($event));

        return compact('paymentRows', 'refundRows', 'payoutRows', 'totals');
    }

    /**
     * Build a compact summary for the FY dashboard (no per-row detail needed).
     */
    public function buildFySummaryRow(Event $event): array
    {
        $feePerEntry     = (float) $event->cape_tennis_fee;
        $paymentRows     = $this->buildPaymentRows($event, $feePerEntry, summaryOnly: true);
        $refundRows      = $this->buildRefundRows($event, $feePerEntry);
        $payoutRows      = EventPayout::where('event_id', $event->id)->get(['amount'])
            ->map(fn ($payout) => (object) ['net' => -(float) $payout->amount]);
        $totals          = $this->buildTotals($paymentRows, $refundRows, $payoutRows, $this->clothingSettlements($event));

        $entryRows = $paymentRows->whereIn('type', ['payment', 'admin_entry_fee']);
        $recognizedRows = $paymentRows->whereIn('type', ['payment', 'admin_entry_fee', 'clothing_payment']);
        $totalEntries = $entryRows->sum(fn($r) => $r->entryCount ?? 1);

        return [
            'event'            => $event,
            'registration_fees' => round(-$entryRows->where('type', 'payment')->where('subtype', '!=', 'superseded_payfast_receipt')->sum('capeFee'), 2),
            'registration_admin' => round(-$entryRows->where('type', 'admin_entry_fee')->sum('capeFee'), 2),
            'registration_held' => round($entryRows->where('subtype', 'superseded_payfast_receipt')->sum('gross'), 2),
            'registration_pending' => round(-$refundRows->where('type', 'refund')->where('subtype', '!=', 'clothing_refund')
                ->where('refund_status', CategoryEventRegistration::REFUND_PENDING)->sum('net'), 2),
            'registration_received' => $totals['registration_received'],
            'registration_net' => $totals['registration_net'],
            'registration_paid_out' => $totals['total_paid_out'],
            'registration_balance' => $totals['registration_balance'],
            'clothing_received' => $totals['clothing_received'],
            'clothing_net' => $totals['clothing_net'],
            'clothing_paid_out' => $totals['clothing_paid_out'],
            'clothing_recoveries' => $totals['clothing_recoveries'],
            'clothing_offsets' => $totals['clothing_offsets'],
            'clothing_balance' => $totals['clothing_balance'],
            'gross_payments'   => $totals['gross_payments'],
            'completed_refunds' => $totals['completed_refunds'],
            'pending_refunds'  => $totals['pending_refunds'],
            'total_gross'      => $totals['gross_payments'],   // raw inflow (label compatibility)
            'total_income'     => $totals['net_revenue'],
            'total_entries'    => $totalEntries,
            'total_paid_out'   => $totals['total_paid_out'],
            'balance'          => $totals['balance'],
            'combined_paid_out' => $totals['combined_paid_out'],
            'has_transactions' => $recognizedRows->isNotEmpty(),
        ];
    }

    // ─────────────────────────────────────────────────────────────────────────
    // Payment rows
    // ─────────────────────────────────────────────────────────────────────────

    public function buildPaymentRows(Event $event, float $feePerEntry, bool $summaryOnly = false): Collection
    {
        // ── PayFast + Hybrid transactions ─────────────────────────────────
        $rawTransactions = Transaction::with([
            'user',
            'player',
            'category_event.category',
        ])
            ->where('event_id', $event->id)
            ->where('transaction_type', 'Registration')
            ->where('amount_gross', '>=', 0)
            ->where('is_test', false)
            ->whereNull('archived_at')
            ->orderByDesc('created_at')
            ->get();

        $context = $rawTransactions->isNotEmpty()
            ? $this->receiptContext($event, $rawTransactions) : null;
        $pfRows = $rawTransactions->map(fn ($tx) => $this->mapPayfastRow($tx, $feePerEntry, $context, $event));

        // ── Wallet-only individual orders (no PayFast tx at all) ──────────
        $walletOnlyRows = $this->buildWalletOnlyRows($event, $feePerEntry, $summaryOnly);

        // ── Wallet-only team orders (no PayFast tx at all) ─────────────────
        $teamWalletOnlyRows = $this->buildTeamWalletOnlyRows($event, $feePerEntry, $summaryOnly);

        // Clothing receipts belong to the event ledger, but they are not
        // registration entries and carry no Cape Tennis entry fee.
        $clothingRows = $this->buildClothingRows($event, $summaryOnly);

        return collect()
            ->merge($pfRows)
            ->merge($walletOnlyRows)
            ->merge($teamWalletOnlyRows)
            ->merge($this->buildManualReceiptRows($event, $feePerEntry))
            ->merge($this->buildParticipationReceiptRows($event))
            ->merge($clothingRows);
    }

    private function buildManualReceiptRows(Event $event, float $feePerEntry): Collection
    {
        return \App\Models\RegistrationManualReceipt::with(['order.user', 'order.items.player', 'order.items.category_event.category'])
            ->where('event_id', $event->id)->get()->map(function ($receipt) use ($event, $feePerEntry) {
                $order = $receipt->order;
                $gross = (float) $receipt->amount;
                $count = $order->items->count();
                $capeFee = -round($feePerEntry * $count, 2);
                $method = $receipt->method === 'eft' ? 'EFT' : 'Manual';
                return (object) [
                    'type' => 'payment', 'subtype' => 'manual_receipt', 'amount_gross' => $gross,
                    'amount_fee' => $capeFee, 'amount_net' => round($gross + $capeFee, 2),
                    'payment_method' => $method, 'refund_status' => null, 'withdrawal_status' => null,
                    'status_label' => $method, 'status_colour' => 'success', 'source_tx_id' => null,
                    'source_order_id' => $order->id, 'source_pf_id' => null, 'user_name' => $order->user?->name ?? '—', 'event_id' => $event->id,
                    'created_at' => $receipt->paid_at, 'player' => $order->user?->name ?? '—', 'method' => $method,
                    'gross' => $gross, 'fee' => 0.0, 'capeFee' => $capeFee, 'net' => round($gross + $capeFee, 2),
                    'pf_payment_id' => null, 'tx_id' => null, 'paid_at' => $receipt->paid_at,
                    'order' => $order, 'entryCount' => $count, 'payfastGross' => 0.0, 'walletUsed' => 0.0,
                    'registrationDetails' => $order->items->map(fn ($item) => ['player' => trim(($item->player?->name ?? '').' '.($item->player?->surname ?? '')), 'category' => $item->category_event?->category?->name ?? '—']),
                ];
            });
    }

    private function buildParticipationReceiptRows(Event $event): Collection
    {
        return \App\Models\TrialParticipationReceipt::with(['order.user', 'order.player'])->where('event_id', $event->id)->get()->map(function ($receipt) use ($event) {
            $order = $receipt->order;
            $gross = (float) $receipt->amount;
            $method = $receipt->method === 'eft' ? 'EFT' : 'Manual';
            return (object) ['type' => 'payment', 'subtype' => 'participation_receipt', 'amount_gross' => $gross, 'amount_fee' => 0.0, 'amount_net' => $gross,
                'payment_method' => $method, 'refund_status' => null, 'withdrawal_status' => null, 'status_label' => $method, 'status_colour' => 'success',
                'source_tx_id' => null, 'source_order_id' => $order->id, 'source_pf_id' => null, 'user_name' => $order->user?->name ?? '—', 'event_id' => $event->id,
                'created_at' => $receipt->paid_at, 'player' => $order->player?->full_name ?? '—', 'method' => $method, 'gross' => $gross, 'fee' => 0.0,
                'capeFee' => 0.0, 'net' => $gross, 'pf_payment_id' => null, 'tx_id' => null, 'paid_at' => $receipt->paid_at, 'order' => $order, 'entryCount' => 1,
                'payfastGross' => 0.0, 'walletUsed' => 0.0, 'registrationDetails' => collect()];
        });
    }

    private function buildTeamRefundRows(Event $event): Collection
    {
        $participationOrders = \App\Models\TrialParticipation::where('event_id', $event->id)->pluck('order_id');
        return TeamPaymentOrder::with(['player', 'beneficiary', 'user'])->where('event_id', $event->id)
            ->where('pay_status', true)
            ->where(fn ($q) => $q->whereIn('refund_status', ['pending', 'completed'])
                ->orWhere(fn ($q) => $q->whereNotNull('withdrawn_at')
                    ->where(fn ($q) => $q->whereIn('refund_status', ['not_refunded', 'waived'])->orWhereNull('refund_status'))))
            ->get()->map(function ($order) use ($event, $participationOrders) {
                $accounting = in_array($order->refund_status, ['pending', 'completed'], true);
                $status = $order->refund_status ?? 'not_refunded';
                $gross = $accounting ? (float) $order->refund_gross : (float) $order->total_amount;
                $net = $accounting ? -(float) $order->refund_net : 0.0;
                return (object) ['type' => $accounting ? 'refund' : 'withdrawal', 'subtype' => $participationOrders->contains($order->id) ? 'participation_refund' : 'team_refund', 'amount_gross' => $gross,
                    'amount_fee' => $accounting ? (float) $order->refund_fee : 0.0, 'amount_net' => $net, 'payment_method' => $order->refund_method,
                    'refund_status' => $status, 'withdrawal_status' => $order->withdrawn_at ? 'withdrawn' : null, 'status_label' => ucfirst($status), 'status_colour' => 'warning',
                    'source_tx_id' => null, 'source_order_id' => $order->id, 'team_order_id' => $order->id, 'source_pf_id' => $order->payfast_pf_payment_id, 'user_name' => $order->user?->name ?? '—', 'event_id' => $event->id,
                    'created_at' => $order->refunded_at ?? $order->withdrawn_at ?? $order->updated_at, 'player' => ($order->beneficiary ?? $order->player)?->full_name ?? '—', 'method' => $order->refund_method,
                    'gross' => $accounting ? -$gross : 0.0, 'fee' => $accounting ? (float) $order->refund_fee : 0.0, 'capeFee' => 0.0, 'net' => $net,
                    'refund_gross' => $accounting ? (float) $order->refund_gross : 0.0, 'refund_fee' => $accounting ? (float) $order->refund_fee : 0.0,
                    // Team orders do not record an original payment date. Never substitute a refund/update date.
                    'paid_at' => null,
                    'refund_net' => $accounting ? (float) $order->refund_net : 0.0, 'order' => $order, 'model' => $order];
            });
    }

    // ─────────────────────────────────────────────────────────────────────────
    // Refund / Withdrawal rows
    // ─────────────────────────────────────────────────────────────────────────

    /**
     * Build individual and team refunds, plus informational withdrawals.
     *
     * Row types returned:
     *   type='refund'     → refund_status completed|pending — only completed reduces realized net
     *   type='withdrawal' → refund_status not_refunded|null  — operational visibility, NOT deducted
     *
     * The $grossRefund <= 0 guard is intentionally removed for withdrawal rows so that
     * admin-entered (R 0.00) withdrawals remain visible in the operational ledger.
     */
    public function buildRefundRows(Event $event, float $feePerEntry): Collection
    {
        $entries = CategoryEventRegistration::with([
            'players',
            'categoryEvent.category',
            'payfastTransaction',
        ])
            ->whereHas('categoryEvent', fn($q) => $q->where('event_id', $event->id))
            ->where('status', 'withdrawn')
            ->whereIn('refund_status', [
                CategoryEventRegistration::REFUND_COMPLETED,
                CategoryEventRegistration::REFUND_PENDING,
                'not_refunded',
            ])
            ->get();
        $originals = app(\App\Domain\Payments\Services\WithdrawalAmountEvidence::class)
            ->resolve($event, $entries->where('refund_status', 'not_refunded'));

        return $entries->map(function ($reg) use ($originals) {
                $refundStatus = $reg->refund_status ?? 'not_refunded';
                $isNoRefund   = $refundStatus === 'not_refunded';
                $payment = $isNoRefund ? $originals->get($reg->id, []) : $reg->paymentInfo();

                $grossRefund      = round((float) ($reg->refund_gross ?? 0), 2);
                $totalPaid        = round((float) ($payment['gross'] ?? 0) + (float) ($payment['wallet_paid'] ?? 0), 2);

                // Missing evidence must not suggest a refund amount or inflate retained income.
                $originalPaymentGross = $totalPaid;

                $displayGross = $isNoRefund ? $originalPaymentGross : $grossRefund;

                // Use execution snapshots, including an explicit zero; never reconstruct refunds from current fees.
                $refundFee = round((float) ($reg->refund_fee ?? 0), 2);
                $refundNet = round((float) ($reg->refund_net ?? 0), 2);
                $refundMethod = strtolower($reg->refund_method ?? '');

                // Row type: 'refund' affects accounting; 'withdrawal' is operational only
                $rowType = $isNoRefund ? 'withdrawal' : 'refund';

                $subtype = match($refundStatus) {
                    'completed' => $refundMethod ? "refund_{$refundMethod}" : 'refund_completed',
                    'pending'   => $refundMethod ? "refund_{$refundMethod}_pending" : 'refund_pending',
                    default     => 'withdrawal_no_refund',
                };

                $statusLabel = match($refundStatus) {
                    'completed'    => RefundType::label($refundMethod) . ' (Completed)',
                    'pending'      => RefundType::label($refundMethod ?: 'bank') . ' (Pending)',
                    'not_refunded' => 'No Refund',
                    default        => 'Withdrawn',
                };

                return (object) [
                    // ── Canonical normalized fields ───────────────────────────
                    'type'              => $rowType,
                    'subtype'           => $subtype,
                    'amount_gross'      => $displayGross,
                    'amount_fee'        => $isNoRefund ? 0 : $refundFee,
                    'amount_net'        => $isNoRefund ? 0 : -$refundNet,
                    'payment_method'    => $refundMethod ?: null,
                    'refund_status'     => $refundStatus,
                    'withdrawal_status' => $reg->status,
                    'status_label'      => $statusLabel,
                    'status_colour'     => $isNoRefund ? 'secondary' : RefundType::colour($refundStatus),
                    'source_tx_id'      => $payment['transaction_id'] ?? null,
                    'source_order_id'   => $isNoRefund ? ($payment['order_id'] ?? null) : null,
                    'source_pf_id'      => $payment['pf_payment_id'] ?? null,
                    'cer_id'            => $reg->id,
                    'user_name'         => $reg->display_name,
                    'event_id'          => optional($reg->categoryEvent)->event_id,
                    // ── Legacy fields (Blade/view compatibility) ──────────────
                    'created_at'    => $reg->refunded_at ?? $reg->withdrawn_at ?? $reg->updated_at,
                    'player'        => $reg->display_name,
                    'category'      => optional($reg->categoryEvent->category)->name,
                    'method'        => $isNoRefund ? 'No Refund' : ucfirst($reg->refund_method ?? ''),
                    'pf_payment_id' => $payment['pf_payment_id'] ?? null,
                    'tx_id'         => $payment['transaction_id'] ?? null,
                    'paid_at'       => $payment['paid_at'] ?? null,
                    'refund_gross'  => $isNoRefund ? 0 : $grossRefund,
                    'refund_fee'    => $isNoRefund ? 0 : $refundFee,
                    'refund_net'    => $isNoRefund ? 0 : $refundNet,
                    // gross/fee/net for display arithmetic — withdrawal rows are informational (0 impact)
                    'gross'         => $isNoRefund ? 0 : -$grossRefund,
                    'fee'           => $isNoRefund ? 0 : $refundFee,
                    'capeFee'       => 0.0,
                    'net'           => $isNoRefund ? 0 : -$refundNet,
                    // For display: original amount paid (shown on withdrawal rows)
                    'original_gross' => $originalPaymentGross,
                    'original_amount_verified' => $isNoRefund ? $originals->has($reg->id) : null,
                    'original_amount_requires_review' => $isNoRefund && (! $originals->has($reg->id) || ($payment['requires_review'] ?? false)),
                    'registrationDetails' => $reg->players->map(fn ($player) => [
                        'player' => trim($player->name . ' ' . $player->surname),
                        'category' => $reg->categoryEvent?->category?->name ?? '—',
                        'price' => $originalPaymentGross,
                    ])->values(),
                ];
            })
            ->toBase()->merge($this->buildTeamRefundRows($event))->merge($this->buildClothingRefundRows($event))
            ->merge($this->buildCategoryAdjustmentRefundRows($event))->values();
    }

    private function buildCategoryAdjustmentRefundRows(Event $event): Collection
    {
        return \App\Models\CategoryAdjustment::with(['user', 'entry.registration.players', 'targetCategory.category'])
            ->where('event_id', $event->id)->whereNotNull('applied_at')->where('wallet_credit', '>', 0)->get()
            ->map(function ($adjustment) use ($event) {
                $credit = (float) $adjustment->wallet_credit;
                $player = $adjustment->entry?->registration?->players->first();
                return (object) [
                    'type' => 'refund', 'subtype' => 'category_adjustment_wallet',
                    'amount_gross' => $credit, 'amount_fee' => 0.0, 'amount_net' => -$credit,
                    'payment_method' => 'wallet', 'refund_status' => 'completed', 'withdrawal_status' => null,
                    'status_label' => 'Category difference (Wallet)', 'status_colour' => 'success',
                    'source_tx_id' => null, 'source_order_id' => null, 'source_pf_id' => null,
                    'cer_id' => $adjustment->entry_id, 'user_name' => $adjustment->user?->name ?? '—', 'event_id' => $event->id,
                    'created_at' => $adjustment->applied_at, 'player' => $player?->full_name ?? '—',
                    'category' => $adjustment->targetCategory?->category?->name, 'method' => 'Wallet',
                    'pf_payment_id' => null, 'tx_id' => null, 'paid_at' => $adjustment->applied_at,
                    'refund_gross' => $credit, 'refund_fee' => 0.0, 'refund_net' => $credit,
                    'gross' => -$credit, 'fee' => 0.0, 'capeFee' => 0.0, 'net' => -$credit,
                    'original_gross' => $adjustment->payment_before['total_paid'], 'model' => $adjustment,
                    'registrationDetails' => collect([['player' => $player?->full_name ?? '—',
                        'category' => $adjustment->targetCategory?->category?->name, 'price' => $credit]]),
                ];
            });
    }

    private function buildClothingRefundRows(Event $event): Collection
    {
        return \App\Models\ClothingRefund::with(['payer', 'order.player', 'items.item'])
            ->where('event_id', $event->id)->whereIn('refund_status', ['pending', 'completed'])->get()
            ->map(function ($refund) use ($event) {
                $gross = (float) $refund->refund_gross;
                $net = -(float) $refund->refund_net;
                return (object) [
                    'type' => 'refund', 'subtype' => 'clothing_refund', 'amount_gross' => $gross,
                    'amount_fee' => (float) $refund->refund_fee, 'amount_net' => $net,
                    'payment_method' => $refund->refund_method, 'refund_status' => $refund->refund_status,
                    'withdrawal_status' => null, 'status_label' => 'Clothing '.ucfirst($refund->refund_method).' ('.ucfirst($refund->refund_status).')',
                    'status_colour' => RefundType::colour($refund->refund_status),
                    'source_tx_id' => null, 'source_order_id' => $refund->clothing_order_id,
                    'source_pf_id' => $refund->order?->payfast_pf_payment_id ?: $refund->order?->pf_id,
                    'user_name' => $refund->payer?->name ?? '—', 'event_id' => $event->id,
                    'created_at' => $refund->refunded_at ?? $refund->created_at,
                    'player' => $refund->payer?->name ?? '—', 'method' => ucfirst($refund->refund_method),
                    'gross' => -$gross, 'fee' => (float) $refund->refund_fee, 'capeFee' => 0.0, 'net' => $net,
                    'refund_gross' => $gross, 'refund_fee' => (float) $refund->refund_fee, 'refund_net' => (float) $refund->refund_net,
                    'pf_payment_id' => $refund->order?->payfast_pf_payment_id ?: $refund->order?->pf_id,
                    'tx_id' => null, 'paid_at' => $refund->order?->paid_at,
                    'order' => $refund->order, 'model' => $refund,
                    'registrationDetails' => $refund->items->map(fn ($line) => [
                        'player' => $refund->payer?->name ?? '—',
                        'category' => ($line->item?->item_name ?? 'Clothing').' × '.$line->quantity,
                        'price' => (float) $line->amount,
                    ]),
                ];
            });
    }

    // ─────────────────────────────────────────────────────────────────────────
    // Payout rows
    // ─────────────────────────────────────────────────────────────────────────

    public function buildPayoutRows(Event $event): Collection
    {
        return EventPayout::with(['convenor.user', 'paidByUser'])
            ->where('event_id', $event->id)
            ->orderByDesc('paid_at')
            ->get()
            ->map(fn($p) => (object) [
                // ── Canonical normalized fields ───────────────────────────
                'type'              => 'payout',
                'subtype'           => 'event_payout',
                'amount_gross'      => -(float) $p->amount,
                'amount_fee'        => 0,
                'amount_net'        => -(float) $p->amount,
                'payment_method'    => $p->payment_method,
                'refund_status'     => null,
                'withdrawal_status' => null,
                'status_label'      => $p->purpose === 'clothing_allocation_adjustment' ? 'Clothing allocation (no new cash)' : ($p->purpose === 'payout_reversal' ? 'Accounting correction' : ($p->settlement_details ? 'Registration settlement (including withholding)' : 'Payout')),
                'status_colour'     => 'dark',
                'source_tx_id'      => null,
                'source_order_id'   => null,
                'source_pf_id'      => null,
                'user_name'         => $p->recipient_name
                    ?? optional(optional($p->convenor)->user)->name
                    ?? '—',
                'event_id'          => $p->event_id,
                // ── Legacy fields ─────────────────────────────────────────
                'created_at'  => $p->paid_at ?? $p->created_at,
                'player'      => $p->recipient_name
                    ?? optional(optional($p->convenor)->user)->name
                    ?? '—',
                'method'      => $p->payment_method,
                'gross'       => -(float) $p->amount,
                'fee'         => 0,
                'capeFee'     => 0,
                'net'         => -(float) $p->amount,
                'cash_net'    => $p->purpose === 'clothing_allocation_adjustment' ? 0.0 : -((float) $p->amount - collect($p->settlement_details['clothing'] ?? [])
                    ->where('kind', 'recovery')->sum(fn ($leg) => abs($leg['contribution_cents'])) / 100),
                'description' => $p->description,
                'reference'   => $p->reference,
                'model'       => $p,
            ]);
    }

    // ─────────────────────────────────────────────────────────────────────────
    // Totals
    // ─────────────────────────────────────────────────────────────────────────

    /**
     * Build totals from pre-computed payment/refund/payout collections.
     *
     * Gross Payments  = total money received (PayFast + wallet, all methods).
     * Completed Refunds = only refunds whose refund_status = 'completed'.
     * Pending Refunds   = only refunds whose refund_status = 'pending' (liability).
     * Net Revenue       = payments net − saved completed refund net amounts.
     * Balance           = registration balance + clothing balance after settlements.
     * total_paid_out remains registration-only; combined_paid_out includes clothing payouts.
     */
    public function buildTotals(Collection $paymentRows, Collection $refundRows, Collection $payoutRows, array $clothingSettlements = []): array
    {
        $grossPayments    = round($paymentRows->sum('gross'), 2);
        $pfFees           = round($paymentRows->sum('fee'), 2);
        $capeFees         = round($paymentRows->sum('capeFee'), 2);

        // Only 'refund' type rows affect accounting — 'withdrawal' (not_refunded) are informational
        $accountingRefunds = $refundRows->where('type', 'refund');
        $noRefundRows      = $refundRows->where('type', 'withdrawal');

        $completedRefunds = $accountingRefunds->where('refund_status', CategoryEventRegistration::REFUND_COMPLETED);
        $pendingRefunds   = $accountingRefunds->where('refund_status', CategoryEventRegistration::REFUND_PENDING);

        // Only completed refunds reduce realized net
        $completedRefundGross     = round($completedRefunds->sum('refund_gross'), 2);
        $completedRefundNetImpact = round($completedRefunds->sum('net'), 2);

        $pendingRefundGross = round($pendingRefunds->sum('refund_gross'), 2);
        $noRefundCount      = $noRefundRows->count();

        // Net revenue = payments net + completed refund net impact
        $paymentsNet = round($grossPayments + $pfFees + $capeFees, 2);
        $netRevenue  = round($paymentsNet + $completedRefundNetImpact, 2);

        $clothingPayments = $paymentRows->where('type', 'clothing_payment');
        $registrationPayments = $paymentRows->whereIn('type', ['payment', 'admin_entry_fee']);
        $registrationReceived = round($registrationPayments->sum('gross'), 2);
        // Late/superseded receipts remain payer funds awaiting reconciliation,
        // not money payable to the convenor. Retain them in received/cash totals.
        $registrationPayablePayments = $registrationPayments->reject(
            fn ($row) => ($row->subtype ?? null) === 'superseded_payfast_receipt'
        );
        $registrationNet = round($registrationPayablePayments->sum(
            fn ($row) => (float) ($row->gross ?? 0) + (float) ($row->fee ?? 0) + (float) ($row->capeFee ?? 0)
        ) + $completedRefunds->where('subtype', '!=', 'clothing_refund')->sum('net'), 2);
        $clothingReceived = round($clothingPayments->sum('gross'), 2);
        $clothingNet = round($clothingPayments->sum(
            fn ($row) => (float) ($row->gross ?? 0) + (float) ($row->fee ?? 0) + (float) ($row->capeFee ?? 0)
        ) + $completedRefunds->where('subtype', 'clothing_refund')->sum('net'), 2);

        // Ordinary payouts are negative ledger rows; linked opposite entries
        // correct an incorrect record without deleting its original evidence.
        $totalPaidOut = round($payoutRows->sum(fn($r) => -($r->net ?? 0)), 2);
        $registrationBalance = round($registrationNet - $totalPaidOut, 2);
        $clothingPaidOut = round((float) ($clothingSettlements['payout'] ?? 0), 2);
        $clothingRecoveries = round((float) ($clothingSettlements['recovery'] ?? 0), 2);
        $clothingWithheld = round((float) ($clothingSettlements['registration_withheld'] ?? 0), 2);
        $clothingOffsets = round((float) ($clothingSettlements['offset_in'] ?? 0) - (float) ($clothingSettlements['offset_out'] ?? 0), 2);
        $clothingBalance = round($clothingNet - $clothingPaidOut + $clothingRecoveries + $clothingOffsets, 2);
        $balance = round($registrationBalance + $clothingBalance, 2);

        return [
            'gross_payments'         => $grossPayments,
            'pf_fees'                => $pfFees,
            'cape_fees'              => $capeFees,
            'payments_net'           => $paymentsNet,
            'completed_refunds'      => $completedRefundGross,
            'completed_refund_adj'   => $completedRefundNetImpact,
            'pending_refunds'        => $pendingRefundGross,
            'no_refund_count'        => $noRefundCount,
            'net_revenue'            => $netRevenue,
            'registration_received'  => $registrationReceived,
            'registration_net'       => $registrationNet,
            'registration_balance'   => $registrationBalance,
            'clothing_received'      => $clothingReceived,
            'clothing_net'           => $clothingNet,
            'clothing_paid_out'      => $clothingPaidOut,
            'clothing_recoveries'    => $clothingRecoveries,
            'clothing_offsets'      => $clothingOffsets,
            'clothing_balance'      => $clothingBalance,
            'clothing_withheld'     => $clothingWithheld,
            'combined_paid_out'     => round($totalPaidOut + $clothingPaidOut - $clothingWithheld, 2),
            'total_paid_out'         => $totalPaidOut,
            'balance'                => $balance,
            // Legacy aliases for view compatibility
            'total_gross'            => $grossPayments,
            'total_income'           => $netRevenue,
            'totalGross'             => $grossPayments,
            'totalPayfastFees'       => $pfFees,
            'totalCapeTennisFees'    => $capeFees,
            'netTournamentIncome'    => $netRevenue,
            'totalPaidOut'           => $totalPaidOut,
        ];
    }

    // ─────────────────────────────────────────────────────────────────────────
    // Internals
    // ─────────────────────────────────────────────────────────────────────────

    private function clothingSettlements(Event $event): array
    {
        // Preserve settlement evidence even if a region is removed from event setup.
        $totals = \App\Models\RegionalClothingSettlement::where('event_id', $event->id)
            ->selectRaw('kind, SUM(amount) as amount')->groupBy('kind')->pluck('amount', 'kind')->all();
        $totals['registration_withheld'] = \App\Models\RegionalClothingSettlement::where('event_id', $event->id)
            ->whereNotNull('event_payout_id')->where('kind', 'recovery')->sum('amount');

        return $totals;
    }

    private function buildClothingRows(Event $event, bool $summaryOnly = false): Collection
    {
        return ClothingOrder::with($summaryOnly ? [] : [
            'user',
            'player',
            'team.regions',
            'team.category',
            'items.itemType',
            'items.size',
        ])
            ->where('event_id', $event->id)
            ->where('pay_status', 1)
            ->where('status', 'completed')
            ->orderByDesc('paid_at')
            ->get()
            ->map(function (ClothingOrder $order) use ($summaryOnly) {
                // amount_paid was introduced after legacy paid orders existed.
                // Their snapshotted total is the defensible received fallback.
                $gross = round((float) ($order->amount_paid ?? $order->total), 2);
                $fee = -abs(round((float) $order->payfast_fee, 2));
                $net = round($gross + $fee, 2);
                if ($summaryOnly) {
                    return (object) ['type' => 'clothing_payment', 'gross' => $gross, 'fee' => $fee,
                        'capeFee' => 0.0, 'net' => $net, 'entryCount' => 0];
                }
                $playerName = trim(($order->player?->name ?? '') . ' ' . ($order->player?->surname ?? '')) ?: '—';
                $teamName = $order->team?->name ?? '—';
                $regionName = $order->team?->regions?->region_name ?? '—';
                $details = $order->items->map(fn ($item) => [
                    'player' => $playerName,
                    'category' => 'Clothing',
                    'price' => round((float) $item->line_total, 2),
                    'item' => $item->item_name ?? $item->itemType?->item_type_name ?? '—',
                    'size' => $item->size_name ?? $item->size?->size ?? '—',
                    'quantity' => (int) $item->qty,
                    'unit_price' => round((float) $item->price, 2),
                    'team' => $teamName,
                    'region' => $regionName,
                ])->values();

                return (object) [
                    'type' => 'clothing_payment',
                    'subtype' => 'clothing_order',
                    'amount_gross' => $gross,
                    'amount_fee' => $fee,
                    'amount_net' => $net,
                    'payment_method' => 'PayFast',
                    'refund_status' => null,
                    'withdrawal_status' => null,
                    'status_label' => 'Clothing payment',
                    'status_colour' => 'success',
                    'source_tx_id' => null,
                    'source_order_id' => $order->id,
                    'source_pf_id' => $order->payfast_pf_payment_id ?: $order->pf_id,
                    'user_name' => $order->user?->name ?? '—',
                    'event_id' => $order->event_id,
                    'created_at' => $order->paid_at ?? $order->updated_at,
                    'player' => $playerName,
                    'team' => $teamName,
                    'region' => $regionName,
                    'method' => 'PayFast',
                    'gross' => $gross,
                    'fee' => $fee,
                    'capeFee' => 0.0,
                    'net' => $net,
                    'pf_payment_id' => $order->payfast_pf_payment_id ?: $order->pf_id,
                    'tx_id' => null,
                    'paid_at' => $order->paid_at,
                    'order' => $order,
                    'entryCount' => 0,
                    'payfastGross' => $gross,
                    'walletUsed' => 0.0,
                    'registrationDetails' => $details,
                ];
            });
    }

    /** Fresh lookups for this event build only; no persistent financial cache. */
    private function receiptContext(Event $event, Collection $transactions): array
    {
        $individualIds = $transactions->filter(fn ($tx) => blank($tx->custom_str5))->pluck('custom_int5')->filter()->unique();
        $teamIds = $transactions->where('custom_str5', 'TeamOrder')->pluck('custom_int5')->filter()->unique();
        // Load only receipt-referenced baskets, then validate every loaded item.
        // Nested EXISTS / NOT EXISTS plans can scan the complete order history
        // repeatedly on MySQL even when the outer order ID is known.
        $referencedOrders = RegistrationOrder::with(['items.player', 'items.category_event.category'])
            ->whereIn('id', $individualIds)->get()->keyBy('id');
        $individualOrders = $referencedOrders->filter(fn ($order) => $order->items->isNotEmpty()
            && $order->items->every(fn ($item) => $item->category_event !== null
                && (string) $item->category_event->event_id === (string) $event->id));
        $teamOrders = TeamPaymentOrder::with(['player', 'beneficiary', 'team.category.category'])
            ->whereIn('id', $teamIds)->where('event_id', $event->id)->get()->keyBy('id');
        // Reconciliation intentionally has broader eligibility than order metadata:
        // keep the original service's audit checks for cancelled unpaid candidates.
        $reconciliationCandidates = $referencedOrders->filter(fn ($order) => $order->status === 'cancelled'
            && ! $order->pay_status
            && $order->items->contains(fn ($item) => $item->category_event !== null
                && (string) $item->category_event->event_id === (string) $event->id));

        return [
            'individual_orders' => $individualOrders,
            'team_orders' => $teamOrders,
            'participations' => \App\Models\TrialParticipation::where('event_id', $event->id)
                ->whereIn('order_id', $teamIds)->get()->keyBy('order_id'),
            'reconciliation_candidates' => $reconciliationCandidates,
            'fee_rates' => [SiteSetting::getPayfastFeePercentage(), (float) SiteSetting::get('payfast_fee_flat', 2.00),
                (float) SiteSetting::get('payfast_vat_rate', 14)],
        ];
    }

    private function mapPayfastRow(Transaction $tx, float $feePerEntry, ?array $context = null, ?Event $event = null): object
    {
        $categoryAdjustment = $tx->custom_str5 === 'CategoryAdjustment'
            ? \App\Models\CategoryAdjustment::whereKey($tx->custom_int5)->where('event_id', $tx->event_id)
                ->where('user_id', $tx->custom_int4)->where('player_id', $tx->player_id)
                ->where('payfast_pf_payment_id', $tx->pf_payment_id)->first() : null;
        // PayFast's order number is shared by independent order tables. Resolve
        // its type, payer and event before using any wallet or entry metadata.
        if ($context !== null) {
            $teamOrder = $tx->custom_str5 === 'TeamOrder' ? $context['team_orders']->get($tx->custom_int5) : null;
            if ($teamOrder && (string) $teamOrder->user_id !== (string) $tx->custom_int4) {
                $teamOrder = null;
            }
            $individualOrder = blank($tx->custom_str5) ? $context['individual_orders']->get($tx->custom_int5) : null;
            if ($individualOrder && (string) $individualOrder->user_id !== (string) $tx->custom_int4) {
                $individualOrder = null;
            }
        } else {
            $teamOrder = $tx->custom_str5 === 'TeamOrder'
                ? TeamPaymentOrder::with(['player', 'beneficiary', 'team.category.category'])
                    ->whereKey($tx->custom_int5)->where('event_id', $tx->event_id)
                    ->where('user_id', $tx->custom_int4)->first()
                : null;
            $individualOrder = blank($tx->custom_str5)
                ? RegistrationOrder::with(['items.player', 'items.category_event.category'])
                    ->whereKey($tx->custom_int5)->where('user_id', $tx->custom_int4)
                    ->whereHas('items.category_event', fn ($query) => $query->where('event_id', $tx->event_id))
                    ->whereDoesntHave('items.category_event', fn ($query) => $query->where('event_id', '!=', $tx->event_id))
                    ->whereDoesntHave('items', fn ($query) => $query->whereDoesntHave('category_event'))
                    ->first()
                : null;
        }
        $reconciliationOrder = $teamOrder?->collection_status === 'reconciliation_required' ? $teamOrder : null;
        $requiresReconciliation = ($tx->custom_str5 === 'CategoryAdjustment' && ! $categoryAdjustment?->applied_at)
            || $reconciliationOrder !== null
            || (($context === null || $context['reconciliation_candidates']->has($tx->custom_int5))
                && app(\App\Domain\Payments\Services\ExpiredPayfastHandoffService::class)->registrationReceiptRequiresReconciliation($tx));
        $participation = $teamOrder ? ($context !== null
            ? $context['participations']->get($teamOrder->id)
            : \App\Models\TrialParticipation::where('order_id', $teamOrder->id)->where('event_id', $tx->event_id)->first()) : null;
        $resolvedOrder = $teamOrder ?? $individualOrder;
        $items        = collect(($participation || $requiresReconciliation) ? [] : (optional($resolvedOrder)->items ?? []));
        $entryCount   = ($requiresReconciliation || ($tx->custom_int5 && ! $resolvedOrder)) ? 0 : max(1, $items->count());
        $payfastGross = round((float) $tx->amount_gross, 2);
        $walletUsed   = (! $requiresReconciliation && $resolvedOrder?->wallet_debited)
            ? round((float) $resolvedOrder->wallet_reserved, 2) : 0.0;
        $grossTx      = $payfastGross + $walletUsed;

        $isAdminEntry = $tx->item_name === 'Admin Entry'
            && $tx->pf_payment_id === null
            && $walletUsed == 0
            && $payfastGross == 0;
        $isUnmarkedZeroValue = ! $isAdminEntry
            && $tx->pf_payment_id === null
            && $walletUsed == 0
            && $payfastGross == 0;

        if ($isAdminEntry) {
            $pfFeeTx = 0;
            $method  = 'Admin Entry';
        } elseif ($isUnmarkedZeroValue) {
            $pfFeeTx = 0;
            $method  = 'Unreconciled';
        } elseif ($walletUsed > 0 && $payfastGross > 0) {
            $pfFeeTx = -1 * ($context !== null
                ? SiteSetting::calculatePayfastFeeWithRates($payfastGross, ...$context['fee_rates'])
                : SiteSetting::calculatePayfastFee($payfastGross));
            $method  = 'PayFast + Wallet';
        } else {
            $pfFeeTx = -1 * ($context !== null
                ? SiteSetting::calculatePayfastFeeWithRates($payfastGross, ...$context['fee_rates'])
                : SiteSetting::calculatePayfastFee($payfastGross));
            $method  = 'PayFast';
        }

        // Transaction rows retain the fee captured when the transaction was created.
        // Legacy paid/admin rows without a snapshot fall back to the event fee that
        // was supplied by the caller. Unmarked zero-value rows carry no liability.
        $hasFinancialValue = $grossTx > 0;
        $capturedCapeFee = $tx->cape_tennis_fee;
        // Only infer a free admin liability when no fee was captured. An explicit
        // snapshot survives later event/category repricing and is never rewritten.
        $legacyFreeAdmin = $isAdminEntry && $capturedCapeFee === null
            && (int) $tx->category_event?->event_id === (int) $tx->event_id
            && $event !== null
            && round((float) ($tx->category_event->entry_fee ?? $event->entryFee), 2) <= 0;
        $capeFeeAmount = ($isAdminEntry || $hasFinancialValue)
            ? ($capturedCapeFee !== null
                ? abs(round((float) $capturedCapeFee, 2))
                : ($legacyFreeAdmin ? 0.0 : round($feePerEntry * $entryCount, 2)))
            : 0.0;
        $capeFeeTx = ($participation || $requiresReconciliation) ? 0.0 : -1 * $capeFeeAmount;
        $netTx     = round($grossTx + $pfFeeTx + $capeFeeTx, 2);

        $playerName = ($tx->pf_payment_id === null)
            ? trim(optional($tx->player)->name . ' ' . optional($tx->player)->surname)
            : optional($tx->user)->name;

        $registrationDetails = $items->map(fn ($item) => [
            'player' => trim(($item->player?->name ?? '') . ' ' . ($item->player?->surname ?? '')) ?: '—',
            'category' => $item->category_event?->category?->name ?? '—',
            'price' => (float) ($item->item_price ?? 0),
        ])->values();

        if ($teamOrder && ! $requiresReconciliation) {
            $entryPlayer = $teamOrder->beneficiary ?? $teamOrder->player;
            $registrationDetails = collect([[
                'player' => trim(($entryPlayer?->name ?? '').' '.($entryPlayer?->surname ?? '')) ?: '—',
                'category' => (int) $teamOrder->team?->category?->event_id === (int) $tx->event_id
                    ? ($teamOrder->team?->category?->category?->name ?? '—') : '—',
                'price' => round($grossTx, 2),
            ]]);
        }

        if ($registrationDetails->isEmpty() && $tx->player && ! $tx->custom_int5 && blank($tx->custom_str5)
            && (int) $tx->category_event?->event_id === (int) $tx->event_id) {
            $registrationDetails = collect([[
                'player' => trim($tx->player->name . ' ' . $tx->player->surname),
                'category' => $tx->category_event?->category?->name ?? '—',
                'price' => $grossTx,
            ]]);
        }

        return (object) [
            // ── Canonical normalized fields ───────────────────────────────
            'type'             => $isAdminEntry
                ? 'admin_entry_fee'
                : ($isUnmarkedZeroValue ? 'unreconciled' : 'payment'),
            'subtype'          => $requiresReconciliation ? 'superseded_payfast_receipt' : ($categoryAdjustment ? 'category_adjustment' : ($isAdminEntry
                ? 'admin_entry_fee_liability'
                : ($isUnmarkedZeroValue ? 'unreconciled_zero_value' : strtolower(str_replace(' ', '_', $method))))),
            'amount_gross'     => $grossTx,
            'amount_fee'       => $pfFeeTx,
            'amount_net'       => $netTx,
            'payment_method'   => ($isAdminEntry || $isUnmarkedZeroValue) ? null : $method,
            'refund_status'    => null,
            'withdrawal_status'=> null,
            'status_label'     => $requiresReconciliation ? 'Late payment — reconciliation required' : ($isAdminEntry
                ? 'Admin entry fee liability'
                : ($isUnmarkedZeroValue ? 'Unreconciled zero-value record' : $method)),
            'status_colour'    => ($requiresReconciliation || $isAdminEntry || $isUnmarkedZeroValue) ? 'warning' : 'primary',
            'source_tx_id'     => $tx->id,
            'source_order_id'  => optional($resolvedOrder)->id,
            'source_pf_id'     => $tx->pf_payment_id,
            'user_name'        => $playerName ?: optional($tx->user)->name,
            'event_id'         => $tx->event_id,
            // ── Legacy fields (keep for Blade/view compatibility) ─────────
            'created_at'    => $tx->created_at,
            'player'        => $playerName ?: optional($tx->user)->name,
            'method'        => $requiresReconciliation ? 'PayFast (reconciliation required)' : $method,
            'gross'         => $grossTx,
            'fee'           => $pfFeeTx,
            'capeFee'       => $capeFeeTx,
            'net'           => $netTx,
            'pf_payment_id' => $tx->pf_payment_id,
            'tx_id'         => $tx->id,
            'paid_at'       => ($isAdminEntry || $isUnmarkedZeroValue) ? null : $tx->created_at,
            'order'         => $resolvedOrder,
            'team_order_id' => $teamOrder?->id,
            'entryCount'    => $entryCount,
            'payfastGross'  => $payfastGross,
            'walletUsed'    => $walletUsed,
            'registrationDetails' => $registrationDetails,
        ];
    }

    private function buildWalletOnlyRows(Event $event, float $feePerEntry, bool $summaryOnly = false): Collection
    {
        $walletOnlyOrderIds = RegistrationOrder::query()
            ->join('registration_order_items as wallet_items', 'wallet_items.order_id', '=', 'registration_orders.id')
            ->join('category_events as wallet_categories', 'wallet_categories.id', '=', 'wallet_items.category_event_id')
            ->where('wallet_categories.event_id', $event->id)
            ->where('registration_orders.wallet_reserved', '>', 0)
            ->where(function ($q) {
                $q->whereNull('payfast_amount_due')->orWhere('payfast_amount_due', 0);
            })
            ->distinct()->pluck('registration_orders.id');

        $orders = RegistrationOrder::with(['items.player', 'items.category_event.category'])
            ->whereIn('id', $walletOnlyOrderIds)->get()->keyBy('id');

        return WalletTransaction::with(['wallet.payable'])
            ->whereIn('source_id', $walletOnlyOrderIds)
            ->where('source_type', 'event_registration_wallet_payment')
            ->where('type', 'debit')
            ->get()
            ->map(function ($wt) use ($feePerEntry, $orders) {
                $order      = $orders !== null ? $orders->get($wt->source_id)
                    : RegistrationOrder::with(['items.player', 'items.category_event.category'])->find($wt->source_id);
                $entryCount = max(1, $order?->items?->count() ?? 1);
                $gross      = round((float) $wt->amount, 2);
                $capeFeeTx  = -1 * round($feePerEntry * $entryCount, 2);
                $user       = $wt->wallet?->payable;

                return (object) [
                    // ── Canonical normalized fields ───────────────────────
                    'type'              => 'payment',
                    'subtype'           => 'wallet_payment',
                    'amount_gross'      => $gross,
                    'amount_fee'        => $capeFeeTx,
                    'amount_net'        => round($gross + $capeFeeTx, 2),
                    'payment_method'    => 'Wallet',
                    'refund_status'     => null,
                    'withdrawal_status' => null,
                    'status_label'      => 'Wallet',
                    'status_colour'     => 'info',
                    'source_tx_id'      => null,
                    'source_order_id'   => $order?->id,
                    'source_pf_id'      => null,
                    'user_name'         => $user?->name ?? '—',
                    'event_id'          => null,
                    // ── Legacy fields ─────────────────────────────────────
                    'created_at'    => $wt->created_at,
                    'player'        => $user?->name ?? '—',
                    'method'        => 'Wallet',
                    'gross'         => $gross,
                    'fee'           => 0,
                    'capeFee'       => $capeFeeTx,
                    'net'           => round($gross + $capeFeeTx, 2),
                    'pf_payment_id' => null,
                    'tx_id'         => null,
                    'paid_at'       => $wt->created_at,
                    'order'         => $order,
                    'entryCount'    => $entryCount,
                    'payfastGross'  => 0,
                    'walletUsed'    => $gross,
                    'registrationDetails' => collect($order?->items ?? [])->map(fn ($item) => [
                        'player' => trim(($item->player?->name ?? '') . ' ' . ($item->player?->surname ?? '')) ?: '—',
                        'category' => $item->category_event?->category?->name ?? '—',
                        'price' => (float) ($item->item_price ?? 0),
                    ])->values(),
                ];
            });
    }

    private function buildTeamWalletOnlyRows(Event $event, float $feePerEntry, bool $summaryOnly = false): Collection
    {
        $teamOrderIds = TeamPaymentOrder::where('event_id', $event->id)
            ->where('wallet_reserved', '>', 0)
            ->where('wallet_debited', true)
            ->where('pay_status', 1)
            ->where(function ($q) {
                $q->whereNull('payfast_amount_due')->orWhere('payfast_amount_due', 0);
            })
            ->pluck('id');

        if ($teamOrderIds->isEmpty()) {
            return collect();
        }

        $orders = $summaryOnly ? TeamPaymentOrder::with(['player', 'beneficiary', 'team.category.category'])
            ->whereIn('id', $teamOrderIds)->get()->keyBy('id') : null;

        return WalletTransaction::with('wallet.payable')
            ->whereIn('source_id', $teamOrderIds)
            ->where('source_type', 'team_registration_wallet_payment')
            ->where('type', 'debit')
            ->get()
            ->map(function ($wt) use ($feePerEntry, $orders) {
                $order = $orders !== null ? $orders->get($wt->source_id)
                    : TeamPaymentOrder::with(['player', 'beneficiary', 'team.category.category'])->find($wt->source_id);
                $gross = round((float) $wt->amount, 2);
                $capeFeeTx = -1 * round($feePerEntry, 2);
                $user = $wt->wallet?->payable;
                $playerName = null;

                if ($order && $order->effective_player_id) {
                    $player = $order->beneficiary ?? $order->player;
                    $playerName = $player ? trim($player->name . ' ' . $player->surname) : null;
                }

                return (object) [
                    'type'              => 'payment',
                    'subtype'           => 'wallet_payment_team',
                    'amount_gross'      => $gross,
                    'amount_fee'        => 0,
                    'amount_net'        => round($gross + $capeFeeTx, 2),
                    'payment_method'    => 'Wallet',
                    'refund_status'     => null,
                    'withdrawal_status' => null,
                    'status_label'      => 'Wallet',
                    'status_colour'     => 'info',
                    'source_tx_id'      => null,
                    'source_order_id'   => $order?->id,
                    'source_pf_id'      => null,
                    'user_name'         => $playerName ?: ($user?->name ?? '—'),
                    'event_id'          => $order?->event_id,

                    'created_at'    => $wt->created_at,
                    'player'        => $playerName ?: ($user?->name ?? '—'),
                    'method'        => 'Wallet',
                    'gross'         => $gross,
                    'fee'           => 0,
                    'capeFee'       => $capeFeeTx,
                    'net'           => round($gross + $capeFeeTx, 2),
                    'pf_payment_id' => null,
                    'tx_id'         => null,
                    'paid_at'       => $wt->created_at,
                    'order'         => null,
                    'team_order_id' => $order?->id,
                    'entryCount'    => 1,
                    'payfastGross'  => 0,
                    'walletUsed'    => $gross,
                    'registrationDetails' => collect([[
                        'player' => $playerName ?: '—',
                        'category' => (int) $order?->team?->category?->event_id === (int) $order?->event_id
                            ? ($order?->team?->category?->category?->name ?? 'Team entry') : '—',
                        'price' => $gross,
                    ]]),
                ];
            });
    }
}
