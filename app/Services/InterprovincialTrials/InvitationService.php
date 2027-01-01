<?php

namespace App\Services\InterprovincialTrials;

use App\Domain\Entries\Services\EntryEligibilityService;
use App\Domain\Payments\Services\RegistrationPaymentService;
use App\Jobs\SendInterprovincialTrialInvitationEmailJob;
use App\Models\BulkEmailLog;
use App\Models\CategoryEvent;
use App\Models\Event;
use App\Models\EventNomination;
use App\Models\InterprovincialTrialInvitation;
use App\Models\InterprovincialTrialInvitationBatch;
use App\Models\Registration;
use App\Models\CategoryEventRegistration;
use App\Models\RegistrationOrder;
use App\Models\RegistrationOrderItems;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use App\Services\InvitationMailSecurity;

class InvitationService
{
    public function restoreReconciledExpiredOrder(InterprovincialTrialInvitation $invitation, RegistrationOrder $order, int $registrationId, string $acceptedAt, User $actor): void
    {
        abort_unless($actor->fresh()->hasRole('super-user') && DB::transactionLevel() > 0
            && \App\Support\FinanceMutationScope::allows('individual_payfast_reconciliation'), 403);
        abort_unless($invitation->status === 'sent' && ! $invitation->order_id && ! $invitation->registration_id
            && ! $invitation->accepted_at && ! $invitation->paid_at && ! $invitation->withdrawn_at, 422);
        $invitation->update(['order_id' => $order->id, 'registration_id' => $registrationId,
            'status' => InterprovincialTrialInvitation::ACCEPTED_PENDING_PAYMENT, 'accepted_at' => $acceptedAt]);
    }

    /** Move an administrator-approved Trials entry without breaking its payment tuple. */
    public function transferEntry(CategoryEventRegistration $entry, CategoryEvent $target, User $actor): CategoryEventRegistration
    {
        return DB::transaction(function () use ($entry, $target, $actor) {
            $event = Event::with('eventTypeModel')->lockForUpdate()->findOrFail($entry->categoryEvent->event_id);
            abort_unless($event->isInterprovincialTrials()
                && ($actor->hasRole('super-user') || ($actor->hasRole('admin') && $actor->is_event_admin($event->id))), 403);
            abort_unless((int) $target->event_id === (int) $event->id, 404);
            $categories = CategoryEvent::whereIn('id', [$entry->category_event_id, $target->id])
                ->orderBy('id')->lockForUpdate()->get();
            if ($categories->contains(fn ($category) => $category->draws()->exists() || $category->isLocked())) {
                throw ValidationException::withMessages(['category' => 'Players may only move before either category has a draw.']);
            }
            $source = (int) $entry->category_event_id;
            $nominationIds = InterprovincialTrialInvitation::where('event_id', $event->id)
                ->where('category_event_id', $source)->where('registration_id', $entry->registration_id)
                ->pluck('nomination_id')->unique();
            $nominations = EventNomination::whereIn('id', $nominationIds)->orderBy('id')->lockForUpdate()->get();
            foreach ($nominations as $nomination) {
                if (EventNomination::where('category_event_id', $target->id)->where('player_id', $nomination->player_id)->exists()) {
                    throw ValidationException::withMessages(['category' => 'The player is already nominated in the target category.']);
                }
            }
            $items = RegistrationOrderItems::where('registration_id', $entry->registration_id)
                ->where('category_event_id', $source)->get();
            $orders = RegistrationOrder::whereIn('id', $items->pluck('order_id'))
                ->orderBy('id')->lockForUpdate()->get();
            if ($orders->contains(fn ($order) => $order->payfast_handed_off_at && ! $order->pay_status)) {
                throw ValidationException::withMessages(['category' => 'Wait for the outstanding PayFast payment to resolve before moving this entry.']);
            }
            $invitations = InterprovincialTrialInvitation::where('event_id', $event->id)
                ->where('category_event_id', $source)->whereIn('nomination_id', $nominationIds)
                ->orderBy('id')->lockForUpdate()->get();
            $lockedEntry = CategoryEventRegistration::lockForUpdate()->findOrFail($entry->id);
            abort_unless((int) $lockedEntry->category_event_id === $source, 409);
            $moved = app(\App\Domain\Entries\Services\EntryService::class)->transferEntry($lockedEntry, $target, $actor, true);
            foreach ($nominations as $nomination) {
                $nomination->update(['category_event_id' => $target->id]);
            }
            foreach ($invitations as $invitation) {
                $invitation->update(['category_event_id' => $target->id]);
            }
            foreach ($items as $item) {
                $item->forceFill(['category_event_id' => $target->id])->save();
            }
            activity('interprovincial-trials')->performedOn($moved)->causedBy($actor)
                ->withProperties(['from_category_id' => $source, 'to_category_id' => $target->id])
                ->log('Trials entry category changed before draw creation');
            return $moved;
        });
    }

    public function acceptPublishedNomination(
        Event $event,
        CategoryEvent $categoryEvent,
        EventNomination $nomination,
        User $user
    ): RegistrationOrder {
        return DB::transaction(function () use ($event, $categoryEvent, $nomination, $user): RegistrationOrder {
            $lockedEvent = Event::query()->with('eventTypeModel')->lockForUpdate()->findOrFail($event->id);
            $lockedCategory = CategoryEvent::query()->lockForUpdate()->findOrFail($categoryEvent->id);
            $lockedNomination = EventNomination::query()->lockForUpdate()->findOrFail($nomination->id);
            abort_if($lockedNomination->archived_at !== null, 404);

            if ($lockedNomination->player_id === null) {
                throw ValidationException::withMessages(['nomination' => 'Create the nominated player profile before registering.']);
            }

            abort_unless($lockedEvent->isInterprovincialTrials()
                && (int) $lockedCategory->event_id === (int) $lockedEvent->id
                && (bool) $lockedCategory->nominations_published
                && (int) $lockedNomination->event_id === (int) $lockedEvent->id
                && (int) $lockedNomination->category_event_id === (int) $lockedCategory->id,
                404
            );

            if (! $lockedEvent->published || ! $lockedEvent->hasOpenRegistrationLifecycle()
                || (int) $lockedEvent->signUp !== 1) {
                throw ValidationException::withMessages(['invitation' => 'Registration for this trial is closed.']);
            }
            $closeAt = $lockedEvent->registrationClosesAt()?->endOfDay();
            if ($closeAt && now()->gt($closeAt)) {
                throw ValidationException::withMessages(['invitation' => 'The registration deadline has passed.']);
            }

            $latestResponse = InterprovincialTrialInvitation::where('event_id', $lockedEvent->id)
                ->where('nomination_id', $lockedNomination->id)->where('status', '!=', 'prepared')->latest('id')->value('status');
            if ($latestResponse === 'admin_declined') {
                throw ValidationException::withMessages(['invitation' => 'This nomination is no longer available for registration.']);
            }

            // Historical paid/pending attempts keep precedence, except the exact
            // private marker retired by the canonical admin-error correction.
            $existingOrderAttempt = InterprovincialTrialInvitation::query()
                ->where('event_id', $lockedEvent->id)->where('category_event_id', $lockedCategory->id)
                ->where('nomination_id', $lockedNomination->id)->where('player_id', $lockedNomination->player_id)
                ->whereIn('status', [InterprovincialTrialInvitation::ACCEPTED_PENDING_PAYMENT, InterprovincialTrialInvitation::PAID_CONFIRMED])
                ->latest('id')->get()->first(fn ($row) => ! app(\App\Domain\Entries\Services\PrivateTrialAdminEntryCorrectionService::class)->isRetiredPrivateAdminMarker($row));
            $available = InterprovincialTrialInvitation::query()
                ->where('event_id', $lockedEvent->id)->where('category_event_id', $lockedCategory->id)
                ->where('nomination_id', $lockedNomination->id)->where('player_id', $lockedNomination->player_id)
                ->whereIn('status', ['queued', 'sent', 'open_registration'])->latest('id')->first();
            $invitation = $existingOrderAttempt ?: $available;
            if (! $invitation) {
                $batch = InterprovincialTrialInvitationBatch::create([
                    'event_id' => $lockedEvent->id,
                    'status' => InterprovincialTrialInvitationBatch::DRAFT,
                    'snapshot_hash' => hash('sha256', implode(':', [
                        'open-registration', $lockedEvent->id, $lockedCategory->id, $lockedNomination->id,
                    ])),
                    'created_by_user_id' => $user->id,
                ]);

                $invitation = InterprovincialTrialInvitation::create([
                    'batch_id' => $batch->id,
                    'event_id' => $lockedEvent->id,
                    'category_event_id' => $lockedCategory->id,
                    'nomination_id' => $lockedNomination->id,
                    'player_id' => $lockedNomination->player_id,
                    'status' => 'open_registration',
                ]);
            }

            return $this->accept($invitation, $user);
        });
    }

