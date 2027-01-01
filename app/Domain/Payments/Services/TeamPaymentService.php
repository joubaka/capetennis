<?php

namespace App\Domain\Payments\Services;

use App\Models\Event;
use App\Models\Player;
use App\Models\Team;
use App\Models\TeamPaymentOrder;
use App\Models\TeamPlayer;
use App\Models\TeamSelectionInvitation;
use App\Models\User;
use App\Support\FinanceMutationScope;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;

class TeamPaymentService
{
    /** Establish exact real settlement before returning money to the original payer. */
    public function assertAdminWithdrawalSettlement(TeamPaymentOrder $order): void
    {
        $ensure = function (bool $valid, string $message): void {
            if (!$valid) throw ValidationException::withMessages(['withdrawal' => $message]);
        };
        $ensure($order->user && $order->pay_status && $order->collection_status !== 'paid_privately' && !$this->hasUnresolvedPayfastHandoff($order), 'A settled payment to the original payer is required.');
        if ($order->payfast_paid) {
            $this->assertVerifiedTeamPayfastSettlement($order);
            $receipt = \App\Models\Transaction::where('custom_str5', 'TeamOrder')->where('custom_int5', $order->id)->firstOrFail();
            $status = $receipt->getAttributes()['payment_status'] ?? null;
            $ensure(!$receipt->is_test && ($status === null || $status === 'COMPLETE'), 'A real, settled PayFast receipt is required.');
            return;
        }
        $debits = \App\Models\WalletTransaction::where('source_type', 'team_registration_wallet_payment')->where('source_id', $order->id)->lockForUpdate()->get();
        $ensure($order->wallet_debited && (float) $order->total_amount > 0 && (float) $order->payfast_amount_due === 0.0
            && blank($order->payfast_pf_payment_id) && blank($order->payfast_raw_data)
            && !\App\Models\Transaction::where('custom_str5', 'TeamOrder')->where('custom_int5', $order->id)->exists()
            && round((float) $order->wallet_reserved, 2) === round((float) $order->total_amount, 2)
            && $debits->count() === 1 && $debits->first()->type === 'debit'
            && round((float) $debits->first()->amount, 2) === round((float) $order->total_amount, 2)
            && $order->user->wallet()->whereKey($debits->first()->wallet_id)->exists(), 'Exact original payment settlement evidence is required.');
    }
    /** Read-only verified own coverage; never transfers a paid beneficiary. */
    public function assertOwnCompetitionCoverage(Event $event, Team $team, Player $player): void
    {
        $fail = fn (string $message) => throw ValidationException::withMessages(['replacement' => $message]);
        $fee = round((float) $event->entryFee + (float) $team->regions?->region_fee, 2);
        if ($fee <= 0) return;
        $orders = TeamPaymentOrder::where('event_id', $event->id)->where('team_id', $team->id)->forBeneficiary($player->id)->lockForUpdate()->get();
        $order = $orders->count() === 1 ? $orders->first() : null;
        if (!$order || !$order->pay_status || $order->withdrawn_at || $order->hasRefund() || $order->refunded_at || $order->refund_waived_at || $order->refund_method
            || (float) $order->refund_gross !== 0.0 || (float) $order->refund_fee !== 0.0 || (float) $order->refund_net !== 0.0 || round((float) $order->total_amount, 2) !== $fee) {
            $fail('Fresh fee-paying replacements are not enabled here. A returning player must have their own verified team event coverage; existing coverage cannot automatically transfer.');
        }
                $walletDebit = \App\Models\WalletTransaction::query()->where('source_type', 'team_registration_wallet_payment')
                    ->where('source_id', $order->id)->lockForUpdate()->get();
                $walletPaid = $order->wallet_debited && round((float) $walletDebit->where('type', 'debit')->sum('amount'), 2) === round((float) $order->wallet_reserved, 2)
                    && (float) $order->wallet_reserved > 0 && $walletDebit->count() === 1
                    && $order->user->wallet()->whereKey($walletDebit->first()?->wallet_id)->exists();
                $providerReceipts = $order->payfast_paid && (float) $order->payfast_amount_due > 0 && filled($order->payfast_pf_payment_id)
                    ? \App\Models\Transaction::query()->where('custom_str5', 'TeamOrder')->where('custom_int5', $order->id)
                        ->where('pf_payment_id', $order->payfast_pf_payment_id)->lockForUpdate()->get()
                    : collect();
                $providerReceipt = $providerReceipts->count() === 1 ? $providerReceipts->first() : null;
                // The verified COMPLETE callback finalizes the order and writes its receipt atomically.
                // Legacy receipts omit payment_status; the canonical writer also leaves it null.
                // Reject a contradictory status when one is stored, without querying a legacy column.
                $providerStatus = $providerReceipt?->getAttributes()['payment_status'] ?? null;
                $providerPaid = $order->payfast_paid && filled($order->payfast_pf_payment_id) && $providerReceipt
                    && ($providerStatus === null || $providerStatus === 'COMPLETE')
                    && round((float) $providerReceipt->amount_gross, 2) === round((float) $order->payfast_amount_due, 2)
                    && (int) $providerReceipt->custom_int2 === (int) $order->player_id
                    && (int) $providerReceipt->custom_int3 === (int) $order->event_id
                    && (int) $providerReceipt->custom_int4 === (int) $order->user_id;
                if ($order->collection_status === 'paid_privately' || $this->hasUnresolvedPayfastHandoff($order)
                    || ((float) $order->wallet_reserved > 0 && ! $walletPaid)
                    || ((float) $order->payfast_amount_due > 0 && ! $providerPaid)
                    || round((float) $order->wallet_reserved + (float) $order->payfast_amount_due, 2) !== $fee
                    || ! (($walletPaid || $providerPaid)
                    && round(($walletPaid ? (float) $order->wallet_reserved : 0) + ($providerPaid ? (float) $order->payfast_amount_due : 0), 2) === $fee)) {
                    $fail('Verified settlement evidence is required for the replacement participant.');
                }

    }

    public function transferImportedCoverage(Event $event, Team $team, int $orderId, int $expectedPlayerId, int $targetPlayerId, string $reason, User $actor): void
    {
        $this->transferCoverage($event, $team, $orderId, $expectedPlayerId, $targetPlayerId, $reason, $actor);
    }

    public function transferInvitationCoverage(TeamSelectionInvitation $source, int $orderId, int $expectedPlayerId, int $targetPlayerId, string $reason, User $actor): void
    {
        $this->transferCoverage($source->event, $source->team, $orderId, $expectedPlayerId, $targetPlayerId, $reason, $actor, $source);
    }

