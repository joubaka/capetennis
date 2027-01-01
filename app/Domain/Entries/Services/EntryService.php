<?php

declare(strict_types=1);

namespace App\Domain\Entries\Services;

use App\Domain\Entries\Events\EntryCreated;
use App\Domain\Entries\Events\EntryLocked;
use App\Domain\Entries\Events\EntryTransferred;
use App\Domain\Entries\Events\EntryUnlocked;
use App\Domain\Entries\Events\EntryWithdrawn;
use App\Domain\Entries\StateMachine\EntryStateMachine;
use App\Models\CategoryEvent;
use App\Models\CategoryEventRegistration;
use App\Models\Draw;
use App\Models\PlayerRegistration;
use App\Models\Registration;
use App\Models\User;
use App\Support\FinanceMutationScope;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Canonical entry service for Cape Tennis.
 *
 * All entry mutations should route through this class.
 * Existing controllers act as adapters and delegate here.
 *
 * Responsibilities:
 *  - create entry (admin + frontend paths)
 *  - validate eligibility (via EntryEligibilityService)
 *  - add / remove player from a category
 *  - withdraw entry
 *  - lock / unlock category
 *  - transfer (move) entry between categories
 *  - enforce deadlines and draw-lock rules
 *  - dispatch domain events (after commit)
 */
class EntryService
{
    /** Create the pending camp purchase under the event/division locks held by checkout. */
    public function createCampCheckoutItem(\App\Models\RegistrationOrder $order, CategoryEvent $division, int $playerId, User $payer, ?string $choice): \App\Models\RegistrationOrderItems
    {
        abort_unless(DB::transactionLevel() > 0 && (int) $order->user_id === (int) $payer->id && ! $order->pay_status, 403);
        $camp = app(\App\Services\Camps\CampParticipation::class);
        $snapshot = $camp->quote($division, $choice);
        abort_unless($snapshot, 422, 'This camp has no participation choices.');
        try { $this->eligibility->assertCanRegister($division, $playerId); }
        catch (\RuntimeException $exception) { throw ValidationException::withMessages(['camp_option' => $exception->getMessage()]); }
        app(\App\Services\PlayerNumberRequirement::class)->ensure($playerId);
        $camp->assertNoOtherCheckout($division, $playerId, (int) $payer->id);
        app(\App\Services\Camps\CampAdmission::class)->assertAvailable($division, $playerId);
        app(\App\Services\DivisionCapacityService::class)->assertAvailable($division);
        $registration = Registration::create([]);
        $item = new \App\Models\RegistrationOrderItems();
        $item->forceFill(['order_id' => $order->id, 'category_event_id' => $division->id, 'registration_id' => $registration->id,
            'player_id' => $playerId, 'user_id' => $payer->id, 'item_price' => $snapshot['fee_cents'] / 100,
            'camp_participation' => $snapshot])->save();
        $registration->players()->syncWithoutDetaching([$playerId]);
        $registration->categoryEvents()->syncWithoutDetaching([$division->id => ['payment_status_id' => 0,
            'user_id' => $payer->id, 'refund_status' => CategoryEventRegistration::REFUND_NOT_REFUNDED]]);

        return $item;
    }

    public function finishAdminWalletCorrection(CategoryEventRegistration $entry, User $actor): void
    {
        abort_unless($actor->fresh()->hasRole('super-user') && DB::transactionLevel() > 0
            && FinanceMutationScope::allows('admin_entry_wallet_correction'), 403);
        abort_unless($entry->status === 'active' && $entry->payment_method === 'wallet'
            && $entry->wallet_transaction_id && (int) $entry->payment_status_id === 1, 422);
        FinanceMutationScope::run('registration_payment_state_write', fn () => $entry->update(['admin_payment_status' => null]));
    }

    /** Exact operator-reviewed correction, independent of withdrawal/refund workflows. */
    public function correctPrivateTrialAdminEntry(User $actor, array $ids, string $reason, bool $noFundsCollected, ?string $confirmation = null): array
    {
        return app(PrivateTrialAdminEntryCorrectionService::class)->run($actor, $ids, $reason, $noFundsCollected, $confirmation);
    }