    public function previewAttempt(Event $event, User $actor, string $mode, ?int $invitationId = null, array $composition = []): array
    {
        $selection = $this->attemptSelection($event, $mode, $invitationId, false);

        $composition = $this->normalizeComposition($event, $composition);

        app(InvitationMailSecurity::class)->assertAllowedFrom($composition['from_address']);
        $requestToken = (string) Str::uuid();
        $recipientHash = $this->attemptRecipientHash($selection['recipients']);
        $expiresAt = now()->addMinutes(15)->getTimestamp();
        $rendered = $this->renderAttemptMessages($event, $selection['recipients'], $composition, $expiresAt);
        $compositionHash = $this->compositionHash([...$composition, 'rendered' => $rendered]);
        return $selection + $composition + [
            'request_token' => $requestToken,
            'recipient_hash' => $recipientHash,
            'composition_hash' => $compositionHash,
            'review_expires_at' => $expiresAt,
            'review_proof' => app(InvitationMailSecurity::class)->reviewProof($actor->id, 'interpro:'.$event->id, $requestToken, $recipientHash, $compositionHash, $expiresAt),
            'rendered_body' => collect($selection['recipients'])->map(function ($recipient) use ($composition, $rendered) {
                $html = '<div class="card card-body mb-3"><p><strong>To:</strong> '.e($recipient['email']).'</p><h5>'.e($composition['subject']).'</h5>'.$rendered[$recipient['nomination_id']].'</div>';
                foreach ($recipient['contact_emails'] as $email) {
                    if ($email === mb_strtolower(trim($recipient['email']))) continue;
                    $html .= '<div class="card card-body mb-3"><p><strong>To:</strong> '.e($email).'</p><h5>'.e($composition['subject']).'</h5>'.$rendered[$recipient['nomination_id'].':'.$email].'</div>';
                }
                return $html;
            })->implode(''),
            'sender_warning' => 'The From address must be verified by the configured mail provider or delivery may fail.',
        ];
    }

