<?php

namespace App\Mail;

use Illuminate\Mail\Mailable;

class HostingEnquiryReplyMail extends Mailable
{
    public function __construct(public int $enquiryId, public string $body) {}

    public function build(): static
    {
        return $this->subject("Cape Tennis hosting enquiry #{$this->enquiryId}")
            ->view('emails.hosting-enquiry-reply');
    }
}
