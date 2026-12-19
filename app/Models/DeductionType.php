<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class DeductionType extends Model
{
    use \App\Models\Concerns\Auditable;

    protected $fillable = [
        'name',
        'description',
        'status'
    ];

    public function deductions()
    {
        return $this->hasMany(PayrollDeduction::class);
    }

    public function templateDetails()
    {
        return $this->hasMany(EmployeeDeductionTemplateDetail::class);
    }
}
