<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class PaymentMethod extends Model
{
    use \App\Models\Concerns\Auditable;

    protected $fillable = [
        'name',
        'code',
        'type',
        'requires_reference',
        'is_cash',
        'is_active',
        'is_refund',
    ];

    protected $casts = [
        'requires_reference' => 'boolean',
        'is_cash' => 'boolean',
        'is_active' => 'boolean',
        'is_refund' => 'boolean',
    ];

    /*
    |--------------------------------------------------------------------------
    | RELATIONSHIPS
    |--------------------------------------------------------------------------
    */

    // One payment method can be used in many order payments
    public function orderPayments()
    {
        return $this->hasMany(OrderPayment::class);
    }
}