    /** Only the correction service may retire this operational entry; preserve its paid/private snapshots. */
    public function retireErroneousPrivateTrialEntry(CategoryEventRegistration $entry, User $actor): void
    {
        abort_unless($actor->hasRole('super-user') && DB::transactionLevel() > 0
            && FinanceMutationScope::allows('private_trial_admin_correction'), 403);
        abort_unless(!$entry->trashed() && $entry->status === 'active' && $entry->admin_payment_status === 'paid'
            && (int) $entry->payment_status_id === 1 && !$entry->withdrawn_at && !$entry->refunded_at
            && !$entry->pf_transaction_id && !$entry->wallet_transaction_id, 422);
        if ($this->registrationHasCompetitionHistory((int) $entry->registration_id)
            || DB::table('draw_registrations')->where('registration_id', $entry->registration_id)->exists()) {
            throw ValidationException::withMessages(['correction' => 'Competition participation prevents this administrative correction.']);
        }
        $entry->forceFill(['status' => 'cancelled_admin_error'])->save();
        $entry->delete();
    }
    public function correctIndividualBeneficiary(User $actor, int $orderId, int $targetPlayerId, string $reason, ?string $confirmation = null): array
    {
        return app(IndividualBeneficiaryCorrectionService::class)->run($actor, $orderId, $targetPlayerId, $reason, $confirmation);
    }

    /** Explicit reviewed recovery of an ordinary unpaid entry removed by automatic expiry. */
    public function restoreReconciledLateIndividualEntry(CategoryEventRegistration $entry, User $actor): void
    {
        abort_unless($actor->fresh()->hasRole('super-user') && DB::transactionLevel() > 0
            && FinanceMutationScope::allows('individual_payfast_reconciliation'), 403);
        abort_unless($entry->trashed() && $entry->status === 'active' && ! $entry->withdrawn_at && ! $entry->payment_status_id
            && ! $entry->pf_transaction_id && ! $entry->wallet_transaction_id && ! $entry->refunded_at
            && $entry->admin_payment_status !== 'paid', 422);
        $entry->restore();
    }

    /** Only the reviewed original-order reconciliation may restore this exact row. */
    public function restoreReconciledExpiredEntry(CategoryEventRegistration $entry, User $actor): void
    {
        abort_unless($actor->fresh()->hasRole('super-user') && DB::transactionLevel() > 0
            && FinanceMutationScope::allows('individual_payfast_reconciliation'), 403);
        abort_unless($entry->trashed() && $entry->status === 'pending_checkout' && ! $entry->withdrawn_at && ! $entry->payment_status_id
            && ! $entry->pf_transaction_id && ! $entry->wallet_transaction_id && ! $entry->refunded_at, 422);
        $entry->restore();
        $entry->update(['status' => 'pending_checkout']);
    }

    /** Preview or archive one explicitly identified, unused zero-money admin test. */
    public function archiveFreeTestHistory(User $actor, array $ids, string $reason, string $evidence, ?string $fingerprint = null): array
    {
        return app(FreeTestEntryArchiveService::class)->run($actor, $ids, $reason, $evidence, $fingerprint);
    }

    public function __construct(
        private EntryEligibilityService $eligibility,
        private EntryStateMachine $stateMachine,
    ) {}

    // -----------------------------------------------------------------------
    // CREATE ENTRY (admin path — bypasses payment flow)
    // -----------------------------------------------------------------------

    /**
     * Add a player to a category as an admin entry (no payment required).
     *
     * @param  CategoryEvent  $categoryEvent
     * @param  int            $playerId
     * @param  User           $actingUser
     * @return CategoryEventRegistration
     *
     * @throws \RuntimeException  if category is locked or eligibility fails
     */
    public function removeUnpaidCheckoutEntries(\App\Models\RegistrationOrder $order): void
    {
        DB::transaction(function () use ($order): void {
            $locked = \App\Models\RegistrationOrder::lockForUpdate()->findOrFail($order->id);
            abort_unless($locked->status === 'cancelled' && !$locked->pay_status && !$locked->payfast_paid
                && !$locked->wallet_debited && !$locked->payfast_handed_off_at && (float) $locked->wallet_reserved === 0.0, 422);
            foreach ($locked->items as $item) {
                $entry = CategoryEventRegistration::where('registration_id', $item->registration_id)
                    ->where('category_event_id', $item->category_event_id)->lockForUpdate()->first();
                if (!$entry) continue;
                abort_unless((int) $entry->user_id === (int) $locked->user_id
                    && (int) $item->user_id === (int) $locked->user_id
                    && !$entry->payment_status_id && !$entry->pf_transaction_id && !$entry->wallet_transaction_id
                    && !$entry->withdrawn_at && !$entry->refunded_at && $entry->admin_payment_status !== 'paid'
                    && ($entry->refund_status === null || in_array($entry->refund_status, CategoryEventRegistration::NO_REFUND_STATUSES, true))
                    && !in_array($entry->status, ['withdrawn', 'withdrawn_pending_refund', 'withdrawn_refunded'], true), 422);
                $entry->delete();
            }
        });
    }

