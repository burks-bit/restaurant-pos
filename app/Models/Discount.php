<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Discount extends Model
{
    use \App\Models\Concerns\Auditable;

    protected $fillable = [
        'type',
        'percentage',
    ];

    protected $casts = [
        'percentage' => 'integer',
    ];


}
