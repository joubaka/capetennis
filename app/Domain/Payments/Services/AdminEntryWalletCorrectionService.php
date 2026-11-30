<?php

namespace App\Domain\Payments\Services;

use App\Domain\Entries\Services\EntryService;
use App\Domain\Finance\Services\FinancialLedgerService;
use App\Models\{CategoryAdjustment, CategoryEvent, CategoryEventRegistration, ClothingOrder, Event, PlayerPlusOrder, Registration, RegistrationOrder, RegistrationOrderItems, TeamPaymentOrder, Transaction, User, Wallet};
use App\Support\FinanceMutationScope;
use Illuminate\Support\Facades\{Crypt, DB, Schema, Validator};
use Illuminate\Validation\ValidationException;
use Spatie\Activitylog\Models\Activity;

/** Explicitly reviewed payment for an existing ordinary zero-money administrative entry. */
class AdminEntryWalletCorrectionService
{
    private const AUDIT = 'Administrative entry paid from reviewed payer wallet';

    public function run(User $actor, array $ids, string $reason, bool $noPrivateFunds, ?string $confirmation = null): array
    {
        abort_unless($actor->fresh()->hasRole('super-user'), 403);
        $data = Validator::make($ids + ['reason' => trim($reason)], [
            'event_id' => 'required|integer|min:1', 'entry_id' => 'required|integer|min:1',
            'player_id' => 'required|integer|min:1', 'payer_id' => 'required|integer|min:1',
            'receipt_id' => 'required|integer|min:1', 'reason' => 'required|string|min:15|max:1000',
        ])->validate();
        $ids = array_map('intval', array_intersect_key($data, array_flip(['event_id', 'entry_id', 'player_id', 'payer_id', 'receipt_id'])));
        $this->ensure($noPrivateFunds, 'Confirm that no private funds were collected for this entry.');
        $approved = null;
        if ($confirmation !== null) {
            try { $approved = json_decode(Crypt::decryptString($confirmation), true, flags: JSON_THROW_ON_ERROR); }
            catch (\Throwable) { $this->ensure(false, 'Invalid correction confirmation.'); }
            $this->ensure(($approved['actor_id'] ?? null) === $actor->id && ($approved['ids'] ?? null) === $ids
                && ($approved['reason'] ?? null) === $data['reason'] && ($approved['expires'] ?? 0) >= now()->timestamp,
                'Confirmation expired or belongs to a different correction.');
        }

        return DB::transaction(function () use ($actor, $ids, $data, $approved) {
            $event = Event::with('eventTypeModel')->lockForUpdate()->findOrFail($ids['event_id']);
            $entry = CategoryEventRegistration::withTrashed()->lockForUpdate()->findOrFail($ids['entry_id']);
            $category = CategoryEvent::lockForUpdate()->findOrFail($entry->category_event_id);
            $registration = Registration::lockForUpdate()->findOrFail($entry->registration_id);
            $receipt = Transaction::lockForUpdate()->findOrFail($ids['receipt_id']);
            $payer = User::lockForUpdate()->findOrFail($ids['payer_id']);
            $wallet = $payer->wallet()->lockForUpdate()->firstOrFail();
            abort_unless((int) $category->event_id === $ids['event_id'] && (int) $receipt->event_id === $ids['event_id']
                && (int) $receipt->category_event_id === (int) $category->id && (int) $receipt->player_id === $ids['player_id']
                && $registration->players()->count() === 1 && $registration->players()->whereKey($ids['player_id'])->exists(), 404);
            $prior = Activity::where('subject_type', $entry->getMorphClass())->where('subject_id', $entry->id)
                ->where('description', self::AUDIT)->lockForUpdate()->first();
            if ($prior) {
                $this->ensure($approved && $prior->properties->get('ids') === $ids
                    && (int) $prior->causer_id === (int) $actor->id && $prior->properties->get('reason') === $data['reason']
                    && $prior->properties->get('fingerprint') === $approved['fingerprint'], 'This entry already has a wallet correction; review its existing payment.');
                $order = RegistrationOrder::with('items', 'walletTransaction')->findOrFail($prior->properties->get('order_id'));
                $this->ensure($prior->properties->get('post_fingerprint') === $this->postFingerprint($entry, $receipt, $order),
                    'The corrected payment changed; review required.');
                return ['preview' => false, 'already_applied' => true, 'order_id' => $order->id];
            }
            $this->ensure($event->isIndividual() && !$event->isCamp() && !$event->isMasters() && !$event->isInterprovincialTrials()
                && !$category->isCancelled() && !$category->isLocked(), 'Only an ordinary unlocked individual division supports this correction.');
            $this->ensure(!$entry->trashed() && $entry->status === 'active' && (int) $entry->payment_status_id === 1
                && in_array($entry->admin_payment_status, ['paid', 'unpaid'], true) && !$entry->payment_method
                && !$entry->pf_transaction_id && !$entry->wallet_transaction_id && !$entry->withdrawn_at && !$entry->refunded_at
                && !$entry->refund_method && in_array($entry->refund_status, [null, ...CategoryEventRegistration::NO_REFUND_STATUSES], true)
                && (float) $entry->refund_gross === 0.0 && !$registration->competition_replacement,
                'Entry has payment, refund, withdrawal or replacement evidence.');
            $this->ensure($receipt->item_name === 'Admin Entry' && $receipt->transaction_type === 'Registration'
                && !$receipt->archived_at && !$receipt->pf_payment_id && !$receipt->custom_int5 && !$receipt->custom_str5
                && !$receipt->payment_status && !$receipt->is_test && (float) $receipt->amount_gross === 0.0
                && (float) $receipt->amount_net === 0.0 && (float) $receipt->amount_fee === 0.0
                && (int) $receipt->custom_int4 === (int) $entry->user_id,
                'The exact unused zero-money administrative receipt is required.');
            $receiptQuery = Transaction::where('event_id', $event->id)->where('category_event_id', $category->id)->where('player_id', $ids['player_id']);
            $this->ensure($receiptQuery->count() === 1, 'Other receipt history requires separate review.');
            if (Schema::hasColumn('transactions_pf', 'registration_id')) {
                $this->ensure((int) $receipt->registration_id === (int) $registration->id, 'Receipt registration does not match.');
            }
            $this->ensure(!RegistrationOrderItems::where('registration_id', $registration->id)->exists(), 'Existing checkout history prevents this correction.');
            $this->ensure(CategoryEventRegistration::withTrashed()->where('registration_id', $registration->id)->count() === 1,
                'The registration has other entry history requiring review.');
            $this->ensure(!CategoryEventRegistration::where('category_event_id', $category->id)->whereKeyNot($entry->id)
                ->whereHas('registration.players', fn ($query) => $query->where('players.id', $ids['player_id']))->lockForUpdate()->exists(),
                'Another entry already exists for this player and division.');
            foreach (['refund_fee', 'refund_net'] as $field) $this->ensure((float) $entry->$field === 0.0, 'Refund amounts require separate review.');
            foreach (['refund_waived_at', 'refund_waived_by', 'refund_waiver_reason', 'refund_account_name', 'refund_bank_name',
                'refund_account_number', 'refund_branch_code', 'refund_account_type'] as $field) {
                $this->ensure(blank($entry->$field), 'Refund evidence requires separate review.');
            }
            $this->ensure(!DB::table('wallet_transactions')->whereIn('source_type', ['admin_full_refund', 'admin_refund', 'event_registration_refund'])
                ->where('source_id', $entry->id)->lockForUpdate()->exists(), 'Wallet refund history requires separate review.');
            $this->assertNoDependencies($event, $entry);
            foreach ([TeamPaymentOrder::class, RegistrationOrder::class, ClothingOrder::class, CategoryAdjustment::class, PlayerPlusOrder::class] as $model) {
                $this->ensure(!$model::where('user_id', $payer->id)->where('wallet_reserved', '>', 0)
                    ->where(fn ($query) => $query->where('wallet_debited', false)->orWhereNull('wallet_debited'))->lockForUpdate()->exists(),
                    'The payer has unresolved wallet reservations. Resolve them first.');
            }
            $amount = $category->effectiveEntryFee();
            $balance = round($wallet->balance, 2);
            $this->ensure(is_finite($amount) && $amount > 0 && $balance >= $amount, 'Insufficient wallet funds for the current division fee.');
            $before = ['ids' => $ids, 'entry' => $entry->getAttributes(), 'receipt' => $receipt->getAttributes(),
                'category' => $category->getAttributes(), 'event' => $event->getAttributes(), 'registration' => $registration->getAttributes(),
                'wallet_id' => $wallet->id, 'balance' => $balance, 'wallet_count' => $wallet->transactions()->count(),
                'wallet_last_id' => $wallet->transactions()->max('id'), 'fee' => $amount, 'cape_tennis_fee' => $category->registrationCapeTennisFee()];
            $fingerprint = hash('sha256', json_encode($before, JSON_THROW_ON_ERROR));
            if (!$approved) {
                return ['preview' => true, 'ids' => $ids, 'amount' => $amount, 'wallet_before' => $balance, 'wallet_after' => round($balance - $amount, 2),
                    'cape_tennis_fee' => $category->registrationCapeTennisFee(), 'old_fee_liability_to_archive' => (float) $receipt->cape_tennis_fee,
                    'confirmation' => Crypt::encryptString(json_encode(['actor_id' => $actor->id, 'ids' => $ids, 'reason' => $data['reason'],
                        'fingerprint' => $fingerprint, 'expires' => now()->addMinutes(15)->timestamp], JSON_THROW_ON_ERROR))];
            }
            $this->ensure(hash_equals($fingerprint, $approved['fingerprint']), 'Reviewed state changed. Preview again.');
            return FinanceMutationScope::run('admin_entry_wallet_correction', function () use ($actor, $ids, $data, $event, $entry, $receipt, $payer, $category, $registration, $amount, $before, $fingerprint, $wallet) {
                $order = RegistrationOrder::create(['user_id' => $payer->id, 'total_fee' => $amount, 'status' => 'pending',
                    'wallet_reserved' => 0, 'payfast_amount_due' => $amount, 'pay_status' => false, 'wallet_debited' => false, 'payfast_paid' => false]);
                RegistrationOrderItems::forceCreate(['order_id' => $order->id, 'user_id' => $payer->id, 'player_id' => $ids['player_id'],
                    'registration_id' => $registration->id, 'category_event_id' => $category->id, 'item_price' => $amount]);
                $payments = app(RegistrationPaymentService::class);
                $payments->reservePayment($order, $amount, 0);
                $order = $payments->finalizeWalletPayment($order->fresh(), ['suppress_registration_confirmation' => true,
                    'wallet_meta' => ['order_id' => $order->id, 'entry_id' => $entry->id, 'actor_id' => $actor->id, 'reason' => $data['reason']]]);
                app(EntryService::class)->finishAdminWalletCorrection($entry->fresh(), $actor);
                app(FinancialLedgerService::class)->archiveErroneousPrivateAdminReceipt($event, $receipt, now()->format('Y-m-d H:i:s'));
                activity('registration-payment')->performedOn($entry)->causedBy($actor)->withProperties([
                    'ids' => $ids, 'reason' => $data['reason'], 'fingerprint' => $fingerprint, 'before' => $before,
                    'order_id' => $order->id, 'wallet_transaction_id' => $order->wallet_transaction_id, 'amount' => $amount,
                    'after' => $entry->fresh()->getAttributes(), 'no_private_funds_collected' => true,
                    'post_fingerprint' => $this->postFingerprint($entry->fresh(), $receipt->fresh(), $order->fresh('items', 'walletTransaction')),
                ])->log(self::AUDIT);
                return ['preview' => false, 'already_applied' => false, 'order_id' => $order->id,
                    'wallet_transaction_id' => $order->wallet_transaction_id, 'amount' => $amount, 'wallet_after' => round($wallet->fresh()->balance, 2)];
            });
        }, 3);
    }

