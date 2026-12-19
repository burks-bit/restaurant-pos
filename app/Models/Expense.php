<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Expense extends Model
{
    use \App\Models\Concerns\Auditable;

    protected $fillable = [
        'expense_category_id',
        'requesting_name',
        'description',
        'amount',
        'account_title',
        'shift_id',
        'expense_date',
        'created_by',
        'updated_by'
    ];

    public function category()
    {
        return $this->belongsTo(ExpenseCategory::class, 'expense_category_id');
    }

    public function creator()
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function updater()
    {
        return $this->belongsTo(User::class, 'updated_by');
    }

    public function shift()
    {
        return $this->belongsTo(Shift::class, 'shift_id');
    }
}