    private function transferCoverage(Event $event, Team $team, int $orderId, int $expectedPlayerId, int $targetPlayerId, string $reason, User $actor, ?TeamSelectionInvitation $invitation = null): void
    {
        abort_unless($actor->hasRole('super-user'), 403);
        FinanceMutationScope::run('team_payment_state_write', function () use ($event, $team, $orderId, $expectedPlayerId, $targetPlayerId, $reason, $actor, $invitation): void {
            DB::transaction(function () use ($event, $team, $orderId, $expectedPlayerId, $targetPlayerId, $reason, $actor, $invitation): void {
                $event = Event::query()->lockForUpdate()->findOrFail($event->id);
                $selectionImport = $invitation ? \App\Models\TeamSelectionImport::query()->lockForUpdate()->findOrFail($invitation->import_id) : null;
                $lockedTeam = Team::query()->lockForUpdate()->findOrFail($team->id);
                abort_unless(($invitation || $lockedTeam->noProfile) && $lockedTeam->category()->where('event_id', $event->id)->exists(), 404);
                if (! $invitation) {
                    app(\App\Services\TeamSelection\TeamSelectionInvitationService::class)->assertRosterEditable($lockedTeam);
                }
                $fail = fn (string $message) => throw ValidationException::withMessages(['payment_transfer' => $message]);
                if ($expectedPlayerId === $targetPlayerId || trim($reason) === '') {
                    $fail('Choose a different linked player and provide the transfer reason.');
                }
                $ids = [$expectedPlayerId, $targetPlayerId];
                $slots = \App\Models\NoProfileTeamPlayer::query()->where('team_id', $team->id)->whereIn('player_profile', $ids)->orderBy('id')->lockForUpdate()->get();
                $mirrors = TeamPlayer::query()->withoutGlobalScopes()->where('team_id', $team->id)->whereIn('player_id', $ids)->orderBy('id')->lockForUpdate()->get();
                $source = $mirrors->firstWhere('player_id', $expectedPlayerId);
                $target = $mirrors->firstWhere('player_id', $targetPlayerId);
                if ($mirrors->count() !== 2 || ! $source || ! $target
                    || (int) $source->pay_status !== 1 || (int) $target->pay_status !== 0
                    || ($lockedTeam->noProfile && ($slots->count() !== 2
                        || $slots->firstWhere('player_profile', $expectedPlayerId)?->rank != $source->rank
                        || (int) $slots->firstWhere('player_profile', $expectedPlayerId)?->pay_status !== 1
                        || $slots->firstWhere('player_profile', $targetPlayerId)?->rank != $target->rank
                        || $slots->firstWhere('player_profile', $targetPlayerId)?->pay_status))
                    || (! $lockedTeam->noProfile && $slots->isNotEmpty())) {
                    $fail('Both players must occupy consistent linked roster positions, with the source paid and destination unpaid.');
                }
                foreach ($mirrors as $mirror) {
                    if ((int) $mirror->rank < 1 || TeamPlayer::where('team_id', $team->id)->where('rank', $mirror->rank)->count() !== 1) {
                        $fail('The roster positions are inconsistent.');
                    }
                }
                $invitations = TeamSelectionInvitation::query()->where('event_id', $event->id)->whereIn('player_id', $ids)->orderBy('id')->lockForUpdate()->get();
                if ($invitation) {
                    $activeStatuses = [TeamSelectionInvitation::INVITED, TeamSelectionInvitation::ACCEPTED_PENDING_PAYMENT, TeamSelectionInvitation::PAID_CONFIRMED];
                    foreach ($invitations as $candidate) {
                        if ((int) $candidate->player_id === $targetPlayerId && (int) $candidate->roster_rank > 0 && in_array($candidate->status, $activeStatuses, true)
                            && ((int) $candidate->team_id !== (int) $lockedTeam->id || (int) $candidate->region_id !== (int) $lockedTeam->region_id)
                            && \App\Models\TeamSelectionImport::whereKey($candidate->import_id)->whereIn('status', ['draft', 'sent'])
                                ->whereNotExists(fn ($query) => $query->selectRaw('1')->from('team_selection_imports as newer')
                                    ->whereColumn('newer.event_id', 'team_selection_imports.event_id')->whereColumn('newer.region_id', 'team_selection_imports.region_id')
                                    ->whereColumn('newer.id', '>', 'team_selection_imports.id'))->exists()) {
                            $fail('The destination player belongs to another active campaign roster in this event (team '.$candidate->team_id.').');
                        }
                    }
                    $invitations = $invitations->filter(fn ($candidate) => (int) $candidate->import_id === (int) $selectionImport->id
                        && (int) $candidate->team_id === (int) $lockedTeam->id && (int) $candidate->region_id === (int) $lockedTeam->region_id
                        && (int) $candidate->roster_rank > 0 && in_array($candidate->status, $activeStatuses, true));
                }
                $sourceInvitation = $invitation ? $invitations->firstWhere('id', $invitation->id) : null;
                $targetInvitation = $invitation ? $invitations->firstWhere('player_id', $targetPlayerId) : null;
                if ($invitation && (! $sourceInvitation || ! $targetInvitation || $invitations->count() !== 2
                    || (int) $selectionImport->event_id !== (int) $event->id
                    || (int) $selectionImport->region_id !== (int) $lockedTeam->region_id || $selectionImport->status !== 'sent'
                    || \App\Models\TeamSelectionImport::where('event_id', $event->id)->where('region_id', $lockedTeam->region_id)->where('id', '>', $selectionImport->id)->exists()
                    || (int) $sourceInvitation->player_id !== $expectedPlayerId || (int) $sourceInvitation->order_id !== $orderId
                    || $sourceInvitation->status !== TeamSelectionInvitation::PAID_CONFIRMED
                    || ! in_array($targetInvitation->status, [TeamSelectionInvitation::INVITED, TeamSelectionInvitation::ACCEPTED_PENDING_PAYMENT], true))) {
                    $fail('Choose a selected unpaid player in this active invitation campaign. Reserves must be activated first.');
                }
                if ($invitation) {
                    foreach ([$sourceInvitation, $targetInvitation] as $selected) {
                        $mirror = $mirrors->firstWhere('player_id', $selected->player_id);
                        if ((int) $selected->import_id !== (int) $selectionImport->id || (int) $selected->team_id !== (int) $team->id
                            || (int) $selected->region_id !== (int) $lockedTeam->region_id || ! $selected->roster_rank
                            || (int) $selected->roster_rank !== (int) $mirror->rank) {
                            $fail('The selected players no longer match this campaign and roster. Refresh before transferring.');
                        }
                    }
                }
                foreach ($slots as $slot) {
                    if (\App\Models\NoProfileTeamPlayer::where('team_id', $team->id)->where('rank', $slot->rank)->count() !== 1
                        || TeamPlayer::where('team_id', $team->id)->where('rank', $slot->rank)->count() !== 1) {
                        $fail('The roster positions are inconsistent.');
                    }
                }
                $exclusiveRosterIds = $invitation ? [$targetPlayerId] : $ids;
                if (TeamPlayer::query()->where('team_id', '!=', $team->id)->whereIn('player_id', $exclusiveRosterIds)
                    ->whereHas('team.category', fn ($q) => $q->where('event_id', $event->id))->lockForUpdate()->get()->isNotEmpty()
                    || \App\Models\NoProfileTeamPlayer::query()->where('team_id', '!=', $team->id)->whereIn('player_profile', $exclusiveRosterIds)
                        ->whereHas('team.category', fn ($q) => $q->where('event_id', $event->id))->lockForUpdate()->get()->isNotEmpty()) {
                    $fail('A selected profile is linked to another roster in this event.');
                }
                $players = Player::query()->whereIn('id', $ids)->orderBy('id')->lockForUpdate()->get();
                $targetProfile = $players->firstWhere('id', $targetPlayerId);
                if (! $targetProfile) {
                    $fail('The destination profile no longer exists.');
                }
                try {
                    app(\App\Services\PlayerEligibilityService::class)->assertEligible($targetProfile, $event);
                    if ($invitation) {
                        app(\App\Services\TeamSelection\TeamSelectionInvitationService::class)->assertEligibleForPaymentCoverage($targetInvitation);
                    }
                } catch (\RuntimeException $exception) {
                    $fail($exception->getMessage());
                }
                $orders = TeamPaymentOrder::query()->where('event_id', $event->id)->forPlayerHistory($ids)->orderBy('id')->lockForUpdate()->get();
                $order = $orders->firstWhere('id', $orderId);
                if (! $order || (int) $order->team_id !== (int) $team->id || $order->effective_player_id !== $expectedPlayerId
                    || ! $order->pay_status || $order->withdrawn_at || $order->hasRefund()
                    || $order->refunded_at || $order->refund_waived_at
                    || (float) $order->refund_gross !== 0.0 || (float) $order->refund_fee !== 0.0 || (float) $order->refund_net !== 0.0
                    || $order->refund_method) {
                    $fail('The paid order changed or has withdrawal/refund history. Refresh before transferring coverage.');
                }
                $fee = round((float) Event::findOrFail($event->id)->entryFee + (float) \App\Models\TeamRegion::find($team->region_id)?->region_fee, 2);
                if ($fee <= 0 || round((float) $order->total_amount, 2) !== $fee) {
                    $fail('The settled amount must exactly match the current team registration fee.');
                }
                $walletDebit = \App\Models\WalletTransaction::query()->where('source_type', 'team_registration_wallet_payment')
                    ->where('source_id', $order->id)->lockForUpdate()->get();
                $walletPaid = $order->wallet_debited && round((float) $walletDebit->where('type', 'debit')->sum('amount'), 2) === round((float) $order->wallet_reserved, 2)
                    && (float) $order->wallet_reserved > 0 && $walletDebit->count() === 1
                    && $order->user->wallet()->whereKey($walletDebit->first()?->wallet_id)->exists();
                $providerReceipts = $order->payfast_paid && (float) $order->payfast_amount_due > 0 && filled($order->payfast_pf_payment_id)
                    ? \App\Models\Transaction::query()->where('custom_str5', 'TeamOrder')->where('custom_int5', $order->id)
                        ->where('pf_payment_id', $order->payfast_pf_payment_id)->lockForUpdate()->get()
                    : collect();
                $providerReceipt = $providerReceipts->count() === 1 ? $providerReceipts->first() : null;
                // The verified COMPLETE callback finalizes the order and writes its receipt atomically.
                // Legacy receipts omit payment_status; the canonical writer also leaves it null.
                // Reject a contradictory status when one is stored, without querying a legacy column.
                $providerStatus = $providerReceipt?->getAttributes()['payment_status'] ?? null;
                $providerPaid = $order->payfast_paid && filled($order->payfast_pf_payment_id) && $providerReceipt
                    && ($providerStatus === null || $providerStatus === 'COMPLETE')
                    && round((float) $providerReceipt->amount_gross, 2) === round((float) $order->payfast_amount_due, 2)
                    && (int) $providerReceipt->custom_int2 === (int) $order->player_id
                    && (int) $providerReceipt->custom_int3 === (int) $order->event_id
                    && (int) $providerReceipt->custom_int4 === (int) $order->user_id;
                if ($order->collection_status === 'paid_privately' || $this->hasUnresolvedPayfastHandoff($order)
                    || ((float) $order->wallet_reserved > 0 && ! $walletPaid)
                    || ((float) $order->payfast_amount_due > 0 && ! $providerPaid)
                    || round((float) $order->wallet_reserved + (float) $order->payfast_amount_due, 2) !== $fee
                    || ! (($walletPaid || $providerPaid)
                    && round(($walletPaid ? (float) $order->wallet_reserved : 0) + ($providerPaid ? (float) $order->payfast_amount_due : 0), 2) === $fee)) {
                    $fail('Verified settlement evidence is required for payment coverage transfer.');
                }
                if (\App\Models\TrialParticipation::whereIn('order_id', $orders->pluck('id'))->exists()
                    || (! $invitation && $invitations->isNotEmpty())
                    || \App\Models\CategoryEventRegistration::withTrashed()->whereHas('categoryEvent', fn ($q) => $q->where('event_id', $event->id))
                        ->whereHas('registration.players', fn ($q) => $q->whereIn('players.id', $ids))->lockForUpdate()->get()->isNotEmpty()
                    || \App\Models\TeamFixturePlayer::whereHas('fixture.draw', fn ($q) => $q->where('event_id', $event->id))
                        ->where(fn ($q) => $q->whereIn('team1_id', $ids)->orWhereIn('team2_id', $ids)
                            ->orWhereIn('team1_no_profile_id', $slots->pluck('id'))->orWhereIn('team2_no_profile_id', $slots->pluck('id')))->lockForUpdate()->get()->isNotEmpty()) {
                    $fail('Selection, registration or fixture participation must be resolved through its existing workflow.');
                }
                foreach ($orders as $targetOrder) {
                    if ((int) $targetOrder->id !== (int) $order->id && $targetOrder->effective_player_id === $expectedPlayerId
                        && (! $invitation || (int) $targetOrder->team_id === (int) $team->id)) {
                        if ($targetOrder->withdrawn_at === null) {
                            $fail('The source has another active checkout in this event.');
                        }
                        $this->assertUnpaidRosterCheckoutMayBeReset($targetOrder);
                    }
                    if ((int) $targetOrder->id === (int) $order->id || $targetOrder->effective_player_id !== $targetPlayerId) {
                        continue;
                    }
                    if ((int) $targetOrder->team_id !== (int) $team->id) {
                        $fail('The destination has checkout history on another team.');
                    }
                    $this->assertUnpaidRosterCheckoutMayBeReset($targetOrder);
                }
                if ($invitation && $targetInvitation->order_id && ! $orders->contains(fn ($candidate) => (int) $candidate->id === (int) $targetInvitation->order_id && $candidate->effective_player_id === $targetPlayerId)) {
                    $fail('The destination invitation has inconsistent checkout history.');
                }
                app(\App\Services\PlayerNumberRequirement::class)->ensure($targetPlayerId);
                foreach ($orders as $targetOrder) {
                    if ((int) $targetOrder->id !== (int) $order->id && $targetOrder->effective_player_id === $targetPlayerId) {
                        $this->closeUnpaidLifecycle($targetOrder, $actor);
                    }
                }
                $order->forceFill(['beneficiary_player_id' => $targetPlayerId])->save();
                if ($invitation) {
                    $sourceInvitation->update(['order_id' => null, 'status' => TeamSelectionInvitation::ACCEPTED_PENDING_PAYMENT, 'paid_at' => null]);
                    $targetInvitation->update(['order_id' => $order->id, 'status' => TeamSelectionInvitation::PAID_CONFIRMED, 'paid_at' => now(), 'accepted_at' => $targetInvitation->accepted_at ?: now()]);
                }
                $this->updateTeamPlayerSlot($source, ['pay_status' => 0]);
                $this->updateTeamPlayerSlot($target, ['pay_status' => 1]);
                foreach ($slots as $slot) {
                    $slot->update(['pay_status' => (int) $slot->player_profile === $targetPlayerId ? 1 : 0]);
                }
                DB::table('team_payment_transfers')->insert([
                    'order_id' => $order->id, 'event_id' => $event->id, 'team_id' => $team->id,
                    'original_player_id' => $order->player_id, 'from_player_id' => $expectedPlayerId,
                    'to_player_id' => $targetPlayerId, 'actor_id' => $actor->id, 'reason' => trim($reason), 'created_at' => now(),
                ]);
                activity('team-payment')->performedOn($order)->causedBy($actor)->withProperties([
                    'from_player_id' => $expectedPlayerId, 'to_player_id' => $targetPlayerId, 'reason' => trim($reason),
                ])->log('transferred settled team payment coverage');
            }, 3);
        });
    }

    public function __construct(private PaymentOrchestrator $paymentOrchestrator)
    {
    }

    /** Restore verified original coverage only after the linked erroneous refund was compensated atomically. */
    public function restoreCorrectedReplacementCoverage(TeamPaymentOrder $source, TeamPaymentOrder $closedReplacement, TeamPlayer $target, User $actor, string $reason, string $fingerprint): TeamPaymentOrder
    {
        abort_unless($actor->hasRole('super-user'), 403);
        if (DB::transactionLevel() === 0 || !FinanceMutationScope::allows('team_replacement_correction')) throw new \LogicException('Coverage correction requires an enclosing verified replacement transaction.');
        $source = TeamPaymentOrder::lockForUpdate()->findOrFail($source->id);
        $closedReplacement = TeamPaymentOrder::lockForUpdate()->findOrFail($closedReplacement->id);
        $target = TeamPlayer::withoutGlobalScopes()->lockForUpdate()->findOrFail($target->id);
        $reversal = \Spatie\Activitylog\Models\Activity::where('subject_type', TeamPaymentOrder::class)->where('subject_id', $source->id)
            ->where('description', 'reversed erroneous team replacement wallet refund')->latest('id')->first();
        if (!$reversal || (int) $reversal->causer_id !== (int) $actor->id || data_get($reversal->properties, 'fingerprint') !== $fingerprint
            || data_get($reversal->properties, 'reason') !== trim($reason)
            || (int) data_get($reversal->properties, 'replacement_order_id') !== (int) $closedReplacement->id
            || blank($reason) || !$source->pay_status || !$source->withdrawn_at || $source->hasRefund() || $source->refunded_at
            || $source->refund_gross != 0 || $source->refund_fee != 0 || $source->refund_net != 0 || $source->refund_method
            || !$closedReplacement->withdrawn_at || (int) $target->team_id !== (int) $source->team_id || $target->pay_status
            || (int) $closedReplacement->team_id !== (int) $source->team_id || (int) $closedReplacement->event_id !== (int) $source->event_id
            || (int) $closedReplacement->user_id !== (int) $source->user_id || $closedReplacement->effective_player_id !== (int) $target->player_id) {
            throw ValidationException::withMessages(['correction' => 'The exact compensated replacement coverage is required.']);
        }
        $this->assertUnpaidRosterCheckoutMayBeReset($closedReplacement);
        $this->assertAdminWithdrawalSettlement($source);
        $before = $source->only(['beneficiary_player_id', 'withdrawn_at', 'withdrawn_by']);
        FinanceMutationScope::run(['payment_state_write', 'withdrawal_state_write'], function () use ($source, $target): void {
            $source->forceFill(['beneficiary_player_id' => $target->player_id, 'withdrawn_at' => null, 'withdrawn_by' => null])->save();
        });
        $this->updateTeamPlayerSlot($target, ['pay_status' => 1]);
        \App\Models\NoProfileTeamPlayer::where('team_id', $target->team_id)->where('rank', $target->rank)->where('player_profile', $target->player_id)->get()
            ->each(fn ($slot) => $slot->update(['pay_status' => 1]));
        DB::table('team_payment_transfers')->insert(['order_id' => $source->id, 'event_id' => $source->event_id, 'team_id' => $source->team_id,
            'original_player_id' => $source->player_id, 'from_player_id' => $source->player_id, 'to_player_id' => $target->player_id,
            'actor_id' => $actor->id, 'reason' => trim($reason), 'created_at' => now()]);
        activity('team-payment')->performedOn($source)->causedBy($actor)->withProperties([
            'before' => $before, 'after' => $source->only(array_keys($before)), 'replacement_order_id' => $closedReplacement->id,
            'to_player_id' => $target->player_id, 'fingerprint' => $fingerprint, 'reason' => trim($reason),
        ])->log('restored corrected team replacement payment coverage');
        return $source->fresh();
    }

