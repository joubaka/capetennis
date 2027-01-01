<?php

namespace App\Mail;

use Illuminate\Mail\Mailable;

class HostingEnquiryMail extends Mailable
{
    public function __construct(public int $enquiryId, public bool $forAdmin) {}

    public function build(): static
    {
        return $this->subject($this->forAdmin ? 'New Cape Tennis hosting enquiry' : 'We received your Cape Tennis hosting enquiry')
            ->view('emails.hosting-enquiry');
    }
}
