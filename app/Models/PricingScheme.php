<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Factories\HasFactory;

class PricingScheme extends Model
{
    use \App\Models\Concerns\Auditable;

    use HasFactory;

    protected $fillable = [
        'name',
        'type',
        'description',
        'effectivity_start',
        'effectivity_end',
        'is_active',
    ];

    protected $casts = [
        'effectivity_start' => 'datetime',
        'effectivity_end' => 'datetime',
    ];

    public function headRules()
    {
        return $this->hasMany(HeadPricingRule::class);
    }

    public function tableSessions()
    {
        return $this->hasMany(TableSession::class);
    }
}