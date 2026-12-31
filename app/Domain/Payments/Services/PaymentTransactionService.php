<?php

namespace App\Domain\Payments\Services;

use App\Models\CategoryEvent;
use App\Models\CategoryEventRegistration;
use App\Models\Player;
use App\Models\Transaction;
use App\Support\FinanceMutationScope;
use Illuminate\Support\Facades\DB;

class PaymentTransactionService
{
    /** One independently attested provider receipt for an entire ordinary original basket. */
    public function recordAttestedOrdinaryRegistrationReceipt(\App\Models\RegistrationOrder $order, array $evidence, \Carbon\CarbonInterface $paidAt): Transaction
    {
        abort_unless(DB::transactionLevel() > 0 && FinanceMutationScope::allows('individual_payfast_reconciliation')
            && $order->status === 'completed' && $order->pay_status && $order->payfast_paid
            && (string) $order->payfast_pf_payment_id === (string) $evidence['provider_id'], 403);
        abort_if(Transaction::where('pf_payment_id', $evidence['provider_id'])->lockForUpdate()->exists(), 422);
        $anchors = $order->items->filter(fn ($item) => (int) $item->category_event_id === (int) $evidence['category_event_id']
            && (int) $item->player_id === (int) $evidence['player_id']);
        abort_unless($anchors->count() === 1, 422);
        $anchor = $anchors->sole();
        $receipt = $this->record(['pf_payment_id' => $evidence['provider_id'], 'amount_gross' => $evidence['gross'],
            'custom_int1' => $anchor->category_event_id, 'custom_int2' => $anchor->player_id,
            'custom_int3' => $anchor->category_event->event_id, 'custom_int4' => $order->user_id, 'custom_int5' => $order->id,
            'item_name' => $anchor->category_event->event->name, 'cape_tennis_fee' => $evidence['cape_tennis_fee_snapshot']], null);
        return FinanceMutationScope::run('payment_transaction_write', function () use ($receipt, $evidence, $paidAt): Transaction {
            $receipt->amount_fee = $evidence['fee'];
            $receipt->amount_net = $evidence['net'];
            $receipt->is_test = false;
            $receipt->created_at = $paidAt;
            $receipt->save();
            return $receipt;
        });
    }

    /** Classify an existing verified late receipt without rewriting provider receipt history. */
    public function classifyReconciledIndividualReceipt(Transaction $receipt, \App\Models\RegistrationOrder $order): void
    {
        abort_unless(DB::transactionLevel() > 0 && FinanceMutationScope::allows('individual_payfast_reconciliation')
            && $order->pay_status && $order->payfast_paid && $order->status === 'completed'
            && blank($receipt->custom_str5) && (int) $receipt->custom_int5 === (int) $order->id
            && (int) $receipt->custom_int4 === (int) $order->user_id
            && (string) $receipt->pf_payment_id === (string) $order->payfast_pf_payment_id, 403);
        FinanceMutationScope::run('payment_transaction_write', function () use ($receipt, $order): void {
            $receipt->cape_tennis_fee = round((float) $order->items->sole()->category_event->event->cape_tennis_fee, 2);
            $receipt->save();
        });
    }

    /** Dashboard-attested settlement: distinct from an automatically signed ITN. */
    public function recordAttestedRegistrationReceipt(\App\Models\RegistrationOrder $order, array $evidence, \Carbon\CarbonInterface $paidAt): Transaction
    {
        abort_unless(DB::transactionLevel() > 0 && FinanceMutationScope::allows('individual_payfast_reconciliation'), 403);
        abort_if(Transaction::where('pf_payment_id', $evidence['provider_id'])->lockForUpdate()->exists(), 422);
        $item = $order->items->sole();
        $receipt = $this->record(['pf_payment_id' => $evidence['provider_id'], 'amount_gross' => $evidence['gross'],
            'custom_int1' => $item->category_event_id, 'custom_int2' => $item->player_id,
            'custom_int3' => $item->category_event->event_id, 'custom_int4' => $order->user_id, 'custom_int5' => $order->id,
            'item_name' => $item->category_event->event->name,
            'cape_tennis_fee' => $evidence['cape_tennis_fee_snapshot']], null);
        return FinanceMutationScope::run('payment_transaction_write', function () use ($receipt, $item, $evidence, $paidAt) {
            $receipt->amount_fee = $evidence['fee'];
            $receipt->amount_net = $evidence['net'];
            $receipt->is_test = false;
            $receipt->created_at = $paidAt;
            $receipt->save();
            return $receipt;
        });
    }

