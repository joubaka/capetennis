<?php

namespace App\Domain\Payments\Services;

use App\Models\CategoryEventRegistration;
use App\Models\Registration;
use App\Models\RegistrationOrder;
use App\Models\RegistrationOrderItems;
use App\Models\Transaction;
use App\Models\User;
use App\Models\WalletTransaction;
use App\Support\FinanceMutationScope;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class RegistrationPaymentService
{
    public function completeReconciledExpiredPayment(RegistrationOrder $order, User $actor, float $amount, string $providerId): RegistrationOrder
    {
        abort_unless($actor->fresh()->hasRole('super-user') && DB::transactionLevel() > 0
            && FinanceMutationScope::allows('individual_payfast_reconciliation'), 403);
        abort_unless($order->status === 'cancelled' && ! $order->pay_status && ! $order->payfast_paid
            && ! $order->wallet_debited && (float) $order->wallet_reserved === 0.0
            && ! $order->wallet_transaction_id && ! $order->payfast_pf_payment_id, 422);
        FinanceMutationScope::run('payment_state_write', fn () => $order->forceFill(['status' => 'pending', 'payfast_amount_due' => $amount])->save());
        return $this->finalizePayfastPayment($order, $amount, ['pf_payment_id' => $providerId,
            'payment_method' => 'payfast', 'suppress_registration_confirmation' => true]);
    }

    public function __construct(
        private PaymentOrchestrator $paymentOrchestrator
    ) {
    }

    public function reservePayment(RegistrationOrder $order, float $walletApplied, float $remainingAmount): RegistrationOrder
    {
        app(UnpaidCheckoutExpiryService::class)->assertAvailable($order);
        /** @var RegistrationOrder $reserved */
        $reserved = DB::transaction(function () use ($order, $walletApplied, $remainingAmount): RegistrationOrder {
            $locked = RegistrationOrder::query()->lockForUpdate()->findOrFail($order->id);
            app(UnpaidCheckoutExpiryService::class)->assertAvailable($locked);
            if ($locked->payfast_handed_off_at) {
                throw ValidationException::withMessages([
                    'payment' => 'This checkout has already been sent to PayFast and cannot be changed while payment is resolving.',
                ]);
            }

            return $this->paymentOrchestrator->initiatePayment($locked, $walletApplied, $remainingAmount);
        });

        return $reserved;
    }

    public function cancelPayment(RegistrationOrder $order): RegistrationOrder
    {
        /** @var RegistrationOrder $cancelled */
        $cancelled = DB::transaction(function () use ($order): RegistrationOrder {
            $locked = RegistrationOrder::query()->lockForUpdate()->findOrFail($order->id);
            if ($locked->payfast_handed_off_at) {
                throw ValidationException::withMessages([
                    'payment' => 'This checkout has already been sent to PayFast and cannot be cancelled while payment is resolving.',
                ]);
            }

            return $this->paymentOrchestrator->cancelPayment($locked);
        });

        return $cancelled;
    }

    /** Close the payer's complete unpaid checkout, including its participation draft. */
    public function cancelCheckout(RegistrationOrder $order, User $payer, ?User $actor = null): RegistrationOrder
    {
        $actor ??= $payer;
        return DB::transaction(function () use ($order, $payer, $actor): RegistrationOrder {
            $locked = RegistrationOrder::with('items')->lockForUpdate()->findOrFail($order->id);
            abort_unless((int) $locked->user_id === (int) $payer->id, 403);
            abort_unless((int) $actor->id === (int) $payer->id || $actor->fresh()?->hasRole('super-user'), 403);
            if ($locked->payfast_handed_off_at) {
                throw ValidationException::withMessages(['payment' => 'This checkout has already been sent to PayFast and cannot be cancelled while payment is resolving.']);
            }
            if (!in_array($locked->status, [null, 'pending', 'cancelled'], true)
                || $this->hasSettlementEvidence($locked, false)
                || \App\Models\RegistrationManualReceipt::where('order_id', $locked->id)->exists()
                || \App\Models\TrialPaymentProof::where('order_id', $locked->id)->whereIn('status', ['pending', 'verified'])->exists()
                || $locked->paymentRecovery()->exists()) {
                throw ValidationException::withMessages(['payment' => 'This checkout has payment or lifecycle evidence and needs review before cancellation.']);
            }
            $total = (int) round((float) $locked->total_fee * 100);
            if ($locked->items->isEmpty() || $total <= 0
                || (int) round((float) $locked->items->sum('item_price') * 100) !== $total
                || !is_finite((float) $locked->wallet_reserved) || !is_finite((float) $locked->payfast_amount_due)
                || (float) $locked->wallet_reserved < 0 || (float) $locked->payfast_amount_due < 0
                || ($locked->status !== 'cancelled' && (int) round(((float) $locked->wallet_reserved + (float) $locked->payfast_amount_due) * 100) !== $total)
                || $locked->items->contains(fn ($item) => !is_numeric($item->item_price) || !is_finite((float) $item->item_price) || (float) $item->item_price < 0)
                || $locked->items->map(fn ($item) => $item->category_event_id.':'.$item->registration_id)->unique()->count() !== $locked->items->count()) {
                throw ValidationException::withMessages(['payment' => 'This checkout contains inconsistent items or amounts and needs review.']);
            }
            $eventIds = [];
            $hasEntry = false;
            foreach ($locked->items as $item) {
                $category = \App\Models\CategoryEvent::lockForUpdate()->find($item->category_event_id);
                $registration = Registration::lockForUpdate()->find($item->registration_id);
                $entries = CategoryEventRegistration::where('registration_id', $item->registration_id)
                    ->where('category_event_id', $item->category_event_id)->lockForUpdate()->get();
                if (!$category || !$registration || (int) $item->user_id !== (int) $locked->user_id
                    || $registration->players()->count() !== 1 || !$registration->players()->where('players.id', $item->player_id)->exists()
                    || $entries->count() > 1 || $entries->contains(fn ($entry) => (int) $entry->user_id !== (int) $locked->user_id)
                    || RegistrationOrderItems::where('registration_id', $item->registration_id)->where('category_event_id', $item->category_event_id)
                        ->where('order_id', '!=', $locked->id)->exists()
                    || $registration->draws()->exists()
                    || $this->hasFixtureParticipation((int) $registration->id)) {
                    throw ValidationException::withMessages(['payment' => 'This checkout has inconsistent ownership or participation and needs review.']);
                }
                $hasEntry = $hasEntry || $entries->isNotEmpty();
                $eventIds[] = (int) $category->event_id;
            }
            if (count(array_unique($eventIds)) !== 1) {
                throw ValidationException::withMessages(['payment' => 'A checkout spanning multiple events needs review.']);
            }
            // Repeated cancellation is harmless, but is not a historical orphan repair.
            if ($locked->status === 'cancelled') {
                if ($hasEntry || (float) $locked->wallet_reserved !== 0.0 || (float) $locked->payfast_amount_due !== 0.0) {
                    throw ValidationException::withMessages(['payment' => 'This cancelled checkout has remaining records that need review.']);
                }
                return $locked;
            }
            $invitationCount = 0;
            foreach ([\App\Models\MastersInvitation::class, \App\Models\InterprovincialTrialInvitation::class] as $model) {
                foreach ($model::where('order_id', $locked->id)->lockForUpdate()->get() as $invitation) {
                    $invitationCount++;
                    $matched = $locked->items->contains(fn ($item) => (int) $item->registration_id === (int) $invitation->registration_id
                        && (int) $item->category_event_id === (int) $invitation->category_event_id && (int) $item->player_id === (int) $invitation->player_id);
                    if ($invitationCount > 1 || !$matched || (int) $invitation->event_id !== $eventIds[0]
                        || (int) $invitation->batch?->event_id !== $eventIds[0]
                        || $invitation->paid_at || $invitation->withdrawn_at || $invitation->status !== 'accepted_pending_payment') {
                        throw ValidationException::withMessages(['payment' => 'This checkout invitation needs review.']);
                    }
                }
            }
            $cancelled = $this->cancelPayment($locked);
            app(\App\Services\Masters\MastersInvitationService::class)->resetCancelledPayment($cancelled, $actor);
            app(\App\Services\InterprovincialTrials\InvitationService::class)->resetCancelledPayment($cancelled, $payer);
            app(\App\Domain\Entries\Services\EntryService::class)->removeUnpaidCheckoutEntries($cancelled);
            activity('registration-payment')->performedOn($cancelled)->causedBy($actor)
                ->withProperties(['order_id' => $cancelled->id, 'payer_id' => $payer->id])
                ->log('Unpaid registration checkout cancelled; reservation and entry drafts released');
            return $cancelled->fresh('items');
        }, 3);
    }

    private function hasFixtureParticipation(int $registrationId): bool
    {
        return \App\Models\Fixture::where(function ($query) use ($registrationId): void {
            foreach (['registration1_id', 'registration2_id', 'hint_registration1_id', 'hint_registration2_id', 'winner_registration'] as $field) {
                if (\Illuminate\Support\Facades\Schema::hasColumn('fixtures', $field)) $query->orWhere($field, $registrationId);
            }
        })->exists();
    }

    public function preparePayfastHandoff(
        RegistrationOrder $order,
        User $payer,
        float $walletReserved,
        float $payfastDue
    ): RegistrationOrder
    {
        if (!RegistrationOrder::whereKey($order->id)->where('user_id', $payer->id)->exists()) {
            throw ValidationException::withMessages(['payment' => 'Only the payer may submit this checkout to PayFast.']);
        }
        app(UnpaidCheckoutExpiryService::class)->assertAvailable($order);
        if (! is_finite($walletReserved) || ! is_finite($payfastDue)) {
            throw ValidationException::withMessages(['payment' => 'The checkout amount is invalid.']);
        }

        return DB::transaction(function () use ($order, $payer, $walletReserved, $payfastDue): RegistrationOrder {
            $locked = RegistrationOrder::query()->lockForUpdate()->with('items')->findOrFail($order->id);

            if ((int) $locked->user_id !== (int) $payer->id) {
                throw ValidationException::withMessages(['payment' => 'Only the payer may submit this checkout to PayFast.']);
            }
            app(UnpaidCheckoutExpiryService::class)->assertAvailable($locked);
            if ((int) $locked->pay_status === 1 || (bool) $locked->payfast_paid
                || (bool) $locked->wallet_debited || $locked->status === 'cancelled') {
                throw ValidationException::withMessages(['payment' => 'This checkout can no longer be sent to PayFast.']);
            }
            if ($locked->payfast_handed_off_at) {
                throw ValidationException::withMessages([
                    'payment' => 'This checkout has already been sent to PayFast and is awaiting a verified result.',
                ]);
            }

            $total = round((float) $locked->items->sum('item_price'), 2);
            $reserved = round($walletReserved, 2);
            $due = round($payfastDue, 2);
            $storedReserved = round((float) $locked->wallet_reserved, 2);
            $storedDue = round($total - $storedReserved, 2);
            if ($total <= 0 || $reserved < 0 || $due <= 0 || round($reserved + $due, 2) !== $total) {
                throw ValidationException::withMessages(['payment' => 'The checkout amount is not ready for PayFast.']);
            }
            if ($reserved !== $storedReserved || $due !== $storedDue) {
                throw ValidationException::withMessages([
                    'payment' => 'The checkout amount changed. Refresh the checkout before continuing to PayFast.',
                ]);
            }

            $prepared = $this->paymentOrchestrator->initiatePayment($locked, $reserved, $due);
            $prepared->forceFill(['payfast_handed_off_at' => now()])->save();
            activity('registration-payment')->performedOn($prepared)->causedBy($payer)
                ->withProperties([
                    'order_id' => $prepared->id,
                    'payer_id' => $payer->id,
                    'amount_due' => $due,
                    'handed_off_at' => $prepared->payfast_handed_off_at?->toIso8601String(),
                ])->log('registration checkout handed off to PayFast');

            return $prepared->fresh('items');
        });
    }

    public function assertPayfastHandoffMayBeReleased(RegistrationOrder $order): void
    {
        $order->loadMissing('items');
        $total = round((float) $order->items->sum('item_price'), 2);
        $reserved = round((float) $order->wallet_reserved, 2);
        $due = round((float) $order->payfast_amount_due, 2);
        if ($order->payfast_handed_off_at === null) {
            throw ValidationException::withMessages(['payment' => 'This registration order has no unresolved PayFast handoff.']);
        }
        if ($total <= 0 || $due <= 0 || $reserved < 0 || round($reserved + $due, 2) !== $total
            || $this->hasSettlementEvidence($order)) {
            throw ValidationException::withMessages([
                'payment' => 'This registration order contains settlement or lifecycle evidence and cannot be released.',
            ]);
        }
    }

    public function releaseUnresolvedPayfastHandoff(RegistrationOrder $order, User $operator, string $evidenceReference): RegistrationOrder
    {
        $this->assertSafeEvidenceReference($evidenceReference);

        return DB::transaction(function () use ($order, $operator, $evidenceReference): RegistrationOrder {
            $locked = RegistrationOrder::query()->lockForUpdate()->with('items')->findOrFail($order->id);
            $authorizedOperator = User::query()->find($operator->id);
            if (! $authorizedOperator?->hasRole('super-user')) {
                throw ValidationException::withMessages(['operator' => 'An existing super-user operator is required.']);
            }
            $this->assertPayfastHandoffMayBeReleased($locked);
            $walletReserved = round((float) $locked->wallet_reserved, 2);
            $payfastDue = round((float) $locked->payfast_amount_due, 2);

            $locked->forceFill(['payfast_handed_off_at' => null])->save();

            activity('registration-payment')->performedOn($locked)->causedBy($authorizedOperator)
                ->withProperties([
                    'order_id' => $locked->id,
                    'operator_id' => $authorizedOperator->id,
                    'evidence_reference' => $evidenceReference,
                    'wallet_reserved' => $walletReserved,
                    'payfast_amount_due' => $payfastDue,
                ])->log('supervised unresolved PayFast handoff released');

            return $locked->fresh('items');
        });
    }

    public function cancelUnresolvedPayfastHandoff(RegistrationOrder $order, User $operator, string $evidenceReference): RegistrationOrder
    {
        return DB::transaction(function () use ($order, $operator, $evidenceReference): RegistrationOrder {
            $locked = RegistrationOrder::query()->lockForUpdate()->findOrFail($order->id);
            $payer = User::query()->findOrFail($locked->user_id);
            $released = $this->releaseUnresolvedPayfastHandoff($locked, $operator, $evidenceReference);
            $cancelled = $this->cancelCheckout($released, $payer, $operator);
            activity('registration-payment')->performedOn($cancelled)->causedBy($operator)
                ->withProperties(['order_id' => $cancelled->id, 'payer_id' => $payer->id, 'evidence_reference' => $evidenceReference])
                ->log('supervised unresolved PayFast checkout cancelled');

            return $cancelled->fresh('items');
        });
    }

    public function expireUnpaidCheckout(RegistrationOrder $order, ?\Illuminate\Support\Carbon $cutoff = null): bool
    {
        return $this->closeUnpaidCheckout($order, $cutoff);
    }

    /** The ordinary registration cart may replace its own exact PayFast attempt. */
    public function supersedePayfastCartCheckout(RegistrationOrder $order, User $payer, array $cart): bool
    {
        if (DB::transactionLevel() === 0) {
            throw new \LogicException('A PayFast cart checkout must be superseded within the replacement transaction.');
        }

        return $this->closeUnpaidCheckout($order, null, $payer, $cart);
    }

    private function closeUnpaidCheckout(
        RegistrationOrder $order,
        ?\Illuminate\Support\Carbon $cutoff,
        ?User $replacementPayer = null,
        array $cart = [],
    ): bool {
        return DB::transaction(function () use ($order, $cutoff, $replacementPayer, $cart): bool {
            $locked = RegistrationOrder::with('items')->lockForUpdate()->findOrFail($order->id);
            if (($replacementPayer
                ? !$this->matchesSupersededPayfastCart($locked, $replacementPayer, $cart)
                : !CheckoutExpiryPolicy::isExpired($locked, $cutoff))
                || $this->hasSettlementEvidence($locked)
                || $locked->items->isEmpty()
                || (int) round((float) $locked->items->sum('item_price') * 100) !== (int) round((float) $locked->total_fee * 100)
                || \App\Models\RegistrationManualReceipt::where('order_id', $locked->id)->exists()
                || \App\Models\TrialPaymentProof::where('order_id', $locked->id)->whereIn('status', ['pending', 'verified'])->exists()) return false;
            $eventIds = [];
            foreach ($locked->items as $item) {
                $category = \App\Models\CategoryEvent::find($item->category_event_id);
                $entry = \App\Models\CategoryEventRegistration::where('registration_id', $item->registration_id)
                    ->where('category_event_id', $item->category_event_id)->lockForUpdate()->first();
                $registration = Registration::find($item->registration_id);
                $pendingMaster = $category?->event?->isMasters() && \App\Models\MastersInvitation::where('order_id', $locked->id)
                    ->where('registration_id', $item->registration_id)->where('category_event_id', $item->category_event_id)
                    ->where('player_id', $item->player_id)->where('status', 'accepted_pending_payment')->exists();
                if (!$category || (!$entry && !$pendingMaster) || (int) $item->user_id !== (int) $locked->user_id
                    || ($entry && (int) $entry->user_id !== (int) $locked->user_id)
                    || !$registration?->players()->where('players.id', $item->player_id)->exists()
                    || RegistrationOrderItems::where('registration_id', $item->registration_id)->where('category_event_id', $item->category_event_id)
                        ->where('order_id', '!=', $locked->id)->exists()) return false;
                $eventIds[] = (int) $category->event_id;
            }
            if (count(array_unique($eventIds)) > 1) return false;
            foreach ([\App\Models\MastersInvitation::class, \App\Models\InterprovincialTrialInvitation::class] as $model) {
                foreach ($model::where('order_id', $locked->id)->lockForUpdate()->get() as $invitation) {
                    $matched = $locked->items->contains(fn ($item) => (int) $item->registration_id === (int) $invitation->registration_id
                        && (int) $item->category_event_id === (int) $invitation->category_event_id
                        && (int) $item->player_id === (int) $invitation->player_id);
                    if (!$matched || !in_array((int) $invitation->event_id, $eventIds, true)
                        || (int) $invitation->batch?->event_id !== (int) $invitation->event_id
                        || $invitation->paid_at || $invitation->withdrawn_at || $invitation->status !== 'accepted_pending_payment') return false;
                }
            }
            $payer = User::find($locked->user_id);
            if (!$payer) return false;
            if ($locked->payfast_handed_off_at) {
                try { $this->assertPayfastHandoffMayBeReleased($locked); }
                catch (ValidationException $exception) { return false; }
                app(ExpiredPayfastHandoffService::class)->retain($locked);
            }
            $cancelled = $this->cancelPayment($locked);
            app(\App\Services\Masters\MastersInvitationService::class)->resetCancelledPayment($cancelled, $payer);
            app(\App\Services\InterprovincialTrials\InvitationService::class)->resetCancelledPayment($cancelled, $payer);
            app(\App\Domain\Entries\Services\EntryService::class)->removeUnpaidCheckoutEntries($cancelled);
            $audit = activity('registration-payment')->performedOn($cancelled);
            if ($replacementPayer) {
                $audit->causedBy($payer)->withProperties(['payer_id' => $payer->id])
                    ->log('Unpaid PayFast checkout superseded by confirmed registration cart');
            } else {
                $audit->withProperties(['payer_id' => $payer->id, 'timeout_minutes' => CheckoutExpiryPolicy::MINUTES])
                    ->log('Unpaid registration checkout expired; reservation released');
            }
            return true;
        }, 3);
    }

    private function matchesSupersededPayfastCart(RegistrationOrder $order, User $payer, array $cart): bool
    {
        if ((int) $order->user_id !== (int) $payer->id || !$order->payfast_handed_off_at
            || $order->status !== 'pending' || $order->items->isEmpty()) {
            return false;
        }

        $order->loadMissing('items.category_event.event.eventTypeModel');
        $event = $order->items->first()?->category_event?->event;
        if (!$event?->isIndividual() || $event->isMasters() || $event->isInterprovincialTrials()
            || !$event->published || $event->status === 'draft' || !$event->registrationIsOpen()
            || !$order->items->every(fn ($item) => (int) $item->category_event?->event_id === (int) $event->id)
            || \App\Models\RegistrationPaymentRecovery::where('registration_order_id', $order->id)->exists()
            || \App\Models\MastersInvitation::where('order_id', $order->id)->exists()
            || \App\Models\InterprovincialTrialInvitation::where('order_id', $order->id)->exists()) {
            return false;
        }

        $orderCart = $order->items->map(fn ($item) => $item->category_event_id.':'.$item->player_id)->all();
        sort($orderCart);
        sort($cart);

        return $cart === $orderCart;
    }

    private function assertSafeEvidenceReference(string $evidenceReference): void
    {
        if (! preg_match('/^[A-Za-z0-9][A-Za-z0-9._:\/-]{2,119}$/', $evidenceReference)) {
            throw ValidationException::withMessages([
                'payment' => 'A safe 3-120 character provider evidence/reference is required.',
            ]);
        }
    }

    private function hasSettlementEvidence(RegistrationOrder $order, bool $includeCancelled = true): bool
    {
        if ((int) $order->pay_status === 1 || (bool) $order->payfast_paid
            || (bool) $order->wallet_debited || filled($order->payfast_pf_payment_id)
            || filled($order->wallet_transaction_id)
            || ($includeCancelled && $order->status === 'cancelled')) {
            return true;
        }
        if (Transaction::query()->where('custom_int5', $order->id)
            ->where(function ($query): void {
                $query->whereNull('custom_str5')->orWhere('custom_str5', '');
            })->exists()) {
            return true;
        }
        if (WalletTransaction::query()->where('source_id', $order->id)
            ->where('source_type', 'event_registration_wallet_payment')->exists()) {
            return true;
        }

        foreach ($order->items as $item) {
            $hasEvidence = DB::table('category_event_registrations')
                ->where('registration_id', $item->registration_id)
                ->where('category_event_id', $item->category_event_id)
                ->where(function ($query): void {
                    $query->whereNotNull('withdrawn_at')
                        ->orWhereNotNull('refunded_at')
                        ->orWhereNotNull('pf_transaction_id')
                        ->orWhereNotNull('wallet_transaction_id')
                        ->orWhere('payment_status_id', 1)
                        ->orWhere('admin_payment_status', 'paid')
                        ->orWhere(function ($refundQuery): void {
                            $refundQuery->whereNotNull('refund_status')
                                ->whereNotIn('refund_status', CategoryEventRegistration::NO_REFUND_STATUSES);
                        });
                })->exists();

            if ($hasEvidence) {
                return true;
            }
        }

        return false;
    }

    public function finalizePayment(RegistrationOrder $order, array $context = []): RegistrationOrder
    {
        return DB::transaction(function () use ($order, $context) {
            $current = RegistrationOrder::with('items')->lockForUpdate()->findOrFail($order->id);
            if (!$current->pay_status && \App\Models\CategoryEvent::whereIn('id', $current->items->pluck('category_event_id'))->whereNotNull('cancelled_at')->exists()) {
                throw ValidationException::withMessages(['category' => 'This category has been cancelled. Payment requires reconciliation; participation cannot be activated.']);
            }
            /** @var RegistrationOrder $finalized */
            $finalized = $this->paymentOrchestrator->finalizePayment($order, $context);
            $this->markOrderRegistrationsPaid($finalized, $context['pf_payment_id'] ?? null, $context['user_id'] ?? $finalized->user_id);
            app(\App\Services\InterprovincialTrials\InvitationService::class)->confirmPaidOrder($finalized);
            return $finalized;
        });
    }

    public function finalizeManualPayment(RegistrationOrder $order, User $operator, string $method, string $reference, ?int $proofId = null): \App\Models\RegistrationManualReceipt
    {
        $this->assertSafeEvidenceReference($reference);
        abort_unless(in_array($method, ['eft', 'manual'], true), 422);

        return DB::transaction(function () use ($order, $operator, $method, $reference, $proofId) {
            $locked = RegistrationOrder::with('items')->lockForUpdate()->findOrFail($order->id);
            $invitation = \App\Models\InterprovincialTrialInvitation::where('order_id', $order->id)->lockForUpdate()->firstOrFail();
            $event = $invitation->event()->firstOrFail();
            $actor = User::findOrFail($operator->id);
            app(\App\Services\InterprovincialTrials\TrialProgrammeService::class)->authorize($event, $actor);
            $existing = \App\Models\RegistrationManualReceipt::where('order_id', $locked->id)->first();
              if ($existing) {
                  if ((int) ($existing->proof_id ?? 0) !== (int) ($proofId ?? 0)) {
                      throw ValidationException::withMessages(['payment' => 'This order was settled using different evidence. Review the existing receipt.']);
                  }
                  return $existing;
            }
            if ($invitation->status !== \App\Models\InterprovincialTrialInvitation::ACCEPTED_PENDING_PAYMENT
                || $locked->payfast_handed_off_at || (float) $locked->wallet_reserved !== 0.0 || $this->hasSettlementEvidence($locked)) {
                throw ValidationException::withMessages(['payment' => 'This checkout has payment or lifecycle evidence and cannot be manually settled.']);
            }
            $items = $locked->items;
            $item = $items->count() === 1 ? $items->first() : null;
            $entry = $item ? \App\Models\CategoryEventRegistration::where('registration_id', $item->registration_id)->where('category_event_id', $item->category_event_id)->lockForUpdate()->first() : null;
            $amount = $item ? (int) round((float) $item->item_price * 100) : 0;
            if (! $item || ! $entry || $entry->withdrawn_at
                || in_array($entry->status, ['withdrawn', 'withdrawn_pending_refund', 'withdrawn_refunded'], true)
                || $amount <= 0 || $amount !== (int) round((float) $locked->total_fee * 100)
                || (int) $item->user_id !== (int) $locked->user_id
                || (int) $item->player_id !== (int) $invitation->player_id
                || (int) $item->registration_id !== (int) $invitation->registration_id
                || (int) $item->category_event_id !== (int) $invitation->category_event_id
                || (int) $entry->user_id !== (int) $locked->user_id) {
                throw ValidationException::withMessages(['payment' => 'The checkout does not match its Trials entry and exact amount.']);
            }
            if ($proofId !== null) {
                $proof = \App\Models\TrialPaymentProof::lockForUpdate()->findOrFail($proofId);
                abort_unless((int) $proof->order_id === (int) $locked->id && (int) $proof->event_id === (int) $event->id && (int) $proof->payer_id === (int) $locked->user_id && $proof->status === 'pending', 422);
            }
            $receipt = \App\Models\RegistrationManualReceipt::create([
                'order_id' => $locked->id, 'event_id' => $event->id, 'amount' => $amount / 100,
                'method' => $method, 'reference' => $reference, 'verified_by_user_id' => $actor->id, 'proof_id' => $proofId, 'paid_at' => now(),
            ]);
            FinanceMutationScope::run(['payment_state_write', 'registration_payment_state_write'], function () use ($locked, $entry, $method): void {
                $locked->update(['pay_status' => 1, 'status' => 'completed', 'payment_method' => $method, 'payfast_amount_due' => 0]);
                $entry->update(['payment_status_id' => 1, 'payment_method' => $method]);
            });
            app(\App\Services\InterprovincialTrials\InvitationService::class)->confirmPaidOrder($locked);
            app(\App\Services\PlayerRegistrationUpdateService::class)->order($locked);
            if (isset($proof)) {
                $proof->update(['status' => 'verified', 'reviewed_by_user_id' => $actor->id, 'reviewed_at' => now()]);
            }
            activity('registration-payment')->performedOn($locked)->causedBy($actor)->withProperties(['receipt_id' => $receipt->id, 'method' => $method, 'amount' => $receipt->amount, 'reference' => $reference])->log('Trials payment received manually');
            return $receipt;
        });
    }

    public function finalizeWalletPayment(RegistrationOrder $order, array $context = []): RegistrationOrder
    {
        app(UnpaidCheckoutExpiryService::class)->assertAvailable($order);
        return DB::transaction(function () use ($order, $context) {
            $locked = RegistrationOrder::query()
                ->lockForUpdate()
                ->with('items')
                ->findOrFail($order->id);
            app(UnpaidCheckoutExpiryService::class)->assertAvailable($locked);

            $total = round((float) $locked->items->sum('item_price'), 2);
            $reserved = round((float) $locked->wallet_reserved, 2);
            $payfastDue = round((float) $locked->payfast_amount_due, 2);

            if ($total <= 0 || $payfastDue !== 0.0 || $reserved !== $total) {
                throw new \RuntimeException('Wallet payment cannot complete while an unpaid balance remains.');
            }

            return $this->finalizePayment($locked, $context + [
                'payment_method' => 'wallet',
                'payfast_amount_due' => 0,
            ]);
        });
    }

    public function finalizePayfastPayment(RegistrationOrder $order, float $receivedAmount, array $context = []): RegistrationOrder
    {
        if (! is_finite($receivedAmount) || $receivedAmount <= 0) {
            throw new \RuntimeException('PayFast payment amount must be positive.');
        }

        return DB::transaction(function () use ($order, $receivedAmount, $context) {
            $locked = RegistrationOrder::query()
                ->lockForUpdate()
                ->with('items')
                ->findOrFail($order->id);

            if ((int) $locked->pay_status === 1 || (bool) $locked->payfast_paid) {
                return $locked;
            }

            $total = round((float) $locked->items->sum('item_price'), 2);
            $reserved = round((float) $locked->wallet_reserved, 2);
            $expected = round($total - $reserved, 2);
            $received = round($receivedAmount, 2);

            if ($total <= 0 || $reserved < 0 || $expected <= 0 || $received !== $expected) {
                throw new \RuntimeException("Payment amount mismatch. Expected {$expected}, received {$received}.");
            }

            // Older pending orders may not have stored the PayFast remainder.
            // Recover it only from the locked item-price snapshot and reservation.
            if (round((float) $locked->payfast_amount_due, 2) !== $expected) {
                $locked->payfast_amount_due = $expected;
                $locked->save();
            }

            return $this->finalizePayment($locked, array_merge($context, [
                'payfast_amount_due' => $expected,
                'payfast_amount_received' => $received,
            ]));
        });
    }

    public function markOrderRegistrationsPaid(RegistrationOrder $order, ?string $pfPaymentId, ?int $userId = null): void
    {
        FinanceMutationScope::run('registration_payment_state_write', function () use ($order, $pfPaymentId, $userId) {
            DB::transaction(function () use ($order, $pfPaymentId, $userId) {
                $lockedOrder = RegistrationOrder::query()
                    ->lockForUpdate()
                    ->with('items')
                    ->findOrFail($order->id);

                foreach ($lockedOrder->items as $item) {
                    if (\App\Models\CategoryEvent::whereKey($item->category_event_id)->whereNotNull('cancelled_at')->exists()) {
                        // Verified paid callbacks may replay after cancellation. Retain paid history without reattaching participation.
                        continue;
                    }
                    $currentInvitation = \App\Models\InterprovincialTrialInvitation::where('order_id', $lockedOrder->id)->first();
                    if ($currentInvitation && app(\App\Domain\Entries\Services\IndividualBeneficiaryCorrectionService::class)->matches($lockedOrder, $item, $currentInvitation)) {
                        // The entire corrected order is a single already-paid item.
                        // A replay must not reattach its original player or send mail.
                        return;
                    }
                    if (\Illuminate\Support\Facades\Schema::hasTable('individual_beneficiary_corrections') && \App\Models\IndividualBeneficiaryCorrection::where('order_id', $lockedOrder->id)->exists()) {
                        throw ValidationException::withMessages(['payment' => 'Corrected participation no longer matches its evidence.']);
                    }
                    $registration = Registration::find($item->registration_id);
                    if (!$registration) {
                        continue;
                    }

                    $registration->players()->syncWithoutDetaching([$item->player_id]);
                    $registration->categoryEvents()->syncWithoutDetaching([
                        $item->category_event_id => [
                            'payment_status_id' => 1,
                            'user_id' => $userId,
                            'pf_transaction_id' => $pfPaymentId,
                            'payment_method' => $lockedOrder->payment_method,
                            'wallet_transaction_id' => $lockedOrder->wallet_transaction_id,
                        ],
                    ]);
                }
                if (! FinanceMutationScope::allows('individual_payfast_reconciliation')
                    && ! FinanceMutationScope::allows('admin_entry_wallet_correction')) {
                    app(\App\Services\PlayerRegistrationUpdateService::class)->order($lockedOrder);
                }
            });
        });
    }

    public function markFreeOrderPaid(RegistrationOrder $order): RegistrationOrder
    {
        return FinanceMutationScope::run(
            ['payment_state_write', 'registration_payment_state_write'],
            function () use ($order) {
                return DB::transaction(function () use ($order) {
                    $lockedOrder = RegistrationOrder::query()
                        ->lockForUpdate()
                        ->with('items')
                        ->findOrFail($order->id);

                    foreach ($lockedOrder->items as $item) {
                        if (\App\Models\CategoryEvent::whereKey($item->category_event_id)->whereNotNull('cancelled_at')->exists()) {
                            throw ValidationException::withMessages(['category' => 'This category has been cancelled.']);
                        }
                        $registration = Registration::find($item->registration_id);
                        if ($registration) {
                            $registration->categoryEvents()->updateExistingPivot($item->category_event_id, [
                                'payment_status_id' => 1,
                            ]);
                        }
                    }

                    $lockedOrder->pay_status = 1;
                    $lockedOrder->payfast_paid = false;
                    $lockedOrder->wallet_debited = false;
                    $lockedOrder->wallet_reserved = 0;
                    $lockedOrder->payfast_amount_due = 0;
                    $lockedOrder->payment_method = 'free';
                    if (array_key_exists('status', $lockedOrder->getAttributes())) {
                        $lockedOrder->status = 'completed';
                    }
                    $lockedOrder->save();

                    app(\App\Services\PlayerRegistrationUpdateService::class)->order($lockedOrder);

                    return $lockedOrder;
                });
            }
        );
    }
}