    /** Apply only this withdrawal's proceeds, never the payer's other wallet funds. */
    public function applyRefundToReplacement(TeamPaymentOrder $source, Player $replacement, User $actor): TeamPaymentOrder
    {
        abort_unless($actor->hasRole('super-user'), 403);
        return DB::transaction(function () use ($source, $replacement, $actor): TeamPaymentOrder {
            $source = TeamPaymentOrder::query()->lockForUpdate()->findOrFail($source->id);
            $event = Event::query()->lockForUpdate()->findOrFail($source->event_id);
            $team = Team::query()->lockForUpdate()->findOrFail($source->team_id);
            $fail = fn (string $message) => throw ValidationException::withMessages(['replacement' => $message]);
            abort_unless($team->category()->where('event_id', $event->id)->exists(), 404);
            if (TeamSelectionInvitation::where('team_id', $team->id)->whereHas('selectionImport', fn ($query) => $query->where('event_id', $event->id)->whereIn('status', ['draft', 'sent']))->exists()) $fail('Use the selection workflow for this team.');
            $credits = \App\Models\WalletTransaction::where('source_type', 'admin_team_withdrawal_refund')->where('source_id', $source->id)->lockForUpdate()->get();
            $payer = User::query()->lockForUpdate()->findOrFail($source->user_id);
            if (!$source->withdrawn_at || $source->refund_status !== 'completed' || $source->refund_method !== 'wallet'
                || $source->effective_player_id === (int) $replacement->id || $source->refund_net <= 0
                || $credits->count() !== 1 || $credits->first()->type !== 'credit'
                || round((float) $credits->first()->amount, 2) !== round((float) $source->refund_net, 2)
                || !$payer->wallet()->whereKey($credits->first()->wallet_id)->exists()) $fail('A completed original-payer wallet refund is required.');
            if (\Spatie\Activitylog\Models\Activity::where('subject_type', TeamPaymentOrder::class)->where('subject_id', $source->id)
                ->where('description', 'applied withdrawal refund to replacement checkout')->exists()) $fail('This refund has already been applied to a replacement.');
            if (TeamPaymentOrder::where('event_id', $event->id)->forPlayerHistory([$replacement->id])->lockForUpdate()->exists()) $fail('The replacement already has payment history.');
            $slots = TeamPlayer::withoutGlobalScopes()->where('team_id', $team->id)->where('player_id', $replacement->id)->lockForUpdate()->get();
            if ($slots->count() !== 1 || $slots->first()->pay_status) $fail('A unique unpaid replacement roster place is required.');
            app(\App\Services\PlayerEligibilityService::class)->assertEligible($replacement, $event);
            app(\App\Services\PlayerNumberRequirement::class)->ensure((int) $replacement->id);
            $fee = round((float) $event->entryFee + (float) $team->regions?->region_fee, 2);
            if ($fee <= 0) $fail('No replacement entry fee is payable. Choose a wallet refund instead.');
            $applied = min(round((float) $source->refund_net, 2), $fee);
            $remaining = round($fee - $applied, 2);
            if ($remaining > 0) app(\App\Domain\Teams\Services\ExternalTeamRosterService::class)->assertCanRegister($payer, $event, $team, $replacement);
            $order = $this->ensureOrder($payer, $team, $replacement, $event, $fee);
            $order = $this->reservePayment($order, $applied, $remaining);
            if ($remaining === 0.0) $order = $this->finalizeWalletPayment($order, ['suppress_registration_confirmation' => true]);
            activity('team-payment')->performedOn($source)->causedBy($actor)->withProperties([
                'event_id' => $event->id, 'team_id' => $team->id, 'payer_id' => $payer->id,
                'replacement_order_id' => $order->id, 'replacement_player_id' => $replacement->id,
                'refund_credit_id' => $credits->first()->id, 'amount_applied' => $applied,
                'remaining_amount' => $remaining, 'unused_refund' => round($source->refund_net - $applied, 2),
            ])->log('applied withdrawal refund to replacement checkout');
            return $order;
        });
    }

    public function ensureOrder(User $user, Team $team, Player $player, Event $event, float $total): TeamPaymentOrder
    {
        return FinanceMutationScope::run('payment_state_write', function () use ($user, $team, $player, $event, $total) {
            return DB::transaction(function () use ($user, $team, $player, $event, $total) {
                $lockedTeam = Team::query()->whereKey($team->id)->lockForUpdate()->firstOrFail();
                $this->assertNoReceivedPaymentAwaitingReview((int) $event->id, (int) $team->id, (int) $player->id);
                if ($lockedTeam->noProfile) {
                    $slot = \App\Models\NoProfileTeamPlayer::query()->where('team_id', $lockedTeam->id)
                        ->where('player_profile', $player->id)->lockForUpdate()->get();
                    $linked = $slot->count() === 1 ? TeamPlayer::query()->where('team_id', $lockedTeam->id)
                        ->where('rank', $slot->first()->rank)->lockForUpdate()->get() : collect();
                    if ($linked->count() !== 1 || (int) $linked->first()->player_id !== (int) $player->id) {
                        throw ValidationException::withMessages(['player' => 'The roster profile link changed. Refresh the team before starting checkout.']);
                    }
                }
                $excludedHistoricalOrderIds = TeamSelectionInvitation::query()
                    ->where('team_id', $team->id)
                    ->where('player_id', $player->id)
                    ->where('event_id', $event->id)
                    ->get(['snapshot_json'])
                    ->flatMap(function (TeamSelectionInvitation $invitation): array {
                        $legacy = data_get($invitation->snapshot_json, 'restoration.previous_order_id');
                        $history = data_get($invitation->snapshot_json, 'restoration.previous_order_ids', []);

                        return array_merge(is_array($history) ? $history : [], $legacy ? [$legacy] : []);
                    })
                    ->filter()
                    ->map(fn ($id): int => (int) $id)
                    ->unique()
                    ->all();
                $orders = TeamPaymentOrder::query()
                    ->where('team_id', $team->id)
                    ->forBeneficiary($player->id)
                    ->where('event_id', $event->id)
                    ->lockForUpdate()
                    ->orderByDesc('id')
                    ->get();
                $existing = $orders->first(fn (TeamPaymentOrder $order): bool => $order->withdrawn_at === null && $order->refund_status !== 'completed'
                    && ! in_array((int) $order->id, $excludedHistoricalOrderIds, true));

                if ($existing && $this->expireUnpaidCheckout($existing)) $existing = null;
                if ($existing && (int) $existing->user_id === (int) $user->id && $this->hasUnresolvedPayfastHandoff($existing)) {
                    return $existing;
                }

                if ($existing) {
                    if ($this->hasUnresolvedPayfastHandoff($existing)) {
                        if (\App\Models\TrialParticipation::query()->where('order_id', $existing->id)->exists()) {
                            $this->logBlockedCheckout($existing, 'unresolved_participation_handoff', 'retry');
                            throw ValidationException::withMessages([
                                'payment' => 'This checkout is currently being processed by PayFast. Please try again later.',
                            ]);
                        }
                        if ($existing->payfast_handed_off_at->getTimestamp() < CheckoutExpiryPolicy::cutoff()->getTimestamp()) {
                            $this->logBlockedCheckout($existing, 'expired_handoff_not_safely_released', 'retry');
                            throw ValidationException::withMessages(['payment' => 'This checkout contains payment evidence or an inconsistent lifecycle and cannot be reset automatically.']);
                        }
                        $this->logBlockedCheckout($existing, 'payfast_handoff_inside_checkout_window', 'retry');
                        throw ValidationException::withMessages([
                            'payment' => 'Someone is busy processing a payment. Please wait '.CheckoutExpiryPolicy::MINUTES.' minutes before trying again.',
                        ]);
                    }
                    if ((int) ($existing->pay_status ?? 0) !== 1 && !(bool) ($existing->payfast_paid ?? false)) {
                        if ((int) $existing->user_id !== (int) $user->id) {
                            if (! $this->isWhollyUnpaid($existing)) {
                                $this->logBlockedCheckout($existing, 'payment_evidence_prevents_payer_change', 'retry');
                                throw ValidationException::withMessages([
                                    'payment' => 'This checkout contains payment evidence and cannot be restarted by another payer.',
                                ]);
                            }

                            app(\App\Services\PlayerNumberRequirement::class)->ensure((int) $player->id);
                            $previousPayerId = (int) $existing->user_id;
                            $superseded = $this->closeUnpaidLifecycle($existing, $user);
                            $replacement = TeamPaymentOrder::create([
                                'user_id' => $user->id,
                                'team_id' => $team->id,
                                'player_id' => $player->id,
                                'event_id' => $event->id,
                                'total_amount' => $total,
                                'wallet_reserved' => 0,
                                'payfast_amount_due' => $total,
                                'wallet_debited' => false,
                                'payfast_paid' => false,
                                'pay_status' => false,
                            ]);
                            TeamSelectionInvitation::query()
                                ->where('event_id', $event->id)
                                ->where('team_id', $team->id)
                                ->where('player_id', $player->id)
                                ->where('status', TeamSelectionInvitation::ACCEPTED_PENDING_PAYMENT)
                                ->where('order_id', $superseded->id)
                                ->update(['order_id' => $replacement->id]);
                            activity('team-selection')->performedOn($replacement)->causedBy($user)
                                ->withProperties([
                                    'event_id' => $event->id,
                                    'team_id' => $team->id,
                                    'player_id' => $player->id,
                                    'superseded_order_id' => $superseded->id,
                                    'previous_payer_id' => $previousPayerId,
                                    'replacement_order_id' => $replacement->id,
                                    'amount' => round($total, 2),
                                ])->log('restarted abandoned team checkout for a new payer');

                            return $replacement;
                        }
                        $totalChanged = round((float) $existing->total_amount, 2) !== round($total, 2);
                        $existing->total_amount = $total;
                        if ($totalChanged) {
                            $existing->wallet_reserved = 0;
                            $existing->payfast_amount_due = round($total, 2);
                            $existing->wallet_debited = false;
                        }
                        $existing->save();
                    }

                    return $existing;
                }

                app(\App\Services\PlayerNumberRequirement::class)->ensure((int) $player->id);
                return TeamPaymentOrder::create([
                    'user_id' => $user->id,
                    'team_id' => $team->id,
                    'player_id' => $player->id,
                    'event_id' => $event->id,
                    'total_amount' => $total,
                    'wallet_reserved' => 0,
                    'payfast_amount_due' => $total,
                    'wallet_debited' => false,
                    'payfast_paid' => false,
                    'pay_status' => false,
                ]);
            });
        });
    }

    public function reservePayment(TeamPaymentOrder $order, float $walletApplied, float $remainingAmount): TeamPaymentOrder
    {
        app(UnpaidCheckoutExpiryService::class)->assertAvailable($order);
        if (\App\Models\TrialParticipation::where('order_id', $order->id)->exists()) {
            throw ValidationException::withMessages(['payment' => 'Use the dedicated regional participation checkout.']);
        }
        return DB::transaction(function () use ($order, $walletApplied, $remainingAmount): TeamPaymentOrder {
            if ($order->team_id) {
                Team::withoutGlobalScopes()->lockForUpdate()->findOrFail($order->team_id);
                $this->assertNoReceivedPaymentAwaitingReview((int) $order->event_id, (int) $order->team_id, $order->effective_player_id);
            }
            $locked = TeamPaymentOrder::query()->lockForUpdate()->findOrFail($order->id);
            app(UnpaidCheckoutExpiryService::class)->assertAvailable($locked);
            if ($locked->withdrawn_at !== null) {
                throw new \RuntimeException('This team checkout has been superseded or withdrawn and cannot be changed.');
            }
            if ($this->hasUnresolvedPayfastHandoff($locked)) {
                throw new \RuntimeException('This team checkout is currently being processed by PayFast and cannot be changed.');
            }

            /** @var TeamPaymentOrder $reserved */
            $reserved = $this->paymentOrchestrator->initiatePayment($locked, $walletApplied, $remainingAmount);

            return $reserved;
        });
    }

    public function ensureTrialOrder(\App\Models\TrialParticipation $participation, User $payer): TeamPaymentOrder
    {
        return FinanceMutationScope::run('payment_state_write', function () use ($participation, $payer) {
            $fee = round((float) \App\Models\TrialProgramme::where('event_id', $participation->event_id)->value('participation_fee'), 2);
            abort_unless($fee > 0, 422);
            if ($participation->order_id && $this->expireUnpaidCheckout(TeamPaymentOrder::findOrFail($participation->order_id))) $participation->refresh();
            if ($participation->order_id) {
                $order = TeamPaymentOrder::lockForUpdate()->findOrFail($participation->order_id);
                abort_unless((int) $order->user_id === (int) $payer->id, 403, 'Only the existing payer may resume or cancel this checkout.');
                if ($participation->isPaid()) return $order;
                abort_unless(! $order->withdrawn_at, 422);
                if (! $order->payfast_handed_off_at && $this->isWhollyUnpaid($order) && (float) $order->wallet_reserved === 0.0) {
                    $order->update(['total_amount' => $fee, 'payfast_amount_due' => $fee]);
                }
                return $order;
            }
            app(\App\Services\PlayerNumberRequirement::class)->ensure((int) $participation->player_id);
            return TeamPaymentOrder::create(['user_id' => $payer->id, 'team_id' => null, 'event_id' => $participation->event_id,
                'player_id' => $participation->player_id, 'total_amount' => $fee, 'payfast_amount_due' => $fee,
                'wallet_reserved' => 0, 'payfast_paid' => false, 'wallet_debited' => false, 'pay_status' => false]);
        });
    }

