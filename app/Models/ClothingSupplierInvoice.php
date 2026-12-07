<?php
namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ClothingSupplierInvoice extends Model
{
    protected $guarded = [];
    protected $casts = ['amount_cents' => 'integer', 'invoice_on' => 'date'];
    protected static function booted(): void
    {
        $guard = fn () => throw \Illuminate\Validation\ValidationException::withMessages(['invoice' => 'Supplier evidence is immutable; append an accounting reversal.']);
        static::updating($guard); static::deleting($guard);
    }
    public function payment() { return $this->hasOne(ClothingSupplierPayment::class, 'invoice_id'); }
    public function reversal() { return $this->hasOne(self::class, 'reversal_of_id'); }
    public function recorder() { return $this->belongsTo(User::class, 'recorded_by'); }
}
