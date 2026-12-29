<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class CtrPublicApproval extends Model
{
    protected $primaryKey = 'event_id';

    public $incrementing = false;

    protected $casts = ['approved' => 'boolean', 'excluded' => 'boolean'];
}
