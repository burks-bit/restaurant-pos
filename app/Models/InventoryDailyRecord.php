<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class InventoryDailyRecord extends Model
{
    use \App\Models\Concerns\Auditable;

    protected $fillable = [
        'inventory_item_id',
        'record_date',
        'actual_final_count',
        'stock_adjustment',
        'remarks',
    ];

    protected $casts = [
        'record_date' => 'date',
        'actual_final_count' => 'decimal:2',
        'stock_adjustment' => 'decimal:2',
    ];

    public function item()
    {
        return $this->belongsTo(InventoryItem::class, 'inventory_item_id');
    }
}