    public function finalizeTrialManualPayment(\App\Models\TrialParticipation $participation, User $actor, string $method, string $reference, ?int $proofId = null): \App\Models\TrialParticipationReceipt
    {
        $this->assertSafeEvidenceReference($reference);
        abort_unless(in_array($method, ['eft', 'manual'], true), 422);
        return DB::transaction(function () use ($participation, $actor, $method, $reference, $proofId) {
            app(\App\Services\InterprovincialTrials\TrialParticipationService::class)->lockForOrder((int)$participation->order_id);
            $participation = \App\Models\TrialParticipation::lockForUpdate()->findOrFail($participation->id);
            $order = TeamPaymentOrder::lockForUpdate()->findOrFail($participation->order_id);
            app(\App\Services\InterprovincialTrials\TrialProgrammeService::class)->authorize($participation->event, $actor);
            app(\App\Services\InterprovincialTrials\TrialParticipationService::class)->assertOrder($order);
            $existing = \App\Models\TrialParticipationReceipt::where('order_id', $order->id)->first();
            if ($existing) {
                abort_unless($proofId === null || ((int) $existing->proof_id === $proofId && $existing->method === $method), 422, 'A different proof already settled this participation checkout.');
                return $existing;
            }
            if (! $this->isWhollyUnpaid($order) || $order->payfast_handed_off_at || (float) $order->wallet_reserved !== 0.0
                || \App\Models\Transaction::where('custom_int5', $order->id)->where('custom_str5', 'TeamOrder')->exists()
                || \App\Models\WalletTransaction::where('source_id', $order->id)->where('source_type', 'team_registration_wallet_payment')->exists()) {
                throw ValidationException::withMessages(['payment' => 'This participation checkout contains settlement evidence.']);
            }
            $fee = round((float) \App\Models\TrialProgramme::where('event_id', $participation->event_id)->value('participation_fee'), 2);
            if ($fee <= 0 || $fee !== round((float) $order->total_amount, 2) || $fee !== round((float) $order->payfast_amount_due, 2)) {
                throw ValidationException::withMessages(['payment' => 'The regional participation fee changed. Refresh the checkout.']);
            }
            if ($proofId !== null) {
                $proof = \App\Models\TrialParticipationProof::lockForUpdate()->findOrFail($proofId);
                abort_unless((int) $proof->participation_id === (int) $participation->id && (int) $proof->order_id === (int) $order->id && (int) $proof->payer_id === (int) $order->user_id && $proof->status === 'pending', 422);
            }
            $receipt = \App\Models\TrialParticipationReceipt::create(['participation_id' => $participation->id, 'order_id' => $order->id, 'event_id' => $order->event_id,
                'amount' => $fee, 'method' => $method, 'reference' => $reference, 'verified_by' => $actor->id, 'proof_id' => $proofId, 'paid_at' => now()]);
            FinanceMutationScope::run(['payment_state_write', 'team_payment_state_write'], function () use ($order, $actor): void {
                $order->update(['pay_status' => true, 'collection_status' => 'paid_privately', 'paid_privately_at' => now(), 'paid_privately_by' => $actor->id, 'payfast_amount_due' => 0]);
            });
            $participation->update(['paid_at' => now()]);
            if (isset($proof)) $proof->update(['status' => 'verified', 'reviewed_by' => $actor->id, 'reviewed_at' => now()]);
            activity('interprovincial-trials')->performedOn($receipt)->causedBy($actor)->withProperties(['order_id' => $order->id, 'method' => $method, 'reference' => $reference, 'amount' => $fee])->log('Regional participation payment received');
            return $receipt;
        });
    }

    public function recordPayfastHandoff(TeamPaymentOrder $order, User $payer, float $amount): TeamPaymentOrder
    {
        if (!TeamPaymentOrder::whereKey($order->id)->where('user_id', $payer->id)->exists()) {
            throw ValidationException::withMessages(['payment' => 'Only the payer may submit this checkout to PayFast.']);
        }
        app(UnpaidCheckoutExpiryService::class)->assertAvailable($order);
        return DB::transaction(function () use ($order, $payer, $amount): TeamPaymentOrder {
            app(\App\Services\InterprovincialTrials\TrialParticipationService::class)->lockForOrder((int)$order->id);
            if ($order->team_id) {
                Team::withoutGlobalScopes()->lockForUpdate()->findOrFail($order->team_id);
                $this->assertNoReceivedPaymentAwaitingReview((int) $order->event_id, (int) $order->team_id, $order->effective_player_id);
            }
            $locked = TeamPaymentOrder::query()->lockForUpdate()->findOrFail($order->id);
            $expected = round((float) $locked->payfast_amount_due, 2);
            if ((int) $locked->user_id !== (int) $payer->id) {
                throw ValidationException::withMessages(['payment' => 'Only the payer may submit this checkout to PayFast.']);
            }
            app(UnpaidCheckoutExpiryService::class)->assertAvailable($locked);
            if ($locked->withdrawn_at !== null || $locked->pay_status || $locked->payfast_paid || $locked->wallet_debited) {
                throw ValidationException::withMessages(['payment' => 'This checkout is no longer available for PayFast submission.']);
            }
            if (! $this->isWhollyUnpaid($locked)) {
                throw ValidationException::withMessages(['payment' => 'This checkout contains settlement evidence and cannot be submitted to PayFast.']);
            }
            if ($expected <= 0 || round($amount, 2) !== $expected) {
                throw ValidationException::withMessages(['payment' => 'The PayFast handoff amount does not match the server-calculated balance.']);
            }
            $participation = \App\Models\TrialParticipation::where('order_id', $locked->id)->first();
            if ($participation) {
                app(\App\Services\InterprovincialTrials\TrialParticipationService::class)->assertOrder($locked);
                $fee = round((float) \App\Models\TrialProgramme::where('event_id', $locked->event_id)->value('participation_fee'), 2);
                if (! $locked->payfast_handed_off_at && ($fee !== round((float) $locked->total_amount, 2) || $expected !== $fee || (float) $locked->wallet_reserved !== 0.0)) {
                    throw ValidationException::withMessages(['payment' => 'The regional participation fee changed. Refresh the checkout before paying.']);
                }
            }
            if ($this->hasUnresolvedPayfastHandoff($locked)) {
                return $locked;
            }
            $locked->forceFill([
                'payfast_handed_off_at' => now(),
            ])->save();

            activity('team-payment')->performedOn($locked)->causedBy($payer)
                ->withProperties([
                    'order_id' => $locked->id,
                    'payer_id' => $payer->id,
                    'amount_due' => $expected,
                    'event_id' => $locked->event_id,
                    'team_id' => $locked->team_id,
                    'player_id' => $locked->player_id,
                    'handed_off_at' => $locked->payfast_handed_off_at?->toIso8601String(),
                ])->log('team checkout handed off to PayFast');

            return $locked->refresh();
        });
    }

    /** A confirmation is bound to the exact unpaid provider attempt, never its successor. */
    public function pendingRestartContext(User $actor, Team $team, Player $player, Event $event): array
    {
        $order = $this->currentPendingRestartOrder($team, $player, $event);
        $this->assertRestartContextAllowed($order, $event);

        return ['order' => (int) $order->id, 'state' => $this->restartState($order), 'actor' => (int) $actor->id];
    }

    public function restartPendingCheckout(User $actor, Team $team, Player $player, Event $event, int $expectedOrderId, string $expectedState): TeamPaymentOrder
    {
        return FinanceMutationScope::run('payment_state_write', function () use ($actor, $team, $player, $event, $expectedOrderId, $expectedState) {
            return DB::transaction(function () use ($actor, $team, $player, $event, $expectedOrderId, $expectedState) {
                $event = Event::query()->lockForUpdate()->findOrFail($event->id);
                $team = Team::query()->lockForUpdate()->findOrFail($team->id);
                $order = $this->currentPendingRestartOrder($team, $player, $event, true);
                if ((int) $order->id !== $expectedOrderId || ! hash_equals($this->restartState($order), $expectedState)) {
                    throw ValidationException::withMessages(['payment' => 'This checkout changed. Refresh the registration before trying again.']);
                }
                $this->assertRestartContextAllowed($order, $event);
                $roster = app(\App\Domain\Teams\Services\ExternalTeamRosterService::class);
                $roster->assertSelectedRole($event, $team, $player);
                app(\App\Services\TeamSelection\TeamSelectionInvitationService::class)->beginRegistration($event->id, $team->id, $player->id, $actor);
                $roster->assertCanRegister($actor, $event, $team, $player);
                if ((int) $order->user_id === (int) $actor->id) {
                    return $order;
                }
                $total = round((float) $event->entryFee + (float) $team->regions?->region_fee, 2);

                return $this->restartUnresolvedCheckout($order, $actor, $total);
            }, 3);
        });
    }

    private function currentPendingRestartOrder(Team $team, Player $player, Event $event, bool $lock = false): TeamPaymentOrder
    {
        $query = TeamPaymentOrder::query()->where('event_id', $event->id)->where('team_id', $team->id)
            ->forBeneficiary($player->id)->whereNull('withdrawn_at')
            ->where(fn ($query) => $query->whereNull('refund_status')->orWhere('refund_status', '!=', 'completed'));
        if ($lock) $query->lockForUpdate();
        $orders = $query->get();
        if ($orders->count() !== 1 || (int) $orders->first()->player_id !== (int) $player->id) {
            throw ValidationException::withMessages(['payment' => 'This checkout changed. Refresh the registration before trying again.']);
        }

        return $orders->first();
    }

    private function assertRestartContextAllowed(TeamPaymentOrder $order, Event $event): void
    {
        if ($event->isInterprovincialTrials() || \App\Models\TrialParticipation::query()->where('order_id', $order->id)->exists()) {
            throw ValidationException::withMessages(['payment' => 'Use the dedicated regional participation checkout.']);
        }
        $this->assertPayfastHandoffMayBeReleased($order);
    }

    private function restartState(TeamPaymentOrder $order): string
    {
        return hash('sha256', json_encode($order->getRawOriginal(), JSON_THROW_ON_ERROR));
    }

    private function restartUnresolvedCheckout(TeamPaymentOrder $order, User $payer, float $total): TeamPaymentOrder
    {
        $this->assertPayfastHandoffMayBeReleased($order);
        app(\App\Services\PlayerNumberRequirement::class)->ensure((int) $order->effective_player_id);
        if (\App\Models\Transaction::query()->where('custom_str5', 'TeamOrder')
            ->where('custom_int5', $order->id)->lockForUpdate()->get()->isNotEmpty()
            || \App\Models\WalletTransaction::query()->where('source_type', 'team_registration_wallet_payment')
                ->where('source_id', $order->id)->lockForUpdate()->get()->isNotEmpty()) {
            throw ValidationException::withMessages(['payment' => 'This checkout contains payment evidence and cannot be restarted.']);
        }
        $snapshot = [
            'event_id' => (int) $order->event_id,
            'team_id' => (int) $order->team_id,
            'player_id' => (int) $order->player_id,
            'payer_id' => (int) $order->user_id,
            'expected_provider_amount' => round((float) $order->payfast_amount_due, 2),
            'reserved_wallet_amount' => round((float) $order->wallet_reserved, 2),
            'handed_off_at' => $order->payfast_handed_off_at->toIso8601String(),
        ];
        // The previous provider attempt can still settle. Retain its immutable
        // amount and identity separately from the released local reservation.
        FinanceMutationScope::run('payment_state_write', function () use ($order): void {
            $order->forceFill(['payfast_handed_off_at' => null])->save();
        });
        $superseded = $this->closeUnpaidLifecycle($order, $payer);
        $replacement = TeamPaymentOrder::create([
            'user_id' => $payer->id, 'team_id' => $order->team_id,
            'player_id' => $order->player_id, 'event_id' => $order->event_id,
            'total_amount' => $total, 'wallet_reserved' => 0,
            'payfast_amount_due' => $total, 'wallet_debited' => false,
            'payfast_paid' => false, 'pay_status' => false,
        ]);
        TeamSelectionInvitation::query()->where('event_id', $order->event_id)
            ->where('team_id', $order->team_id)->where('player_id', $order->player_id)
            ->where('status', TeamSelectionInvitation::ACCEPTED_PENDING_PAYMENT)
            ->where('order_id', $superseded->id)->update(['order_id' => $replacement->id]);
        activity('team-payment')->performedOn($superseded)->causedBy($payer)
            ->withProperties($snapshot + ['replacement_order_id' => $replacement->id])
            ->log('superseded unresolved team PayFast checkout');

        return $replacement;
    }

