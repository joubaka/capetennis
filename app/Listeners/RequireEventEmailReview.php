<?php

namespace App\Listeners;

use App\Models\CategoryEventRegistration;
use App\Models\Event;
use App\Models\InterprovincialTrialInvitation;
use App\Models\RegistrationOrder;
use App\Models\RegistrationPaymentRecovery;
use App\Models\TeamPaymentOrder;
use App\Models\TeamSelectionInvitation;
use App\Services\EventCommunicationService;
use Illuminate\Mail\Events\MessageSending;

/** Hold event transactional messages for recipient/content approval before transport. */
class RequireEventEmailReview
{
    public function __construct(private EventCommunicationService $communications) {}

    public function handle(MessageSending $mail): ?bool
    {
        if (isset($mail->data['player_family_access_log_id']) || isset($mail->data['player_number_reminder_log_id'])) {
            $reminder = isset($mail->data['player_number_reminder_log_id']);
            $log = \App\Models\BulkEmailLog::find($mail->data[$reminder ? 'player_number_reminder_log_id' : 'player_family_access_log_id']);
            $service = $reminder ? \App\Services\PlayerNumberReminder::class : \App\Services\PlayerFamilyAccessMail::class;
            $message = $log ? app($service)->authorizedMailable($log) : null;
            $allowed = $message && $log->status === 'sending'
                && count($mail->message->getTo()) === 1 && $mail->message->getTo()[0]->getAddress() === $log->recipient_email
                && !$mail->message->getCc() && !$mail->message->getBcc() && !$mail->message->getAttachments()
                && $mail->message->getTextBody() === null && $mail->message->getSubject() === $message->subjectLine
                && $mail->message->getHtmlBody() === $this->previewHtml($message->body)
                && count($mail->message->getFrom()) === 1 && $mail->message->getFrom()[0]->getAddress() === $message->fromAddress
                && $mail->message->getFrom()[0]->getName() === $message->fromName
                && count($mail->message->getReplyTo()) === 1 && $mail->message->getReplyTo()[0]->getAddress() === $message->replyToAddress;
            abort_unless($allowed, 409, 'Family player access email is no longer authorized.');
            return null;
        }
        if (isset($mail->data['private_registration_invitation_log_id'])) {
            $log = \App\Models\BulkEmailLog::find($mail->data['private_registration_invitation_log_id']);
            $message = $log ? app(\App\Services\PrivateRegistrationInvitationService::class)->authorizedMailable($log) : null;
            $allowed = $message && $log->status === 'sending'
                && count($mail->message->getTo()) === 1 && $mail->message->getTo()[0]->getAddress() === $log->recipient_email
                && !$mail->message->getCc() && !$mail->message->getBcc() && !$mail->message->getAttachments()
                && $mail->message->getTextBody() === null && $mail->message->getSubject() === $message->subjectLine
                && $mail->message->getHtmlBody() === $this->previewHtml($message->body)
                && count($mail->message->getFrom()) === 1 && $mail->message->getFrom()[0]->getAddress() === $message->fromAddress
                && $mail->message->getFrom()[0]->getName() === $message->fromName
                && count($mail->message->getReplyTo()) === 1 && $mail->message->getReplyTo()[0]->getAddress() === $message->replyToAddress;
            abort_unless($allowed, 409, 'Private registration invitation is no longer authorized.');
            return null;
        }
        if (($mail->data['eventUpdateDelivery'] ?? null) instanceof \App\Models\PlusEventUpdateDelivery) {
            $delivery = $mail->data['eventUpdateDelivery']->fresh();
            $service = app(\App\Services\PlusEventUpdateService::class);
            abort_unless($delivery && $delivery->status === 'sending' && $delivery->claimed_at && $service->current($delivery), 409, 'Event update is no longer authorized.');
            $message = new \App\Mail\PlusEventUpdateMail($delivery);
            $allowed = count($mail->message->getTo()) === 1 && $mail->message->getTo()[0]->getAddress() === $delivery->recipient
                && ! $mail->message->getCc() && ! $mail->message->getBcc() && ! $mail->message->getAttachments()
                && $mail->message->getTextBody() === null && $mail->message->getSubject() === $message->subjectLine()
                && $message->canonicalHtml((string) $mail->message->getHtmlBody()) === $message->canonicalHtml($message->body())
                && count($mail->message->getFrom()) === 1 && $mail->message->getFrom()[0]->getAddress() === config('mail.from.address')
                && $mail->message->getFrom()[0]->getName() === config('mail.from.name')
                && count($mail->message->getReplyTo()) === 1 && $mail->message->getReplyTo()[0]->getAddress() === config('mail.from.address')
                && $mail->message->getReplyTo()[0]->getName() === config('mail.from.name');
            abort_unless($allowed, 409, 'Event update content is no longer authorized.');
            return null;
        }
        if (($mail->data['morningDigestDelivery'] ?? null) instanceof \App\Models\PlusDigestDelivery) {
            $delivery = $mail->data['morningDigestDelivery']->fresh();
            $service = app(\App\Services\PlusMorningDigestService::class);
            if (! ($delivery && $delivery->status === 'sending' && $delivery->claimed_at && $service->current($delivery))) throw new \App\Exceptions\MorningDigestAuthorizationException('Morning digest is no longer authorized.');
            $message = new \App\Mail\PlusMorningDigestMail($delivery);
            $allowed = count($mail->message->getTo()) === 1 && $mail->message->getTo()[0]->getAddress() === $delivery->recipient
                && ! $mail->message->getCc() && ! $mail->message->getBcc() && ! $mail->message->getAttachments()
                && $mail->message->getTextBody() === null && $mail->message->getSubject() === $message->subjectLine()
                && $message->canonicalHtml((string) $mail->message->getHtmlBody()) === $message->canonicalHtml($message->body())
                && count($mail->message->getFrom()) === 1 && $mail->message->getFrom()[0]->getAddress() === config('mail.from.address')
                && $mail->message->getFrom()[0]->getName() === config('mail.from.name')
                && count($mail->message->getReplyTo()) === 1 && $mail->message->getReplyTo()[0]->getAddress() === config('mail.from.address')
                && $mail->message->getReplyTo()[0]->getName() === config('mail.from.name');
            if (! $allowed) throw new \App\Exceptions\MorningDigestAuthorizationException('Morning digest content is no longer authorized.');
            return null;
        }
        if (isset($mail->data['cavaliers_report_log_id'])) {
            $log = \App\Models\BulkEmailLog::find($mail->data['cavaliers_report_log_id']);
            $message = $log ? app(\App\Services\CavaliersRosterReport::class)->authorizedMailable($log) : null;
            $attachments = $mail->message->getAttachments();
            $allowed = $message && $log->status === 'sending'
                && count($mail->message->getTo()) === 1 && strtolower($mail->message->getTo()[0]->getAddress()) === strtolower($log->recipient_email)
                && ! $mail->message->getCc() && ! $mail->message->getBcc() && $mail->message->getTextBody() === null
                && $mail->message->getSubject() === $message->subjectLine
                && $mail->message->getHtmlBody() === $this->previewHtml($message->body)
                && count($attachments) === 1 && $attachments[0]->getFilename() === 'nomination-review.pdf'
                && $attachments[0]->getMediaType().'/'.$attachments[0]->getMediaSubtype() === 'application/pdf'
                && $attachments[0]->getBody() === base64_decode($log->payload['pdf'], true)
                && count($mail->message->getFrom()) === 1 && $mail->message->getFrom()[0]->getAddress() === $message->fromAddress
                && $mail->message->getFrom()[0]->getName() === $message->fromName
                && count($mail->message->getReplyTo()) === 1 && $mail->message->getReplyTo()[0]->getAddress() === $message->replyToAddress;
            if (! $allowed) throw new \App\Exceptions\SelectionPreviewMailAuthorizationException;
            return null;
        }
        if (($mail->data['publicationDelivery'] ?? null) instanceof \App\Models\PlusPublicationDelivery) {
            $delivery = $mail->data['publicationDelivery']->fresh();
            $service = app(\App\Services\PlusPublicationNotificationService::class);
            abort_unless($delivery && $delivery->status === 'sending' && $delivery->claimed_at && $service->current($delivery), 409, 'Publication notification is no longer authorized.');
            $message = new \App\Mail\PlusPublicationMail($delivery);
            $checks = [
                'recipient' => count($mail->message->getTo()) === 1 && $mail->message->getTo()[0]->getAddress() === $delivery->recipient,
                'copies' => ! $mail->message->getCc() && ! $mail->message->getBcc() && ! $mail->message->getAttachments(),
                'text' => $mail->message->getTextBody() === null,
                'subject' => $mail->message->getSubject() === $message->subjectLine(),
                'body' => $message->canonicalHtml((string) $mail->message->getHtmlBody()) === $message->canonicalHtml($message->body()),
                'from' => count($mail->message->getFrom()) === 1 && $mail->message->getFrom()[0]->getAddress() === config('mail.from.address')
                    && $mail->message->getFrom()[0]->getName() === config('mail.from.name'),
                'reply' => count($mail->message->getReplyTo()) === 1 && $mail->message->getReplyTo()[0]->getAddress() === config('mail.from.address')
                    && $mail->message->getReplyTo()[0]->getName() === config('mail.from.name'),
            ];
            foreach ($checks as $check => $allowed) abort_unless($allowed, 409, 'Publication notification content is no longer authorized: '.$check.'.');
            return null;
        }
        if (isset($mail->data['player_plus_notification_log_id'])) {
            $log = \App\Models\BulkEmailLog::find($mail->data['player_plus_notification_log_id']);
            $message = $log ? app(\App\Services\Performance\PlayerPlusNotifications::class)->authorizedMailable($log) : null;
            $allowed = $message && $log->status === 'sending'
                && count($mail->message->getTo()) === 1 && $mail->message->getTo()[0]->getAddress() === $log->recipient_email
                && ! $mail->message->getCc() && ! $mail->message->getBcc() && ! $mail->message->getAttachments()
                && $mail->message->getTextBody() === null && $mail->message->getSubject() === $message->subjectLine
                && $mail->message->getHtmlBody() === $this->previewHtml($message->body)
                && count($mail->message->getFrom()) === 1 && $mail->message->getFrom()[0]->getAddress() === config('mail.from.address')
                && $mail->message->getFrom()[0]->getName() === $message->fromName
                && count($mail->message->getReplyTo()) === 1 && $mail->message->getReplyTo()[0]->getAddress() === $message->replyToAddress;
            abort_unless($allowed, 409, 'Player Plus notification is no longer authorized.');
            return null;
        }
        if (isset($mail->data['player_registration_update_log_id'])) {
            $log = \App\Models\BulkEmailLog::find($mail->data['player_registration_update_log_id']);
            $message = $log ? app(\App\Services\PlayerRegistrationUpdateService::class)->authorizedMailable($log) : null;
            $allowed = $message && $log->status === 'sending'
                && count($mail->message->getTo()) === 1 && $mail->message->getTo()[0]->getAddress() === $log->recipient_email
                && ! $mail->message->getCc() && ! $mail->message->getBcc() && ! $mail->message->getAttachments()
                && $mail->message->getTextBody() === null && $mail->message->getSubject() === $message->subjectLine
                && $mail->message->getHtmlBody() === $this->previewHtml($message->body)
                && count($mail->message->getFrom()) === 1 && $mail->message->getFrom()[0]->getAddress() === config('mail.from.address')
                && $mail->message->getFrom()[0]->getName() === $message->fromName
                && count($mail->message->getReplyTo()) === 1 && $mail->message->getReplyTo()[0]->getAddress() === $message->replyToAddress;
            abort_unless($allowed, 409, 'Player registration update is no longer authorized.');
            return null;
        }
        if (isset($mail->data['scoring_order_of_play_log_id'])) {
            $log = \App\Models\BulkEmailLog::find($mail->data['scoring_order_of_play_log_id']);
            $message = $log ? app(\App\Services\Scoring\OrderOfPlayDelivery::class)->authorizedMailable($log) : null;
            $attachments = $mail->message->getAttachments();
            $allowed = $message && $log->status === 'sending'
                && count($mail->message->getTo()) === 1 && $mail->message->getTo()[0]->getAddress() === $log->recipient_email
                && ! $mail->message->getCc() && ! $mail->message->getBcc() && $mail->message->getTextBody() === null
                && $mail->message->getSubject() === $message->subjectLine
                && $mail->message->getHtmlBody() === $this->previewHtml($message->body)
                && count($attachments) === 1 && $attachments[0]->getFilename() === $log->payload['filename']
                && $attachments[0]->getMediaType().'/'.$attachments[0]->getMediaSubtype() === 'application/pdf'
                && $attachments[0]->getBody() === base64_decode($log->payload['pdf'], true)
                && count($mail->message->getFrom()) === 1 && $mail->message->getFrom()[0]->getAddress() === config('mail.from.address')
                && $mail->message->getFrom()[0]->getName() === $message->fromName
                && count($mail->message->getReplyTo()) === 1 && $mail->message->getReplyTo()[0]->getAddress() === $message->replyToAddress;
            abort_unless($allowed, 409, 'Order of play email is no longer authorized.');
            return null;
        }
        if (isset($mail->data['finance_report_log_id'])) {
            $log = \App\Models\BulkEmailLog::find($mail->data['finance_report_log_id']);
            $message = $log ? app(\App\Services\EventFinanceReportDelivery::class)->authorizedMailable($log) : null;
            $attachments = $mail->message->getAttachments();
            $allowed = $message && $log->status === 'sending'
                && count($mail->message->getTo()) === 1 && $mail->message->getTo()[0]->getAddress() === $log->recipient_email
                && !$mail->message->getCc() && !$mail->message->getBcc() && $mail->message->getTextBody() === null
                && $mail->message->getSubject() === $log->payload['subject']
                && $mail->message->getHtmlBody() === $this->previewHtml($log->payload['body'])
                && count($attachments) === 1 && $attachments[0]->getFilename() === $log->payload['filename']
                && $attachments[0]->getMediaType().'/'.$attachments[0]->getMediaSubtype() === 'application/pdf'
                && $attachments[0]->getBody() === base64_decode($log->payload['pdf'], true);
            abort_unless($allowed, 409, 'Finance report email is no longer authorized.');
            return null;
        }
        if (isset($mail->data['team_decline_notification_log_id'])) {
            $log = \App\Models\BulkEmailLog::find($mail->data['team_decline_notification_log_id']);
            $message = $log ? app(\App\Services\TeamSelection\TeamSelectionDeclineNotificationService::class)->authorizedMailable($log) : null;
            $allowed = $message && $log->status === 'sending'
                && count($mail->message->getTo()) === 1 && $mail->message->getTo()[0]->getAddress() === $log->recipient_email
                && ! $mail->message->getCc() && ! $mail->message->getBcc() && ! $mail->message->getAttachments()
                && $mail->message->getTextBody() === null && $mail->message->getSubject() === $message->subjectLine
                && $mail->message->getHtmlBody() === $this->previewHtml($message->body)
                && count($mail->message->getFrom()) === 1 && $mail->message->getFrom()[0]->getAddress() === config('mail.from.address')
                && $mail->message->getFrom()[0]->getName() === $message->fromName
                && count($mail->message->getReplyTo()) === 1 && $mail->message->getReplyTo()[0]->getAddress() === $message->replyToAddress;
            abort_unless($allowed, 409, 'Team invitation decline notification is no longer authorized.');
            return null;
        }
        if (isset($mail->data['team_confirmation_log_id']) || isset($mail->data['team_withdrawal_log_id'])) {
            $withdrawal = isset($mail->data['team_withdrawal_log_id']);
            $log = \App\Models\BulkEmailLog::find($mail->data[$withdrawal ? 'team_withdrawal_log_id' : 'team_confirmation_log_id']);
            $service = $withdrawal ? \App\Services\TeamWithdrawalNotificationService::class : \App\Services\TeamRegistrationConfirmationService::class;
            $message = $log ? app($service)->authorizedMailable($log) : null;
            $allowed = $message && $log->status === 'sending'
                && count($mail->message->getTo()) === 1 && $mail->message->getTo()[0]->getAddress() === $log->recipient_email
                && ! $mail->message->getCc() && ! $mail->message->getBcc() && ! $mail->message->getAttachments()
                && $mail->message->getTextBody() === null && $mail->message->getSubject() === $message->subjectLine
                && $mail->message->getHtmlBody() === $this->previewHtml($message->body)
                && count($mail->message->getFrom()) === 1 && $mail->message->getFrom()[0]->getAddress() === config('mail.from.address')
                && $mail->message->getFrom()[0]->getName() === $message->fromName
                && count($mail->message->getReplyTo()) === 1 && $mail->message->getReplyTo()[0]->getAddress() === $message->replyToAddress;
            abort_unless($allowed, 409, 'Team registration confirmation is no longer authorized.');
            return null;
        }
        if (isset($mail->data['selection_preview_log_id'])) {
            $log = \App\Models\BulkEmailLog::find($mail->data['selection_preview_log_id']);
            $message = $log ? app(\App\Services\SelectionPreviewShareService::class)->authorizedMailable($log) : null;
            $allowed = $message && $log->status === 'sending'
                && count($mail->message->getTo()) === 1 && strtolower($mail->message->getTo()[0]->getAddress()) === strtolower($log->recipient_email)
                && ! $mail->message->getCc() && ! $mail->message->getBcc() && ! $mail->message->getAttachments()
                && $mail->message->getTextBody() === null && $mail->message->getSubject() === $message->subjectLine
                && $mail->message->getHtmlBody() === $this->previewHtml($message->body);
            if (! $allowed) throw new \App\Exceptions\SelectionPreviewMailAuthorizationException;
            return null;
        }
        // System result notifications have their own durable, recipient-specific
        // authorization. This exception does not authorize arbitrary event mail.
        if (($mail->data['resultNotification'] ?? null) instanceof \App\Models\MatchResultNotification) {
            $notification = $mail->data['resultNotification']->fresh();
            $service = app(\App\Services\MatchResultNotificationService::class);
            $message = new \App\Mail\MatchResultMail($notification);
            $replyTo = $service->replyTo($notification);
            $actualReplyTo = collect($mail->message->getReplyTo())->map(fn ($address) => $address->getAddress())->sort()->values()->all();
            $checks = [
                'claim' => $notification->status === 'sending' && $notification->claimed_at,
                'snapshot' => $service->current($notification),
                'recipient' => count($mail->message->getTo()) === 1 && $mail->message->getTo()[0]->getAddress() === $notification->recipient,
                'copies' => !$mail->message->getCc() && !$mail->message->getBcc(),
                'alternatives' => $mail->message->getTextBody() === null && !$mail->message->getAttachments(),
                'subject' => $mail->message->getSubject() === $message->subjectLine(),
                'body' => $message->canonicalHtml((string) $mail->message->getHtmlBody()) === $message->canonicalHtml($message->body($replyTo)),
                'reply' => $actualReplyTo === $replyTo,
            ];
            foreach ($checks as $check => $allowed) abort_unless($allowed, 409, 'Result notification is no longer authorized: '.$check.'.');
            return null;
        }
        if (in_array($mail->data['__laravel_mailable'] ?? null, [\App\Mail\WithdrawalAdminMail::class, \App\Mail\WithdrawalPlayerMail::class, \App\Mail\DailyWithdrawalSummaryMail::class], true)) {
            $expected = app(\App\Services\IndividualWithdrawalMailAuthorization::class)->expected($mail);
            $allowed = $expected && ! $mail->message->getCc() && ! $mail->message->getBcc() && ! $mail->message->getAttachments()
                && $mail->message->getSubject() === $expected->envelope()->subject
                && $mail->message->getHtmlBody() === $this->previewHtml($expected->render())
                && $mail->message->getTextBody() === (string) app(\Illuminate\Mail\Markdown::class)->renderText($expected->content()->markdown, $expected->buildViewData())
                && count($mail->message->getFrom()) === 1 && $mail->message->getFrom()[0]->getAddress() === config('mail.from.address')
                && $mail->message->getFrom()[0]->getName() === config('mail.from.name')
                && ! $mail->message->getReplyTo();
            abort_unless($allowed, 409, 'Individual withdrawal notice is no longer authorized.');
            return null;
        }
        if (($mail->data['event_mail_reviewed'] ?? false) === true) return null;

        $events = $this->events($mail->data);
        $scoped = $events->filter(fn (Event $event) => $event->isTeam() || $event->isInterprovincialTrials());
        if ($scoped->isEmpty()) return null;
        // A mixed-event refund/confirmation must never leak another event's details into a manager's draft.
        if ($events->count() !== 1) {
            \Illuminate\Support\Facades\Log::warning('Mixed-event email held: separate messages are required for manual review.', [
                'event_ids' => $events->pluck('id')->all(),
            ]);

            app(\App\Services\OutboundMailHistory::class)->held($mail);
            return false;
        }
        $event = $scoped->first();
        $subject = (string) $mail->message->getSubject();
        $html = $mail->message->getHtmlBody() ?? nl2br(e($mail->message->getTextBody() ?? ''));
        $recipients = collect([...$mail->message->getTo(), ...$mail->message->getCc(), ...$mail->message->getBcc()])
            ->unique(fn ($address) => mb_strtolower($address->getAddress()))
            ->map(fn ($address) => ['email' => $address->getAddress(), 'name' => $address->getName(), 'kind' => 'transaction', 'subject' => $subject, 'html' => $html])->values()->all();
        $source = 'transaction-mail:'.$event->id.':'.hash('sha256', json_encode([$subject, $recipients], JSON_THROW_ON_ERROR));
        $this->communications->draftFixed($event, $source, $recipients, $subject);

        app(\App\Services\OutboundMailHistory::class)->held($mail);
        return false;
    }

