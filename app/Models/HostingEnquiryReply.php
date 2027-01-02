<?php

namespace App\Models;

use App\Jobs\SendHostingEnquiryReply;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Throwable;

class HostingEnquiryReply extends Model
{
    protected $fillable = ['hosting_enquiry_id', 'admin_id', 'recipient', 'body', 'status', 'sent_at'];

    protected $casts = ['sent_at' => 'datetime'];

    public static function queueReply(HostingEnquiry $enquiry, int $adminId, string $body): self
    {
        $reply = self::create([
            'hosting_enquiry_id' => $enquiry->id,
            'admin_id' => $adminId,
            'recipient' => $enquiry->email,
            'body' => $body,
            'status' => 'queued',
        ]);

        DB::afterCommit(function () use ($reply) {
            try {
                Bus::dispatch((new SendHostingEnquiryReply($reply->id))->onConnection('database')->afterCommit());
            } catch (Throwable) {
                self::whereKey($reply->id)->where('status', 'queued')->update(['status' => 'needs_review']);
            }
        });

        return $reply;
    }
}
