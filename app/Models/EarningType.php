<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class EarningType extends Model
{
    use \App\Models\Concerns\Auditable;

    protected $fillable = [
        'name',
        'description',
        'status'
    ];

    public function earnings()
    {
        return $this->hasMany(PayrollEarning::class);
    }
}