    public function addPlayerAsAdmin(
        CategoryEvent $categoryEvent,
        int $playerId,
        User $actingUser,
        string $collectionStatus = 'unpaid'
    ): CategoryEventRegistration {
        if (! in_array($collectionStatus, ['unpaid', 'paid_privately'], true)) {
            throw ValidationException::withMessages([
                'collection_status' => 'The collection status must be unpaid or paid privately.',
            ]);
        }

        return DB::transaction(function () use ($categoryEvent, $playerId, $actingUser, $collectionStatus) {
            app(\App\Services\Camps\CampAdmission::class)->lockEvents([(int) $categoryEvent->event_id]);
            // Serialize category mutations before checking for an existing active entry.
            $lockedCategoryEvent = CategoryEvent::query()
                ->whereKey($categoryEvent->getKey())
                ->lockForUpdate()
                ->firstOrFail();

            $this->eligibility->assertCanAddAdmin($lockedCategoryEvent, $playerId, $actingUser, $collectionStatus === 'paid_privately');
            app(\App\Services\PlayerNumberRequirement::class)->ensure($playerId);
            if ($lockedCategoryEvent->event->isInterprovincialTrials() && (float) $lockedCategoryEvent->event->entryFee > 0 && $collectionStatus !== 'paid_privately') {
                throw ValidationException::withMessages(['collection_status' => 'Receive and record the Trials payment before creating a paid administrative entry, or use the nominee checkout.']);
            }

            app(\App\Services\DivisionCapacityService::class)->assertAvailable($lockedCategoryEvent);
            app(\App\Services\Camps\CampAdmission::class)->assertAvailable($lockedCategoryEvent, $playerId);
            $adminPaymentStatus = $collectionStatus === 'paid_privately' ? 'paid' : 'unpaid';
            $capeTennisFee = $lockedCategoryEvent->registrationCapeTennisFee();
            // A draw-only entrant keeps its registration identity when becoming
            // a category entry, so existing starting positions and results survive.
            $registration = $this->drawOnlyRegistration($lockedCategoryEvent, $playerId);
            if (! $registration) {
                $registration = Registration::create([]);
                PlayerRegistration::create([
                    'player_id'       => $playerId,
                    'registration_id' => $registration->id,
                ]);
            }

            /** @var CategoryEventRegistration $entry */
            $entry = FinanceMutationScope::run('registration_payment_state_write', fn () => $lockedCategoryEvent->categoryEventRegistrations()->create([
                'registration_id'   => $registration->id,
                'user_id'           => $actingUser->id,
                'status'            => 'active',
                'payment_status_id' => 1,
                'admin_payment_status' => $adminPaymentStatus,
            ]));

            $adminTransaction = [
                'created_at'        => now(),
                'updated_at'        => now(),
                'transaction_type'  => 'Registration',
                'amount_gross'      => 0.00,
                'amount_net'        => 0.00,
                'amount_fee'        => 0.00,
                'cape_tennis_fee'   => $capeTennisFee,
                'event_id'          => $lockedCategoryEvent->event_id,
                'player_id'         => $playerId,
                'category_event_id' => $lockedCategoryEvent->id,
                'pf_payment_id'     => null,
                'is_test'           => 0,
                'item_name'         => 'Admin Entry',
                'custom_int3'       => $lockedCategoryEvent->event_id,
                'custom_int4'       => $actingUser->id,
                'custom_str1'       => optional($lockedCategoryEvent->category)->name,
                'custom_str3'       => optional($lockedCategoryEvent->event)->name,
            ];
            if (Schema::hasColumn('transactions_pf', 'registration_id')) {
                $adminTransaction['registration_id'] = $registration->id;
            }
            DB::table('transactions_pf')->insert($adminTransaction);

            activity('registration')
                ->performedOn($entry)
                ->causedBy($actingUser)
                ->withProperties([
                    'entry_source' => 'admin_offline',
                    'collection_status' => $collectionStatus,
                    'canonical_payment_status_id' => 1,
                    'transaction_amount' => 0,
                    'operational_note_only' => true,
                    'reconciled_payment' => false,
                    'financial_amount_recorded' => false,
                ])
                ->log('Player registered offline by admin (private collection not reconciled)');

            Log::info('[EntryService] Admin entry created', [
                'category_event_id' => $lockedCategoryEvent->id,
                'player_id'         => $playerId,
                'entry_id'          => $entry->id,
                'actor'             => $actingUser->id,
                'collection_status' => $collectionStatus,
            ]);

            DB::afterCommit(fn () => event(new EntryCreated($entry, $actingUser, 'admin')));

            return $entry;
        });
    }

    private function drawOnlyRegistration(CategoryEvent $categoryEvent, int $playerId): ?Registration
    {
        $candidates = Registration::query()->whereDoesntHave('categoryEvents')
            ->whereHas('players', fn ($q) => $q->whereKey($playerId))
            ->has('players', '=', 1)->orderBy('id')->cursor();
        foreach ($candidates as $registration) {
            $owned = Draw::query()->where('event_id', $categoryEvent->event_id)
                ->where('category_event_id', $categoryEvent->id)
                ->whereHas('flexibleMonrad', fn ($q) => $q->whereJsonContains('draft->additional_registration_ids', $registration->id))
                ->exists();
            if ($owned) return $registration;
        }
        return null;
    }

