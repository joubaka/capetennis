<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class PlayerFamilyRelationship extends Model
{
    protected $guarded = [];
    protected $casts = ['revoked_at' => 'immutable_datetime', 'guardian_until' => 'immutable_datetime'];
    public function player() { return $this->belongsTo(Player::class); }
    public function user() { return $this->belongsTo(User::class); }
}
