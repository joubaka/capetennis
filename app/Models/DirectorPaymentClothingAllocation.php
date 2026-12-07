<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\ValidationException;

class DirectorPaymentClothingAllocation extends Model
{
    protected $guarded = ['id'];

    protected $casts = ['amount_cents' => 'integer', 'actual_paid_on' => 'date', 'source_date_was_unknown' => 'boolean'];

    protected static function booted(): void
    {
        static::updating(fn () => throw ValidationException::withMessages(['allocation' => 'Recorded clothing allocations are immutable.']));
        static::deleting(fn () => throw ValidationException::withMessages(['allocation' => 'Recorded clothing allocations cannot be deleted.']));
    }

    public function source() { return $this->belongsTo(EventPayout::class, 'source_payout_id'); }
    public function adjustment() { return $this->belongsTo(EventPayout::class, 'registration_adjustment_id'); }
    public function clothing() { return $this->belongsTo(RegionalClothingSettlement::class, 'clothing_settlement_id'); }
}
