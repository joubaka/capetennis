<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class InstagramWeeklyWrap extends Model
{
    protected $fillable = ['week_of', 'content', 'status', 'approved_by', 'approved_at', 'container_id', 'media_id'];

    protected $casts = ['content' => 'array', 'approved_at' => 'datetime'];
}