    /**
     * Update only the non-reconciled private-collection note for an admin-created entry.
     * The canonical paid state stays unchanged so draws and event eligibility
     * continue to treat the registration as a normal paid entry. This note is
     * operational metadata and is not evidence that money was reconciled.
     */
    public function setAdminPaymentStatus(
        CategoryEventRegistration $entry,
        bool $paid,
        User $actingUser
    ): CategoryEventRegistration {
        $newStatus = $paid ? 'paid' : 'unpaid';

        return DB::transaction(function () use ($entry, $actingUser, $newStatus) {
            /** @var CategoryEventRegistration $lockedEntry */
            $lockedEntry = CategoryEventRegistration::query()
                ->whereKey($entry->getKey())
                ->lockForUpdate()
                ->firstOrFail();

            if (! $lockedEntry->isAdminEntry()) {
                throw new \RuntimeException('Only admin-created entries have a private collection note.');
            }

            $previousStatus = $lockedEntry->admin_payment_status;

            if ($previousStatus === $newStatus) {
                return $lockedEntry;
            }

            $lockedEntry->update(['admin_payment_status' => $newStatus]);

            activity('registration')
                ->performedOn($lockedEntry)
                ->causedBy($actingUser)
                ->withProperties([
                    'admin_payment_status_from' => $previousStatus,
                    'admin_payment_status_to' => $newStatus,
                    'canonical_payment_status_id' => $lockedEntry->payment_status_id,
                    'operational_note_only' => true,
                    'reconciled_payment' => false,
                    'financial_amount_recorded' => false,
                ])
                ->log("Admin entry private collection note marked {$newStatus} (not reconciled)");

            Log::info('[EntryService] Admin entry private collection note updated', [
                'entry_id' => $lockedEntry->id,
                'from' => $previousStatus,
                'to' => $newStatus,
                'actor' => $actingUser->id,
                'reconciled_payment' => false,
            ]);

            return $lockedEntry->refresh();
        });
    }

    // -----------------------------------------------------------------------
    // REMOVE PLAYER (admin path)
    // -----------------------------------------------------------------------

    /**
     * Remove a player from a category (admin path).
     * Sets withdrawn_at; does NOT process a financial refund.
     *
     * @throws \RuntimeException  if category is locked
     */
    public function removePlayer(
        CategoryEvent $categoryEvent,
        Registration $registration,
        User $actingUser
    ): void {
        if ($categoryEvent->isLocked()) {
            throw new \RuntimeException('Category is locked — cannot remove player.');
        }

        DB::transaction(function () use ($categoryEvent, $registration, $actingUser) {
            // HOTFIX 4: Set status='withdrawn' so scopeActive() correctly excludes this player.
            // Previously only withdrawn_at was set, leaving the player visible in active queries.
            $categoryEvent->categoryEventRegistrations()
                ->where('registration_id', $registration->id)
                ->update([
                    'status'       => 'withdrawn',
                    'withdrawn_at' => now(),
                    'withdrawn_by' => $actingUser->id,
                ]);

            Log::info('[EntryService] Player removed from category', [
                'category_event_id' => $categoryEvent->id,
                'registration_id'   => $registration->id,
                'actor'             => $actingUser->id,
            ]);
        });
    }

    // -----------------------------------------------------------------------
    // WITHDRAW ENTRY (frontend — player-initiated)
    // -----------------------------------------------------------------------

