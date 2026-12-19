<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Holiday extends Model
{
    use \App\Models\Concerns\Auditable;

    protected $fillable = [
        'name',
        'holiday_date',
        'type', // regular | special
    ];

    protected $casts = [
        'holiday_date' => 'date',
    ];
}
