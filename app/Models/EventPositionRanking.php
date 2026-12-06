<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class EventPositionRanking extends Model
{
    protected $guarded = ['id'];
    protected $casts = ['draw_ids' => 'array', 'published' => 'boolean', 'year' => 'integer', 'revision' => 'integer'];

    public function event() { return $this->belongsTo(Event::class); }
}