    /**
     * Withdraw a player's own registration.
     * Validates the global withdrawal switch, ownership, deadline, and draw-lock.
     * Financial refund is handled separately by the Finance domain.
     *
     * @return array{ok: bool, refund_allowed: bool, message: string}
     *
     * @throws \RuntimeException  on hard validation failures
     */
    public function withdrawEntry(
        CategoryEventRegistration $entry,
        User $actingUser
    ): array {
        $check = $entry->canWithdraw($actingUser);

        if (! $check['ok']) {
            throw new \RuntimeException($check['message']);
        }

        if ($entry->status === 'withdrawn') {
            throw new \RuntimeException('This registration is already withdrawn.');
        }

        $player      = $entry->players->first();
        $eventName   = optional($entry->categoryEvent?->event)->name ?? 'Event';
        $categoryName = optional($entry->categoryEvent?->category)->name ?? '';

        DB::transaction(function () use ($entry, $actingUser, $check, $player, $eventName, $categoryName) {
            $entry->categoryEvent->event->assertWithdrawalAllowedFor($actingUser);
            FinanceMutationScope::run('refund_state_write', fn () => $entry->update([
                'status'         => EntryStateMachine::STATE_WITHDRAWN,
                'withdrawn_at'   => now(),
                'withdrawn_by'   => $actingUser->id,
                'refund_status'  => 'not_refunded',
                'refund_method'  => null,
                'refund_gross'   => 0,
                'refund_fee'     => 0,
                'refund_net'     => 0,
                'refunded_at'    => null,
            ]));

            $this->removeFromUnplayedDrawParticipation($entry, 'player');
            app(\App\Services\CavaliersNominationWithdrawal::class)->synchronize($entry, $actingUser);

            activity('withdrawal')
                ->performedOn($entry)
                ->causedBy($actingUser)
                ->withProperties([
                    'registration_id' => $entry->id,
                    'event'           => $eventName,
                    'category'        => $categoryName,
                    'player'          => $player ? trim($player->name . ' ' . $player->surname) : '',
                    'refund_allowed'  => $check['refund_allowed'] ?? false,
                    'initiated_by'    => 'player',
                ])
                ->log("Withdrew from {$eventName} ({$categoryName})");

            DB::afterCommit(fn () => event(new EntryWithdrawn($entry, $actingUser, 'player')));
        });

        return $check;
    }

    // -----------------------------------------------------------------------
    // WITHDRAW ENTRY (admin-initiated)
    // -----------------------------------------------------------------------

    /**
     * Admin-initiated withdrawal.
     * Bypasses deadline/draw-lock rules; requires admin role enforcement by caller.
     */
    public function withdrawEntryAsAdmin(
        CategoryEventRegistration $entry,
        User $actingUser,
        bool $contactsCoveredByWorkflow = false
    ): void {
        $entry->categoryEvent?->event?->assertWithdrawalAllowedFor($actingUser);
        if ($entry->status === 'pending_checkout'
            || ($entry->categoryEvent?->event?->isInterprovincialTrials() && !$entry->is_paid)) {
            throw new \RuntimeException('Cancel the unpaid checkout instead of withdrawing an entry.');
        }
        if ($entry->status === 'withdrawn') {
            throw new \RuntimeException('This registration is already withdrawn.');
        }

        $player       = $entry->players->first();
        $eventName    = optional($entry->categoryEvent?->event)->name ?? 'Event';
        $categoryName = optional($entry->categoryEvent?->category)->name ?? '';

        DB::transaction(function () use ($entry, $actingUser, $player, $eventName, $categoryName, $contactsCoveredByWorkflow) {
            FinanceMutationScope::run('refund_state_write', fn () => $entry->update([
                'status'        => EntryStateMachine::STATE_WITHDRAWN,
                'withdrawn_at'  => now(),
                'withdrawn_by'  => $actingUser->id,
                'refund_status' => 'not_refunded',
                'refund_method' => null,
                'refund_gross'  => 0,
                'refund_fee'    => 0,
                'refund_net'    => 0,
                'refunded_at'   => null,
            ]));

            $this->removeFromUnplayedDrawParticipation($entry, 'admin');
            app(\App\Services\CavaliersNominationWithdrawal::class)->synchronize($entry, $actingUser);

            activity('withdrawal')
                ->performedOn($entry)
                ->causedBy($actingUser)
                ->withProperties([
                    'registration_id' => $entry->id,
                    'event'           => $eventName,
                    'category'        => $categoryName,
                    'player'          => $player ? trim($player->name . ' ' . $player->surname) : '',
                    'initiated_by'    => 'admin',
                    'bypass_reason'   => 'admin override',
                ])
                ->log("Admin withdrew {$eventName} ({$categoryName})");

            DB::afterCommit(fn () => event(new EntryWithdrawn($entry, $actingUser, 'admin', $contactsCoveredByWorkflow)));
        });
    }

