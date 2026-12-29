<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class InstagramEventWrap extends Model
{
    protected $fillable = ['event_id', 'content', 'checked_at'];

    protected $casts = ['content' => 'array', 'checked_at' => 'datetime'];

    public function event(): BelongsTo
    {
        return $this->belongsTo(Event::class);
    }
}