    public const WITHDRAWAL_BEFORE_DEADLINE_CONTEXT = 'withdrawel_before_deadline';

    public function classifyReconciledTeamReceipt(Transaction $receipt, \App\Models\TeamPaymentOrder $order): void
    {
        abort_unless(FinanceMutationScope::allows('late_team_reconciliation') && DB::transactionLevel() > 0
            && $order->pay_status && $order->payfast_paid && $receipt->custom_str5 === 'TeamOrder'
            && (int) $receipt->custom_int5 === (int) $order->id, 403);
        FinanceMutationScope::run('payment_transaction_write', function () use ($receipt, $order): void {
            $receipt->cape_tennis_fee = round((float) $order->event->cape_tennis_fee, 2);
            $receipt->save();
        });
    }

    public function record(array $data, mixed $order): ?Transaction
    {
        return FinanceMutationScope::run('payment_transaction_write', function () use ($data, $order) {
            return DB::transaction(function () use ($data, $order) {
                if ($order === 'admin') {
                    return $this->recordAdminTransaction($data);
                }

                if ($order === self::WITHDRAWAL_BEFORE_DEADLINE_CONTEXT) {
                    return $this->recordWithdrawalTransaction($data);
                }

                return $this->recordPayfastTransaction($data);
            });
        });
    }

    protected function recordAdminTransaction(array $data): ?Transaction
    {
        $categoryEvent = CategoryEvent::with('event', 'category')->find($data['categoryEvent'] ?? null);
        if (!$categoryEvent) {
            return null;
        }

        $transaction = new Transaction();
        $transaction->transaction_type = 'Registration';
        $transaction->amount_gross = 0;
        $transaction->amount_net = 0;
        $transaction->amount_fee = 0;
        $transaction->event_id = $categoryEvent->event->id;
        $transaction->item_name = $categoryEvent->event->name;
        $transaction->category_event_id = $categoryEvent->id;
        $transaction->player_id = $data['player_id'] ?? null;
        $transaction->custom_str1 = $categoryEvent->category?->name ?? 'Admin Remove';

        if (!empty($data['player_id'])) {
            $player = Player::find($data['player_id']);
            if ($player) {
                $transaction->custom_int2 = $player->id;
                $transaction->custom_str2 = trim($player->name . ' ' . $player->surname);
            }
        }

        $transaction->custom_int3 = $categoryEvent->event->id;
        $transaction->custom_str3 = $categoryEvent->event->name;

        if (auth()->check()) {
            $transaction->custom_int4 = auth()->id();
            $transaction->custom_str4 = auth()->user()->name;
        }

        $transaction->save();

        return $transaction;
    }

    protected function recordWithdrawalTransaction(array $data): ?Transaction
    {
        $registration = CategoryEventRegistration::with('categoryEvent.event', 'categoryEvent.category', 'players')
            ->lockForUpdate()->findOrFail($data['categoryEventRegistration'] ?? null);
        $event = $registration->categoryEvent->event;
        $actor = auth()->user();
        abort_unless($actor?->hasAnyRole(['admin', 'super-user']) && $actor->can('event.settings.manage', $event), 403);
        abort_unless($registration->status === 'active' && ! $registration->withdrawn_at
            && in_array((string) $registration->refund_status, CategoryEventRegistration::NO_REFUND_STATUSES, true)
            && ! $registration->refunded_at && ! $registration->refund_waived_at && blank($registration->refund_method)
            && (float) $registration->refund_gross === 0.0 && (float) $registration->refund_net === 0.0
            && (float) $registration->refund_fee === 0.0, 409, 'This entry is not available for withdrawal.');
        $proof = app(WithdrawalAmountEvidence::class)->resolve($event, collect([$registration]), lock: true)->get($registration->id);
        abort_unless($proof, 422, 'Review the original payment before recording this withdrawal.');
        $player = $registration->players->sole();
        $hasReceiptRegistration = \Illuminate\Support\Facades\Schema::hasColumn('transactions_pf', 'registration_id');
        abort_if(Transaction::where('transaction_type', 'Withdrawal')->where('event_id', $event->id)
            ->where('category_event_id', $registration->category_event_id)
            ->when($hasReceiptRegistration, fn ($q) => $q->where('registration_id', $registration->registration_id),
                fn ($q) => $q->where('player_id', $player->id))
            ->lockForUpdate()->exists(), 409, 'Withdrawal already recorded.');

        // Informational only. The original receipt stays intact and only a separate
        // refund execution can move funds, reverse a fee or change the ledger net.
        $transaction = new Transaction();
        $transaction->transaction_type = 'Withdrawal';
        if ($hasReceiptRegistration) {
            $transaction->registration_id = $registration->registration_id;
        }
        $transaction->category_event_id = $registration->category_event_id;
        $transaction->event_id = $event->id;
        $transaction->item_name = $event->name;
        $transaction->custom_int1 = $registration->category_event_id;
        $transaction->custom_str1 = $registration->categoryEvent->category?->name;
        $transaction->amount_gross = -$proof['gross'];
        $transaction->amount_fee = 0;
        $transaction->amount_net = 0;
        $transaction->cape_tennis_fee = 0;
        $transaction->custom_int2 = $player->id;
        $transaction->custom_str2 = trim($player->name . ' ' . $player->surname);
        $transaction->player_id = $player->id;
        $transaction->custom_int3 = $registration->categoryEvent->event->id;
        $transaction->custom_str3 = $registration->categoryEvent->event->name;

        if (auth()->check()) {
            $transaction->custom_int4 = auth()->id();
            $transaction->custom_str4 = auth()->user()->name;
        }

        $transaction->save();

        return $transaction;
    }

