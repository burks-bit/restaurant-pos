<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Branch extends Model
{
    use \App\Models\Concerns\Auditable;

    protected $fillable = [
        'name',
        'code',
        'address',
        'contact',
        'main'
    ];
}