    public function queueAttempt(Event $event, User $actor, array $request): array
    {
        return DB::transaction(function () use ($event, $actor, $request): array {
            Event::query()->whereKey($event->id)->lockForUpdate()->firstOrFail();
            $existingAttempts = DB::table('interprovincial_trial_mail_dispatches as dispatches')
                ->join('interprovincial_trial_invitations as invitations', 'invitations.id', '=', 'dispatches.invitation_id')
                ->where('invitations.event_id', $event->id)
                ->where('dispatches.request_token', $request['request_token'])
                ->count();
            if ($existingAttempts > 0) {
                return ['queued_count' => 0, 'skipped_count' => 0, 'already_queued' => true];
            }
            app(InvitationMailSecurity::class)->assertAllowedFrom($request['from_address']);
            app(InvitationMailSecurity::class)->assertReviewProof($actor->id, 'interpro:'.$event->id, $request);
            $selection = $this->attemptSelection($event, $request['mode'], $request['invitation_id'] ?? null, true);
            if (! hash_equals($request['recipient_hash'], $this->attemptRecipientHash($selection['recipients']))) {
                throw ValidationException::withMessages(['recipients' => 'The recipients changed. Preview the exact list again.']);
            }
            $composition = $this->normalizeComposition($event, $request);
            $rendered = $this->renderAttemptMessages($event, $selection['recipients'], $composition, (int) $request['review_expires_at']);
            if (! hash_equals($request['composition_hash'], $this->compositionHash([...$composition, 'rendered' => $rendered]))) {
                throw ValidationException::withMessages(['message' => 'The reviewed email changed. Review the complete email again before sending.']);
            }
            if (! $selection['recipients']) {
                throw ValidationException::withMessages(['recipients' => 'There are no eligible recipients for this send.']);
            }

            $batch = InterprovincialTrialInvitationBatch::query()->where('event_id', $event->id)->lockForUpdate()->latest('id')->first();
            $batch ??= InterprovincialTrialInvitationBatch::create([
                'event_id' => $event->id,
                'status' => InterprovincialTrialInvitationBatch::DRAFT,
                'snapshot_hash' => hash('sha256', 'event:'.$event->id),
                'created_by_user_id' => $actor->id,
            ]);
            $queued = 0;
            foreach ($selection['recipients'] as $recipient) {
                $invitation = $recipient['invitation_id']
                    ? InterprovincialTrialInvitation::query()->lockForUpdate()->findOrFail($recipient['invitation_id'])
                    : InterprovincialTrialInvitation::create([
                        'batch_id' => $batch->id,
                        'event_id' => $event->id,
                        'category_event_id' => $recipient['category_event_id'],
                        'nomination_id' => $recipient['nomination_id'],
                        'player_id' => $recipient['player_id'],
                        'recipient_email' => $recipient['email'],
                        'recipient_name' => $recipient['name'],
                        'status' => 'prepared',
                    ]);
                abort_unless((int) $invitation->event_id === (int) $event->id, 404);
                $kind = in_array($request['mode'], ['new', 'profileless'], true) ? 'initial' : 'follow_up';
                $claimed = DB::table('interprovincial_trial_mail_dispatches')->insertOrIgnore([
                    'invitation_id' => $invitation->id,
                    'request_token' => $request['request_token'],
                    'kind' => $kind,
                    'requested_by_user_id' => $actor->id,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
                if (! $claimed) continue;
                $invitation->update(['recipient_email' => $recipient['email'], 'recipient_name' => $recipient['name']]);
                $messageHash = $this->compositionHash($composition);
                $payload = [
                        'event_id' => $event->id,
                        'invitation_id' => $invitation->id,
                        'mode' => $request['mode'], 'kind' => $kind, 'request_token' => $request['request_token'],
                        'requested_by_user_id' => $actor->id, 'created_by' => $actor->id, 'recipient_hash' => $request['recipient_hash'],
                        'message_hash' => $messageHash, 'subject' => $request['subject'], 'body' => $request['body'],
                        'from_address' => $composition['from_address'], 'from_name' => $composition['from_name'], 'reply_to' => $composition['reply_to'],
                        'recipient_email' => $recipient['email'], 'recipient_name' => $recipient['name'],
                        'related_type' => InterprovincialTrialInvitation::class, 'related_id' => $invitation->id,
                        'event_name' => $event->name, 'category_name' => $recipient['category'],
                    ];
                $payload['rendered_html'] = $rendered[$recipient['nomination_id']];
                $payload['rendered_subject'] = $composition['subject'];
                $payload['payload_integrity'] = app(InvitationMailSecurity::class)->payloadIntegrity($payload);
                $log = BulkEmailLog::create([
                    'mail_type' => 'interprovincial_trial_invitation',
                    'related_type' => InterprovincialTrialInvitation::class,
                    'related_id' => $invitation->id,
                    'recipient_email' => $recipient['email'],
                    'recipient_name' => $recipient['name'],
                    'status' => 'queued',
                    'payload' => $payload,
                    'queued_at' => now(),
                ]);
                DB::table('interprovincial_trial_mail_dispatches')
                    ->where('invitation_id', $invitation->id)
                    ->where('request_token', $request['request_token'])
                    ->update(['bulk_email_log_id' => $log->id, 'updated_at' => now()]);
                if ($kind === 'initial') {
                    $invitation->update(['status' => 'queued', 'queued_at' => $invitation->queued_at ?? now()]);
                }
                DB::afterCommit(fn () => $this->dispatchInvitationLog($log->id, $event->id));
                foreach ($recipient['contact_emails'] as $email) {
                    if ($email === mb_strtolower(trim($recipient['email']))) continue;
                    $copy = array_replace($payload, ['recipient_email' => $email, 'notification_only' => true]);
                    $copy['rendered_html'] = $rendered[$recipient['nomination_id'].':'.$email];
                    $copy['payload_integrity'] = app(InvitationMailSecurity::class)->payloadIntegrity($copy);
                    $copyLog = BulkEmailLog::create(['mail_type' => 'interprovincial_trial_invitation',
                        'related_type' => InterprovincialTrialInvitation::class, 'related_id' => $invitation->id,
                        'recipient_email' => $email, 'recipient_name' => $recipient['name'],
                        'status' => 'queued', 'payload' => $copy, 'queued_at' => now()]);
                    DB::afterCommit(fn () => $this->dispatchInvitationLog($copyLog->id, $event->id));
                    $queued++;
                }
                $queued++;
            }

            return [
                'queued_count' => $queued,
                'skipped_count' => count($selection['blockers']),
                'already_queued' => $queued === 0,
            ];
        });
    }

    public function accept(InterprovincialTrialInvitation $invitation, User $user): RegistrationOrder
    {
        return DB::transaction(function () use ($invitation, $user): RegistrationOrder {
            $orderId = InterprovincialTrialInvitation::whereKey($invitation->id)->value('order_id');
            if ($orderId) { RegistrationOrder::whereKey($orderId)->lockForUpdate()->firstOrFail(); }
            $locked = InterprovincialTrialInvitation::query()
                ->with(['event.eventTypeModel', 'categoryEvent', 'nomination', 'player'])
                ->lockForUpdate()->findOrFail($invitation->id);
            $currentNomination = EventNomination::whereKey($locked->nomination_id)->lockForUpdate()->firstOrFail();
            abort_if($currentNomination->archived_at !== null, 404);

            if ($locked->player_id === null) {
                throw ValidationException::withMessages(['nomination' => 'Create the nominated player profile before registering.']);
            }

            $tupleIsCurrent = $locked->event?->isInterprovincialTrials()
                && (int) $locked->categoryEvent?->event_id === (int) $locked->event_id
                && (int) $locked->nomination?->event_id === (int) $locked->event_id
                && (int) $locked->nomination?->category_event_id === (int) $locked->category_event_id
                && (int) $locked->nomination?->player_id === (int) $locked->player_id
                && ! InterprovincialTrialInvitation::query()->where('event_id', $locked->event_id)
                    ->where('nomination_id', $locked->nomination_id)->where('id', '>', $locked->id)
                    ->where('status', '!=', 'prepared')->exists();
            abort_unless($tupleIsCurrent, 404);

            if ($locked->status === InterprovincialTrialInvitation::PAID_CONFIRMED && $locked->order_id) {
                $existing = RegistrationOrder::findOrFail($locked->order_id);
                if ((int) $existing->user_id !== (int) $user->id) throw ValidationException::withMessages(['invitation' => 'This invitation is already being processed.']);
                return $existing;
            }
            $existing = null;
            if ($locked->status === InterprovincialTrialInvitation::ACCEPTED_PENDING_PAYMENT && $locked->order_id) {
                $existing = RegistrationOrder::query()->lockForUpdate()->findOrFail($locked->order_id);
                $items = $existing->items()->lockForUpdate()->get();
                $item = $items->count() === 1 ? $items->first() : null;
                abort_unless($item && (int) $item->registration_id === (int) $locked->registration_id
                    && (int) $item->category_event_id === (int) $locked->category_event_id
                    && (int) $item->player_id === (int) $locked->player_id
                    && (int) $item->user_id === (int) $existing->user_id, 404);
                $entry = CategoryEventRegistration::where('registration_id', $locked->registration_id)
                    ->where('category_event_id', $locked->category_event_id)->lockForUpdate()->firstOrFail();
                abort_unless((int) $entry->user_id === (int) $existing->user_id
                    && $entry->registration->players()->count() === 1
                    && $entry->registration->players()->where('players.id', $locked->player_id)->exists(), 404);
                if ((int) $existing->pay_status === 1 || $existing->payfast_paid || $existing->wallet_debited
                    || filled($existing->payfast_pf_payment_id) || filled($existing->wallet_transaction_id)
                    || filled($entry->wallet_transaction_id) || (int) $entry->payment_status_id === 1 || filled($entry->pf_transaction_id)
                    || $entry->withdrawn_at || $entry->refunded_at
                    || \App\Models\Transaction::where('custom_int5', $existing->id)
                        ->where(fn ($query) => $query->whereNull('custom_str5')->orWhere('custom_str5', ''))->exists()
                    || \App\Models\WalletTransaction::where('source_id', $existing->id)
                        ->where('source_type', 'event_registration_wallet_payment')->exists()) {
                    throw ValidationException::withMessages(['payment' => 'This checkout already has payment or withdrawal evidence and cannot be restarted.']);
                }
                if ($existing->payfast_handed_off_at) {
                    if ((int) $existing->user_id !== (int) $user->id) {
                        throw ValidationException::withMessages([
                            'invitation' => 'Payment is already being processed for this player. Please wait for it to resolve.',
                        ]);
                    }

                    return $existing;
                }
            }
            $event = $locked->event;
            $category = $locked->categoryEvent;
            abort_unless($category?->nominations_published, 404);
            if (! $event->published || ! $event->hasOpenRegistrationLifecycle() || (int) $event->signUp !== 1) {
                throw ValidationException::withMessages(['invitation' => 'Registration for this trial is closed.']);
            }
            $closeAt = $event->registrationClosesAt()?->endOfDay();
            if ($closeAt && now()->gt($closeAt)) {
                throw ValidationException::withMessages(['invitation' => 'The registration deadline has passed.']);
            }
            if (! in_array($locked->status, ['queued', 'sent', 'open_registration', InterprovincialTrialInvitation::ACCEPTED_PENDING_PAYMENT], true)) {
                throw ValidationException::withMessages(['invitation' => 'This invitation is no longer available.']);
            }
            try {
                app(EntryEligibilityService::class)->assertCanRegister($category, (int) $locked->player_id);
            } catch (\RuntimeException $exception) {
                throw ValidationException::withMessages(['invitation' => $exception->getMessage()]);
            }
            app(\App\Services\PlayerNumberRequirement::class)->ensure((int) $locked->player_id);
            $rawFee = $event->entryFee;
            $fee = round((float) ($rawFee ?? 0), 2);
            if (! is_finite($fee) || $fee < 0 || (float) $rawFee !== $fee) {
                throw ValidationException::withMessages(['invitation' => 'The configured entry fee is invalid.']);
            }
            if ($existing) {
                app(RegistrationPaymentService::class)->cancelPayment($existing);
                $this->resetCancelledPaymentAttempt($locked, $existing);
                $locked->refresh();
            }

            $category = CategoryEvent::whereKey($category->id)->lockForUpdate()->firstOrFail();
            app(\App\Services\DivisionCapacityService::class)->assertAvailable($category);
            $registration = Registration::create([]);
            $registration->players()->sync([(int) $locked->player_id]);
            $registration->categoryEvents()->syncWithoutDetaching([
                $category->id => ['payment_status_id' => 0, 'user_id' => $user->id, 'status' => 'pending_checkout'],
            ]);
            $order = RegistrationOrder::create([
                'user_id' => $user->id, 'payfast_amount_due' => $fee, 'total_fee' => $fee,
                'wallet_reserved' => 0, 'wallet_debited' => false, 'payfast_paid' => false,
                'pay_status' => false, 'payment_method' => $fee > 0 ? 'payfast' : 'free', 'status' => 'pending',
            ]);
            $item = new RegistrationOrderItems();
            $item->order_id = $order->id;
            $item->category_event_id = $category->id;
            $item->registration_id = $registration->id;
            $item->player_id = $locked->player_id;
            $item->user_id = $user->id;
            $item->item_price = $fee;
            $item->save();

            $locked->update([
                'registration_id' => $registration->id, 'order_id' => $order->id,
                'status' => InterprovincialTrialInvitation::ACCEPTED_PENDING_PAYMENT, 'accepted_at' => now(),
            ]);

            if ($existing && (int) $existing->user_id !== (int) $user->id) {
                activity('interprovincial_trial_invitation')->performedOn($locked)->causedBy($user)
                    ->withProperties(['event_id' => $event->id, 'nomination_id' => $locked->nomination_id,
                        'previous_order_id' => $existing->id, 'order_id' => $order->id,
                        'previous_payer_id' => $existing->user_id, 'payer_id' => $user->id])
                    ->log('Unpaid trial checkout restarted by sponsor');
            }

            if ($fee === 0.0) {
                $order = app(RegistrationPaymentService::class)->markFreeOrderPaid($order);
                $this->confirmPaidOrder($order);
            }

            return $order->fresh('items');
        });
    }

    public function decline(InterprovincialTrialInvitation $invitation, User $actor): InterprovincialTrialInvitation
    {
        return DB::transaction(function () use ($invitation, $actor): InterprovincialTrialInvitation {
            $locked = InterprovincialTrialInvitation::query()
                ->with(['event.eventTypeModel', 'categoryEvent', 'nomination', 'player.users'])
                ->lockForUpdate()->findOrFail($invitation->id);
            abort_if($locked->nomination?->archived_at !== null, 404);
            $owned = (int) $locked->player?->userId === (int) $actor->id
                || $locked->player?->users->contains(fn (User $linked): bool => (int) $linked->id === (int) $actor->id);
            abort_unless($owned, 403);
            abort_unless($locked->event?->isInterprovincialTrials()
                && (int) $locked->categoryEvent?->event_id === (int) $locked->event_id
                && (int) $locked->nomination?->event_id === (int) $locked->event_id
                && (int) $locked->nomination?->category_event_id === (int) $locked->category_event_id
                && (int) $locked->nomination?->player_id === (int) $locked->player_id, 404);

            if ($locked->status === InterprovincialTrialInvitation::DECLINED) return $locked;
            if (! in_array($locked->status, ['queued', 'sent'], true)) {
                throw ValidationException::withMessages(['invitation' => 'This invitation can no longer be declined.']);
            }

            $locked->update(['status' => InterprovincialTrialInvitation::DECLINED]);
            activity('interprovincial_trial_invitation')
                ->performedOn($locked)
                ->causedBy($actor)
                ->withProperties([
                    'event_id' => $locked->event_id,
                    'category_event_id' => $locked->category_event_id,
                    'nomination_id' => $locked->nomination_id,
                    'player_id' => $locked->player_id,
                ])
                ->log('Trial invitation declined');

            return $locked->fresh();
        });
    }

    public function confirmPaidOrder(RegistrationOrder $order, ?\Carbon\CarbonInterface $verifiedPaidAt = null): void
    {
        if ($verifiedPaidAt) {
            abort_unless(\App\Support\FinanceMutationScope::allows('individual_payfast_reconciliation') && DB::transactionLevel() > 0, 403);
        }
        DB::transaction(function () use ($order, $verifiedPaidAt): void {
            $lockedOrder = RegistrationOrder::query()->lockForUpdate()->findOrFail($order->id);
            $invitation = InterprovincialTrialInvitation::query()
                ->lockForUpdate()
                ->where('order_id', $lockedOrder->id)
                ->first();

            if (! $invitation) {
                return;
            }

            $items = RegistrationOrderItems::query()
                ->where('order_id', $lockedOrder->id)
                ->lockForUpdate()
                ->get();
            $item = $items->count() === 1 ? $items->first() : null;
            if ($item && app(\App\Domain\Entries\Services\IndividualBeneficiaryCorrectionService::class)->matches($lockedOrder, $item, $invitation)) {
                return;
            }
            if (\Illuminate\Support\Facades\Schema::hasTable('individual_beneficiary_corrections') && \App\Models\IndividualBeneficiaryCorrection::where('order_id', $lockedOrder->id)->exists()) {
                throw ValidationException::withMessages(['payment' => 'Corrected participation no longer matches its evidence.']);
            }
            if ($item && app(\App\Domain\Entries\Services\CategoryAdjustmentInvitationService::class)
                ->originalPaidItemMatchesCurrentInvitation($lockedOrder, $item, $invitation)) {
                // The original receipt is immutable; its paid entry has already
                // moved through a separately settled category adjustment.
                return;
            }
            $entry = CategoryEventRegistration::query()
                ->where('registration_id', $invitation->registration_id)
                ->where('category_event_id', $invitation->category_event_id)
                ->lockForUpdate()
                ->first();
            $category = $invitation->categoryEvent()->first();
            $event = $invitation->event()->first();
            $player = $invitation->player()->first();
            $nominationMatches = DB::table('event_nominations')
                ->where('id', $invitation->nomination_id)
                ->where('event_id', $invitation->event_id)
                ->where('category_event_id', $invitation->category_event_id)
                ->where('player_id', $invitation->player_id)
                ->exists();
            $registrationHasPlayer = DB::table('player_registrations')
                ->where('registration_id', $invitation->registration_id)
                ->where('player_id', $invitation->player_id)
                ->exists();

            $tupleMatches = $event?->isInterprovincialTrials()
                && $category
                && (int) $category->event_id === (int) $invitation->event_id
                && $nominationMatches
                && $registrationHasPlayer
                && $player
                && $entry
                && $item
                && (int) $entry->user_id === (int) $lockedOrder->user_id
                && (int) $item->order_id === (int) $lockedOrder->id
                && (int) $item->registration_id === (int) $invitation->registration_id
                && (int) $item->category_event_id === (int) $invitation->category_event_id
                && (int) $item->player_id === (int) $invitation->player_id
                && (int) $item->user_id === (int) $lockedOrder->user_id
                && $this->moneyInCents($item->item_price) === $this->moneyInCents($lockedOrder->total_fee);

            if (! $tupleMatches) {
                throw ValidationException::withMessages([
                    'payment' => 'The paid order does not match the complete trial invitation registration.',
                ]);
            }

            if ((int) $lockedOrder->pay_status !== 1 || (int) $entry->payment_status_id !== 1) {
                return;
            }

            if ($invitation->status === InterprovincialTrialInvitation::PAID_CONFIRMED) {
                if ($verifiedPaidAt) $invitation->update(['paid_at' => $verifiedPaidAt]);
                return;
            }

            if ($invitation->status !== InterprovincialTrialInvitation::ACCEPTED_PENDING_PAYMENT) {
                throw ValidationException::withMessages(['payment' => 'The trial invitation is not awaiting payment.']);
            }
            if ($entry->withdrawn_at || in_array($entry->status, ['withdrawn', 'withdrawn_pending_refund', 'withdrawn_refunded'], true)) {
                return;
            }
            if ($entry->status === 'pending_checkout') {
                $entry->update(['status' => 'active']);
            }
            $invitation->update(['status' => InterprovincialTrialInvitation::PAID_CONFIRMED, 'paid_at' => $verifiedPaidAt ?? now()]);
        });
    }

    public function resetCancelledPayment(RegistrationOrder $order, User $user): void
    {
        DB::transaction(function () use ($order, $user): void {
            $lockedOrder = RegistrationOrder::query()->lockForUpdate()->findOrFail($order->id);
            abort_unless((int) $lockedOrder->user_id === (int) $user->id, 403);
            if ($lockedOrder->status !== 'cancelled'
                || (int) $lockedOrder->pay_status === 1
                || (bool) $lockedOrder->payfast_paid
                || round((float) $lockedOrder->wallet_reserved, 2) !== 0.0) {
                throw ValidationException::withMessages([
                    'payment' => 'Only a cancelled, unpaid checkout with no wallet reservation can be reset.',
                ]);
            }
            $invitation = InterprovincialTrialInvitation::query()->with(['categoryEvent', 'nomination'])->lockForUpdate()
                ->where('order_id', $lockedOrder->id)->first();
            if (! $invitation || $invitation->status !== InterprovincialTrialInvitation::ACCEPTED_PENDING_PAYMENT) return;
            $this->resetCancelledPaymentAttempt($invitation, $lockedOrder);
        });
    }

    private function resetCancelledPaymentAttempt(
        InterprovincialTrialInvitation $invitation,
        RegistrationOrder $lockedOrder
    ): void {
        if ($lockedOrder->payfast_handed_off_at) {
            throw ValidationException::withMessages([
                'payment' => 'A checkout already sent to PayFast cannot be reset while payment is resolving.',
            ]);
        }
        $itemMatches = RegistrationOrderItems::query()->where('order_id', $lockedOrder->id)
            ->where('registration_id', $invitation->registration_id)
            ->where('category_event_id', $invitation->category_event_id)
            ->where('player_id', $invitation->player_id)
            ->where('user_id', $lockedOrder->user_id)->exists();
        abort_unless((int) $invitation->categoryEvent?->event_id === (int) $invitation->event_id
            && (int) $invitation->nomination?->event_id === (int) $invitation->event_id
            && (int) $invitation->nomination?->category_event_id === (int) $invitation->category_event_id
            && (int) $invitation->nomination?->player_id === (int) $invitation->player_id
            && $itemMatches, 404);
        CategoryEventRegistration::query()
            ->where('registration_id', $invitation->registration_id)
            ->where('category_event_id', $invitation->category_event_id)
            ->where(fn ($query) => $query->whereNull('payment_status_id')->orWhere('payment_status_id', 0))
            ->whereNull('pf_transaction_id')
            ->get()->each->delete();
        $invitation->update(['registration_id' => null, 'order_id' => null, 'accepted_at' => null, 'status' => 'sent']);
    }

    public function handlePaidWithdrawal(int $registrationId, ?User $actor = null): void
    {
        DB::transaction(function () use ($registrationId, $actor): void {
            $invitation = InterprovincialTrialInvitation::query()->lockForUpdate()
                ->where('registration_id', $registrationId)
                ->where('status', InterprovincialTrialInvitation::PAID_CONFIRMED)->first();
            if (! $invitation) return;
            $entry = CategoryEventRegistration::query()
                ->where('registration_id', $registrationId)
                ->where('category_event_id', $invitation->category_event_id)
                ->lockForUpdate()
                ->first();
            if (! $entry || $entry->status !== 'withdrawn') {
                throw new \RuntimeException('A paid trial invitation can only be withdrawn after its entry is withdrawn.');
            }
            $invitation->update(['status' => InterprovincialTrialInvitation::WITHDRAWN,
                'withdrawn_at' => $entry->withdrawn_at ?: now()]);

            activity('interprovincial_trial_invitation')
                ->performedOn($invitation)
                ->causedBy($actor)
                ->withProperties([
                    'event_id' => $invitation->event_id,
                    'category_event_id' => $invitation->category_event_id,
                    'registration_id' => $registrationId,
                ])
                ->log('Paid trial invitation synchronized to withdrawn entry');
        });
    }

    public function restorePaidWithdrawal(CategoryEventRegistration $entry, User $actor): void
    {
        DB::transaction(function () use ($entry, $actor): void {
            $lockedEntry = CategoryEventRegistration::query()
                ->with('categoryEvent')
                ->lockForUpdate()
                ->findOrFail($entry->id);
            $invitation = InterprovincialTrialInvitation::query()
                ->where('registration_id', $lockedEntry->registration_id)
                ->where('category_event_id', $lockedEntry->category_event_id)
                ->lockForUpdate()
                ->first();

            if ($invitation && EventNomination::whereKey($invitation->nomination_id)->whereNotNull('archived_at')->exists()) {
                throw ValidationException::withMessages(['registration' => 'Restore the archived nomination before restoring participation.']);
            }

            if (! $invitation) {
                return;
            }

            if ($invitation->status === InterprovincialTrialInvitation::PAID_CONFIRMED) {
                return;
            }

            if ($invitation->status !== InterprovincialTrialInvitation::WITHDRAWN
                || $lockedEntry->status !== 'active'
                || (int) $lockedEntry->payment_status_id !== 1
                || (int) $lockedEntry->categoryEvent?->event_id !== (int) $invitation->event_id
                || ! $invitation->paid_at
                || ! $invitation->order_id) {
                throw ValidationException::withMessages([
                    'registration' => 'Only a matching paid trial invitation can be restored.',
                ]);
            }

            $invitation->update([
                'status' => InterprovincialTrialInvitation::PAID_CONFIRMED,
                'withdrawn_at' => null,
            ]);

            activity('interprovincial_trial_invitation')
                ->performedOn($invitation)
                ->causedBy($actor)
                ->withProperties([
                    'event_id' => $invitation->event_id,
                    'category_event_id' => $invitation->category_event_id,
                    'registration_id' => $lockedEntry->registration_id,
                    'order_id' => $invitation->order_id,
                ])
                ->log('Paid trial invitation restored after withdrawal cancellation');
        });
    }

    public function prepare(Event $event, User $actor): InterprovincialTrialInvitationBatch
    {
        throw new \LogicException('Legacy invitation preparation is disabled; use the previewed send workflow.');

        return DB::transaction(function () use ($event, $actor): InterprovincialTrialInvitationBatch {
            $batch = InterprovincialTrialInvitationBatch::query()->lockForUpdate()
                ->where('event_id', $event->id)->where('status', InterprovincialTrialInvitationBatch::DRAFT)->latest('id')->first();
            $nominations = $event->nominations()->lockForUpdate()->with(['player.user', 'player.users', 'categoryEvent.category'])->orderBy('id')->get();
            $rows = $this->snapshotRows($event, $nominations);
            $hash = $this->snapshotHash($rows);
            $batch ??= InterprovincialTrialInvitationBatch::create([
                'event_id' => $event->id, 'status' => InterprovincialTrialInvitationBatch::DRAFT,
                'created_by_user_id' => $actor->id, 'snapshot_hash' => $hash,
            ]);
            if (! hash_equals($batch->snapshot_hash, $hash)) {
                $batch->update(['snapshot_hash' => $hash, 'snapshot_version' => $batch->snapshot_version + 1,
                    'reviewed_by_user_id' => null, 'reviewed_at' => null]);
            }
            $nominationIds = $nominations->pluck('id');
            $batch->invitations()->whereNotIn('nomination_id', $nominationIds)->delete();

            foreach ($rows as $row) {
                $existing = InterprovincialTrialInvitation::query()->where('batch_id', $batch->id)
                    ->where('nomination_id', $row['nomination_id'])->first();
                $latestStatus = $existing?->status ?? InterprovincialTrialInvitation::query()
                    ->where('event_id', $event->id)->where('nomination_id', $row['nomination_id'])
                    ->latest('id')->value('status');
                $attributes = ['event_id' => $event->id, 'category_event_id' => $row['category_event_id'],
                    'player_id' => $row['player_id'], 'recipient_email' => $row['recipient_email'],
                    'recipient_name' => $row['recipient_name']];
                if (! in_array($latestStatus, [
                    InterprovincialTrialInvitation::ACCEPTED_PENDING_PAYMENT,
                    InterprovincialTrialInvitation::PAID_CONFIRMED,
                    InterprovincialTrialInvitation::WITHDRAWN,
                    InterprovincialTrialInvitation::DECLINED,
                    'admin_declined',
                ], true)) {
                    $attributes['status'] = 'prepared';
                } elseif (! $existing) {
                    $attributes['status'] = $latestStatus;
                }
                InterprovincialTrialInvitation::updateOrCreate(
                    ['batch_id' => $batch->id, 'nomination_id' => $row['nomination_id']],
                    $attributes
                );
            }

            return $batch->fresh(['event', 'invitations.player', 'invitations.categoryEvent.category']);
        });
    }

    public function saveMessage(InterprovincialTrialInvitationBatch $batch, string $subject, string $body): InterprovincialTrialInvitationBatch
    {
        throw new \LogicException('Legacy invitation message staging is disabled; use the previewed send workflow.');

        return DB::transaction(function () use ($batch, $subject, $body): InterprovincialTrialInvitationBatch {
            $locked = InterprovincialTrialInvitationBatch::query()->lockForUpdate()->findOrFail($batch->id);
            if ($locked->status === InterprovincialTrialInvitationBatch::QUEUED) {
                throw ValidationException::withMessages(['message' => 'A queued invitation message cannot be changed.']);
            }
            $hash = $this->messageHash($subject, $body);
            if (! hash_equals((string) $locked->message_hash, $hash)) {
                $locked->update([
                    'email_subject' => $subject,
                    'email_body' => $body,
                    'message_hash' => $hash,
                    'reviewed_message_hash' => null,
                    'content_version' => $locked->content_version + 1,
                    'prepared_at' => now(),
                    'status' => InterprovincialTrialInvitationBatch::DRAFT,
                    'reviewed_by_user_id' => null,
                    'reviewed_at' => null,
                ]);
            }

            return $locked->fresh(['invitations.player', 'invitations.categoryEvent.category']);
        });
    }

    public function queueCurrentNominations(Event $event, User $actor, string $subject, string $body): array
    {
        throw new \LogicException('Legacy direct invitation sending is disabled; use the previewed send workflow.');

        return DB::transaction(function () use ($event, $actor, $subject, $body): array {
            Event::query()->lockForUpdate()->findOrFail($event->id);
            $queued = InterprovincialTrialInvitationBatch::query()
                ->where('event_id', $event->id)
                ->where('status', InterprovincialTrialInvitationBatch::QUEUED)
                ->latest('id')
                ->first();
            if ($queued) {
                return ['batch' => $queued, 'queued_count' => 0, 'already_queued' => true];
            }

            $nominations = $event->nominations()->lockForUpdate()
                ->with(['player.user', 'player.users', 'categoryEvent.category'])
                ->orderBy('id')->get();
            if ($nominations->isEmpty()) {
                throw ValidationException::withMessages(['batch' => 'Nominate at least one player before sending invitations.']);
            }
            $rows = $this->snapshotRows($event, $nominations);
            if (collect($rows)->contains(fn (array $row): bool => blank($row['recipient_email']))) {
                throw ValidationException::withMessages(['batch' => 'Every nominated player needs a directly assigned or linked account email.']);
            }

            $hash = $this->snapshotHash($rows);
            $messageHash = $this->messageHash($subject, $body);
            $batch = InterprovincialTrialInvitationBatch::query()->lockForUpdate()
                ->where('event_id', $event->id)
                ->whereIn('status', [InterprovincialTrialInvitationBatch::DRAFT, InterprovincialTrialInvitationBatch::REVIEWED])
                ->latest('id')->first();
            $batch ??= InterprovincialTrialInvitationBatch::create([
                'event_id' => $event->id,
                'status' => InterprovincialTrialInvitationBatch::DRAFT,
                'created_by_user_id' => $actor->id,
                'snapshot_hash' => $hash,
            ]);
            $snapshotChanged = ! hash_equals((string) $batch->snapshot_hash, $hash);
            $messageChanged = ! hash_equals((string) $batch->message_hash, $messageHash);
            $batch->update([
                'snapshot_hash' => $hash,
                'snapshot_version' => $batch->snapshot_version + ($snapshotChanged ? 1 : 0),
                'email_subject' => $subject,
                'email_body' => $body,
                'message_hash' => $messageHash,
                'reviewed_message_hash' => $messageHash,
                'content_version' => $batch->content_version + ($messageChanged ? 1 : 0),
                'prepared_at' => now(),
                'reviewed_by_user_id' => $actor->id,
                'reviewed_at' => now(),
            ]);

            $nominationIds = $nominations->pluck('id');
            $batch->invitations()->whereNotIn('nomination_id', $nominationIds)->delete();
            foreach ($rows as $row) {
                $invitation = InterprovincialTrialInvitation::query()
                    ->where('batch_id', $batch->id)->where('nomination_id', $row['nomination_id'])->first();
                $latestStatus = $invitation?->status ?? InterprovincialTrialInvitation::query()
                    ->where('event_id', $event->id)->where('nomination_id', $row['nomination_id'])
                    ->latest('id')->value('status');
                $attributes = [
                    'event_id' => $event->id,
                    'category_event_id' => $row['category_event_id'],
                    'player_id' => $row['player_id'],
                    'recipient_email' => $row['recipient_email'],
                    'recipient_name' => $row['recipient_name'],
                ];
                if (! in_array($latestStatus, [
                    InterprovincialTrialInvitation::ACCEPTED_PENDING_PAYMENT,
                    InterprovincialTrialInvitation::PAID_CONFIRMED,
                    InterprovincialTrialInvitation::WITHDRAWN,
                    InterprovincialTrialInvitation::DECLINED,
                    'admin_declined',
                ], true)) $attributes['status'] = 'prepared';
                elseif (! $invitation) $attributes['status'] = $latestStatus;
                InterprovincialTrialInvitation::updateOrCreate(
                    ['batch_id' => $batch->id, 'nomination_id' => $row['nomination_id']],
                    $attributes
                );
            }

            $batch->update(['status' => InterprovincialTrialInvitationBatch::REVIEWED]);
            $queuedCount = $this->claimAndQueueInvitations($batch->fresh('event'));
            $batch->update(['status' => InterprovincialTrialInvitationBatch::QUEUED, 'queued_at' => now()]);

            return ['batch' => $batch->fresh(), 'queued_count' => $queuedCount, 'already_queued' => false];
        });
    }

    public function review(InterprovincialTrialInvitationBatch $batch, User $actor, string $expectedHash, string $expectedMessageHash): InterprovincialTrialInvitationBatch
    {
        throw new \LogicException('Legacy invitation review is disabled; use the previewed send workflow.');

        return DB::transaction(function () use ($batch, $actor, $expectedHash, $expectedMessageHash): InterprovincialTrialInvitationBatch {
            $locked = InterprovincialTrialInvitationBatch::query()->lockForUpdate()->findOrFail($batch->id);
            if (! hash_equals($locked->snapshot_hash, $expectedHash)) {
                throw ValidationException::withMessages(['batch' => 'The invitation recipients changed. Prepare and review the list again.']);
            }
            if ($locked->status === InterprovincialTrialInvitationBatch::REVIEWED) return $locked;
            if ($locked->status !== InterprovincialTrialInvitationBatch::DRAFT) throw ValidationException::withMessages(['batch' => 'Only a draft invitation batch can be reviewed.']);
            if (! $locked->message_hash || ! filled($locked->email_subject) || ! filled($locked->email_body)
                || ! hash_equals($locked->message_hash, $expectedMessageHash)
                || ! hash_equals($locked->message_hash, $this->messageHash($locked->email_subject, $locked->email_body))) {
                throw ValidationException::withMessages(['message' => 'Save and review the current invitation subject and message.']);
            }
            $currentRows = $this->snapshotRows($locked->event, $locked->event->nominations()->lockForUpdate()->with(['player.user', 'player.users', 'categoryEvent.category'])->orderBy('id')->get());
            if (! hash_equals($locked->snapshot_hash, $this->snapshotHash($currentRows))) {
                throw ValidationException::withMessages(['batch' => 'Nominations or recipients changed. Prepare and review the list again.']);
            }
            if (! $locked->invitations()->exists()) throw ValidationException::withMessages(['batch' => 'Nominate at least one player before reviewing invitations.']);
            if ($locked->invitations()->whereNull('recipient_email')->exists()) throw ValidationException::withMessages(['batch' => 'Every nominated player needs a directly assigned or linked account email.']);
            $locked->update(['status' => InterprovincialTrialInvitationBatch::REVIEWED, 'reviewed_by_user_id' => $actor->id,
                'reviewed_at' => now(), 'reviewed_message_hash' => $locked->message_hash]);
            return $locked->fresh();
        });
    }

    public function queue(InterprovincialTrialInvitationBatch $batch): InterprovincialTrialInvitationBatch
    {
        throw new \LogicException('Legacy invitation queueing is disabled; use the previewed send workflow.');

        return DB::transaction(function () use ($batch): InterprovincialTrialInvitationBatch {
            $locked = InterprovincialTrialInvitationBatch::query()->lockForUpdate()->findOrFail($batch->id);
            if ($locked->status === InterprovincialTrialInvitationBatch::QUEUED) return $locked;
            if ($locked->status !== InterprovincialTrialInvitationBatch::REVIEWED) {
                throw ValidationException::withMessages(['batch' => 'Review the exact recipient list before sending invitations.']);
            }
            if (! $locked->message_hash || ! $locked->reviewed_message_hash
                || ! hash_equals($locked->message_hash, $locked->reviewed_message_hash)
                || ! hash_equals($locked->message_hash, $this->messageHash((string) $locked->email_subject, (string) $locked->email_body))) {
                throw ValidationException::withMessages(['message' => 'The invitation message changed. Review it again before queueing.']);
            }
            $currentRows = $this->snapshotRows(
                $locked->event,
                $locked->event->nominations()->lockForUpdate()
                    ->with(['player.user', 'player.users', 'categoryEvent.category'])
                    ->orderBy('id')->get()
            );
            if (! hash_equals($locked->snapshot_hash, $this->snapshotHash($currentRows))) {
                throw ValidationException::withMessages(['batch' => 'Nominations or recipients changed. Prepare and review the list again.']);
            }
            if ($locked->invitations()->whereNull('recipient_email')->exists()) {
                throw ValidationException::withMessages(['batch' => 'Every nominated player needs a directly assigned or linked account email.']);
            }
            $this->claimAndQueueInvitations($locked);
            $locked->update(['status' => InterprovincialTrialInvitationBatch::QUEUED, 'queued_at' => now()]);
            return $locked->fresh();
        });
    }

    public function retryFailed(InterprovincialTrialInvitationBatch $batch, InterprovincialTrialInvitation $invitation): bool
    {
        return DB::transaction(function () use ($batch, $invitation): bool {
            $lockedBatch = InterprovincialTrialInvitationBatch::query()->lockForUpdate()->findOrFail($batch->id);
            $locked = InterprovincialTrialInvitation::query()->lockForUpdate()->findOrFail($invitation->id);
            abort_unless((int) $locked->batch_id === (int) $lockedBatch->id
                && (int) $locked->event_id === (int) $lockedBatch->event_id, 404);

            if (in_array($locked->status, ['queued', 'sending', 'sent'], true)) return false;
            if ($locked->status !== 'failed') {
                throw ValidationException::withMessages(['invitation' => 'Only a failed invitation email can be retried.']);
            }

            $dispatch = DB::table('interprovincial_trial_mail_dispatches')->where('invitation_id', $locked->id)
                ->where('kind', 'initial')->lockForUpdate()->first();
            $log = $dispatch?->bulk_email_log_id ? BulkEmailLog::query()->lockForUpdate()->find($dispatch->bulk_email_log_id) : null;
            if (! $log || $log->mail_type !== 'interprovincial_trial_invitation'
                || $log->related_type !== InterprovincialTrialInvitation::class
                || (int) $log->related_id !== (int) $locked->id
                || $log->status !== 'failed' || $log->sent_at || $log->accepted_at) {
                throw ValidationException::withMessages(['invitation' => 'The failed invitation does not have a matching failed email log.']);
            }
            if (! app(InvitationMailSecurity::class)->logMatchesSignedSnapshot($log, $lockedBatch->event_id)) {
                $payload = $this->canonicalLegacyPayload($locked, $lockedBatch, 'initial', (string) $dispatch->request_token);
                $log->update(['recipient_email' => $payload['recipient_email'], 'recipient_name' => $payload['recipient_name'], 'payload' => $payload]);
            }

            $locked->update(['status' => 'queued', 'queued_at' => now()]);
            $log->update(['status' => 'queued', 'retry_actor_id' => auth()->id(), 'queued_at' => now(), 'failed_at' => null, 'skipped_at' => null, 'error_message' => null]);
            DB::afterCommit(fn () => $this->dispatchInvitationLog($log->id, $lockedBatch->event_id));

            return true;
        });
    }

    public function retryFailedFollowUp(Event $event, InterprovincialTrialInvitation $invitation): bool
    {
        return DB::transaction(function () use ($event, $invitation): bool {
            $locked = InterprovincialTrialInvitation::query()->lockForUpdate()->findOrFail($invitation->id);
            abort_unless((int) $locked->event_id === (int) $event->id, 404);

            if (! in_array($locked->status, ['sent', InterprovincialTrialInvitation::ACCEPTED_PENDING_PAYMENT], true)) {
                throw ValidationException::withMessages(['invitation' => 'This player is no longer eligible for a follow-up.']);
            }

            $dispatch = DB::table('interprovincial_trial_mail_dispatches as dispatches')
                ->join('bulk_email_logs as logs', 'logs.id', '=', 'dispatches.bulk_email_log_id')
                ->where('dispatches.invitation_id', $locked->id)
                ->where('dispatches.kind', 'follow_up')
                ->where('logs.status', 'failed')
                ->whereNull('logs.sent_at')
                ->orderByDesc('dispatches.id')
                ->lockForUpdate()
                ->select('dispatches.*')
                ->first();
            if (! $dispatch) return false;

            $log = BulkEmailLog::query()->lockForUpdate()->find($dispatch->bulk_email_log_id);
            if (! $log || $log->mail_type !== 'interprovincial_trial_invitation'
                || $log->related_type !== InterprovincialTrialInvitation::class
                || (int) $log->related_id !== (int) $locked->id) {
                throw ValidationException::withMessages(['invitation' => 'The failed follow-up does not have a matching email log.']);
            }
            if (! app(InvitationMailSecurity::class)->logMatchesSignedSnapshot($log, $event->id)) {
                $payload = $this->canonicalLegacyPayload($locked, $locked->batch()->firstOrFail(), 'follow_up', (string) $dispatch->request_token);
                $log->update(['recipient_email' => $payload['recipient_email'], 'recipient_name' => $payload['recipient_name'], 'payload' => $payload]);
            }

            $log->update([
                'status' => 'queued',
                'retry_actor_id' => auth()->id(),
                'queued_at' => now(),
                'failed_at' => null,
                'skipped_at' => null,
                'error_message' => null,
            ]);
            DB::afterCommit(fn () => $this->dispatchInvitationLog($log->id, $event->id));

            return true;
        });
    }

    private function claimAndQueueInvitations(InterprovincialTrialInvitationBatch $batch): int
    {
        $claimedCount = 0;
        foreach ($batch->invitations()->whereNotNull('recipient_email')
            ->where('status', 'prepared')
            ->with('categoryEvent.category')->get() as $invitation) {
            $requestToken = $this->deterministicInitialToken((int) $invitation->id);
            $claimed = DB::table('interprovincial_trial_mail_dispatches')->insertOrIgnore([
                'invitation_id' => $invitation->id,
                'request_token' => $requestToken,
                'kind' => 'initial',
                'requested_by_user_id' => $batch->created_by_user_id,
                'created_at' => now(), 'updated_at' => now(),
            ]);
            if ($claimed) {
                $payload = $this->canonicalLegacyPayload($invitation, $batch, 'initial', $requestToken);
                $log = BulkEmailLog::create([
                    'mail_type' => 'interprovincial_trial_invitation',
                    'related_type' => InterprovincialTrialInvitation::class,
                    'related_id' => $invitation->id,
                    'recipient_email' => $invitation->recipient_email,
                    'recipient_name' => $invitation->recipient_name,
                    'status' => 'queued',
                    'payload' => $payload,
                    'queued_at' => now(),
                ]);
                DB::table('interprovincial_trial_mail_dispatches')->where('invitation_id', $invitation->id)
                    ->where('request_token', $requestToken)
                    ->update(['bulk_email_log_id' => $log->id, 'updated_at' => now()]);
                DB::afterCommit(fn () => $this->dispatchInvitationLog($log->id, $batch->event_id));
                $claimedCount++;
            }
            if ($claimed) {
                $invitation->update(['status' => 'queued', 'queued_at' => $invitation->queued_at ?? now()]);
            }
        }

        return $claimedCount;
    }

    private function attemptSelection(Event $event, string $mode, ?int $invitationId, bool $lock): array
    {
        if (! in_array($mode, ['new', 'profileless', 'not_registered', 'individual'], true)) {
            throw ValidationException::withMessages(['mode' => 'Choose a supported invitation send mode.']);
        }
        $nominationQuery = $event->nominations()->unarchived()->with(['player.user', 'player.users', 'categoryEvent.category'])->orderBy('id');
        if ($lock) $nominationQuery->lockForUpdate();
        $nominations = $nominationQuery->get();
        $snapshotRows = collect($this->snapshotRows($event, $nominations))->keyBy('nomination_id');
        $invitationQuery = InterprovincialTrialInvitation::query()->where('event_id', $event->id)->orderByDesc('id');
        if ($lock) $invitationQuery->lockForUpdate();
        $allInvitations = $invitationQuery->get();
        $invitations = $allInvitations->unique('nomination_id')->keyBy('nomination_id');
        $responses = $allInvitations->where('status', '!=', 'prepared')->unique('nomination_id')->keyBy('nomination_id');
        $successfulInitialIds = DB::table('interprovincial_trial_mail_dispatches as dispatches')
            ->join('bulk_email_logs as logs', 'logs.id', '=', 'dispatches.bulk_email_log_id')
            ->where('dispatches.kind', 'initial')->where('logs.status', 'sent')->whereNotNull('logs.sent_at')
            ->pluck('dispatches.invitation_id')->map(fn ($id): int => (int) $id)->all();
        $dispatchedIds = DB::table('interprovincial_trial_mail_dispatches')->pluck('invitation_id')
            ->map(fn ($id): int => (int) $id)->all();
        $recipients = [];
        $blockers = [];
        foreach ($nominations as $nomination) {
            if ($responses->get((int) $nomination->id)?->status === 'admin_declined') continue;
            if ($mode === 'profileless' && $nomination->player_id !== null) continue;
            $row = $snapshotRows->get((int) $nomination->id);
            $invitation = $invitations->get((int) $nomination->id);
            if ($mode === 'individual' && (int) $invitation?->id !== (int) $invitationId) continue;
            $eligible = match ($mode) {
                'new', 'profileless' => ! $invitation || (! in_array((int) $invitation->id, $dispatchedIds, true) && $invitation->status === 'prepared'),
                'not_registered', 'individual' => $invitation
                    && in_array($invitation->status, ['sent', InterprovincialTrialInvitation::ACCEPTED_PENDING_PAYMENT], true)
                    && in_array((int) $invitation->id, $successfulInitialIds, true),
            };
            if (! $eligible) continue;
            if (blank($row['recipient_email']) || ! filter_var($row['recipient_email'], FILTER_VALIDATE_EMAIL)) {
                $blockers[] = ['nomination_id' => $nomination->id, 'name' => $row['recipient_name'], 'reason' => blank($row['recipient_email']) ? 'Missing linked account email' : 'Linked account email is invalid'];
                continue;
            }
            $recipients[] = [
                'invitation_id' => $invitation?->id,
                'nomination_id' => (int) $nomination->id,
                'category_event_id' => (int) $nomination->category_event_id,
                'player_id' => $nomination->player_id === null ? null : (int) $nomination->player_id,
                'name' => $row['recipient_name'],
                'email' => $row['recipient_email'],
                'contact_emails' => $row['contact_emails'],
                'category' => $nomination->categoryEvent?->category?->name,
                'status' => $invitation?->status ?? 'nominated',
            ];
        }

        if ($mode === 'individual' && count($recipients) + count($blockers) !== 1) {
            throw ValidationException::withMessages(['invitation' => 'This invitation is no longer eligible to resend.']);
        }

        return ['mode' => $mode, 'recipients' => $recipients, 'blockers' => $blockers];
    }

    private function attemptRecipientHash(array $recipients): string
    {
        return hash('sha256', json_encode(collect($recipients)->map(fn (array $row): array => [
            'invitation_id' => $row['invitation_id'],
            'nomination_id' => $row['nomination_id'],
            'player_id' => $row['player_id'],
            'category_event_id' => $row['category_event_id'],
            'email' => $row['email'],
            'contact_emails' => $row['contact_emails'],
            'name' => $row['name'],
            'category' => $row['category'],
            'status' => $row['status'],
        ])->values()->all(), JSON_THROW_ON_ERROR));
    }

    private function deterministicInitialToken(int $invitationId): string
    {
        $hex = md5('interpro-initial-invitation-'.$invitationId);

        return substr($hex, 0, 8).'-'.substr($hex, 8, 4).'-5'.substr($hex, 13, 3).'-a'.substr($hex, 17, 3).'-'.substr($hex, 20, 12);
    }

    private function snapshotRows(Event $event, $nominations): array
    {
        return $nominations->filter(fn ($nomination) => $nomination->archived_at === null)->map(function ($nomination) use ($event): array {
            abort_unless((int) $nomination->categoryEvent?->event_id === (int) $event->id, 422);
            $player = $nomination->player;
            $direct = $player?->user && filled($player->user->email) ? $player->user : null;
            $recipient = $direct ?: $player?->users?->filter(fn ($user) => filled($user->email))->sortBy('id')->first();
            return ['nomination_id' => (int) $nomination->id, 'category_event_id' => (int) $nomination->category_event_id,
                'player_id' => $nomination->player_id === null ? null : (int) $nomination->player_id,
                'recipient_email' => $recipient?->email ?? $nomination->nominee_email,
                'contact_emails' => app(\App\Services\TeamSelection\TeamSelectionContactService::class)->emails($player)
                    ->intersect(collect([$player?->email_2, $player?->email_3])->map(fn ($value) => mb_strtolower(trim((string) $value))))->values()->all(),
                'recipient_user_id' => $recipient?->id, 'recipient_name' => $nomination->display_name];
        })->sortBy('nomination_id')->values()->all();
    }

    private function snapshotHash(array $rows): string
    {
        return hash('sha256', json_encode($rows, JSON_THROW_ON_ERROR));
    }

    private function messageHash(string $subject, string $body): string
    {
        return hash('sha256', json_encode(['subject' => $subject, 'body' => $body], JSON_THROW_ON_ERROR));
    }

    private function normalizeComposition(Event $event, array $composition): array
    {
        $draft = app(RegistrationMessage::class)->draft($event);
        return [
            'subject' => (string) ($composition['subject'] ?? $draft['subject']),
            'body' => (string) ($composition['body'] ?? $draft['body']),
            'from_address' => (string) ($composition['from_address'] ?? config('mail.from.address')),
            'from_name' => (string) ($composition['from_name'] ?? config('mail.from.name')),
            'reply_to' => (string) ($composition['reply_to'] ?? config('mail.from.address')),
        ];
    }

    private function compositionHash(array $composition): string
    {
        return hash_hmac('sha256', json_encode($composition, JSON_THROW_ON_ERROR), (string) config('app.key'));
    }

    /** Render without creating invitations, so reviewing never changes a nominee's lifecycle. */
    private function renderAttemptMessages(Event $event, array $recipients, array $composition, int $reviewExpiresAt): array
    {
        $close = $event->registrationClosesAt()?->endOfDay();
        $reviewAt = \Illuminate\Support\Carbon::createFromTimestamp($reviewExpiresAt)->subMinutes(15);
        $linkExpires = $close && $close->gt($reviewAt) ? $close : $reviewAt->copy()->addDays(7);
        $rendered = [];
        foreach ($recipients as $recipient) {
            $url = ! empty($recipient['invitation_id'])
                ? \Illuminate\Support\Facades\URL::temporarySignedRoute('interprovincial-trials.invitations.show', $linkExpires, ['invitation' => $recipient['invitation_id']])
                : route('events.show', ['event' => $event->id, 'nomination' => $recipient['nomination_id']]);
            $rendered[$recipient['nomination_id']] = view('emails.interprovincial-trials.invitation', [
                'recipientName' => $recipient['name'], 'messageBody' => $composition['body'], 'invitationUrl' => $url,
            ])->render();
            foreach ($recipient['contact_emails'] as $email) {
                if ($email === mb_strtolower(trim($recipient['email']))) continue;
                $rendered[$recipient['nomination_id'].':'.$email] = view('emails.player-contact-update', [
                    'playerName' => $recipient['name'], 'messageBody' => $composition['body'],
                    'eventName' => $event->name, 'eventUrl' => $event->published ? route('events.show', $event) : null,
                ])->render();
            }
        }

        return $rendered;
    }

    private function moneyInCents(mixed $amount): int
    {
        return (int) round(((float) $amount) * 100);
    }

    private function dispatchInvitationLog(int $logId, int $eventId): void
    {
        try {
            SendInterprovincialTrialInvitationEmailJob::dispatch($logId, $eventId);
        } catch (\Throwable) {
            $log = BulkEmailLog::query()->find($logId);
            if ($log && $log->status === 'queued' && ! $log->sent_at) {
                $log->markAsFailed('Queue publication failed. Retry this invitation email.');
                if (($log->payload['kind'] ?? 'initial') === 'initial') {
                    InterprovincialTrialInvitation::query()->whereKey($log->related_id)
                        ->whereNull('sent_at')->update(['status' => 'failed']);
                }
            }
        }
    }

    private function canonicalLegacyPayload(InterprovincialTrialInvitation $invitation, InterprovincialTrialInvitationBatch $batch, string $kind, string $requestToken): array
    {
        abort_unless((int) $invitation->event_id === (int) $batch->event_id && (int) $invitation->batch_id === (int) $batch->id, 404);
        $invitation->loadMissing(['player.user', 'player.users', 'categoryEvent.category']);
        $recipient = $invitation->player?->user && filled($invitation->player->user->email)
            ? $invitation->player->user : $invitation->player?->users?->first(fn ($user) => filled($user->email));
        if (! $recipient || ! filter_var($recipient->email, FILTER_VALIDATE_EMAIL) || blank($batch->email_subject) || blank($batch->email_body)) {
            throw ValidationException::withMessages(['invitation' => 'The legacy email cannot be safely reconstructed from the current invitation and reviewed batch.']);
        }
        $payload = ['event_id' => $batch->event_id, 'invitation_id' => $invitation->id, 'mode' => $kind === 'initial' ? 'initial' : 'not_registered', 'kind' => $kind, 'request_token' => $requestToken, 'requested_by_user_id' => $batch->created_by_user_id, 'created_by' => $batch->created_by_user_id, 'snapshot_hash' => $batch->snapshot_hash, 'message_hash' => $batch->message_hash, 'content_version' => $batch->content_version, 'subject' => $batch->email_subject, 'body' => $batch->email_body, 'from_address' => config('mail.from.address'), 'from_name' => config('mail.from.name'), 'reply_to' => config('mail.from.address'), 'recipient_email' => $recipient->email, 'recipient_name' => $invitation->player?->full_name, 'related_type' => InterprovincialTrialInvitation::class, 'related_id' => $invitation->id, 'event_name' => $batch->event?->name, 'category_name' => $invitation->categoryEvent?->category?->name];
        $payload['payload_integrity'] = app(InvitationMailSecurity::class)->payloadIntegrity($payload);
        return $payload;
    }
}