    /** Record a delayed charge against its original payer, never as roster coverage. */
    public function recordSupersededPayfastReceipt(TeamPaymentOrder $order, array $data): bool
    {
        return FinanceMutationScope::run('payment_state_write', function () use ($order, $data): bool {
            return DB::transaction(function () use ($order, $data): bool {
                $locked = TeamPaymentOrder::query()->lockForUpdate()->findOrFail($order->id);
                $audit = \Spatie\Activitylog\Models\Activity::query()
                    ->where('subject_type', $locked->getMorphClass())->where('subject_id', $locked->id)
                    ->where('description', 'superseded unresolved team PayFast checkout')->first();
                if (! $audit) {
                    return false;
                }
                $snapshot = $audit->properties;
                $providerId = trim((string) ($data['pf_payment_id'] ?? ''));
                if (! $locked->withdrawn_at || ($data['payment_status'] ?? '') !== 'COMPLETE'
                    || $providerId === '' || ($data['custom_str5'] ?? '') !== 'TeamOrder'
                    || (string) ($data['custom_int5'] ?? '') !== (string) $locked->id
                    || (string) ($data['custom_int4'] ?? '') !== (string) $snapshot['payer_id']
                    || (string) ($data['custom_int3'] ?? '') !== (string) $snapshot['event_id']
                    || (string) ($data['custom_int2'] ?? '') !== (string) $snapshot['player_id']
                    || round((float) ($data['amount_gross'] ?? 0), 2) !== (float) $snapshot['expected_provider_amount']) {
                    throw new \RuntimeException('Superseded PayFast receipt does not match its original handoff.');
                }
                $receipt = \App\Models\Transaction::query()->where('pf_payment_id', $providerId)->lockForUpdate()->first();
                if ($receipt) {
                    if ($receipt->custom_str5 !== 'TeamOrder' || (int) $receipt->custom_int5 !== (int) $locked->id
                        || round((float) $receipt->amount_gross, 2) !== (float) $snapshot['expected_provider_amount']) {
                        throw new \RuntimeException('PayFast receipt already belongs to another payment.');
                    }
                    return true;
                }
                app(PaymentTransactionService::class)->record(array_replace($data, ['cape_tennis_fee' => 0]), $locked);
                // pay_status remains false: released wallet funds must never be
                // debited by a late callback or counted as a completed entry.
                $locked->forceFill(['collection_status' => 'reconciliation_required'])->save();
                activity('team-payment')->performedOn($locked)
                    ->withProperties(['pf_payment_id' => $providerId,
                        'amount' => (float) $snapshot['expected_provider_amount'],
                        'payer_id' => (int) $snapshot['payer_id'],
                        'replacement_order_id' => (int) $snapshot['replacement_order_id']])
                    ->log('superseded team PayFast charge requires reconciliation');

                return true;
            });
        });
    }

    private function assertNoReceivedPaymentAwaitingReview(int $eventId, int $teamId, int $playerId): void
    {
        if (TeamPaymentOrder::where('event_id', $eventId)->where('team_id', $teamId)->forBeneficiary($playerId)
            ->where('collection_status', 'reconciliation_required')->lockForUpdate()->exists()) {
            throw ValidationException::withMessages(['payment' => 'Payment received and awaiting review. Do not pay again.']);
        }
    }

    /** Called inside the locked, fully validated operator reconciliation transaction. */
    public function completeReconciledExpiredPayment(TeamPaymentOrder $order, \App\Models\Transaction $receipt, User $actor, string $reason): TeamPaymentOrder
    {
        abort_unless($actor->hasRole('super-user') && FinanceMutationScope::allows('late_team_reconciliation') && DB::transactionLevel() > 0, 403);
        return FinanceMutationScope::run(['payment_state_write', 'team_payment_state_write'], function () use ($order, $receipt, $actor, $reason) {
            $originalWithdrawal = $order->withdrawn_at?->toIso8601String();
            $order->forceFill(['withdrawn_at' => null, 'withdrawn_by' => null, 'payfast_amount_due' => (float) $receipt->amount_gross, 'collection_status' => 'paid'])->save();
            $finalized = $this->finalizePayment($order, ['payment_method' => 'payfast', 'pf_payment_id' => (string) $receipt->pf_payment_id,
                'payfast_amount_received' => (float) $receipt->amount_gross, 'suppress_registration_confirmation' => true]);
            foreach (\App\Models\NoProfileTeamPlayer::where('team_id', $order->team_id)->where('player_profile', $order->player_id)->lockForUpdate()->get() as $slot) {
                $slot->update(['pay_status' => 1]);
            }
            $originalCapeFee = $receipt->cape_tennis_fee;
            app(PaymentTransactionService::class)->classifyReconciledTeamReceipt($receipt, $finalized);
            activity('team-payment')->performedOn($finalized)->causedBy($actor)->withProperties([
                'pf_payment_id' => (string) $receipt->pf_payment_id, 'receipt_id' => $receipt->id,
                'amount' => (float) $receipt->amount_gross, 'payer_id' => (int) $order->user_id,
                'event_id' => (int) $order->event_id, 'team_id' => (int) $order->team_id, 'player_id' => (int) $order->player_id,
                'original_expiry_withdrawn_at' => $originalWithdrawal, 'reason' => trim($reason),
                'original_cape_tennis_fee' => $originalCapeFee, 'reconciled_cape_tennis_fee' => $receipt->cape_tennis_fee,
                'new_charge' => false, 'wallet_debit' => false, 'confirmation_sent' => false,
            ])->log(TeamLatePaymentReconciliationService::AUDIT);
            return $finalized;
        });
    }

    public function finalizePayment(TeamPaymentOrder $order, array $context = []): TeamPaymentOrder
    {
        if (strtolower((string) ($context['payment_method'] ?? '')) === 'wallet') app(UnpaidCheckoutExpiryService::class)->assertAvailable($order);
        return DB::transaction(function () use ($order, $context): TeamPaymentOrder {
            app(\App\Services\InterprovincialTrials\TrialParticipationService::class)->lockForOrder((int)$order->id);
            $locked = TeamPaymentOrder::query()->lockForUpdate()->findOrFail($order->id);
            if (strtolower((string) ($context['payment_method'] ?? '')) === 'wallet') app(UnpaidCheckoutExpiryService::class)->assertAvailable($locked);
            if (\App\Models\TrialParticipation::where('order_id', $locked->id)->exists()
                && (! array_key_exists('payfast_amount_received', $context) || ($context['payment_method'] ?? '') !== 'payfast' || (float) $locked->wallet_reserved !== 0.0 || empty($context['pf_payment_id']))) {
                throw ValidationException::withMessages(['payment' => 'Regional participation requires a verified PayFast result or recorded manual receipt.']);
            }
            if ($locked->withdrawn_at !== null) {
                throw new \RuntimeException('This team checkout has been superseded or withdrawn and cannot be paid.');
            }
            /** @var TeamPaymentOrder $finalized */
            $finalized = $this->paymentOrchestrator->finalizePayment($locked, $context);
            $participation = \App\Models\TrialParticipation::where('order_id', $finalized->id)->first();
            if ($participation) {
                app(\App\Services\InterprovincialTrials\TrialParticipationService::class)->assertOrder($finalized);
                $participation->update(['paid_at' => $participation->paid_at ?? now()]);
            }
            $this->markPlayerPaid($finalized);
            app(\App\Services\TeamSelection\TeamSelectionInvitationService::class)->confirmPaidOrder($finalized);

            return $finalized;
        });
    }