    /**
     * Remove only this category entry from unplayed draw participation.
     *
     * Future dependency fixtures legitimately have unresolved entrants. Capture
     * the fixtures that actually contain the withdrawn registration before
     * clearing their slots so unrelated schedules are never treated as orphans.
     */
    private function removeFromUnplayedDrawParticipation(
        CategoryEventRegistration $entry,
        string $initiatedBy
    ): void
    {
        $registrationId = (int) $entry->registration_id;
        $categoryEvent = $entry->categoryEvent;

        if (! $registrationId || ! $categoryEvent) {
            return;
        }

        $drawIds = DB::table('draws')
            ->where('event_id', $categoryEvent->event_id)
            ->where(function ($query) use ($categoryEvent, $registrationId, $entry) {
                $query->where('category_event_id', $categoryEvent->id)
                    ->when(app(\App\Services\Draw\InterproDrawWithdrawalService::class)->canUseUncategorisedDraw($entry), fn ($query) => $query
                    ->orWhereIn('id', \App\Models\Draw::where('event_id', $categoryEvent->event_id)->whereNull('category_event_id')
                        ->whereHas('settings', fn ($settings) => $settings->where('workflow', 'round_robin_playoffs')
                            ->where('preset_key', \App\Services\Draw\InterproRoundRobinFormat::PRESET))
                        ->whereHas('groups.groupRegistrations', fn ($members) => $members->where('registration_id', $registrationId))
                        ->select('id')));
            })
            ->pluck('id');

        if ($drawIds->isEmpty()) {
            return;
        }

        if ($categoryEvent->event->isInterprovincialTrials()) {
            app(\App\Services\InterprovincialTrials\TrialWithdrawalProgressionService::class)->resolve($entry);
            return;
        }

        $interproDraws = \App\Models\Draw::whereIn('id', $drawIds)->whereHas('settings', fn ($settings) => $settings
            ->where('workflow', 'round_robin_playoffs')->where('preset_key', \App\Services\Draw\InterproRoundRobinFormat::PRESET))->get();
        foreach ($interproDraws as $interproDraw) {
            app(\App\Services\Draw\InterproDrawWithdrawalService::class)->resolve($interproDraw, $entry);
        }
        $drawIds = $drawIds->diff($interproDraws->modelKeys())->values();
        if ($drawIds->isEmpty()) return;

        $participationIds = app(\App\Services\Draw\AlternateReplacementService::class)
            ->withdrawalIdentities($drawIds, collect([$registrationId]));
        DB::table('draw_registrations')->whereIn('draw_id', $drawIds)
            ->whereIn('registration_id', $participationIds->reject(fn ($id) => $id === $registrationId))->delete();

        // A player withdrawn from an already-published Flexible Monrad
        // draw remains part of that published bracket's audit trail. Store the
        // decision context before normal roster cleanup so the draw can offer
        // either a redraw or a late-withdrawal walkover without showing the
        // player as an unexplained unavailable slot.
        $publishedDrawIds = DB::table('draws')
            ->whereIn('id', $drawIds)
            ->where('published', true)
            ->pluck('id');

        if ($publishedDrawIds->isNotEmpty()) {
            \App\Models\FlexibleMonradDraw::whereIn('draw_id', $publishedDrawIds)
                ->whereNotNull('graph')
                ->lockForUpdate()
                ->get()
                ->each(function (\App\Models\FlexibleMonradDraw $record) use ($entry, $registrationId, $initiatedBy) {
                        $graph = $record->graph;
                        $graph['late_withdrawals'][(string) $registrationId] = [
                            'initiated_by' => $initiatedBy,
                            'withdrawn_at' => $entry->withdrawn_at?->toIso8601String() ?? now()->toIso8601String(),
                        ];
                        $record->fill([
                            'graph' => $graph,
                            'revision' => $record->revision + 1,
                        ])->save();

                        \App\Models\DrawAuditLog::record(
                            $record->draw_id,
                            'monrad_late_withdrawal_recorded',
                            null,
                            ['registration_id' => $registrationId, 'initiated_by' => $initiatedBy]
                        );
                });
        }

        $drawGroupIds = DB::table('draw_groups')
            ->whereIn('draw_id', $drawIds)
            ->pluck('id');

        if ($drawGroupIds->isNotEmpty()) {
            DB::table('draw_group_registrations')
                ->whereIn('draw_group_id', $drawGroupIds)
                ->whereIn('registration_id', $participationIds)
                ->delete();
        }

        // Flexible Monrad owns withdrawal progression. Leaving its fixture and
        // schedule rows intact gives the operator a choice between walkovers and
        // a category redraw that can reuse the complete existing slot footprint.
        $flexibleDrawIds = DB::table('flexible_monrad_draws')
            ->whereIn('draw_id', $drawIds)
            ->whereNotNull('graph')
            ->pluck('draw_id');
        $directCleanupDrawIds = $drawIds->diff($flexibleDrawIds)->values();

        if ($directCleanupDrawIds->isEmpty()) {
            return;
        }

        $affectedFixtureIds = DB::table('fixtures')
            ->whereIn('draw_id', $directCleanupDrawIds)
            ->whereNull('winner_registration')
            ->where(function ($query) use ($participationIds) {
                $query->whereIn('registration1_id', $participationIds)
                    ->orWhereIn('registration2_id', $participationIds);
            })
            ->pluck('id');

        if ($affectedFixtureIds->isEmpty()) {
            return;
        }

        DB::table('fixtures')
            ->whereIn('id', $affectedFixtureIds)
            ->whereNull('winner_registration')
            ->whereIn('registration1_id', $participationIds)
            ->update(['registration1_id' => null]);

        DB::table('fixtures')
            ->whereIn('id', $affectedFixtureIds)
            ->whereNull('winner_registration')
            ->whereIn('registration2_id', $participationIds)
            ->update(['registration2_id' => null]);

        $orphanedFixtureIds = DB::table('fixtures')
            ->whereIn('id', $affectedFixtureIds)
            ->whereNull('winner_registration')
            ->where(function ($query) {
                $query->whereNull('registration1_id')
                    ->orWhereNull('registration2_id');
            })
            ->pluck('id');

        if ($orphanedFixtureIds->isEmpty()) {
            return;
        }

        DB::table('order_of_plays')->whereIn('fixture_id', $orphanedFixtureIds)->delete();
        if (Schema::hasTable('schedules')) {
            DB::table('schedules')->whereIn('fixture_id', $orphanedFixtureIds)->delete();
        }
        DB::table('fixtures')->whereIn('id', $orphanedFixtureIds)->update(['scheduled' => 0]);
    }