    private function assertNoDependencies(Event $event, CategoryEventRegistration $entry): void
    {
        $reg = $entry->registration_id;
        foreach (['draw_registrations' => ['registration_id' => $reg], 'draw_group_registrations' => ['registration_id' => $reg],
            'registration_sub_draws' => ['registration_id' => $reg],
            'fixtures' => ['registration1_id' => $reg, 'registration2_id' => $reg, 'winner_registration' => $reg, 'loser_registration' => $reg],
            'fixture_results' => ['winner_registration' => $reg, 'loser_registration' => $reg], 'positions' => ['registration_id' => $reg],
            'category_results' => ['registration_id' => $reg], 'withdrawals' => ['registration_id' => $reg],
            'category_adjustments' => ['entry_id' => $entry->id], 'individual_beneficiary_corrections' => ['entry_id' => $entry->id],
            'individual_provider_refund_attempts' => ['entry_id' => $entry->id],
            'masters_invitations' => ['registration_id' => $reg], 'interprovincial_trial_invitations' => ['registration_id' => $reg],
            'event_payouts' => ['event_id' => $event->id]] as $table => $columns) {
            if (!Schema::hasTable($table)) continue;
            foreach ($columns as $column => $value) {
                if (Schema::hasColumn($table, $column)) $this->ensure(!DB::table($table)->where($column, $value)->lockForUpdate()->exists(),
                    'Competition, adjustment, refund, invitation or payout history requires separate review.');
            }
        }
    }

    private function ensure(bool $condition, string $message): void
    {
        if (!$condition) throw ValidationException::withMessages(['correction' => $message]);
    }

    private function postFingerprint(CategoryEventRegistration $entry, Transaction $receipt, RegistrationOrder $order): string
    {
        return hash('sha256', json_encode(['entry' => $entry->getAttributes(), 'receipt' => $receipt->getAttributes(),
            'order' => $order->getAttributes(), 'items' => $order->items->map->getAttributes()->all(),
            'debit' => $order->walletTransaction?->getAttributes()], JSON_THROW_ON_ERROR));
    }
}
