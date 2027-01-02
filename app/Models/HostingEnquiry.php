<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasOne;

class HostingEnquiry extends Model
{
    protected $fillable = [
        'submission_token', 'contact_name', 'email', 'phone', 'region',
        'town', 'event_type', 'timing', 'details',
    ];

    protected $hidden = ['submission_token'];

    public function latestReply(): HasOne
    {
        return $this->hasOne(HostingEnquiryReply::class)->latestOfMany();
    }

    public function replyToken(int $adminId): string
    {
        // Bind the reviewed mailbox and conversation state, including other staff replies.
        $snapshot = [$this->id, $adminId, $this->email, $this->status, $this->latestReply?->id, $this->latestReply?->status];

        return hash_hmac('sha256', json_encode($snapshot, JSON_THROW_ON_ERROR), config('app.key'));
    }
}