    /**
     * Retire an abandoned, unpaid duplicate entry while merging player identities.
     *
     * This is intentionally narrower than a normal admin withdrawal: the entry
     * must have no payment, refund, result, draw, fixture or practice evidence.
     * Financial orders and registration records remain intact for audit.
     */
    public function retireUnpaidDuplicateForPlayerMerge(
        CategoryEventRegistration $entry,
        User $actingUser,
        int $canonicalRegistrationId,
        string $reason
    ): void {
        DB::transaction(function () use ($entry, $actingUser, $canonicalRegistrationId, $reason) {
            $entry = CategoryEventRegistration::query()->lockForUpdate()->findOrFail($entry->id);
            if ($entry->status === EntryStateMachine::STATE_WITHDRAWN) {
                return;
            }

            $orderIds = DB::table('registration_order_items')
                ->where('registration_id', $entry->registration_id)
                ->pluck('order_id')->filter()->unique();
            $orders = DB::table('registration_orders')->whereIn('id', $orderIds)->get();
            $hasFinancialEvidence = (int) $entry->payment_status_id === 1
                || filled($entry->pf_transaction_id)
                || filled($entry->wallet_transaction_id)
                || $orders->contains(fn ($order) => (bool) $order->pay_status
                    || (bool) $order->payfast_paid
                    || (bool) $order->wallet_debited
                    || (float) $order->wallet_reserved > 0
                    || filled($order->payfast_pf_payment_id)
                    || filled($order->wallet_transaction_id))
                || ($orderIds->isNotEmpty() && DB::table('transactions_pf')->whereIn('custom_int5', $orderIds)
                    ->where(fn ($query) => $query->whereNull('custom_str5')->orWhere('custom_str5', '!=', 'PlayerPlus'))->exists());

            $hasCompetitionHistory = DB::table('category_results')
                ->where('registration_id', $entry->registration_id)->exists()
                || $this->registrationHasCompetitionHistory((int) $entry->registration_id);
            $hasRefundEvidence = ! in_array($entry->refund_status, [null, '', 'not_refunded'], true)
                || (float) ($entry->refund_gross ?? 0) !== 0.0
                || (float) ($entry->refund_fee ?? 0) !== 0.0
                || (float) ($entry->refund_net ?? 0) !== 0.0
                || filled($entry->refunded_at);

            if ($orderIds->count() !== 1 || $hasFinancialEvidence || $hasCompetitionHistory || $hasRefundEvidence) {
                throw ValidationException::withMessages([
                    'registration_overlap' => 'The duplicate registration gained payment, refund, result or competition history. Nothing was merged.',
                ]);
            }

            $entry->update([
                'status' => EntryStateMachine::STATE_WITHDRAWN,
                'withdrawn_at' => now(),
                'withdrawn_by' => $actingUser->id,
                'withdrawal_reason' => Str::limit($reason, 1000, ''),
            ]);

            activity('player-profile-merge')
                ->performedOn($entry)
                ->causedBy($actingUser)
                ->withProperties([
                    'duplicate_registration_id' => (int) $entry->registration_id,
                    'canonical_registration_id' => $canonicalRegistrationId,
                    'category_event_id' => (int) $entry->category_event_id,
                    'reason' => $reason,
                ])->log('Retired unpaid duplicate registration during player merge');

            Log::info('[EntryService] Unpaid duplicate registration retired for player merge', [
                'entry_id' => $entry->id,
                'duplicate_registration_id' => $entry->registration_id,
                'canonical_registration_id' => $canonicalRegistrationId,
                'actor' => $actingUser->id,
            ]);
        });
    }

