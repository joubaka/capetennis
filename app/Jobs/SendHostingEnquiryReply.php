<?php

namespace App\Jobs;

use App\Mail\HostingEnquiryReplyMail;
use App\Models\HostingEnquiry;
use App\Models\HostingEnquiryNotification;
use App\Models\HostingEnquiryReply;
use App\Services\MailAccountManager;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Mail\SentMessage;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\Middleware\RateLimited;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use RuntimeException;
use Throwable;

class SendHostingEnquiryReply implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $maxExceptions = 1;

    public int $tries = 0;

    public function __construct(public int $replyId) {}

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
        // The claim must survive worker failure or an ambiguous SMTP response.
        if (! HostingEnquiryReply::whereKey($this->replyId)->where('status', 'queued')->update(['status' => 'sending'])) {
            return;
        }

        try {
            $reply = HostingEnquiryReply::findOrFail($this->replyId);
            $enquiry = HostingEnquiry::findOrFail($reply->hosting_enquiry_id);
            if ($enquiry->status === 'closed' || $enquiry->email !== $reply->recipient
                || ! HostingEnquiryNotification::reviewers()->whereKey($reply->admin_id)->exists()) {
                $reply->update(['status' => 'skipped']);

                return;
            }

            $sent = Mail::mailer($accounts->getMailer())->to($reply->recipient)
                ->send(new HostingEnquiryReplyMail($enquiry->id, $reply->body));
            if (! $sent instanceof SentMessage) {
                throw new RuntimeException('Hosting enquiry reply was not accepted by the mail transport.');
            }

            DB::transaction(function () use ($enquiry, $reply) {
                // Never overwrite a closure or a changed recipient during transport.
                $current = HostingEnquiry::lockForUpdate()->findOrFail($enquiry->id);
                if ($current->status === 'new' && $current->email === $reply->recipient) {
                    $current->status = 'contacted';
                    $current->saveOrFail();
                }
                $reply->update(['status' => 'sent', 'sent_at' => now()]);
            });
        } catch (Throwable $error) {
            $this->failed($error);
            throw $error;
        }
    }

    public function failed(?Throwable $error): void
    {
        HostingEnquiryReply::whereKey($this->replyId)->whereIn('status', ['queued', 'sending'])
            ->update(['status' => 'needs_review']);
    }
}