    protected function recordPayfastTransaction(array $data): Transaction
    {
        $transaction = new Transaction();

        if (!empty($data['pf_payment_id'])) {
            $transaction = Transaction::query()
                ->where('pf_payment_id', $data['pf_payment_id'])
                ->lockForUpdate()
                ->first() ?? new Transaction();
            if ($transaction->exists) {
                foreach (['custom_str5', 'custom_int5', 'custom_int4', 'custom_int3', 'custom_int2'] as $field) {
                    if ((string) $transaction->{$field} !== (string) ($data[$field] ?? '')) {
                        throw new \RuntimeException('PayFast receipt already belongs to another payment.');
                    }
                }
                if (round((float) $transaction->amount_gross, 2) !== round((float) ($data['amount_gross'] ?? 0), 2)) {
                    throw new \RuntimeException('A recorded PayFast receipt cannot change its amount.');
                }

                return $transaction;
            }
        }

        $transaction->transaction_type = ($data['custom_str5'] ?? '') === 'PlayerPlus'
            ? 'Player Plus' : ($transaction->transaction_type ?: 'Registration');
        $this->assignIfPresent($transaction, 'amount_gross', $data, 'amount_gross');

        $gross = (float) ($data['amount_gross'] ?? 0);
        $paymentMethod = $data['payment_method'] ?? null;
        $configuredFee = \App\Models\SiteSetting::calculatePayfastFee($gross, $paymentMethod);

        if ($gross > 0) {
            $transaction->amount_fee = $configuredFee;
            $transaction->amount_net = round($gross - $configuredFee, 2);
        }

        // Preserve the event-level Cape Tennis fee on the receipt when the
        // caller has resolved it. The ledger still derives this for display.
        if (array_key_exists('cape_tennis_fee', $data)) {
            $transaction->cape_tennis_fee = $data['cape_tennis_fee'];
        }

        $this->assignIfPresent($transaction, 'event_id', $data, 'custom_int3');
        $this->assignIfPresent($transaction, 'category_event_id', $data, 'custom_int1');
        $this->assignIfPresent($transaction, 'player_id', $data, 'custom_int2');

        foreach (['1', '2', '3', '4', '5'] as $i) {
            $intKey = "custom_int{$i}";
            $strKey = "custom_str{$i}";

            if (array_key_exists($intKey, $data) && $data[$intKey] !== null && $data[$intKey] !== '') {
                $transaction->{$intKey} = $data[$intKey];
            }

            if (array_key_exists($strKey, $data) && $data[$strKey] !== null && $data[$strKey] !== '') {
                $transaction->{$strKey} = $data[$strKey];
            }
        }

        if (!empty($data['pf_payment_id'])) {
            $transaction->pf_payment_id = $data['pf_payment_id'];
        }

        $this->assignIfPresent($transaction, 'item_name', $data, 'item_name');
        $this->assignIfPresent($transaction, 'email_address', $data, 'email_address');
        $transaction->save();

        return $transaction;
    }

    protected function assignIfPresent(Transaction $transaction, string $attribute, array $data, string $key): void
    {
        if (array_key_exists($key, $data) && $data[$key] !== null && $data[$key] !== '') {
            $transaction->{$attribute} = $data[$key];
        }
    }
}
