<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class RegistrationOrderItems extends Model
{
    use HasFactory;

    protected $casts = ['camp_participation' => 'array'];

    protected static function booted(): void
    {
        static::updating(function (self $item) {
            if ($item->getOriginal('camp_participation') !== null && $item->isDirty(['camp_participation', 'item_price', 'player_id', 'category_event_id', 'registration_id', 'order_id', 'user_id'])) {
                throw new \RuntimeException('The purchased camp participation snapshot cannot be changed.');
            }
        });
    }

    public function registration()
    {
        return $this->belongsTo(Registration::class);
    }

    public function category_event()
    {
       
        return $this->belongsTo(CategoryEvent::class,'category_event_id','id');
  
    }
    public function user()
    {
       
        return $this->belongsTo(User::class,'user_id','id');
  
    }

    public function player()
    {

        return $this->belongsTo(Player::class,'player_id','id');

    }

    public function order()
    {
        return $this->belongsTo(RegistrationOrder::class, 'order_id', 'id');
    }



}
