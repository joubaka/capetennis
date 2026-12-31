<?php

namespace App\Domain\Payments\Services;

use App\Domain\Refunds\Services\AdminRegistrationWalletRefundService;
use App\Models\CategoryAdjustment;
use App\Models\CategoryEventRegistration;
use App\Models\Event;
use App\Models\IndividualBeneficiaryCorrection;
use App\Models\RegistrationManualReceipt;
use App\Models\RegistrationOrder;
use App\Models\RegistrationOrderItems;
use App\Models\Transaction;
use App\Models\User;
use App\Models\WalletTransaction;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

/** Read the original item, never a current tariff or an equal share of the basket. */
final class WithdrawalAmountEvidence
{
    public function resolve(Event $event, Collection $entries, bool $lock = false): Collection
    {
        $proofs = collect();
        foreach ($entries->chunk(200) as $chunk) {
            $proofs = $proofs->union($this->batch($event, $chunk, $lock));
        }

        return $proofs;
    }

    private function batch(Event $event, Collection $entries, bool $lock): Collection
    {
        $read = fn ($query) => $query->when($lock, fn ($q) => $q->lockForUpdate())->get();
        $key = fn ($row) => $row->registration_id.':'.$row->category_event_id;
        $pairs = fn ($query) => $query->whereIn('registration_id', $entries->pluck('registration_id'))
            ->whereIn('category_event_id', $entries->pluck('category_event_id'));
        $pivots = $read($pairs(CategoryEventRegistration::withTrashed()))->countBy($key);
        $adjusted = $read(CategoryAdjustment::whereIn('entry_id', $entries->pluck('id')))->groupBy('entry_id');
        $adjustedItems = $lock ? collect() : RegistrationOrderItems::whereIn('id', $adjusted->flatten(1)
            ->whereNotNull('applied_at')->pluck('original_order_item_id')->filter())
            ->with(['order' => fn ($query) => $query->withCount('items')])->get()->keyBy('id');
        $items = $read($pairs(RegistrationOrderItems::query()));
        $groups = $items->groupBy($key);
        $ids = $items->pluck('order_id')->unique();
        $orders = $read(RegistrationOrder::whereIn('id', $ids))->keyBy('id');
        $baskets = $read(RegistrationOrderItems::with('category_event:id,event_id')->whereIn('order_id', $ids))->groupBy('order_id');
        $corrected = $read(IndividualBeneficiaryCorrection::whereIn('order_id', $ids))->keyBy('order_id');
        $manual = $read(RegistrationManualReceipt::whereIn('order_id', $ids))->groupBy('order_id');
        $debits = $read(WalletTransaction::with('wallet')->whereIn('source_id', $ids)
            ->where('source_type', 'event_registration_wallet_payment'))->groupBy('source_id');
        $receipts = $read(Transaction::whereIn('pf_payment_id', $orders->pluck('payfast_pf_payment_id')->filter())
            ->orWhere(fn ($query) => $query->whereIn('custom_int5', $ids)
                ->where(fn ($q) => $q->whereNull('custom_str5')->orWhere('custom_str5', ''))
                ->where('transaction_type', 'Registration')->whereNotNull('pf_payment_id')));
        $byProvider = $receipts->groupBy('pf_payment_id');
        $byOrder = $receipts->filter(fn ($row) => blank($row->custom_str5))->groupBy('custom_int5');
        $hasReceiptRegistration = Schema::hasColumn('transactions_pf', 'registration_id');
        $adminQuery = Transaction::where('transaction_type', 'Registration')->where('item_name', 'Admin Entry');
        if ($hasReceiptRegistration) {
            $admin = $read($pairs($adminQuery))->groupBy($key);
        } else {
            // Legacy receipts have only the event, division, player and recording admin.
            $admin = $read($adminQuery->where('event_id', $event->id)
                ->whereIn('category_event_id', $entries->pluck('category_event_id'))
                ->whereIn('player_id', $entries->flatMap(fn ($entry) => $entry->players->modelKeys())))
                ->groupBy(fn ($row) => $row->player_id.':'.$row->category_event_id);
        }

        $result = collect();
        foreach ($entries as $entry) {
            $pair = $key($entry);
            if ((int) $entry->categoryEvent?->event_id !== (int) $event->id || $entry->players->count() !== 1
                || $pivots->get($pair) !== 1 || ! $entry->user_id || ! $entry->is_paid) {
                continue;
            }
            if ($adjusted->has($entry->id)) {
                $last = $adjusted->get($entry->id)->whereNotNull('applied_at')->sortByDesc('id')->first();
                if (! $lock && $last) {
                    // A move can change both the division and the remaining paid amount.
                    // Reuse the canonical review of the applied adjustment for display only.
                    try {
                        $snapshot = app(AdminRegistrationWalletRefundService::class)->financialSnapshot($event, $entry);
                        $original = $adjustedItems->get($last->original_order_item_id);
                        $result->put($entry->id, [
                            'gross' => $snapshot['gross'],
                            'order_id' => $snapshot['funding_order_id'],
                            'requires_review' => $last->original_order_item_id && $original?->order?->items_count !== 1,
                        ]);
                    } catch (ValidationException) {
                        // Unverified adjustments remain visible for reconciliation without an amount.
                    }
                }
                continue;
            }
            $playerId = (int) $entry->players->first()->id;
            $receiptKey = $hasReceiptRegistration ? $pair : $playerId.':'.$entry->category_event_id;
            if ($entry->isAdminEntry() || $entry->payfast_id === 'Admin') {
                $rows = $admin->get($receiptKey, collect());
                $receipt = $rows->first();
                if (!$hasReceiptRegistration && CategoryEventRegistration::withTrashed()
                    ->where('category_event_id', $entry->category_event_id)->whereKeyNot($entry->id)
                    ->whereHas('registration.players', fn ($q) => $q->where('players.id', $playerId))->exists()) {
                    continue;
                }
                if ($rows->count() === 1 && ! $groups->has($pair) && ! $entry->pf_transaction_id && ! $entry->wallet_transaction_id
                    && ! $receipt->is_test && ! $receipt->archived_at && ! $receipt->custom_int5 && blank($entry->payment_method)
                    && ! $receipt->pf_payment_id && (int) $receipt->event_id === (int) $event->id
                    && (int) $receipt->player_id === $playerId && (int) $receipt->custom_int4 === (int) $entry->user_id
                    && $this->cents($receipt->amount_gross) === 0 && $this->cents($receipt->amount_fee) === 0
                    && $this->cents($receipt->amount_net) === 0) {
                    $result->put($entry->id, ['gross' => 0.0, 'transaction_id' => $receipt->id]);
                }
                continue;
            }

            $matches = $groups->get($pair, collect());
            if ($matches->count() !== 1 || $admin->has($receiptKey)) {
                continue;
            }
            $item = $matches->first();
            $order = $orders->get($item->order_id);
            $basket = $baskets->get($item->order_id, collect());
            if (! $order || $corrected->has($order->id) || $order->status !== 'completed' || ! $order->pay_status
                || (int) $order->user_id !== (int) $entry->user_id || (int) $item->player_id !== $playerId
                || $basket->unique($key)->count() !== $basket->count()
                || ! $basket->every(fn ($row) => $row->registration_id && $row->player_id
                    && (int) $row->user_id === (int) $order->user_id && (int) $row->category_event?->event_id === (int) $event->id
                    && $this->cents($row->item_price) >= 0)) {
                continue;
            }

            $total = $this->cents($order->total_fee);
            $wallet = $this->cents($order->wallet_reserved);
            $provider = $this->cents($order->payfast_amount_due);
            $isManual = in_array($order->payment_method, ['eft', 'manual'], true);
            $method = match (true) {
                $isManual => $order->payment_method,
                $wallet > 0 && $provider > 0 => 'hybrid',
                $wallet > 0 => 'wallet',
                $provider > 0 => 'payfast',
                default => 'free',
            };
            if (($order->payment_method && $order->payment_method !== $method)
                || ($entry->payment_method && $entry->payment_method !== $method)
                || $total !== $basket->sum(fn ($row) => $this->cents($row->item_price)) || $wallet < 0 || $provider < 0
                || $provider + $wallet !== ($isManual ? 0 : $total) || $order->wallet_debited !== ($wallet > 0)
                || $order->payfast_paid !== ($provider > 0) || (bool) $order->wallet_transaction_id !== ($wallet > 0)
                || filled($order->payfast_pf_payment_id) !== ($provider > 0)
                || (string) $entry->pf_transaction_id !== (string) $order->payfast_pf_payment_id
                || (int) $entry->wallet_transaction_id !== (int) $order->wallet_transaction_id
                || $manual->has($order->id) !== $isManual || $debits->has($order->id) !== ($wallet > 0)
                || $byOrder->has($order->id) !== ($provider > 0)) {
                continue;
            }
            if ($isManual) {
                $rows = $manual->get($order->id);
                $payment = $rows->first();
                if ($rows->count() !== 1 || $basket->count() !== 1 || (int) $payment->event_id !== (int) $event->id
                    || $payment->method !== $entry->payment_method || $payment->method !== $order->payment_method
                    || ! $payment->verified_by_user_id || ! $payment->paid_at || $this->cents($payment->amount) !== $total) {
                    continue;
                }
            }
            if ($wallet > 0) {
                $rows = $debits->get($order->id);
                $debit = $rows->first();
                if ($rows->count() !== 1 || (int) $debit->id !== (int) $order->wallet_transaction_id
                    || $debit->type !== 'debit' || $this->cents($debit->amount) !== $wallet
                    || $debit->wallet?->payable_type !== User::class || (int) $debit->wallet->payable_id !== (int) $order->user_id) {
                    continue;
                }
            }

            $proof = [
                'gross' => round((float) $item->item_price, 2),
                'order_id' => $order->id,
                'requires_review' => $basket->count() > 1,
            ];
            if ($provider > 0) {
                $rows = $byProvider->get($order->payfast_pf_payment_id, collect());
                $receipt = $rows->first();
                if ($rows->count() !== 1 || $byOrder->get($order->id)->count() !== 1 || $receipt->is_test || $receipt->archived_at
                    || $receipt->transaction_type !== 'Registration' || filled($receipt->custom_str5)
                    || ($receipt->payment_status && $receipt->payment_status !== 'COMPLETE')
                    || ($receipt->custom_int1 !== null && (int) $receipt->custom_int1 !== (int) $receipt->category_event_id)
                    || ($receipt->custom_int2 !== null && (int) $receipt->custom_int2 !== (int) $receipt->player_id)
                    || ($receipt->custom_int3 !== null && (int) $receipt->custom_int3 !== (int) $event->id)
                    || (int) $receipt->custom_int5 !== (int) $order->id || (int) $receipt->custom_int4 !== (int) $order->user_id
                    || (int) $receipt->event_id !== (int) $event->id || $this->cents($receipt->amount_gross) !== $provider
                    || ! $basket->contains(fn ($row) => (int) $row->category_event_id === (int) $receipt->category_event_id
                        && (int) $row->player_id === (int) $receipt->player_id
                        && (! $hasReceiptRegistration || ! $receipt->registration_id || (int) $receipt->registration_id === (int) $row->registration_id))) {
                    continue;
                }
                $proof += ['transaction_id' => $receipt->id, 'pf_payment_id' => $receipt->pf_payment_id, 'paid_at' => $receipt->created_at];
            }
            $result->put($entry->id, $proof);
        }

        return $result;
    }

    private function cents(mixed $amount): int
    {
        return is_numeric($amount) ? (int) round((float) $amount * 100) : -1;
    }
}
