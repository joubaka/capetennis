<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class PayfastOnsiteAttempt extends Model
{
    protected $guarded = [];

    protected $casts = ['result' => 'encrypted:array'];
}
