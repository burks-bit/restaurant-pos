<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class OrderHead extends Model
{
    use \App\Models\Concerns\Auditable;

    /** High-volume rows: log edits and deletions, not every insert. */
    protected static array $auditEvents = ['updated', 'deleted'];

    protected $fillable = [
        'order_id',       
        'head_pricing_rule_id',
        'quantity',
        'price_snapshot',
        'subtotal'     
    ];

    public function headPricingRule()
    {
        return $this->belongsTo(HeadPricingRule::class, 'head_pricing_rule_id');
    }
}