    public function finalizeWalletPayment(TeamPaymentOrder $order, array $context = []): TeamPaymentOrder
    {
        app(UnpaidCheckoutExpiryService::class)->assertAvailable($order);
        return DB::transaction(function () use ($order, $context) {
            if ($order->team_id) {
                Team::withoutGlobalScopes()->lockForUpdate()->findOrFail($order->team_id);
                $this->assertNoReceivedPaymentAwaitingReview((int) $order->event_id, (int) $order->team_id, $order->effective_player_id);
            }
            $locked = TeamPaymentOrder::query()->lockForUpdate()->findOrFail($order->id);
            app(UnpaidCheckoutExpiryService::class)->assertAvailable($locked);
            $total = round((float) $locked->total_amount, 2);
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

    public function markPlayerPaid(TeamPaymentOrder $order): ?TeamPlayer
    {
        return FinanceMutationScope::run('team_payment_state_write', function () use ($order) {
            return DB::transaction(function () use ($order) {
                $order = TeamPaymentOrder::query()->lockForUpdate()->findOrFail($order->id);
                $teamPlayer = TeamPlayer::query()
                    ->where('team_id', $order->team_id)
                    ->where('player_id', $order->effective_player_id)
                    ->lockForUpdate()
                    ->first();

                if (!$teamPlayer) {
                    return null;
                }

                $teamPlayer->pay_status = 1;
                $teamPlayer->save();

                return $teamPlayer;
            });
        });
    }

    public function clearPlayerPayment(TeamPaymentOrder $order, bool $clearSlot = false): ?TeamPlayer
    {
        return FinanceMutationScope::run('team_payment_state_write', function () use ($order, $clearSlot) {
            return DB::transaction(function () use ($order, $clearSlot) {
                $order = TeamPaymentOrder::query()->lockForUpdate()->findOrFail($order->id);
                $teamPlayer = TeamPlayer::query()
                    ->where('team_id', $order->team_id)
                    ->where('player_id', $order->effective_player_id)
                    ->lockForUpdate()
                    ->first();

                if (!$teamPlayer) {
                    return null;
                }

                if ($clearSlot) {
                    $teamPlayer->player_id = 0;
                }

                $teamPlayer->pay_status = 0;
                $teamPlayer->save();

                return $teamPlayer;
            });
        });
    }

    public function createUnpaidTeamPlayerSlot(Team $team, Player $player, int $rank): TeamPlayer
    {
        return FinanceMutationScope::run('team_payment_state_write', function () use ($team, $player, $rank) {
            return DB::transaction(function () use ($team, $player, $rank) {
                Team::query()->whereKey($team->id)->lockForUpdate()->firstOrFail();
                if ($rank < 1 || TeamPlayer::query()->where('team_id', $team->id)->where('rank', $rank)->lockForUpdate()->get()->isNotEmpty()) {
                    throw ValidationException::withMessages(['player_id' => 'This roster position changed. Refresh the team before linking the profile.']);
                }

                return TeamPlayer::create(['team_id' => $team->id, 'player_id' => $player->id, 'rank' => $rank, 'pay_status' => 0]);
            });
        });
    }

    public function updateTeamPlayerSlot(TeamPlayer $teamPlayer, array $attributes): TeamPlayer
    {
        return FinanceMutationScope::run('team_payment_state_write', function () use ($teamPlayer, $attributes) {
            return DB::transaction(function () use ($teamPlayer, $attributes) {
                $locked = TeamPlayer::query()->lockForUpdate()->findOrFail($teamPlayer->id);
                $locked->fill($attributes);
                $locked->save();

                return $locked;
            });
        });
    }

    public function recordWithdrawal(TeamPaymentOrder $order, ?User $actor): TeamPaymentOrder
    {
        return $this->recordWithdrawalState($order, $actor, true);
    }

    /** Unpaid cancellation/expiry closes a checkout without withdrawing a participant. */
    private function recordWithdrawalState(TeamPaymentOrder $order, ?User $actor, bool $participantWithdrawal): TeamPaymentOrder
    {
        return FinanceMutationScope::run('team_payment_state_write', function () use ($order, $actor, $participantWithdrawal) {
            return DB::transaction(function () use ($order, $actor, $participantWithdrawal) {
                app(\App\Services\InterprovincialTrials\TrialParticipationService::class)->lockForOrder((int)$order->id);
            $locked = TeamPaymentOrder::query()->lockForUpdate()->findOrFail($order->id);
                if ($participantWithdrawal) $locked->event->assertWithdrawalAllowedFor($actor);
                if ($locked->effective_player_id !== $order->effective_player_id) {
                    throw ValidationException::withMessages(['payment' => 'Payment coverage changed. Refresh before withdrawing this player.']);
                }

                if ($this->hasUnresolvedPayfastHandoff($locked)) {
                    throw ValidationException::withMessages([
                        'payment' => 'A checkout currently with PayFast cannot be withdrawn locally.',
                    ]);
                }

                if (! $locked->withdrawn_at) {
                    $locked->withdrawn_at = now();
                    $locked->withdrawn_by = $actor?->id;
                    $locked->save();
                }

                return $locked;
            });
        });
    }

    public function cancelPayment(TeamPaymentOrder $order): TeamPaymentOrder
    {
        /** @var TeamPaymentOrder $cancelled */
        $cancelled = $this->paymentOrchestrator->cancelPayment($order);

        return $cancelled;
    }

    public function expireUnpaidCheckout(TeamPaymentOrder $order): bool
    {
        return DB::transaction(function () use ($order): bool {
            app(\App\Services\InterprovincialTrials\TrialParticipationService::class)->lockForOrder((int) $order->id);
            $locked = TeamPaymentOrder::lockForUpdate()->findOrFail($order->id);
            // Repeated scans of already closed checkouts are not blocked retry attempts.
            if (!CheckoutExpiryPolicy::isExpired($locked) || $locked->withdrawn_at) return false;
            if (!$this->isWhollyUnpaid($locked)) return $this->logBlockedCheckout($locked, 'payment_or_lifecycle_evidence');
            if (\App\Models\TrialParticipationReceipt::where('order_id', $locked->id)->exists()) return $this->logBlockedCheckout($locked, 'participation_receipt');
            if (\App\Models\TrialParticipationProof::where('order_id', $locked->id)->whereIn('status', ['pending', 'verified'])->exists()) return $this->logBlockedCheckout($locked, 'pending_or_verified_eft_proof');
            if (\App\Models\Transaction::where('custom_int5', $locked->id)->where('custom_str5', 'TeamOrder')->lockForUpdate()->exists()) return $this->logBlockedCheckout($locked, 'provider_transaction');
            if (\App\Models\WalletTransaction::where('source_id', $locked->id)->where('source_type', 'team_registration_wallet_payment')->lockForUpdate()->exists()) return $this->logBlockedCheckout($locked, 'wallet_transaction');
            try {
                if ($locked->payfast_handed_off_at) $this->assertPayfastHandoffMayBeReleased($locked);
                else $this->assertUnpaidRosterCheckoutMayBeReset($locked);
            }
            catch (ValidationException $exception) { return $this->logBlockedCheckout($locked, 'inconsistent_amounts_or_lifecycle'); }
            $team = $locked->team;
            if (!$locked->team_id && !\App\Models\TrialParticipation::where('order_id', $locked->id)->exists()) return $this->logBlockedCheckout($locked, 'missing_participation');
            if ($locked->team_id) {
                if (!$team) return $this->logBlockedCheckout($locked, 'missing_team');
                // Regional tournament teams have no category; their event membership is
                // established by event_regions. An explicit category must still match.
                $belongsToEvent = $team->category_event_id
                    ? (int) $team->category?->event_id === (int) $locked->event_id
                    : DB::table('event_regions')->where('region_id', $team->region_id)->where('event_id', $locked->event_id)->exists();
                if (!$belongsToEvent) return $this->logBlockedCheckout($locked, 'team_event_mismatch');
            }
            $slot = $locked->team_id ? \App\Models\TeamPlayer::withoutGlobalScopes()->where('team_id', $locked->team_id)
                ->where('player_id', $locked->effective_player_id)->lockForUpdate()->first() : null;
            if ($locked->team_id && !$slot) return $this->logBlockedCheckout($locked, 'missing_roster_slot');
            if ($slot?->pay_status) return $this->logBlockedCheckout($locked, 'roster_slot_paid');
            $invitations = \App\Models\TeamSelectionInvitation::where('order_id', $locked->id)->lockForUpdate()->get();
            if ($invitations->contains(fn ($invitation) => (int) $invitation->event_id !== (int) $locked->event_id
                || (int) $invitation->team_id !== (int) $locked->team_id || (int) $invitation->player_id !== $locked->effective_player_id
                || (int) $invitation->selectionImport?->event_id !== (int) $locked->event_id
                || $invitation->status !== \App\Models\TeamSelectionInvitation::ACCEPTED_PENDING_PAYMENT)) return $this->logBlockedCheckout($locked, 'invitation_lifecycle_mismatch');
            app(ExpiredPayfastHandoffService::class)->retain($locked);
            $this->assertUnpaidRosterCheckoutMayBeReset($locked);
            $cancelled = $this->closeUnpaidLifecycle($locked, null);
            app(\App\Services\TeamSelection\TeamSelectionInvitationService::class)->resetExpiredCheckout($cancelled);
            app(\App\Services\InterprovincialTrials\TrialParticipationService::class)->resetExpiredCheckout($cancelled);
            activity('team-payment')->performedOn($cancelled)->withProperties(['timeout_minutes' => CheckoutExpiryPolicy::MINUTES, 'payer_id' => $locked->user_id])
                ->log('Unpaid team checkout expired; reservation released');
            return true;
        }, 3);
    }

    /** Application logs survive a surrounding failed checkout transaction. Never log provider payloads or contacts. */
    private function logBlockedCheckout(TeamPaymentOrder $order, string $reason, string $operation = 'expiry'): bool
    {
        $evidence = [];
        foreach (['pay_status', 'payfast_paid', 'wallet_debited', 'withdrawn_at', 'withdrawn_by',
            'payfast_pf_payment_id', 'payfast_raw_data', 'paid_privately_at', 'collection_status',
            'refund_status', 'refunded_at', 'refund_gross', 'refund_fee', 'refund_net', 'refund_method',
            'refund_waived_at', 'refund_waived_by', 'refund_waiver_reason'] as $field) {
            if (!empty($order->{$field}) && !in_array($order->{$field}, ['0.00', 'none'], true)) $evidence[] = $field;
        }
        Log::warning('Team checkout blocked', [
            'occurred_at' => now()->toIso8601String(), 'operation' => $operation, 'reason' => $reason,
            'order_id' => (int) $order->id, 'event_id' => (int) $order->event_id,
            'team_id' => $order->team_id, 'player_id' => $order->effective_player_id,
            'payer_id' => (int) $order->user_id, 'actor_id' => auth()->id(),
            'checkout_created_at' => $order->created_at?->toIso8601String(),
            'payfast_handed_off_at' => $order->payfast_handed_off_at?->toIso8601String(),
            'timeout_minutes' => CheckoutExpiryPolicy::MINUTES,
            'total_amount' => round((float) $order->total_amount, 2),
            'wallet_reserved' => round((float) $order->wallet_reserved, 2),
            'payfast_amount_due' => round((float) $order->payfast_amount_due, 2),
            'evidence_fields' => $evidence,
        ]);

        return false;
    }

    public function closeUnpaidLifecycle(TeamPaymentOrder $order, ?User $actor): TeamPaymentOrder
    {
        return DB::transaction(function () use ($order, $actor): TeamPaymentOrder {
            app(\App\Services\InterprovincialTrials\TrialParticipationService::class)->lockForOrder((int)$order->id);
            $locked = TeamPaymentOrder::query()->lockForUpdate()->findOrFail($order->id);

            if ($locked->payfast_handed_off_at !== null) {
                throw ValidationException::withMessages([
                    'payment' => 'A checkout handed off to PayFast cannot be closed locally.',
                ]);
            }

            if ($locked->withdrawn_at) {
                return $locked;
            }

            if ($locked->pay_status || $locked->payfast_paid || $locked->wallet_debited) {
                throw ValidationException::withMessages([
                    'payment' => 'A paid or debited team checkout cannot be closed as an unpaid lifecycle.',
                ]);
            }

            $cancelled = $this->cancelPayment($locked);

            return $this->recordWithdrawalState($cancelled, $actor, false);
        });
    }

    public function isFullyRefundedWithdrawnRosterCheckout(TeamPaymentOrder $order): bool
    {
        $total = (int) round((float) $order->total_amount * 100);
        $gross = (int) round((float) $order->refund_gross * 100);
        $fee = (int) round((float) $order->refund_fee * 100);
        $net = (int) round((float) $order->refund_net * 100);

        return $order->withdrawn_at !== null && $order->pay_status
            && $order->refund_status === 'completed' && $order->refunded_at !== null
            && $total > 0 && $gross === $total && $fee >= 0 && $net >= 0 && $fee + $net === $gross
            && (float) $order->wallet_reserved === 0.0
            && $order->collection_status !== 'reconciliation_required'
            && blank($order->refund_waived_at) && blank($order->refund_waived_by) && blank($order->refund_waiver_reason);
    }

    public function assertUnpaidRosterCheckoutMayBeReset(TeamPaymentOrder $order): void
    {
        $total = round((float) $order->total_amount, 2);
        $reserved = round((float) $order->wallet_reserved, 2);
        $due = round((float) $order->payfast_amount_due, 2);
        if (! $this->isWhollyUnpaid($order, $order->withdrawn_at !== null)
            || $order->payfast_handed_off_at !== null
            || \App\Models\Transaction::query()->where('custom_int5', $order->id)->where('custom_str5', 'TeamOrder')->lockForUpdate()->get()->isNotEmpty()
            || \App\Models\WalletTransaction::query()->where('source_id', $order->id)->where('source_type', 'team_registration_wallet_payment')->lockForUpdate()->get()->isNotEmpty()
            || $total < 0 || $reserved < 0 || $reserved > $total
            || ($order->withdrawn_at !== null && $reserved !== 0.0)
            || ($due !== round($total - $reserved, 2) && ! ($due === 0.0 && $reserved === 0.0))) {
            throw ValidationException::withMessages([
                'player_id' => 'This checkout has payment or settlement evidence and cannot be reset.',
            ]);
        }
    }

    public function assertUnpaidRosterCheckoutMayBeClosed(TeamPaymentOrder $order): void
    {
        $total = round((float) $order->total_amount, 2);
        $due = round((float) $order->payfast_amount_due, 2);
        if (! $this->isWhollyUnpaid($order, $order->withdrawn_at !== null)
            || (float) $order->wallet_reserved !== 0.0 || $order->payfast_handed_off_at !== null
            || $total < 0 || ($due !== 0.0 && $due !== $total)) {
            throw ValidationException::withMessages([
                'player_id' => 'The previous player has checkout or settlement evidence that cannot be closed during roster alignment.',
            ]);
        }
    }

    private function isWhollyUnpaid(TeamPaymentOrder $order, bool $allowWithdrawn = false): bool
    {
        return ! $order->pay_status
            && ! $order->payfast_paid
            && ! $order->wallet_debited
            && ($allowWithdrawn || blank($order->withdrawn_at))
            && ($allowWithdrawn || blank($order->withdrawn_by))
            && blank($order->payfast_pf_payment_id)
            && blank($order->payfast_raw_data)
            && blank($order->paid_privately_at)
            && blank($order->collection_status)
            && ! $order->hasRefund()
            && $order->refunded_at === null
            && round((float) $order->refund_gross, 2) === 0.0
            && round((float) $order->refund_fee, 2) === 0.0
            && round((float) $order->refund_net, 2) === 0.0
            && blank($order->refund_method)
            && blank($order->refund_waived_at)
            && blank($order->refund_waived_by)
            && blank($order->refund_waiver_reason);
    }

    public function assertPayfastHandoffMayBeReleased(TeamPaymentOrder $order): void
    {
        $total = round((float) $order->total_amount, 2);
        $reserved = round((float) $order->wallet_reserved, 2);
        $due = round((float) $order->payfast_amount_due, 2);
        if (! $this->hasUnresolvedPayfastHandoff($order)) {
            throw ValidationException::withMessages(['payment' => 'This team order has no unresolved PayFast handoff.']);
        }
        if ($total <= 0 || $due <= 0 || $reserved < 0 || round($reserved + $due, 2) !== $total
            || ! $this->isWhollyUnpaid($order)) {
            throw ValidationException::withMessages([
                'payment' => 'This team order contains settlement or lifecycle evidence and cannot be released.',
            ]);
        }
    }

    public function releaseUnresolvedPayfastHandoff(TeamPaymentOrder $order, User $operator, string $evidenceReference): TeamPaymentOrder
    {
        $this->assertSafeEvidenceReference($evidenceReference);

        return DB::transaction(function () use ($order, $operator, $evidenceReference): TeamPaymentOrder {
            $locked = TeamPaymentOrder::query()->lockForUpdate()->findOrFail($order->id);
            $authorizedOperator = User::query()->find($operator->id);
            if (! $authorizedOperator?->hasRole('super-user')) {
                throw ValidationException::withMessages(['operator' => 'An existing super-user operator is required.']);
            }
            $this->assertPayfastHandoffMayBeReleased($locked);
            $walletReserved = round((float) $locked->wallet_reserved, 2);
            $payfastDue = round((float) $locked->payfast_amount_due, 2);

            $locked->forceFill(['payfast_handed_off_at' => null])->save();

            activity('team-payment')->performedOn($locked)->causedBy($authorizedOperator)
                ->withProperties([
                    'order_id' => $locked->id,
                    'operator_id' => $authorizedOperator->id,
                    'evidence_reference' => $evidenceReference,
                    'wallet_reserved' => $walletReserved,
                    'payfast_amount_due' => $payfastDue,
                ])->log('supervised unresolved PayFast handoff released');

            return $locked->refresh();
        });
    }

    private function assertSafeEvidenceReference(string $evidenceReference): void
    {
        if (! preg_match('/^[A-Za-z0-9][A-Za-z0-9._:\/-]{2,119}$/', $evidenceReference)) {
            throw ValidationException::withMessages([
                'payment' => 'A safe 3-120 character provider evidence/reference is required.',
            ]);
        }
    }

    public function hasUnresolvedPayfastHandoff(TeamPaymentOrder $order): bool
    {
        return $order->payfast_handed_off_at !== null
            && ! $order->pay_status
            && ! $order->payfast_paid
            && ! $order->wallet_debited;
    }

    public function undoInvitationPrivatePayment(TeamSelectionInvitation $invitation, User $actor, int $expectedOrderId, int $expectedPlayerId, int $expectedRank, string $reason): void
    {
        abort_unless($actor->hasRole('super-user'), 403);
        FinanceMutationScope::run('team_payment_state_write', function () use ($invitation, $actor, $expectedOrderId, $expectedPlayerId, $expectedRank, $reason): void {
            DB::transaction(function () use ($invitation, $actor, $expectedOrderId, $expectedPlayerId, $expectedRank, $reason): void {
                $event = Event::lockForUpdate()->findOrFail($invitation->event_id);
                $import = \App\Models\TeamSelectionImport::lockForUpdate()->findOrFail($invitation->import_id);
                $team = Team::withoutGlobalScopes()->lockForUpdate()->findOrFail($invitation->team_id);
                $selected = TeamSelectionInvitation::lockForUpdate()->findOrFail($invitation->id);
                $order = TeamPaymentOrder::lockForUpdate()->findOrFail($expectedOrderId);
                $slots = TeamPlayer::withoutGlobalScopes()->where('team_id', $team->id)->where('rank', $expectedRank)->lockForUpdate()->get();
                $importedSlots = \App\Models\NoProfileTeamPlayer::where('team_id', $team->id)->where('rank', $expectedRank)->lockForUpdate()->get();
                $fail = fn (string $message) => throw ValidationException::withMessages(['private_payment' => $message]);
                if ($expectedRank < 1 || trim($reason) === '' || ! in_array($import->status, ['draft', 'sent'], true)
                    || \App\Models\TeamSelectionImport::where('event_id', $event->id)->where('region_id', $import->region_id)->where('id', '>', $import->id)->exists()
                    || (int) $import->event_id !== (int) $event->id || (int) $selected->event_id !== (int) $event->id
                    || (int) $selected->import_id !== (int) $import->id || (int) $selected->region_id !== (int) $import->region_id
                    || (int) $team->region_id !== (int) $import->region_id || ! $team->category()->where('event_id', $event->id)->exists()
                    || (int) $selected->team_id !== (int) $team->id || (int) $selected->player_id !== $expectedPlayerId || (int) $selected->roster_rank !== $expectedRank
                    || $selected->status !== TeamSelectionInvitation::PAID_CONFIRMED || (int) $selected->order_id !== $expectedOrderId
                    || (int) $order->event_id !== (int) $event->id || (int) $order->team_id !== (int) $team->id
                    || (int) $order->player_id !== $expectedPlayerId || $order->effective_player_id !== $expectedPlayerId
                    || $order->collection_status !== 'paid_privately' || ! $order->pay_status
                    || $slots->count() !== 1 || (int) $slots->first()->player_id !== $expectedPlayerId || (int) $slots->first()->pay_status !== 1) {
                    $fail('Only a matching current private payment mark can be corrected. Refresh the player before trying again.');
                }
                if ($order->withdrawn_at || $order->withdrawn_by || $order->hasRefund() || $order->refunded_at
                    || $order->refund_waived_at || $order->refund_waived_by || filled($order->refund_waiver_reason)
                    || (float) $order->refund_gross !== 0.0 || (float) $order->refund_fee !== 0.0 || (float) $order->refund_net !== 0.0 || filled($order->refund_method)
                    || $order->wallet_debited || $order->payfast_paid || $order->payfast_handed_off_at || filled($order->payfast_pf_payment_id) || filled($order->payfast_raw_data)
                    || (float) $order->wallet_reserved !== 0.0 || (float) $order->payfast_amount_due !== 0.0
                    || \App\Models\WalletTransaction::where('source_type', 'team_registration_wallet_payment')->where('source_id', $order->id)->exists()
                    || \App\Models\Transaction::where('custom_str5', 'TeamOrder')->where('custom_int5', $order->id)->exists()
                    || DB::table('team_payment_transfers')->where('order_id', $order->id)->exists()
                    || \App\Models\TrialParticipation::where('order_id', $order->id)->exists()
                    || TeamPaymentOrder::where('event_id', $event->id)->where('team_id', $team->id)->forPlayerHistory([$expectedPlayerId])
                        ->whereKeyNot($order->id)->whereNull('withdrawn_at')->lockForUpdate()->exists()) {
                    $fail('Payment, refund, withdrawal or transfer evidence prevents undoing this private collection mark.');
                }
                if (\App\Models\CategoryEventRegistration::withTrashed()->whereHas('categoryEvent', fn ($query) => $query->where('event_id', $event->id))
                        ->whereHas('registration.players', fn ($query) => $query->where('players.id', $expectedPlayerId))->exists()
                    || \App\Models\TeamFixturePlayer::whereHas('fixture.draw', fn ($query) => $query->where('event_id', $event->id))
                        ->where(fn ($query) => $query->where('team1_id', $expectedPlayerId)->orWhere('team2_id', $expectedPlayerId)
                            ->orWhereIn('team1_no_profile_id', $importedSlots->pluck('id'))->orWhereIn('team2_no_profile_id', $importedSlots->pluck('id')))->exists()) {
                    $fail('Existing draw, fixture or registration participation must be resolved before correcting this mark.');
                }
                if (($team->noProfile && ($importedSlots->count() !== 1 || (int) $importedSlots->first()->player_profile !== $expectedPlayerId || (int) $importedSlots->first()->pay_status !== 1))
                    || (! $team->noProfile && $importedSlots->isNotEmpty())) $fail('The imported and linked roster payment states do not agree.');
                $amount = round((float) $event->entryFee + (float) \App\Models\TeamRegion::find($team->region_id)?->region_fee, 2);
                if ($amount < 0) $fail('The server-calculated registration amount is invalid.');
                activity('team-selection')->performedOn($selected)->causedBy($actor)->withProperties([
                    'event_id' => $event->id, 'team_id' => $team->id, 'player_id' => $expectedPlayerId, 'order_id' => $order->id,
                    'reason' => trim($reason), 'original_order' => $order->getAttributes(), 'original_invitation_status' => $selected->status,
                    'original_invitation_paid_at' => $selected->paid_at?->toIso8601String(), 'new_amount_due' => $amount,
                ])->log('super user corrected private team payment mark to unpaid');
                $order->forceFill(['pay_status' => false, 'collection_status' => null, 'paid_privately_at' => null, 'paid_privately_by' => null,
                    'total_amount' => $amount, 'payfast_amount_due' => $amount])->save();
                $selected->update(['status' => TeamSelectionInvitation::ACCEPTED_PENDING_PAYMENT, 'paid_at' => null]);
                $this->updateTeamPlayerSlot($slots->first(), ['pay_status' => 0]);
                foreach ($importedSlots as $slot) $slot->update(['pay_status' => 0]);
            });
        });
    }

    public function assertVerifiedTeamPayfastSettlement(TeamPaymentOrder $order): void
    {
        $receipts = \App\Models\Transaction::where('custom_str5', 'TeamOrder')->where('custom_int5', $order->id)->lockForUpdate()->get();
        $debits = \App\Models\WalletTransaction::where('source_type', 'team_registration_wallet_payment')->where('source_id', $order->id)->lockForUpdate()->get();
        $walletGross = round((float) $order->wallet_reserved, 2);
        $providerGross = round((float) $order->payfast_amount_due, 2);
        $receipt = $receipts->count() === 1 ? $receipts->first() : null;
        $walletValid = $walletGross === 0.0 ? ! $order->wallet_debited && $debits->isEmpty()
            : $order->wallet_debited && $debits->count() === 1 && $debits->first()->type === 'debit'
                && round((float) $debits->first()->amount, 2) === $walletGross
                && $order->user && $order->user->wallet()->whereKey($debits->first()->wallet_id)->exists();
        if (! $order->pay_status || ! $order->payfast_paid || $order->collection_status === 'paid_privately'
            || $providerGross <= 0 || $walletGross < 0 || ! $walletValid || ! $receipt
            || blank($order->payfast_pf_payment_id) || $receipt->pf_payment_id !== $order->payfast_pf_payment_id
            || (filled($receipt->payment_status) && $receipt->payment_status !== 'COMPLETE')
            || round((float) $receipt->amount_gross, 2) !== $providerGross
            || (int) $receipt->custom_int2 !== (int) $order->player_id || (int) $receipt->custom_int3 !== (int) $order->event_id
            || (int) $receipt->custom_int4 !== (int) $order->user_id
            || round($walletGross + $providerGross, 2) !== round((float) $order->total_amount, 2)
            || $this->hasUnresolvedPayfastHandoff($order)) {
            throw ValidationException::withMessages(['cash_refund' => 'Exact verified PayFast and wallet settlement evidence is required before recording a cash refund.']);
        }
    }

    public function recordInvitationCashRefund(TeamSelectionInvitation $invitation, User $actor, int $expectedOrderId, int $expectedPlayerId, int $expectedRank, string $reference, string $reason, string $disposition, string $expectedFingerprint, bool $deadlineOverride = false, string $overrideReason = ''): void
    {
        abort_unless($actor->hasRole('super-user'), 403);
        DB::transaction(function () use ($invitation, $actor, $expectedOrderId, $expectedPlayerId, $expectedRank, $reference, $reason, $disposition, $expectedFingerprint, $deadlineOverride, $overrideReason): void {
            $event = app(\App\Services\TeamDrawAdaptationService::class)->lockEvent((int) $invitation->event_id);
            $import = \App\Models\TeamSelectionImport::lockForUpdate()->findOrFail($invitation->import_id);
            $team = Team::withoutGlobalScopes()->lockForUpdate()->findOrFail($invitation->team_id);
            $selected = TeamSelectionInvitation::lockForUpdate()->findOrFail($invitation->id);
            $order = TeamPaymentOrder::lockForUpdate()->findOrFail($expectedOrderId);
            $fail = fn (string $message) => throw ValidationException::withMessages(['cash_refund' => $message]);
            if ($expectedRank < 1 || trim($reference) === '' || trim($reason) === ''
                || (int) $selected->event_id !== (int) $event->id || (int) $import->event_id !== (int) $event->id
                || (int) $selected->import_id !== (int) $import->id || (int) $selected->team_id !== (int) $team->id
                || (int) $selected->region_id !== (int) $import->region_id || (int) $team->region_id !== (int) $import->region_id
                || ! $team->category()->where('event_id', $event->id)->exists()
                || ! in_array($disposition, ['remove', 'keep'], true) || (int) $selected->player_id !== $expectedPlayerId
                || (int) $order->event_id !== (int) $event->id || (int) $order->team_id !== (int) $team->id
                || $order->effective_player_id !== $expectedPlayerId) $fail('This payment no longer matches the selected event, team and player.');
            if ($order->refund_status === 'completed' && (($disposition === 'remove' && $selected->status === TeamSelectionInvitation::WITHDRAWN
                && (int) $selected->vacated_roster_rank === $expectedRank && (int) $selected->order_id === $expectedOrderId)
                || ($disposition === 'keep' && $selected->status === TeamSelectionInvitation::ACCEPTED_PENDING_PAYMENT && (int) $selected->roster_rank === $expectedRank
                    && ! $selected->order_id && in_array($expectedOrderId, data_get($selected->snapshot_json, 'restoration.previous_order_ids', []), true)))) {
                app(\App\Domain\Refunds\Services\RefundExecutionService::class)->recordTeamCashRefund($order, $actor, $reference, $reason, $disposition, $deadlineOverride, $overrideReason);
                return;
            }
            if (! in_array($import->status, ['draft', 'sent'], true)
                || \App\Models\TeamSelectionImport::where('event_id', $event->id)->where('region_id', $import->region_id)->where('id', '>', $import->id)->exists()
                || $selected->status !== TeamSelectionInvitation::PAID_CONFIRMED || (int) $selected->roster_rank !== $expectedRank || (int) $selected->order_id !== $expectedOrderId
                || $order->withdrawn_at || $order->hasRefund() || $order->refunded_at || $order->refund_waived_at || $order->refund_waived_by
                || filled($order->refund_waiver_reason) || filled($order->refund_method)
                || (float) $order->refund_gross !== 0.0 || (float) $order->refund_fee !== 0.0 || (float) $order->refund_net !== 0.0
                || \App\Models\TrialParticipation::where('order_id', $order->id)->exists()
                || DB::table('trial_provider_refund_attempts')->where('order_id', $order->id)->exists()) $fail('Only a current settled team payment without withdrawal or refund history can be recorded as a cash refund.');
            $this->assertVerifiedTeamPayfastSettlement($order);
            $amounts = app(\App\Domain\Refunds\Services\TeamRefundCalculator::class)->calculate($order);
            if (! hash_equals(self::cashRefundFingerprint($order, $amounts), $expectedFingerprint)) $fail('The displayed refund calculation changed. Refresh and confirm the current cash amount.');
            if (now()->gt($event->withdrawalCloseAt()) && (! $deadlineOverride || trim($overrideReason) === '')) $fail('The refund deadline has passed. Explicitly confirm the super-admin deadline override and provide its reason.');
            if ($amounts['net'] <= 0) $fail('The standard withdrawal calculation has no refundable amount.');
            $mirrors = TeamPlayer::withoutGlobalScopes()->where('team_id', $team->id)->where('rank', $expectedRank)->lockForUpdate()->get();
            $imported = \App\Models\NoProfileTeamPlayer::where('team_id', $team->id)->where('rank', $expectedRank)->lockForUpdate()->get();
            if ($mirrors->count() !== 1 || (int) $mirrors->first()->player_id !== $expectedPlayerId || (int) $mirrors->first()->pay_status !== 1
                || ($team->noProfile && ($imported->count() !== 1 || (int) $imported->first()->player_profile !== $expectedPlayerId || (int) $imported->first()->pay_status !== 1))
                || (! $team->noProfile && $imported->isNotEmpty())) $fail('The selected player and paid roster position no longer agree.');
            $originalMirror = $mirrors->first()->getAttributes();
            $originalImported = $imported->map->getAttributes()->all();
            $activeSelected = TeamSelectionInvitation::where('import_id', $import->id)->where('team_id', $team->id)->where('player_id', $expectedPlayerId)
                ->whereIn('status', [TeamSelectionInvitation::INVITED, TeamSelectionInvitation::ACCEPTED_PENDING_PAYMENT, TeamSelectionInvitation::PAID_CONFIRMED])
                ->where('roster_rank', '>', 0)->lockForUpdate()->get();
            if ($activeSelected->count() !== 1 || (int) $activeSelected->first()->id !== (int) $selected->id) $fail('The active selected invitation identity is inconsistent. Refresh before recording a cash refund.');
            if ($disposition === 'keep') {
                $requested = app(\App\Domain\Finance\Services\RefundRequestService::class)->requestSelectedTeamCashRefund($order, $selected, $actor, $reference, $reason, 'keep', $deadlineOverride, $overrideReason);
                app(\App\Domain\Refunds\Services\RefundExecutionService::class)->recordTeamCashRefund($requested, $actor, $reference, $reason, 'keep', $deadlineOverride, $overrideReason);
                $previous = collect(data_get($selected->snapshot_json, 'restoration.previous_order_ids', []))->push($order->id)->unique()->values()->all();
                $selected->update(['status' => TeamSelectionInvitation::ACCEPTED_PENDING_PAYMENT, 'order_id' => null, 'paid_at' => null,
                    'snapshot_json' => array_replace_recursive($selected->snapshot_json ?? [], ['restoration' => ['previous_order_ids' => $previous, 'fresh_registration_required' => true]])]);
                $this->updateTeamPlayerSlot($mirrors->first(), ['pay_status' => 0]);
                foreach ($imported as $slot) $slot->update(['pay_status' => 0]);
                activity('team-selection')->performedOn($selected)->causedBy($actor)->withProperties([
                    'order_id' => $order->id, 'original_roster_rank' => $expectedRank, 'original_roster_mirror' => $originalMirror,
                    'original_imported_slots' => $originalImported, 'disposition' => 'keep', 'fresh_registration_required' => true,
                ])->log('super user retained selected player unpaid after recorded cash refund');
                return;
            }
            if (\App\Models\CategoryEventRegistration::withTrashed()->whereHas('categoryEvent', fn ($query) => $query->where('event_id', $event->id))
                ->whereHas('registration.players', fn ($query) => $query->where('players.id', $expectedPlayerId))->exists()) $fail('Resolve existing individual registration participation before a team cash refund.');
            $fixtures = \App\Models\TeamFixturePlayer::whereHas('fixture.draw', fn ($query) => $query->where('event_id', $event->id))
                ->where(fn ($query) => $query->where('team1_id', $expectedPlayerId)->orWhere('team2_id', $expectedPlayerId)
                    ->orWhereIn('team1_no_profile_id', $imported->pluck('id'))->orWhereIn('team2_no_profile_id', $imported->pluck('id')))->lockForUpdate()->get();
            $fixtureChanges = [];
            $otherRoster = TeamPlayer::withoutGlobalScopes()->where('team_id', '!=', $team->id)->where('player_id', $expectedPlayerId)
                ->whereHas('team.category', fn ($query) => $query->where('event_id', $event->id))->lockForUpdate()->exists();
            foreach ($fixtures as $fixturePlayer) {
                $fixture = \App\Models\TeamFixture::without('fixturePlayers')->lockForUpdate()->findOrFail($fixturePlayer->team_fixture_id);
                $tie = $fixture->team_tie_id ? \App\Models\TeamTie::lockForUpdate()->findOrFail($fixture->team_tie_id) : null;
                $changes = [];
                foreach ([1 => 'home_team_id', 2 => 'away_team_id'] as $side => $teamColumn) {
                    $playerColumn = 'team'.$side.'_id';
                    $importedColumn = 'team'.$side.'_no_profile_id';
                    if ($imported->contains('id', $fixturePlayer->$importedColumn)) $changes[$importedColumn] = null;
                    if ((int) $fixturePlayer->$playerColumn !== $expectedPlayerId) continue;
                    if ($tie && (int) $tie->$teamColumn !== (int) $team->id) continue;
                    if (! $tie && $otherRoster) $fail('A legacy fixture cannot identify which team this shared player represents. Resolve that fixture before recording a cash refund.');
                    $changes[$playerColumn] = null;
                }
                if ($changes !== [] && ($fixture->fixtureResults()->lockForUpdate()->exists() || (int) $fixture->match_status === 2
                    || $tie?->status === \App\Models\TeamTie::STATUS_COMPLETED)) $fail('Completed fixture participation must be resolved before recording this cash refund.');
                $fixtureChanges[$fixturePlayer->id] = $changes;
            }
            $withdrawn = $this->recordWithdrawal($order, $actor);
            foreach ($fixtures as $fixturePlayer) {
                if ($fixtureChanges[$fixturePlayer->id] !== []) $fixturePlayer->update($fixtureChanges[$fixturePlayer->id]);
            }
            $this->updateTeamPlayerSlot($mirrors->first(), ['player_id' => 0, 'pay_status' => 0]);
            foreach ($imported as $slot) $slot->delete();
            activity('team-selection')->performedOn($selected)->causedBy($actor)->withProperties([
                'order_id' => $order->id, 'original_roster_rank' => $expectedRank, 'original_roster_mirror' => $originalMirror,
                'original_imported_slots' => $originalImported, 'automatic_replacement' => false, 'disposition' => 'remove',
            ])->log('super user withdrew selected player for recorded cash refund');
            app(\App\Services\TeamSelection\TeamSelectionInvitationService::class)->markWithdrawn($event->id, $team->id, $expectedPlayerId, $actor, allowAutomaticReplacement: false);
            $requested = app(\App\Domain\Finance\Services\RefundRequestService::class)->requestSelectedTeamCashRefund($withdrawn, $selected->fresh(), $actor, $reference, $reason, 'remove', $deadlineOverride, $overrideReason);
            app(\App\Domain\Refunds\Services\RefundExecutionService::class)->recordTeamCashRefund($requested, $actor, $reference, $reason, 'remove', $deadlineOverride, $overrideReason);
            app(\App\Services\TeamWithdrawalNotificationService::class)->completed($team, \App\Models\Player::findOrFail($expectedPlayerId), $event, $actor, $withdrawn);
        });
    }

    public static function cashRefundFingerprint(TeamPaymentOrder $order, array $amounts): string
    {
        return hash('sha256', implode('|', [$order->id, $order->user_id, $order->effective_player_id,
            number_format($amounts['gross'], 2, '.', ''), number_format($amounts['fee'], 2, '.', ''), number_format($amounts['net'], 2, '.', '')]));
    }

    public function markInvitationPaidPrivately(TeamSelectionInvitation $invitation, User $actor): TeamSelectionInvitation
    {
        return FinanceMutationScope::run('team_payment_state_write', function () use ($invitation, $actor) {
            return DB::transaction(function () use ($invitation, $actor) {
                $locked = TeamSelectionInvitation::query()->lockForUpdate()->findOrFail($invitation->id);
                $import = $locked->selectionImport()->with('source')->lockForUpdate()->firstOrFail();
                $team = Team::query()->with(['category', 'regions'])->lockForUpdate()->findOrFail($locked->team_id);
                $player = Player::query()->with(['user', 'users'])->lockForUpdate()->findOrFail($locked->player_id);
                $slot = TeamPlayer::withoutGlobalScopes()->where('team_id', $team->id)
                    ->where('rank', $locked->roster_rank)->lockForUpdate()->first();

                $scopeMatches = (int) $locked->event_id === (int) $import->event_id
                    && (int) $locked->region_id === (int) $import->region_id
                    && (int) $team->region_id === (int) $locked->region_id
                    && (int) $team->category?->event_id === (int) $locked->event_id
                    && (int) $import->source?->event_id === (int) $locked->event_id
                    && (int) $import->source?->region_id === (int) $locked->region_id
                    && $locked->roster_rank !== null
                    && $slot
                    && (int) $slot->player_id === (int) $locked->player_id;

                if (! $scopeMatches) {
                    throw ValidationException::withMessages(['payment' => 'The invitation does not match an active event, region, team and roster place.']);
                }

                if ($locked->status === TeamSelectionInvitation::PAID_CONFIRMED) {
                    $existing = $locked->order_id
                        ? TeamPaymentOrder::query()->lockForUpdate()->find($locked->order_id)
                        : null;
                    if ($existing?->collection_status === 'paid_privately'
                        && (int) $existing->pay_status === 1
                        && (int) $slot->pay_status === 1) {
                        return $locked;
                    }

                    throw ValidationException::withMessages(['payment' => 'This invitation is already paid through another payment path.']);
                }

                if (! in_array($locked->status, [TeamSelectionInvitation::INVITED, TeamSelectionInvitation::ACCEPTED_PENDING_PAYMENT], true)) {
                    throw ValidationException::withMessages(['payment' => 'Only an active invited or payment-pending player can be marked paid privately.']);
                }

                app(\App\Services\PlayerNumberRequirement::class)->ensure((int) $player->id);
                $order = $locked->order_id
                    ? TeamPaymentOrder::query()->lockForUpdate()->findOrFail($locked->order_id)
                    : null;
                if ($order?->payfast_handed_off_at !== null) {
                    throw ValidationException::withMessages([
                        'payment' => 'A checkout handed off to PayFast cannot be marked paid privately.',
                    ]);
                }
                $associatedUserIds = collect([$player->userId])->merge($player->users->pluck('id'))
                    ->filter()->map(fn ($id): int => (int) $id)->unique()->values();
                $payer = $order
                    ? User::query()->find($order->user_id)
                    : ($associatedUserIds->count() === 1 ? User::query()->find($associatedUserIds->first()) : null);

                if (! $payer || ($order && (! $associatedUserIds->contains((int) $order->user_id)
                    || (int) $order->event_id !== (int) $locked->event_id
                    || (int) $order->team_id !== (int) $locked->team_id
                    || $order->effective_player_id !== (int) $locked->player_id))) {
                    throw ValidationException::withMessages(['payment' => 'A single canonical payer and matching checkout are required.']);
                }

                if ($order && ($order->withdrawn_at !== null
                    || $order->withdrawn_by !== null
                    || $order->hasRefund()
                    || $order->refunded_at !== null
                    || (float) $order->refund_gross !== 0.0
                    || (float) $order->refund_fee !== 0.0
                    || (float) $order->refund_net !== 0.0
                    || filled($order->refund_method)
                    || $order->refund_waived_at !== null
                    || $order->refund_waived_by !== null
                    || filled($order->refund_waiver_reason))) {
                    throw ValidationException::withMessages(['payment' => 'A withdrawn or refunded checkout is historical evidence and cannot be marked paid privately.']);
                }

                if ($order && ($order->pay_status || $order->payfast_paid || $order->wallet_debited)) {
                    throw ValidationException::withMessages(['payment' => 'This checkout is already recorded as paid and must be reconciled instead.']);
                }

                $event = Event::query()->lockForUpdate()->findOrFail($locked->event_id);
                $total = round((float) $event->entryFee + (float) $team->regions?->region_fee, 2);
                if ($total < 0) {
                    throw ValidationException::withMessages(['payment' => 'The server-calculated registration amount is invalid.']);
                }

                if (! $order) {
                    $order = $this->ensureOrder($payer, $team, $player, $event, $total);
                    $order = TeamPaymentOrder::query()->lockForUpdate()->findOrFail($order->id);
                }

                $this->paymentOrchestrator->cancelPayment($order);
                $order = TeamPaymentOrder::query()->lockForUpdate()->findOrFail($order->id);
                $order->forceFill([
                    'user_id' => $payer->id,
                    'total_amount' => $total,
                    'wallet_reserved' => 0,
                    'payfast_amount_due' => 0,
                    'wallet_debited' => false,
                    'payfast_paid' => false,
                    'pay_status' => true,
                    'collection_status' => 'paid_privately',
                    'paid_privately_at' => now(),
                    'paid_privately_by' => $actor->id,
                ])->save();

                $slot->pay_status = 1;
                $slot->save();
                $locked->forceFill([
                    'order_id' => $order->id,
                    'status' => TeamSelectionInvitation::PAID_CONFIRMED,
                    'paid_at' => now(),
                ])->save();

                activity('team-selection')->performedOn($locked)->causedBy($actor)
                    ->withProperties([
                        'event_id' => $locked->event_id,
                        'region_id' => $locked->region_id,
                        'team_id' => $locked->team_id,
                        'player_id' => $locked->player_id,
                        'order_id' => $order->id,
                        'amount' => $total,
                        'collection_status' => 'paid_privately',
                        'reconciled_payment' => false,
                    ])->log('team selection invitation marked paid privately by manager');

                return $locked->refresh();
            });
        });
    }
}