    private function registrationHasCompetitionHistory(int $registrationId): bool
    {
        foreach ([
            'fixtures' => ['registration1_id', 'registration2_id', 'winner_registration'],
            'fixture_results' => ['winner_registration', 'loser_registration'],
            'practice_fixtures' => ['registration1_id', 'registration2_id'],
            'practice_results' => ['winner_registration', 'loser_registration'],
            'draw_group_registrations' => ['registration_id'],
        ] as $table => $columns) {
            if (! Schema::hasTable($table)) {
                continue;
            }
            foreach ($columns as $column) {
                if (Schema::hasColumn($table, $column)
                    && DB::table($table)->where($column, $registrationId)->exists()) {
                    return true;
                }
            }
        }

        return false;
    }

    // -----------------------------------------------------------------------
    // LOCK / UNLOCK CATEGORY
    // -----------------------------------------------------------------------

    public function lockCategory(CategoryEvent $categoryEvent, User $actingUser): void
    {
        $categoryEvent->update(['locked_at' => now()]);

        Log::info('[EntryService] Category locked', [
            'category_event_id' => $categoryEvent->id,
            'actor'             => $actingUser->id,
        ]);

        DB::afterCommit(fn () => event(new EntryLocked($categoryEvent, $actingUser)));
    }

    public function unlockCategory(CategoryEvent $categoryEvent, User $actingUser): void
    {
        if ($categoryEvent->fresh()->isCancelled()) {
            throw ValidationException::withMessages(['category' => 'A cancelled category cannot be reopened.']);
        }
        $categoryEvent->update(['locked_at' => null]);

        Log::info('[EntryService] Category unlocked', [
            'category_event_id' => $categoryEvent->id,
            'actor'             => $actingUser->id,
        ]);

        DB::afterCommit(fn () => event(new EntryUnlocked($categoryEvent, $actingUser)));
    }

    // -----------------------------------------------------------------------
    // TRANSFER (MOVE) ENTRY
    // -----------------------------------------------------------------------

    /**
     * Transfer an entry from its current category to a new one.
     * Used by both frontend (player) and backend (admin) paths.
     *
     * @throws \RuntimeException  on any guard failure
     */
    public function transferEntry(
        CategoryEventRegistration $entry,
        CategoryEvent $targetCategory,
        User $actingUser,
        bool $adminOverride = false,
        ?int $capacityReservationId = null
    ): CategoryEventRegistration {
        if (Schema::hasTable('individual_beneficiary_corrections') && \App\Models\IndividualBeneficiaryCorrection::where('entry_id', $entry->id)->exists()) {
            throw ValidationException::withMessages(['category' => 'This corrected participation requires separate review before changing category.']);
        }
        $this->eligibility->assertCanTransfer($entry, $targetCategory, $actingUser, $adminOverride);

        return DB::transaction(function () use ($entry, $targetCategory, $actingUser, $capacityReservationId, $adminOverride) {
            app(\App\Services\Camps\CampAdmission::class)->lockEvents([(int) $targetCategory->event_id]);
            CategoryEvent::whereIn('id', [$entry->category_event_id, $targetCategory->id])->orderBy('id')->lockForUpdate()->get();
            $targetCategory = $targetCategory->fresh();
            app(\App\Services\Camps\CampParticipation::class)->assertCategoryChangeAllowed((int) $entry->categoryEvent->event_id, (int) $targetCategory->event_id);
            $campPlayerId = (int) $entry->registration->players()->value('players.id');
            app(\App\Services\Camps\CampAdmission::class)->assertEligible($targetCategory, $campPlayerId, $adminOverride);
            app(\App\Services\Camps\CampAdmission::class)->assertAvailable($targetCategory, $campPlayerId);
            if ($capacityReservationId !== null) {
                // Only the exact pending move may consume its already-held place.
                abort_unless(\App\Models\CategoryAdjustment::whereKey($capacityReservationId)
                    ->where('entry_id', $entry->id)->where('target_category_id', $targetCategory->id)
                    ->where('source_category_id', $entry->category_event_id)->where('event_id', $targetCategory->event_id)
                    ->whereNull('applied_at')->where(fn ($query) => $query->where('status', 'pending')
                        ->orWhere(fn ($paid) => $paid->where('status', 'completed')->where('pay_status', 1)))
                    ->lockForUpdate()->exists(), 409);
            } else {
                app(\App\Services\DivisionCapacityService::class)->assertAvailable($targetCategory);
            }
            $fromCategoryId = $entry->category_event_id;

            $entry->update(['category_event_id' => $targetCategory->id]);

            Log::info('[EntryService] Entry transferred', [
                'entry_id'           => $entry->id,
                'from_category'      => $fromCategoryId,
                'to_category'        => $targetCategory->id,
                'actor'              => $actingUser->id,
            ]);

            DB::afterCommit(fn () => event(
                new EntryTransferred($entry, $fromCategoryId, $targetCategory->id, $actingUser)
            ));

            return $entry->fresh();
        });
    }
}
