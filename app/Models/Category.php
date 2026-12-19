<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Category extends Model
{
    use \App\Models\Concerns\Auditable;

    protected $fillable = [
        'name',
    ];

    public function menus(): HasMany
    {
        return $this->hasMany(Menu::class);
    }

}