    private function previewHtml(string $html): string
    {
        $reference = (new \Symfony\Component\Mime\Email)->html($html);
        // Compare exact approved content after the same registered transformation
        // that has already run on the actual message. Never normalize submitted HTML.
        foreach (app('events')->getRawListeners()[MessageSending::class] ?? [] as $listener) {
            $class = is_array($listener) ? $listener[0] : $listener;
            if (is_object($class)) $class = get_class($class);
            if (! is_string($class)) continue;
            $class = explode('@', $class)[0];
            if ($class === self::class) break;
            if ($class === \Fedeisas\LaravelMailCssInliner\CssInlinerPlugin::class) {
                app($class)->handle(new MessageSending($reference, []));
            }
        }

        return $reference->getHtmlBody();
    }

    private function events(array $data): \Illuminate\Support\Collection
    {
        $events = collect();
        foreach ($data as $value) {
            if ($value instanceof Event) $events->push($value);
            elseif ($value instanceof TeamPaymentOrder) $events->push($value->event);
            elseif ($value instanceof RegistrationOrder) {
                foreach ($value->items as $item) $events->push($item->category_event?->event);
            } elseif ($value instanceof CategoryEventRegistration) $events->push($value->categoryEvent?->event);
            elseif ($value instanceof TeamSelectionInvitation || $value instanceof InterprovincialTrialInvitation) $events->push($value->event);
            elseif ($value instanceof RegistrationPaymentRecovery) {
                if ($value->order) $events = $events->concat($this->events(['order' => $value->order]));
            } elseif ($value instanceof \Illuminate\Support\Collection || is_array($value)) {
                $events = $events->concat($this->events($value instanceof \Illuminate\Support\Collection ? $value->all() : $value));
            }
        }

        return $events->filter(fn ($event) => $event instanceof Event)->unique('id')->values();
    }
}
