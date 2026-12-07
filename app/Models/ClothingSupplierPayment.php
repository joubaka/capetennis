<?php
namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ClothingSupplierPayment extends Model
{
    protected $guarded = [];
    protected $casts = ['amount_cents' => 'integer', 'paid_on' => 'date'];
    protected static function booted(): void
    {
        $guard = fn () => throw \Illuminate\Validation\ValidationException::withMessages(['payment' => 'Supplier payment evidence is immutable.']);
        static::updating($guard); static::deleting($guard);
    }
}
