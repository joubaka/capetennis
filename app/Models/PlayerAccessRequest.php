<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class PlayerAccessRequest extends Model
{
    protected $guarded = [];
    protected $hidden = ['token_hash'];
    protected $casts = ['email_confirmed_at' => 'immutable_datetime', 'expires_at' => 'immutable_datetime', 'decided_at' => 'immutable_datetime'];
    public function player() { return $this->belongsTo(Player::class); }
    public function creator() { return $this->belongsTo(User::class, 'created_by'); }
    public function target() { return $this->belongsTo(User::class, 'target_user_id'); }
    public function getRouteKeyName(): string { return 'reference'; }
}
