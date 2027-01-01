<?php

namespace App\Models;

use App\Jobs\SendHostingEnquiryNotification;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Throwable;

class HostingEnquiryNotification extends Model
{
    protected $fillable = ['hosting_enquiry_id', 'admin_id', 'status', 'sent_at'];

    public static function reviewers(): Builder
    {
        return User::whereHas('roles', fn ($query) => $query->where('name', 'super-user')->where('guard_name', 'web'));
    }

    public static function queueForNewEnquiry(HostingEnquiry $enquiry): void
    {
        self::queueRecipient($enquiry->id, null);
        foreach (self::reviewers()->select('users.id')->lazyById(100) as $admin) {
            self::queueRecipient($enquiry->id, $admin->id);
        }
    }

    private static function queueRecipient(int $enquiryId, ?int $adminId): void
    {
        $notification = self::create([
            'hosting_enquiry_id' => $enquiryId,
            'admin_id' => $adminId,
            'status' => 'queued',
        ]);

        DB::afterCommit(function () use ($notification) {
            try {
                Bus::dispatch((new SendHostingEnquiryNotification($notification->id))->onConnection('database')->afterCommit());
            } catch (Throwable) {
                // Preserve the submitted enquiry and isolate failures between recipients.
                self::whereKey($notification->id)->where('status', 'queued')->update(['status' => 'needs_review']);
            }
        });
    }
}
