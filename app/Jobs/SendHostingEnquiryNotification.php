<?php

namespace App\Jobs;

use App\Mail\HostingEnquiryMail;
use App\Models\HostingEnquiry;
use App\Models\HostingEnquiryNotification;
use App\Services\MailAccountManager;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\Middleware\RateLimited;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\RateLimiter;
use Throwable;

class SendHostingEnquiryNotification implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $maxExceptions = 1;

    public int $tries = 0;

    public function __construct(public int $notificationId) {}

    public function retryUntil(): \DateTimeInterface
    {
        return now()->addHour();
    }

    public function middleware(): array
    {
        return [new RateLimited('outbound-mail')];
    }

    public function handle(MailAccountManager $accounts): void
    {
        // Claim before transport so a worker replay cannot retry ambiguous SMTP outcomes.
        if (! HostingEnquiryNotification::whereKey($this->notificationId)->where('status', 'queued')->update(['status' => 'sending'])) {
            return;
        }

        $notification = HostingEnquiryNotification::findOrFail($this->notificationId);
        try {
            $enquiry = HostingEnquiry::findOrFail($notification->hosting_enquiry_id);
            $forAdmin = $notification->admin_id !== null;
            $email = $forAdmin
                ? HostingEnquiryNotification::reviewers()->find($notification->admin_id)?->email
                : $enquiry->email;

            if (! $email || ($forAdmin && ! filter_var($email, FILTER_VALIDATE_EMAIL))) {
                $notification->update(['status' => 'skipped']);

                return;
            }

            // The public form accepts unverified addresses. Bound confirmation mail across IPs.
            if (! $forAdmin && RateLimiter::hit('hosting-enquiry-confirmation:'.hash('sha256', strtolower(trim($email))), 3600) > 3) {
                $notification->update(['status' => 'skipped']);

                return;
            }

            Mail::mailer($accounts->getMailer())->to($email)->send(new HostingEnquiryMail($enquiry->id, $forAdmin));
            $notification->update(['status' => 'sent', 'sent_at' => now()]);
        } catch (Throwable $exception) {
            $notification->update(['status' => 'needs_review']);
            throw $exception;
        }
    }
}
