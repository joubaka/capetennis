<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class HostingEnquiry extends Model
{
    protected $fillable = [
        'submission_token', 'contact_name', 'email', 'phone', 'region',
        'town', 'event_type', 'timing', 'details',
    ];

    protected $hidden = ['submission_token'];
}
